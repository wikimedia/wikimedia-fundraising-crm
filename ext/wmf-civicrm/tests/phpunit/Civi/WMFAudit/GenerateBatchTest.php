<?php

namespace Civi\WMFAudit;

use Civi\Api4\Batch;
use Civi\Api4\BatchFinancialBreakdown;
use Civi\Api4\BatchJournal;
use Civi\Api4\Contribution;
use Civi\Api4\GatewayAccount;
use Civi\Api4\Generic\Result;
use Civi\Api4\WMFAudit;
use Civi\WMFBatch\BatchState;
use Civi\WMFBatch\FinanceConstants;
use GuzzleHttp\Psr7\Response;
use League\Csv\Reader;

/**
 * @group Adyen
 * @group WmfAudit
 */
class GenerateBatchTest extends BaseAuditTestCase {
  protected string $gateway = '';

  public function tearDown():void {
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'adyen_33%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'dlocal_337%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'chariot_339%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'adyen_338%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'stripemg_340%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'engage_341%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'ach_341%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'wire_341%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'endowtest_342%')
      ->execute();
    GatewayAccount::delete(FALSE)
      ->addWhere('name', '=', 'endowtest')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'cck_343%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'cckendowment_344%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'cck_361%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'cck_345%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'adyen_360%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'adyen_346%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'adyen_352%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'adjustment_347%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'adyen_348%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'adyen_353%')
      ->execute();
    foreach (glob(\Civi::settings()->get('wmf_audit_intact_files') . '/adyen_353*.csv') ?: [] as $file) {
      unlink($file);
    }
    parent::tearDown();
  }

  /**
   * getBatches() used to only fetch total_verified/validated batches, so a
   * needs_attention batch could never be picked up for re-validation unless
   * a fresh audit run first promoted it back to total_verified. It should
   * also be picked up directly once it has evidence of a successful total
   * verification (batch_data.last_successful_total_verification_date) -
   * i.e. it was previously confirmed correct, not just newly created.
   */
  public function testNeedsAttentionBatchWithSuccessfulVerificationIsPickedUp(): void {
    $prefix = 'adyen_338';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-26';

    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createTestEntity('Batch', [
      'name' => $batchName,
      'batch_data.settlement_gateway_account_id' => $this->getGatewayAccountID('adyen'),
      'mode_id:name' => 'Automatic Batch',
      'status_id:name' => 'needs_attention',
      'item_count' => 1,
      'batch_data.settlement_currency' => $currency,
      'batch_data.settlement_date' => $settlementDate,
      'batch_data.settled_donation_amount' => 10.00,
      'batch_data.settled_reversal_amount' => 0,
      'batch_data.settled_fee_amount' => 0,
      'batch_data.settled_net_amount' => 10.00,
      'batch_data.last_successful_total_verification_date' => date('Y-m-d H:i:s'),
    ], $batchName);

    $result = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->execute();

    $this->assertNotEmpty($result, 'A needs_attention batch with a successful verification date should be picked up');
    $this->assertEquals($batchName, $result[0]['batch']['name']);
  }

  /**
   * Companion to the above - a needs_attention batch that has never had a
   * successful total verification (last_successful_total_verification_date
   * is empty) should not be swept up for re-validation.
   */
  public function testNeedsAttentionBatchWithoutSuccessfulVerificationIsNotPickedUp(): void {
    $prefix = 'adyen_338';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-26';

    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createTestEntity('Batch', [
      'name' => $batchName,
      'batch_data.settlement_gateway_account_id' => $this->getGatewayAccountID('adyen'),
      'mode_id:name' => 'Automatic Batch',
      'status_id:name' => 'needs_attention',
      'item_count' => 1,
      'batch_data.settlement_currency' => $currency,
      'batch_data.settlement_date' => $settlementDate,
      'batch_data.settled_donation_amount' => 10.00,
      'batch_data.settled_reversal_amount' => 0,
      'batch_data.settled_fee_amount' => 0,
      'batch_data.settled_net_amount' => 10.00,
    ], $batchName);

    $result = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->execute();

    $this->assertCount(0, $result, 'A needs_attention batch with no successful verification date should not be picked up');
  }

  public function testChannelsWithSameGlCodeAreGroupedIntoSingleJournalRow(): void {
    $prefix = 'adyen_333';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-20';

    // Mobile Banner / Desktop Banner / Other Banner => all coded GL43481.
    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Desktop Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 20.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createQueueContribution([
      'Gift_Data.channel' => 'Other Banner',
      'Gift_Data.fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 30.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $result = $this->runGenerate($batchName, $currency, $settlementDate, 60, 3, $prefix);

    $this->assertNotEmpty($result, 'Expected at least one batch result');
    $batchResult = $result[0];
    $this->assertEquals($batchName, $batchResult['batch']['name']);

    $rows = $batchResult['csv_rows'] ?? [];
    $this->assertNotEmpty($rows, 'Expected csv_rows in result (setIsOutputRows(TRUE))');

    // Find donation row(s) for ACCT_NO 43481.
    $matches = array_values(array_filter($rows, function ($r) {
      return (string) ($r['ACCT_NO'] ?? '') === '43481'
        && str_ends_with((string) ($r['MEMO'] ?? ''), 'Donations');
    }));

    // This is the core behavior: same GL code channels group into ONE row (given same Fund + is_major_gift).
    $this->assertCount(1, $matches, 'Expected a single grouped journal row for 43481 donations');

    $row = $matches[0];
    $this->assertEquals('60.00', (string) $row['CREDIT'], 'Expected grouped credit to equal sum of donation amounts');
    $this->assertEquals('0.00', (string) $row['DEBIT'], 'Expected donations to be credit-only in this dataset');
    $this->assertEquals('V01670', $row['GLENTRY_VENDORID']);
    $this->assertSame(3, $this->memoCount($row), 'Expected MEMO count to equal number of contributions grouped');
    $this->assertEquals(3, $row['item_count']);
  }

  /**
   * Test that an endowment journal is generated.
   *
   * @return void
   */
  public function testEndowmentJournal(): void {
    $prefix = 'adyen_333';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-20';

    // Mobile Banner / Desktop Banner / Other Banner => all coded GL43481.
    $this->createQueueContribution([
      'financial_type_id:name' => 'Endowment Gift',
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Desktop Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 20.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->addBatchWebResponses();
    // Endowment batch from main instance.
    $this->addBatchWebResponses('10.00');
    // Endowment batch to main instance.
    $this->addBatchWebResponses('10.00');

    $this->runGenerateWithGuzzle($batchName, $currency, $settlementDate, 30, 2, $prefix);
    $batch = Batch::get(FALSE)
      ->addSelect('*', 'status_id:name', 'batch_data.*')
      ->addWhere('name', '=', 'adyen_333_USD')
      ->execute()->single();
    $this->assertEquals('Exported', $batch['status_id:name']);
    $this->assertEquals('https://example.org', $batch['batch_data.remote_url_endowment_instance']);
    $this->assertEquals('https://example.org', $batch['batch_data.remote_url_to_endowment']);
    $this->assertEquals('https://example.org', $batch['batch_data.remote_url_foundation']);
    $journals = (array) BatchJournal::get(FALSE)
      ->addWhere('batch_id', '=', $batch['id'])
      ->addSelect('journal_type', 'instance', 'suffix', 'remote_url')
      ->execute()->indexBy('journal_type');
    $this->assertEquals([
      'primary_journal' => ['journal_type' => 'primary_journal', 'instance' => 'foundation', 'suffix' => '', 'remote_url' => 'https://example.org'],
      'foundation_to_endowment' => ['journal_type' => 'foundation_to_endowment', 'instance' => 'foundation', 'suffix' => 'e', 'remote_url' => 'https://example.org'],
      'endowment_from_foundation' => ['journal_type' => 'endowment_from_foundation', 'instance' => 'endowment', 'suffix' => 'e', 'remote_url' => 'https://example.org'],
    ], array_map(fn($journal) => array_diff_key($journal, ['id' => 1]), $journals));
    $this->assertEquals(10, $batch['batch_data.amount_journaled_to_endowment']);
    $this->assertEquals(20, $batch['batch_data.amount_journaled_to_foundation']);

    $breakdown = (array) BatchFinancialBreakdown::get(FALSE)
      ->addWhere('batch_id', '=', $batch['id'])
      ->addOrderBy('is_endowment')
      ->execute();
    $this->assertCount(2, $breakdown);
    $this->assertEquals(['43481', FALSE, 20, 1], [$breakdown[0]['gl_code'], $breakdown[0]['is_endowment'], $breakdown[0]['amount'], $breakdown[0]['item_count']]);
    $this->assertEquals(['43481', TRUE, 10, 1], [$breakdown[1]['gl_code'], $breakdown[1]['is_endowment'], $breakdown[1]['amount'], $breakdown[1]['item_count']]);
  }

  /**
   * An endowment gift banked to the foundation is unrestricted there &
   * restricted once transferred - revenue is restricted in the endowment
   * only, & cash & payable / receivable lines never are.
   */
  public function testRevenueIsRestrictedInTheEndowmentOnly(): void {
    $prefix = 'adyen_359';
    $batchName = "{$prefix}_USD";
    $this->createQueueContribution([
      'financial_type_id:name' => 'Endowment Gift',
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settlement_date' => '2026-01-26',
    ]);
    $this->createBatch($batchName, 'USD', '2026-01-26', 10, 1);
    $csvFiles = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputCsv(TRUE)
      ->execute()->first()['csv'];

    foreach (['journal_file', 'journal_foundation_to_endowment', 'journal_endowment_from_foundation'] as $key) {
      $reader = Reader::from($csvFiles[$key]['file']);
      $reader->setHeaderOffset(0);
      foreach ($reader as $row) {
        $isRestricted = FinanceConstants::isIncomeAccount((int) $row['ACCT_NO']) && $row['LOCATION_ID'] === '300-END';
        $this->assertEquals($isRestricted ? 'Temporarily Restricted' : 'Unrestricted', $row['GLDIMFUNDING'], "$key account {$row['ACCT_NO']}");
      }
    }
  }

  /**
   * A major gift transferred to the endowment keeps its account there.
   */
  public function testEndowmentJournalKeepsMajorGiftAccount(): void {
    $prefix = 'adyen_343';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-31';

    $this->createQueueContribution([
      'financial_type_id:name' => 'Endowment Gift',
      // Major gifts appeal => GL43487.
      'Gift_Data.Appeal' => 'MGGO26',
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createBatch($batchName, $currency, $settlementDate, 10, 1);

    $result = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->setIsOutputCsv(TRUE)
      ->execute();

    $reader = Reader::from($result[0]['csv']['journal_endowment_from_foundation']['file']);
    $reader->setHeaderOffset(0);
    $accounts = array_column(iterator_to_array($reader), 'ACCT_NO');
    $this->assertContains('43487', $accounts);
    $this->assertNotContains('43428', $accounts);
  }

  /**
   * The breakdown is donations less refunds, counting both.
   */
  public function testFinancialBreakdownNetsRefunds(): void {
    $prefix = 'adyen_344';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-31';

    $this->createQueueContribution([
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 30.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createQueueContribution([
      'contribution_settlement.settlement_batch_reversal_reference' => $batchName,
      'contribution_settlement.settled_reversal_amount' => -10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createBatch($batchName, $currency, $settlementDate, 20, 2, -10);
    // The journal's debits & credits each total 40 - the donation & refund plus their balancing rows.
    $this->addBatchWebResponses('40.00');
    $this->generateWithGuzzle($prefix);

    $breakdown = BatchFinancialBreakdown::get(FALSE)
      ->addWhere('batch_id', '=', $this->ids['Batch'][$batchName])
      ->execute()->single();
    $this->assertEquals(['43481', FALSE, 20, 2], [$breakdown['gl_code'], $breakdown['is_endowment'], $breakdown['amount'], $breakdown['item_count']]);
  }

  /**
   * Planned gifts on the same account are split by why they are in their
   * fund - board designated, donor specified or neither.
   */
  public function testRowsGroupByFundDesignationBasis(): void {
    $prefix = 'adyen_354';
    $batchName = "{$prefix}_USD";
    $settlementDate = '2026-01-22';
    $contributions = [
      'board_designated' => ['financial_type_id:name' => 'Endowment Gift'],
      'donor_specified' => ['financial_type_id:name' => 'Endowment Gift', 'Gift_Data.Donor_Specified' => '1'],
      '' => ['financial_type_id:name' => 'Cash'],
    ];
    foreach ($contributions as $contribution) {
      $contributionID = $this->createQueueContribution($contribution + [
        'contribution_settlement.settlement_batch_reference' => $batchName,
        'contribution_settlement.settlement_date' => $settlementDate,
      ]);
      // GLCode sets the code on create - nothing calculates GL43461 yet.
      Contribution::update(FALSE)->addWhere('id', '=', $contributionID)->addValue('Gift_Data.gl_code', 'GL43461')->execute();
    }

    $this->createBatch($batchName, 'USD', $settlementDate, 30.00, 3);
    $result = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->setIsOutputCsv(TRUE)
      ->execute();
    $bases = [];
    foreach ($result[0]['csv_rows'] as $row) {
      if ($row['row_type'] === 'donation') {
        $bases[$row['fund_designation_basis']] = [(string) $row['ACCT_NO'], (int) $row['is_endowment'], (int) $row['item_count']];
      }
    }
    $this->assertEquals([
      'board_designated' => ['43461', 1, 1],
      'donor_specified' => ['43461', 1, 1],
      '' => ['43461', 0, 1],
    ], $bases);

    $reader = Reader::from($result[0]['csv']['detail_file']['file']);
    $reader->setHeaderOffset(0);
    $this->assertEqualsCanonicalizing(array_keys($contributions), array_column(iterator_to_array($reader), 'fund_designation_basis'));
  }

  /**
   * A financial type that doesn't match Donor Specified is warned of - the
   * financial type drives the journals - without invalidating the batch.
   */
  public function testFundDesignationMismatchIsWarnedOf(): void {
    $prefix = 'adyen_357';
    $batchName = "{$prefix}_USD";
    // Foundation exists on prod but isn't a managed option.
    $this->createTestEntity('OptionValue', [
      'option_group_id.name' => 'Gift_Data_Donor_Specified',
      'label' => 'Foundation',
      'name' => 'Foundation',
      'value' => '2',
    ]);
    $settlement = [
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settlement_date' => '2026-01-24',
    ];
    $foundationSpecifiedID = $this->createQueueContribution(['financial_type_id:name' => 'Endowment Gift', 'Gift_Data.Donor_Specified' => '2'] + $settlement);
    $endowmentSpecifiedID = $this->createQueueContribution(['financial_type_id:name' => 'Cash', 'Gift_Data.Donor_Specified' => '1'] + $settlement);
    // Matching - no warning.
    $this->createQueueContribution(['financial_type_id:name' => 'Endowment Gift', 'Gift_Data.Donor_Specified' => '1'] + $settlement);

    $result = $this->runGenerate($batchName, 'USD', '2026-01-24', 30.00, 3, $prefix)->first();

    $this->assertTrue($result['is_valid']);
    $this->assertEquals([
      $foundationSpecifiedID => 'Endowment Gift, but the donor specified the foundation',
      $endowmentSpecifiedID => 'Cash, but the donor specified the endowment',
    ], $result['fund_designation_mismatches']);
    $this->assertStringContainsString('correct the financial type', $result['explanation']);
  }

  /**
   * A board designated planned gift banked to the foundation stays its
   * revenue & is granted to the endowment, which holds it as Board
   * Designated - the transfer pair with Grant Expense & Board Designated.
   */
  public function testBoardDesignatedGiftBankedToFoundationIsGranted(): void {
    $csvFiles = $this->generateBoardDesignatedGift('adyen_355');

    $this->assertArrayNotHasKey('journal_foundation_board_designated', $csvFiles);
    $this->assertEquals([
      ['60333', 10.0, 0.0, '100-WMF', 'CC-1004', 'Unrestricted'],
      ['27375', 0.0, 10.0, '100-WMF', 'CC-1004', 'Unrestricted'],
    ], $this->readJournalLines($csvFiles['journal_foundation_to_endowment']['file']));
    $this->assertEquals([
      ['43433', 0.0, 10.0, '300-END', '', 'Temporarily Restricted'],
      ['11110', 10.0, 0.0, '300-END', '', 'Unrestricted'],
    ], $this->readJournalLines($csvFiles['journal_endowment_from_foundation']['file']));
  }

  /**
   * Banked to the endowment, a board designated planned gift is already its
   * revenue - the foundation records it as revenue granted to the endowment,
   * & the endowment moves it to Board Designated.
   */
  public function testBoardDesignatedGiftBankedToEndowmentIsDesignated(): void {
    $this->createTestEntity('GatewayAccount', [
      'name' => 'endowtest',
      'gateway' => 'endowtest',
      'label' => 'Endowment Test Gateway',
      'is_endowment' => 1,
      'vendor_code_foundation' => 'VFOUNDTEST',
      'balancing_account_foundation' => '11250',
    ]);
    $csvFiles = $this->generateBoardDesignatedGift('endowtest_356');

    $this->assertArrayNotHasKey('journal_endowment_to_foundation', $csvFiles);
    $this->assertEquals(['foundation', 'b', 'foundation_board_designated'], [$csvFiles['journal_foundation_board_designated']['instance'], $csvFiles['journal_foundation_board_designated']['suffix'], $csvFiles['journal_foundation_board_designated']['journal_type']]);
    $this->assertEquals([
      ['60333', 10.0, 0.0, '100-WMF', 'CC-1004', 'Unrestricted'],
      ['43461', 0.0, 10.0, '100-WMF', 'CC-1004', 'Unrestricted'],
    ], $this->readJournalLines($csvFiles['journal_foundation_board_designated']['file']));
    $this->assertEquals('VFOUNDTEST', $this->readRows($csvFiles['journal_foundation_board_designated']['file'])[0]['GLENTRY_VENDORID']);
    $this->assertEquals([
      ['43461', 10.0, 0.0, '300-END', '', 'Temporarily Restricted'],
      ['43433', 0.0, 10.0, '300-END', '', 'Temporarily Restricted'],
    ], $this->readJournalLines($csvFiles['journal_endowment_board_designated']['file']));
  }

  /**
   * A board designated planned gift's breakdown records that it is board
   * designated, so it is told apart from a donor specified one on the same
   * GL code & fund.
   */
  public function testBreakdownRecordsBoardDesignated(): void {
    $prefix = 'adyen_358';
    $batchName = "{$prefix}_USD";
    foreach (['', '1'] as $donorSpecified) {
      $contributionID = $this->createQueueContribution([
        'financial_type_id:name' => 'Endowment Gift',
        'Gift_Data.Donor_Specified' => $donorSpecified,
        'contribution_settlement.settlement_batch_reference' => $batchName,
        'contribution_settlement.settlement_date' => '2026-01-25',
      ]);
      Contribution::update(FALSE)->addWhere('id', '=', $contributionID)->addValue('Gift_Data.gl_code', 'GL43461')->execute();
    }
    // The batch journal, then the transfer out & in.
    $this->addBatchWebResponses('20.00');
    $this->addBatchWebResponses('20.00');
    $this->addBatchWebResponses('20.00');
    $this->runGenerateWithGuzzle($batchName, 'USD', '2026-01-25', 20, 2, $prefix);

    $breakdown = [];
    foreach (BatchFinancialBreakdown::get(FALSE)->addWhere('batch_id.name', '=', $batchName)->addOrderBy('is_board_designated')->execute() as $row) {
      $breakdown[] = [$row['gl_code'], $row['is_endowment'], $row['is_board_designated'], $row['amount'], $row['item_count']];
    }
    $this->assertEquals([['43461', TRUE, FALSE, 10, 1], ['43461', TRUE, TRUE, 10, 1]], $breakdown);
  }

  /**
   * Generate (dry run) a batch holding one $10 board designated planned gift.
   *
   * @return array
   *   The batch's csv files.
   */
  private function generateBoardDesignatedGift(string $prefix): array {
    $batchName = "{$prefix}_USD";
    $contributionID = $this->createQueueContribution([
      'financial_type_id:name' => 'Endowment Gift',
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settlement_date' => '2026-01-23',
    ]);
    // GLCode sets the code on create - nothing calculates GL43461 yet.
    Contribution::update(FALSE)->addWhere('id', '=', $contributionID)->addValue('Gift_Data.gl_code', 'GL43461')->execute();
    $this->createBatch($batchName, 'USD', '2026-01-23', 10.00, 1);
    return WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputCsv(TRUE)
      ->execute()->first()['csv'];
  }

  /**
   * A journal file's lines as [ACCT_NO, DEBIT, CREDIT, LOCATION_ID, DEPT_ID, GLDIMFUNDING].
   */
  private function readJournalLines(string $file): array {
    $lines = [];
    foreach ($this->readRows($file) as $row) {
      $lines[] = [$row['ACCT_NO'], (float) $row['DEBIT'], (float) $row['CREDIT'], $row['LOCATION_ID'], $row['DEPT_ID'], $row['GLDIMFUNDING']];
    }
    return $lines;
  }

  private function readRows(string $file): array {
    $reader = Reader::from($file);
    $reader->setHeaderOffset(0);
    return array_values(iterator_to_array($reader));
  }

  /**
   * Rows group by account, not fund - a restricted fund has its own account.
   */
  public function testSameGlCodeGroupsAcrossFunds(): void {
    $prefix = 'adyen_335';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-21';

    $contributions = [
      // GL43484, different funds => one row.
      ['Gift_Data.Channel' => 'Social Media', 'Gift_Data.Fund' => 'Unrestricted - General', 'contribution_settlement.settled_donation_amount' => 10.00],
      ['Gift_Data.Channel' => 'Other Online', 'Gift_Data.Fund' => 'Online Fundraising - CC-1005', 'contribution_settlement.settled_donation_amount' => 20.00],
      // Major gifts appeal => GL43487, different funds => one row.
      ['Gift_Data.Appeal' => 'MGGO26', 'Gift_Data.Fund' => 'Unrestricted - General', 'contribution_settlement.settled_donation_amount' => 30.00],
      ['Gift_Data.Appeal' => 'MGGO26', 'Gift_Data.Fund' => 'Major Gifts - CC104', 'contribution_settlement.settled_donation_amount' => 40.00],
    ];
    foreach ($contributions as $contribution) {
      $this->createQueueContribution($contribution + [
        'contribution_settlement.settlement_batch_reference' => $batchName,
        'contribution_settlement.settlement_currency' => $currency,
        'contribution_settlement.settlement_date' => $settlementDate,
      ]);
    }

    $result = $this->runGenerate($batchName, $currency, $settlementDate, 100.00, 4, $prefix);
    $rows = $result[0]['csv_rows'] ?? [];
    $donationRows = fn(string $account) => array_values(array_filter($rows, fn($r) => (string) ($r['ACCT_NO'] ?? '') === $account
      && str_ends_with((string) ($r['MEMO'] ?? ''), 'Donations')));

    $this->assertCount(1, $donationRows('43484'), 'Expected one donation row for 43484 across funds');
    $this->assertCount(1, $donationRows('43487'), 'Expected one donation row for 43487 across funds');
  }

  /**
   * A restricted major gift is coded to Major Gifts - Restricted and its
   * funding dimension follows, while everything else stays Unrestricted.
   *
   * The old clause tested a quoted 'is_major_gift' string, which MySQL reads
   * as 0, so it returned Unrestricted for every row ever generated.
   */
  public function testRestrictedMajorGiftGetsRestrictedFunding(): void {
    $prefix = 'adyen_352';
    $batchName = "{$prefix}_USD";
    $settlementDate = '2026-02-06';

    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Restricted - Something',
      'Gift_Data.is_major_gift' => 1,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => 'USD',
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 20.00,
      'contribution_settlement.settlement_currency' => 'USD',
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $result = $this->runGenerate($batchName, 'USD', $settlementDate, 30, 2, $prefix);

    $funding = [];
    foreach ($result[0]['csv_rows'] as $row) {
      if (str_contains((string) $row['MEMO'], 'Donations')) {
        $funding[(string) $row['ACCT_NO']] = (string) $row['GLDIMFUNDING'];
      }
    }
    // 43428 = Major Gifts - Restricted, 43481 = Online Banner Contributions.
    $this->assertSame('Temporarily Restricted', $funding['43428'] ?? NULL);
    $this->assertSame('Unrestricted', $funding['43481'] ?? NULL);
  }

  /**
   * Optional “guardrail” test: unknown/unmapped channel should produce blank ACCT_NO in SQL,
   * which is later treated as incomplete (prevents close).
   *
   * This keeps the grouping tests honest: grouping only works for mapped channels.
   */
  public function testUnmappedChannelProducesBlankAcctNoAndPreventsClosing(): void {
    $prefix = 'adyen_336';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-22';

    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Totally Unknown Channel',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);

    $result = $this->runGenerate($batchName, $currency, $settlementDate, 10.00, 1, $prefix);

    $rows = $result[0]['csv_rows'] ?? [];
    $this->assertNotEmpty($rows);

    $donationRows = array_values(array_filter($rows, fn($r) => str_ends_with((string) ($r['MEMO'] ?? ''), 'Donations')));
    $this->assertNotEmpty($donationRows);

    // No GL code for the channel, so ACCT_NO is ''.
    $this->assertSame('', (string) ($donationRows[0]['ACCT_NO'] ?? ''), 'Expected unmapped channel to yield blank ACCT_NO');
  }

  /**
   * CCK (Chisholm Chisholm & Kilpatrick, who process bequests) fees should
   * be coded to GL 60931 (CCK Fees Foundation Incurred) or 60932 (CCK Fees
   * to Endowment) depending on which gateway account - i.e. which entity
   * the money was actually banked to.
   */
  public function testCckFeeAccountCodeDependsOnGatewayAccount(): void {
    $prefix = 'cck_343';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-02-01';

    $this->createQueueContribution([
      'financial_type_id:name' => 'Cash',
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settled_fee_amount' => -1.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createQueueContribution([
      'financial_type_id:name' => 'Endowment Gift',
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 20.00,
      'contribution_settlement.settled_fee_amount' => -2.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createTestEntity('Batch', [
      'name' => $batchName,
      'batch_data.settlement_gateway_account_id' => $this->getGatewayAccountID('cck'),
      'mode_id:name' => 'Automatic Batch',
      'status_id:name' => 'total_verified',
      'item_count' => 2,
      'batch_data.settlement_currency' => $currency,
      'batch_data.settlement_date' => $settlementDate,
      'batch_data.settled_donation_amount' => 30.00,
      'batch_data.settled_reversal_amount' => 0,
      'batch_data.settled_fee_amount' => -3.00,
      'batch_data.settled_net_amount' => 27.00,
    ], $batchName);

    $result = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->execute();

    $this->assertNotEmpty($result, 'Expected at least one batch result');
    $batchResult = $result[0];
    $this->assertEquals(0, array_sum($batchResult['validation']), 'Batch should validate: ' . print_r($batchResult['validation'], TRUE));

    $rows = $batchResult['csv_rows'] ?? [];
    $feeRows = array_values(array_filter($rows, fn($r) => str_ends_with((string) ($r['MEMO'] ?? ''), 'Donation Fees')));
    $this->assertCount(2, $feeRows, 'Expected separate Donation Fees rows for the Cash and Endowment Gift contributions (is_endowment still tracked per-contribution for reporting)');

    foreach ($feeRows as $feeRow) {
      $this->assertSame('60931', (string) $feeRow['ACCT_NO'], 'CCK fees on the non-endowment gateway account should all use GL 60931');
    }
  }

  /**
   * Companion to the above: a batch on the 'cckendowment' gateway account
   * (is_endowment = TRUE) should code its fee to GL 60932.
   */
  public function testCckEndowmentGatewayAccountFeeUsesEndowmentGlCode(): void {
    $prefix = 'cckendowment_344';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-02-01';

    $this->createQueueContribution([
      'financial_type_id:name' => 'Cash',
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settled_fee_amount' => -1.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createTestEntity('Batch', [
      'name' => $batchName,
      'batch_data.settlement_gateway_account_id' => $this->getGatewayAccountID('cckendowment'),
      'mode_id:name' => 'Automatic Batch',
      'status_id:name' => 'total_verified',
      'item_count' => 1,
      'batch_data.settlement_currency' => $currency,
      'batch_data.settlement_date' => $settlementDate,
      'batch_data.settled_donation_amount' => 10.00,
      'batch_data.settled_reversal_amount' => 0,
      'batch_data.settled_fee_amount' => -1.00,
      'batch_data.settled_net_amount' => 9.00,
    ], $batchName);

    $result = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->execute();

    $this->assertNotEmpty($result, 'Expected at least one batch result');
    $batchResult = $result[0];
    $this->assertEquals(0, array_sum($batchResult['validation']), 'Batch should validate: ' . print_r($batchResult['validation'], TRUE));

    $rows = $batchResult['csv_rows'] ?? [];
    $feeRows = array_values(array_filter($rows, fn($r) => str_ends_with((string) ($r['MEMO'] ?? ''), 'Donation Fees')));
    $this->assertCount(1, $feeRows, 'Expected one Donation Fees row');
    $this->assertSame('60932', (string) $feeRows[0]['ACCT_NO'], 'CCK fees on the endowment gateway account should use GL 60932');
  }

  /**
   * In a non-USD batch, CCK donation & fee lines take EXCH_RATE_DATE from
   * each contribution's settlement date - the date the gift was given -
   * rather than the batch's, so gifts given on the same date share lines. A
   * gift with no settlement date takes its receive date. Interest (& its fee) & refunds (whose settlement date is
   * the original gift's) take the batch's - as does everything in USD, which
   * needs no exchange rate.
   *
   * @dataProvider cckExchangeRateDateProvider
   */
  public function testCckExchangeRateDateIsTheContributionSettlementDate(string $currency, array $expected): void {
    $prefix = 'cck_345';
    $batchName = "{$prefix}_{$currency}";
    $gifts = [
      ['settlement_date' => '2026-01-05', 'amount' => 10.00],
      ['settlement_date' => '2026-01-05', 'amount' => 15.00],
      ['settlement_date' => '2026-01-20', 'amount' => 20.00],
      ['settlement_date' => NULL, 'receive_date' => '2026-01-25', 'amount' => 5.00],
      ['settlement_date' => '2026-01-05', 'amount' => 7.00, 'gl_code' => 'GL' . FinanceConstants::GL_INTEREST],
    ];
    foreach ($gifts as $gift) {
      $contributionID = $this->createQueueContribution([
        'receive_date' => $gift['receive_date'] ?? $gift['settlement_date'],
        'total_amount' => $gift['amount'],
        'Gift_Data.Channel' => 'Planned Giving',
        'contribution_settlement.settlement_batch_reference' => $batchName,
        'contribution_settlement.settled_donation_amount' => $gift['amount'],
        'contribution_settlement.settled_fee_amount' => -1.00,
        'contribution_settlement.settlement_currency' => $currency,
        'contribution_settlement.settlement_date' => $gift['settlement_date'],
      ]);
      if (isset($gift['gl_code'])) {
        Contribution::update(FALSE)->addWhere('id', '=', $contributionID)->addValue('Gift_Data.gl_code', $gift['gl_code'])->execute();
      }
    }
    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Planned Giving',
      'contribution_settlement.settlement_batch_reversal_reference' => $batchName,
      'contribution_settlement.settled_reversal_amount' => -5.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => '2025-06-01',
    ]);
    $this->createTestEntity('Batch', [
      'name' => $batchName,
      'batch_data.settlement_gateway_account_id' => $this->getGatewayAccountID('cck'),
      'mode_id:name' => 'Automatic Batch',
      'status_id:name' => 'total_verified',
      'item_count' => 6,
      'batch_data.settlement_currency' => $currency,
      'batch_data.settlement_date' => '2026-02-01',
      'batch_data.settled_donation_amount' => 57.00,
      'batch_data.settled_reversal_amount' => -5.00,
      'batch_data.settled_fee_amount' => -5.00,
      'batch_data.settled_net_amount' => 47.00,
    ], $batchName);

    $batchResult = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->execute()->first();
    $this->assertEquals(0, array_sum($batchResult['validation']), 'Batch should validate: ' . print_r($batchResult['validation'], TRUE));

    $lines = [];
    foreach ($batchResult['csv_rows'] as $row) {
      $this->assertSame('02/01/2026', $row['DATE']);
      $lines[] = [$row['EXCH_RATE_DATE'], $row['row_type'], (string) $row['ACCT_NO'], (float) $row['DEBIT'], (float) $row['CREDIT']];
    }
    sort($lines);
    $this->assertEquals($expected, $lines);
  }

  public static function cckExchangeRateDateProvider(): array {
    return [
      'EUR' => ['EUR', [
        ['01/05/2026', 'donation', '43461', 0, 25],
        ['01/05/2026', 'donation_fee', '60931', 2, 0],
        ['01/20/2026', 'donation', '43461', 0, 20],
        ['01/20/2026', 'donation_fee', '60931', 1, 0],
        ['01/25/2026', 'donation', '43461', 0, 5],
        ['01/25/2026', 'donation_fee', '60931', 1, 0],
        ['02/01/2026', 'donation', '45050', 0, 7],
        ['02/01/2026', 'donation_fee', '60931', 1, 0],
        ['02/01/2026', 'refund', '43461', 5, 0],
      ]],
      'USD' => ['USD', [
        ['02/01/2026', 'donation', '43461', 0, 50],
        ['02/01/2026', 'donation', '45050', 0, 7],
        ['02/01/2026', 'donation_fee', '60931', 5, 0],
        ['02/01/2026', 'refund', '43461', 5, 0],
      ]],
    ];
  }

  /**
   * Other gateways' lines take the batch's settlement date, whatever the
   * contributions' own - in a non-USD batch too.
   */
  public function testExchangeRateDateIsTheBatchDateForOtherGateways(): void {
    $prefix = 'adyen_360';
    $batchName = "{$prefix}_EUR";
    foreach (['2026-01-05', '2026-01-20'] as $date) {
      $this->createQueueContribution([
        'contribution_settlement.settlement_batch_reference' => $batchName,
        'contribution_settlement.settlement_currency' => 'EUR',
        'contribution_settlement.settlement_date' => $date,
      ]);
    }
    $this->createBatch($batchName, 'EUR', '2026-02-01', 20.00, 2);

    $rows = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->execute()->first()['csv_rows'];
    $this->assertCount(1, $rows, 'Expected one donation row');
    $this->assertEquals(['02/01/2026'], array_values(array_unique(array_column($rows, 'EXCH_RATE_DATE'))));
  }

  /**
   * Interest lines take Finance's interest memo - '{gateway account} |
   * {deposit date} | Interest' - rather than the donations one.
   */
  public function testInterestTakesTheInterestMemo(): void {
    $prefix = 'cck_361';
    $batchName = "{$prefix}_USD";
    foreach (['GL43461' => 10.00, 'GL' . FinanceConstants::GL_INTEREST => 3.00] as $glCode => $amount) {
      $contributionID = $this->createQueueContribution([
        'total_amount' => $amount,
        'Gift_Data.Channel' => 'Planned Giving',
        'contribution_settlement.settlement_batch_reference' => $batchName,
        'contribution_settlement.settled_donation_amount' => $amount,
        'contribution_settlement.settlement_date' => '2026-02-01',
      ]);
      Contribution::update(FALSE)->addWhere('id', '=', $contributionID)->addValue('Gift_Data.gl_code', $glCode)->execute();
    }
    $this->createBatch($batchName, 'USD', '2026-02-01', 13.00, 2);

    $memos = [];
    foreach (WMFAudit::generateBatch(FALSE)->setBatchPrefix($prefix)->setIsDryRun(TRUE)->setIsOutputRows(TRUE)->execute()->first()['csv_rows'] as $row) {
      $memos[(string) $row['ACCT_NO']] = $row['MEMO'];
    }
    $this->assertSame('cck | 02/01/2026 | Interest', $memos['45050']);
    $this->assertStringEndsWith('Donations', $memos['43461']);
  }

  public static function manualBatchGatewayProvider(): array {
    return [
      'engage' => ['engage_341'],
      'ach' => ['ach_341'],
      'wire' => ['wire_341'],
      'bankcheck' => ['bankcheck_341'],
      'citibank' => ['citibank-public2_341'],
      'cck' => ['cck_341'],
      'boa' => ['boa_341'],
    ];
  }

  /**
   * Manually entered item counts (e.g. Engage's "Checks" column, or an ach/wire
   * transfer split into several contributions) can drift from the settled rows.
   * When the dollar totals reconcile, item_count is corrected rather than failing.
   *
   * @dataProvider manualBatchGatewayProvider
   */
  public function testManualItemCountMismatchCorrectedWhenTotalsMatch(string $prefix): void {
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-28';

    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 25.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    // item_count (2) deliberately wrong vs. the single settled row above,
    // but the dollar total (25.00) matches.
    $result = $this->runGenerate($batchName, $currency, $settlementDate, 25.00, 2, $prefix);

    $this->assertEquals(0, array_sum($result[0]['validation']), 'Batch should validate once item_count is self-corrected: ' . print_r($result[0]['validation'], TRUE));

    $batch = Batch::get(FALSE)
      ->addSelect('item_count')
      ->addWhere('name', '=', $batchName)
      ->execute()->single();
    $this->assertEquals(1, $batch['item_count'], 'Expected item_count to be corrected to the actual settled row count');
  }

  /**
   * Engage sometimes has a fee recorded against the individual contribution
   * but not at the batch level - the batch is entered with the full net
   * amount as "donation" and no fee, while the per-contribution data has the
   * real donation/fee split. Once the net settled amount already reconciles,
   * GenerateBatch should trust the per-contribution breakdown rather than
   * failing the batch over the fee/donation split alone.
   */
  public function testEngageFeeAndDonationSplitCorrectedWhenNetAmountMatches(): void {
    $prefix = 'engage_341';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-28';

    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      // A real (non-gateway-level) trxn_id, so the fee lands in the "Donation
      // Fees" branch of getBatchSql() rather than being excluded from every branch.
      'trxn_id' => 'engage check123',
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 23.00,
      'contribution_settlement.settled_fee_amount' => -2.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    // Batch entered with the full net amount (21.00) as "donation" and no
    // fee, but the row above actually has a 23.00 donation and a 2.00 fee -
    // the net amount still reconciles at 21.00.
    $result = $this->runGenerate($batchName, $currency, $settlementDate, 21.00, 1, $prefix);

    $this->assertEquals(0, array_sum($result[0]['validation']), 'Batch should validate once the fee/donation split is self-corrected: ' . print_r($result[0]['validation'], TRUE));

    $batch = Batch::get(FALSE)
      ->addSelect('batch_data.settled_donation_amount', 'batch_data.settled_fee_amount')
      ->addWhere('name', '=', $batchName)
      ->execute()->single();
    $this->assertEquals(23.00, (float) $batch['batch_data.settled_donation_amount'], 'Expected donation amount to be corrected to the per-contribution total');
    $this->assertEquals(-2.00, (float) $batch['batch_data.settled_fee_amount'], 'Expected fee amount to be corrected to the per-contribution total (negative)');
  }

  /**
   * A pushed batch that no longer validates does further forensics against the batch file.
   */
  public function testValidateReportsChangesSinceExport(): void {
    $batchName = 'adyen_3532_USD';
    $flippedID = $this->createSettledContribution($batchName, 10.00);
    $refundedID = $this->createSettledContribution($batchName, 7.00);
    $this->createBatch($batchName, 'USD', '2026-02-01', 17, 2);
    // As a confirmed push would, finalise the drafts & record the remote identifier.
    foreach ($this->generateCsv('adyen_3532')[0]['csv'] as $csvFile) {
      if (!empty($csvFile['file'])) {
        rename($csvFile['file'], substr($csvFile['file'], 0, -strlen('.draft.csv')) . '.csv');
      }
    }
    $this->markPushed($batchName, 'Exported');

    $addedID = $this->createSettledContribution($batchName, 5.00);
    // Totals-neutral on its own, but should still be reported.
    Contribution::update(FALSE)->addWhere('id', '=', $flippedID)->addValue('financial_type_id:name', 'Endowment Gift')->execute();
    // Refunded later, in another batch - not a change to what this batch journaled.
    Contribution::update(FALSE)->addWhere('id', '=', $refundedID)->setValues([
      'contribution_settlement.settlement_batch_reversal_reference' => 'adyen_3539_USD',
      'contribution_settlement.settled_reversal_amount' => -7.00,
    ])->execute();
    $batchID = Batch::get(FALSE)->addWhere('name', '=', $batchName)->execute()->single()['id'];
    $result = Batch::validate(FALSE)->addWhere('id', '=', $batchID)->execute()->first();

    $changes = $result['changes_since_export'];
    ksort($changes);
    $this->assertEquals([$flippedID, $addedID], array_keys($changes));
    $this->assertEquals([], $changes[$addedID]['exported']);
    $this->assertEquals('5.00', $changes[$addedID]['current'][0]['CREDIT']);
    $this->assertEquals('0', $changes[$flippedID]['exported'][0]['is_endowment']);
    $this->assertEquals('1', $changes[$flippedID]['current'][0]['is_endowment']);
    $this->assertEquals('needs_attention', $this->getBatchStatus($batchName));
  }

  private function createSettledContribution(string $batchName, float $amount): int {
    return $this->createQueueContribution([
      'total_amount' => $amount,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => $amount,
      'contribution_settlement.settlement_date' => '2026-02-01',
    ]);
  }

  /**
   * Once a batch has been pushed to Intacct the batch files on disk are treated as a record.
   *
   * When a re-validated batch is picked up again the existing files are
   * re-pushed (confirmed against the journal already in Intacct) rather
   * than regenerated - which also completes a Partially Exported batch.
   *
   * (A server admin would need to manually remove them to regenerate).
   */
  public function testExportedBatchFilesAreNotRegenerated(): void {
    $prefix = 'adyen_3531';
    $batchName = 'adyen_3531_USD';
    $this->createSettledContribution($batchName, 10.00);
    $this->addBatchWebResponses('10.00');
    $journalFile = $this->runGenerateWithGuzzle($batchName, 'USD', '2026-02-01', 10, 1, $prefix)[0]['csv']['journal_file']['file'];
    $this->assertEquals('Exported', $this->getBatchStatus($batchName));

    // A DONOTIMPORT row is skipped by PushJournal, so it marks the file without changing its totals.
    file_put_contents($journalFile, "marker\n", FILE_APPEND);
    Batch::update(FALSE)->addWhere('name', '=', $batchName)->addValue('status_id:name', 'validated')->execute();
    $this->addExistingJournalWebResponses('10.00');
    $result = $this->generateWithGuzzle($prefix);
    $this->assertEquals($journalFile, $result[0]['csv']['journal_file']['file']);
    $this->assertStringEndsWith("marker\n", file_get_contents($journalFile));
    $this->assertEquals('Exported', $this->getBatchStatus($batchName));
    // Lookup, details & lines - no post.
    $this->assertCount(3, $this->container, 'The existing journal should be confirmed, not re-posted');

    unlink($journalFile);
    Batch::update(FALSE)->addWhere('name', '=', $batchName)->addValue('status_id:name', 'validated')->execute();
    $this->addExistingJournalWebResponses('10.00');
    $this->generateWithGuzzle($prefix);
    $this->assertStringNotContainsString('marker', file_get_contents($journalFile), 'Manually removed files should be regenerated');
  }

  /**
   * A Partially Exported batch set back to validated is completed by
   * re-pushing its existing files - the journal already in Intacct is
   * confirmed and only the missing ones are posted.
   */
  public function testPartiallyExportedBatchIsCompletedFromExistingFiles(): void {
    $prefix = 'adyen_3533';
    $batchName = 'adyen_3533_USD';
    $this->createQueueContribution([
      'financial_type_id:name' => 'Endowment Gift',
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_date' => '2026-02-01',
    ]);
    $this->createQueueContribution([
      'total_amount' => 20.00,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 20.00,
      'contribution_settlement.settlement_date' => '2026-02-01',
    ]);
    // The main journal goes through, the endowment transfer fails.
    $this->addBatchWebResponses();
    $this->webResponses[] = new Response(500, [], 'Intacct is down');
    $this->runGenerateWithGuzzle($batchName, 'USD', '2026-02-01', 30, 2, $prefix);
    $this->assertEquals('Partially Exported', $this->getBatchStatus($batchName));

    Batch::update(FALSE)->addWhere('name', '=', $batchName)->addValue('status_id:name', 'validated')->execute();
    $this->addExistingJournalWebResponses('30.00');
    $this->addBatchWebResponses('10.00');
    $this->addBatchWebResponses('10.00');
    $this->generateWithGuzzle($prefix);

    $batch = Batch::get(FALSE)
      ->addSelect('status_id:name', 'batch_data.*')
      ->addWhere('name', '=', $batchName)
      ->execute()->single();
    $this->assertEquals('Exported', $batch['status_id:name']);
    $this->assertEquals('https://example.org', $batch['batch_data.remote_url_to_endowment']);
    $this->assertEquals('https://example.org', $batch['batch_data.remote_url_endowment_instance']);
    // Main journal confirmed (3 calls), both transfer journals posted (5 each).
    $this->assertCount(13, $this->container);
  }

  /**
   * Files are written as drafts & only finalised, with the breakdown
   * recorded, once Intacct confirms the journal.
   */
  public function testConfirmedPushFinalisesDraftFiles(): void {
    $prefix = 'adyen_3534';
    $batchName = 'adyen_3534_USD';
    $this->createSettledContribution($batchName, 10.00);
    $this->addBatchWebResponses('10.00');
    $journalFile = $this->runGenerateWithGuzzle($batchName, 'USD', '2026-02-01', 10, 1, $prefix)[0]['csv']['journal_file']['file'];

    $this->assertStringEndsWith($batchName . '_primary_journal.csv', $journalFile);
    $this->assertFileExists($journalFile);
    $this->assertFileDoesNotExist(substr($journalFile, 0, -strlen('.csv')) . '.draft.csv');
    $this->assertCount(1, BatchFinancialBreakdown::get(FALSE)->addWhere('batch_id', '=', $this->ids['Batch'][$batchName])->execute());
  }

  /**
   * A primary journal written as _journals.csv, before it was named for its
   * journal type, is renamed when the exported batch is re-pushed.
   */
  public function testLegacyPrimaryJournalFileIsRenamed(): void {
    $prefix = 'adyen_3536';
    $batchName = 'adyen_3536_USD';
    $this->createSettledContribution($batchName, 10.00);
    $this->addBatchWebResponses('10.00');
    $journalFile = $this->runGenerateWithGuzzle($batchName, 'USD', '2026-02-01', 10, 1, $prefix)[0]['csv']['journal_file']['file'];
    $legacyFile = substr($journalFile, 0, -strlen('primary_journal.csv')) . 'journals.csv';
    rename($journalFile, $legacyFile);

    Batch::update(FALSE)->addWhere('name', '=', $batchName)->addValue('status_id:name', 'validated')->execute();
    $this->addExistingJournalWebResponses('10.00');
    $result = $this->generateWithGuzzle($prefix);
    $this->assertEquals($journalFile, $result[0]['csv']['journal_file']['file']);
    $this->assertFileExists($journalFile);
    $this->assertFileDoesNotExist($legacyFile);
    $this->assertEquals('Exported', $this->getBatchStatus($batchName));
  }

  /**
   * A push Intacct doesn't confirm leaves only drafts, & records no breakdown.
   */
  public function testUnconfirmedPushLeavesDraftFiles(): void {
    $prefix = 'adyen_3535';
    $batchName = 'adyen_3535_USD';
    $this->createSettledContribution($batchName, 10.00);
    // Totals that don't match the csv, so the journal isn't confirmed.
    $this->addBatchWebResponses('99.00');
    $journalFile = $this->runGenerateWithGuzzle($batchName, 'USD', '2026-02-01', 10, 1, $prefix)[0]['csv']['journal_file']['file'];

    $this->assertStringEndsWith($batchName . '_primary_journal.draft.csv', $journalFile);
    $this->assertFileExists($journalFile);
    $this->assertFileDoesNotExist(substr($journalFile, 0, -strlen('.draft.csv')) . '.csv');
    $this->assertCount(0, BatchFinancialBreakdown::get(FALSE)->addWhere('batch_id', '=', $this->ids['Batch'][$batchName])->execute());
    $this->assertNotEquals('Exported', $this->getBatchStatus($batchName));
  }

  /**
   * Drafts Intacct has no journal for are discarded & the batch regenerated.
   */
  public function testDraftedBatchIsRegenerated(): void {
    $batchName = $this->leaveDrafts('adyen_3536');
    $this->webResponses = [];
    // The state check finds no journal, then the regenerated batch is pushed.
    $this->addWebResponse([]);
    $this->addBatchWebResponses('10.00');
    $result = $this->generateWithGuzzle('adyen_3536');

    $this->assertEquals(BatchState::DRAFTED, $result[0]['state']);
    $this->assertEquals('Exported', $this->getBatchStatus($batchName));
  }

  /**
   * A batch Intacct already holds whose contributions are unchanged is
   * recovered - its journal confirmed, not re-posted.
   */
  public function testHungBatchIsRecovered(): void {
    $batchName = $this->leaveDrafts('adyen_3537');
    // The state check & then the push each find the journal already in Intacct.
    $this->addExistingJournalWebResponses('10.00');
    $this->webResponses = array_merge($this->webResponses, $this->webResponses);
    $result = $this->generateWithGuzzle('adyen_3537');

    $this->assertEquals(BatchState::HUNG, $result[0]['state']);
    $this->assertEquals('Exported', $this->getBatchStatus($batchName));
    $this->assertFileDoesNotExist($this->getDraftJournalPath($batchName));
    $this->assertFileExists(substr($this->getDraftJournalPath($batchName), 0, -strlen('.draft.csv')) . '.csv');
    $this->assertCount(1, BatchFinancialBreakdown::get(FALSE)->addWhere('batch_id', '=', $this->ids['Batch'][$batchName])->execute());
    $this->assertCount(6, $this->container, 'The existing journal should be confirmed, not re-posted');
  }

  /**
   * A batch Intacct already holds whose contributions changed since its drafts
   * is left for attention, with its drafts kept.
   */
  public function testHungBatchWithChangedContributionsNeedsAttention(): void {
    $batchName = $this->leaveDrafts('adyen_3560');
    $contributionID = Contribution::get(FALSE)
      ->addWhere('contribution_settlement.settlement_batch_reference', '=', $batchName)
      ->execute()->single()['id'];
    Contribution::update(FALSE)->addWhere('id', '=', $contributionID)->addValue('financial_type_id:name', 'Endowment Gift')->execute();
    $this->addExistingJournalWebResponses('10.00');
    $result = $this->generateWithGuzzle('adyen_3560');

    $this->assertEquals(BatchState::HUNG, $result[0]['state']);
    $this->assertEquals([$contributionID], array_keys($result[0]['changes_since_export']));
    $this->assertEquals('needs_attention', $this->getBatchStatus($batchName));
    $this->assertFileExists($this->getDraftJournalPath($batchName));
    $this->assertCount(3, $this->container, 'Only the state check should reach Intacct');
  }

  /**
   * Drafts whose totals differ from the journal in Intacct are Broken.
   */
  public function testDraftsDifferingFromIntacctAreBroken(): void {
    $batchName = $this->leaveDrafts('adyen_3538');
    $this->addExistingJournalWebResponses('99.00');
    $result = $this->generateWithGuzzle('adyen_3538');

    $this->assertEquals(BatchState::BROKEN, $result[0]['state']);
    $this->assertEquals('needs_attention', $this->getBatchStatus($batchName));
    $this->assertFileExists($this->getDraftJournalPath($batchName));
  }

  /**
   * Generate a batch whose push fails before reaching Intacct, leaving drafts.
   */
  private function leaveDrafts(string $prefix): string {
    $batchName = $prefix . '_USD';
    $this->createSettledContribution($batchName, 10.00);
    $this->webResponses[] = new Response(500, [], 'Intacct is down');
    $this->runGenerateWithGuzzle($batchName, 'USD', '2026-02-01', 10, 1, $prefix);
    $this->assertFileExists($this->getDraftJournalPath($batchName));
    return $batchName;
  }

  private function getDraftJournalPath(string $batchName): string {
    return \Civi::settings()->get('wmf_audit_intact_files') . '/' . $batchName . '_primary_journal.draft.csv';
  }

  /**
   * Mock responses for a push that finds the journal already in Intacct.
   */
  private function addExistingJournalWebResponses(string $total): void {
    $this->webResponses = [];
    $this->addBatchWebResponses($total);
    // Drop the 'no existing journal' lookup & the post.
    array_splice($this->webResponses, 0, 2);
  }

  private function generateCsv(string $prefix): Result {
    return WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputCsv(TRUE)
      ->execute();
  }

  private function markPushed(string $batchName, string $status): void {
    $batchID = Batch::update(FALSE)
      ->addWhere('name', '=', $batchName)
      ->setValues(['batch_data.remote_identifier_foundation' => '456', 'status_id:name' => $status])
      ->execute()->single()['id'];
    BatchJournal::save(FALSE)
      ->addRecord(['batch_id' => $batchID, 'journal_type' => 'primary_journal', 'instance' => 'foundation', 'remote_identifier' => '456'])
      ->setMatch(['batch_id', 'journal_type'])
      ->execute();
  }

  private function getBatchStatus(string $batchName): string {
    return Batch::get(FALSE)->addWhere('name', '=', $batchName)->addSelect('status_id:name')->execute()->single()['status_id:name'];
  }

  /**
   * Create a total_verified Automatic Batch with the minimal batch_data fields.
   */
  private function createBatch(string $batchName, string $currency, string $settlementDate, float $net, int $itemCount, float $reversal = 0): void {
    $this->createTestEntity('Batch', [
      'name' => $batchName,
      // Not single() - testGenerateBatchFailedNoGatewayAccount uses a gateway with no account.
      'batch_data.settlement_gateway_account_id' => GatewayAccount::get(FALSE)->addWhere('name', '=', explode('_', $batchName)[0])->execute()->first()['id'] ?? NULL,
      'mode_id:name' => 'Automatic Batch',
      'status_id:name' => 'total_verified',
      'item_count' => $itemCount,

      // Totals used in GenerateBatch expected/validation:
      'batch_data.settlement_currency' => $currency,
      'batch_data.settlement_date' => $settlementDate,
      'batch_data.settled_donation_amount' => $net - $reversal,
      'batch_data.settled_reversal_amount' => $reversal,
      'batch_data.settled_fee_amount' => 0,
      'batch_data.settled_net_amount' => $net,
    ], $batchName);
  }

  /**
   * Create a contribution and set the Gift Data + Settlement custom fields entirely via API4.
   */
  private function createQueueContribution(array $spec): int {
    $defaults = [
      'receive_date' => date('Y-m-d H:i:s'),
      'total_amount' => 10.0,
      'currency' => 'USD',
      'financial_type_id:name' => 'Cash',
      'contact_id' => $this->createIndividual(),

      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,

      // Settlement (custom group civicrm_value_contribution_settlement):
      'contribution_settlement.settlement_batch_reference' => NULL,
      'contribution_settlement.settlement_batch_reversal_reference' => NULL,
      'contribution_settlement.settled_donation_amount' => 10.0,
      'contribution_settlement.settled_reversal_amount' => 0.0,
      'contribution_settlement.settled_fee_amount' => 0.0,
      'contribution_settlement.settled_fee_reversal_amount' => 0.0,
      'contribution_settlement.settlement_date' => date('Y-m-d'),
      'contribution_settlement.settlement_currency' => 'USD',
    ];
    return $this->createTestEntity('Contribution', array_merge($defaults, $spec))['id'];
  }

  /**
   * Parse the " | " memo into parts and return the COUNT(*) part if present.
   * Memo pattern in SQL:
   *   "<prefix> | <currency> | <start> | <end> | <COUNT> | Donations"
   */
  private function memoCount(array $row): ?int {
    if (empty($row['MEMO'])) {
      return NULL;
    }
    $parts = explode(' | ', $row['MEMO']);
    if (isset($parts[3]) && is_numeric($parts[3])) {
      return (int) $parts[3];
    }
    return NULL;
  }

  /**
   * @param string $batchName
   * @param string $currency
   * @param string $settlementDate
   * @param string $prefix
   *
   * @return \Civi\Api4\Generic\Result
   */
  public function runGenerate(string $batchName, string $currency, string $settlementDate, float $amount, $itemCount, string $prefix): Result {
    // Batch expected totals must match what GenerateBatch will compute, or it flags discrepancy.
    $this->createBatch($batchName, $currency, $settlementDate, $amount, $itemCount);
    try {
      return WMFAudit::generateBatch(FALSE)
        ->setBatchPrefix($prefix)
        ->setIsDryRun(TRUE)
        ->setIsOutputRows(TRUE)
        ->setIsOutputCsv(FALSE)
        ->execute();
    }
    catch (\CRM_Core_Exception $e) {
      $this->fail($e->getMessage());
    }
  }

  /**
   * A batch with no matching GatewayAccount can't be journaled.
   */
  public function testGenerateBatchFailedNoGatewayAccount(): void {
    $prefix = 'wronggateway';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-30';

    // Create a minimal batch that will be picked up by the action using the
    // helper from this test case.
    $this->createBatch($batchName, $currency, $settlementDate, 0.0, 0);

    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('No gateway account set for batch ' . $batchName);

    WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->execute();
  }

  /**
   * Stripe Major Gifts (stripemg) transactions are actually audited, and
   * trxn_id-prefixed, as 'stripe' - see GatewayAccount.gateway and T432813.
   *
   * getGatewayLevelTransactionExcludeClause() used to build its trxn_id LIKE
   * patterns from the raw batch name prefix ('stripemg'), so a gateway-level
   * fee row (trxn_id 'stripe fee ...') was never recognised as such: it fell
   * through into the per-transaction "Donation Fees" bucket instead of the
   * "Invoice Fees" bucket, and its row was silently dropped from the batch's
   * item count, causing a batch that should validate to report a discrepancy.
   *
   * @throws \CRM_Core_Exception
   */
  public function testGatewayLevelFeeIsClassifiedCorrectlyForStripeMg(): void {
    $prefix = 'stripemg_340';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-27';

    $this->createQueueContribution([
      'trxn_id' => 'stripe fee 555',
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settled_fee_amount' => -1.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);

    $this->createTestEntity('Batch', [
      'name' => $batchName,
      'batch_data.settlement_gateway_account_id' => $this->getGatewayAccountID('stripemg'),
      'mode_id:name' => 'Automatic Batch',
      'status_id:name' => 'total_verified',
      // The donation row and the gateway-level fee row each count as one item.
      'item_count' => 2,
      'batch_data.settlement_currency' => $currency,
      'batch_data.settlement_date' => $settlementDate,
      'batch_data.settled_donation_amount' => 10.00,
      'batch_data.settled_reversal_amount' => 0,
      'batch_data.settled_fee_amount' => -1.00,
      'batch_data.settled_net_amount' => 9.00,
    ], $batchName);

    $result = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix($prefix)
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->execute();

    $this->assertNotEmpty($result, 'Expected at least one batch result');
    $batchResult = $result[0];
    $this->assertEquals($batchName, $batchResult['batch']['name']);
    $this->assertEquals(0, array_sum($batchResult['validation']), 'Batch should validate once the gateway-level fee is correctly classified: ' . print_r($batchResult['validation'], TRUE));

    $rows = $batchResult['csv_rows'] ?? [];
    $feeRows = array_values(array_filter($rows, fn($r) => str_contains((string) ($r['MEMO'] ?? ''), 'Fees')));
    $this->assertCount(1, $feeRows, 'Expected a single fee row');
    $this->assertStringEndsWith('Invoice Fees', $feeRows[0]['MEMO'], 'Gateway-level stripe fee should be classified as an Invoice Fee, not a Donation Fee');
  }

  /**
   * The generated journal rows' vendor ID should come from the configured
   * GatewayAccount record for the batch's gateway, not a hard-coded array -
   * and different gateways should get their own distinct code.
   *
   * @throws \CRM_Core_Exception
   */
  public function testGeneratedRowsUseVendorCodeFromGatewayAccount(): void {
    $settlementDate = '2026-01-23';

    $adyenBatchName = 'adyen_337_USD';
    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $adyenBatchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => 'USD',
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $adyenResult = $this->runGenerate($adyenBatchName, 'USD', $settlementDate, 10, 1, 'adyen_337');
    $adyenRows = $adyenResult[0]['csv_rows'] ?? [];
    $this->assertNotEmpty($adyenRows);
    // Vendor code from GatewayAccount_adyen in GatewayAccount.mgd.php.
    $this->assertEquals('V01670', $adyenRows[0]['GLENTRY_VENDORID']);

    $dlocalBatchName = 'dlocal_337_USD';
    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $dlocalBatchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => 'USD',
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $dlocalResult = $this->runGenerate($dlocalBatchName, 'USD', $settlementDate, 10, 1, 'dlocal_337');
    $dlocalRows = $dlocalResult[0]['csv_rows'] ?? [];
    $this->assertNotEmpty($dlocalRows);
    // Vendor code from GatewayAccount_dlocal in GatewayAccount.mgd.php.
    $this->assertEquals('V04134', $dlocalRows[0]['GLENTRY_VENDORID']);
  }

  /**
   * The reversal row written to the journal CSV should use chariot's own
   * balancing_account_foundation (10951) from its GatewayAccount record,
   * not the common 11250 default that most other non-dlocal/paypal
   * gateway falls back to.
   *
   * @throws \League\Csv\Exception
   * @throws \League\Csv\UnavailableStream
   */
  public function testGeneratedJournalUsesBalancingAccountFromGatewayAccount(): void {
    $prefix = 'chariot_339';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-24';

    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createBatch($batchName, $currency, $settlementDate, 10, 1);
    try {
      $result = WMFAudit::generateBatch(FALSE)
        ->setBatchPrefix($prefix)
        ->setIsDryRun(TRUE)
        ->setIsOutputRows(TRUE)
        ->setIsOutputCsv(TRUE)
        ->execute();
    }
    catch (\CRM_Core_Exception $e) {
      $this->fail($e->getMessage());
    }

    $journalFile = $result[0]['csv']['journal_file']['file'] ?? NULL;
    $this->assertNotEmpty($journalFile, 'Expected a journal csv file to have been written');

    $reader = Reader::from($journalFile);
    $reader->setHeaderOffset(0);
    $balancingRows = array_values(array_filter(iterator_to_array($reader), function ($row) {
      return (string) ($row['ACCT_NO'] ?? '') === '10951';
    }));
    $this->assertNotEmpty($balancingRows, 'Expected a reversal row using chariot\'s own balancing account (10951)');
  }

  /**
   * An "endowment-first" gateway (GatewayAccount.is_endowment = 1) posts to
   * the Endowment Intacct instance as its primary journal, so a row that is
   * NOT itself an endowment-fund contribution is the one that needs
   * carving out - the reverse of the usual wmf->endowment transfer - and
   * journaling over to the wmf/foundation instance. See the
   * `elseif ($isEndowmentGateway ...)` branch in writeJournalToCsv().
   */
  public function testEndowmentGatewayCarvesOutNonEndowmentRowsToFoundation(): void {
    $prefix = 'endowtest_342';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-31';

    $this->createTestEntity('GatewayAccount', [
      'name' => 'endowtest',
      'gateway' => 'endowtest',
      'label' => 'Endowment Test Gateway',
      'is_endowment' => 1,
      'vendor_code_foundation' => 'VFOUNDTEST',
      'vendor_code_endowment' => 'VENDOWTEST',
      'balancing_account_foundation' => '11250',
    ]);

    $this->createQueueContribution([
      'financial_type_id:name' => 'Cash',
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createBatch($batchName, $currency, $settlementDate, 10, 1);

    try {
      $result = WMFAudit::generateBatch(FALSE)
        ->setBatchPrefix($prefix)
        ->setIsDryRun(TRUE)
        ->setIsOutputRows(TRUE)
        ->setIsOutputCsv(TRUE)
        ->execute();
    }
    catch (\CRM_Core_Exception $e) {
      $this->fail($e->getMessage());
    }

    $this->assertNotEmpty($result, 'Expected at least one batch result');
    $csvFiles = $result[0]['csv'] ?? [];
    $this->assertArrayHasKey('journal_foundation_from_endowment', $csvFiles, 'Expected a journal_foundation_from_endowment file for an endowment-first gateway');

    $reader = Reader::from($csvFiles['journal_foundation_from_endowment']['file']);
    $reader->setHeaderOffset(0);
    $rows = iterator_to_array($reader);

    $vendorRows = array_values(array_filter($rows, fn($r) => ($r['GLENTRY_VENDORID'] ?? '') === 'VFOUNDTEST'));
    $this->assertNotEmpty($vendorRows, "Expected the foundation-bound journal to use the gateway's foundation vendor code");

    // 27375 = GL_BALANCING_ACCOUNT_WMF_INSTANCE.
    $balancingRows = array_values(array_filter($rows, fn($r) => (string) ($r['ACCT_NO'] ?? '') === '27375'));
    $this->assertNotEmpty($balancingRows, 'Expected a balancing row using the WMF instance balancing account');
    // Foundation lines take the DEPT_ID of the revenue account (43481), as
    // in a foundation batch journal.
    $this->assertEquals(['CC-1005'], array_values(array_unique(array_column($rows, 'DEPT_ID'))));
  }

  /**
   * An endowment-gateway batch's journals are recorded as the endowment
   * primary journal plus the transfer pair to the foundation.
   */
  public function testEndowmentGatewayRecordsItsJournals(): void {
    $prefix = 'endowtest_345';
    $batchName = "{$prefix}_USD";
    $this->createTestEntity('GatewayAccount', [
      'name' => 'endowtest',
      'gateway' => 'endowtest',
      'label' => 'Endowment Test Gateway',
      'is_endowment' => 1,
      'balancing_account_foundation' => '11250',
    ]);
    $this->createQueueContribution([
      'financial_type_id:name' => 'Cash',
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => 'USD',
      'contribution_settlement.settlement_date' => '2026-01-31',
    ]);
    // Primary journal, then the transfer out & in.
    $this->addBatchWebResponses('10.00');
    $this->addBatchWebResponses('10.00');
    $this->addBatchWebResponses('10.00');
    $this->runGenerateWithGuzzle($batchName, 'USD', '2026-01-31', 10, 1, $prefix);

    $batchID = Batch::get(FALSE)->addWhere('name', '=', $batchName)->execute()->single()['id'];
    $journals = (array) BatchJournal::get(FALSE)
      ->addWhere('batch_id', '=', $batchID)
      ->addSelect('journal_type', 'instance', 'suffix')
      ->execute()->indexBy('journal_type');
    $this->assertEquals([
      'primary_journal' => ['journal_type' => 'primary_journal', 'instance' => 'endowment', 'suffix' => ''],
      'endowment_to_foundation' => ['journal_type' => 'endowment_to_foundation', 'instance' => 'endowment', 'suffix' => 'f'],
      'foundation_from_endowment' => ['journal_type' => 'foundation_from_endowment', 'instance' => 'foundation', 'suffix' => 'f'],
    ], array_map(fn($journal) => array_diff_key($journal, ['id' => 1]), $journals));
  }

  /**
   * A foundation batch's cost centre comes from the account the row was
   * coded to - CC-1004 for a major gifts account, CC-1005 otherwise.
   */
  public function testFoundationBatchSetsCostCentreFromAccountCode(): void {
    $prefix = 'adyen_333';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-20';

    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      // Major gifts appeal => GL43487.
      'Gift_Data.Appeal' => 'MGGO26',
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 20.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $result = $this->runGenerate($batchName, $currency, $settlementDate, 30, 2, $prefix);

    $deptIDs = $this->getDonationRowDeptIDs($result[0]['csv_rows']);
    // 43487 = Major Gifts - <$10K, 43481 = Online Banner Contributions.
    $this->assertSame('CC-1004', $deptIDs['43487'] ?? NULL, 'Major gift row should use the major gifts cost centre');
    $this->assertSame('CC-1005', $deptIDs['43481'] ?? NULL, 'Other rows should use the online fundraising cost centre');
  }

  /**
   * Endowment journals carry no cost centre at all - even a major gift, which
   * would be CC-1004 on a foundation batch, comes through with DEPT_ID empty.
   */
  public function testEndowmentGatewayLeavesDeptIDEmpty(): void {
    $prefix = 'endowtest_342';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-01-31';

    $this->createTestEntity('GatewayAccount', [
      'name' => 'endowtest',
      'gateway' => 'endowtest',
      'label' => 'Endowment Test Gateway',
      'is_endowment' => 1,
      'vendor_code_foundation' => 'VFOUNDTEST',
      'vendor_code_endowment' => 'VENDOWTEST',
      'balancing_account_foundation' => '11250',
    ]);
    $this->createQueueContribution([
      'financial_type_id:name' => 'Endowment Gift',
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 1,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settled_fee_amount' => -0.50,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $result = $this->runGenerate($batchName, $currency, $settlementDate, 9.50, 1, $prefix);

    $deptIDs = $this->getDonationRowDeptIDs($result[0]['csv_rows']);
    $this->assertNotEmpty($deptIDs, 'Expected a donation row to check DEPT_ID on');
    foreach ($deptIDs as $accountCode => $deptID) {
      $this->assertSame('', $deptID, "Endowment batches should have no cost centre - account $accountCode");
    }
    // Fee rows too - CC-1014 is rejected by the endowment instance (T444243).
    $feeRows = 0;
    foreach ($result[0]['csv_rows'] as $row) {
      if (str_contains((string) $row['MEMO'], 'Fees')) {
        $feeRows++;
        $this->assertSame('', (string) $row['DEPT_ID'], 'Endowment fee rows should have no cost centre');
      }
    }
    $this->assertSame(1, $feeRows, 'Expected one fee row');
  }

  /**
   * DEPT_ID of each donation row in $rows, keyed by its account code. Donation
   * rows are the only ones getDeptIDClause() feeds - fee, invoice-fee and
   * adjustment rows all hard-code CC-1014.
   */
  private function getDonationRowDeptIDs(array $rows): array {
    $deptIDs = [];
    foreach ($rows as $row) {
      // Endowment donation rows carry a memo suffix after " Donations", so
      // this can't be an ends-with. "Donation Fees" doesn't match either way.
      if (str_contains((string) $row['MEMO'], 'Donations')) {
        $deptIDs[(string) $row['ACCT_NO']] = (string) $row['DEPT_ID'];
      }
    }
    return $deptIDs;
  }

  /**
   * An adjustment batch's journals come from a FinancialDataAdjustment row,
   * not from settlement data, so the settlement sweep has to leave it alone -
   * otherwise it finds no settled rows at all, fails validation and flips the
   * batch to needs_attention behind ReserveAdjustmentBatches' back.
   */
  public function testAdjustmentBatchIsNotSweptBySettlementRun(): void {
    $batchName = 'adjustment_347_USD';
    $this->createTestEntity('Batch', [
      'name' => $batchName,
      'batch_data.settlement_gateway_account_id' => $this->getGatewayAccountID('adyen'),
      'mode_id:name' => 'Adjustment Batch',
      'status_id:name' => 'total_verified',
      'item_count' => 1,
      'batch_data.settlement_currency' => 'USD',
      'batch_data.settlement_date' => '2026-02-04',
      'batch_data.settled_donation_amount' => 10.00,
      'batch_data.settled_net_amount' => 10.00,
    ], $batchName);

    $result = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix('adjustment_347')
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->execute();

    $this->assertCount(0, $result, 'The settlement sweep should not pick up an adjustment batch');
    $batch = Batch::get(FALSE)
      ->addWhere('name', '=', $batchName)
      ->addSelect('status_id:name')
      ->execute()->single();
    $this->assertEquals('total_verified', $batch['status_id:name'], 'Its status should be untouched');
  }

  /**
   * Consequence of the mode list being an allow list: mode_id is nullable and
   * NULL is not IN anything, so a batch with no mode set is left alone rather
   * than exported. Both of the places that create batches set a mode, so this
   * pins the fail-closed choice rather than a case we expect to meet.
   */
  public function testBatchWithNoModeIsNotSwept(): void {
    $batchName = 'adyen_348_USD';
    // Deliberately no mode_id.
    $this->createTestEntity('Batch', [
      'name' => $batchName,
      'batch_data.settlement_gateway_account_id' => $this->getGatewayAccountID('adyen'),
      'status_id:name' => 'total_verified',
      'item_count' => 1,
      'batch_data.settlement_currency' => 'USD',
      'batch_data.settlement_date' => '2026-02-04',
      'batch_data.settled_donation_amount' => 10.00,
      'batch_data.settled_net_amount' => 10.00,
    ], $batchName);

    $result = WMFAudit::generateBatch(FALSE)
      ->setBatchPrefix('adyen_348')
      ->setIsDryRun(TRUE)
      ->setIsOutputRows(TRUE)
      ->execute();

    $this->assertCount(0, $result, 'A batch with no mode set is not one of the exportable modes');
  }

  /**
   * While something else (e.g. Civi\WMFHook\FinancialDataChange::pre())
   * holds the settlement batch lock, GenerateBatch must not export it this
   * run - otherwise it could race a pending financial-data correction and
   * export a journal for stale gl_code/financial_type values.
   */
  public function testLockedBatchIsSkippedThisRun(): void {
    $prefix = 'adyen_346';
    $batchName = "{$prefix}_USD";
    $currency = 'USD';
    $settlementDate = '2026-02-01';

    $this->createQueueContribution([
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10.00,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ]);
    $this->addBatchWebResponses();

    $competingLock = $this->acquireCompetingLock(FinanceConstants::BATCH_LOCK_PREFIX . $batchName);
    $this->runGenerateWithGuzzle($batchName, $currency, $settlementDate, 10, 1, $prefix);

    $this->assertEmpty($this->container, 'No Intacct calls should be made while the batch is locked');
    $batch = Batch::get(FALSE)
      ->addWhere('name', '=', $batchName)
      ->addSelect('status_id:name')
      ->execute()->single();
    $this->assertEquals('total_verified', $batch['status_id:name'], 'Batch status should be untouched while locked');

    // Release the competing connection's lock now that the assertions
    // above are done with it.
    $competingLock->disconnect();
  }

  /**
   * @param string $batchName
   * @param string $currency
   * @param string $settlementDate
   * @param float $amount
   * @param int $itemCount
   * @param string $prefix
   *
   * @return \Civi\Api4\Generic\Result
   */
  public function runGenerateWithGuzzle(string $batchName, string $currency, string $settlementDate, float $amount, int $itemCount, string $prefix): Result {
    // Batch expected totals must match what GenerateBatch will compute, or it flags discrepancy.
    $this->createBatch($batchName, $currency, $settlementDate, $amount, $itemCount);
    return $this->generateWithGuzzle($prefix);
  }

  /**
   * Run GenerateBatch for an existing batch, pushing via the mocked api.
   */
  public function generateWithGuzzle(string $prefix): Result {
    try {
      $this->mockIntacct();
      return WMFAudit::generateBatch(FALSE)
        ->setBatchPrefix($prefix)
        ->setIsDryRun(FALSE)
        ->setIsOutputRows(TRUE)
        ->setIsOutputCsv(TRUE)
        ->setOutputMethod('api')
        ->execute();
    }
    catch (\CRM_Core_Exception $e) {
      $this->fail($e->getMessage());
    }
  }

}
