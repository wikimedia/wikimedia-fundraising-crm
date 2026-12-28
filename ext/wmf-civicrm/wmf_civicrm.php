<?php

use Civi\Api4\CustomField;
use Civi\WMFHelper\Queue;
use Civi\WMFHook\Address as AddressHook;
use CRM_Wmf_ExtensionUtil as E;

require_once 'wmf_civicrm.civix.php';
// phpcs:disable
use Civi\WMFHook\Activity;
use Civi\WMFHook\CalculatedData;
use Civi\WMFHook\CancelCheckForm;
use Civi\WMFHook\Contribution;
use Civi\WMFHook\ContactModifiedTrigger;
use Civi\WMFHook\DonorHistoryTrigger;
use Civi\WMFHook\Import;
use Civi\WMFHook\ProfileDynamic;
use Civi\WMFHook\QuickForm;
use Civi\WMFHook\Data;
use Civi\Api4\MessageTemplate;
use Civi\WMFHelper\Language;
use Civi\WMFHook\PreferencesLink;
use Civi\WMFHook\ProspectTab;
use Civi\WMFStatistic\PrometheusReporter;

// phpcs:enable

/**
 * Implements hook_civicrm_config().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_config/
 */
function wmf_civicrm_civicrm_config(&$config) {
  _wmf_civicrm_civix_civicrm_config($config);
  $dispatcher = Civi::dispatcher();
  $dispatcher->addListener('civi.token.list', ['CRM_Wmf_Tokens', 'onListTokens']);
  // Ensure it runs after the first ones, since we override some core tokens.
  $dispatcher->addListener('civi.token.eval', ['CRM_Wmf_Tokens', 'onEvalTokens'], -200);

  $dispatcher->addListener('hook_civicrm_queueActive', [Queue::class, 'isSiteBusy']);

  // Import hooks.
  $dispatcher->addListener('hook_civicrm_importAlterMappedRow', [Import::class, 'alterMappedRow']);
  $dispatcher->addListener('civi.entity.fields::Batch', [Import::class, 'makeBatchNameImportable']);

  // Increase the weight on the angular directory in this extension so it overrides the others.
  // This ensures our tweaks take precedence, specifically we are overriding the form from the deduper extension.
  // See https://github.com/civicrm/civicrm-core/pull/30817.
  $dispatcher->addListener('&civi.afform.searchPaths', function(&$paths) {
    foreach ($paths as &$path) {
      if (str_contains($path['path'], __DIR__)) {
        $path['weight'] = 50;
      }
    }
  });

  $dispatcher->addListener('civi.afform.submit', ['Civi\WMFHook\AddAppealForm', 'preprocess'], 50);

  $dispatcher->addListener('civi.api.prepare', ['Civi\WMFHook\Contribution', 'apiPrepare']);
  $dispatcher->addListener('civi.api.prepare', ['Civi\WMFHook\FinancialDataChange', 'apiPrepare']);

  $dispatcher->addListener('hook_civicrm_pre::Individual', ['Civi\WMFHook\Contact', 'pre']);
  $dispatcher->addListener('hook_civicrm_pre::Organization', ['Civi\WMFHook\Contact', 'pre']);
  $dispatcher->addListener('hook_civicrm_merge', ['Civi\WMFHook\Contact', 'merge']);
  // After core builds the default display, so only the search fields change.
  $dispatcher->addListener('civi.search.defaultDisplay', ['Civi\WMFHook\Contact', 'autocompleteDefaultDisplay'], \Civi\API\Events::W_LATE);
  // Gift coding runs late so it sees params as modified by the other listeners,
  // GL code after it because it depends on the appeal, and FinancialDataChange
  // last so it sees the GL code.
  $dispatcher->addListener('hook_civicrm_pre::Contribution', ['Civi\WMFHook\Data', 'contributionPre'], 20);
  $dispatcher->addListener('hook_civicrm_pre::Contribution', ['Civi\WMFHook\Contribution', 'pre'], 10);
  $dispatcher->addListener('hook_civicrm_pre::Contribution', ['Civi\WMFHook\GiftCoding', 'contributionPre'], -100);
  $dispatcher->addListener('hook_civicrm_pre::Contribution', ['Civi\WMFHook\GLCode', 'contributionPre'], -150);
  $dispatcher->addListener('hook_civicrm_pre::Contribution', ['Civi\WMFHook\FinancialDataChange', 'pre'], -200);
  // TODO: add a isMajorGift listener here, which runs after GiftCoding because that may have changed the appeal
  $dispatcher->addListener('hook_civicrm_post::Contribution', ['Civi\WMFHook\GiftCoding', 'contributionPost']);
  $dispatcher->addListener('hook_civicrm_pre::Batch', ['Civi\WMFHook\Data', 'batchPre']);
  $dispatcher->addListener('hook_civicrm_pre::ContributionSoft', ['Civi\WMFHook\ContributionSoft', 'pre'], 10);
  $dispatcher->addListener('hook_civicrm_pre::ContributionSoft', ['Civi\WMFHook\GiftCoding', 'contributionSoftPre'], -100);
  $dispatcher->addListener('hook_civicrm_post::ContributionSoft', ['Civi\WMFHook\GLCode', 'contributionSoftPost']);
  $dispatcher->addListener('hook_civicrm_pre::Activity', ['Civi\WMFHook\GiftCoding', 'activityPre']);
  $dispatcher->addListener('hook_civicrm_post::Activity', ['Civi\WMFHook\GiftCoding', 'activityPost']);
}

