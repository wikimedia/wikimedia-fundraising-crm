<?php

namespace Civi\WMFAudit;

use SmashPig\Core\DataStores\QueueWrapper;
use SmashPig\PaymentProviders\Adyen\Audit\AdyenPaymentsAccountingReport;
use SmashPig\PaymentProviders\Adyen\Audit\AdyenSettlementDetailReport;
use SmashPig\PaymentProviders\Adyen\Jobs\TokenizeRecurringJob;

class AdyenAuditProcessor extends BaseAuditProcessor implements MultipleFileTypeParser {

  protected $name = 'adyen';

  protected $filePath;

  public function setFilePath(string $filePath): void {
    $this->filePath = $filePath;
  }

  public function getFilePath(): string {
    return $this->filePath;
  }

  /**
   * There are two different files we use for the audit SettlementDetailReport is weekly
   * and PaymentsAccountingReport is nightly
   */
  protected function get_audit_parser() {
    if (preg_match('/payments_accounting_report_/', $this->getFilePath())) {
      return new AdyenPaymentsAccountingReport();
    }
    else {
      return new AdyenSettlementDetailReport();
    }
  }

  /**
   * We want to ignore one of
   *
   * settlement_detail_report_batch_1138.csv
   * settlement_detail_report_2025-11-20.csv
   *
   * Prefer to keep the batch version and ignore the dated one.
   *
   * Bug: T418967
   */
  protected function regexForFilesToIgnore(): string {
    return '/settlement_detail_report_\d{4}-\d{2}-\d{2}\.csv/';
  }

  /**
   * Note: the output is only used to sort files in chronological order
   * The settlement detail report is named with sequential batch numbers
   * while the payments detail report has the date at the end of the name
   */
  protected function get_recon_file_sort_key($file): false|int|string {
    return $this->sortByModifiedDate($file);
  }

  protected function regexForFilesToProcess() {
    return '/settlement_detail_report_|payments_accounting_report_/';
  }

  /**
   * Adyen batches are (e.g) adyen_1137_CUR, and they would be in the corresponding file
   * (e.g) settlement_detail_report_batch_1137.csv.
   *
   * The only confusion risk we have to be careful of is our files go back to (e.g) 113
   * which should not be mixed with 1137.
   */
  public function getFilesForSettlementBatch(string $batchName): array {
    $batchNumber = explode('_', $batchName)[1] ?? '';
    if (!is_numeric($batchNumber)) {
      return parent::getFilesForSettlementBatch($batchName);
    }
    // [.-] so batch 113 doesn't pick up 1137.
    return [
      'primary' => $this->findAuditFiles(["settlement_detail_report_batch_{$batchNumber}[.-]*"]),
      'other' => $this->findAuditFiles(['settlement_detail_report_batch_' . ($batchNumber - 1) . '[.-]*', 'settlement_detail_report_batch_' . ($batchNumber + 1) . '[.-]*']),
    ];
  }

  /**
   * The parser is chosen by file name, so set it before parsing.
   */
  public function parseFileForDiagnosis(string $path): array {
    $this->setFilePath($path);
    return parent::parseFileForDiagnosis($path);
  }

  /**
   * Override parent function to deal with recurring donations with modification_reference.
   * We do not want to pass the modification_reference,
   * also need to make sure the transaction id not null before send audit job to civi
   *
   * @param array $body
   * @param string $type
   *
   * @throws \Exception
   */
  protected function send_queue_message($body, $type) {
    unset($body['modification_reference']);

    if (
      $body['gateway'] === 'adyen' && TokenizeRecurringJob::donationNeedsTokenizing($body)
    ) {
      // The processor_contact_id will be used for get tokenization for recurring donations.
      if (!empty($body['recurring'])) {
        $body['processor_contact_id'] = $body['order_id'];
      }
      $job = TokenizeRecurringJob::fromDonationMessage($body);
      QueueWrapper::push('jobs-adyen', $job, TRUE);
      return;
    }
    parent::send_queue_message($body, $type);
  }

}
