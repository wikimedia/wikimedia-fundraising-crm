<?php

use CRM_Wmf_ExtensionUtil as E;

return [
  'name' => 'BatchJournal',
  'table' => 'civicrm_batch_journal',
  'class' => 'CRM_Wmf_DAO_BatchJournal',
  'getInfo' => fn() => [
    'title' => E::ts('Batch Journal'),
    'title_plural' => E::ts('Batch Journals'),
    'description' => E::ts('A journal Intacct has confirmed for a batch - one row per journal.'),
  ],
  'getFields' => fn() => [
    'id' => [
      'sql_type' => 'int unsigned',
      'required' => TRUE,
      'primary_key' => TRUE,
      'auto_increment' => TRUE,
      'input_type' => 'Number',
      'title' => E::ts('Batch Journal ID'),
    ],
    'batch_id' => [
      'sql_type' => 'int unsigned',
      'required' => TRUE,
      'input_type' => 'EntityRef',
      'title' => E::ts('Batch'),
      'entity_reference' => [
        'entity' => 'Batch',
        'key' => 'id',
        'on_delete' => 'CASCADE',
      ],
    ],
    'journal_type' => [
      'sql_type' => 'varchar(64)',
      'required' => TRUE,
      'input_type' => 'Select',
      'title' => E::ts('Journal Type'),
      'description' => E::ts('What the journal is for - also its file type, e.g. foundation_to_endowment.'),
      'pseudoconstant' => [
        'option_group_name' => 'batch_journal_type',
      ],
    ],
    'instance' => [
      'sql_type' => 'varchar(32)',
      'required' => TRUE,
      'input_type' => 'Text',
      'title' => E::ts('Instance'),
      'description' => E::ts('The Intacct instance the journal is posted to - foundation or endowment. The source side of a transfer is posted to the instance the money leaves.'),
    ],
    'suffix' => [
      // Not required: APIv4 treats a '' default as none, so a required
      // suffix would refuse the primary journal's empty one.
      'sql_type' => 'varchar(8)',
      'default' => '',
      'input_type' => 'Text',
      'title' => E::ts('Suffix'),
      'description' => E::ts('Added to the batch name to make the journal name in Intacct.'),
    ],
    'remote_identifier' => [
      'sql_type' => 'varchar(255)',
      'input_type' => 'Text',
      'title' => E::ts('Remote Identifier'),
      'description' => E::ts('Intacct transaction number.'),
    ],
    'remote_url' => [
      'sql_type' => 'varchar(512)',
      'input_type' => 'Url',
      'title' => E::ts('Remote URL'),
    ],
    'exchange_rate' => [
      'sql_type' => 'double',
      'input_type' => 'Number',
      'data_type' => 'Float',
      'title' => E::ts('Exchange Rate'),
      'description' => E::ts('The rate Intacct applied to this journal.'),
    ],
    'confirmed_date' => [
      'sql_type' => 'timestamp',
      'input_type' => 'Select Date',
      'title' => E::ts('Confirmed Date'),
      'description' => E::ts('When we first recorded Intacct confirming the journal - empty for backfilled journals until confirmed again.'),
    ],
  ],
  'getIndices' => fn() => [
    'UI_batch_journal_type' => [
      'name' => 'UI_batch_journal_type',
      'fields' => [
        'batch_id' => TRUE,
        'journal_type' => TRUE,
      ],
      'unique' => TRUE,
    ],
  ],
];
