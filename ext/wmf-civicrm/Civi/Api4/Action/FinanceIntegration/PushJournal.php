<?php

namespace Civi\Api4\Action\FinanceIntegration;

use Brick\Money\Exception\MoneyMismatchException;
use Brick\Money\Exception\UnknownCurrencyException;
use Brick\Money\Money;
use Brick\Math\RoundingMode;
use Civi\Api4\Batch;
use Civi\Api4\BatchJournal;
use Civi\Api4\FinanceIntegration;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\FinanceIntegration\Connection;
use Civi\FinanceIntegration\JournalMismatchException;
use Civi\WMFBatch\FinanceConstants;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use League\Csv\Exception;
use League\Csv\Reader;

/**
 * @method $this setJournalFile(string $fileName)
 * @method $this setIsDryRun(bool $isDryRun)
 * @method $this setBatchDescriptionPrefix(string $batchDescriptionPrefix)
 * @method $this setInstance(string $instance)
 * @method $this setBatchName(string $instance)
 * @method $this setCiviBatchName(string $civiBatchName)
 * @method $this setJournalType(string $journalType)
 */
class PushJournal extends AbstractAction {

  private array $batches = [];

  private Connection $connection;
  /**
   * Is this a dry run (if so do not push to the api).
   *
   * @var bool
   */
  protected bool $isDryRun = FALSE;

  /**
   * File of journals to push.
   *
   * @required
   *
   * @var string $journalFile
   */
  protected string $journalFile;

  /**
   * Instance of Intacct to use.
   *
   * wmf or endowment
   *
   * @var string
   */
  protected string $instance = 'wmf';

  /**
   * Batch name.
   *
   * The name for the batch in Intacct - may have a suffix to differentiate - e.g endowment.
   *
   * @var string
   */
  protected string $batchName;
  private array $log = [];
  private array $detailedData;

  /**
   * Gateway - if passed in this becomes the description prefix.
   *
   * @var string|null
   */
  protected ?string $batchDescriptionPrefix = NULL;

  /**
   * The CiviCRM Batch.name to update with this journal's remote fields once
   * it's confirmed - distinct from $batchName, which is the (possibly
   * suffixed, e.g. for a cross-instance transfer) Intacct-side name.
   *
   * Left NULL to skip updating a Batch entity at all - e.g. a one-off
   * journal pushed by hand, with no CiviCRM batch behind it.
   *
   * @var string|null
   */
  protected ?string $civiBatchName = NULL;

  /**
   * The BatchJournal.journal_type this journal is recorded as once confirmed -
   * e.g. 'primary_journal', 'foundation_to_endowment'.
   * Needs $civiBatchName.
   *
   * @var string|null
   */
  protected ?string $journalType = NULL;

  public function getBatchDescriptionPrefix(): ?string {
    return $this->batchDescriptionPrefix;
  }

  public function _run(Result $result) {

    try {
      $this->buildJournalEntries();
      foreach ($this->batches as $batchName => $batch) {
        $record = [
          'name' => $this->batchName,
        ];
        if (!$this->isDryRun && !empty($batch['journal_entry'])) {
          $response = $this->getApiClient()->post('objects/general-ledger/journal-entry', [
            'json' => $batch['journal_entry'],
          ]);
          $remoteResponse = json_decode((string) $response->getBody(), TRUE);
          $record['remote_journal_id'] = $remoteResponse['ia::result']['id'];
          // Do an extra journal fetch to populate the Web Url.
          $this->getExistingJournal($this->batchName);
          $this->validateExistingBatch($record['remote_journal_id'], $this->batchName);
          $this->pushSuccessProcessLog($this->batchName, $batch['journal_entry'], $record['remote_journal_id']);
        }
        $record += $this->batches[$batchName];
        $record['log'] = $this->log[$batchName] ?? [];
        unset($record['rows'], $record['journal_entry']);
        $result[] = $record;
      }
    }
    catch (GuzzleException $e) {
      $this->pushFailureProcessLog($this->batchName, $e);
      $status = $e->hasResponse() ? $e->getResponse()->getStatusCode() : null;
      $body   = $e->hasResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();

      throw new \CRM_Core_Exception(
        "Intacct journal POST failed for {$this->batchName} on {$this->instance} instance (file {$this->journalFile})" . ($status ? " (HTTP $status)" : '') . ': ' . $body
      );
    }
  }

