<?php

namespace Civi\Api4\Action\Batch;

use Civi\Api4\Batch;
use Civi\Api4\BatchFinancialBreakdown;
use Civi\Api4\Contribution;
use Civi\Api4\CustomValue;
use Civi\Api4\WMFAudit;
use Civi\WMFAudit\BaseAuditTestCase;

/**
 * @group Adyen
 * @group WmfAudit
 */
class ValidateTest extends BaseAuditTestCase {

  protected string $gateway = '';

  public function tearDown(): void {
    Batch::delete(FALSE)->addWhere('name', 'LIKE', 'adyen_419%')->execute();
    Batch::delete(FALSE)->addWhere('name', 'LIKE', 'adjustment_419%')->execute();
    parent::tearDown();
  }

  /**
   * Adjustment Batches have no settlement totals, so validating one should
   * not run the settlement checks or flag it needs_attention.
   */
  public function testAdjustmentBatchIsNotValidatedAsSettlementBatch(): void {
    $batchID = $this->createTestEntity('Batch', [
      'name' => 'adjustment_4191_USD',
      'mode_id:name' => 'Adjustment Batch',
      'status_id:name' => 'Open',
      'item_count' => 1,
      'batch_data.settled_donation_amount' => 10.00,
      'batch_data.settlement_currency' => 'USD',
      'batch_data.settlement_date' => '2026-01-26',
    ], 'adjustment_4191_USD')['id'];

    $result = Batch::validate(FALSE)->addWhere('id', '=', $batchID)->execute()->first();

    $this->assertNotEmpty($result['skipped']);
    $batch = Batch::get(FALSE)->addSelect('status_id:name')->addWhere('id', '=', $batchID)->execute()->single();
    $this->assertEquals('Open', $batch['status_id:name']);
  }

  /**
   * T419097: an Exported batch that no longer reconciles (e.g. a donation
   * was added to CiviCRM after the batch was exported) should be flagged
   * needs_attention, not left looking trustworthy just because it is old.
   */
  public function testExportedBatchThatNoLongerReconcilesIsFlagged(): void {
    $batchName = 'adyen_4190_USD';
    $this->createQueueContribution($batchName, 10.00, 'USD', '2026-01-26');
    $batchId = $this->createBatchEntity($batchName, 'USD', '2026-01-26', 10.00, 1, 'Exported');

    // Simulate a donation having been added after export: the live SQL total
    // (10, from the one contribution above) no longer matches the total the
    // batch was exported with (30).
    Batch::update(FALSE)
      ->addWhere('id', '=', $batchId)
      ->setValues([
        'batch_data.settled_net_amount' => 30.00,
        'batch_data.settled_donation_amount' => 30.00,
      ])->execute();

    Batch::validate(FALSE)->addWhere('id', '=', $batchId)->execute();

    $batch = Batch::get(FALSE)->addSelect('status_id:name')->addWhere('id', '=', $batchId)->execute()->single();
    $this->assertEquals('needs_attention', $batch['status_id:name'], 'A previously-Exported batch that no longer reconciles should be flagged for attention');
  }

  /**
   * A GL code change on an exported batch is recorded as a financial
   * adjustment, which accounts for the change - so the batch stays valid, &
   * the explanation mentions the adjustment.
   */
  public function testGLCodeChangeAccountedForByAdjustment(): void {
    [$batchID, $contributionID] = $this->exportBatch('adyen_4194_USD');
    $result = Batch::validate(FALSE)->addWhere('id', '=', $batchID)->execute()->first();
    $this->assertEquals([], $result['gl_code_discrepancies']);

    $this->changeGLCode($contributionID, 'GL43485');
    $result = Batch::validate(FALSE)->addWhere('id', '=', $batchID)->execute()->first();
    $this->assertEquals([], $result['gl_code_discrepancies']);
    $this->assertCount(1, $result['gl_code_adjustments']);
    $this->assertEquals('pending', $result['gl_code_adjustments'][0]['status']);
    $this->assertStringContainsString('Financial adjustments: 1 (1 pending)', $result['explanation']);
    $this->assertEquals('Exported', $this->getBatchStatus($batchID));
  }

