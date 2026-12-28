<?php

namespace Civi\Api4\Action\WMFAudit;

use Brick\Money\Exception\MoneyMismatchException;
use Brick\Money\Exception\UnknownCurrencyException;
use Brick\Money\Money;
use Civi\Api4\Batch;
use Civi\Api4\BatchFinancialBreakdown;
use Civi\Api4\Contribution;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\WMFBatch\BatchState;
use Civi\WMFBatch\BatchSummaryMailer;
use Civi\WMFBatch\BatchValidator;
use Civi\WMFBatch\FinanceConstants;
use Civi\WMFBatch\JournalGenerator;
use CRM_Core_DAO;
use League\Csv\Writer;

/**
 * Validate the batch adds up.
 *
 * @see https://wikitech.wikimedia.org/wiki/Fundraising/Data_and_flow/Intacct#Intacct_Journal_Generation_&_Upload
 *
 * @method $this setBatchPrefix(string $batchPrefix)
 * @method $this setIsOutputCsv(bool $isOutputCsv)
 * @method $this setIsOutputSql(bool $isOutputSql)
 * @method $this setIsOutputRows(bool $isOutputRows)
 * @method $this setEmailSummaryAddress(string $email)
 * @method $this setIsDryRun(bool $isDryRun)
 * @method $this setId(int $batch_id)
 */
class GenerateBatch extends AbstractAction {

  /**
   * Batch modes this action knows how to export, matching the list in
   * FinanceBatchReferenceSpecProvider.
   *
   * An allow list rather than an exclusion, so a mode added later has to opt
   * in here before the settlement run touches it. Adjustment Batches are the
   * first to be left out: their journals come from a FinancialDataAdjustment
   * row rather than settlement data, so sweeping one up would find no settled
   * rows, fail validation and flag it needs_attention. mode_id is nullable
   * and NULL is not IN anything, so a batch with no mode is left alone too -
   * both of the places that create batches set one.
   */
  const EXPORTABLE_BATCH_MODES = ['Automatic Batch', 'Manual Batch'];

  /**
   * Is this a dry run (if so do not close batches or push to the api).
   *
   * @var bool
   */
  protected bool $isDryRun = FALSE;

  /**
   * Batch ID.
   *
   * Optional to run on a specific batch.
   *
   * @var int
   */
  protected $id;

  /**
   * Batch prefix.
   *
   * e.g adyen_1127 (the batch names are then adyen_1127_AUD)
   *
   * @var string
   */
  protected string $batchPrefix = '';

  /**
   * Is output rows.
   *
   * Generally rows might be useful in tests but are otherwise TMI.
   *
   * @var bool
   */
  protected bool $isOutputRows = FALSE;

  /**
   * Is output to Api.
   *
   * Should the result be pushed to the api or the sftp.
   *
   * @var string
   */
  protected string $outputMethod = '';

  /**
   * Is a csv to be output.
   *
   * @var bool
   */
  protected bool $isOutputCsv = FALSE;

  /**
   * Is the generated sql to be output.
   *
   * @var bool
   */
  protected bool $isOutputSql = FALSE;

  /**
   * The address to email a summary to.
   *
   * If provided a summary will be sent to this address.
   *
   * @var string|null
   */
  protected ?string $emailSummaryAddress = NULL;

  private array $incompleteRows = [];

  private array $log = [];

  private array $batchSummary = [];

  private array $batches;

  /**
   * The batch being processed - see _run().
   */
  private array $batch;

  /**
   * One JournalGenerator per batch, keyed by name - each is built around the
   * batch it generates for, and is shared by everything in this run that
   * works on that batch.
   *
   * @var JournalGenerator[]
   */
  private array $journalGenerators = [];

  private function getJournalGenerator(): JournalGenerator {
    if (!isset($this->journalGenerators[$this->batch['name']])) {
      $this->journalGenerators[$this->batch['name']] = new JournalGenerator($this->batch);
    }
    return $this->journalGenerators[$this->batch['name']];
  }

