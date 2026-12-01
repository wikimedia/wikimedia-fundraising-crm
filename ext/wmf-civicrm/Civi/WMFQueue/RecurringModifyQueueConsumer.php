<?php

namespace Civi\WMFQueue;

use Civi;
use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\ContributionRecur;
use Civi\Api4\RecurUpgradeEmail;
use Civi\Api4\WorkflowMessage;
use Civi\ExchangeRates\ExchangeRatesException;
use Civi\WMFException\WMFException;
use Civi\WMFQueueMessage\RecurringModifyMessage;
use CRM_Utils_Date;
use CRM_Utils_Money;
use SmashPig\PaymentProviders\IDeleteRecurringPaymentTokenProvider;
use SmashPig\PaymentProviders\PaymentProviderFactory;

class RecurringModifyQueueConsumer extends TransactionalQueueConsumer {

  public const RECURRING_UPGRADE_ACCEPT_ACTIVITY_TYPE_NAME = 'Recurring Upgrade';

  public const RECURRING_UPGRADE_DECLINE_ACTIVITY_TYPE_NAME = 'Recurring Upgrade Decline';

  public const RECURRING_DOWNGRADE_ACTIVITY_TYPE_NAME = 'Recurring Downgrade';

  public const RECURRING_PAUSED_ACTIVITY_TYPE_NAME = 'Recurring Paused';

  public const RECURRING_ANNUAL_CONVERSION_ACTIVITY_TYPE_NAME = 'Recurring Annual Conversion';

  public const RECURRING_CANCELLED_ACTIVITY_TYPE_NAME = 'Cancel Recurring Contribution';

  /**
   * @inheritDoc
   *
   * @param array $message
   *
   * @throws \CRM_Core_Exception
   * @throws WMFException|ExchangeRatesException
   */
  public function processMessage(array $message): void {
    $messageObject = new RecurringModifyMessage($message);
    $messageObject->validate();

    if ($messageObject->isDecline()) {
      $this->upgradeRecurDecline($messageObject, $message);
      return;
    }
    if ($messageObject->isUpgrade()) {
      $this->upgradeRecurAmount($messageObject, $message);
      return;
    }
    if ($messageObject->isDowngrade()) {
      $this->downgradeRecurAmount($messageObject, $message);
      return;
    }
    if ($messageObject->isAnnualConversion()) {
      $this->annualConversion($messageObject, $message);
      return;
    }
    if ($messageObject->isPaused()) {
      $this->pauseRecurRecord($messageObject, $message);
      return;
    }
    if ($messageObject->isCancelled()) {
      $this->cancelRecurRecord($messageObject, $message);
      return;
    }
    if ($messageObject->isExternalSubscriptionModification()) {
      $this->importExternalModifiedRecurRecord($messageObject, $message);
      return;
    }
    throw new WMFException(WMFException::INVALID_RECURRING, 'Unknown transaction type');
  }

  /**
   * Decline upgrade recurring
   *
   * Completes the process of upgrading the contribution recur
   * if the donor decline
   *
   * @param RecurringModifyMessage $message
   * @param array $msg
   *
   * @throws \CRM_Core_Exception
   */
  protected function upgradeRecurDecline(RecurringModifyMessage $message, array $msg): void {
    $createCall = Activity::create(FALSE)
      ->addValue('activity_type_id:name', self::RECURRING_UPGRADE_DECLINE_ACTIVITY_TYPE_NAME)
      ->addValue('source_record_id', $message->getContributionRecurID())
      ->addValue('status_id:name', 'Completed')
      ->addValue('subject', "Decline recurring upgrade")
      ->addValue('details', "Decline recurring upgrade")
      ->addValue('source_contact_id', $message->getContactID());
    foreach (['campaign', 'medium', 'source'] as $trackingField) {
      if (!empty($msg[$trackingField])) {
        $createCall->addValue('activity_tracking.activity_' . $trackingField, $msg[$trackingField]);
      }
    }
    $createCall->execute();
  }