/**
 * Implements hook_civicrm_permission().
 */
function wmf_civicrm_civicrm_permission(array &$permissions) {
  $permissions['access Zendesk iframe'] = [
    'label' => E::ts('WMF: Access Zendesk iframe'),
    'description' => E::ts('See donor summaries in the Zendesk sidebar iframe.'),
  ];
  $permissions['update read-only fields in SearchKit'] = [
    'label' => E::ts('WMF: Update read-only fields in SearchKit'),
    'description' => E::ts('Update view-only custom fields in the SearchKit Update dialog.'),
  ];
  $permissions['edit settlement information'] = [
    'label' => E::ts('WMF: Edit settlement information'),
    'description' => E::ts('Correct settlement batch references, dates & amounts on contributions. These drive the finance journals - restrict to the few people reconciling batches.'),
  ];
}

/**
 * Abuse the permissions hook to prevent de-duping without a limit
 *
 * @param string $permission
 * @param bool $granted
 *
 * @return bool
 */
function wmf_civicrm_civicrm_permission_check($permission, &$granted) {
  if ($permission === 'merge duplicate contacts') {
    $action = CRM_Utils_Request::retrieve('action', 'String');
    $path = CRM_Utils_System::currentPath();
    if (
      $path === 'civicrm/contact/dedupefind' &&
      !CRM_Utils_Request::retrieve('limit', 'Integer') &&
      ($action != CRM_Core_Action::PREVIEW)
    ) {
      CRM_Core_Session::setStatus(ts('Not permitted for WMF without a limit - this is a setting (dedupe_default_limit) configured on administer->system settings -> misc'));
      $granted = FALSE;
    }
  }
  return TRUE;
}

/**
 * Implements hook_civicrm_install().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_install
 */
function wmf_civicrm_civicrm_install() {
  _wmf_civicrm_civix_civicrm_install();
}

/**
 * Implements hook_civicrm_enable().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_enable
 */
function wmf_civicrm_civicrm_enable() {
  _wmf_civicrm_civix_civicrm_enable();
}

/**
 * Intercede in searches to unset 'force' when it appears to be accidentally set.
 *
 * This is a long standing wmf hack & it's not sure when the url would be hit by
 * a user but it can be replicated by accessing
 *
 * /civicrm/contribute/search?force=1&context=search&reset=1
 *
 * When this is working correctly the criteria form not the results will show.
 *
 * Note this is a totally weird place to do this - but seems tobe the only place called
 * before the search is rendered.
 *
 * @throws \CRM_Core_Exception
 * @noinspection PhpUnused
 */
function wmf_civicrm_civicrm_searchTasks($objectType, &$tasks) {
  if (CRM_Utils_Request::retrieveValue('context', 'String', 'search') === 'search'
    && CRM_Utils_Request::retrieve('qfKey', 'String') === NULL
  ) {
    $_GET['force'] = $_REQUEST['force'] = FALSE;
  }
  if ($objectType === 'contribution' && CRM_Core_Permission::check('refund contributions')) {
    $tasks[] = [
      'title' => E::ts('Refund'),
      'class' => 'CRM_Wmf_Form_RefundContribution',
      'is_single_mode' => TRUE,
      'name' => E::ts('Refund'),
      'url' => 'civicrm/refund_contribution?reset=1',
      'weight' => 130,
    ];
  }
}

