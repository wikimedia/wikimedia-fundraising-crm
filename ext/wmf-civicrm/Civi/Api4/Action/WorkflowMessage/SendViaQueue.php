<?php

namespace Civi\Api4\Action\WorkflowMessage;

use Civi\Api4\Generic\Result;

/**
 * Class SendViaQueue.
 *
 * Asynchronously render and send a workflow message to a contact. Takes the same parameters as Send.
 *
 * @method $this setQueue(string $queue) Set queue name (default 'email')
 */
class SendViaQueue extends Send {

  /**
   * Name of the queue
   *
   * @var string
   */
  protected $queue = 'email';

  /**
   * @inheritDoc
   *
   * @param \Civi\Api4\Generic\Result $result
   *
   * @throws \CRM_Core_Exception
   */
  public function _run(Result $result) {
    $queue = \Civi::queue($this->queue, [
      'type' => 'Sql',
      'runner' => 'task',
      'retry_limit' => 3,
      'retry_interval' => 20,
      'error' => 'abort',
    ]);
    $defaults = $this->getParamDefaults();
    $sendParameters = [];
    foreach ($this->getParams() as $name => $value) {
      if ($name !== 'queue' && $value !== $defaults[$name]) {
        $sendParameters[$name] = $value;
      }
    }
    $queue->createItem(new \CRM_Queue_Task(
      'civicrm_api4_queue',
      ['WorkflowMessage', 'send', $sendParameters],
      'Send email for workflow ' . $this->workflow,
    ), ['weight' => 100]);
  }

}