  /**
   * Annual conversion recur record
   *
   * Completes the process of converting the recur from monthly to yearly
   *
   * @param RecurringModifyMessage $message
   * @param array $msg
   *
   * @throws \CRM_Core_Exception
   * @throws ExchangeRatesException
   */
  protected function annualConversion(RecurringModifyMessage $message, array $msg): void {
    $amountDetails = [
      'next_sched_contribution_date' => $msg['next_sched_contribution_date'],
      'new_annual_amount' => $msg['amount'],
      'new_annual_amount_in_usd' => $message->getSettledModifiedAmountRounded(),
      'native_currency' => $message->getModifiedCurrency(),
      'native_original_amount' => $message->getOriginalExistingAmountRounded(),
      'usd_original_amount' => $message->getSettledExistingAmountRounded(),
      'is_from_save_flow' => $message->isFromSaveFlow(),
    ];
    $originalAmountAnnually = $amountDetails['native_original_amount'] * 12;
    $usdOriginalAmountAnnually = $amountDetails['usd_original_amount'] * 12;
    if ($originalAmountAnnually === $amountDetails['new_annual_amount']) {
      $amountDetails['keep_same_amount_annually'] = true;
    } else if ($amountDetails['new_annual_amount'] > $originalAmountAnnually) {
      $amountDetails['native_amount_added'] = $amountDetails['new_annual_amount'] - $originalAmountAnnually;
      $amountDetails['usd_amount_added'] = $amountDetails['new_annual_amount_in_usd'] - $usdOriginalAmountAnnually;
    } else {
      $amountDetails['native_amount_removed'] = $originalAmountAnnually - $amountDetails['new_annual_amount'];
      $amountDetails['usd_amount_removed'] = $usdOriginalAmountAnnually - $amountDetails['new_annual_amount_in_usd'];
    }

    $activityParams = [
        'subject' => "Convert to annual recurring with amount " . $message->getModifiedAmountRounded() . ' ' . $message->getModifiedCurrency(),
        'contact_id' => $message->getExistingContributionRecurValue('contact_id'),
        'contribution_recur_id' => $message->getContributionRecurID(),
        'activity_type_id:name' => self::RECURRING_ANNUAL_CONVERSION_ACTIVITY_TYPE_NAME,
      ] + $message->getActivityTracking();

    $values = [
      'next_sched_contribution_date' => $amountDetails['next_sched_contribution_date'],
      'amount' => $amountDetails['new_annual_amount'],
      'frequency_unit' => 'year'
    ];
    $this->updateContributionRecurAndSendEmail(
      $activityParams['contribution_recur_id'], $values, self::RECURRING_ANNUAL_CONVERSION_ACTIVITY_TYPE_NAME
    );

    $this->createRecurringActivity(json_encode($amountDetails), $activityParams);
  }

  /**
   * Pause recur record
   * @param RecurringModifyMessage $message
   * @param array $msg
   *
   * @throws \CRM_Core_Exception
   */

  protected function pauseRecurRecord(RecurringModifyMessage $message, array $msg): void {
    $date = date_create_immutable($message->getNextScheduledDate());
    $new_date = $date->add(date_interval_create_from_date_string($msg['duration']));
    $formatDate = date_format($new_date, 'Y-m-d H:i:s');
    $pauseScheduledParams = [
      'next_sched_contribution_date' => $formatDate,
      'old_date' => $date->format('Y-m-d H:i:s'),
      'duration' => $msg['duration'],
      'is_from_save_flow' => $message->isFromSaveFlow(),
    ];
    $activityParams = [
      'subject' => "Paused recurring till {$formatDate}",
      'contact_id' => $message->getExistingContributionRecurValue('contact_id'),
      'contribution_recur_id' => $message->getContributionRecurID(),
      'activity_type_id:name' => self::RECURRING_PAUSED_ACTIVITY_TYPE_NAME,
    ] + $message->getActivityTracking();

    $values = [
      'next_sched_contribution_date' => $pauseScheduledParams['next_sched_contribution_date']
    ];
    $this->updateContributionRecurAndSendEmail(
      $activityParams['contribution_recur_id'], $values, self::RECURRING_PAUSED_ACTIVITY_TYPE_NAME
    );

    $amountDetails = [
      'frequency_unit' => $message->getExistingContributionRecurValue('frequency_unit:name'),
      'native_currency' => $message->getModifiedCurrency(),
      'native_original_amount' => $message->getOriginalExistingAmountRounded(),
      'usd_original_amount' => $message->getSettledExistingAmountRounded(),
    ];
    $this->createRecurringActivity(json_encode($pauseScheduledParams + $amountDetails), $activityParams);
  }

