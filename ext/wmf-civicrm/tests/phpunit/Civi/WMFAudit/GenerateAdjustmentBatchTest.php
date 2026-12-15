<?php

namespace Civi\WMFAudit;

use Civi\Api4\Batch;
use Civi\Api4\BatchJournal;
use Civi\Api4\CustomValue;
use Civi\Api4\WMFAudit;

/**
 * @group WmfAudit
 */
class GenerateAdjustmentBatchTest extends BaseAuditTestCase {

  protected string $gateway = '';

  private const ORIGINAL_BATCH = 'adyen_353_USD';

  public function tearDown(): void {
    Batch::delete(FALSE)->addWhere('name', 'LIKE', 'adjustment_%')->execute();
    Batch::delete(FALSE)->addWhere('name', '=', self::ORIGINAL_BATCH)->execute();
    parent::tearDown();
  }

  /**
   * The whole way through in one call: reserve a batch, journal it, push it,
   * and only then call the correction done.
   */
  public function testCorrectionIsReservedJournalledPushedAndClosed(): void {
    $adjustmentID = $this->createAdjustment();
    // One journal - a GL recode stays on one entity.
    $this->addBatchWebResponses('10.00');
    $this->mockIntacct();

    $result = WMFAudit::generateAdjustmentBatch(FALSE)->execute();

    $this->assertCount(1, $result);
    $this->assertEquals('complete', $result[0]['status']);
    $batchName = 'adjustment_' . $adjustmentID . '_USD';
    $this->assertEquals($batchName, $result[0]['batch']);

    $adjustment = $this->getAdjustment($adjustmentID);
    $this->assertEquals('complete', $adjustment['status']);
    $this->assertEquals($batchName, $adjustment['adjustment_batch_reference']);

    $batch = Batch::get(FALSE)
      ->addWhere('name', '=', $batchName)
      ->addSelect('id', 'status_id:name', 'batch_data.remote_url_foundation')
      ->execute()->single();
    $this->assertEquals('Exported', $batch['status_id:name']);
    $this->assertEquals('https://example.org', $batch['batch_data.remote_url_foundation']);
    $journal = BatchJournal::get(FALSE)->addWhere('batch_id', '=', $batch['id'])->execute()->single();
    $this->assertEquals(['primary_journal', 'foundation', '', 'https://example.org'], [$journal['journal_type'], $journal['instance'], $journal['suffix'], $journal['remote_url']]);
  }

  /**
   * Nothing confirmed by Intacct means the correction is not done, and is
   * not something to keep retrying unattended either.
   */
  public function testUnconfirmedPushLeavesItNeedingAttention(): void {
    $adjustmentID = $this->createAdjustment();
    // Totals that do not match the csv - PushJournal rejects the journal.
    $this->addBatchWebResponses('99.00');
    $this->mockIntacct();

    $result = WMFAudit::generateAdjustmentBatch(FALSE)->execute();

    $this->assertEquals('needs_attention', $result[0]['status']);
    $adjustment = $this->getAdjustment($adjustmentID);
    $this->assertEquals('needs_attention', $adjustment['status']);
    $this->assertNotEmpty($adjustment['status_note']);
  }

  /**
   * A dry run posts nothing, so the correction stays pending for the real run.
   */
  public function testDryRunLeavesItPending(): void {
    $adjustmentID = $this->createAdjustment();
    $this->addBatchWebResponses('10.00');
    $this->mockIntacct();

    $result = WMFAudit::generateAdjustmentBatch(FALSE)->setIsDryRun(TRUE)->execute();

    $this->assertEquals('pending', $result[0]['status']);
    $adjustment = $this->getAdjustment($adjustmentID);
    $this->assertEquals('pending', $adjustment['status']);
    $this->assertEmpty($adjustment['status_note']);
  }

  /**
   * Safe to leave on a cron - a correction already taken through is not
   * journaled or pushed a second time.
   */
  public function testCompletedCorrectionIsNotRedone(): void {
    $this->createAdjustment();
    $this->addBatchWebResponses('10.00');
    $this->mockIntacct();
    WMFAudit::generateAdjustmentBatch(FALSE)->execute();
    $callsAfterFirstRun = count($this->container);

    $secondRun = WMFAudit::generateAdjustmentBatch(FALSE)->execute();

    $this->assertCount(0, $secondRun, 'A completed correction should not be picked up again');
    $this->assertCount($callsAfterFirstRun, $this->container, 'No further Intacct calls should be made');
  }

  private function createAdjustment(): int {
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
      'contribution_settlement.settlement_date' => '2026-02-07',
    ])['id'];
    $this->createTestEntity('Batch', [
      'name' => self::ORIGINAL_BATCH,
      'mode_id:name' => 'Automatic Batch',
      'status_id:name' => 'Exported',
      'item_count' => 1,
      'batch_data.settlement_currency' => 'USD',
      'batch_data.settlement_date' => '2026-02-07',
      'batch_data.settlement_gateway' => 'adyen',
    ], self::ORIGINAL_BATCH);
    return CustomValue::create('FinancialDataAdjustment', FALSE)
      ->setValues([
        'entity_id' => $contributionID,
        'gl_code_before' => '43481',
        'gl_code_after' => '43484',
        'is_endowment_before' => FALSE,
        'is_endowment_after' => FALSE,
        'status' => 'pending',
        'original_batch' => self::ORIGINAL_BATCH,
        'created_date' => date('Y-m-d H:i:s'),
        'modified_date' => date('Y-m-d H:i:s'),
      ])->execute()->first()['id'];
  }

  private function getAdjustment(int $id): array {
    return (array) CustomValue::get('FinancialDataAdjustment', FALSE)
      ->addWhere('id', '=', $id)
      ->execute()->single();
  }

}
