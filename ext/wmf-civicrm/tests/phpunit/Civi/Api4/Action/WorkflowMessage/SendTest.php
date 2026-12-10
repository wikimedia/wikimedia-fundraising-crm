<?php

namespace Civi\Api4\Action\WorkflowMessage;

use Civi\Api4\Activity;
use Civi\Api4\Queue;
use Civi\Api4\WorkflowMessage;
use Civi\Test\EntityTrait;
use Civi\WMFEnvironmentTrait;
use PHPUnit\Framework\TestCase;

class SendTest extends TestCase {
  use EntityTrait;
  use WMFEnvironmentTrait;

  /**
   * Test alternative recipient and activity type are recorded on the activity, and createActivity FALSE skips it.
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
      ->setActivityType('Recurring Prenotification')
      ->execute();
    $this->assertStringContainsString('mouse@wikimedia.org', $this->getMostRecentEmail()['headers']);

    $sent = WorkflowMessage::send(FALSE)
      ->setContactID($contactID)
      ->setWorkflow('recurring_upgrade_message')
      ->setTemplateParameters(['contributionRecurID' => $contributionRecurID])
      ->setActivitySourceRecordID($contributionRecurID)
      ->setCreateActivity(FALSE)
      ->execute()->first();
    $this->assertTrue($sent['send_successful']);

    $activities = Activity::get(FALSE)
      ->addSelect('activity_type_id:name', 'subject', 'Email.Workflow', 'source_record_id')
      ->addWhere('target_contact_id', 'CONTAINS', $contactID)
      ->execute();
    // The first two create activities, the third does not.
    $this->assertCount(2, $activities);
    $activities = $activities->indexBy('activity_type_id:name');
    $this->assertStringEndsWith(' (sent to other@example.com)', $activities['Email']['subject']);
    $this->assertEquals('recurring_upgrade_message', $activities['Email']['Email.Workflow']);
    $this->assertEquals($contributionRecurID, $activities['Email']['source_record_id']);
    $this->assertNull($activities['Recurring Prenotification']['source_record_id']);
    // Only email activity types should have workflow
    $this->assertNull($activities['Recurring Prenotification']['Email.Workflow']);
  }

  /**
   * Test SendViaQueue passes Send's parameters through to the queued send.
   *
   * @throws \CRM_Core_Exception
   */
  public function testSendViaQueue(): void {
    $contactID = $this->createIndividual(['email_primary.email' => 'mouse@wikimedia.org']);
    $contributionRecurID = $this->createTestEntity('ContributionRecur', [
      'contact_id' => $contactID,
      'amount' => 10,
      'frequency_unit' => 'year',
      'start_date' => 'now',
      'contribution_status_id:name' => 'Pending',
    ])['id'];

    WorkflowMessage::sendViaQueue(FALSE)
      ->setContactID($contactID)
      ->setWorkflow('recurring_upgrade_message')
      ->setTemplateParameters(['contributionRecurID' => $contributionRecurID])
      ->setEmail('other@example.com')
      ->setCreateActivity(FALSE)
      ->execute();
    Queue::runItems(FALSE)->setQueue('email')->execute();

    $this->assertStringContainsString('other@example.com', $this->getMostRecentEmail()['headers']);
    $this->assertCount(0, Activity::get(FALSE)
      ->addWhere('target_contact_id', 'CONTAINS', $contactID)
      ->execute());
  }

  /**
   * Test a failure recording the activity doesn't fail the send.
   *
   * @throws \CRM_Core_Exception
   */
  public function testActivityFailureDoesNotFailSend(): void {
    $contactID = $this->createIndividual(['email_primary.email' => 'mouse@wikimedia.org']);
    $contributionRecurID = $this->createTestEntity('ContributionRecur', [
      'contact_id' => $contactID,
      'amount' => 10,
      'frequency_unit' => 'year',
      'start_date' => 'now',
      'contribution_status_id:name' => 'Pending',
    ])['id'];

    $sent = WorkflowMessage::send(FALSE)
      ->setContactID($contactID)
      ->setWorkflow('recurring_upgrade_message')
      ->setTemplateParameters(['contributionRecurID' => $contributionRecurID])
      ->setActivityType('Nonexistent')
      ->execute()->first();
    $this->assertTrue($sent['send_successful']);
    $this->assertLoggedAlertThatContains('Email sent but activity not recorded');
    $this->assertCount(0, Activity::get(FALSE)
      ->addWhere('target_contact_id', 'CONTAINS', $contactID)
      ->execute());
  }

}
