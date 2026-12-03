<?php

namespace Civi\WMFBatch;

use Brick\Money\Money;
use Civi\Api4\Batch;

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
    $this->isValid = empty(array_filter($result['validation']));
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
    }
    else {
      $result['explanation'] = trim(BatchDiscrepancyExplainer::explain($result['validation'], $batch['batch_data.settlement_currency']) . ' ' . $this->getFilesToCheck());
      $this->log($batch['name'] . ': ' . $result['explanation']);
      foreach (array_filter($result['validation']) as $key => $value) {
        if ($key !== 'count') {
          $value = \Civi::format()->money($value, $batch['batch_data.settlement_currency']);
        }
        $this->log($key . " has discrepancy of $value (expected {$result['expected'][$key]}, actual {$result['totals'][$key]} ). Batch needs attention");
        $this->batch['status_id:name'] = 'needs_attention';
        Batch::update(FALSE)
          ->addValue('batch_data.last_attempted_validation_date', gmdate('Y-m-d H:i:s'))
          ->addValue('batch_data.last_discrepancy', $result['validation']['settled'])
          ->addValue('status_id:name', 'needs_attention')
          ->addWhere('id', '=', $batch['id'])
          ->execute();
      }
    }
    return $result;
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