function wmf_civicrm_civicrm_searchKitTasks(array &$tasks, bool $checkPermissions, ?int $userID, ?array $search = NULL): void {
  if (!$checkPermissions || CRM_Core_Permission::check('update read-only fields in SearchKit', $userID)) {
    $tasks['Contribution']['edit_gateway_fields'] = [
      'title' => E::ts('Edit gateway identifiers'),
      'icon' => 'fa-pencil',
      'module' => 'wmfSearchTasks',
      'uiDialog' => ['templateUrl' => '~/wmfSearchTasks/crmSearchTaskEditGatewayFields.html'],
      // Single record only
      'number' => '=== 1',
    ];
    $tasks['Contribution']['clear_settlement_fields'] = [
      'title' => E::ts('Clear settlement fields'),
      'icon' => 'fa-toilet',
      'apiBatch' => [
        'action' => 'update',
        'params' => [
          'values' => [
            'contribution_settlement.settlement_batch_reference' => '',
            'contribution_settlement.settlement_batch_reversal_reference' => '',
            'contribution_settlement.settled_donation_amount' => '',
            'contribution_settlement.settled_reversal_amount' => '',
            'contribution_settlement.settled_fee_amount' => '',
            'contribution_settlement.settled_fee_reversal_amount' => '',
            'contribution_settlement.settlement_date' => '',
            'contribution_settlement.settlement_currency' => '',
          ],
        ],

        'confirmMsg' => E::ts('Clear settlement fields for %1 %2?'),
        'runMsg' => E::ts('Clearing settlement fields for %1 %2...'),
        'successMsg' => E::ts('Successfully cleared settlement fields for %1 %2.'),
        'errorMsg' => E::ts('An error occurred while attempting to clear settlement fields for %1 %2.'),
      ],
    ];
  }
  if (!$checkPermissions || CRM_Core_Permission::check('edit settlement information', $userID)) {
    $tasks['Contribution']['edit_settlement_fields'] = [
      'title' => E::ts('Edit settlement information'),
      'icon' => 'fa-money',
      'module' => 'wmfSearchTasks',
      'uiDialog' => ['templateUrl' => '~/wmfSearchTasks/crmSearchTaskEditSettlementFields.html'],
      // Single record only
      'number' => '=== 1',
    ];
    $tasks['Contribution']['cancel_check'] = [
      'title' => E::ts('Cancel check'),
      'icon' => 'fa-ban',
      'crmPopup' => [
        'path' => "'civicrm/wmf/cancel-check#?Contribution1=' + ids[0]",
      ],
      // Single record only
      'number' => '=== 1',
    ];
  }
  if (CRM_Core_Permission::check('administer CiviCRM data')) {
    $tasks['Contact']['set_modified_date'] = [
      'title' => E::ts('Set modified date'),
      'icon' => 'fa-clock-o',
      'apiBatch' => [
        'action' => 'update',
        'params' => [
          'values' => [
            'modified_date' => date('Y-m-d H:i:s'),
          ],
        ],
        'confirmMsg' => E::ts('Set modified date to now for %1 %2?'),
        'runMsg' => E::ts('Setting modified date for %1 %2...'),
        'successMsg' => E::ts('Successfully set modified date for %1 %2.'),
        'errorMsg' => E::ts('An error occurred while attempting to set modified date for %1 %2.'),
      ],
    ];
    $tasks['Batch']['validate'] = [
      'title' => E::ts('Validate (WMF Audit)'),
      'entity' => 'Batch',
      'description' => E::ts('Run WMF audit validation for selected batches.'),
      'ui' => [
        'confirm' => E::ts('Validate %1 selected batch(es)?', [1 => '{count}']),
        'successMsg' => E::ts('Validation complete for %1 batch(es).', [1 => '{count}']),
      ],
      'apiBatch' => [
       'action' => 'validate',
        // Run in small batches.
        'batchSize' => 2,
        // Optional: continue even if some items fail
        'continueOnError' => TRUE,
      ],
    ];
    $tasks['Batch']['check_batch'] = [
      'title' => E::ts('Validate / Diagnose (show result)'),
      'icon' => 'fa-stethoscope',
      'module' => 'wmfSearchTasks',
      'uiDialog' => ['templateUrl' => '~/wmfSearchTasks/crmSearchTaskCheckBatch.html'],
      // Single record only - the result is shown in the dialog.
      'number' => '=== 1',
    ];
    $tasks['Batch']['generate_batch'] = [
      'title' => E::ts('Generate Batch'),
      'entity' => 'Batch',
      'description' => E::ts('Generate the journal for selected batches and push to Intacct, closing each batch on success.'),
      'ui' => [
        'confirm' => E::ts('Generate %1 selected batch(es)? This will push journal entries to Intacct and close each batch.', [1 => '{count}']),
        'successMsg' => E::ts('Generation complete for %1 batch(es).', [1 => '{count}']),
      ],
      'apiBatch' => [
       'action' => 'generateBatch',
        // Run in small batches.
        'batchSize' => 2,
        // Optional: continue even if some items fail
        'continueOnError' => TRUE,
      ],
    ];
    $tasks['Batch']['confirm'] = [
      'title' => E::ts('Confirm'),
      'icon' => 'fa-check',
      'apiBatch' => [
        'action' => 'update',
        'params' => [
          // The date lets generateBatch export the batch if it later goes to
          // needs_attention, & Batch.validate set it back to validated.
          'values' => ['status_id:name' => 'total_verified', 'batch_data.last_successful_total_verification_date' => 'now'],
        ],
        'confirmMsg' => E::ts('Confirm %1 %2 as verified?'),
        'runMsg' => E::ts('Confirming %1 %2...'),
        'successMsg' => E::ts('Successfully confirmed %1 %2.'),
        'errorMsg' => E::ts('An error occurred while attempting to confirm %1 %2.'),
      ],
    ];
    $tasks['Activity']['complete'] = [
      'title' => E::ts('Mark completed'),
      'icon' => 'fa-check',
      'apiBatch' => [
        'action' => 'update',
        'params' => [
          'values' => ['status_id:name' => 'Completed'],
        ],
        'confirmMsg' => E::ts('Mark %1 %2 as completed?'),
        'runMsg' => E::ts('Completing %1 %2...'),
        'successMsg' => E::ts('Successfully completed %1 %2.'),
        'errorMsg' => E::ts('An error occurred while attempting to complete %1 %2.'),
      ],
    ];
    // Only show when the search is for MG Engagement Activities specifically, less clutter
    // A bit fragile as it depends on this exact where clause (not IN or in an OR, etc)
    $mgEngagementClause = ['activity_type_id:name', '=', 'Major Gifts Engagement'];
    if (in_array($mgEngagementClause, $search['api_params']['where'] ?? [], TRUE)) {
      // Passing the activity type lets GiftCoding::activityPre identify MG Engagement completions without a lookup
      $tasks['Activity']['complete']['apiBatch']['params'] = [
        'values' => ['status_id:name' => 'Completed', 'activity_type_id:name' => 'Major Gifts Engagement'],
        'where' => [$mgEngagementClause],
      ];
      $tasks['Activity']['stewardship_complete'] = [
        'title' => E::ts('Stewardship complete'),
        'icon' => 'fa-handshake-o',
        'apiBatch' => [
          'action' => 'update',
          'params' => [
            'values' => ['Major_Gifts_Engagement.Stewardship_Completed' => 'now'],
            'where' => [$mgEngagementClause, ['Major_Gifts_Engagement.Stewardship_Completed', 'IS EMPTY']],
          ],
          'confirmMsg' => E::ts('Mark stewardship complete for %1 %2?'),
          'runMsg' => E::ts('Updating %1 %2...'),
          'successMsg' => E::ts('Successfully marked stewardship complete for %1 %2.'),
          'errorMsg' => E::ts('An error occurred while attempting to mark stewardship complete for %1 %2.'),
        ],
      ];
    }
    $tasks['PaymentAttempt']['label'] = [
      'title' => ts('Label as fraud'),
      'entity' => 'PaymentAttempt',
      'description' => ts('Manually label an attempt as fraud.'),
      'icon' => 'fa-thumbs-o-down',
      // Use get + chain to label
      'apiBatch' => [
        'action' => 'get',
        'params' => [
          'select' => ['order_id'],
          'chain' => [
            ['PaymentAttempt', 'label', ['orderID' => '$order_id', 'isFraud' => 1]],
          ],
        ],
        'confirmMsg' => E::ts('Label %1 %2 as fraud?'),
        'runMsg' => E::ts('Labeling %1 %2 as fraud...'),
        'successMsg' => E::ts('Successfully labeled %1 %2 as fraud.'),
        'errorMsg' => E::ts('An error occurred while attempting to label %1 %2 as fraud.'),
      ],
    ];
    $tasks['PaymentAttempt']['label_innocent'] = [
      'title' => ts('Label as innocent'),
      'entity' => 'PaymentAttempt',
      'description' => ts('Manually label an attempt as not fraud, in case of false positives.'),
      'icon' => 'fa-thumbs-o-up',
      // Use get + chain to label
      'apiBatch' => [
        'action' => 'get',
        'params' => [
          'select' => ['order_id'],
          'chain' => [
            ['PaymentAttempt', 'label', ['orderID' => '$order_id', 'isFraud' => 0]],
          ],
        ],
        'confirmMsg' => E::ts('Label %1 %2 as innocent?'),
        'runMsg' => E::ts('Labeling %1 %2 as innocent...'),
        'successMsg' => E::ts('Successfully labeled %1 %2 as innocent.'),
        'errorMsg' => E::ts('An error occurred while attempting to label %1 %2 as innocent.'),
      ],
    ];
  }
}

