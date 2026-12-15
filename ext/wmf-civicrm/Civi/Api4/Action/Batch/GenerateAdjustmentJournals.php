<?php

namespace Civi\Api4\Action\Batch;

use Brick\Money\Money;
use Civi\Api4\Batch;
use Civi\Api4\BatchFinancialBreakdown;
use Civi\Api4\CustomValue;
use Civi\Api4\GatewayAccount;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\WMFBatch\FinanceConstants;
use Civi\WMFBatch\JournalGenerator;

/**
 * Output csv files for the journals to send to Intacct when a contribution's
 * coding changes.
 *
 * A change to one of the following will trigger an adjustment journal:
 * - gl_code
 * - destination (Foundation or Endowment)
 * - (In progress) whether an endowment gift is designated to the endowment
 *   by the board or by the donor - if the board designates it, the
 *   Foundation records a grant expense.
 *
 * Generally these changes are corrections based on new information that
 * might not have been available during the initial coding (e.g. a late
 * notification of the donor's intent). Corrections can also come from
 * contact merges, as major gift considerations could change as a result of
 * a merge.
 *
 * Adjustment journals can do one or more of:
 * 1) reverse money from one gl_code and journal it to another.
 * 2) (In progress) reverse or journal the Foundation's grant expense.
 * 3) transfer money between the foundation and endowment - in this scenario
 *    there are journals against both entities.
 *
 * @method $this setName(string $name)
 */
class GenerateAdjustmentJournals extends AbstractAction {

  /**
   * The adjustment Batch.name to generate journals for.
   *
   * @var string
   *
   * @required
   */
  protected string $name;

  /**
   * @param Result $result
   *   One record: 'csv' in the shape Batch.pushToFinance takes, and the
   *   'rows' that were written.
   *
   * @throws \Brick\Money\Exception\UnknownCurrencyException
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\CannotInsertRecord
   * @throws \League\Csv\Exception
   */
  public function _run(Result $result): void {
    $batch = Batch::get(FALSE)
      ->addWhere('name', '=', $this->name)
      ->addWhere('mode_id:name', '=', 'Adjustment Batch')
      ->addSelect('*', 'batch_data.*')
      ->execute()->first();
    if (!$batch) {
      throw new \CRM_Core_Exception('No adjustment batch named ' . $this->name);
    }
    $adjustment = CustomValue::get('FinancialDataAdjustment', FALSE)
      ->addWhere('adjustment_batch_reference', '=', $this->name)
      ->execute()->first();
    if (!$adjustment) {
      throw new \CRM_Core_Exception('No adjustment is reserved against ' . $this->name);
    }
    // Copied from Gift_Data.gl_code, whose GL prefix the journals don't use.
    foreach (['gl_code_before', 'gl_code_after'] as $field) {
      $adjustment[$field] = substr($adjustment[$field], 2);
    }

    $journals = $this->getJournals($batch, $adjustment);
    $csvFiles = [];
    foreach ($journals as $journal) {
      $csvFiles[$journal['journal_type']] = [
        'file' => $this->write($journal['rows'], $journal['journal_type']),
        'is_journal' => TRUE,
        'instance' => $journal['instance'],
        'suffix' => $journal['suffix'],
        'journal_type' => $journal['journal_type'],
      ];
    }
    $this->recordFinancialBreakdown($batch, $adjustment);
    $result[] = ['csv' => $csvFiles, 'rows' => $journals];
  }

  /**
   * Record the move as BatchFinancialBreakdown rows - the old GL code & fund
   * reversed, the new one booked - so the original batch's rows plus these
   * give the current split.
   *
   * @param array $batch
   * @param array $adjustment
   *
   * @throws \Brick\Money\Exception\UnknownCurrencyException
   * @throws \CRM_Core_Exception
   */
  private function recordFinancialBreakdown(array $batch, array $adjustment): void {
    $amount = Money::of((string) $batch['batch_data.settled_donation_amount'], $batch['batch_data.settlement_currency']);
    BatchFinancialBreakdown::delete(FALSE)->addWhere('batch_id', '=', $batch['id'])->execute();
    BatchFinancialBreakdown::save(FALSE)
      ->setRecords([
        ['gl_code' => (string) $adjustment['gl_code_before'], 'is_endowment' => !empty($adjustment['is_endowment_before']), 'is_board_designated' => JournalGenerator::isBoardDesignatedBasis($adjustment['fund_designation_basis_before'] ?? ''), 'amount' => (string) $amount->negated()->getAmount(), 'item_count' => 1],
        ['gl_code' => (string) $adjustment['gl_code_after'], 'is_endowment' => !empty($adjustment['is_endowment_after']), 'is_board_designated' => JournalGenerator::isBoardDesignatedBasis($adjustment['fund_designation_basis_after'] ?? ''), 'amount' => (string) $amount->getAmount(), 'item_count' => 1],
      ])
      ->setDefaults(['batch_id' => $batch['id']])
      ->execute();
  }

