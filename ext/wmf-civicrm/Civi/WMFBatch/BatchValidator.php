<?php

namespace Civi\WMFBatch;

use Brick\Money\Money;
use Civi\Api4\Batch;
use Civi\Api4\BatchFinancialBreakdown;
use Civi\Api4\Contribution;
use Civi\Api4\CustomValue;

/**
 * Checks one settlement batch's journal rows add up to its settled totals,
 * & records the outcome on the batch.
 *
 * @see https://wikitech.wikimedia.org/wiki/Fundraising/Data_and_flow/Intacct#Validation
 */
class BatchValidator {

  private array $batch;

  private ?JournalGenerator $journalGenerator;

  /**
   * Log lines, for the caller to pass on - see getLog().
   */
  private array $log = [];

  private bool $isValid = FALSE;

  /**
   * @param array $batch
   * @param \Civi\WMFBatch\JournalGenerator|null $journalGenerator
   *   The batch's generator, if the caller already has one.
   */
  public function __construct(array $batch, ?JournalGenerator $journalGenerator = NULL) {
    $this->batch = $batch;
    $this->journalGenerator = $journalGenerator;
  }

  /**
   * The batch's JournalGenerator - created if one wasn't passed in.
   */
  public function getJournalGenerator(): JournalGenerator {
    $this->journalGenerator ??= new JournalGenerator($this->batch);
    return $this->journalGenerator;
  }

  public function getLog(): array {
    return $this->log;
  }

  public function isValid(): bool {
    return $this->isValid;
  }

  /**
   * The batch's status after validation.
   */
  public function getStatus(): string {
    return $this->batch['status_id:name'];
  }

