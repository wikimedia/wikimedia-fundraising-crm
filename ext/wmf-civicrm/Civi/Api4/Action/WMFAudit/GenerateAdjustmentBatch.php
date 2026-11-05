<?php

namespace Civi\Api4\Action\WMFAudit;

use Civi\Api4\Batch;
use Civi\Api4\CustomValue;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\Api4\WMFAudit;
use Civi\WMFBatch\FinanceConstants;

/**
 * Take every outstanding GL correction all the way to Intacct.
 *
 * The three steps are callable on their own - reserve a batch, generate its
 * journals, push them - and this is what runs them in order, so there is a
 * single thing for cron to call. It also closes the adjustment off, which
 * none of the three can do alone: only here do we know a correction has
 * both been journaled and confirmed.
 *
 * Safe to re-run. Reserving skips adjustments that already have a batch,
 * and anything already complete is not picked up again.
 *
 * @method $this setIsDryRun(bool $isDryRun)
 */
class GenerateAdjustmentBatch extends AbstractAction {

  /**
   * Is this a dry run (if so do not push to the api).
   *
   * @var bool
   */
  protected bool $isDryRun = FALSE;

  /**
   * @param Result $result
   *   One record per adjustment worked on: its id, its batch, and how it
   *   finished.
   *
   * @throws \CRM_Core_Exception
   */
  public function _run(Result $result): void {
    WMFAudit::reserveAdjustmentBatches($this->getCheckPermissions())->execute();
    foreach ($this->getReservedAdjustments() as $adjustment) {
      $result[] = [
        'id' => $adjustment['id'],
        'batch' => $adjustment['adjustment_batch_reference'],
      ] + $this->processUnderLock($adjustment['id']);
    }
  }

  /**
   * Adjustments that have a batch but have not been journaled to Intacct.
   *
   * @throws \CRM_Core_Exception
   */
  private function getReservedAdjustments(): iterable {
    return CustomValue::get('FinancialDataAdjustment', FALSE)
      ->addWhere('status', '=', 'pending')
      ->addWhere('adjustment_batch_reference', 'IS NOT NULL')
      ->addOrderBy('id')
      ->execute();
  }

  /**
   * Journal and push one adjustment, holding its lock throughout.
   *
   * Same lock the reservation takes, and for the same reason - and, as
   * there, the list we are walking is a snapshot, so the row is re-read
   * inside the lock rather than trusted from the query.
   *
   * @throws \CRM_Core_Exception
   */
  private function processUnderLock(int $adjustmentID): array {
    $lock = \Civi::lockManager()->acquire(FinanceConstants::ADJUSTMENT_LOCK_PREFIX . $adjustmentID);
    if (!$lock->isAcquired()) {
      return ['status' => 'pending', 'message' => 'locked by another run'];
    }
    try {
      $adjustment = CustomValue::get('FinancialDataAdjustment', FALSE)
        ->addWhere('id', '=', $adjustmentID)
        ->execute()->first();
      if (!$adjustment || $adjustment['status'] !== 'pending' || empty($adjustment['adjustment_batch_reference'])) {
        return ['status' => 'pending', 'message' => 'already handled by another run'];
      }
      return $this->process($adjustment);
    }
    catch (\Exception $e) {
      // One bad correction should not stop the rest of the queue.
      return $this->finish($adjustmentID, 'error', $e->getMessage());
    }
    finally {
      $lock->release();
    }
  }

  /**
   * @throws \CRM_Core_Exception
   */
  private function process(array $adjustment): array {
    $batchName = $adjustment['adjustment_batch_reference'];
    $generated = Batch::generateAdjustmentJournals($this->getCheckPermissions())
      ->setName($batchName)
      ->execute()->first();

    $batch = Batch::get(FALSE)
      ->addWhere('name', '=', $batchName)
      ->addSelect('batch_data.settlement_gateway')
      ->execute()->single();

    $outcome = Batch::pushToFinance($this->getCheckPermissions())
      ->setName($batchName)
      ->setJournals($generated['csv'])
      ->setBatchDescriptionPrefix($batch['batch_data.settlement_gateway'])
      ->setIsDryRun($this->isDryRun)
      ->execute()->first();

    if ($this->isDryRun) {
      // Nothing was posted, so not a failure - leave it for the real run.
      return ['status' => 'pending', 'message' => 'dry run'];
    }
    if (!empty($outcome['is_uploaded'])) {
      return $this->finish($adjustment['id'], 'complete', NULL);
    }
    // Either nothing confirmed, or only some of the journals did - which
    // leaves the batch Partially Exported and wanting a look before anyone
    // tries again. Neither is something to retry unattended.
    return $this->finish($adjustment['id'], 'needs_attention', $outcome['upload_errors'] ?? 'journals were not all confirmed by Intacct');
  }

  /**
   * @throws \CRM_Core_Exception
   */
  private function finish(int $adjustmentID, string $status, ?string $note): array {
    $update = CustomValue::update('FinancialDataAdjustment', FALSE)
      ->addWhere('id', '=', $adjustmentID)
      ->addValue('status', $status)
      ->addValue('modified_date', date('Y-m-d H:i:s'));
    if ($note !== NULL) {
      $update->addValue('status_note', $note);
    }
    $update->execute();
    if ($status !== 'complete') {
      \Civi::log('wmf')->alert(
        'generate_adjustment_batch: adjustment {id} finished {status} - {note}',
        ['id' => $adjustmentID, 'status' => $status, 'note' => $note]
      );
    }
    return ['status' => $status, 'message' => $note];
  }

}