  /**
   * This function updates the settled transaction with new fee & currency conversion data.
   *
   * @param Result $result
   *
   * @return void
   * @throws MoneyMismatchException
   * @throws UnknownCurrencyException
   * @throws \CRM_Core_Exception
   */
  public function _run(Result $result): void {
    foreach ($this->getBatches() as $batch) {
      $this->batch = $batch;
      $batchedData = $this->getJournalRows();
      $record = array_filter([
        'csv_rows' => $batchedData,
        'batch' => $this->batch,
        'sql' => $this->isOutputSql ? $this->getBatchValue('sql') : NULL,
        'is_uploaded' => FALSE,
      ]);

      $validator = new BatchValidator($this->batch, $this->getJournalGenerator());
      $record += $validator->validate($batchedData);
      $this->log = array_merge($this->log, $validator->getLog());
      $this->batches[$this->batch['name']]['is_valid'] = $validator->isValid();
      $this->batches[$this->batch['name']]['status_id:name'] = $validator->getStatus();
      $state = new BatchState($this->batch, $this->getJournalGenerator());
      try {
        $record['state'] = $state->get($validator->isValid());
      }
      catch (\Throwable $e) {
        $record['state'] = NULL;
        $this->alert($this->batch['name'] . ' export state could not be worked out', $e->getMessage());
      }
      if ($record['state']) {
        $this->actOnState($state, $batchedData, $record);
      }

      if (!$this->isOutputRows) {
        unset($record['csv_rows']);
      }
      $result[] = $record;
    }

    $this->sendSummary($result);
  }

  /**
   * @see BatchState
   *
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\Exception
   */
  private function actOnState(BatchState $state, array $batchedData, array &$record): void {
    switch ($record['state']) {
      case BatchState::EXPORTED:
      case BatchState::PARTIALLY_EXPORTED:
        $this->handleExportLockedBatch($record);
        return;

      case BatchState::BROKEN:
        $record['state_explanation'] = $state->getExplanation();
        if (file_exists($this->getFilePath('primary_journal'))) {
          $this->handleExportLockedBatch($record);
        }
        elseif (!$this->isDryRun) {
          $this->alert($this->batch['name'] . ' drafts do not match the journal in Intacct', $state->getExplanation());
          $this->setNeedsAttention();
        }
        return;

      case BatchState::HUNG:
        $this->recoverHungBatch($batchedData, $record);
        return;

      default:
        // Initial, Drafted or an orphaned remote identifier.
        $this->generateAndPush($batchedData, $record);
    }
  }

  /**
   * Finish off a batch Intacct has the journals for but whose files were never
   * finalised - e.g. Intacct saved the journal but the push got an error back.
   *
   * BatchState only calls a batch Hung if Intacct's journals match its drafts.
   * If its contributions still match the drafts too, regenerating gives the
   * same journals & pushing them confirms the ones in Intacct rather than
   * posting them again. If not, the batch needs attention - the changes would
   * need adjusting from what Intacct holds.
   *
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\Exception
   */
  private function recoverHungBatch(array $batchedData, array &$record): void {
    $changes = $this->getJournalGenerator()->getChangesSinceExport(TRUE);
    if ($changes) {
      $record['changes_since_export'] = $changes;
      $this->log($this->batch['name'] . ' is in Intacct but contributions changed since it was sent: ' . implode(', ', array_keys($changes)));
      if (!$this->isDryRun) {
        $this->alert($this->batch['name'] . ' is in Intacct but contributions changed since it was sent', 'Its draft files are being kept. Contributions changed: ' . implode(', ', array_keys($changes)));
        $this->setNeedsAttention();
      }
      return;
    }
    if ($this->isDryRun) {
      $this->log($this->batch['name'] . ' is in Intacct but its files were never finalised - it will be recovered on a live run');
      return;
    }
    $this->log($this->batch['name'] . ' is in Intacct but its files were never finalised - its contributions are unchanged, so recovering it');
    $this->generateAndPush($batchedData, $record);
  }