/**
 * Implements hook_civicrm_alterSettingsMetaData(().
 *
 * This hook sets the default for each setting to our preferred value.
 * It can still be overridden by specifically setting the setting.
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_alterSettingsMetaData/
 */
function wmf_civicrm_civicrm_alterSettingsMetaData(&$settingsMetaData, $domainID, $profile) {
  $configuredSettingsFile = __DIR__ . '/managed/Settings.php';
  $configuredSettings = include $configuredSettingsFile;
  foreach ($configuredSettings as $name => $value) {
    if (isset($settingsMetaData[$name])) {
      $settingsMetaData[$name]['default'] = $value;
    }
  }
}

/**
 * Implements hook_civicrm_buildForm
 *
 * @param string $formName
 * @param CRM_Core_Form $form
 *
 * @throws \CRM_Core_Exception
 * @noinspection PhpUnused
 */
function wmf_civicrm_civicrm_buildForm(string $formName, $form) {
  QuickForm::buildForm($formName, $form);
}

/**
 * Implements hook_civicrm_preProcess
 *
 * @param string $formName
 * @param CRM_Core_Form $form
 *
 * @noinspection PhpUnused
 */
function wmf_civicrm_civicrm_preProcess(string $formName, $form) {
  QuickForm::preProcess($formName, $form);
}

/**
 * Implements hook_civicrm_postProcess
 *
 * @param string $formName
 * @param CRM_Core_Form $form
 *
 * @noinspection PhpUnused
 */
function wmf_civicrm_civicrm_postProcess(string $formName, $form) {
  QuickForm::postProcess($formName, $form);
}

/**
 * Implementation of hook_civicrm_pre
 *
 * @param string $op
 * @param string $type
 * @param int $id
 * @param array $entity
 *
 * @throws \Civi\WMFException\WMFException
 * @noinspection PhpUnused
 */
function wmf_civicrm_civicrm_pre(string $op, $type, $id, &$entity) {
  switch ($type) {
    case 'Address':
      AddressHook::pre($op, $entity);
      break;
  }
}

function wmf_civicrm_civicrm_alterAPIPermissions($entity, $action, &$params, &$permissions) {
  // Allow any user that has 'view all contacts' to make the
  // civiproxy getpreferences API call.
  $permissions['civiproxy'] = [
    'getpreferences' => ['view all contacts'],
  ];
  // These can be removed if these are merged https://github.com/civicrm/civicrm-core/pulls?q=is%3Apr+author%3Aeileenmcnaughton+2752
  // Bug T279686
  $permissions['financial_type']['get'] = $permissions['contribution']['get'];
  $permissions['financial_trxn']['get'] = $permissions['contribution']['get'];
  $permissions['entity_financial_account']['get'] = $permissions['contribution']['get'];
  $permissions['financial_account']['get'] = $permissions['contribution']['get'];
}

/**
 * Implements hook_alterLogTables().
 *
 * This
 * 1) Alters the table to be INNODB - this should no longer be required
 * 2) Adds indexes to the id, log_conn_id (unique id for the connection)
 * log_conn_date (date of the change) and to all fields that reference the
 * contact.id field.
 * 3) Declares that some tables should be exempt from logging.
 *
 * @param array $logTableSpec
 */
