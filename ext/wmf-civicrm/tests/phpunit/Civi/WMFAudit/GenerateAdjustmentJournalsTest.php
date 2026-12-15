<?php

namespace Civi\WMFAudit;

use Civi\Api4\Batch;
use Civi\Api4\BatchFinancialBreakdown;
use Civi\Api4\CustomValue;
use Civi\Api4\WMFAudit;
use League\Csv\Reader;

/**
 * @group WmfAudit
 */
class GenerateAdjustmentJournalsTest extends BaseAuditTestCase {

  protected string $gateway = '';

  private const ORIGINAL_BATCH = 'adyen_351_USD';

  public function tearDown(): void {
    Batch::delete(FALSE)->addWhere('name', 'LIKE', 'adjustment_%')->execute();
    Batch::delete(FALSE)->addWhere('name', '=', self::ORIGINAL_BATCH)->execute();
    parent::tearDown();
  }

  /**
   * A GL recode within one entity is a single two-line journal - debit the
   * account it was on, credit the one it should be on. No contra line: the
   * cash never moved, only how the revenue was coded.
   */
  public function testGlCodeChangeIsOneBalancedJournal(): void {
    $batchName = $this->reserve(['gl_code_before' => 'GL43481', 'gl_code_after' => 'GL43484']);

    $journals = Batch::generateAdjustmentJournals(FALSE)->setName($batchName)->execute()->first();

    $this->assertEquals(['primary_journal'], array_keys($journals['csv']));
    $journal = $journals['csv']['primary_journal'];
    $this->assertEquals('foundation', $journal['instance']);
    $this->assertEquals('', $journal['suffix']);
    $this->assertEquals('primary_journal', $journal['journal_type']);
    $this->assertStringEndsWith($batchName . '_primary_journal.csv', $journal['file'], 'Named by journal type, as settlement journals are');

    $rows = $this->readRows($journal['file']);
    $this->assertCount(2, $rows);
    $this->assertRow($rows[0], '43481', '10.00', '0.00', '100-WMF', 'CC-1005');
    $this->assertRow($rows[1], '43484', '0.00', '10.00', '100-WMF', 'CC-1005');
    $this->assertBalances($rows);
    // Vendor carried from the original batch's gateway, not from the
    // "adjustment" prefix on this batch's own name.
    $this->assertEquals('V01670', $rows[0]['GLENTRY_VENDORID']);
  }

