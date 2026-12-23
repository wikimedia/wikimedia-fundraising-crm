<?php

namespace Civi\WMFHook;

use Civi\Afform\Event\AfformPrefillEvent;
use Civi\Afform\Event\AfformSubmitEvent;
use Civi\Afform\Event\AfformValidateEvent;
use Civi\Api4\Contribution;
use Civi\Api4\OptionValue;
use Civi\Core\Service\AutoSubscriber;
use CRM_Wmf_ExtensionUtil as E;

/**
 * The 'Cancel check' afform (afformWmfCancelCheck) for bounced checks.
 *
 * Opened as a popup from the SearchKit task, the contribution tab & the
 * contribution view, with the contribution passed as #?Contribution1=ID.
 */
class CancelCheckForm extends AutoSubscriber {

  public const FORM_NAME = 'afformWmfCancelCheck';

  public static function getSubscribedEvents(): array {
    return [
      'civi.afform.prefill' => 'onPrefill',
      'civi.afform.validate' => 'onValidate',
      'civi.afform.submit' => ['onSubmit', 0],
    ];
  }

  /**
   * Can the current user cancel this contribution with the form?
   */
  public static function isCancellable(int $contributionID): bool {
    if (!\CRM_Core_Permission::check(['edit contributions', 'edit settlement information'])) {
      return FALSE;
    }
    $contribution = Contribution::get(FALSE)
      ->addSelect('payment_instrument_id:name', 'contribution_status_id:name')
      ->addWhere('id', '=', $contributionID)
      ->execute()->first();
    return in_array($contribution['payment_instrument_id:name'] ?? NULL, self::getCheckPaymentInstruments(), TRUE)
      && $contribution['contribution_status_id:name'] === 'Completed';
  }

  /**
   * Payment instruments that take a check number (Check, Non-USD Check, Money Order, DAFpay).
   *
   * @return string[]
   */
  public static function getCheckPaymentInstruments(): array {
    if (!isset(\Civi::$statics[__CLASS__]['check_instruments'])) {
      \Civi::$statics[__CLASS__]['check_instruments'] = OptionValue::get(FALSE)
        ->addSelect('name')
        ->addWhere('option_group_id:name', '=', 'payment_instrument')
        ->addWhere('grouping', 'LIKE', '%check_number%')
        ->execute()->column('name');
    }
    return \Civi::$statics[__CLASS__]['check_instruments'];
  }

  /**
   * Refresh the page/popup a 'Cancel check' link is on once the form saves.
   */
  public static function addRefreshScript(): void {
    if (empty(\Civi::$statics[__CLASS__]['refresh_script'])) {
      \Civi::$statics[__CLASS__]['refresh_script'] = TRUE;
      \CRM_Core_Resources::singleton()->addScript(file_get_contents(__DIR__ . '/js/cancelCheckRefresh.js'));
    }
  }

  public static function getUrl(int $contributionID): string {
    return 'civicrm/wmf/cancel-check#?Contribution1=' . $contributionID;
  }

  /**
   * Add a 'Cancel check' button to the contribution view.
   */
  public static function addViewButton(\CRM_Contribute_Form_ContributionView $form): void {
    $contributionID = $form->getContributionID();
    if (!$contributionID || !self::isCancellable($contributionID)) {
      return;
    }
    $linkButtons = $form->getTemplateVars('linkButtons') ?: [];
    $linkButtons[] = [
      'title' => E::ts('Cancel check'),
      'url' => self::getUrl($contributionID),
      'qs' => '',
      'icon' => 'fa-ban',
      'class' => 'crm-popup wmf-cancel-check',
    ];
    $form->assign('linkButtons', $linkButtons);
    self::addRefreshScript();
  }

  /**
   * Default the cancel date to now & the reversal amount to the negated
   * settled amount (or total if not yet settled), where not already set.
   */
  public function onPrefill(AfformPrefillEvent $event): void {
    if ($event->getAfform()['name'] !== self::FORM_NAME || $event->getEntityName() !== 'Contribution1') {
      return;
    }
    $contributionID = $event->getEntityId();
    if (!$contributionID) {
      return;
    }
    $contribution = Contribution::get(FALSE)
      ->addSelect('total_amount', 'contribution_settlement.settled_donation_amount')
      ->addWhere('id', '=', $contributionID)
      ->execute()->first();
    $settledAmount = $contribution['contribution_settlement.settled_donation_amount'] ?? NULL;
    $defaults = [
      'cancel_date' => date('Y-m-d H:i:s'),
      'contribution_settlement.settled_reversal_amount' => self::negate(is_numeric($settledAmount) ? $settledAmount : ($contribution['total_amount'] ?? NULL)),
    ];
    foreach ($defaults as $field => $value) {
      $current = $event->getValue($field);
      if ($value !== NULL && ($current === NULL || $current === '')) {
        $event->setValue($field, $value, 0);
      }
    }
  }

