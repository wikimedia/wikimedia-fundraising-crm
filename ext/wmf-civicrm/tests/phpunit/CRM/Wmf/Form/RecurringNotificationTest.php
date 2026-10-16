<?php

use Civi\Test;
use Civi\Test\HeadlessInterface;
use PHPUnit\Framework\TestCase;

/**
 * @group headless
 */
class CRM_Wmf_Form_RecurringNotificationTest extends TestCase implements HeadlessInterface {

  public function setUpHeadless(): Test\CiviEnvBuilder {
    return Test::headless()->installMe(__DIR__)->apply();
  }

  public function testDonorValuesAreEscaped(): void {
    $html = CRM_Core_Smarty::singleton()->fetchWith('CRM/Wmf/Form/RecurringNotification.tpl', [
      'notification' => [
        'email' => 'x@example.org',
        'display_name' => '<b>XSS-MARKER</b> X',
        'msg_subject' => '<b>XSS-MARKER</b>, renew your monthly donation',
      ],
      'elementNames' => [],
    ]);
    $this->assertStringNotContainsString('<b>', $html);
    $this->assertStringContainsString('&lt;b&gt;XSS-MARKER&lt;/b&gt; X', $html);
    $this->assertStringContainsString('&lt;b&gt;XSS-MARKER&lt;/b&gt;, renew', $html);
  }

}