function wmf_civicrm_civicrm_alterLogTables(array &$logTableSpec) {
  $contactReferences = CRM_Dedupe_Merger::cidRefs();
  foreach (array_keys($logTableSpec) as $tableName) {
    $contactIndexes = [];
    $logTableSpec[$tableName]['engine'] = 'INNODB';
    $logTableSpec[$tableName]['engine_config'] = 'ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4';
    $contactRefsForTable = CRM_Utils_Array::value($tableName, $contactReferences, []);
    foreach ($contactRefsForTable as $fieldName) {
      $contactIndexes['index_' . $fieldName] = $fieldName;
    }
    $logTableSpec[$tableName]['indexes'] = array_merge([
      'index_id' => 'id',
      'index_log_conn_id' => 'log_conn_id',
      'index_log_date' => 'log_date',
    ], $contactIndexes);
  }
  // Used by Logging.forgetme to find other contacts on an activity — and generally useful
  $logTableSpec['civicrm_activity_contact']['indexes']['index_activity_id'] = 'activity_id';

  // Exclude from logging tables to save disk given low value.
  $tablesNotToLog = [
    // financial tables that don't add much to forensics
    'civicrm_entity_financial_trxn',
    'civicrm_financial_item',
    'civicrm_financial_trxn',
    'civicrm_line_item',
    // our queues are not the primary source for this Acoustic based table (and there is a log of data)
    'civicrm_mailing_provider_data',
    // this table is not important because we don't send from civi / need to link back
    // mailing events within civi.
    'civicrm_mailing_job',
    // this table logs group membership & largely repeats log_civicrm_group_contact.
    'civicrm_subscription_history',
    // the volume of data in this table + it's read only nature mean it
    // doesn't make sense to track.
    'civicrm_contribution_tracking',
    // wmf_donor contains calculated data only.
    'wmf_donor',
    'wmf_donor_history',
    // payment attempt and model score tables are meant to only be read
    'civicrm_payment_attempt',
    'civicrm_payment_attempt_model_score',
    // rows are only ever added, each recording what was exported and when, so it is its own log
    'civicrm_ad_conversion_export',
  ];
  foreach ($tablesNotToLog as $noLoggingTable) {
    if (isset($logTableSpec[$noLoggingTable])) {
      unset($logTableSpec[$noLoggingTable]);
    }
  }
}

/**
 * Implements hook_civicrm_triggerInfo().
 *
 * @throws \CRM_Core_Exception
 */
function wmf_civicrm_civicrm_triggerInfo(&$info, $tableName) {
  foreach (CalculatedData::createForSourceTables($tableName) as $processor) {
    $info = array_merge($info, $processor->triggerInfo());
  }
  $recurProcessor = new ContactModifiedTrigger();
  $recurTriggerInfo = $recurProcessor->setTableName($tableName)->triggerInfo();
  $info = array_merge($info, $recurTriggerInfo);

  $donorHistoryProcessor = new DonorHistoryTrigger();
  $info = array_merge($info, $donorHistoryProcessor->setTableName($tableName)->triggerInfo());

  $info = Activity::alterTriggerSql($info);

  // Remove any disabled custom fields from our SQL. This allows us to stage the deletion process
  // 1) disable the field - can be done at any time
  // 2) reload triggers - can also be done at any time after 1 is done (but before 3)
  // 3) delete the fields - depending on the table size this may require an outage.
  $disabledCustomFields = CustomField::get(FALSE)
    ->addWhere('is_active', '=', FALSE)
    ->addSelect('column_name', 'name', 'custom_group_id.table_name', 'id')
    ->execute();
  $tablesToRemoveFieldsFrom = [];
  foreach ($disabledCustomFields as $disabledCustomField) {
    $tablesToRemoveFieldsFrom[$disabledCustomField['custom_group_id.table_name']][] = $disabledCustomField['column_name'];
  }
  foreach ($info as &$tableSpecification) {
    if (array_intersect((array) $tableSpecification['table'], array_keys($tablesToRemoveFieldsFrom))) {
      // For logging tables, which are the ones the replace will actually change, there
      // is just one table in the table array.
      foreach ($tablesToRemoveFieldsFrom[$tableSpecification['table'][0]] ?? [] as $disabledField) {
        // the field appears twice in the sql, once with NEW. prepended, replace that on first
        $tableSpecification['sql'] = str_replace(
          'OR IFNULL(OLD.`' . $disabledField . '`,\'\') <> IFNULL(NEW.`' . $disabledField . '`,\'\')',
          '', $tableSpecification['sql']);
        $tableSpecification['sql'] = str_replace(
          'NEW.`' . $disabledField . '`,', '', $tableSpecification['sql']);
        $tableSpecification['sql'] = str_replace(
          'OLD.`' . $disabledField . '`,', '', $tableSpecification['sql']);
        $tableSpecification['sql'] = str_replace(
          '`' . $disabledField . '`,', '', $tableSpecification['sql']);
      }
    }
  }
}

/**
 * Implements hook_civicrm_validateForm().
 *
 * @param string $formName
 * @param array $fields
 * @param array $files
 * @param CRM_Core_Form $form
 * @param array $errors
 */