  /**
   * @throws \CRM_Core_Exception
   */
  private function generateAndPush(array $batchedData, array &$record): void {
    if (!$this->getBatchValue('is_valid')) {
      $this->log('Batch not valid & hence not closed ' . $this->batch['name']);
      return;
    }
    if ($this->isOutputCsv) {
      $this->resetToInitial();
    }
    try {
      [$record['csv'], $isComplete] = $this->writeJournalToCsv($this->getRowsWithReversals($batchedData));
    }
    catch (\Exception $e) {
      $this->alert($this->batch['name'] . ' failed to generate journal', $e->getMessage());
      $record['validation']['journal_generation'] = $e->getMessage();
      $record['is_valid'] = $this->batches[$this->batch['name']]['is_valid'] = FALSE;
      $isComplete = FALSE;
    }
    if (!$isComplete) {
      $this->log('Batch has missing GL data & hence not closed ' . $this->batch['name']);
    }
    elseif ($this->outputMethod === 'api') {
      $record = array_merge($record, $this->pushWithLock($record['csv'], TRUE));
    }
  }

  /**
   * Clear what an earlier generation left before regenerating - its files &,
   * unless this is a dry run or a push was confirmed (a remote identifier is
   * recorded), the amounts & breakdown. Remote identifiers are kept - a
   * confirmed push overwrites them.
   *
   * @throws \CRM_Core_Exception
   */
  private function resetToInitial(): void {
    $journalGenerator = $this->getJournalGenerator();
    $journalGenerator->deleteFiles();
    if ($this->isDryRun || $journalGenerator->hasRemoteJournal()) {
      return;
    }
    $values = [];
    foreach ($this->batch as $key => $value) {
      if (str_starts_with($key, 'batch_data.amount_journaled_to_') && $value !== NULL && $value !== '') {
        $values[$key] = NULL;
      }
    }
    if ($values) {
      Batch::update(FALSE)->addWhere('id', '=', $this->batch['id'])->setValues($values)->execute();
    }
    BatchFinancialBreakdown::delete(FALSE)->addWhere('batch_id', '=', $this->batch['id'])->execute();
  }

  private function setNeedsAttention(): void {
    Batch::update(FALSE)
      ->addWhere('id', '=', $this->batch['id'])
      ->addValue('status_id:name', 'needs_attention')
      ->execute();
    $this->batches[$this->batch['name']]['status_id:name'] = 'needs_attention';
  }

  private function alert(string $subject, string $message): void {
    $this->log($subject . ': ' . $message);
    \Civi::log('wmf')->alert('{subject} {message}', [
      'subject' => $subject,
      'message' => $message,
      'batch' => $this->batch['name'],
    ]);
  }

  /**
   * Still valid: re-push the existing files - journals already in Intacct
   * with matching totals are confirmed rather than re-posted, so this
   * re-closes an Exported batch or completes a Partially Exported one.
   * Not valid: report what changed since the export.
   *
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\Exception
   */
  private function handleExportLockedBatch(array &$record): void {
    if ($this->getBatchValue('is_valid')) {
      $record['csv'] = $this->getJournalGenerator()->getJournalFiles();
      $this->log($this->batch['name'] . ' was already exported - re-pushing the existing files rather than regenerating them');
      if ($this->outputMethod === 'api') {
        $record = array_merge($record, $this->pushWithLock($record['csv'], FALSE));
      }
      return;
    }
    $record['changes_since_export'] = $this->getJournalGenerator()->getChangesSinceExport();
    $this->log($this->batch['name'] . ' was already exported but no longer validates - contributions changed since export: ' . (implode(', ', array_keys($record['changes_since_export'])) ?: 'none found'));
  }

