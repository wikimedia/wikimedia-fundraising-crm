<?php
use CRM_Wmf_ExtensionUtil as E;

return [
  'type' => 'search',
  'title' => E::ts('Adjustments'),
  'icon' => 'fa-list-alt',
  'server_route' => 'civicrm/adjustments',
  'permission' => ['access CiviCRM'],
  'navigation' => [
    'parent' => 'Contributions',
    'label' => E::ts('Adjustments'),
    'weight' => 4,
  ],
];