function wmf_civicrm_civicrm_validateForm($formName, &$fields, &$files, &$form, &$errors) {
  if ($formName === 'CRM_Contact_Form_DedupeFind') {
    /* @var CRM_Contact_Form_DedupeFind $form */
    if (!$fields['limit']) {
      $errors['limit'] = ts('Save the database. Use a limit');
    }
    $ruleGroupID = $form->getDedupeRuleGroupID();
    if ($fields['limit'] > 1 && 'fishing_net' === civicrm_api3('RuleGroup', 'getvalue', ['id' => $ruleGroupID, 'return' => 'name'])) {
      $errors['limit'] = ts('The fishing net rule should only be applied to a single contact');
    }
  }
  if ($formName === 'CRM_Contribute_Form_Contribution') {
    /* @var CRM_Contribute_Form_Contribution $form */
    $errors = array_merge($errors, Contribution::validateForm($fields, $form), QuickForm::validateEnterableFields($fields, $form));
  }
  if ($formName === 'CRM_Contribute_Import_Form_MapField') {
    // T368998 this is a quick & dirty fix to get import form validation to accept
    // total_amount being missing when original currency & original amount are present.
    // A better fix would be to alter the civicrm api spec & use required-if
    // for total_amount. However, that also requires some upstreaming in the
    // import form so this merits a quick fix that is within our code, at least for now.
    $requiredFieldsError = $form->getElementError('_qf_default');
    // This could either be 'Missing required field: Total Amount' or
    // 'Missing required field: Financial Type, Total Amount.
    $pattern = '/Missing required field:(?:[^:]*?)\bTotal Amount\b/';

    // Perform the regex match
    if ($requiredFieldsError && preg_match($pattern, $requiredFieldsError, $matches)) {
      $mappedFields = CRM_Utils_Array::collect(0, $fields['mapper']);
      // If total amount is not set but original amount fields are then remove.
      if (in_array('Contribution.contribution_extra.original_currency', $mappedFields, TRUE)
        && in_array('Contribution.contribution_extra.original_amount', $mappedFields, TRUE)
      ) {
        $requiredFieldsError = trim(str_replace('Total Amount', '', $requiredFieldsError));
        if (str_ends_with($requiredFieldsError, 'Missing required field:')) {
          $requiredFieldsError = '';
        }
        elseif (str_ends_with($requiredFieldsError, ' and')) {
          $requiredFieldsError = substr($requiredFieldsError, 0, -4);
        }
        $form->setElementError('_qf_default', $requiredFieldsError);
      }
    }
  }
}

/**
 * Implements hook civicrm_customPre().
 *
 * https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_customPre/
 *
 * @param string $op
 * @param int $groupID
 * @param int $entityID
 * @param array $params
 */
function wmf_civicrm_civicrm_customPre(string $op, int $groupID, int $entityID, array &$params): void {
  Data::customPre($op, $groupID, $entityID, $params);
}

/**
 * Implementation of hook_civicrm_post, used to update contribution_extra fields
 * and wmf_donor rollup fields as well as send large donation notifications
 * and to set modified date for contacts when they add a double opt-in activity.
 *
 * @implements hook_civicrm_post
 *
 * @param string $op
 * @param string $type
 * @param int $id
 * @param \CRM_Core_DAO $entity
 *
 * @throws \Civi\WMFException\WMFException
 * @throws \CRM_Core_Exception
 */
function wmf_civicrm_civicrm_post($op, $type, $id, &$entity) {
  switch ($type) {
    case 'Contribution':
      \Civi\WMFHelper\Contribution::updateWMFDonorLastDonation($op, $entity);
      \Civi\WMFHook\Contribution::post($op, $entity);
      break;
    case 'ContributionRecur':
      \Civi\WMFHelper\ContributionRecur::cancelRecurAutoRescue($op, $id, $entity);
      break;
    case 'Activity':
      \Civi\WMFHook\Activity::post($op, $id, $entity);
      break;
  }
}

/**
 * Add Email Preferences Center link to contact summary block list
 *
 * @param array $blocks
 */
function wmf_civicrm_civicrm_contactSummaryBlocks(array &$blocks) {
  PreferencesLink::contactSummaryBlocks($blocks);
}

/**
 * Add mailing event tab to contact summary screen
 * @param string $tabsetName
 * @param array $tabs
 * @param array $context
 */
function wmf_civicrm_civicrm_tabset($tabsetName, &$tabs, $context) {
    if ($tabsetName == 'civicrm/contact/view') {
        $contactID = $context['contact_id'];
        $url = CRM_Utils_System::url('civicrm/contact/zendesk/view', "reset=1&force=1&cid=$contactID");
        $tabs[] = [
            'title' => ts('Zendesk Tickets'),
            'id' => 'zendesk',
            'icon' => 'crm-i fa-envelope-open-o',
            'url' => $url,
            'weight' => 100,
            'class' => 'livePage'
        ];
    }
}

/**
 * Assign template parameters for email preference link contact summary block
 *
 * @param CRM_Core_Page $page
 */
