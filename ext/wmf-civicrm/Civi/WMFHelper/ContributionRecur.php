<?php

namespace Civi\WMFHelper;

use Civi;
use Civi\Api4\Contribution;
use Civi\Api4\ThankYou;
use CRM_Core_Exception;
use CRM_Core_PseudoConstant;
use SmashPig\Core\Context;
use SmashPig\PaymentProviders\PaymentProviderFactory;

class ContributionRecur {

  static $inactiveStatuses = NULL;

  /**
   * The financial type for recurring contributions is 'Recurring Gift' for the first one.
   *
   * @return int
   */
  public static function getFinancialTypeForFirstContribution(): int {
    return \CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'financial_type_id', 'Recurring Gift');
  }

  /**
   * Is this the first contribution against the recurring contribution.
   *
   * ie are there no contributions .. yet
   *
   * @param int $contributionRecurID
   *
   * @return bool
   * @throws \CRM_Core_Exception
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  public static function isFirst(int $contributionRecurID): bool {
    $existing = Contribution::get(FALSE)
      ->addWhere('contribution_recur_id', '=', $contributionRecurID)
      ->addSelect('id')->setLimit(1)->execute()->first()['id'] ?? NULL;
    return !$existing;
  }

  public static function getFinancialType(int $contributionRecurID): int {
    if (self::isFirst($contributionRecurID)) {
      return ContributionRecur::getFinancialTypeForFirstContribution();
    }
    return ContributionRecur::getFinancialTypeForSubsequentContributions();
  }

  /**
   * The financial type for recurring contributions is 'Recurring Gift - Cash' after the first one.
   *
   * @return int
   */
  public static function getFinancialTypeForSubsequentContributions(): int {
    return \CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'financial_type_id', 'Recurring Gift - Cash');
  }

  /**
   * If a recur record is Completed, Cancelled, Failing or Failed,
   * reset it to In Progress and wipe cancel_date, end_date and cancel_reason..
   *
   * @throws \CRM_Core_Exception
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  public static function reactivateIfInactive(array $recur_record, string $contributionDate): void {
    if (in_array($recur_record['contribution_status_id'], self::getInactiveStatusIds())) {
      \Civi::log('wmf')->info("Reactivating contribution_recur with id " . $recur_record['id']);
      // If a donor cancels immediately after a payment is sent, the payment may be imported after
      // the cancel message. The 'cancel_date' where condition ensures we don't uncancel those
      // while cancel_date is null allows for failing recurrings that are not yet cancelled.
      \Civi\Api4\ContributionRecur::update(FALSE)
        ->addWhere('id', '=', $recur_record['id'])
        ->addClause('OR', ['cancel_date', '<', $contributionDate], ['cancel_date', 'IS NULL'])
        ->setValues([
          'cancel_date' => NULL,
          'cancel_reason' => NULL,
          'end_date' => NULL,
          'contribution_status_id:name' => 'In Progress',
        ])->execute();
    }
  }

  protected static function getInactiveStatusIds(): array {
    if (self::$inactiveStatuses === NULL) {
      $statuses = [];
      $statusNames = \CRM_Contribute_BAO_ContributionRecur::getInactiveStatuses();
      $statusNames[] = 'Failing';
      foreach ($statusNames as $status) {
        $statuses[] = CRM_Core_PseudoConstant::getKey(
          'CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $status
        );
      }
      self::$inactiveStatuses = $statuses;
    }
    return self::$inactiveStatuses;
  }

  /**
   * If recur record is upgradable (non-upgradeable recurrings include PayPal and India's UPI)
   * return contribution_recur.id, contact_id, currency, amount, donor_name and next_sched_contribution_date
   *
   * @param int $contact_id
   * @param string $checksum
   *
   * @return array
   * @throws \CRM_Core_Exception
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  public static function getUpgradeable(int $contact_id, string $checksum): array {
    $result = [];
    // check if valid checksum
    if (\CRM_Contact_BAO_Contact_Utils::validChecksum($contact_id, $checksum)) {
      \Civi::log('wmf')->debug("Donor '$contact_id' has valid checksum");
      return self::getUpgradeableWithoutChecksum($contact_id);
    }
    else {
      \Civi::log('wmf')->info("Donor '$contact_id' checksum not valid");
    }
    return $result;
  }

  public static function getUpgradeableWithoutChecksum(int $contact_id) {
    $allContactIds = Contact::duplicateContactIds($contact_id);
    \Civi::log('wmf')->debug("Check if donor " . json_encode($allContactIds) . " upgradable");
    $contribution_recurs = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect(
        'id', 'currency', 'amount', 'next_sched_contribution_date',
        'contact.first_name', 'contact.last_name', 'contact.display_name',
        'contact.preferred_language', 'country.iso_code'
      )
      ->addJoin('Contact AS contact', 'LEFT', ['contact.id', '=', $contact_id])
      ->addJoin('Address AS address', 'LEFT', ['address.contact_id', '=', $contact_id], ['address.is_primary', '=', 1])
      ->addJoin('Country AS country', 'LEFT', ['country.id', '=', 'address.country_id'])
      ->addJoin('PaymentProcessor AS payment_processor', 'LEFT', ['payment_processor.id', '=', 'payment_processor_id'])
      ->addWhere('contact_id', 'IN', $allContactIds)
      ->addWhere('cancel_date', 'IS NULL')
      ->addWhere('next_sched_contribution_date', 'IS NOT NULL')
      // use adyen and gravy first, find dlocal except upi later
      ->addWhere('payment_processor.name', 'IN', ['adyen', 'gravy'])
      ->execute();
    // Also filter out multi recurring e.g. contact 1925710.
    if (count($contribution_recurs) === 1) {
      $recur = $contribution_recurs[0];
      return [
        'id' => $recur['id'],
        'contact_id' => $contact_id,
        'currency' => $recur['currency'],
        'amount' => $recur['amount'],
        // donor_name is deprecated now that we have first_name and last_name.
        // Let's remove donor_name after we update RecurUpgrade.php in the front end.
        'donor_name' => $recur['contact.first_name'] ?? $recur['contact.display_name'],
        'first_name' => $recur['contact.first_name'] ?? $recur['contact.display_name'],
        'last_name' => $recur['contact.last_name'] ?? $recur['contact.display_name'],
        'preferred_language' => $recur['contact.preferred_language'],
        'country' => $recur['country.iso_code'],
        'next_sched_contribution_date' => $recur['next_sched_contribution_date'],
      ];
    }
    \Civi::log('wmf')->info("Donor '$contact_id' has " . count($contribution_recurs) . " valid recurring");
    return [];
  }

  public static function gatewayManagesOwnRecurringSchedule($gateway): bool {
    \CRM_SmashPig_ContextWrapper::createContext('RecurHelper', $gateway);
    $config = Context::get()->getProviderConfiguration();
    $defaultMethod = $config->val('default-method');
    if (!$config->nodeExists("payment-provider/$defaultMethod/class")) {
      return FALSE;
    }
    return is_subclass_of(
      $config->val("payment-provider/$defaultMethod/class"),
      'SmashPig\PaymentProviders\IRecurringPaymentProfileProvider'
    );
  }

  /**
   * @param $op
   * @param $id
   * @param $entity
   *
   * @return bool
   * @throws \CRM_Core_Exception
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  public static function cancelRecurAutoRescue($op, $id, $entity) {
    if ($op === 'edit' && 'Cancelled' === CRM_Core_PseudoConstant::getName('CRM_Contribute_BAO_ContributionRecur',
        'contribution_status_id', $entity->contribution_status_id)) {
      $contributionRecurring = \Civi\Api4\ContributionRecur::get(FALSE)
        ->addSelect('contribution_recur_smashpig.rescue_reference')
        ->addWhere('payment_processor_id:name', '=', 'adyen')
        ->addWhere('contribution_status_id:name', '=', 'Cancelled')
        ->addWhere('id', '=', $id)
        ->execute()
        ->first();
      $rescueReference = $contributionRecurring['contribution_recur_smashpig.rescue_reference'] ?? '';
      // if auto rescue is enabled for recur donations, rescue_reference needs to be used to request adyen to cancel it to avoid further charges
      if (!empty($rescueReference)) {
        try {
          \CRM_SmashPig_ContextWrapper::createContext('cancelRecurContribution', 'adyen');
          $provider = PaymentProviderFactory::getProviderForMethod('cc');
          $response = $provider->cancelAutoRescue($rescueReference);
          $rawResponse = json_encode($response->getRawResponse());
          \Civi::log( 'wmf' )->info(
            "Successfully send cancel auto rescue request for recurring id $id with rescueReference: $rescueReference and received raw response $rawResponse"
          );
          if ( $response->isSuccessful() ) {
            \Civi::log( 'wmf' )->info(
              "Successfully send cancel auto rescue request for recurring id $id with rescueReference: $rescueReference"
            );
            return TRUE;
          }
        } catch (\Exception $e) {
          // suppress error, we log next line if we catch an error or if !$response->isSuccessful()
        }
        // Warn us that something wrong with sending request we need to cancel request again to avoid duplicate charge
        \Civi::log('wmf')->error("Failed to send cancel auto rescue request for recurring id $id with rescueReference: $rescueReference");
      }
    }
    return false;
  }

  public static function getByGatewaySubscriptionId(string $gateway, string $subscrId): ?array {
    $fullTrxnId = "RECURRING $gateway $subscrId";
    return \Civi\Api4\ContributionRecur::get(FALSE)
      ->addClause(
        'OR',
        ['trxn_id', '=', $subscrId],
        ['trxn_id', '=', $fullTrxnId]
      )->execute()->first();
  }

  public static function getByGatewayToken(string $gateway, string $token): ?array {
    return \Civi\Api4\ContributionRecur::get(FALSE)
      ->addWhere('payment_processor_id:name', '=', $gateway)
      ->addWhere('payment_token_id.token', '=', $token)
      ->execute()->first();
  }

  /**
   * Gets the list of donor-selectable cancel reasons for the dropdown on the
   * donor relations cancel form.
   *
   * @return string[]
   */
  public static function getDonorCancelReasons(): array {
    // Any changes to this list must also be made in the Acoustic export code.
    return [
      'Other and Unspecified',
      'Financial Reasons',
      'Duplicate recurring donation',
      'Wikipedia content related complaint',
      'Wikimedia Foundation related complaint',
      'Lack of donation management tools',
      'Matching Gift',
      'Unintended recurring donation',
      'Chapter',
      'Update',
      'Frequency',
    ];
  }

  /**
   * @throws \CRM_Core_Exception
   */
  public static function sendSuccessThankYouMail(array $contributionRecur, int $contributionID, string $email): void {
    $params = self::getParamsForConvertThankYou($contributionRecur, $contributionID);

    $context = [
      'contribution_recur_id' => $contributionRecur['id'],
      'recipient_address' => $email,
    ];
    try {
      $sendResult = Civi\Api4\WorkflowMessage::send(FALSE)
        ->setWorkflow('monthly_convert')
        ->setContactID($contributionRecur['contact_id'])
        ->setActivitySourceRecordID($contributionRecur['id'])
        ->setTemplateParameters($params)
        ->setEmail($email)
        ->execute()->first();
    }
    catch (CRM_Core_Exception $e) {
      Civi::log('wmf')->error(
        'monthly_convert: Monthly convert mail failed for recurring contribution id: {contribution_recur_id} to {recipient_address}: {message}',
        $context + ['message' => $e->getMessage(), 'exception' => $e]
      );
      throw $e;
    }

    if (empty($sendResult['send_successful'])) {
      Civi::log('wmf')->error(
        'monthly_convert: Monthly convert mail failed for recurring contribution id: {contribution_recur_id} to {recipient_address}',
        $context
      );
      throw new CRM_Core_Exception('Monthly convert mail failed for recurring contribution id: ' . $contributionRecur['id']);
    }
    Civi::log('wmf')->info(
      'monthly_convert: Monthly convert sent successfully for recurring contribution id: {contribution_recur_id} to {recipient_address}',
      $context
    );
  }

  public static function getParamsForConvertThankYou(array $contributionRecur, int $contributionID): array {
    // Using the same params sent through in thank_you.module thank_you_for_contribution
    $start_date = $contributionRecur['start_date'];

    // Get the day of the month
    $day_of_month = (new \DateTime($start_date, new \DateTimeZone('UTC')))->format('j');

    $contactID = $contributionRecur['contact_id'];

    return [
      'amount' => $contributionRecur['amount'],
      'contactID' => $contactID,
      'currency' => $contributionRecur['currency'],
      'receiveDate' => $start_date,
      'dayOfMonth' => $day_of_month,
      'isRecurring' => TRUE,
      'transactionID' => "CNTCT-{$contactID}",
      // shown in the body of the text
      'contributionID' => $contributionID,
      'contributionRecurId' => $contributionRecur['id'],
    ];
  }
}