  /**
   * Push under the batch lock, to avoid racing this code & adjustment tracking
   * per https://wikitech.wikimedia.org/wiki/Fundraising/Data_and_flow/Intacct#Identifying_and_journaling_contribution_changes
   *
   * @throws \CRM_Core_Exception
   */
  private function pushWithLock(array $csvFiles, bool $isRecordAmounts): array {
    $lock = \Civi::lockManager()->acquire(FinanceConstants::BATCH_LOCK_PREFIX . $this->batch['name']);
    if (!$lock->isAcquired()) {
      $this->log('Batch locked by a pending financial data change, skipping this run ' . $this->batch['name']);
      return [];
    }
    try {
      $outcome = $this->pushJournalsToIntacct($csvFiles);
      if ($isRecordAmounts && !empty($outcome['remote'])) {
        // A journal is in Intacct, so the drafts are now what was sent.
        try {
          $this->recordAmountsJournaled();
          $this->recordFinancialBreakdown();
          $outcome['csv'] = $this->finaliseFiles($csvFiles);
        }
        catch (\Exception $e) {
          // PushToFinance may already have set the batch Exported, which no
          // later run would pick up - needs_attention means it will be.
          $this->log($this->batch['name'] . ' is in Intacct but recording it failed: ' . $e->getMessage());
          $this->alert($this->batch['name'] . ' is in Intacct but recording it failed', $e->getMessage());
          $this->setNeedsAttention();
          $outcome['upload_errors'] = trim(($outcome['upload_errors'] ?? '') . ' recording the pushed journal failed: ' . $e->getMessage());
        }
      }
      return $outcome;
    }
    finally {
      $lock->release();
    }
  }

  /**
   * Rename the batch's draft files to their final names.
   *
   * The primary journals file goes last, as its final file is what locks
   * the batch - if a rename fails the batch is left unlocked.
   *
   * @return array
   *   $csvFiles with the final paths.
   *
   * @throws \CRM_Core_Exception
   */
  private function finaliseFiles(array $csvFiles): array {
    $journalGenerator = $this->getJournalGenerator();
    foreach ($csvFiles as $key => $csvFile) {
      if ($key !== 'journal_file' && !empty($csvFile['file'])) {
        $csvFiles[$key]['file'] = $journalGenerator->finaliseFile($csvFile['file']);
      }
    }
    $csvFiles['journal_file']['file'] = $journalGenerator->finaliseFile($csvFiles['journal_file']['file']);
    return $csvFiles;
  }

  /**
   * Push this batch's generated journals to Intacct.
   *
   * @return array with 'is_uploaded' (bool), 'remote' (per-journal remote
   *   info, keyed by journal type) and, on failure, 'upload_errors' -
   *   merge these into the caller's $record for this batch.
   *
   * @throws \CRM_Core_Exception
   */
  private function pushJournalsToIntacct(array $journals): array {
    $outcome = Batch::pushToFinance($this->getCheckPermissions())
      ->setName($this->batch['name'])
      ->setJournals($journals)
      ->setBatchDescriptionPrefix($this->batch['batch_data.settlement_gateway'])
      ->setIsDryRun($this->isDryRun)
      ->execute()->first();
    // The action logs as it goes; fold its lines into ours so they still
    // reach the batch summary email.
    $this->log = array_merge($this->log, $outcome['log']);
    unset($outcome['log']);
    return $outcome;
  }

  /**
   * Record how this batch's donation total was split between the two
   * entities. Worked out here, from the journal we just wrote, so it is
   * written by the code that knows it rather than threaded through the
   * push for storage.
   *
   * @throws \CRM_Core_Exception
   */
  private function recordAmountsJournaled(): void {
    [$amountJournaledToEndowment, $amountJournaledToFoundation] = $this->getAmountsJournaled();
    Batch::update(FALSE)
      ->addWhere('name', '=', $this->batch['name'])
      ->setValues([
        'batch_data.amount_journaled_to_endowment' => (string) $amountJournaledToEndowment->getAmount(),
        'batch_data.amount_journaled_to_foundation' => (string) $amountJournaledToFoundation->getAmount(),
      ])
      ->execute();
  }

  /**
   * Record the donation total (less refunds) journaled per GL code, fund &
   * whether board designated.
   *
   * @throws \CRM_Core_Exception
   */
  private function recordFinancialBreakdown(): void {
    $records = [];
    foreach ($this->batchSummary[$this->batch['name']]['breakdown'] ?? [] as $totals) {
      if ($totals['item_count']) {
        $records[] = ['batch_id' => $this->batch['id'], 'amount' => (string) $totals['amount']->getAmount()] + $totals;
      }
    }
    // Replace rather than merge - a re-export may no longer have every combination.
    BatchFinancialBreakdown::delete(FALSE)->addWhere('batch_id', '=', $this->batch['id'])->execute();
    if ($records) {
      BatchFinancialBreakdown::save(FALSE)->setRecords($records)->execute();
    }
  }

