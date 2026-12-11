<?php

namespace Civi\Api4\Action\AdConversionExport;

use Civi\Api4\AdConversionExport;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use League\Csv\EscapeFormula;
use League\Csv\Writer;
use phpseclib3\Net\SFTP;

/**
 * Upload completed ad click conversions not yet sent to the agency as a CSV file.
 *
 * @method $this setIsDryRun(bool $isDryRun)
 */
class AgencyExport extends AbstractAction {

  use ConversionsTrait;

  /**
   * Return the conversions without uploading or recording them.
   *
   * @var bool
   */
  protected bool $isDryRun = FALSE;

  /**
   * Only a contact created less than this long before the donation
   * counts as new, just to handle any kind of lag.
   */
  private const NEW_CONTACT_SECONDS = 30 * 60;

  /**
   * Don't check conversions older than this.
   */
  private const MAX_AGE = '-30 days';

  private const REQUIRED_CREDENTIALS = ['host', 'username', 'password', 'directory', 'host_key_fingerprint'];

  /**
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\CannotInsertRecord
   * @throws \League\Csv\Exception
   */
  public function _run(Result $result): void {
    $rows = $this->getRows();
    if ($this->isDryRun) {
      $result->exchangeArray($rows);
      return;
    }
    if ($rows) {
      $csv = Writer::fromString();
      // Click IDs and UTM values come from URL parameters, so stop spreadsheets running them as formulas.
      $csv->addFormatter((new EscapeFormula())->escapeRecord(...));
      $csv->insertOne(array_keys($rows[0]));
      $csv->insertAll($rows);
      $this->upload('wmf_ad_conversions_' . date('Ymd_His') . '.csv', $csv->toString());
      $this->record(array_column($rows, 'contribution_id'));
    }
    $result[] = ['sent' => count($rows)];
  }

  /**
   * @throws \CRM_Core_Exception
   */
  private function getRows(): array {
    $rows = [];
    foreach ($this->getConversions('agency', self::MAX_AGE) as $conversion) {
      $rows[] = [
        'contribution_id' => $conversion['contribution_id'],
        'click_type' => $conversion['click_type'],
        'click_id' => $conversion['click_id'],
        'utm_campaign' => $conversion['utm_campaign'],
        'utm_medium' => $conversion['utm_medium'],
        // Only the banner or email name, without the landing page and payment method.
        'utm_source' => $conversion['utm_source'] === NULL ? NULL : explode('.', $conversion['utm_source'])[0],
        'is_new_contact' => $conversion['contact_created_date'] !== NULL
          && strtotime($conversion['contact_created_date']) >= strtotime($conversion['receive_date']) - self::NEW_CONTACT_SECONDS ? 1 : 0,
        'date' => $conversion['receive_date'],
        'otg_amount' => $this->formatAmount($conversion['otg_amount']),
        'monthly_amount' => $this->formatAmount($conversion['monthly_amount']),
        'annual_amount' => $this->formatAmount($conversion['annual_amount']),
        'annual_value' => $this->formatAmount($conversion['annual_value']),
      ];
    }
    return $rows;
  }

  private function formatAmount(?float $amount): ?string {
    return $amount === NULL ? NULL : number_format($amount, 2, '.', '');
  }

  /**
   * @throws \CRM_Core_Exception
   */
  protected function upload(string $fileName, string $csv): void {
    $credentials = \CRM_Utils_Constant::value('AD_NETWORK_CREDENTIALS', [])['agency'] ?? [];
    foreach (self::REQUIRED_CREDENTIALS as $key) {
      if (empty($credentials[$key])) {
        throw new \CRM_Core_Exception("Agency SFTP credentials are missing $key");
      }
    }
    $sftp = new SFTP($credentials['host'], $credentials['port'] ?? 22);
    $hostKey = $sftp->getServerPublicHostKey();
    if (!$hostKey) {
      throw new \CRM_Core_Exception('Could not connect to the agency SFTP server');
    }
    // Check it's the agency's server before sending the password.
    $fingerprint = 'SHA256:' . rtrim(base64_encode(hash('sha256', base64_decode(explode(' ', $hostKey)[1]), TRUE)), '=');
    if ($fingerprint !== $credentials['host_key_fingerprint']) {
      throw new \CRM_Core_Exception("Agency SFTP server host key $fingerprint does not match the expected fingerprint");
    }
    if (!$sftp->login($credentials['username'], $credentials['password'])) {
      throw new \CRM_Core_Exception('Agency SFTP login failed');
    }
    if (!$sftp->put($credentials['directory'] . '/' . $fileName, $csv)) {
      throw new \CRM_Core_Exception("Agency SFTP upload of $fileName failed");
    }
  }

  /**
   * @throws \CRM_Core_Exception
   */
  private function record(array $contributionIDs): void {
    $records = [];
    foreach ($contributionIDs as $contributionID) {
      $records[] = [
        'contribution_id' => $contributionID,
        'destination_id:name' => 'agency',
        'status_id:name' => 'sent',
        'export_date' => 'now',
      ];
    }
    AdConversionExport::save(FALSE)->setRecords($records)->execute();
  }

}