  /**
   * Cancels a donor's active recurring contribution
   * Currently used on the DonorPortal for donor self service
   *
   * @param RecurringModifyMessage $message
   *
   * @throws \CRM_Core_Exception
   */

  protected function cancelRecurRecord(RecurringModifyMessage $message): void {
    $date = $message->getCancelDate();
    $contributionRecurID = $message->getContributionRecurID();
    $update_params = [
      'id' => $contributionRecurID,
      'cancel_date' => $date,
      'cancel_reason' => $message->getCancelReason() ?? '(auto) User Cancelled via Donor Portal',
      'end_date' => $date,
    ];
    $activityParams = [
      'subject' => "Donor cancelled recurring through the Donor Portal on {$date}",
      'contact_id' => $message->getExistingContributionRecurValue('contact_id'),
      'contribution_recur_id' => $contributionRecurID,
      'activity_type_id:name' => self::RECURRING_CANCELLED_ACTIVITY_TYPE_NAME,
    ] + $message->getActivityTracking();

    // 1. Update CiviCRM state and send cancellation email first.
    $this->updateContributionRecurAndSendEmail(
      $contributionRecurID,
      $update_params + ['contribution_status_id:name' => 'Cancelled'],
      self::RECURRING_CANCELLED_ACTIVITY_TYPE_NAME
    );
    $amountDetails = [
      'frequency_unit' => $message->getExistingContributionRecurValue('frequency_unit:name'),
      'native_currency' => $message->getModifiedCurrency(),
      'native_original_amount' => $message->getOriginalExistingAmountRounded(),
      'usd_original_amount' => $message->getSettledExistingAmountRounded(),
    ];
    $this->createRecurringActivity(json_encode($update_params + $amountDetails), $activityParams);

    // 2. Delete the processor-side token now that CiviCRM state is committed.
    $this->deleteProcessorRecurringPaymentToken($message, $contributionRecurID);
  }

