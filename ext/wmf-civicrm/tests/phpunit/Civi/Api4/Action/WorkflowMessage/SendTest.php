<?php

namespace Civi\Api4\Action\WorkflowMessage;

use Civi\Api4\Activity;
use Civi\Api4\WorkflowMessage;
use Civi\Test\EntityTrait;
use Civi\WMFEnvironmentTrait;
use PHPUnit\Framework\TestCase;

class SendTest extends TestCase {
  use EntityTrait;
  use WMFEnvironmentTrait;

  /**
   * Test alternative recipient and activity type are recorded on the activity.
   *
   * @throws \CRM_Core_Exception
   */
  public function testSend(): void {
    $contactID = $this->createIndividual(['email_primary.email' => 'mouse@wikimedia.org']);
    $contributionRecurID = $this->createTestEntity('ContributionRecur', [
      'contact_id' => $contactID,
      'amount' => 10,
      'frequency_unit' => 'year',
      'start_date' => 'now',
      'contribution_status_id:name' => 'Pending',
    ])['id'];

    WorkflowMessage::send(FALSE)
      ->setContactID($contactID)
      ->setWorkflow('recurring_upgrade_message')
      ->setTemplateParameters(['contributionRecurID' => $contributionRecurID])
      ->setActivitySourceRecordID($contributionRecurID)
      ->setEmail('other@example.com')
      ->execute();
    $this->assertStringContainsString('other@example.com', $this->getMostRecentEmail()['headers']);

    WorkflowMessage::send(FALSE)
      ->setContactID($contactID)
      ->setWorkflow('annual_recurring_prenotification')
      ->setTemplateParameters(['contributionRecurID' => $contributionRecurID])
      ->setActivitySourceRecordID($contributionRecurID)
      ->setActivityType('Recurring Prenotification')
      ->execute();
    $this->assertStringContainsString('mouse@wikimedia.org', $this->getMostRecentEmail()['headers']);

    $activities = Activity::get(FALSE)
      ->addSelect('activity_type_id:name', 'subject', 'Email.Workflow')
      ->addWhere('target_contact_id', 'CONTAINS', $contactID)
      ->addWhere('source_record_id', '=', $contributionRecurID)
      ->execute()->indexBy('activity_type_id:name');
    $this->assertStringEndsWith(' (sent to other@example.com)', $activities['Email']['subject']);
    $this->assertEquals('recurring_upgrade_message', $activities['Email']['Email.Workflow']);
    // Only email activity types should have workflow
    $this->assertNull($activities['Recurring Prenotification']['Email.Workflow']);
  }

}
