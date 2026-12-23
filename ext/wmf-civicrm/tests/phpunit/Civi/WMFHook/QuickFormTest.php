<?php

namespace Civi\WMFHook;

use Civi\Test;
use Civi\Test\EntityTrait;
use Civi\Test\FormTrait;
use Civi\Test\FormWrapper;
use Civi\Test\HeadlessInterface;
use Civi\WMFEnvironmentTrait;
use PHPUnit\Framework\TestCase;

/**
 * @group headless
 */
class QuickFormTest extends TestCase implements HeadlessInterface {

  use WMFEnvironmentTrait;
  use EntityTrait;
  use FormTrait;

  public function setUpHeadless(): Test\CiviEnvBuilder {
    return Test::headless()->installMe(__DIR__)->apply();
  }

  public function testProcessorLinkIsEscaped(): void {
    $form = new \CRM_Core_Form();
    $form->assign('payments', [['trxn_id' => 'ADYEN x"onmouseover="alert(1)"&<b>']]);
    QuickForm::preProcess('CRM_Contribute_Form_ContributionView', $form);
    $this->assertStringEndsWith(
      '.adyen.com/ca/ca/accounts/showTx.shtml?pspReference=x%22onmouseover%3D%22alert%281%29%22%26%3Cb%3E&amp;txType=Payment"'
      . ' target="_blank">ADYEN x&quot;onmouseover=&quot;alert(1)&quot;&amp;&lt;b&gt;</a>',
      $form->getTemplateVars('payments')[0]['trxn_id']
    );
  }

  /**
   * Settlement details need a batch reference, date, currency & amount.
   */
  public function testSettlementFieldsValidation(): void {
    $this->setFinanceEntryPermissions();
    $elements = $this->getElementNames();
    $this->validateNewContribution(['contribution_settlement.settlement_currency' => 'USD']);
    $this->assertValidationError([$elements['contribution_settlement.settlement_batch_reference'] => 'Enter the settlement batch reference for these settlement details.']);

    $this->validateNewContribution([
      'contribution_settlement.settlement_batch_reference' => 'adyen_1234_USD',
      'contribution_settlement.settlement_currency' => 'XYZ',
      'contribution_settlement.settled_donation_amount' => '50.00',
    ]);
    $this->assertValidationError([
      $elements['contribution_settlement.settlement_date'] => 'This is required when a settlement batch reference is entered.',
      $elements['contribution_settlement.settlement_currency'] => 'Please set a supported currency code.',
    ]);
  }

  /**
   * The gateway account must be a known one.
   */
  public function testExtraFieldsValidation(): void {
    $this->setFinanceEntryPermissions();
    $this->validateNewContribution(['contribution_extra.gateway_account' => 'not_an_account']);
    $this->assertValidationError([$this->getElementNames()['contribution_extra.gateway_account'] => 'Please select a known gateway account.']);
  }

  /**
   * The Standalone permission class ignores ->permissions - without the swap
   * every check fails, the form bounces and civiExit() exits the test run.
   * Without 'access all custom data' no custom fields are added to the form.
   */
  private function setFinanceEntryPermissions(): void {
    \CRM_Core_Config::singleton()->userPermissionClass = new \CRM_Core_Permission_UnitTests();
    \CRM_Core_Config::singleton()->userPermissionClass->permissions = [
      'access CiviCRM',
      'access CiviContribute',
      'access all custom data',
      'edit contributions',
      'edit settlement information',
    ];
  }

  /**
   * @return array
   *   New-entity form element names keyed by APIv4 field name.
   */
  private function getElementNames(): array {
    $elements = [];
    foreach (['contribution_settlement', 'contribution_extra'] as $groupName) {
      foreach (\CRM_Core_BAO_CustomGroup::getGroup(['name' => $groupName])['fields'] as $field) {
        $elements[$groupName . '.' . $field['name']] = "custom_{$field['id']}_-1";
      }
    }
    return $elements;
  }

  /**
   * Validate the contribution form for a new contribution.
   *
   * Saving isn't tested - FormWrapper doesn't fire hook_civicrm_postProcess.
   *
   * @param array $customValues
   *   Custom values keyed by APIv4 field name.
   */
  private function validateNewContribution(array $customValues): void {
    $elements = $this->getElementNames();
    $values = [
      'contact_id' => $this->createIndividual(),
      'financial_type_id' => array_column(\Civi::entity('Contribution')->getOptions('financial_type_id'), 'id', 'name')['Donation'],
      'payment_instrument_id' => array_column(\Civi::entity('Contribution')->getOptions('payment_instrument_id'), 'id', 'name')['Check'],
      'contribution_status_id' => array_column(\Civi::entity('Contribution')->getOptions('contribution_status_id'), 'id', 'name')['Completed'],
      'total_amount' => 50,
      'currency' => 'USD',
      'source' => 'USD 50',
      'receive_date' => '2026-12-01 10:00:00',
    ];
    foreach ($customValues as $name => $value) {
      $values[$elements[$name]] = $value;
    }
    $this->getTestForm('CRM_Contribute_Form_Contribution', $values, ['action' => 'add'])->processForm(FormWrapper::VALIDATED);
  }

}