  /**
   * Deletes the processor-side recurring payment token when the recurring contribution is cancelled.
   *
   * @param RecurringModifyMessage $message
   * @param int $contributionRecurID
   *
   * @return void
   */
  private function deleteProcessorRecurringPaymentToken(RecurringModifyMessage $message, int $contributionRecurID): void {
    $gateway = $message->getExistingContributionRecurValue('payment_processor_id:name');
    $paymentToken = $message->getExistingContributionRecurValue('payment_token_id.token');
    $processorContactID = $message->getExistingContributionRecurValue('contribution_recur_smashpig.processor_contact_id');

    if (!$gateway || !$paymentToken) {
      return;
    }

    try {
      // Dynamically resolve the payment method from the previous contribution
      $previousContribution = \CRM_Core_Payment_SmashPigRecurringProcessor::getPreviousContribution(['id' => $contributionRecurID, 'is_test' => FALSE]);
      $paymentMethod = \CRM_Core_Payment_SmashPig::getPaymentMethod($previousContribution);

      if (!$paymentMethod) {
        \Civi::log('wmf')->info('recurring-cancel: no payment method found for recur ID {id}; skipping token deletion.', [
          'id' => $contributionRecurID,
        ]);
        return;
      }

      \CRM_SmashPig_ContextWrapper::createContext('recurring_modify_cancel', $gateway);
      $provider = PaymentProviderFactory::getProviderForMethod($paymentMethod);

      // Gracefully skip gateways (such as Adyen) that do not support token deletion
      if (!$provider instanceof IDeleteRecurringPaymentTokenProvider) {
        return;
      }

      $params = [
        'gateway' => $gateway,
        'payment_method' => $paymentMethod,
        'recurring_payment_token' => $paymentToken,
        'processor_contact_id' => $processorContactID,
        'order_id' => $message->getExistingContributionRecurValue('invoice_id') ?? $message->getExistingContributionRecurValue('trxn_id') ?? $contributionRecurID,
        'email' => $message->getExistingContributionRecurValue('email_primary.email') ?? $message->getExistingContributionRecurValue('contact.email'),
      ];

      if (empty($params['email']) && !empty($message->getExistingContributionRecurValue('contact_id'))) {
        $params['email'] = \Civi\Api4\Email::get(FALSE)
          ->addWhere('contact_id', '=', $message->getExistingContributionRecurValue('contact_id'))
          ->addSelect('email')
          ->setLimit(1)
          ->execute()->first()['email'] ?? NULL;
      }

      $result = $provider->deleteRecurringPaymentToken($params);
      \Civi::log('wmf')->info('recurring-cancel: processor delete for recur {id} via {gateway}/{method} status={status}', [
        'id' => $contributionRecurID,
        'gateway' => $gateway,
        'method' => $paymentMethod,
        'status' => $result ? 'success' : 'failed',
      ]);
    }
    catch (\Throwable $e) {
      \Civi::log('wmf')->warning('recurring-cancel: failed to remove processor token for recur {id}: {message}', [
        'id' => $contributionRecurID,
        'message' => $e->getMessage(),
      ]);
    }
  }

  /**
   */
  protected function getActivityValues(RecurringModifyMessage $message, $msg): array {
    return [
      'amount' => $message->getModifiedAmountRounded(),
      'contact_id' => $message->getExistingContributionRecurValue('contact_id'),
      'contribution_recur_id' => $message->getContributionRecurID(),
    ] + $message->getActivityTracking();
  }

  /**
   * Upgrade Contribution Recur Amount
   *
   * Completes the process of upgrading the contribution recur amount
   * if the donor agrees
   *
   * @param RecurringModifyMessage $message
   * @param array $msg
   *
   * @throws \CRM_Core_Exception
   * @throws ExchangeRatesException
   */
  protected function upgradeRecurAmount(RecurringModifyMessage $message, array $msg): void {
    $increaseAsFloat = floatval($message->getOriginalIncreaseAmountRounded());
    if ($increaseAsFloat === 0.0) {
      Civi::log('wmf')->info('Discarding (probable duplicate) recurring upgrade message with zero amount');
      return;
    }

    ContributionRecur::update(FALSE)
      ->addValue('amount', $message->getModifiedAmountRounded())
      ->addWhere('id', '=', $message->getContributionRecurID())
      ->execute();

    $amountDetails = [
      'frequency_unit' => $message->getExistingContributionRecurValue('frequency_unit:name'),
      'native_currency' => $message->getModifiedCurrency(),
      'native_original_amount' => $message->getOriginalExistingAmountRounded(),
      'usd_original_amount' => $message->getSettledExistingAmountRounded(),
      'native_amount_added' => $message->getOriginalIncreaseAmountRounded(),
      'usd_amount_added' => $message->getSettledIncreaseAmountRounded(),
      'is_from_save_flow' => $message->isFromSaveFlow(),
    ];

    $activityParams = $this->getActivityValues($message, $msg);
    $activityParams['subject'] = 'Added ' . $message->getOriginalIncreaseAmountRounded() . ' ' . $message->getModifiedCurrency();

    if ($increaseAsFloat < 0) {
      $activityParams['subject'] .= ' (Negative value probably indicates a second upgrade form click with a lower amount)';
    }

    $activityParams['activity_type_id:name'] = self::RECURRING_UPGRADE_ACCEPT_ACTIVITY_TYPE_NAME;

    $this->createRecurringActivity(json_encode($amountDetails), $activityParams);

    WorkflowMessage::sendViaQueue(FALSE)
      ->setWorkflow('recurring_upgrade_message')
      ->setContactID($message->getExistingContributionRecurValue('contact_id'))
      ->setActivitySourceRecordID($message->getContributionRecurID())
      ->setTemplateParameters([
        'contributionRecurID' => $message->getContributionRecurID()
      ])->execute();
  }

