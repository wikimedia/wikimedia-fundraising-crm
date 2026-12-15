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
 * - whether an endowment gift is designated to the endowment by the board
 *   or by the donor - if the board designates it, the Foundation records a
 *   grant expense.
 *
 * Generally these changes are corrections based on new information that
 * might not have been available during the initial coding (e.g. a late
 * notification of the donor's intent). Corrections can also come from
 * contact merges, as major gift considerations could change as a result of
 * a merge.
 *
 * Adjustment journals can do one or more of:
 * 1) reverse money from one gl_code and journal it to another.
 * 2) reverse or journal the Foundation's grant expense.
 * 3) transfer money between the foundation and endowment - in this scenario
 *    there are journals against both entities.
 *
 * The adjustment moves funds from where they are before the adjustment to
 * where they should be (rather than reversing and replaying them all).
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
      $adjustment[$field] = mb_substr((string) $adjustment[$field], 2);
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
    // Through Money so both sides of a row are written to the same scale,
    // and to the currency's own - JPY has no minor unit, so a hardcoded
    // two-decimal zero would be wrong there.
    $currency = $batch['batch_data.settlement_currency'];
    $amount = Money::of((string) $batch['batch_data.settled_donation_amount'], $currency);
    // The old position is reversed, the new one journaled.
    $sides = ['before' => $amount->negated(), 'after' => $amount];
    $lines = [];
    foreach ($sides as $side => $sideAmount) {
      foreach ($this->getPosition($adjustment, $side) as $line) {
        // Lines only net with the same account & dimensions - except that a
        // payable or receivable's DEPT_ID just follows the revenue it moves,
        // so a change to that alone isn't journaled.
        $isTransferAccount = in_array((int) $line['account'], [FinanceConstants::GL_BALANCING_ACCOUNT_WMF_INSTANCE, FinanceConstants::GL_BALANCING_ACCOUNT_ENDOWMENT_INSTANCE], TRUE);
        $key = implode('|', [$line['instance'], $line['account'], $this->getRestriction((int) $line['account'], $line['is_endowment_gift']), $isTransferAccount ? '' : $line['dept_id']]);
        $lines[$key] ??= $line + ['amount' => Money::zero($currency)];
        $lines[$key]['amount'] = $lines[$key]['amount']->plus($line['is_credit'] ? $sideAmount : $sideAmount->negated());
      }
    }
    $linesByInstance = ['foundation' => [], 'endowment' => []];
    foreach ($lines as $line) {
      if (!$line['amount']->isZero()) {
        $linesByInstance[$line['instance']][] = $line;
      }
    }
    $journals = [];
    foreach ($this->getJournalDefinitions($linesByInstance) as $instance => $journal) {
      $journal['instance'] = $instance;
      $journal['rows'] = [];
      foreach ($linesByInstance[$instance] as $line) {
        $journal['rows'][] = $this->row($batch, $adjustment, $line);
      }
      $journals[] = $journal;
    }
    return $journals;
  }

  /**
   * The lines a batch journal holds for one side of the adjustment, less the
   * cash line - each {instance, account, is_credit, is_endowment_gift, dept_id}.
   *
   * @param array $adjustment
   * @param string $side
   *   before or after.
   *
   * @return array
   */
  private function getPosition(array $adjustment, string $side): array {
    $account = (string) $adjustment['gl_code_' . $side];
    $isEndowment = !empty($adjustment['is_endowment_' . $side]);
    if (!$isEndowment) {
      return [$this->foundationLine($account, TRUE, FALSE, $account)];
    }
    if (($adjustment['fund_designation_basis_' . $side] ?? '') !== FinanceConstants::FUND_DESIGNATION_BASIS_BOARD_DESIGNATED) {
      return [
        $this->foundationLine(FinanceConstants::GL_BALANCING_ACCOUNT_WMF_INSTANCE, TRUE, TRUE, $account),
        $this->endowmentLine($account, TRUE),
        $this->endowmentLine(FinanceConstants::GL_BALANCING_ACCOUNT_ENDOWMENT_INSTANCE, FALSE),
      ];
    }
    // The foundation keeps the revenue & grants it to the endowment.
    $grantLine = $this->foundationLine(FinanceConstants::GL_GRANT_EXPENSE, FALSE, TRUE, $account);
    $grantLine['dept_id'] = FinanceConstants::BOARD_DESIGNATED_DEPT_ID;
    $payableLine = $this->foundationLine(FinanceConstants::GL_BALANCING_ACCOUNT_WMF_INSTANCE, TRUE, TRUE, $account);
    $payableLine['dept_id'] = FinanceConstants::BOARD_DESIGNATED_DEPT_ID;
    return [
      $this->foundationLine($account, TRUE, TRUE, $account),
      $grantLine,
      $payableLine,
      $this->endowmentLine(FinanceConstants::GL_BOARD_DESIGNATED, TRUE),
      $this->endowmentLine(FinanceConstants::GL_BALANCING_ACCOUNT_ENDOWMENT_INSTANCE, FALSE),
    ];
  }

  /**
   * A foundation position line, with the DEPT_ID a batch journal gives the
   * revenue it comes from.
   */
  private function foundationLine(string|int $account, bool $isCredit, bool $isEndowmentGift, string $revenueAccount): array {
    return ['instance' => 'foundation', 'account' => (string) $account, 'is_credit' => $isCredit, 'is_endowment_gift' => $isEndowmentGift, 'dept_id' => JournalGenerator::getFoundationDeptID($revenueAccount)];
  }

  /**
   * An endowment position line - always an endowment gift's, with no DEPT_ID.
   */
  private function endowmentLine(string|int $account, bool $isCredit): array {
    return ['instance' => 'endowment', 'account' => (string) $account, 'is_credit' => $isCredit, 'is_endowment_gift' => TRUE, 'dept_id' => ''];
  }

  /**
   * The journal for each instance with lines, keyed by instance in the
   * order they are pushed - see the class docblock.
   *
   * @throws \CRM_Core_Exception
   */
  private function getJournalDefinitions(array $linesByInstance): array {
    $instances = [];
    foreach ($linesByInstance as $instance => $lines) {
      if ($lines) {
        $instances[] = $instance;
      }
    }
    if (!$instances) {
      throw new \CRM_Core_Exception('Adjustment ' . $this->name . ' changes nothing journaled');
    }
    if (count($instances) === 1) {
      $instance = reset($instances);
      return [$instance => ['journal_type' => 'primary_journal', 'suffix' => '']];
    }
    // Money moving between the entities - net, whatever the lines' dimensions.
    $payable = 0;
    foreach ($linesByInstance['foundation'] as $line) {
      if ((int) $line['account'] === FinanceConstants::GL_BALANCING_ACCOUNT_WMF_INSTANCE) {
        $payable += (float) (string) $line['amount']->getAmount();
      }
    }
    // The source of a transfer goes first.
    if ($payable > 0) {
      return [
        'foundation' => ['journal_type' => 'foundation_to_endowment', 'suffix' => 'e'],
        'endowment' => ['journal_type' => 'endowment_from_foundation', 'suffix' => 'e'],
      ];
    }
    if ($payable < 0) {
      return [
        'endowment' => ['journal_type' => 'endowment_to_foundation', 'suffix' => 'f'],
        'foundation' => ['journal_type' => 'foundation_from_endowment', 'suffix' => 'f'],
      ];
    }
    return [
      'foundation' => ['journal_type' => 'foundation_board_designated', 'suffix' => 'b'],
      'endowment' => ['journal_type' => 'endowment_board_designated', 'suffix' => 'b'],
    ];
  }

  /**
   * A line's GLDIMFUNDING - the restriction a batch journal gives it, see
   * JournalGenerator::getRestrictionsClause().
   *
   * Only revenue (43xxx) lines are restricted - an endowment gift's
   * (including a board designated one's foundation revenue), or a GL43428
   * major gifts restricted one's. Payable & receivable (27375 / 11110) and
   * Grant Expense (60333) lines never are. So correcting a $10 GL43481 gift
   * from the foundation to the endowment journals:
   *
   *   100-WMF  Dr 43481  10  Unrestricted
   *   100-WMF  Cr 27375  10  Unrestricted
   *   300-END  Cr 43481  10  Temporarily Restricted
   *   300-END  Dr 11110  10  Unrestricted
   *
   * and board designating a donor specified $10 GL43461 endowment gift:
   *
   *   100-WMF  Cr 43461  10  Temporarily Restricted
   *   100-WMF  Dr 60333  10  Unrestricted
   *   300-END  Dr 43461  10  Temporarily Restricted
   *   300-END  Cr 43433  10  Temporarily Restricted
   */
  private function getRestriction(int $account, bool $isEndowmentGift): string {
    $isRestricted = FinanceConstants::isIncomeAccount($account)
      && ($isEndowmentGift || $account === FinanceConstants::GL_MAJOR_GIFTS_RESTRICTED);
    return $isRestricted ? FinanceConstants::FUNDING_TEMPORARILY_RESTRICTED : FinanceConstants::FUNDING_UNRESTRICTED;
  }

  /**
   * One journal line. Columns not set here are written blank - see
   * JournalGenerator::createJournalCsvWriter().
   *
   * @throws \CRM_Core_Exception
   */
  private function row(array $batch, array $adjustment, array $line): array {
    $date = date('m/d/Y', strtotime($batch['batch_data.settlement_date']));
    $isEndowmentSide = $line['instance'] === 'endowment';
    $zero = (string) Money::zero($batch['batch_data.settlement_currency'])->getAmount();
    $amount = (string) $line['amount']->abs()->getAmount();
    return [
      'JOURNAL' => 'CREV',
      'DATE' => $date,
      'ACCT_NO' => $line['account'],
      'LOCATION_ID' => $isEndowmentSide ? FinanceConstants::LOCATION_ID_ENDOWMENT : FinanceConstants::LOCATION_ID_WMF,
      'DEPT_ID' => $line['dept_id'],
      'DOCUMENT' => $batch['name'],
      'DEBIT' => $line['amount']->isNegative() ? $amount : $zero,
      'CREDIT' => $line['amount']->isPositive() ? $amount : $zero,
      'CURRENCY' => $batch['batch_data.settlement_currency'],
      'EXCH_RATE_DATE' => $date,
      'STATE' => 'Draft',
      'GLDIMFUNDING' => $this->getRestriction((int) $line['account'], $line['is_endowment_gift']),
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
    $basisBefore = $adjustment['fund_designation_basis_before'] ?? '';
    $basisAfter = $adjustment['fund_designation_basis_after'] ?? '';
    if ($basisBefore !== $basisAfter) {
      $changes[] = ($basisBefore ?: 'not designated') . ' to ' . ($basisAfter ?: 'not designated');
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