  /**
   * Flipping to endowment is the cross-instance transfer that settlement
   * would have made: reverse the revenue on wmf against the due-to-endowment
   * account, book it on endowment against the due-from-wmf account.
   */
  public function testEndowmentFlipIsATransferPair(): void {
    $batchName = $this->reserve([
      'gl_code_before' => 'GL43481',
      'gl_code_after' => 'GL43481',
      'is_endowment_before' => FALSE,
      'is_endowment_after' => TRUE,
    ]);

    $journals = Batch::generateAdjustmentJournals(FALSE)->setName($batchName)->execute()->first();

    $this->assertEquals(['foundation_to_endowment', 'endowment_from_foundation'], array_keys($journals['csv']));
    $this->assertEquals('foundation', $journals['csv']['foundation_to_endowment']['instance']);
    $this->assertEquals('endowment', $journals['csv']['endowment_from_foundation']['instance']);
    $this->assertEquals('foundation_to_endowment', $journals['csv']['foundation_to_endowment']['journal_type']);
    $this->assertEquals('endowment_from_foundation', $journals['csv']['endowment_from_foundation']['journal_type']);
    $this->assertStringEndsWith($batchName . '_foundation_to_endowment.csv', $journals['csv']['foundation_to_endowment']['file']);
    $this->assertStringEndsWith($batchName . '_endowment_from_foundation.csv', $journals['csv']['endowment_from_foundation']['file']);

    $from = $this->readRows($journals['csv']['foundation_to_endowment']['file']);
    $this->assertRow($from[0], '43481', '10.00', '0.00', '100-WMF', 'CC-1005');
    // 27375 = GL_BALANCING_ACCOUNT_WMF_INSTANCE.
    $this->assertRow($from[1], '27375', '0.00', '10.00', '100-WMF', 'CC-1005');
    $this->assertBalances($from);

    $to = $this->readRows($journals['csv']['endowment_from_foundation']['file']);
    // Endowment journals carry no cost centre.
    $this->assertRow($to[0], '43481', '0.00', '10.00', '300-END', '');
    // 11110 = GL_BALANCING_ACCOUNT_ENDOWMENT_INSTANCE.
    $this->assertRow($to[1], '11110', '10.00', '0.00', '300-END', '');
    $this->assertBalances($to);
    // Funded as in a batch journal: the reversed foundation revenue was
    // unrestricted, the endowment gift's revenue is restricted, & payable /
    // receivable lines never are.
    $this->assertEquals(['Unrestricted', 'Unrestricted'], array_column($from, 'GLDIMFUNDING'));
    $this->assertEquals(['Temporarily Restricted', 'Unrestricted'], array_column($to, 'GLDIMFUNDING'));

    $breakdown = (array) BatchFinancialBreakdown::get(FALSE)
      ->addWhere('batch_id.name', '=', $batchName)
      ->addOrderBy('amount')
      ->execute();
    $this->assertCount(2, $breakdown);
    $this->assertEquals(['43481', FALSE, -10, 1], [$breakdown[0]['gl_code'], $breakdown[0]['is_endowment'], $breakdown[0]['amount'], $breakdown[0]['item_count']]);
    $this->assertEquals(['43481', TRUE, 10, 1], [$breakdown[1]['gl_code'], $breakdown[1]['is_endowment'], $breakdown[1]['amount'], $breakdown[1]['item_count']]);
  }

  /**
   * Both changing needs no special case - wmf reverses the old code and
   * endowment books the new one.
   */
  public function testGlCodeAndEndowmentChangeTogether(): void {
    $batchName = $this->reserve([
      'gl_code_before' => 'GL43481',
      'gl_code_after' => 'GL43484',
      'is_endowment_before' => FALSE,
      'is_endowment_after' => TRUE,
    ]);

    $journals = Batch::generateAdjustmentJournals(FALSE)->setName($batchName)->execute()->first();

    $from = $this->readRows($journals['csv']['foundation_to_endowment']['file']);
    $to = $this->readRows($journals['csv']['endowment_from_foundation']['file']);
    $this->assertEquals('43481', $from[0]['ACCT_NO'], 'wmf reverses the code it was booked under');
    $this->assertEquals('43484', $to[0]['ACCT_NO'], 'endowment books the corrected code');
  }

  /**
   * A major gift moved to the endowment keeps its account there - matching
   * JournalWriter::writeReplacementJournal().
   */
  public function testMajorGiftKeepsItsAccountOnTheEndowmentSide(): void {
    $batchName = $this->reserve([
      // 43485 = Major Gifts - Unrestricted.
      'gl_code_before' => 'GL43481',
      'gl_code_after' => 'GL43485',
      'is_endowment_before' => FALSE,
      'is_endowment_after' => TRUE,
    ]);

    $journals = Batch::generateAdjustmentJournals(FALSE)->setName($batchName)->execute()->first();

    $to = $this->readRows($journals['csv']['endowment_from_foundation']['file']);
    $this->assertEquals('43485', $to[0]['ACCT_NO']);
  }