  /**
   * Downgrade Contribution Recur Amount
   *
   * Completes the process of downgrading the contribution recur amount
   *
   * @param RecurringModifyMessage $message
   * @param array $msg
   *
   * @throws \CRM_Core_Exception
   * @throws ExchangeRatesException
   */
  protected function downgradeRecurAmount(RecurringModifyMessage $message, array $msg): void {
    $amountDetails = [
      'frequency_unit' => $message->getExistingContributionRecurValue('frequency_unit:name'),
      'native_currency' => $message->getModifiedCurrency(),
      'native_original_amount' => $message->getOriginalExistingAmountRounded(),
      'usd_original_amount' => $message->getSettledExistingAmountRounded(),
      'native_amount_removed' => $message->getOriginalDecreaseAmountRounded(),
      'usd_amount_removed' => $message->getSettledDecreaseAmountRounded(),
      'is_from_save_flow' => $message->isFromSaveFlow(),
    ];
    $activityParams = $this->getActivityValues($message, $msg);

    $activityParams['subject'] = "Recurring amount reduced by " . $message->getOriginalDecreaseAmountRounded() . ' ' . $message->getModifiedCurrency();
    $activityParams['activity_type_id:name'] = self::RECURRING_DOWNGRADE_ACTIVITY_TYPE_NAME;
    $this->updateContributionRecurAmountAndRecurringActivity($amountDetails, $activityParams);
  }

  /**
   * @param array $amountDetails
   * @param array $activityParams array containing activity and contribution recur data
   * - contact_id (number): required
   * - contribution_recur_id (number): required
   * - activity_type_id (string): required
   * - amount (string): required
   * - subject (string): required
   *
   * @throws \CRM_Core_Exception
   */
  protected function updateContributionRecurAmountAndRecurringActivity(array $amountDetails, array $activityParams): void {
    $this->updateContributionRecurAndSendEmail(
      $activityParams['contribution_recur_id'],
      ['amount' => $activityParams['amount']],
      $activityParams['activity_type_id:name']
    );
    $this->createRecurringActivity(json_encode($amountDetails), $activityParams);
  }

  protected function createRecurringActivity(string $additionalData, array $activityParams): void {
    $createCall = Activity::create(FALSE)
      ->addValue('activity_type_id:name', $activityParams['activity_type_id:name'])
      ->addValue(
        'source_record_id',
        $activityParams['contribution_recur_id']
      )
      ->addValue('status_id:name', 'Completed')
      ->addValue('subject', $activityParams['subject'])
      ->addValue('details', $additionalData)
      ->addValue('source_contact_id', $activityParams['contact_id']);
    foreach (['campaign', 'medium', 'source', 'is_from_donor_portal'] as $trackingField) {
      if (!empty($activityParams[$trackingField])) {
        $createCall->addValue('activity_tracking.activity_' . $trackingField, $activityParams[$trackingField]);
      }
    }
    $createCall->execute();
  }

