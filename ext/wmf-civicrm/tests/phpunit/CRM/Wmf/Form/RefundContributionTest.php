<?php

use Civi\Test;
use Civi\Test\HeadlessInterface;
use PHPUnit\Framework\TestCase;

/**
 * @group headless
 */
class CRM_Wmf_Form_RefundContributionTest extends TestCase implements HeadlessInterface {

  public function setUpHeadless(): Test\CiviEnvBuilder {
    return Test::headless()->installMe(__DIR__)->apply();
  }

  public function testDonorValuesAreEscaped(): void {
    $contribution = [
      'display_name' => '<b>XSS-MARKER</b> X',
      'invoice_id' => '1.1',
      'trxn_id' => 'ADYEN <b>XSS-MARKER</b>',
      'original_currency' => 'USD',
      'original_amount' => '1.00',
      'receive_date' => '2026-10-01',
    ];
    $html = CRM_Core_Smarty::singleton()->fetchWith('CRM/Wmf/Form/RefundContribution.tpl', [
      'to_refund' => [$contribution],
      'not_to_refund' => [$contribution],
      'form' => ['is_fraud' => ['label' => '', 'html' => '']],
    ]);
    $this->assertStringNotContainsString('<b>', $html);
    $this->assertStringContainsString('<td>&lt;b&gt;XSS-MARKER&lt;/b&gt; X</td>', $html);
  }

}
