<?php

namespace Civi\WorkflowMessage\LegalNotification;

use Civi\Test as DemoData;
use Civi\WorkflowMessage\LegalNotificationMessage;
use Civi\WorkflowMessage\WorkflowMessageExample;

class LegalNotificationExample extends WorkflowMessageExample {

  public function getExamples(): iterable {
    yield [
      'name' => implode('/', [
        'workflow',
        'legal_notification',
        $this->getExampleName(),
      ]),
      'title' => ts('Legal Notification'),
      'tags' => ['preview'],
      'workflow' => 'legal_notification',
    ];
  }

  public function build(array &$example): void {
    $message = new LegalNotificationMessage();
    $message->setContact(DemoData::example('entity/Contact/Alex'));
    $this->setWorkflowName('legal_notification');
    $example['data'] = $this->toArray($message);
  }

}