  /**
   * The cost centre follows each line's own account, so recoding into a
   * major gifts account moves it - the reversal keeps CC-1005, the new line
   * takes CC-1004. The contribution's own is_major_gift flag is not
   * consulted, and here says otherwise.
   */
  public function testCostCentreFollowsEachLinesAccount(): void {
    $batchName = $this->reserve(['gl_code_before' => 'GL43481', 'gl_code_after' => 'GL43485']);

    $journals = Batch::generateAdjustmentJournals(FALSE)->setName($batchName)->execute()->first();

    $rows = $this->readRows($journals['csv']['primary_journal']['file']);
    $this->assertRow($rows[0], '43481', '10.00', '0.00', '100-WMF', 'CC-1005');
    $this->assertRow($rows[1], '43485', '0.00', '10.00', '100-WMF', 'CC-1004');
  }

  /**
   * Recoding a foundation gift to GL43428 restricts only the new revenue
   * line.
   */
  public function testRecodeToRestrictedMajorGiftIsRestricted(): void {
    $batchName = $this->reserve(['gl_code_before' => 'GL43485', 'gl_code_after' => 'GL43428']);

    $journals = Batch::generateAdjustmentJournals(FALSE)->setName($batchName)->execute()->first();

    $rows = $this->readRows($journals['csv']['primary_journal']['file']);
    $this->assertEquals(['43485', '43428'], array_column($rows, 'ACCT_NO'));
    $this->assertEquals(['Unrestricted', 'Temporarily Restricted'], array_column($rows, 'GLDIMFUNDING'));
  }

  /**
   * A foundation planned gift made board designated is granted to the
   * endowment, which holds it as Board Designated - the transfer pair, with
   * the revenue recoded as restricted.
   */
  public function testFoundationToBoardDesignatedIsAGrantTransfer(): void {
    $journals = $this->generate([
      'gl_code_before' => 'GL43461',
      'gl_code_after' => 'GL43461',
      'is_endowment_after' => TRUE,
      'fund_designation_basis_after' => 'board_designated',
    ]);

    $this->assertEquals(['foundation_to_endowment', 'endowment_from_foundation'], array_keys($journals['csv']));
    $this->assertEquals(['foundation_to_endowment', 'endowment_from_foundation'], array_column($journals['csv'], 'journal_type'));
    $this->assertEquals([
      ['43461', '10.00', '0.00', '100-WMF', 'CC-1004', 'Unrestricted'],
      ['43461', '0.00', '10.00', '100-WMF', 'CC-1004', 'Temporarily Restricted'],
      ['60333', '10.00', '0.00', '100-WMF', 'CC-1004', 'Unrestricted'],
      ['27375', '0.00', '10.00', '100-WMF', 'CC-1004', 'Unrestricted'],
    ], $this->readLines($journals['csv']['foundation_to_endowment']['file']));
    $this->assertEquals([
      ['43433', '0.00', '10.00', '300-END', '', 'Temporarily Restricted'],
      ['11110', '10.00', '0.00', '300-END', '', 'Unrestricted'],
    ], $this->readLines($journals['csv']['endowment_from_foundation']['file']));
  }

  /**
   * Board designating a donor specified endowment gift moves no cash between
   * entities: the foundation records the revenue it grants, the endowment
   * moves its revenue to Board Designated - the board designated pair.
   */
  public function testEndowmentToBoardDesignatedIsTheBoardDesignatedPair(): void {
    $journals = $this->generate([
      'gl_code_before' => 'GL43461',
      'gl_code_after' => 'GL43461',
      'is_endowment_before' => TRUE,
      'is_endowment_after' => TRUE,
      'fund_designation_basis_before' => 'donor_specified',
      'fund_designation_basis_after' => 'board_designated',
    ]);

    $this->assertEquals(['foundation_board_designated', 'endowment_board_designated'], array_keys($journals['csv']));
    $this->assertEquals(['b', 'b'], array_column($journals['csv'], 'suffix'));
    $this->assertEquals([
      ['43461', '0.00', '10.00', '100-WMF', 'CC-1004', 'Temporarily Restricted'],
      ['60333', '10.00', '0.00', '100-WMF', 'CC-1004', 'Unrestricted'],
    ], $this->readLines($journals['csv']['foundation_board_designated']['file']));
    $this->assertEquals([
      ['43461', '10.00', '0.00', '300-END', '', 'Temporarily Restricted'],
      ['43433', '0.00', '10.00', '300-END', '', 'Temporarily Restricted'],
    ], $this->readLines($journals['csv']['endowment_board_designated']['file']));

    // Same GL code & fund - told apart by is_board_designated.
    $breakdown = [];
    foreach (BatchFinancialBreakdown::get(FALSE)->addWhere('batch_id.name', '=', $journals['rows'][0]['rows'][0]['DOCUMENT'])->addOrderBy('amount')->execute() as $row) {
      $breakdown[] = [$row['gl_code'], $row['is_endowment'], $row['is_board_designated'], $row['amount']];
    }
    $this->assertEquals([['43461', TRUE, FALSE, -10], ['43461', TRUE, TRUE, 10]], $breakdown);
  }