  /**
   * The batch's donation total, split as [endowment, foundation] - whichever
   * instance the batch's gateway deposits to keeps whatever was not carved
   * out into a cross-instance transfer by writeJournalToCsv().
   *
   * @return Money[]
   */
  private function getAmountsJournaled(): array {
    $summary = $this->batchSummary[$this->batch['name']];
    $totalDonationAmount = Money::of((string) ($this->batch['batch_data.settled_donation_amount'] ?? 0), $summary['currency']);
    if ($summary['is_endowment_gateway']) {
      return [$totalDonationAmount->minus($summary['foundation_transfer']), $summary['foundation_transfer']];
    }
    return [$summary['endowment_transfer'], $totalDonationAmount->minus($summary['endowment_transfer'])];
  }

  public static function fields(): array {
    return [];
  }

  /**
   * @param array $csv_rows
   *
   * @return array
   * @throws \Brick\Money\Exception\UnknownCurrencyException
   * @throws \Civi\Core\Exception\DBQueryException
   * @throws \League\Csv\CannotInsertRecord
   * @throws \League\Csv\Exception
   * @throws \CRM_Core_Exception
   */
  private function writeJournalToCsv(array $csv_rows): array {
    $batchName = $this->batch['name'];
    $renderedSql = $this->getBatchValue('sql');
    $isEndowmentGateway = $this->batchSummary[$batchName]['is_endowment_gateway'];
    $this->batchSummary[$batchName]['endowment_transfer'] = Money::zero($this->batchSummary[$batchName]['currency']);
    $this->batchSummary[$batchName]['foundation_transfer'] = Money::zero($this->batchSummary[$batchName]['currency']);

    if ($this->isOutputCsv) {
      if (!$csv_rows) {
        throw new \CRM_Core_Exception('No journal rows for batch ' . $batchName);
      }
      $journalGenerator = $this->getJournalGenerator();
      // The files are drafts until Intacct confirms a journal.
      $batchJournalWriter = $this->getBatchJournalWriter();
      $batchJournalWriter->insertAll($csv_rows);
      $this->batchSummary[$batchName]['accounts'] = $journalGenerator->getAccountTotals($csv_rows);
      $this->batchSummary[$batchName]['breakdown'] = $journalGenerator->getBreakdownTotals($csv_rows);
      $detailedData = $this->getDetailData($renderedSql);

      foreach ($detailedData as $row) {
        if (empty($row['ACCT_NO'])) {
          $this->incompleteRows[$batchName][] = $row;
          $this->log("Account number not found for id {$row['contribution_id']} in channel . {$row['channel']}");
        }
        elseif ($journalGenerator->isFee($row)) {
          $fund = $row['is_endowment'] ? 'endowment_fund' : 'annual_fund';
          $fee = $this->batchSummary[$batchName][$fund . '_fees'];
          $fee = $fee->plus($row['settled_fee_amount'] ?: 0);
          $fee = $fee->plus($row['settled_fee_reversal_amount'] ?: 0);
          $this->batchSummary[$batchName][$fund . '_fees'] = $fee;
        }

        $formattedRow = JournalGenerator::reOrderFields($row);
        if (!isset($detailWriter)) {
          $detailWriter = $this->getDetailsWriter(array_keys($formattedRow));
        }
        $detailWriter->insertOne($formattedRow);
      }
      $primaryJournalFile = $journalGenerator->getPrimaryJournalFile(TRUE);
      $csvFiles = [
        'journal_file' => $primaryJournalFile,
        'detail_file' => ['file' => $detailWriter ? $detailWriter->getPathname() : NULL, 'is_journal' => FALSE, 'instance' => $primaryJournalFile['instance'], 'suffix' => ''],
      ];
      if (empty($this->incompleteRows[$batchName])) {
        $transferKey = $isEndowmentGateway ? 'foundation_transfer' : 'endowment_transfer';
        foreach ($csv_rows as $row) {
          if ($this->isTransferRequired($row)) {
            $journalGenerator->getJournalWriter()->writeReclassificationJournals($row);
            $this->batchSummary[$batchName][$transferKey] = $this->batchSummary[$batchName][$transferKey]->plus((string) ($row['CREDIT'] - $row['DEBIT']));
            $csvFiles += $journalGenerator->getTransferJournalFiles(TRUE);
          }
          elseif (JournalGenerator::isBoardDesignated($row)) {
            // Banked to the endowment, where its revenue already is.
            $journalGenerator->getBoardDesignationJournalWriter()->write($row);
            $csvFiles += $journalGenerator->getBoardDesignatedJournalFiles(TRUE);
          }
        }
      }
      return [$csvFiles, empty($this->incompleteRows[$batchName])];
    }
    return [[], FALSE];
  }