  /**
   * Record a successful journal push in Intacct's process_log.
   *
   * Failures pushing this log itself are swallowed (and logged) so they do
   * not turn a genuinely successful journal push into a reported failure.
   *
   * @param string $batchName
   * @param array $journalEntry
   * @param string $remoteJournalId
   */
  private function pushSuccessProcessLog(string $batchName, array $journalEntry, string $remoteJournalId): void {
    $lineCount = count($journalEntry['lines'] ?? []);
    try {
      FinanceIntegration::pushProcessLog(FALSE)
        ->setIsEndowment($this->instance === 'endowment')
        ->setName($batchName)
        ->setDescription($journalEntry['description'] ?? '')
        ->setStatus('Complete')
        ->setSummary("Journal import: {$lineCount} lines")
        ->setComment('Intacct journal id ' . $remoteJournalId)
        ->setDocid((string) ($this->batches[$batchName]['txn_number'] ?? ''))
        ->setResultsUrl($this->batches[$batchName]['url'] ?? '')
        ->execute();
    }
    catch (\Exception $logException) {
      \Civi::log('finance_integration')->error('Failed to push success process log: ' . $logException->getMessage());
    }
  }

  /**
   * Record a failed journal push in Intacct's process_log.
   *
   * Failures pushing this log itself are swallowed (and logged) so they do
   * not mask the original journal-push failure.
   *
   * @param string $batchName
   * @param GuzzleException $e
   */
  private function pushFailureProcessLog(string $batchName, GuzzleException $e): void {
    try {
      FinanceIntegration::pushProcessLog(FALSE)
        ->setIsEndowment($this->instance === 'endowment')
        ->setName($batchName)
        ->setStatus('Failed')
        ->setProcessedPercentage(0)
        ->setSummary('Journal push to Intacct failed')
        ->setComment($e->getMessage())
        ->execute();
    }
    catch (\Exception $logException) {
      \Civi::log('finance_integration')->error('Failed to push failure process log: ' . $logException->getMessage());
    }
  }

  /**
   * @return Client
   * @throws GuzzleException
   * @throws \CRM_Core_Exception
   */
  public function getApiClient(): Client {
    if (!isset($this->connection)) {
      $this->connection = new Connection($this->instance);
    }
    return $this->connection->getApiClient();
  }

