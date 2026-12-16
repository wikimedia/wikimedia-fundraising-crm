<?php

use CRM_Wmf_ExtensionUtil as E;

// BatchJournal.journal_type - each value is also the journal's file type
// (JournalGenerator::getFilePath()).
$types = [
  // The batch's main journal, in the instance its gateway deposits to.
  'primary_journal' => E::ts('Primary journal'),
  'foundation_to_endowment' => E::ts('Transfer out of the foundation, to the endowment'),
  'endowment_from_foundation' => E::ts('Transfer into the endowment, from the foundation'),
  'endowment_to_foundation' => E::ts('Transfer out of the endowment, to the foundation'),
  'foundation_from_endowment' => E::ts('Transfer into the foundation, from the endowment'),
  'foundation_board_designated' => E::ts('Board designated - foundation grant to the endowment'),
  'endowment_board_designated' => E::ts('Board designated - endowment revenue to Board Designated'),
];

$entities = [
  [
    'name' => 'OptionGroup_batch_journal_type',
    'entity' => 'OptionGroup',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'batch_journal_type',
        'title' => E::ts('Batch Journal Type'),
        'data_type' => 'String',
        'is_reserved' => TRUE,
      ],
      'match' => ['name'],
    ],
  ],
];
$weight = 0;
foreach ($types as $value => $label) {
  $entities[] = [
    'name' => 'OptionGroup_batch_journal_type_OptionValue_' . $value,
    'entity' => 'OptionValue',
    'cleanup' => 'unused',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'option_group_id.name' => 'batch_journal_type',
        'name' => $value,
        'value' => $value,
        'label' => $label,
        'weight' => ++$weight,
      ],
      'match' => ['option_group_id', 'name'],
    ],
  ];
}
return $entities;
