<?php

namespace Civi\WMFBatch;

use League\Csv\Writer;

/**
 * Writes reclassification journals - reversing rows from the source
 * instance (foundation or endowment) and replacing them in the other one.
 *
 * Each journal gets a balancing row and the replacement rows take the
 * destination's location, vendor, DEPT_ID (none in the endowment) &
 * GLDIMFUNDING (see FinanceConstants::getFunding()). The account is the same
 * in both instances.
 *
 * A board designated planned gift isn't the foundation's revenue moving -
 * the foundation keeps it & grants it to the endowment: Grant Expense in
 * place of the reversed revenue, Board Designated in place of the new.
 */
class JournalWriter {

  /**
   * @param \League\Csv\Writer $sourceWriter
   *   The source instance's journal csv.
   * @param \League\Csv\Writer $destinationWriter
   *   The destination instance's journal csv.
   * @param string $sourceInstance
   *   foundation or endowment.
   * @param string $destinationInstance
   *   foundation or endowment.
   * @param array $gatewayAccount
   *   The batch's GatewayAccount, for the vendor codes.
   */
  public function __construct(
    private readonly Writer $sourceWriter,
    private readonly Writer $destinationWriter,
    private readonly string $sourceInstance,
    private readonly string $destinationInstance,
    private readonly array $gatewayAccount,
  ) {}

  /**
   * Reverse a row from the source instance & replace it in the destination.
   *
   * @throws \League\Csv\CannotInsertRecord
   * @throws \League\Csv\Exception
   */
  public function writeReclassificationJournals(array $row): void {
    $this->writeReversalJournal($row);
    $this->writeReplacementJournal($row);
  }

  /**
   * @throws \League\Csv\CannotInsertRecord
   * @throws \League\Csv\Exception
   */
  private function writeReversalJournal(array $row): void {
    $reversal = array_merge($row, ['DEBIT' => $row['CREDIT'], 'CREDIT' => $row['DEBIT'], 'GLDIMFUNDING' => FinanceConstants::getFunding((int) $row['ACCT_NO'], $this->isEndowment($this->sourceInstance))]);
    $balancingRow = array_merge($row, ['ACCT_NO' => $this->getBalancingAccount($this->sourceInstance), 'GLDIMFUNDING' => FinanceConstants::FUNDING_UNRESTRICTED]);
    if (JournalGenerator::isBoardDesignated($row)) {
      $reversal = array_merge($reversal, ['ACCT_NO' => FinanceConstants::GL_GRANT_EXPENSE, 'DEPT_ID' => FinanceConstants::BOARD_DESIGNATED_DEPT_ID, 'GLDIMFUNDING' => FinanceConstants::FUNDING_UNRESTRICTED]);
      $balancingRow['DEPT_ID'] = FinanceConstants::BOARD_DESIGNATED_DEPT_ID;
    }
    $this->sourceWriter->insertOne($reversal);
    $this->sourceWriter->insertOne($balancingRow);
  }

  /**
   * @throws \League\Csv\CannotInsertRecord
   * @throws \League\Csv\Exception
   */
  private function writeReplacementJournal(array $row): void {
    $row = array_merge($row, [
      'LOCATION_ID' => $this->isEndowment($this->destinationInstance) ? FinanceConstants::LOCATION_ID_ENDOWMENT : FinanceConstants::LOCATION_ID_WMF,
      'DEPT_ID' => $this->isEndowment($this->destinationInstance) ? '' : JournalGenerator::getFoundationDeptID($row['ACCT_NO']),
      // Vendor code is optional - e.g. wire & ach have no vendor in Intacct.
      'GLENTRY_VENDORID' => (string) ($this->gatewayAccount['vendor_code_' . $this->destinationInstance] ?? ''),
    ]);
    $balancingRow = array_merge($row, ['ACCT_NO' => $this->getBalancingAccount($this->destinationInstance), 'DEBIT' => $row['CREDIT'], 'CREDIT' => $row['DEBIT'], 'GLDIMFUNDING' => FinanceConstants::FUNDING_UNRESTRICTED]);
    if (JournalGenerator::isBoardDesignated($row)) {
      $row['ACCT_NO'] = FinanceConstants::GL_BOARD_DESIGNATED;
    }
    $row['GLDIMFUNDING'] = FinanceConstants::getFunding((int) $row['ACCT_NO'], $this->isEndowment($this->destinationInstance));
    $this->destinationWriter->insertOne($row);
    $this->destinationWriter->insertOne($balancingRow);
  }

  private function isEndowment(string $instance): bool {
    return $instance === 'endowment';
  }

  /**
   * Each instance uses the same balancing account whichever way the
   * transfer is going.
   */
  private function getBalancingAccount(string $instance): int {
    return $this->isEndowment($instance) ? FinanceConstants::GL_BALANCING_ACCOUNT_ENDOWMENT_INSTANCE : FinanceConstants::GL_BALANCING_ACCOUNT_WMF_INSTANCE;
  }

}