  /**
   * @param array $journalRows
   *   The batch's journal rows - passed in so the rows validated are the
   *   ones the caller exports.
   *
   * @return array
   * @throws \Brick\Money\Exception\MoneyMismatchException
   * @throws \CRM_Core_Exception
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  public function validate(array $journalRows): array {
    $batch = $this->batch;
    $debit = $credit = $feeDebit = $feeCredit = Money::zero($batch['batch_data.settlement_currency']);
    $count = 0;
    foreach ($journalRows as $row) {
      $isFee = $this->getJournalGenerator()->isFee($row);
      $rowCount = (int) $row['item_count'];
      if (!$isFee) {
        $count += $rowCount;
      }
      if (in_array($row['row_type'], ['invoice_fee', 'adjustment'], TRUE)) {
        // These are the fee-only rows. Include them in the count
        // as they are in the batch count...
        $count += $rowCount;
      }
      if ($isFee) {
        $feeDebit = $feeDebit->plus($row['DEBIT'] ?: 0);
        $feeCredit = $feeCredit->plus($row['CREDIT'] ?: 0);
      }
      else {
        $debit = $debit->plus($row['DEBIT'] ?: 0);
        $credit = $credit->plus($row['CREDIT'] ?: 0);
      }
    }
    $result = [];

    $result['totals'] = [
      'debit' => (string) $debit->getAmount(),
      'credit' => (string) $credit->getAmount(),
      'fee_debit' => (string) $feeDebit->getAmount(),
      'fee_credit' => (string) $feeCredit->getAmount(),
      'fee' => (string) $feeDebit->minus($feeCredit)->getAmount(),
      'settled' => (string) $credit->minus($debit)->minus($feeDebit)->plus($feeCredit)->getAmount(),
      'count' => $count,
    ];
    $result['expected'] = [
      'count' => $batch['item_count'],
      'credit' => round($batch['batch_data.settled_donation_amount'] ?? 0, 2),
      'debit' => round($batch['batch_data.settled_reversal_amount'] ?? 0, 2),
      'fee' => $batch['batch_data.settled_fee_amount'],
      'settled' => round($batch['batch_data.settled_net_amount'] ?? 0, 2),
    ];
    $result['validation'] = [
      'count' => $result['expected']['count'] - $result['totals']['count'],
      'credit' => $result['expected']['credit'] - $result['totals']['credit'],
      'debit' => $result['expected']['debit'] + $result['totals']['debit'],
      'fee' => $result['expected']['fee'] + $result['totals']['fee'],
      'settled' => $result['expected']['settled'] - $result['totals']['settled'],
    ];
    $this->adjustManualBatchSecondaryTotals($result);
    $glCodeCheck = $this->checkGLCodes($journalRows);
    $result['gl_code_discrepancies'] = $glCodeCheck['discrepancies'];
    $result['gl_code_adjustments'] = $glCodeCheck['adjustments'];
    $this->isValid = empty(array_filter($result['validation'])) && empty($result['gl_code_discrepancies']);
    $result['is_valid'] = $this->isValid;
    $adjustmentSummary = $this->describeAdjustments($result['gl_code_adjustments']);
    $this->log($batch['name'] . ' ' . ($this->isValid ? 'has valid totals' : ' has a discrepancy '));
    if ($this->isValid) {
      $update = Batch::update(FALSE)
        ->addValue('batch_data.last_attempted_validation_date', gmdate('Y-m-d H:i:s'))
        ->addValue('batch_data.last_discrepancy', 0)
        ->addValue('batch_data.last_successful_validation_date', gmdate('Y-m-d H:i:s'))
        ->addWhere('id', '=', $batch['id']);
      if (in_array($batch['status_id:name'], ['total_verified', 'needs_attention'], TRUE)
        && !empty($batch['batch_data.last_successful_total_verification_date'])
      ) {
        $update->addValue('status_id:name', 'validated');
        $this->batch['status_id:name'] = 'validated';
      }
      $update->execute();
      $this->log($batch['name'] . ' has been validated');
      if ($adjustmentSummary && !$this->isAllAdjustmentsComplete($result['gl_code_adjustments'])) {
        $result['explanation'] = $adjustmentSummary;
        $this->log($batch['name'] . ': ' . $adjustmentSummary);
      }
    }
    else {
      $isSettlementDiscrepancy = (bool) array_filter($result['validation']);
      $result['explanation'] = trim(BatchDiscrepancyExplainer::explain($result['validation'], $batch['batch_data.settlement_currency'])
        . ($result['gl_code_discrepancies'] ? ' The amounts per GL code & fund no longer match what was journaled (' . implode(', ', array_keys($result['gl_code_discrepancies'])) . ').' : '')
        . ($adjustmentSummary ? ' ' . $adjustmentSummary : '')
        // The audit file can only explain settlement discrepancies.
        . ($isSettlementDiscrepancy ? ' ' . $this->getFilesToCheck() : ''));
      $this->log($batch['name'] . ': ' . $result['explanation']);
      foreach (array_filter($result['validation']) as $key => $value) {
        if ($key !== 'count') {
          $value = \Civi::format()->money($value, $batch['batch_data.settlement_currency']);
        }
        $this->log($key . " has discrepancy of $value (expected {$result['expected'][$key]}, actual {$result['totals'][$key]} ). Batch needs attention");
      }
      foreach ($result['gl_code_discrepancies'] as $glCodeAndFund => $amounts) {
        $this->log("$glCodeAndFund journaled {$amounts['journaled']}, in the exported file {$amounts['exported']}, with adjustments {$amounts['adjusted']}, now {$amounts['current']}. Batch needs attention");
      }
      $this->batch['status_id:name'] = 'needs_attention';
      Batch::update(FALSE)
        ->addValue('batch_data.last_attempted_validation_date', gmdate('Y-m-d H:i:s'))
        ->addValue('batch_data.last_discrepancy', $result['validation']['settled'])
        ->addValue('status_id:name', 'needs_attention')
        ->addWhere('id', '=', $batch['id'])
        ->execute();
    }
    $this->warnOfFundDesignationMismatches($result);
    return $result;
  }

  /**
   * Warn of contributions whose financial type (where the money goes) doesn't
   * match the Donor Specified fund (where the donor said it should go).
   *
   * The financial type drives the journals, so it needs correcting - this
   * doesn't make the batch invalid.
   */
  private function warnOfFundDesignationMismatches(array &$result): void {
    $mismatches = Contribution::get(FALSE)
      ->addSelect('id', 'financial_type_id:name', 'Gift_Data.Donor_Specified')
      ->addClause('OR',
        ['contribution_settlement.settlement_batch_reference', '=', $this->batch['name']],
        ['contribution_settlement.settlement_batch_reversal_reference', '=', $this->batch['name']]
      )
      ->addClause('OR',
        ['AND', [['financial_type_id:name', '=', 'Endowment Gift'], ['Gift_Data.Donor_Specified', '=', FinanceConstants::DONOR_SPECIFIED_FOUNDATION]]],
        ['AND', [['financial_type_id:name', '!=', 'Endowment Gift'], ['Gift_Data.Donor_Specified', '=', FinanceConstants::DONOR_SPECIFIED_ENDOWMENT_FUND]]]
      )
      ->execute();
    $result['fund_designation_mismatches'] = [];
    foreach ($mismatches as $contribution) {
      $result['fund_designation_mismatches'][$contribution['id']] = $contribution['Gift_Data.Donor_Specified'] === FinanceConstants::DONOR_SPECIFIED_FOUNDATION
        ? 'Endowment Gift, but the donor specified the foundation'
        : $contribution['financial_type_id:name'] . ', but the donor specified the endowment';
    }
    if (!$result['fund_designation_mismatches']) {
      return;
    }
    $message = 'The financial type does not match Donor Specified for contribution(s) '
      . implode(', ', array_keys($result['fund_designation_mismatches']))
      . ' - correct the financial type to journal them to the right entity.';
    $result['explanation'] = trim(($result['explanation'] ?? '') . ' ' . $message);
    $this->log($this->batch['name'] . ': ' . $message);
    \Civi::log('wmf')->alert('{subject} {message}', [
      'subject' => $this->batch['name'] . ' has contributions whose financial type does not match Donor Specified',
      'message' => $message,
      'batch' => $this->batch['name'],
      'mismatches' => $result['fund_designation_mismatches'],
    ]);
  }