  /**
   * The journals this correction needs, each {instance, suffix,
   * journal_type, rows}.
   *
   * @param array $batch
   * @param array $adjustment
   *
   * @return array
   * @throws \Brick\Money\Exception\UnknownCurrencyException
   * @throws \CRM_Core_Exception
   */
  private function getJournals(array $batch, array $adjustment): array {
    $fromIsEndowment = !empty($adjustment['is_endowment_before']);
    $toIsEndowment = !empty($adjustment['is_endowment_after']);
    $fromAccount = (string) $adjustment['gl_code_before'];
    $toAccount = (string) $adjustment['gl_code_after'];
    // Through Money so both sides of a row are written to the same scale,
    // and to the currency's own - JPY has no minor unit, so a hardcoded
    // two-decimal zero would be wrong there.
    $currency = $batch['batch_data.settlement_currency'];
    $amount = (string) Money::of((string) $batch['batch_data.settled_donation_amount'], $currency)->getAmount();
    $zero = (string) Money::zero($currency)->getAmount();

    if ($fromIsEndowment === $toIsEndowment) {
      // Same entity - reverse the old coding and book the new, nothing else.
      // No contra line: the cash is where it always was.
      return [
        [
          'instance' => $fromIsEndowment ? 'endowment' : 'foundation',
          'suffix' => '',
          'journal_type' => 'primary_journal',
          'rows' => [
            $this->row($batch, $adjustment, $fromAccount, $amount, $zero, $fromIsEndowment),
            $this->row($batch, $adjustment, $toAccount, $zero, $amount, $toIsEndowment),
          ],
        ],
      ];
    }

    // Different entities - the transfer that settlement would have made.
    return [
      [
        'instance' => $fromIsEndowment ? 'endowment' : 'foundation',
        'suffix' => $toIsEndowment ? 'e' : 'f',
        'journal_type' => $fromIsEndowment ? 'endowment_to_foundation' : 'foundation_to_endowment',
        'rows' => [
          $this->row($batch, $adjustment, $fromAccount, $amount, $zero, $fromIsEndowment),
          $this->row($batch, $adjustment, $this->balancingAccount($fromIsEndowment), $zero, $amount, $fromIsEndowment, TRUE),
        ],
      ],
      [
        'instance' => $toIsEndowment ? 'endowment' : 'foundation',
        'suffix' => $toIsEndowment ? 'e' : 'f',
        'journal_type' => $toIsEndowment ? 'endowment_from_foundation' : 'foundation_from_endowment',
        'rows' => [
          $this->row($batch, $adjustment, $toAccount, $zero, $amount, $toIsEndowment),
          $this->row($batch, $adjustment, $this->balancingAccount($toIsEndowment), $amount, $zero, $toIsEndowment, TRUE),
        ],
      ],
    ];
  }

  /**
   * The inter-entity account for one side of a transfer. Both constants for
   * each instance hold the same value whichever way the money is going, so
   * only the side matters.
   */
  private function balancingAccount(bool $isEndowment): string {
    return (string) ($isEndowment
      ? FinanceConstants::GL_BALANCING_ACCOUNT_ENDOWMENT_INSTANCE
      : FinanceConstants::GL_BALANCING_ACCOUNT_WMF_INSTANCE);
  }

  /**
   * A line's GLDIMFUNDING - the restriction a batch journal gives it, see
   * JournalGenerator::getRestrictionsClause().
   *
   * Only revenue lines are restricted - an endowment gift's, or a GL43428
   * major gifts restricted one's. Balancing (27375 / 11110) lines never are.
   * So correcting a $10 GL43481 gift from the foundation to the endowment
   * journals:
   *
   *   100-WMF  Dr 43481  10  Unrestricted
   *   100-WMF  Cr 27375  10  Unrestricted
   *   300-END  Cr 43481  10  Temporarily Restricted
   *   300-END  Dr 11110  10  Unrestricted
   *
   * and recoding a foundation gift from GL43485 to GL43428:
   *
   *   100-WMF  Dr 43485  10  Unrestricted
   *   100-WMF  Cr 43428  10  Temporarily Restricted
   */
  private function getRestriction(int $account, bool $isEndowmentGift, bool $isBalancingRow): string {
    if ($isBalancingRow) {
      return FinanceConstants::FUNDING_UNRESTRICTED;
    }
    return ($isEndowmentGift || $account === FinanceConstants::GL_MAJOR_GIFTS_RESTRICTED) ? FinanceConstants::FUNDING_TEMPORARILY_RESTRICTED : FinanceConstants::FUNDING_UNRESTRICTED;
  }

