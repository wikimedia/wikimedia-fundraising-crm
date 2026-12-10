<?php

namespace Civi\Api4\Action\WMFAudit;

use Civi\Api4\WMFAudit;
use Civi\WMFAudit\BaseAuditTestCase;

/**
 * @group WmfAudit
 */
class RedactTest extends BaseAuditTestCase {

  protected string $gateway = 'adyen';

  /**
   * Emails in a completed, gzipped file are replaced with consistent tokens in a copy in ignored.
   */
  public function testRedactCompletedFile(): void {
    $root = rtrim($this->getTempDir(), '/');
    $this->setSetting('wmf_audit_directory_audit', $root);
    mkdir("$root/adyen/incoming", 0770, TRUE);
    mkdir("$root/adyen/completed", 0770, TRUE);
    $source = "$root/adyen/completed/settlement_detail_report_batch_9999.csv.gz";
    file_put_contents($source, gzencode("Psp Reference,Shopper Email,Note\nA1,Ada.L@Example.org,x\nA2,ada.l@example.org,\"b@c.co.uk\"\nA3,,handle @someone\nA4,bob@example,\n"));

    $result = WMFAudit::redact(FALSE)->setGateway('adyen')->setFilePattern('settlement_detail_report_batch_9999%')->execute()->single();

    $this->assertEquals($source, $result['source']);
    $this->assertEquals("$root/adyen/ignored/redacted_settlement_detail_report_batch_9999.csv", $result['redacted']);
    $this->assertEquals(1, $result['possible_remaining_emails']);
    $this->assertStringContainsString('ONLY emails are redacted', $result['warning']);
    $rows = [];
    foreach (file($result['redacted'], FILE_IGNORE_NEW_LINES) as $line) {
      $rows[] = str_getcsv($line, ',', '"', '\\');
    }
    $this->assertMatchesRegularExpression('/^donor_[0-9a-f]{12}@example\.org$/', $rows[1][1]);
    $this->assertEquals($rows[1][1], $rows[2][1]);
    $this->assertNotEquals($rows[1][1], $rows[2][2]);
    $this->assertMatchesRegularExpression('/^donor_[0-9a-f]{12}@example\.org$/', $rows[4][1]);
    $this->assertStringContainsString('grep -n @', $result['warning']);
    $this->assertEquals('handle @someone', $rows[3][2]);
    $this->assertFileExists($source);
  }

}