  /**
   * The donor specifying a board designated gift for the endowment is the
   * reverse.
   */
  public function testBoardDesignatedToDonorSpecifiedReversesTheBoardDesignatedPair(): void {
    $journals = $this->generate([
      'gl_code_before' => 'GL43461',
      'gl_code_after' => 'GL43461',
      'is_endowment_before' => TRUE,
      'is_endowment_after' => TRUE,
      'fund_designation_basis_before' => 'board_designated',
      'fund_designation_basis_after' => 'donor_specified',
    ]);

    $this->assertEquals([
      ['43461', '10.00', '0.00', '100-WMF', 'CC-1004', 'Temporarily Restricted'],
      ['60333', '0.00', '10.00', '100-WMF', 'CC-1004', 'Unrestricted'],
    ], $this->readLines($journals['csv']['foundation_board_designated']['file']));
    $this->assertEquals([
      ['43433', '10.00', '0.00', '300-END', '', 'Temporarily Restricted'],
      ['43461', '0.00', '10.00', '300-END', '', 'Temporarily Restricted'],
    ], $this->readLines($journals['csv']['endowment_board_designated']['file']));
    $this->assertStringContainsString('board_designated to donor_specified', $this->readRows($journals['csv']['foundation_board_designated']['file'])[0]['MEMO']);
  }

  /**
   * Recoding an endowment gift stays in the endowment, even where the new
   * code's DEPT_ID differs - the foundation's payable just follows the
   * revenue, so isn't journaled.
   */
  public function testEndowmentRecodeStaysInTheEndowment(): void {
    $journals = $this->generate([
      'gl_code_before' => 'GL43481',
      'gl_code_after' => 'GL43461',
      'is_endowment_before' => TRUE,
      'is_endowment_after' => TRUE,
      'fund_designation_basis_before' => 'donor_specified',
      'fund_designation_basis_after' => 'donor_specified',
    ]);

    $this->assertEquals(['primary_journal'], array_keys($journals['csv']));
    $this->assertEquals([
      ['43481', '10.00', '0.00', '300-END', '', 'Temporarily Restricted'],
      ['43461', '0.00', '10.00', '300-END', '', 'Temporarily Restricted'],
    ], $this->readLines($journals['csv']['primary_journal']['file']));
  }

  /**
   * An endowment gift recoded to GL43461 with no Donor Specified becomes
   * board designated - the board designated pair, not a transfer.
   */
  public function testEndowmentRecodedToBoardDesignatedIsTheBoardDesignatedPair(): void {
    $journals = $this->generate([
      'gl_code_before' => 'GL43481',
      'gl_code_after' => 'GL43461',
      'is_endowment_before' => TRUE,
      'is_endowment_after' => TRUE,
      'fund_designation_basis_after' => 'board_designated',
    ]);

    $this->assertEquals(['foundation_board_designated', 'endowment_board_designated'], array_keys($journals['csv']));
    $this->assertEquals([
      ['43461', '0.00', '10.00', '100-WMF', 'CC-1004', 'Temporarily Restricted'],
      ['60333', '10.00', '0.00', '100-WMF', 'CC-1004', 'Unrestricted'],
    ], $this->readLines($journals['csv']['foundation_board_designated']['file']));
    $this->assertEquals([
      ['43481', '10.00', '0.00', '300-END', '', 'Temporarily Restricted'],
      ['43433', '0.00', '10.00', '300-END', '', 'Temporarily Restricted'],
    ], $this->readLines($journals['csv']['endowment_board_designated']['file']));
  }