function wmf_civicrm_civicrm_pageRun(CRM_Core_Page $page) {
  PreferencesLink::pageRun($page);
  ProspectTab::pageRun($page);
  $pageClass = get_class($page);
  // Pages to load the ContributionTracking Module into - loading into the summary page because of the contribution view popup
  $ctPages = ['CRM_Contact_Page_View_Summary', 'CRM_Contribute_Page_Tab'];
  if (in_array($pageClass, $ctPages)) {
    Civi::service('angularjs.loader')->addModules('afsearchContributionTracking');
  }
  if ($pageClass === 'CRM_Contact_Page_View_Summary') {
    $countUrl = CRM_Utils_System::url('civicrm/contact/zendesk/count', ['cid' => $page->getContactID()], FALSE, NULL, FALSE);
    CRM_Core_Resources::singleton()->addScript("
      CRM.$(function($) {
        $.getJSON(" . json_encode($countUrl) . ").done(function(data) {
          if (data.count !== null) {
            CRM.tabHeader.updateCount('#tab_zendesk', data.count);
          }
        });
      });
    ");
  }
  ProfileDynamic::pageRun($page);
  // Only add the markup to the contribution page
  if ($pageClass === 'CRM_Contribute_Page_Tab') {
    $id = $page->getVar('_id');
    if ($id != NULL) {
      CRM_Core_Region::instance('page-body')->add([
        'markup' => '<crm-angular-js modules="afsearchContributionTracking">
          <div class="spacer" style="height: 20px;"></div>
          <h3>Contribution Tracking</h3><form id="bootstrap-theme"><afsearch-contribution-tracking options="{contribution_id:' . $id . '}"></afsearch-contribution-tracking></form></crm-angular-js>',
      ]);
    }
  }
}

/**
 * @param string $workflowName
 *
 * @return array
 * @throws \CRM_Core_Exception
 * @throws \Civi\API\Exception\UnauthorizedException
 */
function _wmf_civicrm_managed_get_translations(string $workflowName): array {
  $template = MessageTemplate::get(FALSE)
    ->addWhere('workflow_name', '=', $workflowName)
    ->addWhere('is_reserved', '=', 0)
    ->setSelect(['id'])->execute()->first();
  if (empty($template['id'])) {
    return [];
  }
  $translations = [];
  $directory = __DIR__ . '/msg_templates/' . $workflowName . '/';
  // The folder may contain pseudo-directories '.' and '..' and the files we actually want.
  $files = array_diff(scandir($directory), ['.', '..']);

  foreach ($files as $file) {
    $content = file_get_contents($directory . $file);
    $parts = explode('.', $file);
    $language = $parts[1];
    $field = 'msg_' . $parts[2];
    if ($workflowName === 'recurring_failed_message') {
      // We added these translations to live first
      // and then realised the namespacing was inadequate. But, it's a pain
      // to change the name of the existing installed entities - since
      // adding a new better name-spaced name would create duplicate translation
      // entities.
      $managedEntityName = 'translation_' . $language . '_' . $field;
    }
    else {
      $managedEntityName = 'translation_' . $workflowName . '_' . $language . '_' . $field;
    }

    $translations[] = [
      'name' => $managedEntityName,
      'entity' => 'Translation',
      'cleanup' => 'never',
      'update' => 'never',
      'params' => [
        'version' => 4,
        'checkPermissions' => FALSE,
        'match' => ['entity_id', 'entity_table', 'entity_field', 'language'],
        'values' => [
          'entity_table' => 'civicrm_msg_template',
          'entity_field' => $field,
          'entity_id' => $template['id'],
          'language' => Language::getLanguageCode($language),
          'string' => $content,
          'status_id:name' => 'active',
        ],
      ],
    ];
  }
  return $translations;
}

/**
 * Implements hook_civicrm_links().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_links/
 *
 */
function wmf_civicrm_civicrm_links($op, $objectName, $objectId, &$links, &$mask, &$values) {
  // links on the right side of the Recurring Contributions tab in Contributions
  if ($objectName === 'Contribution' && $op === 'contribution.selector.recurring') {
    // Move Cancel to second position.
    foreach ($links as &$link) {
      if ($link['name'] === 'Cancel') {
        $link['weight'] = -15;
      }
    }
    $recur = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name', 'frequency_unit')
      ->addWhere('id', '=', $objectId)
      ->execute()->first();
    if (CRM_Core_Permission::check('edit contributions')) {
      if ($recur['contribution_status_id:name'] === 'Cancelled') {
        $links[] = [
          'name' => ts('Edit Reason'),
          'title' => ts('Edit Cancellation Reason'),
          'url' => 'civicrm/wmf/edit-cancel-reason',
          'qs' => 'reset=1&crid=%%crid%%',
          'extra' => 'class="crm-popup small-popup"',
          'weight' => 5,
        ];
      }
    }
    if ($recur['contribution_status_id:name'] === 'Failed') {
      $links[] = [
        'name' => ts('Send 1st Failure Email'),
        'title' => ts('Send 1st Failure Email'),
        'url' => 'civicrm/wmf/recurringnotification?workflow=recurring_failed_message',
        'qs' => "contribution_recur_id=$objectId&entity_id=$objectId",
        'class' => 'crm-popup large-popup',
        'weight' => 10,
      ];
      $links[] = [
        'name' => ts('Send 2nd Failure Email'),
        'title' => ts('Send 2nd Failure Email'),
        'url' => 'civicrm/wmf/recurringnotification?workflow=recurring_second_failed_message',
        'qs' => "contribution_recur_id=$objectId&entity_id=$objectId",
        'class' => 'crm-popup large-popup',
        'weight' => 20,
      ];
    }
    if (!in_array($recur['contribution_status_id:name'], ['Cancelled', 'Failed', 'Completed'])) {
      if ($recur['frequency_unit'] === 'year') {
        $links[] = [
          'name' => ts('Send Annual Prenotification'),
          'title' => ts('Send Annual Recurring Prenotification Email'),
          'url' => 'civicrm/workflow-message-preview-and-send',
          'qs' => 'reset=1&workflow=annual_recurring_prenotification&crid=%%crid%%',
          'extra' => 'class="crm-popup large-popup"',
          'weight' => 40,
        ];
      }
      $links[] = [
        'name' => ts('Send Upgrade TY'),
        'title' => ts('Send Recurring Upgrade Thank You Email'),
        'url' => 'civicrm/workflow-message-preview-and-send',
        'qs' => 'reset=1&workflow=recurring_upgrade_message&crid=%%crid%%',
        'extra' => 'class="crm-popup large-popup"',
        'weight' => 50,
      ];
    }
  }

  if ($objectName === 'Activity') {
    Activity::links($objectId, $links);
  }
  // 'Cancel check' on the contribution tab - opens the same afform as the
  // SearchKit task. No 'qs' so the url (with its #? args) is used as is.
  if ($objectName === 'Contribution' && $op === 'contribution.selector.row' && CancelCheckForm::isCancellable((int) $objectId)) {
    $links[] = [
      'name' => E::ts('Cancel check'),
      'title' => E::ts('Cancel check'),
      'url' => CRM_Utils_System::url(CancelCheckForm::getUrl((int) $objectId)),
      'class' => 'crm-popup wmf-cancel-check',
      'weight' => 120,
    ];
    CancelCheckForm::addRefreshScript();
  }
}

/**
 * Get a reference to the damaged queue.
 *
 * @param \CRM_Queue_Queue $original
 *
 * @return \CRM_Queue_Queue
 */
function find_damaged_queue(\CRM_Queue_Queue $original): \CRM_Queue_Queue {
  $name = $original->getName() . '/damaged';
  return \Civi::queue($name, [
    'type' => 'SqlParallel',
    'status' => 'aborted', // The queue never executes
    'error' => 'abort',
    'agent' => NULL,
  ]);
}

/**
 * @throws \Civi\Core\Exception\DBQueryException
 */
function wmf_civicrm_civicrm_queueTaskError(\CRM_Queue_Queue $queue, $item, &$outcome, ?\Throwable $exception): void {
  // Can this be NULL - that feels incorrect but we had handling for it??
  $itemID = empty($item) ? NULL : $item->id;
  // Log an alert on the first & last fail & if that weird 'no item' scenario occurs.
  if ($outcome === 'abort' || !$itemID || ((int) $item->run_count) === 1) {
    $message = "Queue item from {$queue->getName()} with id={$itemID} failed with exception=\"{$exception->getMessage()}\"";
    $subject = 'Fail Mail from coworker queue ' . $queue->getName() . ' item ' . $itemID . ': ' . gethostname();
    $mailableDetails = $message . ($outcome === 'abort' ? ', aborted and moved to the dedicated damaged queue' : ', will be retried');

    \Civi::log('wmf')->alert(
      $subject,
      ['message' => $mailableDetails, 'subject' => $subject]
    );
  }

  if ($outcome === 'abort' && $itemID) {
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_queue_item SET queue_name = %1 WHERE id = %2', [
      1 => [find_damaged_queue($queue)->getName(), 'String'],
      2 => [$itemID, 'Positive'],
    ]);
    $outcome = 'retry';
  }
}