  /**
   * For a finalised batch, compare per GL code & fund the BatchFinancialBreakdown
   * recorded at export, the final details file & what the batch would journal
   * now - allowing for the batch's financial adjustments.
   *
   * Batches that aren't finalised, or were exported before breakdowns were
   * recorded, have nothing to compare with.
   *
   * @return array
   *   - discrepancies: keyed by e.g. '43481 annual_fund', with the 'journaled',
   *     'exported', 'adjusted' (journaled plus adjustments) & 'current'
   *     amounts, wherever journaled & exported, or adjusted & current, differ
   *   - adjustments: the batch's adjustments - see getAdjustments()
   *
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\Exception
   */
  private function checkGLCodes(array $journalRows): array {
    $journalGenerator = $this->getJournalGenerator();
    if (!file_exists($journalGenerator->getFilePath('primary_journal')) || !file_exists($journalGenerator->getFilePath('details')) || !$journalGenerator->hasRemoteJournal()) {
      return ['discrepancies' => [], 'adjustments' => []];
    }
    $journaled = [];
    foreach (BatchFinancialBreakdown::get(FALSE)->addWhere('batch_id', '=', $this->batch['id'])->execute() as $row) {
      $key = JournalGenerator::getBreakdownKey($row['gl_code'], (bool) $row['is_endowment'], (bool) $row['is_board_designated']);
      $journaled[$key] = ($journaled[$key] ?? 0) + $row['amount'];
    }
    if (!$journaled) {
      return ['discrepancies' => [], 'adjustments' => []];
    }
    try {
      $exported = $journalGenerator->getExportedAccountTotals();
    }
    catch (\Exception $e) {
      $this->log($this->batch['name'] . ' GL codes not checked - the exported details file could not be read: ' . $e->getMessage());
      return ['discrepancies' => [], 'adjustments' => []];
    }
    $adjustments = $this->getAdjustments();
    $current = [];
    foreach ($journalGenerator->getBreakdownTotals($journalRows) as $key => $totals) {
      $current[$key] = (float) (string) $totals['amount']->getAmount();
    }
    $adjusted = $journaled;
    foreach ($adjustments as $adjustment) {
      $adjusted[$adjustment['from']] = ($adjusted[$adjustment['from']] ?? 0) - $adjustment['amount'];
      $adjusted[$adjustment['to']] = ($adjusted[$adjustment['to']] ?? 0) + $adjustment['amount'];
    }
    $discrepancies = [];
    foreach (array_keys($journaled + $exported + $adjusted + $current) as $key) {
      // + 0.0 turns a rounded -0.0 into 0.0, which compare equal as strings.
      $amounts = [
        'journaled' => round($journaled[$key] ?? 0, 2) + 0.0,
        'exported' => round($exported[$key] ?? 0, 2) + 0.0,
        'adjusted' => round($adjusted[$key] ?? 0, 2) + 0.0,
        'current' => round($current[$key] ?? 0, 2) + 0.0,
      ];
      if ($amounts['journaled'] !== $amounts['exported'] || $amounts['adjusted'] !== $amounts['current']) {
        $discrepancies[$key] = $amounts;
      }
    }
    return ['discrepancies' => $discrepancies, 'adjustments' => $adjustments];
  }

