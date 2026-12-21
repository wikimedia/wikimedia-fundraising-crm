<?php

namespace Civi\Api4\Action\WMFAudit;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;

/**
 * Copy audit files from incoming/completed to ignored with emails redacted, so they can be shared.
 *
 * @method $this setGateway(string $gateway)
 * @method $this setFilePattern(string $filePattern)
 */
class Redact extends AbstractAction {

  /**
   * @var string
   *
   * @required
   */
  protected string $gateway;

  /**
   * File name or pattern, e.g. settlement_detail_report_batch_1347% (% or * as wildcards).
   *
   * @var string
   *
   * @required
   */
  protected string $filePattern;

  public function _run(Result $result): void {
    $class = '\Civi\WMFAudit\\' . ucfirst($this->gateway) . 'AuditProcessor';
    if (!class_exists($class)) {
      throw new \CRM_Core_Exception('No audit processor for ' . $this->gateway);
    }
    /** @var \Civi\WMFAudit\BaseAuditProcessor $processor */
    $processor = new $class(['file_limit' => NULL]);
    $files = $processor->redactAuditFiles($this->filePattern);
    if (!$files) {
      throw new \CRM_Core_Exception('No audit files found matching ' . $this->filePattern);
    }
    foreach ($files as $file) {
      $warning = 'ONLY emails are redacted. That is enough for Adyen but may not be for other gateways - check the file before using it.';
      if ($file['possible_remaining_emails']) {
        $warning .= ' ' . $file['possible_remaining_emails'] . ' line(s) may still contain an email - list them with: grep -n @ ' . escapeshellarg($file['redacted']) . " | sed 's/donor_[0-9a-f]\\{12\\}@example\\.org//g' | grep @";
      }
      $result[] = $file + ['warning' => $warning];
    }
  }

}