  /**
   * Import recur record from external payment orchestrator
   * ex. FundraiseUp
   *
   * @param RecurringModifyMessage $messageObject
   * @param array $msg
   * @return void
   *
   * @throws ExchangeRatesException
   * @throws \CRM_Core_Exception
   */
  private function importExternalModifiedRecurRecord(RecurringModifyMessage $messageObject, array $msg): void {
    $message = $messageObject->normalize();
    $message['id'] = $message['contact_id'];
    // FundraiseUp also sends contact updates in the notification
    Contact::save(FALSE)->addRecord($message)->execute();

    $recur_amount = (float) $messageObject->getExistingContributionRecurValue('amount');
    $recur_currency = $messageObject->getExistingContributionRecurValue('currency');

    //The subscr_modify message could also be a notification of changing amount
    $amount_mismatch = !empty($messageObject->getModifiedAmount()) && ($messageObject->getModifiedAmount() !== $recur_amount);
    if ($amount_mismatch) {
      $amountDetails = [
        'native_currency' => $messageObject->getModifiedCurrency(),
        'native_original_amount' => $recur_amount,
        'usd_original_amount' => $messageObject->getSettledExistingAmountRounded(),
      ];
      $activityParams = $this->getActivityValues($messageObject, $msg);

      if ($msg['amount'] < $recur_amount) {
        $amountDetails['native_amount_removed'] = $messageObject->getOriginalDecreaseAmountRounded();
        $amountDetails['usd_amount_removed'] = $messageObject->getSettledDecreaseAmountRounded();
        $activityParams['subject'] = "Recurring amount reduced by {$messageObject->getOriginalDecreaseAmountRounded()} {$recur_currency}";
        $activityParams['activity_type_id:name'] = self::RECURRING_DOWNGRADE_ACTIVITY_TYPE_NAME;
      }
      else {
        $amountDetails['native_amount_added'] = $messageObject->getOriginalIncreaseAmountRounded();
        $amountDetails['usd_amount_added'] = $messageObject->getSettledIncreaseAmountRounded();
        $activityParams['subject'] = "Recurring amount increased by {$messageObject->getOriginalIncreaseAmountRounded()} {$recur_currency}";
        $activityParams['activity_type_id:name'] = self::RECURRING_UPGRADE_ACCEPT_ACTIVITY_TYPE_NAME;
      }
      $this->updateContributionRecurAmountAndRecurringActivity($amountDetails, $activityParams);
    }
  }

  protected function updateContributionRecurAndSendEmail(int $id, array $fieldValues, string $activityType) {
    $oldContributionRecur = ContributionRecur::get(FALSE)
      ->addSelect('*', 'payment_instrument_id:label', 'contribution_status_id:name', 'financial_type_id:label')
      ->addWhere('id', '=', $id)
      ->execute()->first();
    $newContributionRecur = $oldContributionRecur;
    foreach ($fieldValues as $field => $value) {
      $newContributionRecur[$field] = $value;
    }

    $oldContributionRecur['amount_formatted'] = CRM_Utils_Money::format( $oldContributionRecur['amount'], $oldContributionRecur['currency'], "%c%a %C" );
    $newContributionRecur['amount_formatted'] = CRM_Utils_Money::format( $newContributionRecur['amount'], $newContributionRecur['currency'], "%c%a %C" );
    $newContributionRecur['next_sched_contribution_date_formatted'] = CRM_Utils_Date::customFormat($newContributionRecur['next_sched_contribution_date'], '%B %E%f, %Y');

    ContributionRecur::update(FALSE)
      ->setValues($fieldValues)
      ->addWhere('id', '=', $id)
      ->execute();

    WorkflowMessage::sendViaQueue(FALSE)
      ->setWorkflow('donor_portal_recurring')
      ->setContactID($oldContributionRecur['contact_id'])
      ->setActivitySourceRecordID($id)
      ->setTemplateParameters([
        'newContributionRecur' => $newContributionRecur,
        'oldContributionRecur' => $oldContributionRecur,
        'action' => $activityType,
      ])->execute();
  }

}