  /**
   * Validate + build payloads; skip those already present in Intacct with matching totals.
   *
   * @return array
   * @throws GuzzleException
   * @throws MoneyMismatchException
   * @throws UnknownCurrencyException
   * @throws \CRM_Core_Exception
   */
  private function buildJournalEntries(): void {
    $csvPath = $this->journalFile;

    if (!file_exists($csvPath)) {
      throw new \CRM_Core_Exception("CSV not found: $csvPath");
    }

    try {
      $this->throwIfNotInAllowedFolder($csvPath);
      $csv = Reader::from($csvPath, 'r');
      $csv->setHeaderOffset(0);
    }
    catch (Exception $e) {
      throw new \CRM_Core_Exception("Unable to open CSV: $csvPath");
    }

    // Note batches is really a single now not an array - the original spec had multiple
    // batches in one file.
    $this->batches = [$this->batchName => []];
    foreach ($csv->getRecords() as $row) {
      if (!empty($row['DONOTIMPORT'])) {
        continue;
      }
      $this->batches[$this->batchName]['rows'][] = $row;
    }

    foreach ($this->batches as $batchName => $batch) {
      $rows = $batch['rows'];
      $first = $rows[0];

      $currency = (string) ($first['CURRENCY'] ?? '');
      $this->batches[$batchName]['currency'] = (string) ($first['CURRENCY'] ?? '');

      // Validate batch is valid (ie debits must match credits).
      $this->batches[$batchName]['csvTotals'] = $this->validateCsvBatch($batchName, $rows, $currency);

      // If it already exists in Intacct, then check the totals match so it can be closed.
      $exists = $this->getExistingJournal($this->batchName);
      if ($exists) {
        $existingId = (string) ($exists['ia::result'][0]['id'] ?? '');
        $this->validateExistingBatch($existingId, $this->batchName);
        continue;
      }

      $postingDate = \DateTime::createFromFormat('m/d/Y', $first['DATE'])
        ?: \DateTime::createFromFormat('n/j/Y', $first['DATE']);

      if (!$postingDate) {
        throw new \CRM_Core_Exception('Bad DATE format: ' . (string) ($first['DATE'] ?? '') . ' for batch ' . $batchName);
      }

      $entry = [
        'glJournal' => ['id' => $first['JOURNAL']],
        'postingDate' => $postingDate->format('Y-m-d'),
        'description' => $this->batchDescriptionPrefix . ' ' . $this->batches[$batchName]['currency'] . ' ' . $first['DESCRIPTION'] ?: null,
        'state'       => 'draft',
        'referenceNumber' => $batchName,
        'lines' => [],
      ];

      foreach ($rows as $row) {
        $debitAmount  = (string) ($row['DEBIT'] ?? '0');
        $creditAmount = (string) ($row['CREDIT'] ?? '0');

        $debitMoney  = Money::of($debitAmount, $currency, null, RoundingMode::HalfUp);
        $creditMoney = Money::of($creditAmount, $currency, null, RoundingMode::HalfUp);

        $transactionType = !$debitMoney->isZero() ? 'debit' : 'credit';
        $transactionMoney = !$debitMoney->isZero() ? $debitMoney : $creditMoney;

        $line = [
          'txnType'   => $transactionType,
          'txnAmount' => (string) $transactionMoney->getAmount(),
          'glAccount' => ['id' => (string) $row['ACCT_NO']],
          'documentId'=> substr($row['DOCUMENT'] ?: '', 0, 30),
          'currency' => [
            'baseCurrency' => 'USD',
            'txnCurrency' => $currency,
            'exchangeRateDate' => $this->getExchangeRateDate($row, $postingDate, $batchName),
            'exchangeRateTypeId' => 'Intacct Daily Rate',
          ],
          'description' => $row['MEMO'] ?: ($row['DESCRIPTION'] ?: null),
          'dimensions' => array_filter([
            'location'   => !empty($row['LOCATION_ID']) ? ['id' => $row['LOCATION_ID']] : null,
            'department' => !empty($row['DEPT_ID'])     ? ['id' => $row['DEPT_ID']]     : null,
            'vendor'     => !empty($row['GLENTRY_VENDORID']) ? ['id' => $row['GLENTRY_VENDORID']] : null,
            'project'    => !empty($row['GLENTRY_PROJECTID']) ? ['id' => $row['GLENTRY_PROJECTID']] : null,
            'nsp::funding' => ['key' => $this->getFundingKey((string) ($row['GLDIMFUNDING'] ?? ''), $batchName)],
          ]),
        ];

        $entry['lines'][] = $line;
      }

      // Defensive: Intacct requires >= 2 lines
      if (count($entry['lines']) < 2) {
        throw new \CRM_Core_Exception("Batch {$batchName} has fewer than 2 lines - cannot create a journal entry");
      }

      $this->batches[$batchName]['journal_entry'] = $entry;
    }
  }

  /**
   * The line's EXCH_RATE_DATE, as Y-m-d - the posting date where it's empty.
   *
   * It can be earlier than the posting date - see
   * FinanceConstants::CONTRIBUTION_DATE_EXCHANGE_RATE_GATEWAYS.
   *
   * @throws \CRM_Core_Exception
   */
  private function getExchangeRateDate(array $row, \DateTime $postingDate, string $batchName): string {
    $value = (string) ($row['EXCH_RATE_DATE'] ?? '');
    if ($value === '') {
      return $postingDate->format('Y-m-d');
    }
    $date = \DateTime::createFromFormat('m/d/Y', $value) ?: \DateTime::createFromFormat('n/j/Y', $value);
    if (!$date) {
      throw new \CRM_Core_Exception('Bad EXCH_RATE_DATE format: ' . $value . ' for batch ' . $batchName);
    }
    return $date->format('Y-m-d');
  }

  /**
   * Get the Intacct funding dimension key for a GLDIMFUNDING label.
   *
   * @throws \CRM_Core_Exception
   */
  private function getFundingKey(string $funding, string $batchName): string {
    if (!isset(FinanceConstants::FUNDING_DIMENSION_KEYS[$funding])) {
      throw new \CRM_Core_Exception("Batch {$batchName} has unknown GLDIMFUNDING '{$funding}'");
    }
    return (string) FinanceConstants::FUNDING_DIMENSION_KEYS[$funding];
  }