  private function generate(array $adjustment): array {
    return Batch::generateAdjustmentJournals(FALSE)->setName($this->reserve($adjustment))->execute()->first();
  }

  /**
   * A journal file's lines as [ACCT_NO, DEBIT, CREDIT, LOCATION_ID, DEPT_ID, GLDIMFUNDING].
   */
  private function readLines(string $file): array {
    $lines = [];
    foreach ($this->readRows($file) as $row) {
      $lines[] = [$row['ACCT_NO'], $row['DEBIT'], $row['CREDIT'], $row['LOCATION_ID'], $row['DEPT_ID'], $row['GLDIMFUNDING']];
    }
    return $lines;
  }

  /**
   * Settled contribution, exported batch, pending correction, reserved.
   * Returns the adjustment batch's name.
   */
  private function reserve(array $adjustment): string {
    $contributionID = $this->createTestEntity('Contribution', [
      'receive_date' => date('Y-m-d H:i:s'),
      'total_amount' => 10,
      'currency' => 'USD',
      'financial_type_id:name' => 'Cash',
      'contact_id' => $this->createIndividual(),
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => self::ORIGINAL_BATCH,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => 'USD',
      'contribution_settlement.settlement_date' => '2026-02-05',
    ])['id'];
    $this->createTestEntity('Batch', [
      'name' => self::ORIGINAL_BATCH,
      'mode_id:name' => 'Automatic Batch',
      'status_id:name' => 'Exported',
      'item_count' => 1,
      'batch_data.settlement_currency' => 'USD',
      'batch_data.settlement_date' => '2026-02-05',
      'batch_data.settlement_gateway' => 'adyen',
    ], self::ORIGINAL_BATCH);
    CustomValue::create('FinancialDataAdjustment', FALSE)
      ->setValues($adjustment + [
        'entity_id' => $contributionID,
        'gl_code_before' => 'GL43481',
        'gl_code_after' => 'GL43481',
        'is_endowment_before' => FALSE,
        'is_endowment_after' => FALSE,
        'status' => 'pending',
        'original_batch' => self::ORIGINAL_BATCH,
        'created_date' => date('Y-m-d H:i:s'),
        'modified_date' => date('Y-m-d H:i:s'),
      ])->execute();
    return WMFAudit::reserveAdjustmentBatches(FALSE)->execute()->first()['batch'];
  }

  private function readRows(string $file): array {
    $reader = Reader::from($file);
    $reader->setHeaderOffset(0);
    return array_values(iterator_to_array($reader));
  }

  private function assertRow(array $row, string $account, string $debit, string $credit, string $location, string $dept): void {
    $this->assertEquals($account, $row['ACCT_NO']);
    $this->assertEquals($debit, $row['DEBIT']);
    $this->assertEquals($credit, $row['CREDIT']);
    $this->assertEquals($location, $row['LOCATION_ID']);
    $this->assertEquals($dept, $row['DEPT_ID']);
  }

  /**
   * PushJournal refuses an unbalanced journal, so every one we emit has to
   * add up on its own.
   */
  private function assertBalances(array $rows): void {
    $debit = $credit = 0;
    foreach ($rows as $row) {
      $debit += (float) $row['DEBIT'];
      $credit += (float) $row['CREDIT'];
    }
    $this->assertEquals($debit, $credit, 'Journal must balance');
  }

}