/**
 * Implements hook_civicrm_invalidateChecksum().
 *
 * Reject checksums that never expire, which we used to send for primary email
 * change verification until Nov 2026.
 */
function wmf_civicrm_civicrm_invalidateChecksum($contactID, $checksum, &$invalid): void {
  if (str_ends_with((string) $checksum, '_inf')) {
    $invalid = TRUE;
  }
}

/**
 * Listener for hook defined in CRM_SmashPig_Hook::smashpigOutputStats
 * @param array $stats
 */
function wmf_civicrm_civicrm_smashpig_stats($stats) {
  $metrics = [];
  foreach ($stats as $status => $count) {
    $lcStatus = strtolower($status);
    $metrics["recurring_smashpig_$lcStatus"] = $count;
  }
  $prometheusPath = \Civi::settings()->get('metrics_reporting_prometheus_path');
  $reporter = new PrometheusReporter($prometheusPath);
  $statsSuffix = getenv('SMASHPIG_JOB_LABEL');
  if ($statsSuffix) {
    $statsSuffix = "_$statsSuffix";
  } else {
    $statsSuffix = '';
  }
  $reporter->reportMetrics("recurring_smashpig$statsSuffix", $metrics);
}

/**
 * Implements hook_civicrm_summaryActions().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_summaryActions/
 *
 */
function wmf_civicrm_civicrm_summaryActions(&$actions, $contactID)
{
  $actions['otherActions']['referrals'] = [
    'title' => 'Find referrals',
    'weight' => 505,
    'ref' => 'find-referrals',
    'key' => 'referrals',
    'href' => '/civicrm/referralspercontact#/?source_contact_id,target_contact_id=' . $contactID,
    'class' => 'crm-popup',
  ];
  $actions['mg_engagement'] = [
    'title' => E::ts('Add MG Engagement'),
    'weight' => 6,
    'ref' => 'add-mg-engagement',
    'key' => 'mg_engagement',
    'href' => CRM_Utils_System::url('civicrm/mg-engagement/add', '', FALSE, '?target_contact_id=' . $contactID),
    'class' => 'crm-popup',
  ];
}