  /**
   * Validate a CSV batch before attempting to POST.
   *
   * Rules:
   * - At least 2 lines
   * - Every row has an ACCT_NO
   * - Exactly one of DEBIT or CREDIT populated per row
   * - Batch is balanced (debit == credit)
   *
   * @param string $batchName
   * @param array $rows
   * @param string $currency
   * @return array{debit:Money,credit:Money,net:Money}
   * @throws MoneyMismatchException
   * @throws \CRM_Core_Exception|UnknownCurrencyException
   */
  protected function validateCsvBatch(string $batchName, array $rows, string $currency): array {
    if (count($rows) < 2) {
      throw new \CRM_Core_Exception("Batch {$batchName} has fewer than 2 lines");
    }

    $debit  = Money::zero($currency);
    $credit = Money::zero($currency);
    $settledAmount = Money::zero($currency);
    foreach ($rows as $rowIndex => $row) {
      $lineNo = (string) ($row['LINE_NO'] ?? ($rowIndex + 1));
      if (trim((string) ($row['ACCT_NO'] ?? '')) === '') {
        // Eg. a contribution with no GL code - adyen_1301_USD lost its line in Intacct.
        throw new \CRM_Core_Exception("Batch {$batchName} line {$lineNo} has no ACCT_NO");
      }
      $debitAmount  = (string) ($row['DEBIT'] ?? '0');
      $creditAmount = (string) ($row['CREDIT'] ?? '0');

      $debitMoney  = Money::of($debitAmount, $currency, null, RoundingMode::HalfUp);
      $creditMoney = Money::of($creditAmount, $currency, null, RoundingMode::HalfUp);

      $hasDebit  = !$debitMoney->isZero();
      $hasCredit = !$creditMoney->isZero();

      if (($hasDebit && $hasCredit) || (!$hasDebit && !$hasCredit)) {
        throw new \CRM_Core_Exception(
          "Batch {$batchName} line {$lineNo} must have exactly one of DEBIT or CREDIT populated"
        );
      }

      $isContraJournal = $this->isContraJournal($row['ACCT_NO']);
      if ($hasDebit) {
        $debit = $debit->plus($debitMoney);
        if ($isContraJournal) {
          $settledAmount = $settledAmount->plus($debitMoney);
        }
      }
      else {
        $credit = $credit->plus($creditMoney);
        if ($isContraJournal) {
          $settledAmount = $settledAmount->minus($creditAmount);
        }
      }
    }

    if (!$debit->isEqualTo($credit)) {
      throw new \CRM_Core_Exception(
        "Batch {$batchName} is not balanced. Debit " . (string) $debit->getAmount() .
        " does not equal Credit " . (string) $credit->getAmount() .
        " (currency " . $currency . ")"
      );
    }

    $this->log("Batch {$batchName} is balanced", $batchName);
    return [
      'debit'  => $debit,
      'credit' => $credit,
      'net'    => $credit->minus($debit),
      'settled' => $settledAmount,
    ];
  }

  /**
   * Get existing journal-entry by referenceNumber.
   *
   * @return array|false
   * @throws GuzzleException
   */
  protected function getExistingJournal($batchName): array|false {
    $resp = $this->getApiClient()->post('services/core/query', [
      'json' => [
        'object' => 'general-ledger/journal-entry',
        'fields' => ['id', 'referenceNumber', 'description', 'postingDate', 'state', 'webURL'],
        'filters' => [
          [
            '$eq' => [
              'referenceNumber' => $batchName,
            ],
          ],
        ],
      ],
    ]);
    $data = json_decode((string) $resp->getBody(), TRUE);
    $count = (int) ($data['ia::meta']['totalCount'] ?? 0);
    if ($count) {
      $id = $this->batches[$batchName]['remote_journal_id'] = $data['ia::result'][0]['id'];
      $this->batches[$batchName]['url'] = $data['ia::result'][0]['webURL'];
      $this->log('url for the journal is ' . $this->batches[$batchName]['url'], $batchName);
      $details = $this->getRemoteJournalDetails($id);
      // The first line's rate. Lines on different EXCH_RATE_DATEs (non-USD
      // CC&K) have different rates - the USD totals below sum each line's own.
      $this->batches[$batchName]['exchange_rate'] = $details['lines'][0]['currency']['exchangeRate'];
      $currency = $details['lines'][0]['currency']['txnCurrency'];
      $this->batches[$batchName]['txn_number'] = $this->getRemoteJournalDetails($id)['txnNumber'];
      if ($currency !== 'USD') {
        $usdDebit = Money::zero('USD');
        $usdCredit = Money::zero('USD');
        foreach ($details['lines'] as $line) {
          if ($line['txnType'] === 'credit' && $this->isContraJournal($line['glAccount']['id'])) {
            $usdCredit = $usdCredit->plus($line['baseAmount']);
          }
          if ($line['txnType'] === 'debit' && $this->isContraJournal($line['glAccount']['id'])) {
            $usdDebit = $usdDebit->plus($line['baseAmount']);
          }
        }
        // credit / debit / debit / credit .... dunno tbd but we will get there. Only used for output to email/ screen.
        $this->batches[$batchName]['usd_credit'] = (string) $usdDebit->getAmount();
        $this->batches[$batchName]['usd_debit'] = (string) $usdCredit->getAmount();
        $this->batches[$batchName]['usd_journal_total'] = (string) $usdCredit->plus($usdDebit);
      }
    }
    else {
      $this->log('No existing journal found ', $batchName);
    }

    return $count > 0 ? $data : false;
  }

