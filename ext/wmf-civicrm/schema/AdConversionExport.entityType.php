<?php

use CRM_Wmf_ExtensionUtil as E;

return [
  'name' => 'AdConversionExport',
  'table' => 'civicrm_ad_conversion_export',
  'class' => 'CRM_Wmf_DAO_AdConversionExport',
  'getInfo' => fn() => [
    'title' => E::ts('Ad Conversion Export'),
    'title_plural' => E::ts('Ad Conversion Exports'),
    'description' => E::ts('Ad click conversions exported to each destination.'),
  ],
  'getFields' => fn() => [
    'id' => [
      'sql_type' => 'int unsigned',
      'required' => TRUE,
      'primary_key' => TRUE,
      'auto_increment' => TRUE,
      'input_type' => 'Number',
      'title' => E::ts('Ad Conversion Export ID'),
    ],
    'contribution_id' => [
      'sql_type' => 'int unsigned',
      'required' => TRUE,
      'input_type' => 'EntityRef',
      'title' => E::ts('Contribution'),
      'entity_reference' => [
        'entity' => 'Contribution',
        'key' => 'id',
        'on_delete' => 'CASCADE',
      ],
    ],
    'destination_id' => [
      'sql_type' => 'int',
      'required' => TRUE,
      'input_type' => 'Select',
      'title' => E::ts('Destination'),
      'pseudoconstant' => [
        'option_group_name' => 'ad_param',
      ],
    ],
    'status_id' => [
      'sql_type' => 'int',
      'required' => TRUE,
      'input_type' => 'Select',
      'title' => E::ts('Status'),
      'pseudoconstant' => [
        'option_group_name' => 'ad_export_status',
      ],
    ],
    'export_date' => [
      'sql_type' => 'datetime',
      'required' => TRUE,
      'input_type' => 'Select Date',
      'title' => E::ts('Export Date'),
    ],
  ],
  'getIndices' => fn() => [
    'UI_contribution_destination' => [
      'name' => 'UI_contribution_destination',
      'fields' => [
        'contribution_id' => TRUE,
        'destination_id' => TRUE,
      ],
      'unique' => TRUE,
    ],
    'index_export_date' => [
      'name' => 'index_export_date',
      'fields' => [
        'export_date' => TRUE,
      ],
    ],
  ],
];