  /**
   * @return Writer
   */
  public function getDetailsWriter(array $headers): Writer {
    $detailWriter = Writer::from($this->getFilePath('details', TRUE), 'w');
    $detailWriter->insertOne($headers);
    return $detailWriter;
  }

  /**
   * @return Writer
   */
  private function getBatchJournalWriter(): Writer {
    return JournalGenerator::createJournalCsvWriter($this->getFilePath('primary_journal', TRUE));
  }

  private function getFilePath(string $type, bool $isDraft = FALSE): string {
    return $this->getJournalGenerator()->getFilePath($type, $isDraft);
  }

  /**
   * @param string $renderedSql
   * @return array
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function getDetailData(string $renderedSql): array {
    return $this->getJournalGenerator()->getDetailData($renderedSql);
  }

  /**
   * Get the csv output rows augmented with reversal rows.
   *
   * The reversals code to 11250 so debits & credits wind up being equal.
   *
   * @param array $csvRows
   * @return array
   */
  public function getRowsWithReversals(array $csvRows): array {
    $rowsWithReversals = [];
    foreach ($csvRows as $row) {
      $rowsWithReversals[] = $row;
      $reversalRow = $row;
      $reversalRow['DEBIT'] = $row['CREDIT'];
      $reversalRow['CREDIT'] = $row['DEBIT'];
      $reversalRow['LINE_NO'] = $row['LINE_NO'] + 1;
      $reversalRow['ACCT_NO'] = $this->getReversalAccountCode($row['CURRENCY']);
      $memoParts = explode(' | ', $row['MEMO']);
      unset($memoParts[3], $memoParts[6]);
      $reversalRow['MEMO'] = implode(' | ', $memoParts);
      $reversalRow['row_type'] = 'balancing';
      // Only revenue lines are restricted - see FinanceConstants::FUNDING_DIMENSION_KEYS.
      $reversalRow['GLDIMFUNDING'] = FinanceConstants::FUNDING_UNRESTRICTED;
      $rowsWithReversals[] = $reversalRow;
    }
    return $rowsWithReversals;
  }

  private function getReversalAccountCode($currency): int {
    return $this->getJournalGenerator()->getBalancingAccountCode($currency);
  }

  /**
   * @param Result $result
   * @return void
   * @throws \CRM_Core_Exception
   */
  public function sendSummary(Result $result): void {
    [$incompleteAutomaticBatches, $incompleteOfflineBatches] = $this->getIncompleteBatchesByMode();
    $staleOfflineBatches = [];
    foreach ($incompleteOfflineBatches as $batch) {
      if (!$this->isRecentOfflineBatch($batch)) {
        $staleOfflineBatches[] = $batch;
      }
    }
    $offlineResult = [];
    // Recent offline batches that failed are left out of the main email - they
    // are reported in the offline email.
    $mainResult = new Result();
    $mainBatches = $this->batches;
    $mainIncompleteRows = $this->incompleteRows;
    foreach ($result as $row) {
      if ($row['batch']['mode_id:name'] !== 'Automatic Batch') {
        $offlineResult[] = $row;
        $batchName = $row['batch']['name'];
        $isFailed = empty($row['is_valid']) || !empty($this->incompleteRows[$batchName]);
        if ($isFailed && $this->isRecentOfflineBatch($row['batch'])) {
          unset($mainBatches[$batchName], $mainIncompleteRows[$batchName]);
          continue;
        }
      }
      $mainResult[] = $row;
    }

    (new BatchSummaryMailer(
      $mainResult,
      $mainBatches,
      $this->batchSummary,
      $mainIncompleteRows,
      $this->log,
      $this->getAccountMapping(),
      $this->outputMethod,
      $this->isOutputCsv,
      $this->emailSummaryAddress,
      array_merge($incompleteAutomaticBatches, $staleOfflineBatches),
      $incompleteOfflineBatches,
      $offlineResult,
      \Civi::settings()->get('wmf_audit_offline_batch_email')
    ))->send();
  }