  /**
   * One journal line. Columns not set here are written blank - see
   * JournalGenerator::createJournalCsvWriter().
   *
   * @throws \CRM_Core_Exception
   */
  private function row(array $batch, array $adjustment, string $account, string $debit, string $credit, bool $isEndowmentSide, bool $isBalancingRow = FALSE): array {
    $date = date('m/d/Y', strtotime($batch['batch_data.settlement_date']));
    return [
      'JOURNAL' => 'CREV',
      'DATE' => $date,
      'ACCT_NO' => $account,
      'LOCATION_ID' => $isEndowmentSide ? FinanceConstants::LOCATION_ID_ENDOWMENT : FinanceConstants::LOCATION_ID_WMF,
      // As in batch journals: none on endowment lines, otherwise it follows
      // the account this line is coded to - so the reversal keeps the old
      // code's DEPT_ID and the new line takes the new code's.
      'DEPT_ID' => $isEndowmentSide ? '' : JournalGenerator::getFoundationDeptID($account),
      'DOCUMENT' => $batch['name'],
      'DEBIT' => $debit,
      'CREDIT' => $credit,
      'CURRENCY' => $batch['batch_data.settlement_currency'],
      'EXCH_RATE_DATE' => $date,
      'STATE' => 'Draft',
      'GLDIMFUNDING' => $this->getRestriction((int) $account, $isEndowmentSide, $isBalancingRow),
      'GLENTRY_VENDORID' => $this->getVendorCode($batch, $isEndowmentSide),
      'DESCRIPTION' => 'GL correction ' . $batch['name'],
      'MEMO' => $this->getMemo($batch, $adjustment, $date),
    ];
  }

  private function getMemo(array $batch, array $adjustment, string $date): string {
    $changes = [];
    if ($adjustment['gl_code_before'] !== $adjustment['gl_code_after']) {
      $changes[] = 'GL ' . $adjustment['gl_code_before'] . ' to ' . $adjustment['gl_code_after'];
    }
    if (!empty($adjustment['is_endowment_before']) !== !empty($adjustment['is_endowment_after'])) {
      $changes[] = empty($adjustment['is_endowment_after']) ? 'endowment to foundation' : 'foundation to endowment';
    }
    return $batch['batch_data.settlement_gateway'] . ' | ' . $batch['batch_data.settlement_currency']
      . ' | ' . $date . ' | 1 | Correction: ' . implode(', ', $changes);
  }

  /**
   * The gateway's vendor for whichever entity this line is on. Carried from
   * the batch the correction came from, not from the adjustment batch's own
   * name - "adjustment" is not a gateway.
   *
   * @throws \CRM_Core_Exception
   */
  private function getVendorCode(array $batch, bool $isEndowmentSide): string {
    $account = GatewayAccount::get(FALSE)
      ->addWhere('name', '=', $batch['batch_data.settlement_gateway'])
      ->addSelect('vendor_code_foundation', 'vendor_code_endowment')
      ->execute()->first();
    // Vendor code is optional - e.g. wire & ach have no vendor in Intacct.
    return (string) ($isEndowmentSide ? ($account['vendor_code_endowment'] ?? '') : ($account['vendor_code_foundation'] ?? ''));
  }

  /**
   * Write one journal to {batch}_{journal type}.csv, as settlement files are.
   *
   * @throws \League\Csv\CannotInsertRecord
   * @throws \League\Csv\Exception
   */
  private function write(array $rows, string $journalType): string {
    $path = \Civi::settings()->get('wmf_audit_intact_files') . '/' . $this->name . '_' . $journalType . '.csv';
    $writer = JournalGenerator::createJournalCsvWriter($path);
    $lineNumber = 1;
    foreach ($rows as $row) {
      $row['LINE_NO'] = $lineNumber;
      $lineNumber += 2;
      $writer->insertOne($row);
    }
    return $path;
  }

  /**
   * @return array
   */
  public function getPermissions(): array {
    return ['administer CiviCRM system'];
  }

}