  /**
   * The batch's financial adjustments, other than cancelled ones - all of
   * which will be journaled, so a change that was changed back needs both.
   *
   * @return array[]
   *   Each with id, contribution_id, from & to (e.g. '43481 annual_fund'),
   *   amount (the contribution's donations less refunds in the exported
   *   file) & status.
   *
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\Exception
   */
  private function getAdjustments(): array {
    $rows = (array) CustomValue::get('FinancialDataAdjustment', FALSE)
      ->addSelect('id', 'entity_id', 'gl_code_before', 'gl_code_after', 'is_endowment_before', 'is_endowment_after', 'fund_designation_basis_before', 'fund_designation_basis_after', 'status')
      ->addWhere('original_batch', '=', $this->batch['name'])
      ->addWhere('status', '!=', 'cancelled')
      ->addOrderBy('id')
      ->execute();
    if (!$rows) {
      return [];
    }
    $journalGenerator = $this->getJournalGenerator();
    $exportedAccounts = $journalGenerator->getExportedContributionAccounts();
    $adjustments = [];
    foreach ($rows as $row) {
      $contributionID = $row['entity_id'];
      $exported = $exportedAccounts[$contributionID] ?? [];
      // gl_code_* hold Gift_Data.gl_code, e.g. 'GL43481'. Exported
      // contributions have one, but it can be cleared (recording no
      // adjustment) & later set - that adjustment has no GL code before, so
      // starts from the account in the exported file.
      $from = empty($row['gl_code_before'])
        ? ($exported['account'] ?? '')
        : JournalGenerator::getBreakdownKey(mb_substr($row['gl_code_before'], 2), !empty($row['is_endowment_before']), JournalGenerator::isBoardDesignatedBasis($row['fund_designation_basis_before']));
      $adjustments[] = [
        'id' => $row['id'],
        'contribution_id' => $contributionID,
        'from' => $from,
        'to' => JournalGenerator::getBreakdownKey(mb_substr((string) $row['gl_code_after'], 2), !empty($row['is_endowment_after']), JournalGenerator::isBoardDesignatedBasis($row['fund_designation_basis_after'])),
        'amount' => $exported['amount'] ?? 0,
        'status' => $row['status'],
      ];
    }
    return $adjustments;
  }