  /**
   * Is this offline batch newer than wmf_audit_offline_batch_stale_days (by created_date)?
   */
  private function isRecentOfflineBatch(array $batch): bool {
    $staleDays = (int) \Civi::settings()->get('wmf_audit_offline_batch_stale_days');
    return strtotime($batch['created_date']) >= strtotime('-' . $staleDays . ' days');
  }

  /**
   * Get batches still open/needs_attention, split into Automatic vs offline (e.g Manual Batch).
   *
   * @return array{0: array, 1: array}
   * @throws \CRM_Core_Exception
   */
  private function getIncompleteBatchesByMode(): array {
    $incompleteBatches = Batch::get(FALSE)
      // Status list will probably grow.
      ->addWhere('status_id:name', 'IN', ['Open', 'needs_attention'])
      ->addWhere('mode_id:name', 'IN', self::EXPORTABLE_BATCH_MODES)
      ->addSelect('*', 'batch_data.*', 'status_id:label', 'mode_id:name')
      ->execute();

    $automaticBatches = [];
    $offlineBatches = [];
    foreach ($incompleteBatches as $batch) {
      if ($batch['mode_id:name'] === 'Automatic Batch') {
        $automaticBatches[] = $batch;
      }
      else {
        $offlineBatches[] = $batch;
      }
    }
    return [$automaticBatches, $offlineBatches];
  }

  private function log(string $string): void {
    $this->log[] = date('Y-m-d-H-i-s') . ' ' . $string;
    \Civi::log('finance_integration')->info($string);
  }

  /**
   * Does the row need transferring to the other instance.
   *
   * Rows for the other fund do, other than fees & balancing rows.
   *
   * @todo adjustments are included, so on an endowment gateway they are
   *   transferred to the foundation - confirm that is intended.
   */
  private function isTransferRequired(array $row): bool {
    return (bool) $row['is_endowment'] !== $this->batchSummary[$this->batch['name']]['is_endowment_gateway']
      && !in_array($row['row_type'], ['donation_fee', 'invoice_fee', 'balancing'], TRUE);
  }

