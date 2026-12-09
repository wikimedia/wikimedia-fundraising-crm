<?php
use CRM_Wmf_ExtensionUtil as E;

return [
  [
    'name' => 'SavedSearch_Adjustment_Batches',
    'entity' => 'SavedSearch',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'Adjustment_Batches',
        'label' => E::ts('Adjustment Batches'),
        'api_entity' => 'Custom_FinancialDataAdjustment',
        'api_params' => [
          'version' => 4,
          'select' => [
            'id',
            'original_batch',
            'adjustment_batch_reference',
            'gl_code_after',
            'gl_code_before',
            'is_endowment_before',
            'is_endowment_after',
            // gl_code_before can be NULL, so compare null-safely: (a <=> b) = 0 means changed.
            '(gl_code_before <=> gl_code_after = 0) AS is_gl_code_changed',
            '(is_endowment_before != is_endowment_after) AS is_endowment_changed',
            'status:label',
            'entity_id.total_amount',
            'created_date',
          ],
          'orderBy' => [],
          'where' => [],
          'groupBy' => [],
          'join' => [],
          'having' => [],
        ],
      ],
      'match' => ['name'],
    ],
  ],
  [
    'name' => 'SavedSearch_Adjustment_Batches_SearchDisplay_Adjustment_Batches_Table_1',
    'entity' => 'SearchDisplay',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'Adjustment_Batches_Table_1',
        'label' => E::ts('Adjustment Batches Table 1'),
        'saved_search_id.name' => 'Adjustment_Batches',
        'type' => 'table',
        'settings' => [
          'description' => NULL,
          'sort' => [],
          'limit' => 50,
          'pager' => [],
          'placeholder' => 5,
          'actions' => TRUE,
          'classes' => ['table', 'table-striped'],
          'columnMode' => 'auto',
          'actions_display_mode' => 'menu',
        ],
      ],
      'match' => ['saved_search_id', 'name'],
    ],
  ],
];