  /**
   * The batch's generated files are listed - finalised once exported.
   */
  public function testValidateListsGeneratedFiles(): void {
    [$batchID] = $this->exportBatch('adyen_4193_USD');
    $files = Batch::validate(FALSE)->addWhere('id', '=', $batchID)->execute()->first()['files'];
    $this->assertEquals([], $files['draft']);
    $finalFiles = [];
    foreach ($files['final'] as $file) {
      $finalFiles[] = basename($file);
    }
    $this->assertEquals(['adyen_4193_USD_details.csv', 'adyen_4193_USD_primary_journal.csv'], $finalFiles);
  }

  /**
   * Complete adjustments on a valid batch need no mention in the explanation.
   */
  public function testCompleteAdjustmentsNotMentioned(): void {
    [$batchID, $contributionID] = $this->exportBatch('adyen_4199_USD');
    $this->changeGLCode($contributionID, 'GL43485');
    CustomValue::update('FinancialDataAdjustment', FALSE)->addWhere('entity_id', '=', $contributionID)->addValue('status', 'complete')->execute();

    $result = Batch::validate(FALSE)->addWhere('id', '=', $batchID)->execute()->first();
    $this->assertTrue($result['is_valid']);
    $this->assertStringNotContainsString('Financial adjustments', $result['explanation'] ?? '');
  }

  /**
   * A GL code change with no adjustment to account for it is flagged, even
   * though the batch's totals still add up.
   */
  public function testUnaccountedGLCodeChangeIsFlagged(): void {
    [$batchID, $contributionID] = $this->exportBatch('adyen_4196_USD');
    $this->changeGLCode($contributionID, 'GL43485');
    CustomValue::update('FinancialDataAdjustment', FALSE)->addWhere('entity_id', '=', $contributionID)->addValue('status', 'cancelled')->execute();

    $result = Batch::validate(FALSE)->addWhere('id', '=', $batchID)->execute()->first();
    $this->assertEquals([
      '43481 annual_fund' => ['journaled' => 10.0, 'exported' => 10.0, 'adjusted' => 10.0, 'current' => 0.0],
      '43485 annual_fund' => ['journaled' => 0.0, 'exported' => 0.0, 'adjusted' => 0.0, 'current' => 10.0],
    ], $result['gl_code_discrepancies']);
    $batch = Batch::get(FALSE)->addSelect('status_id:name', 'batch_data.last_discrepancy')->addWhere('id', '=', $batchID)->execute()->single();
    $this->assertEquals('needs_attention', $batch['status_id:name']);
    // The settlement totals still match.
    $this->assertEquals(0, $batch['batch_data.last_discrepancy']);
  }

  /**
   * The adjustments for a change that was changed back cancel out - the batch
   * stays valid.
   */
  public function testAdjustmentsForRevertedChangeCancelOut(): void {
    [$batchID, $contributionID] = $this->exportBatch('adyen_4197_USD');
    $this->changeGLCode($contributionID, 'GL43485');
    $this->changeGLCode($contributionID, 'GL43481');

    $result = Batch::validate(FALSE)->addWhere('id', '=', $batchID)->execute()->first();
    $this->assertEquals([], $result['gl_code_discrepancies']);
    $this->assertStringContainsString('Financial adjustments: 2 (2 pending)', $result['explanation']);
  }

  /**
   * An adjustment for a change that was changed back, with nothing recorded
   * for changing it back, is flagged - journaling it would move the amount.
   */
  public function testAdjustmentWithoutItsReversalIsFlagged(): void {
    [$batchID, $contributionID] = $this->exportBatch('adyen_4198_USD');
    $this->changeGLCode($contributionID, 'GL43485');
    $this->changeGLCode($contributionID, 'GL43481');
    $reversal = CustomValue::get('FinancialDataAdjustment', FALSE)->addWhere('entity_id', '=', $contributionID)->addOrderBy('id', 'DESC')->execute()->first();
    CustomValue::update('FinancialDataAdjustment', FALSE)->addWhere('id', '=', $reversal['id'])->addValue('status', 'cancelled')->execute();

    $result = Batch::validate(FALSE)->addWhere('id', '=', $batchID)->execute()->first();
    $this->assertEquals([
      '43481 annual_fund' => ['journaled' => 10.0, 'exported' => 10.0, 'adjusted' => 0.0, 'current' => 10.0],
      '43485 annual_fund' => ['journaled' => 0.0, 'exported' => 0.0, 'adjusted' => 10.0, 'current' => 0.0],
    ], $result['gl_code_discrepancies']);
    $this->assertEquals('needs_attention', $this->getBatchStatus($batchID));
  }

