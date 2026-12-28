<?php
// Class to hold wmf functionality that alters core quickforms.

namespace Civi\WMFHook;

use Civi\Api4\Contact;
use Civi\Api4\Contribution as ContributionApi;
use Civi\Api4\GatewayAccount;
use Civi\WMFHelper\Contribution as ContributionHelper;
use Civi\WMFHelper\ContributionRecur;
use CRM_Activity_Form_Activity;
use CRM_Core_Form;
use CRM_Wmf_ExtensionUtil as E;

class QuickForm {

  /**
   * View-only custom fields finance can enter on a new contribution.
   *
   * These are normally set by code (eg the audit), so core renders them
   * frozen and drops them on save - we unfreeze them and save them in
   * postProcess().
   */
  private const ENTERABLE_FIELDS = [
    'contribution_settlement' => [
      'settlement_batch_reference',
      'settlement_date',
      'settlement_currency',
      'settled_donation_amount',
      'settled_fee_amount',
    ],
    'contribution_extra' => [
      'gateway_account',
      'gateway_txn_id',
    ],
  ];

  /**
   * @param string $formName
   * @param CRM_Core_Form $form
   *
   * @throws \CRM_Core_Exception
   */
  public static function buildForm($formName, $form) {
    switch ($formName) {
      case 'CRM_Contribute_Form_Contribution':
        self::buildFormContributionForm($form);
        break;

      case 'CRM_Custom_Form_CustomDataByType':
        self::buildFormCustomData($form);
        self::buildFormEnterableFields($form);
        break;

      case 'CRM_Activity_Form_Activity':
        if (($form->_action & \CRM_Core_Action::ADD) && self::isMajorGiftsEngagementForm($form)) {
          $form->setDefaults([
            'status_id' => \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'status_id', 'Scheduled'),
          ]);
        }
        break;

      case 'CRM_Contribute_Form_CancelSubscription':
        if ($form->elementExists('cancel_reason')) {
          $form->removeElement('cancel_reason');
          $reasons = ContributionRecur::getDonorCancelReasons();
          $props['options'] = array_combine($reasons, $reasons);
          // Adds the modified cancel_reason as required with TRUE
          $form->addSelect('cancel_reason', $props, TRUE);
        }

      case 'CRM_Contribute_Form_Search':
      case 'CRM_Contact_Form_Search_Advanced':
        // Remove the field 'Contributions OR Soft Credits?' from the contribution search
        // and advanced search pages.
        // This filter has to be removed as it attempts to create an insanely big
        // temporary table that kills the server.
        if ($form->elementExists('contribution_or_softcredits')) {
          $form->removeElement('contribution_or_softcredits');
          $form->addOptionalQuickFormElement('contribution_or_softcredits');
        }
        break;

      case 'CRM_Contact_Form_Merge':
        $template = CRM_Core_Form::getTemplate();
        $groupId = CalculatedData::getCalculatedCustomFieldGroupID();
        $rows = $template->getTemplateVars('rows');
        $summaryRows = $form->getTemplateVars('summary_rows');
        if (isset($rows["custom_group_$groupId"])) {
          unset($rows["custom_group_$groupId"]);
          $form->assign('rows', $rows);
        }
        foreach (CalculatedData::getCalculatedCustomFields() as $field) {
          $id = $field['id'];
          $elementName = "move_custom_$id";
          $rowExists = isset($rows[$elementName]);
          if ($field['name'] === 'all_funds_last_donation_date' && $rowExists) {
            // Add the last donation date to the summary fields that show at the
            // top of the merge screen - this makes it easier for Donor relations.
            // See https://phabricator.wikimedia.org/T256314#8385450
            $lastDonationValues = $rows[$elementName];
            $summaryRows[] = [
              'name' => 'all_funds_last_donation_date',
              'label' => $field['label'],
              'main_contact_value' => $lastDonationValues['main'] ?? '',
              'other_contact_value' => $lastDonationValues['other'] ?? '',
            ];
          }
          if ($form->elementExists($elementName)) {
            $form->removeElement($elementName);
          }
          if ($rowExists) {
            unset($rows[$elementName]);
          }
        }
        $mainCid = $form->getTemplateVars('main_cid');
        $otherCid = $form->getTemplateVars('other_cid');
        $doubleOptInActivities = \Civi\Api4\Activity::get(FALSE)
          ->addClause('OR',
            ['target_contact_id', 'CONTAINS', $mainCid],
            ['target_contact_id', 'CONTAINS', $otherCid],
          )
          ->addWhere('activity_type_id:name', '=', 'Double Opt-In')
          ->addWhere('status_id:name', '=', 'Completed')
          ->addSelect('subject', 'target_contact_id')
          ->execute();
        if ($doubleOptInActivities->count() > 0) {
          $optInSummaryRow = [
            'name' => 'double_opt_in_email',
            'label' => 'Double Opt-In Email'
          ];
          foreach($doubleOptInActivities as $activity) {
            if (in_array($mainCid, $activity['target_contact_id'])) {
              $optInSummaryRow['main_contact_value'] = $activity['subject'];
            }
            if (in_array($otherCid, $activity['target_contact_id'])) {
              $optInSummaryRow['other_contact_value'] = $activity['subject'];
            }
          }
          $summaryRows[] = $optInSummaryRow;
        }
        $form->assign('rows', $rows);
        $form->assign('summary_rows', $summaryRows);
        break;
    }
  }

  /**
   * Save the enterable fields entered on a new contribution.
   */
  public static function postProcess(string $formName, CRM_Core_Form $form): void {
    if (!$form instanceof \CRM_Contribute_Form_Contribution || !self::isFinanceEntryForm($form) || !$form->getContributionID()) {
      return;
    }
    $values = [];
    foreach (self::getEnterableElements($form) as $name => $elementName) {
      $value = $form->getSubmittedValue($elementName);
      if ($value !== NULL && $value !== '') {
        $values[$name] = $value;
      }
    }
    if (isset($values['contribution_extra.gateway_account'])) {
      $gateway = self::getGatewayAccounts()[$values['contribution_extra.gateway_account']]['gateway'] ?? NULL;
      if ($gateway) {
        $values['contribution_extra.gateway'] = $gateway;
      }
    }
    if ($values) {
      ContributionApi::update(FALSE)
        ->addWhere('id', '=', $form->getContributionID())
        ->setValues($values)
        ->execute();
    }
  }

  /**
   * Validate the enterable fields entered on a new contribution.
   *
   * @return array
   *   Errors keyed by element name.
   */
  public static function validateEnterableFields(array $fields, CRM_Core_Form $form): array {
    if (!self::isFinanceEntryForm($form)) {
      return [];
    }
    $elements = self::getEnterableElementNames();
    $settlementValues = $extraValues = [];
    foreach ($elements as $name => $elementName) {
      $value = trim((string) ($fields[$elementName] ?? ''));
      if ($value === '') {
        continue;
      }
      if (str_starts_with($name, 'contribution_settlement.')) {
        $settlementValues[$name] = $value;
      }
      else {
        $extraValues[$name] = $value;
      }
    }
    return self::validateSettlementValues($settlementValues, $elements) + self::validateExtraValues($extraValues, $elements);
  }

  /**
   * Settlement details need a batch reference, date, currency & amount.
   */
  private static function validateSettlementValues(array $values, array $elements): array {
    if (!$values) {
      return [];
    }
    $errors = [];
    if (!isset($values['contribution_settlement.settlement_batch_reference'])) {
      $errors[$elements['contribution_settlement.settlement_batch_reference']] = E::ts('Enter the settlement batch reference for these settlement details.');
      return $errors;
    }
    foreach (['settlement_date', 'settlement_currency', 'settled_donation_amount'] as $required) {
      $name = 'contribution_settlement.' . $required;
      if (isset($elements[$name]) && !isset($values[$name])) {
        $errors[$elements[$name]] = E::ts('This is required when a settlement batch reference is entered.');
      }
    }
    if (isset($values['contribution_settlement.settlement_currency']) && !ContributionHelper::isValidCurrency($values['contribution_settlement.settlement_currency'])) {
      $errors[$elements['contribution_settlement.settlement_currency']] = E::ts('Please set a supported currency code.');
    }
    return $errors;
  }

  /**
   * The gateway account must be a known one.
   */
  private static function validateExtraValues(array $values, array $elements): array {
    $errors = [];
    if (isset($values['contribution_extra.gateway_account']) && !isset(self::getGatewayAccounts()[$values['contribution_extra.gateway_account']])) {
      $errors[$elements['contribution_extra.gateway_account']] = E::ts('Please select a known gateway account.');
    }
    return $errors;
  }

  /**
   * @return array
   *   Gateway accounts keyed by name.
   */
  private static function getGatewayAccounts(): array {
    if (!isset(\Civi::$statics[__CLASS__]['gateway_accounts'])) {
      \Civi::$statics[__CLASS__]['gateway_accounts'] = (array) GatewayAccount::get(FALSE)
        ->addSelect('name', 'label', 'gateway')
        ->addOrderBy('label')
        ->execute()->indexBy('name');
    }
    return \Civi::$statics[__CLASS__]['gateway_accounts'];
  }

  public static function preProcess(string $formName, CRM_Core_Form $form): void {
    switch ($formName) {
      case 'CRM_Activity_Form_Activity':
        /** @var CRM_Activity_Form_Activity $form */
        if (self::isRecurringUpgradeDeclineForm($form)) {
          $form->setDefaults([
            'subject' => 'Decline recurring upgrade'
          ]);
        } elseif (self::isDoubleOptInForm($form)) {
          // pre-populate subject with primary email
          $primaryEmail = Contact::get(FALSE)
            ->addWhere('id', '=', \CRM_Utils_Request::retrieve('cid', 'Integer'))
            ->addSelect('email_primary.email')
            ->execute()->first()['email_primary.email'];
          $form->setDefaults([
            'subject' => $primaryEmail
          ]);
        }
        break;
      case 'CRM_Contribute_Form_AdditionalPayment':
        // Add links to transaction info in payment processor consoles
        /** @var \CRM_Contribute_Form_AdditionalPayment $form */
        if (!$form->isViewMode()) {
          return;
        }
        // fall through to next
      case 'CRM_Contribute_Form_ContributionView':
        $payments = $form->getTemplateVars('payments');
        foreach ($payments as &$payment) {
          if (!empty($payment['trxn_id'])) {
            $url = \Civi\WMFHelper\Contribution::getURLForTransactionID($payment['trxn_id']);
            if ($url) {
              $payment['trxn_id'] = '<a href="' . htmlspecialchars($url) . '" target="_blank">' .
                htmlspecialchars($payment['trxn_id']) . '</a>';
            }
          }
        }
        $form->assign('payments', $payments);
        if ($form instanceof \CRM_Contribute_Form_ContributionView) {
          CancelCheckForm::addViewButton($form);
        }
    }
  }

  /**
   *
   */
  protected static function getSourceJS() {
    return file_get_contents(__DIR__ . '/js/' . 'validateSource.js');
  }

  /**
   * @param CRM_Core_Form $form
   *
   * @throws \CRM_Core_Exception
   */
  protected static function buildFormContributionForm(CRM_Core_Form $form): void {
    \CRM_Core_Resources::singleton()->addScript(self::getSourceJS());
    // On submit core registers the custom fields (frozen) so they are in the
    // submitted values - unfreeze ours so the entered values come through.
    if (self::isFinanceEntryForm($form)) {
      foreach (self::getEnterableElements($form) as $elementName) {
        $form->getElement($elementName)->unfreeze();
      }
    }
  }

  /**
   * Is this a new contribution being entered by someone who may set the enterable fields?
   */
  private static function isFinanceEntryForm(CRM_Core_Form $form): bool {
    $isNewContribution = $form instanceof \CRM_Custom_Form_CustomDataByType
      ? \CRM_Utils_Request::retrieve('type', 'String') === 'Contribution' && !\CRM_Utils_Request::retrieve('entityID', 'Positive')
      : (bool) ($form->getAction() & \CRM_Core_Action::ADD);
    return $isNewContribution && \CRM_Core_Permission::check('edit settlement information');
  }

  /**
   * Get the enterable elements on the form.
   *
   * @return array
   *   Element names keyed by APIv4 field name (eg contribution_extra.gateway_account).
   */
  private static function getEnterableElements(CRM_Core_Form $form): array {
    $elements = [];
    foreach (self::getEnterableElementNames() as $name => $elementName) {
      if ($form->elementExists($elementName)) {
        $elements[$name] = $elementName;
      }
    }
    return $elements;
  }

  /**
   * Get the element names the enterable fields have on a new-contribution form.
   *
   * Core only adds the custom fields that were posted when the form is
   * submitted, so use these (rather than the form's elements) for errors.
   *
   * @return array
   *   Element names keyed by APIv4 field name.
   */
  private static function getEnterableElementNames(): array {
    $elements = [];
    foreach (self::ENTERABLE_FIELDS as $groupName => $fieldNames) {
      foreach (\CRM_Core_BAO_CustomGroup::getGroup(['name' => $groupName])['fields'] as $field) {
        if (in_array($field['name'], $fieldNames, TRUE)) {
          $elements[$groupName . '.' . $field['name']] = "custom_{$field['id']}_-1";
        }
      }
    }
    return $elements;
  }

  /**
   * Make the enterable fields editable, with defaults filled by js.
   */
  protected static function buildFormEnterableFields(CRM_Core_Form $form): void {
    if (!self::isFinanceEntryForm($form)) {
      return;
    }
    $elements = self::getEnterableElements($form);
    foreach ($elements as $elementName) {
      $form->getElement($elementName)->unfreeze();
    }
    if (isset($elements['contribution_extra.gateway_account'])) {
      $elementName = $elements['contribution_extra.gateway_account'];
      $label = $form->getElement($elementName)->getLabel();
      $form->removeElement($elementName);
      $form->add('select', $elementName, $label, ['' => E::ts('- select -')] + array_column(self::getGatewayAccounts(), 'label', 'name'), FALSE, ['class' => 'crm-select2']);
    }
    if ($elements) {
      $resources = \CRM_Core_Resources::singleton();
      $resources->addScript(file_get_contents(__DIR__ . '/js/settlementDefaults.js'));
      $resources->addScript('CRM.$(function() { CRM.wmfSettlementDefaults(' . json_encode($elements) . '); });');
    }
  }

  /**
   * Keep the 'MG Stage change rationale' field read-only until the MG Stage is
   * changed, so a rationale is only entered alongside an actual stage change.
   *
   * @param CRM_Core_Form $form
   */
  protected static function buildFormCustomData(CRM_Core_Form $form): void {
    foreach ($form->getTemplateVars('groupTree') ?? [] as $group) {
      if (($group['name'] ?? NULL) !== 'Prospect') {
        continue;
      }
      $elements = [];
      foreach ($group['fields'] as $field) {
        if (in_array($field['name'], ['Stage', 'Stage_Change_Reason'], TRUE)) {
          $elements[$field['name']] = $field['element_name'];
        }
      }
      if (isset($elements['Stage'], $elements['Stage_Change_Reason'])) {
        \CRM_Core_Resources::singleton()->addScript(
          "CRM.$(function($) {
            const rationale = $('#{$elements['Stage_Change_Reason']}');
            rationale.prop('readonly', true);
            $('#{$elements['Stage']}').on('change', function() {
              rationale.prop('readonly', false).val('').trigger('change');
            });
          });"
        );
      }
    }
  }

  protected static function isDoubleOptInForm(CRM_Activity_Form_Activity $form): bool {
    $activityTypeName = \CRM_Core_PseudoConstant::getName(
      'CRM_Activity_BAO_Activity', 'activity_type_id', $form->_activityTypeId
    );
    return ('Double Opt-In' === $activityTypeName);
  }

  protected static function isRecurringUpgradeDeclineForm(CRM_Activity_Form_Activity $form): bool {
    $activityTypeName = \CRM_Core_PseudoConstant::getName(
      'CRM_Activity_BAO_Activity', 'activity_type_id', $form->_activityTypeId
    );
    return ('Recurring Upgrade Decline' === $activityTypeName);
  }

  protected static function isMajorGiftsEngagementForm(CRM_Activity_Form_Activity $form): bool {
    $activityTypeName = \CRM_Core_PseudoConstant::getName(
      'CRM_Activity_BAO_Activity', 'activity_type_id', $form->_activityTypeId
    );
    return ('Major Gifts Engagement' === $activityTypeName);
  }
}
