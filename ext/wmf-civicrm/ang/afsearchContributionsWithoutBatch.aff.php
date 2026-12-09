<?php
use CRM_Wmf_ExtensionUtil as E;

return [
  'type' => 'search',
  'title' => E::ts('Batch Allocation Check'),
  'icon' => 'fa-list-alt',
  'server_route' => 'civicrm/batch-assignment-check',
  'permission' => ['access CiviCRM'],
  'navigation' => [
    'parent' => 'Contributions',
    'label' => E::ts('Batch Check'),
    'weight' => 3,
  ],
];