  /**
   * A breakdown that doesn't match the exported details file is flagged.
   */
  public function testBreakdownNotMatchingExportedFileIsFlagged(): void {
    [$batchID] = $this->exportBatch('adyen_4195_USD');
    BatchFinancialBreakdown::update(FALSE)->addWhere('batch_id', '=', $batchID)->addValue('amount', 12)->execute();
    $result = Batch::validate(FALSE)->addWhere('id', '=', $batchID)->execute()->first();
    $this->assertEquals([
      '43481 annual_fund' => ['journaled' => 12.0, 'exported' => 10.0, 'adjusted' => 12.0, 'current' => 10.0],
    ], $result['gl_code_discrepancies']);
  }

  private function changeGLCode(int $contributionID, string $glCode): void {
    Contribution::update(FALSE)->addWhere('id', '=', $contributionID)->addValue('Gift_Data.gl_code', $glCode)->execute();
  }

  private function getBatchStatus(int $batchID): string {
    return Batch::get(FALSE)->addSelect('status_id:name')->addWhere('id', '=', $batchID)->execute()->single()['status_id:name'];
  }

  /**
   * Export a batch of one 10 USD Mobile Banner (GL 43481) donation through the
   * mocked Intacct api.
   *
   * @return int[]
   *   The batch & contribution ids.
   */
  private function exportBatch(string $batchName): array {
    $contributionID = $this->createQueueContribution($batchName, 10.00, 'USD', '2026-01-26');
    $batchID = $this->createBatchEntity($batchName, 'USD', '2026-01-26', 10.00, 1, 'total_verified');
    $this->addBatchWebResponses('10.00');
    $this->mockIntacct();
    WMFAudit::generateBatch(FALSE)
      ->setId($batchID)
      ->setIsDryRun(FALSE)
      ->setIsOutputCsv(TRUE)
      ->setOutputMethod('api')
      ->setEmailSummaryAddress('')
      ->execute();
    $this->assertEquals('Exported', Batch::get(FALSE)->addSelect('status_id:name')->addWhere('id', '=', $batchID)->execute()->single()['status_id:name']);
    return [$batchID, $contributionID];
  }

  private function createQueueContribution(string $batchName, float $amount, string $currency, string $settlementDate): int {
    return $this->createTestEntity('Contribution', [
      'receive_date' => date('Y-m-d H:i:s'),
      'total_amount' => $amount,
      'currency' => $currency,
      'financial_type_id:name' => 'Cash',
      'contact_id' => $this->createIndividual(),
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => $amount,
      'contribution_settlement.settlement_currency' => $currency,
      'contribution_settlement.settlement_date' => $settlementDate,
    ])['id'];
  }

  private function createBatchEntity(string $batchName, string $currency, string $settlementDate, float $net, int $itemCount, string $status): int {
    return $this->createTestEntity('Batch', [
      'name' => $batchName,
      'batch_data.settlement_gateway_account_id' => $this->getGatewayAccountID('adyen'),
      'mode_id:name' => 'Automatic Batch',
      'status_id:name' => $status,
      'item_count' => $itemCount,
      'batch_data.settlement_currency' => $currency,
      'batch_data.settlement_date' => $settlementDate,
      'batch_data.settled_donation_amount' => $net,
      'batch_data.settled_reversal_amount' => 0,
      'batch_data.settled_fee_amount' => 0,
      'batch_data.settled_net_amount' => $net,
      'batch_data.last_successful_total_verification_date' => date('Y-m-d H:i:s'),
    ], $batchName)['id'];
  }

}
