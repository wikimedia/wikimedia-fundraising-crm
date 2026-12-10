<?php


namespace Civi\Api4\Action\WorkflowMessage;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\Api4\MessageTemplate;
use Civi\Api4\WorkflowMessage;
use Civi\WMFThankYou\From;

/**
 * Class Send.
 *
 * Render and send a workflow message to a contact, optionally recording an email activity
 *
 * @method $this setTemplateParameters(array $templateParameters) Set parameters for rendering the template.
 * @method $this setContactID(int $contactID) Set contact ID.
 * @method $this setActivitySourceContactID(int $activitySourceContactID) Set source contact ID for email activity.
 * @method $this setActivitySourceRecordID(int $activitySourceRecordID) Set source record ID for email activity.
 * @method $this setWorkflow(string $workflow) Set workflow
 * @method $this setEmail(string $email) Send to this address instead of the contact's primary email.
 * @method $this setActivityType(string $activityType) Set the activity type name, defaults to Email.
 * @method $this setCreateActivity(bool $createActivity) Record an activity for the sent email, defaults to TRUE.
 */
class Send extends AbstractAction {

  /**
   * An array of parameters to send to the WorkflowMessage::render
   *
   * @var array
   */
  protected $templateParameters = [];

  /**
   * Contact ID
   *
   * @required
   * @var int
   */
  protected $contactID;

  /**
   * Name of the email template
   *
   * @required
   * @var string
   */
  protected $workflow;

  /**
   * Optional source record ID for email activity
   *
   * @var int|null
   */
  protected $activitySourceRecordID = NULL;

  /**
   * Optional source contact ID for email activity
   *
   * @var int|null
   */
  protected $activitySourceContactID = NULL;

  /**
   * Activity type name for the email activity.
   *
   * @var string
   */
  protected $activityType = 'Email';

  /**
   * Record an activity for the sent email.
   *
   * @var bool
   */
  protected $createActivity = TRUE;

  /**
   * Send to this address instead of the contact's primary email.
   *
   * @var string
   */
  protected $email;

  /**
   * @inheritDoc
   *
   * @param \Civi\Api4\Generic\Result $result
   *
   * @throws \CRM_Core_Exception
   */
  public function _run(Result $result) {
    $contact = Contact::get()
      ->setCheckPermissions(FALSE)
      ->addWhere('id', '=', $this->contactID)
      ->setSelect(['display_name', 'email_primary.email', 'preferred_language'])
      ->execute()->first();

    $rendered = WorkflowMessage::render(FALSE)
      ->setLanguage($contact['preferred_language'])
      ->setValues($this->templateParameters + ['contactID' => $this->contactID])
      ->setWorkflow($this->workflow)
      ->execute()->first();

    // If no template exists just back out.
    if (empty($rendered['html']) && empty($rendered['text'])) {
      return;
    }
    $fromName = From::getFromName($this->workflow);
    $fromAddress = From::getFromAddress($this->workflow);
    $primaryEmail = $contact['email_primary.email'];
    $toEmail = $this->email ?: $primaryEmail;
    $params = [
      'html' => $rendered['html'] ?? NULL,
      'text' => $rendered['text'] ?? NULL,
      'subject' => $rendered['subject'],
      'toEmail' => $toEmail,
      'toName' => $contact['display_name'],
      'from' => "$fromName <$fromAddress>",
    ];

    $success = \CRM_Utils_Mail::send($params);
    if ($success && $this->createActivity) {
      if (trim($rendered['text'])) {
        $details = trim($rendered['text']);
      } else {
        $details = \CRM_Utils_String::htmlToText($rendered['html']);
      }
      $subject = self::getWorkflowTemplateTitle($this->workflow) . ': ' . $rendered['subject'];
      if (mb_strtolower($toEmail) !== mb_strtolower((string) $primaryEmail)) {
        $subject .= ' (sent to ' . $toEmail . ')';
      }
      $activityValues = [
        'target_contact_id' => $this->contactID,
        'source_contact_id' => $this->activitySourceContactID ??
            \CRM_Core_Session::getLoggedInContactID() ??
            $this->contactID,
        'subject' => $subject,
        'details' => $details,
        'activity_type_id:name' => $this->activityType,
        'activity_date_time' => 'now',
        'source_record_id' => $this->activitySourceRecordID,
      ];
      if ($this->activityType === 'Email') {
        $activityValues['Email.Workflow'] = $this->workflow;
      }
      // The email has gone out, so don't fail the send to avoid retrying -> resending.
      try {
        Activity::create()->setCheckPermissions(FALSE)->setValues($activityValues)->execute();
      }
      catch (\CRM_Core_Exception $e) {
        $alertSubject = "Email sent but activity not recorded for contact {$this->contactID}, workflow {$this->workflow}";
        \Civi::log('wmf')->alert($alertSubject . ': ' . $e->getMessage(), ['subject' => $alertSubject]);
      }
    }

    foreach ($rendered as $key => $value) {
      $result[$this->contactID][$key] = $value;
    }
    $result[$this->contactID]['from'] = $params['from'];
    $result[$this->contactID]['send_successful'] = $success;
  }

  protected static function getWorkflowTemplateTitle(string $workflow): string {
    if (!isset(\Civi::$statics[__CLASS__]['workflow_titles'][$workflow])) {
      \Civi::$statics[__CLASS__]['workflow_titles'][$workflow] = MessageTemplate::get(FALSE)
        ->addWhere('workflow_name', '=', $workflow)
        ->addWhere('is_default', '=', TRUE)
        ->addSelect('msg_title')
        ->execute()->first()['msg_title'] ?? $workflow;
    }
    return \Civi::$statics[__CLASS__]['workflow_titles'][$workflow];
  }

  /**
   * @return array
   */
  public function getPermissions(): array {
    return ['access CiviCRM'];
  }

}