  private function isAllAdjustmentsComplete(array $adjustments): bool {
    foreach ($adjustments as $adjustment) {
      if ($adjustment['status'] !== 'complete') {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Say how many adjustments there are, by status - e.g. so stalled ones can
   * be spotted.
   */
  private function describeAdjustments(array $adjustments): string {
    if (!$adjustments) {
      return '';
    }
    $counts = [];
    foreach ($adjustments as $adjustment) {
      $counts[$adjustment['status']] = ($counts[$adjustment['status']] ?? 0) + 1;
    }
    $byStatus = [];
    foreach ($counts as $status => $count) {
      $byStatus[] = "$count $status";
    }
    return 'Financial adjustments: ' . count($adjustments) . ' (' . implode(', ', $byStatus) . ').';
  }

  /**
   * Name the audit file(s) to check a failing batch against, where the gateway's processor implements getFilesForSettlementBatch().
   *
   * @throws \CRM_Core_Exception
   */
  private function getFilesToCheck(): string {
    $gateway = $this->getJournalGenerator()->getAuditGateway();
    $class = '\Civi\WMFAudit\\' . ucfirst($gateway) . 'AuditProcessor';
    // Gateway accounts with their own incoming directory (e.g. paypalfrup) aren't in the processor's default directories.
    if ($gateway !== $this->getJournalGenerator()->getGatewayAccountName() || !class_exists($class)) {
      return '';
    }
    try {
      $files = (new $class(['file_limit' => NULL]))->getFilesForSettlementBatch($this->batch['name']);
    }
    catch (\CRM_Core_Exception $e) {
      // e.g. audit directory not configured.
      return '';
    }
    if (!$files) {
      return '';
    }
    if (empty($files['primary'])) {
      return 'No audit file was found for this batch in the incoming or completed directories.';
    }
    return 'Batch file: ' . implode(', ', $files['primary']) . '.';
  }

  /**
   * For manually entered batches (engage & the Finance Spreadsheet import
   * gateways), trust our per-contribution count/fee/donation
   * breakdown over the batch's entered figures whenever the net settled amount
   * (and reversals) already reconcile.
   *
   * The entered item count and fee/donation split can drift from CiviCRM's
   * per-contribution data - e.g. staff split one check or transfer into
   * several contributions, or a fee is entered per-contribution but not at
   * the batch level because it is not known at that point.
   *
   * @param array $result modified in place - 'expected'/'validation' are
   *   zeroed for whatever got corrected, and the Batch record is updated to
   *   match, when the net settled amount and reversals already reconcile.
   * @return void
   * @throws \CRM_Core_Exception
   */
  private function adjustManualBatchSecondaryTotals(array &$result): void {
    $auditGateway = $this->getJournalGenerator()->getAuditGateway();
    if (!in_array($auditGateway, ['engage', 'ach', 'wire', 'bankcheck', 'citibank', 'cck', 'boa'], TRUE)) {
      return;
    }
    $mustBalance = array_filter([
      'debit' => $result['validation']['debit'],
      'settled' => $result['validation']['settled'],
    ]);
    $toCorrect = array_filter([
      'count' => $result['validation']['count'],
      'credit' => $result['validation']['credit'],
      'fee' => $result['validation']['fee'],
    ]);
    if (empty($mustBalance) && !empty($toCorrect)) {
      Batch::update(FALSE)
        ->addValue('item_count', $result['totals']['count'])
        ->addValue('batch_data.settled_donation_amount', $result['totals']['credit'])
        // settled_fee_amount is stored as a negative value; totals['fee'] is its
        // positive mirror (see validation['fee'] = expected['fee'] + totals['fee']).
        ->addValue('batch_data.settled_fee_amount', -$result['totals']['fee'])
        ->addWhere('id', '=', $this->batch['id'])
        ->execute();
      $this->log($this->batch['name'] . ' item count, fee and/or donation amount corrected to the per-contribution totals (net settled amount already reconciled): ' . implode(', ', array_keys($toCorrect)));
      foreach (array_keys($toCorrect) as $key) {
        $result['expected'][$key] = $result['totals'][$key];
        $result['validation'][$key] = 0;
      }
    }
  }

  private function log(string $message): void {
    $this->log[] = date('Y-m-d-H-i-s') . ' ' . $message;
    \Civi::log('finance_integration')->info($message);
  }

}
