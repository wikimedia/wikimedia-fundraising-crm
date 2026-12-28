<?php
use CRM_Wmf_ExtensionUtil as E;

// Opened as a popup from the 'Cancel check' SearchKit task & contribution tab
// link, with the contribution passed as #?Contribution1=ID.
return [
  'type' => 'form',
  'title' => E::ts('Cancel Check'),
  'icon' => 'fa-ban',
  'server_route' => 'civicrm/wmf/cancel-check',
  'permission' => ['edit contributions', 'edit settlement information'],
  'permission_operator' => 'AND',
  'requires' => ['wmfCancelCheck'],
];
