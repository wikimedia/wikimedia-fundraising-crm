<?php

namespace Civi\WMFBatch;

use League\Csv\Writer;

/**
 * Writes the extra journals for a board designated planned gift deposited
 * to the endowment, which the endowment journal has already recorded as
 * revenue.
 *
 * The foundation records the revenue & grants it to the endowment (Dr Grant
 * Expense / Cr revenue), and the endowment moves its revenue to Board
 * Designated (Dr revenue / Cr Board Designated). A gift deposited to the
 * foundation is the transfer instead - see JournalWriter.
 */
class BoardDesignationJournalWriter {

  public function __construct(
    private readonly Writer $foundationWriter,
    private readonly Writer $endowmentWriter,
    private readonly array $gatewayAccount,
  ) {}

  /**
   * @param array $row
   *   A board designated revenue row from the endowment journal.
   *
   * @throws \League\Csv\CannotInsertRecord
   * @throws \League\Csv\Exception
   */
  public function write(array $row): void {
    $reversed = ['DEBIT' => $row['CREDIT'], 'CREDIT' => $row['DEBIT']];

    // The revenue line's DEPT_ID follows its account, as in a foundation
    // batch journal - the Grant Expense line's is the board designated one.
    $foundationRow = array_merge($row, [
      'LOCATION_ID' => FinanceConstants::LOCATION_ID_WMF,
      'DEPT_ID' => JournalGenerator::getFoundationDeptID($row['ACCT_NO']),
      // Vendor code is optional - e.g. wire & ach have no vendor in Intacct.
      'GLENTRY_VENDORID' => (string) ($this->gatewayAccount['vendor_code_foundation'] ?? ''),
      'GLDIMFUNDING' => FinanceConstants::getFunding((int) $row['ACCT_NO'], FALSE),
    ]);
    $this->foundationWriter->insertOne(array_merge($foundationRow, $reversed, ['ACCT_NO' => FinanceConstants::GL_GRANT_EXPENSE, 'DEPT_ID' => FinanceConstants::BOARD_DESIGNATED_DEPT_ID, 'GLDIMFUNDING' => FinanceConstants::FUNDING_UNRESTRICTED]));
    $this->foundationWriter->insertOne($foundationRow);

    $this->endowmentWriter->insertOne(array_merge($row, $reversed));
    $this->endowmentWriter->insertOne(array_merge($row, ['ACCT_NO' => FinanceConstants::GL_BOARD_DESIGNATED, 'GLDIMFUNDING' => FinanceConstants::getFunding(FinanceConstants::GL_BOARD_DESIGNATED, TRUE)]));
  }

}
