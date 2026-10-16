<?php

use Civi\Test;
use Civi\Test\HeadlessInterface;
use PHPUnit\Framework\TestCase;

/**
 * @group headless
 */
class CRM_Wmf_Page_ZendeskTest extends TestCase implements HeadlessInterface {

  public function setUpHeadless(): Test\CiviEnvBuilder {
    return Test::headless()->installMe(__DIR__)->apply();
  }

  public function testTicketSubjectIsEscaped(): void {
    $ticket = [
      'id' => 1,
      'created_at' => '2026-10-01T10:00:00Z',
      'updated_at' => '2026-10-01T11:00:00Z',
      'subject' => "<b>XSS-MARKER</b>\nline 2",
      'status' => 'open',
      'priority' => 'normal',
    ];
    $html = CRM_Core_Smarty::singleton()->fetchWith('CRM/Wmf/Page/Zendesk.tpl', [
      'ticketURLPrefix' => 'https://zendesk.invalid/',
      'openTickets' => [$ticket],
      'closedTickets' => [$ticket],
    ]);
    $this->assertStringNotContainsString('<b>', $html);
    $this->assertSame(2, substr_count($html, "<td>&lt;b&gt;XSS-MARKER&lt;/b&gt;<br />\nline 2</td>"));
  }

}
