<?php

namespace Civi\Api4;

use Civi\Api4\Action\WMFAudit\Parse;
use Civi\Api4\Action\WMFAudit\Audit;
use Civi\Api4\Action\WMFAudit\Redact;
use Civi\Api4\Action\WMFAudit\Settle;
use Civi\Api4\Action\WMFAudit\GenerateAdjustmentBatch;
use Civi\Api4\Action\WMFAudit\ReserveAdjustmentBatches;
use Civi\Api4\Action\WMFAudit\GenerateBatch;
use Civi\Api4\Action\WMFAudit\GenerateJournalScenarios;
use Civi\Api4\Generic\BasicGetFieldsAction;

class WMFAudit extends Generic\AbstractEntity {

  /**
   * Parse api audit files.
   *
   * @param bool $checkPermissions
   *
   * @return \Civi\Api4\Action\WMFAudit\Parse
   *
   */
  public static function parse(bool $checkPermissions = FALSE): Parse {
    return (new Parse(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  /**
   * Settle contributions once full settlement data is received.
   *
   * @param bool $checkPermissions
   *
   * @return \Civi\Api4\Action\WMFAudit\Settle
   *
   */
  public static function settle(bool $checkPermissions = TRUE): Settle {
    return (new Settle(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  /**
   * Take every outstanding GL correction through to Intacct.
   *
   * @param bool $checkPermissions
   *
   * @return GenerateAdjustmentBatch
   */
  public static function generateAdjustmentBatch(bool $checkPermissions = TRUE): GenerateAdjustmentBatch {
    return (new GenerateAdjustmentBatch(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  /**
   * Give every pending FinancialDataAdjustment a batch to be journaled in.
   *
   * @param bool $checkPermissions
   *
   * @return ReserveAdjustmentBatches
   */
  public static function reserveAdjustmentBatches(bool $checkPermissions = TRUE): ReserveAdjustmentBatches {
    return (new ReserveAdjustmentBatches(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  /**
   * Settle contributions once full settlement data is received.
   *
   * @param bool $checkPermissions
   *
   * @return GenerateBatch
   *
   */
  public static function generateBatch(bool $checkPermissions = TRUE): GenerateBatch {
    return (new GenerateBatch(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  /**
   * Generate the journals for example scenarios & render them as docs.
   *
   * @param bool $checkPermissions
   *
   * @return GenerateJournalScenarios
   */
  public static function generateJournalScenarios(bool $checkPermissions = TRUE): GenerateJournalScenarios {
    return (new GenerateJournalScenarios(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  /**
   * Settle contributions once full settlement data is received.
   *
   * @param bool $checkPermissions
   *
   * @return \Civi\Api4\Action\WMFAudit\Audit
   *
   */
  public static function audit(bool $checkPermissions = TRUE): Audit {
    return (new Audit(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  /**
   * Copy audit files to the ignored directory with emails redacted.
   *
   * @param bool $checkPermissions
   *
   * @return \Civi\Api4\Action\WMFAudit\Redact
   */
  public static function redact(bool $checkPermissions = TRUE): Redact {
    return (new Redact(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  public static function getFields(bool $checkPermissions = TRUE): BasicGetFieldsAction {
    return (new BasicGetFieldsAction(__CLASS__, __FUNCTION__, function() {
      return [];
    }))->setCheckPermissions($checkPermissions);
  }

}