  /**
   * Only completed (or already cancelled) contributions can be cancelled, and
   * the reversal needs a batch to be journalled to. The payment method isn't
   * checked - the links to the form are only offered for checks.
   */
  public function onValidate(AfformValidateEvent $event): void {
    if ($event->getAfform()['name'] !== self::FORM_NAME) {
      return;
    }
    $fields = $event->getSubmittedValues()['Contribution1'][0]['fields'] ?? [];
    if (empty($fields['contribution_settlement.settlement_batch_reversal_reference'])) {
      $event->addError(E::ts('Enter the settlement batch reference for the reversal.'));
    }
    // The id isn't in the submitted fields until save - it's in the
    // Contribution1 arg (from #?Contribution1=ID) as a scalar or [['id' => ID]].
    $arg = $event->getApiRequest()->getArgs()['Contribution1'] ?? NULL;
    $arg = is_array($arg) ? reset($arg) : $arg;
    $contributionID = is_array($arg) ? ($arg['id'] ?? NULL) : $arg;
    $contribution = $contributionID ? Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('id', '=', $contributionID)
      ->execute()->first() : NULL;
    if (!$contribution) {
      $event->addError(E::ts('Could not find the contribution to cancel.'));
    }
    elseif (!in_array($contribution['contribution_status_id:name'], ['Completed', 'Cancelled'], TRUE)) {
      $event->addError(E::ts('Only completed contributions can be cancelled here.'));
    }
  }

  /**
   * Save the contribution.
   *
   * Afform's generic save skips Contributions, and core's handler
   * (CreateContribution) only creates new ones - so updates are up to us.
   */
  public function onSubmit(AfformSubmitEvent $event): void {
    if ($event->getAfform()['name'] !== self::FORM_NAME || $event->getEntityType() !== 'Contribution') {
      return;
    }
    $api4 = $event->getSecureApi4();
    foreach ($event->getRecords() as $index => $record) {
      $values = ['id' => $event->getEntityId($index) ?? $record['fields']['id'] ?? NULL] + $record['fields'];
      if (empty($values['id'])) {
        continue;
      }
      if (!empty($values['contribution_settlement.settlement_batch_reversal_reference'])) {
        $values['contribution_settlement.settlement_batch_reversal_reference'] = self::getFullBatchReference((int) $values['id'], $values['contribution_settlement.settlement_batch_reversal_reference']);
      }
      $saved = $api4('Contribution', 'save', ['records' => [$values]])->first();
      $event->setSaved($index, $saved, 'update');
    }
  }

  /**
   * Add the gateway account prefix & settlement currency suffix if missing.
   *
   * Batch names follow {gateway_account}_{reference}_{currency} (eg
   * bankcheck_1234_USD) - so a bare bank reference can be entered.
   */
  public static function getFullBatchReference(int $contributionID, string $reference): string {
    $contribution = Contribution::get(FALSE)
      ->addSelect('currency', 'contribution_extra.gateway_account', 'contribution_settlement.settlement_currency')
      ->addWhere('id', '=', $contributionID)
      ->execute()->first();
    $reference = trim($reference);
    $gatewayAccount = $contribution['contribution_extra.gateway_account'] ?? '';
    $currency = ($contribution['contribution_settlement.settlement_currency'] ?? '') ?: ($contribution['currency'] ?? '');
    if ($gatewayAccount && !str_starts_with($reference, $gatewayAccount . '_')) {
      $reference = $gatewayAccount . '_' . $reference;
    }
    if ($currency && !str_ends_with($reference, '_' . $currency)) {
      $reference .= '_' . $currency;
    }
    return $reference;
  }

  private static function negate($amount): ?float {
    return is_numeric($amount) ? -(float) $amount : NULL;
  }

}