  /**
   * @return array
   * @throws \CRM_Core_Exception
   */
  private function getBatches(): array {
    if (!isset($this->batches)) {
      $this->batches = [];
      $batchGet = Batch::get(FALSE)->addSelect('batch_data.*', '*', 'status_id:name', 'mode_id:name');
      if ($this->id) {
        $this->batches = (array) $batchGet->addWhere('id', '=', $this->id)
          ->execute()->indexBy('name');
        $batch = reset($this->batches);
        if (!in_array($batch['mode_id:name'], self::EXPORTABLE_BATCH_MODES, TRUE)) {
          throw new \CRM_Core_Exception('Batch ' . $batch['name'] . ' is an ' . ($batch['mode_id:name'] ?? 'unknown mode') . ' - only ' . implode('/', self::EXPORTABLE_BATCH_MODES) . ' batches are settlement batches.');
        }
        $isPreviouslyVerified = $batch['status_id:name'] === 'needs_attention' && !empty($batch['batch_data.last_successful_total_verification_date']);
        if (!$this->isDryRun && !in_array($batch['status_id:name'], ['validated', 'total_verified']) && !$isPreviouslyVerified) {
          // They have selected a specific batch, but it is not exportable, throw an exception.
          throw new \CRM_Core_Exception('Batch ' . $batch['name'] . ' status of ' . $batch['status_id:name'] . ' is not valid for export - it must be validated/total_verified, or needs_attention with a prior successful total verification.');
        }
      }
      else {
        $batchGet->addClause('OR',
          ['status_id:name', 'IN', ['total_verified', 'validated']],
          ['AND', [
            ['status_id:name', '=', 'needs_attention'],
            ['batch_data.last_successful_total_verification_date', 'IS NOT NULL'],
          ]]
        );

        $batchGet->addWhere('mode_id:name', 'IN', self::EXPORTABLE_BATCH_MODES);
        if ($this->batchPrefix) {
          $batchGet->addWhere('name', 'LIKE', '%' . $this->batchPrefix . '_%');
        }
        $this->batches = (array) $batchGet->execute()->indexBy('name');
      }
      if (empty($this->batches)) {
        return [];
      }

      foreach ($this->batches as $index => $batch) {
        // Get the settlement date range - this would be when it was settled to, e.g. our adyen account.
        // Fallback is required as we don't have a field for reversal settlement date so if it were only reversals...
        // Note in most cases settlement is daily so the date from the batch is expected to become the primary
        // way of doing this rather than just a fall-back.
        $result = CRM_Core_DAO::executeQuery(
          'SELECT MIN(DATE(settlement_date)) as from_date,
           MAX(DATE(settlement_date)) as to_date,
           TIMESTAMPDIFF(HOUR, MIN(settlement_date), MAX(settlement_date)) AS diff_hours
           FROM civicrm_value_contribution_settlement
           WHERE settlement_batch_reference = %1', [1 => [$batch['name'], 'String']]
         )->fetchAll()[0];

        if (empty($result['diff_hours']) || $result['diff_hours'] < 25) {
          // If we are looking at chargebacks only then the date range above will not find anything
          // or if we are looking at transactions that span 2 days but are only 24-ish hours then
          // let's just use the batch date settlement date.
          $result['from_date'] = $batch['batch_data.settlement_date'];
          $result['to_date'] = $batch['batch_data.settlement_date'];
        }

        $this->batches[$index] += $result;
        // date() not gmdate() - strtotime() reads the date in local time.
        $this->batches[$index]['date_description'] = $result['from_date'] === $result['to_date'] ? date('m/d/Y', strtotime($result['from_date'])) : date('m/d/Y', strtotime($result['from_date'])) . ' - ' . date('m/d/Y', strtotime($result['to_date']));
      }
    }
    return $this->batches;
  }

  /**
   * @return array
   * @throws \Brick\Money\Exception\UnknownCurrencyException
   * @throws \CRM_Core_Exception
   * @throws \Civi\Core\Exception\DBQueryException
   */
  private function getJournalRows(): array {
    $generated = $this->getJournalGenerator()->getJournalRows();
    $this->batchSummary[$this->batch['name']] = $generated['batchSummary'];
    $this->batches[$this->batch['name']]['sql'] = $generated['sql'];
    return $generated['rows'];
  }

  /**
   * A value for the batch being processed, as updated during this run.
   */
  private function getBatchValue(string $value): mixed {
    return $this->batches[$this->batch['name']][$value];
  }

  /**
   * Account names, keyed by account number, from the gl_code options.
   *
   * e.g. 'GL43481 Online Banner' => [43481 => 'Online Banner'].
   *
   * @return string[]
   * @throws \CRM_Core_Exception
   */
  private function getAccountMapping(): array {
    if (!isset(\Civi::$statics[__CLASS__]['account_mapping'])) {
      $options = Contribution::getFields(FALSE)
        ->addWhere('name', '=', 'Gift_Data.gl_code')
        ->setLoadOptions(['id', 'label'])
        ->execute()->single()['options'];
      \Civi::$statics[__CLASS__]['account_mapping'] = [];
      foreach ($options as $option) {
        \Civi::$statics[__CLASS__]['account_mapping'][(int) substr($option['id'], 2)] = trim(substr($option['label'], strlen($option['id'])));
      }
    }
    return \Civi::$statics[__CLASS__]['account_mapping'];
  }

}