  /**
   * Query JE lines by journalEntry.id.
   *
   * @throws GuzzleException
   */
  protected function getJournalEntryLines(string $journalEntryId): array {
    $resp = $this->getApiClient()->post('services/core/query', [
      'json' => [
        'object' => 'general-ledger/journal-entry-line',
        'fields' => ['id', 'txnType', 'txnAmount', 'journalEntry.id'],
        'filters' => [
          [
            '$eq' => [
              'journalEntry.id' => $journalEntryId,
            ],
          ],
        ],
      ],
    ]);

    $data = json_decode((string) $resp->getBody(), TRUE);
    return $data['ia::result'] ?? [];
  }

  /**
   * Sum Intacct JE lines into debit/credit/net totals.
   *
   * @return array{debit:Money,credit:Money,net:Money}
   */
  protected function sumIntacctLinesMoney(array $lines, string $currency): array {
    $debit  = Money::zero($currency);
    $credit = Money::zero($currency);

    foreach ($lines as $line) {
      $transactionType = strtolower((string) ($line['txnType'] ?? ''));
      $amount          = (string) ($line['txnAmount'] ?? '0');

      if ($amount === '0' || $amount === '0.00' || $amount === '') {
        continue;
      }

      $money = Money::of($amount, $currency, null, RoundingMode::HalfUp);

      if ($transactionType === 'debit') {
        $debit = $debit->plus($money);
      }
      elseif ($transactionType === 'credit') {
        $credit = $credit->plus($money);
      }
    }

    return [
      'debit'  => $debit,
      'credit' => $credit,
      'net'    => $credit->minus($debit),
    ];
  }

  /**
   * Exact match comparison (no tolerance).
   */
  protected function totalsMatchMoney(array $csvTotals, array $intacctTotals): bool {
    return
      $csvTotals['debit']->isEqualTo($intacctTotals['debit']) &&
      $csvTotals['credit']->isEqualTo($intacctTotals['credit']) &&
      $csvTotals['net']->isEqualTo($intacctTotals['net']);
  }

  private function log(string $string, $batchName): void {
    $this->log[$batchName][] = date('Y-m-d-H-i-s') . ' ' . $string;
    \Civi::log('finance_integration')->info($string);
  }

  protected function throwIfNotInAllowedFolder(string $csvFile): void {
    foreach (\Civi::settings()->get('intacct_allowed_upload_folders') as $folder) {
      if (\CRM_Utils_File::isChildPath($folder, $csvFile)) {
        return;
      }
    }
    throw new \CRM_Core_Exception(
      "The csv file '$csvFile' is not in one of the allowed folders. " .
      'Please check intacct_allowed_upload_folders in CiviCRM settings'
    );
  }

  /**
   * @param string $existingId
   * @param string $batchName

   * @throws GuzzleException
   * @throws \CRM_Core_Exception
   */
  protected function validateExistingBatch(string $existingId, string $batchName): void {
    if ($existingId === '') {
      throw new \CRM_Core_Exception("Found existing journal for {$batchName} but missing id");
    }
    $csvTotals = $this->batches[$batchName]['csvTotals'];
    $currency = $this->batches[$batchName]['currency'];
    $existingLines = $this->getJournalEntryLines($existingId);
    $intacctTotals = $this->sumIntacctLinesMoney($existingLines, $currency);
    if ($this->totalsMatchMoney($csvTotals, $intacctTotals)) {
      // already posted and matches -> skip
      $this->batches[$batchName]['status'] = 'Valid Remotely';
      $this->log($batchName . ' exists in Intacct and the total in Intacct is correct - it is ready to close', $batchName);
      $this->recordBatchResult($batchName);
      return;
    }

    throw new JournalMismatchException(
      'Existing Intacct journal does not match CSV totals for referenceNumber ' .
      $batchName .
      '. CSV debit/credit/net = ' .
      (string) $csvTotals['debit']->getAmount() . ' / ' .
      (string) $csvTotals['credit']->getAmount() . ' / ' .
      (string) $csvTotals['net']->getAmount() .
      '; Intacct debit/credit/net = ' .
      (string) $intacctTotals['debit']->getAmount() . ' / ' .
      (string) $intacctTotals['credit']->getAmount() . ' / ' .
      (string) $intacctTotals['net']->getAmount()
    );
  }

