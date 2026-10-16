<?php

require_once __DIR__ . '/OmnimailBaseTestClass.php';

/**
 * @group headless
 */
class MailingsViewTest extends OmnimailBaseTestClass {

  /**
   * @throws \CRM_Core_Exception
   */
  public function testEmailIsEscaped(): void {
    $contactID = $this->callAPISuccess('Contact', 'create', ['contact_type' => 'Individual', 'first_name' => 'Omni'])['id'];
    $this->contactIDs[] = $contactID;
    $this->callAPISuccess('MailingProviderData', 'create', [
      'contact_identifier' => '1',
      'mailing_identifier' => 'xyz',
      'email' => '"<b>XSS-MARKER</b>"@example.com',
      'event_type' => 'Open',
      'recipient_action_datetime' => 'now',
      'contact_id' => $contactID,
    ]);
    $_GET['cid'] = $_REQUEST['cid'] = $contactID;
    $page = new CRM_Omnimail_Page_MailingsView();
    $page->setEmbedded(TRUE);
    $page->run();
    unset($_GET['cid'], $_REQUEST['cid']);
    $mailings = json_decode($page->getTemplateVars('mailings'), TRUE);
    $this->assertSame('&quot;&lt;b&gt;XSS-MARKER&lt;/b&gt;&quot;@example.com', $mailings[0]['email']);
  }

}
