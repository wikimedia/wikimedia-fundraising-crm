<?php
$directory = __DIR__ . '/../msg_templates/legal_notification/';
$htmlText = file_get_contents($directory . 'legal_notification.en.html.txt');
$subject = file_get_contents($directory . 'legal_notification.en.subject.txt');

/**
 * Add legal notification email template.
 */
return [
  [
    'name' => 'legal_notification',
    'entity' => 'MessageTemplate',
    'cleanup' => 'never',
    'update' => 'never',
    'params' => [
      'debug' => TRUE,
      'version' => 4,
      'checkPermissions' => FALSE,
      'values' => [
        'msg_title' => 'WMF Legal Notification',
        // Text version is ui-required, but we don't use it - so use a space.
        'msg_text' => ' ',
        'msg_html' => $htmlText,
        'msg_subject' => $subject,
        'msg_language' => 'en_US',
        'is_default' => TRUE,
        'is_active' => TRUE,
        'is_reserved' => FALSE,
        'workflow_name' => 'legal_notification',
      ],
    ],
  ],
  [
    'name' => 'legal_notification_reserved',
    'entity' => 'MessageTemplate',
    'cleanup' => 'never',
    'params' => [
      'debug' => TRUE,
      'version' => 4,
      'checkPermissions' => FALSE,
      'values' => [
        'msg_title' => 'Legal Notification',
        // Text version is ui-required, but we don't use it - so use a space.
        'msg_text' => ' ',
        'msg_html' => $htmlText,
        'msg_subject' => $subject,
        'msg_language' => 'en_US',
        'is_default' => FALSE,
        'is_active' => TRUE,
        'is_reserved' => TRUE,
        'workflow_name' => 'legal_notification',
      ],
    ],
  ],
];