  /**
   * Write onto its CiviCRM Batch what Intacct told us about this journal,
   * once it's confirmed valid, & save it as the batch's BatchJournal of
   * that type. Does nothing if setCiviBatchName() wasn't called.
   * Only fields this call actually learns belong here - deciding
   * the batch's overall status, and recording what the generator worked
   * out for itself, are both the caller's job.
   */
  private function recordBatchResult(string $batchName): void {
    if ($this->civiBatchName === NULL) {
      return;
    }
    $values = [
      'batch_data.exchange_rate' => $this->batches[$batchName]['exchange_rate'] ?? 1,
      'batch_data.exchange_rate_source' => 'Intacct',
    ];
    $batchID = Batch::update(FALSE)
      ->addWhere('name', '=', $this->civiBatchName)
      ->setValues($values + $this->getTemporaryFields($batchName))
      ->execute()->first()['id'] ?? NULL;
    if ($batchID && $this->journalType !== NULL) {
      // A re-push confirms an existing journal again - keep when it was first confirmed.
      $existing = BatchJournal::get(FALSE)
        ->addSelect('id', 'confirmed_date')
        ->addWhere('batch_id', '=', $batchID)
        ->addWhere('journal_type', '=', $this->journalType)
        ->execute()->first();
      BatchJournal::save(FALSE)
        ->addRecord([
          'id' => $existing['id'] ?? NULL,
          'batch_id' => $batchID,
          'journal_type' => $this->journalType,
          'instance' => $this->instance === 'endowment' ? 'endowment' : 'foundation',
          'suffix' => str_starts_with($this->batchName, $this->civiBatchName) ? mb_substr($this->batchName, mb_strlen($this->civiBatchName)) : '',
          'remote_identifier' => $this->batches[$batchName]['txn_number'] ?? NULL,
          'remote_url' => $this->batches[$batchName]['url'] ?? NULL,
          'exchange_rate' => $this->batches[$batchName]['exchange_rate'] ?? 1,
          'confirmed_date' => $existing['confirmed_date'] ?? date('Y-m-d H:i:s'),
        ])
        ->execute();
    }
  }

  /**
   * The batch_data.remote_url_X / remote_identifier_X pair for this journal.
   *
   * Temporary - BatchJournal replaces these, & they go along with the fields
   * once Analytics have updated to use it. Journal types added since
   * BatchJournal have none.
   */
  private function getTemporaryFields(string $batchName): array {
    $isEndowment = $this->instance === 'endowment';
    $fieldSuffix = match ($this->journalType) {
      'primary_journal', 'foundation_from_endowment', 'endowment_from_foundation' => $isEndowment ? 'endowment_instance' : 'foundation',
      'foundation_to_endowment' => 'to_endowment',
      'endowment_to_foundation' => 'to_foundation',
      default => NULL,
    };
    if ($fieldSuffix === NULL) {
      return [];
    }
    return [
      'batch_data.remote_url_' . $fieldSuffix => $this->batches[$batchName]['url'] ?? NULL,
      'batch_data.remote_identifier_' . $fieldSuffix => $this->batches[$batchName]['txn_number'] ?? NULL,
    ];
  }

  /**
   * Is the row a contra journal.
   *
   * Ie is this a row being used to balance against a debit or credit.
   *
   * In practice the sum of these rows adds up to the sum of the amount in the batch
   * (taking debits & credits into account) and it is the reverse of the sum of
   * all the other rows.
   *
   * @param string|int $ACCT_NO
   * @return bool
   */
  public function isContraJournal($ACCT_NO): bool {
    return $ACCT_NO === '11250';
  }

  /**
   * @param int $id
   * @return array
   * @throws GuzzleException
   * @throws \CRM_Core_Exception
   */
  public function getRemoteJournalDetails(int $id): array {
    if (!isset($this->detailedData[$id])) {
      $detailedData = json_decode((string) $this->getApiClient()->get("objects/general-ledger/journal-entry/$id")->getBody(), true);
      $this->detailedData[$id] = $detailedData['ia::result'];
    }
    return $this->detailedData[$id];
  }

}
