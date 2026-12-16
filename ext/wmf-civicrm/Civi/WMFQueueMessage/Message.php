<?php

namespace Civi\WMFQueueMessage;

use Civi\API\EntityLookupTrait;
use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\ContributionRecur;
use Civi\Api4\ExchangeRate;
use Civi\Api4\Utils\ReflectionUtils;
use Civi\ExchangeRates\ExchangeRatesException;
use Civi\WMFException\WMFException;
use Civi\WMFHelper\ContributionRecur as RecurHelper;
use CRM_Wmf_ExtensionUtil as E;
use SmashPig\Core\Helpers\CurrencyRoundingHelper;

class Message {

  use EntityLookupTrait;

  /**
   * WMF message with keys relevant to the message.
   *
   * This is an incomplete list of parameters used in the past
   * but it should be message specific.
   *
   * We have started documenting them in the getFields() function which
   * will eventually be used for mapping & validation.
   *
   * @var array{
   *   type: string,
   *   phone: string,
   *   email: string,
   *   country: string,
   *  }
   */
  protected array $message;

  protected array $supportedFields = [];
  protected array $requiredFields = [];
  protected bool $isRestrictToSupportedFields = FALSE;
  protected bool $isLogUnsupportedFields = TRUE;
  protected bool $isLogUnavailableFields = FALSE;

  protected array $availableFields;

  /**
   * Contribution Tracking ID.
   *
   * This contains the ID of the contribution Tracking record if it was looked up
   * or set from external code rather than passed in. We keep the original $message array unchanged but
   * track the value here to avoid duplicate lookups.
   *
   * @var int|null
   */
  protected ?int $contributionTrackingID;

  /**
   * Contribution recur ID.
   *
   * This contains the ID of the contribution Recur record if it was looked up
   * or set from external code rather than passed in. We keep the original $message array unchanged but
   * track the value here to avoid duplicate lookups.
   *
   * False denotes a look-up has determined there is none (so no further look-ups should be done).
   *
   * @var int|null|false
   */
  protected null|int|false $contributionRecurID = NULL;

  /**
   * Constructor.
   */
  public function __construct(array $message) {
    if (!isset(\Civi::$statics[static::class]['supportedFields'])) {
      $this->populateSupportedFieldsFromDocBlock();
    }
    $this->supportedFields = \Civi::$statics[static::class]['supportedFields'];

    foreach (array_keys($message) as $key) {
      if ($this->isLogUnavailableFields && !isset($this->getAvailableFields()[$key])) {
        \Civi::log('wmf')->info(static::class . ' undeclared field ' . $key);
      }
      if (!isset($this->supportedFields[$key])) {
        if ($this->isRestrictToSupportedFields) {
          // Currently ONLY SettleMessage defines supported values
          // We clear out the other values in the hope of forcing tightening
          // of the metadata - probably only realistic with NEW Message
          // types - when we extend to others we probably need to be noisy rather
          // than clearing them out, or perhaps behave differently when running tests.
          // Ideally we would log undeclared fields for the others to see what there is.
          unset($message[$key]);
        }
        else {
          if ($this->isLogUnsupportedFields) {
            // log the key here? That way we can see what is not documented
            // and over time reduce it to nothing.
            \Civi::log('wmf')->info(static::class . ' unsupported field ' . $key);
          }
        }
      }
    }

    $this->message = $message;
    foreach ($this->message as $key => $input) {
      if (is_string($input)) {
        $this->message[$key] = trim($input);
      }
    }
  }

  /**
   * Get the array of fields supported.
   *
   * @return array
   */
  public function getFields(): array {
    $supported = $this->supportedFields;
    $fields = [];
    foreach (array_keys($supported) as $fieldName) {
      $fields[$fieldName] = ['required' => in_array($fieldName, $this->requiredFields)] + $this->getAvailableFields()[$fieldName];
    }
    return $fields;
  }

  /**
   * Get metadata for fields available for use in the MessageSubsystem.
   *
   * This function should provide metadata about all the fields supported
   * by the Message subsystem.
   *
   * Not all Message classes will support all fields, but if they do they should be
   * as described in this function.
   *
   * Note that this is a new/evolving approach. The intent is that this
   * will be the primary source of documentation for ALL the fields supported
   * in our Message Subsystem. We will work to add an array on each message class
   * specifying which of these fields is supported by that class.
   *
   * As of writing the new Settle message is the only one that does this.
   */
  public function getAvailableFields(): array {
    if (isset($this->availableFields)) {
      return $this->availableFields;
    }
    if (!isset(\Civi::$statics[static::class]['availableFields'])) {
      \Civi::$statics[static::class]['availableFields'] = [];
    }
    $this->availableFields = &\Civi::$statics[static::class]['availableFields'];
    $fields = [
      'gateway' => [
        'name' => 'gateway',
        'title' => 'Gateway',
        'description' => 'gateway processor for this payment - eg. adyen, paypal etc',
        'data_type' => 'String',
        'api_field' => 'contribution_extra.gateway',
        'api_entity' => 'Contribution',
        'used_for' => 'All payment messages',
        'notes' => 'We could move from a description to a list of valid options. Might enforce consistency in a good way?',
      ],
      'gateway_txn_id' => [
        'name' => 'gateway_txn_id',
        'description' => 'Gateway Transaction reference',
        'data_type' => 'String',
        'api_field' => 'contribution_extra.gateway_txn_id',
        'api_entity' => 'Contribution',
        'used_for' => 'All payment messages',
      ],
      'gateway_refund_id' => [
        'name' => 'gateway_refund_id',
        'description' => 'Gateway Transaction reference for refund. Note this could be the orchestrator or the backend processor.
          More specific fields are backend_processor_reversal_id and payment_orchestrator_reversal_id',
        'data_type' => 'String',
        'used_for' => 'Audit messages',
      ],
      'gateway_parent_id' => [
        'name' => 'gateway_parent_id',
        'description' => 'Parent Transaction contribution_extra.txn_id',
        'data_type' => 'String',
        'used_for' => 'Refunds ? recurrings ?',
      ],
      'gateway_account' => [
        'name' => 'gateway_account',
        'description' => 'Possibly unused field',
        'title' => 'Gateway Account',
        'data_type' => 'String',
        'api_field' => 'contribution_extra.gateway_account',
        'api_entity' => 'Contribution',
        'used_for' => 'All payment messages',
        'notes' => 'Propose removal - Does not appear to have been used in a meaningful way since 2018 - all values since are "live", "prod", "default", "WikimediaDonations" or "Wikimedia Foundation"',
      ],
      'gateway_status' => [
        'name' => 'gateway_status',
        'description' => 'Raw status, maybe only from Paypal',
        'title' => 'Gateway Status',
        'data_type' => 'String',
        'api_field' => 'contribution_extra.gateway_status_raw',
        'api_entity' => 'Contribution',
        'used_for' => 'PayPal audit messages + ?',
        'notes' => 'PayPal only?',
      ],
      'audit_file_gateway' => [
        'name' => 'audit_file_gateway',
        'title' => 'Audit file Gateway',
        'description' => 'gateway processor for this audit file - could differ from the final gateway',
        'data_type' => 'String',
        'used_for' => 'Audit messages',
        'notes' => 'Differentiates gravy messages from gravy file vs adyen file',
      ],
      'backend_processor' => [
        'name' => 'backend_processor',
        'title' => 'Backend Processor - eg. adyen when main gateway is gravy',
        'data_type' => 'String',
        'used_for' => 'Audit messages',
        'api_field' => 'contribution_extra.backend_processor',
        'api_entity' => 'Contribution',
      ],
      'backend_processor_txn_id' => [
        'name' => 'backend_processor_txn_id',
        'title' => 'Backend Processor - eg. adyen trxn_id when main gateway is gravy',
        'description' => 'For Adyen this should be the auth_id, varies by processor',
        'data_type' => 'String',
        'used_for' => 'Audit messages',
        'api_field' => 'contribution_extra.backend_processor_txn_id',
        'api_entity' => 'Contribution',
      ],
      'backend_processor_parent_id' => [
        'name' => 'backend_processor_parent_id',
        'title' => 'Backend Processor parent ID - eg. adyen parent_trxn_id when main gateway is gravy',
        'data_type' => 'String',
        'used_for' => 'Audit messages',
        'api_entity' => 'Contribution',
      ],
      'backend_processor_refund_id' => [
        'name' => 'backend_processor_refund_id',
        'title' => 'Backend Processor refund ID',
        'description' => 'deprecated in favour of backend_processor_reversal_id',
        'data_type' => 'String',
        'used_for' => 'Audit messages',
        'api_entity' => 'Contribution',
      ],
      'backend_processor_reversal_id' => [
        'name' => 'backend_processor_reversal_id',
        'title' => 'Backend Processor reversal ID',
        'data_type' => 'String',
        'used_for' => 'Audit messages',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_extra.backend_processor_reversal_id',
      ],
      'auth_id' => [
        'name' => 'auth_id',
        'title' => 'Auth ID',
        'description' => 'Auth ID provided by the backend processor',
        'data_type' => 'String',
        'used_for' => 'Audit messages',
        'api_field' => 'contribution_extra.auth_id',
        'api_entity' => 'Contribution',
      ],
      'capture_id' => [
        'name' => 'capture_id',
        'title' => 'Capture ID',
        'description' => 'Capture ID provided by the backend processor',
        'data_type' => 'String',
        'used_for' => 'Audit messages',
        'api_field' => 'contribution_extra.capture_id',
        'api_entity' => 'Contribution',
      ],
      'payment_orchestrator_reconciliation_id' => [
        'name' => 'payment_orchestrator_reconciliation_id',
        'api_field' => 'contribution_extra.payment_orchestrator_reconciliation_id',
        'api_entity' => 'Contribution',
      ],
      'payment_orchestrator_reversal_id' => [
        'name' => 'payment_orchestrator_reversal_id',
        'title' => 'Payment Orchestrator reversal ID',
        'data_type' => 'String',
        'used_for' => 'Audit messages',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_extra.payment_orchestrator_txn_id',
      ],
      'parent_contribution_id' => [
        'name' => 'parent_contribution_id',
        'title' => 'Parent Contribution ID',
        'data_type' => 'Integer',
        'api_field' => 'contribution_extra.parent_contribution_id',
        'api_entity' => 'Contribution',
      ],
      'contribution_id' => [
        'name' => 'contribution_id',
        'title' => 'Contribution ID',
        'data_type' => 'Integer',
        'api_field' => 'id',
        'api_entity' => 'Contribution',
      ],
      'invoice_id' => [
        'title' => E::ts('Invoice ID'),
        'name' => 'invoice_id',
        'data_type' => 'String',
        'api_entity' => 'Contribution',
        'api_field' => 'invoice_id',
        'used_for' => 'All payment messages',
      ],
      'contribution_tracking_id' => [
        'name' => 'contribution_tracking_id',
        'data_type' => 'Integer',
        'api_entity' => 'ContributionTracking',
        'api_field' => 'id',
        'used_for' => 'All payment messages',
      ],
      'currency' => [
        'name' => 'currency',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_extra.original_currency',
        'getter' => 'getOriginalCurrency',
        'description' => E::ts('Original Currency'),
        'data_type' => 'String',
        'used_for' => 'All payment messages',
        'replaced_by' => 'original_currency',
      ],
      'gross' => [
        'name' => 'gross',
        'description' => E::ts('Total amount in original currency'),
        'data_type' => 'Money',
        'used_for' => 'All payment messages',
      ],
      'fee' => [
        'name' => 'fee',
        'description' => E::ts('Fee in the original currency'),
        'data_type' => 'Money',
        'api_entity' => 'Contribution',
        'api_field' => 'fee_amount',
        'used_for' => 'All payment messages',
        'notes' => 'we do not have a place to store original currency fee amount',
      ],
      'original_fee_amount' => [
        'name' => 'original_fee_amount',
        'description' => E::ts('Fee in the original currency'),
        'data_type' => 'Money',
        'used_for' => '*tbd',
        'replacement_for' => 'fee',
      ],
      'original_net_amount' => [
        'name' => 'original_net_amount',
        'title' => 'Original currency net amount (amount paid to us)',
        'description' => E::ts('Amount less the fee in the original currency'),
        'data_type' => 'Money',
        'used_for' => '*tbd',
      ],
      'original_total_amount' => [
        'name' => 'original_total_amount',
        'title' => 'Original currency total amount (amount paid by donor)',
        'description' => E::ts('Total amount in the original currency'),
        'data_type' => 'Money',
        'used_for' => '*tbd',
        'replacement_for' => 'gross',
      ],
      'settled_gross' => [
        'name' => 'settled_gross',
        'description' => E::ts('At least with adyen this maps to net amount (amount paid, less fee) in the settled currency'),
        'replaced_by' => 'settled_net_amount',
      ],
      'settled_total_amount' => [
        'name' => 'settled_total_amount',
        'description' => E::ts('Total amount (including fee) in the Settled currency'),
        'data_type' => 'Money',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_settlement.settled_donation_amount',
        'api_field_reversal' => 'contribution_settlement.settled_reversal_amount',
        'used_for' => 'settle',
        'notes' => '',
        'getter' => 'getSettledAmountRounded',
      ],
      'settled_net_amount' => [
        'name' => 'settled_net_amount',
        'description' => E::ts('Total Amount less any fees in the Settled currency'),
        'data_type' => 'Money',
        'api_entity' => 'Contribution',
        // Not saved directly - Civi re-calculates
        // 'api_field' => 'net_amount',
        'used_for' => 'settle',
        'notes' => '',
      ],
      'settled_fee_amount' => [
        'name' => 'settled_fee_amount',
        'description' => E::ts('Fee in the Settled currency'),
        'data_type' => 'Money',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_settlement.settled_fee_amount',
        'api_field_reversal' => 'contribution_settlement.settled_fee_reversal_amount',
        'used_for' => 'settle',
        'notes' => '',
      ],
      'gross_currency' => [
        'name' => 'gross_currency',
        'data_type' => 'String',
        'description' => 'Currency in which gross was originally provided',
        'used_for' => 'settle',
        'replaced_by' => 'original_currency',
      ],
      'original_currency' => [
        'name' => 'original_currency',
        'data_type' => 'String',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_extra.original_currency',
        'description' => 'Currency in which payment was originally provided.',
        'used_for' => '*tbd',
        'replacement_for' => 'currency',
        'getter' => 'getOriginalCurrency',
      ],
      'settled_currency' => [
        'title' => E::ts('Settled Currency'),
        'name' => 'settled_currency',
        'data_type' => 'String',
        'used_for' => 'settle',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_settlement.settlement_currency',
      ],
      'settled_date' => [
        'name' => 'settled_date',
        'description' => E::ts('Date this settled at the payment processor - this is when their conversion is finalized'),
        'data_type' => 'Datetime',
        'used_for' => 'settle',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_settlement.settlement_date',
      ],
      'exchange_rate' => [
        'name' => 'exchange_rate',
        'data_type' => 'Float',
        'used_for' => 'audit,settle,not saved',
      ],
      'employer' => [
        'name' => 'employer',
        'data_type' => 'String',
        'used_for' => 'Donation',
        'api_entity' => 'Contact',
        'api_field' => 'Communication.Employer_Name',
      ],
      'initial_scheme_transaction_id' => [
        'name' => 'initial_scheme_transaction_id',
        'description' => 'legacy? (was Ingenico) code provided by (e.g) visa that should be passed up to increase chance of success',
        'data_type' => 'String',
        'used_for' => 'Donation',
        'api_entity' => 'ContributionRecur',
        'api_field' => 'contribution_recur_smashpig.initial_scheme_transaction_id',
      ],
      'processor_contact_id' => [
        'name' => 'processor_contact_id',
        'description' => 'Processor-side ID for the donor',
        'data_type' => 'String',
        'used_for' => 'Donation',
        'api_entity' => 'ContributionRecur',
        'api_field' => 'contribution_recur_smashpig.processor_contact_id',
      ],
      'backend_processor_contact_id' => [
        'name' => 'backend_processor_contact_id',
        'description' => 'Backend processor-side ID for the donor',
        'data_type' => 'String',
        'used_for' => 'Donation',
        'api_entity' => 'ContributionRecur',
        'api_field' => 'contribution_recur_smashpig.backend_processor_contact_id',
      ],
      'payment_method' => [
        'name' => 'payment_method',
        'data_type' => 'String',
        'used_for' => '*tbd',
      ],
      'payment_submethod' => [
        'name' => 'payment_submethod',
        'data_type' => 'String',
        'used_for' => '*tbd',
      ],
      'stock_holdings' => [
        'name' => 'stock_holdings',
        'data_type' => 'Array',
        'description' => 'List of [ticker, quantity] - StockGift.save maps these to Stock_Information.Stock Ticker & Stock Quantity',
        'api_entity' => 'Contribution',
        'used_for' => 'Overflow',
      ],
      'type' => [
        'description' => 'refund or chargeback or other to be documented',
        'data_type' => 'String',
        'used_for' => '*tbd',
      ],
      'txn_type' => [
        'name' => 'txn_type',
        'data_type' => 'String',
        'description' => 'Transaction type (e.g. payment, refund, chargeback)',
        'used_for' => '*tbd',
      ],
      'modification_reference' => [
        'name' => 'modification_reference',
        'data_type' => 'String',
        'description' => 'Reference ID for a modification (e.g. refund)',
      ],
      'date' => [
        'name' => 'date',
        'api_field' => 'receive_date',
        'api_entity' => 'Contribution',
        'label' => E::ts('Transaction Date'),
        'data_type' => 'Datetime',
      ],
      'recurring' => [
        'name' => 'recurring',
        'label' => E::ts('Is recurring?'),
        'data_type' => 'Bool',
      ],
      'contribution_recur_id' => [
        'name' => 'contribution_recur_id',
        'label' => E::ts('Contribution Recur ID'),
        'data_type' => 'Int',
        'api_field' => 'id',
        'api_entity' => 'ContributionRecur',
      ],
      'subscr_id' => [
        'name' => 'subscr_id',
        'label' => E::ts('Subscription ID'),
        'data_type' => 'String',
        'api_field' => 'trxn_id',
        'api_entity' => 'ContributionRecur',
      ],
      'recurring_payment_token' => [
        'name' => 'recurring_payment_token',
        'label' => E::ts('Token identifier for recharging a recurring'),
        'data_type' => 'String',
        'api_field' => 'token',
        'api_entity' => 'PaymentToken',
      ],
      'utm_medium' => [
        'name' => 'utm_medium',
        'label' => E::ts('UTM Medium'),
        'data_type' => 'String',
        'api_field' => 'contribution_extra.utm_medium',
        'api_entity' => 'Contribution',
      ],
      'utm_campaign' => [
        'name' => 'utm_campaign',
        'data_type' => 'String',
        'description' => 'UTM Campaign identifier for analytics',
        'used_for' => 'All payment messages',
        'api_field' => 'Gift_Data.Appeal',
        'api_entity' => 'Contribution',
        'getter' => 'getAppeal',
      ],
      'direct_mail_appeal' => [
        'name' => 'direct_mail_appeal',
        'data_type' => 'String',
        'description' => 'Direct mail appeal',
        'used_for' => 'Offline gifts',
        'api_field' => 'Gift_Data.Appeal',
        'api_entity' => 'Contribution',
        'getter' => 'getAppeal',
      ],
      'gift_source' => [
        'name' => 'gift_source',
        'label' => 'Gift Source',
        'api_entity' => 'Contribution',
        'api_field' => 'Gift_Data.Campaign',
        'description' => 'Comes in from chariot, not sure where else',
      ],
      'contact_id' => [
        'name' => 'contact_id',
        'data_type' => 'Int',
        'api_field' => 'contact_id',
        'api_entity' => 'Contact',
      ],
      'language' => [
        'name' => 'language',
        'label' => E::ts('Language'),
        'description' => E::ts('en or en_US or en-US format'),
        'api_entity' => 'Contact',
        'api_field' => 'preferred_language',
      ],
      'phone' => [
        'name' => 'phone',
        'api_field' => 'phone_primary.phone',
        'label' => E::ts('Phone'),
        'api_entity' => 'Contact',
        'data_type' => 'String',
      ],
      'email' => [
        'name' => 'email',
        'api_field' => 'email_primary.email',
        'label' => E::ts('Email'),
        'api_entity' => 'Contact',
        'data_type' => 'String',
      ],
      'state_province' => [
        'name' => 'state_province',
        'data_type' => 'String',
        'api_field' => 'address_primary.state_province_id',
        'api_entity' => 'Contact',
      ],
      'street_address' => [
        'name' => 'street_address',
        'data_type' => 'String',
        'api_field' => 'address_primary.street_address',
        'api_entity' => 'Contact',
      ],
      'supplemental_address_1' => [
        'name' => 'supplemental_address_1',
        'data_type' => 'String',
        'api_field' => 'address_primary.supplemental_address_1',
        'api_entity' => 'Contact',
      ],
      'supplemental_address_2' => [
        'name' => 'supplemental_address_2',
        'data_type' => 'String',
        'api_field' => 'address_primary.supplemental_address_2',
        'api_entity' => 'Contact',
      ],
      'city' => [
        'name' => 'city',
        'data_type' => 'String',
        'api_field' => 'address_primary.city',
        'api_entity' => 'Contact',
      ],
      'postal_code' => [
        'name' => 'postal_code',
        'data_type' => 'String',
        'api_field' => 'address_primary.postal_code',
        'api_entity' => 'Contact',
      ],
      'country' => [
        'name' => 'country',
        'label' => E::ts('Country'),
        'api_field' => 'address_primary.country_id',
        'api_entity' => 'Contact',
        'data_type' => 'String',
      ],
      'comment' => [
        'name' => 'comment',
        'data_type' => 'String',
        'description' => 'Free-form comment submitted with contribution',
      ],
      'create_date' => [
        'name' => 'create_date',
        'data_type' => 'Datetime',
        'description' => 'Date the contribution record was created',
      ],
      'effort_id' => [
        'name' => 'effort_id',
        'data_type' => 'String',
        'description' => 'Effort tracking ID (e.g. fundraising campaign)',
      ],
      'first_name' => [
        'name' => 'first_name',
        'data_type' => 'String',
        'api_field' => 'first_name',
        'api_entity' => 'Contact',
      ],
      'last_name' => [
        'name' => 'last_name',
        'data_type' => 'String',
        'api_field' => 'last_name',
        'api_entity' => 'Contact',
      ],
      'middle_name' => [
        'name' => 'middle_name',
        'data_type' => 'String',
        'api_field' => 'middle_name',
        'api_entity' => 'Contact',
      ],
      'full_name' => [
        'name' => 'full_name',
        'data_type' => 'String',
        'description' => E::ts('Full name to be parsed'),
      ],
      'partner_full_name' => [
        'name' => 'partner_full_name',
        'data_type' => 'String',
        'description' => E::ts('Full name to be parsed'),
        'api_field' => 'Partner.Partner',
        'api_entity' => 'Contact',
      ],
      'prefix' => [
        'name' => 'prefix',
        'data_type' => 'String',
        'api_field' => 'prefix_id:name',
        'api_entity' => 'Contact',
      ],
      'suffix' => [
        'name' => 'suffix',
        'data_type' => 'String',
        'api_field' => 'suffix_id:name',
        'api_entity' => 'Contact',
      ],
      'organization_name' => [
        'name' => 'organization_name',
        'data_type' => 'String',
        'api_field' => 'organization_name',
        'api_entity' => 'Contact',
      ],
      'order_id' => [
        'name' => 'order_id',
        'data_type' => 'String',
        'description' => 'Commerce system order ID if applicable',
      ],
      'net' => [
        'name' => 'net',
        'data_type' => 'Money',
        'description' => 'Net amount after fees in original currency',
      ],
      'payment_date' => [
        'name' => 'payment_date',
        'data_type' => 'Datetime',
        'description' => 'Date payment was received',
      ],
      'payment_instrument_id' => [
        'name' => 'payment_instrument_id',
        'data_type' => 'Int',
        'description' => 'Internal ID for payment instrument type',
      ],
      'payment_instrument' => [
        'name' => 'payment_instrument',
        'data_type' => 'String',
        'description' => 'Human-readable payment instrument name',
      ],
      'check_number' => [
        'name' => 'check_number',
        'data_type' => 'String',
        'description' => 'Check number (checks only...)',
        'api_entity' => 'Contribution',
        'api_field' => 'check_number',
        'used_for' => 'offline gifts',
        'getter' => 'getCheckNumber',
      ],
      'manual_review' => [
        'name' => 'manual_review',
        'data_type' => 'String',
        'description' => 'Has the gift been tagged for manual review? If so we aim to email the offline gifts peeps',
        'used_for' => 'offline gifts',
      ],
      'source_enqueued_time' => [
        'name' => 'source_enqueued_time',
        'data_type' => 'Datetime',
        'description' => 'Timestamp when source record was queued',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_extra.source_enqueued_time',
      ],
      'source_name' => [
        'name' => 'source_name',
        'data_type' => 'String',
        'description' => 'Source Name',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_extra.source_name',
      ],
      'source_host' => [
        'name' => 'source_host',
        'data_type' => 'String',
        'description' => 'Source host',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_extra.source_host',
      ],
      'source_type' => [
        'name' => 'source_type',
        'data_type' => 'String',
        'description' => 'Source type',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_extra.source_type',
      ],
      'source_run_id' => [
        'name' => 'source_run_id',
        'data_type' => 'String',
        'description' => 'Source run ID',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_extra.source_run_id',
      ],
      'source_version' => [
        'name' => 'source_version',
        'data_type' => 'String',
        'description' => 'Source version',
        'api_entity' => 'Contribution',
        'api_field' => 'contribution_extra.source_version',
      ],
      'Gift_Data.Appeal' => [
        'name' => 'Gift_Data.Appeal',
        'data_type' => 'String',
        'description' => 'Appeal code from Gift Data',
      ],
      'start_date' => [
        'name' => 'civicrm_contribution_recur.start_date',
        'data_type' => 'Datetime',
        'description' => 'Start date of recurring contribution',
      ],
      'opt_in' => [
        'name' => 'opt_in',
        'data_type' => 'Boolean',
        'description' => 'Selection on opt in check box (if presented)',
        'api_field' => 'Communication.opt_in',
        'api_entity' => 'Contact',
      ],
      'settlement_batch_reference' => [
        'name' => 'settlement_batch_reference',
        'data_type' => 'String',
        'label' => E::ts('Gateway batch reference'),
        'description' => E::ts('The gateway batch number'),
        'api_field' => 'contribution_settlement.settlement_batch_reference',
        'api_field_reversal' => 'contribution_settlement.settlement_batch_reversal_reference',
        'api_entity' => 'Contribution',
        'used_for' => 'settle',
      ],
      'recipient_id' => [
        'name' => 'recipient_id',
        'data_type' => 'Integer',
        'label' => E::ts('Recipient ID'),
        'description' => E::ts('The Acoustic ID'),
        'api_field' => 'phone_data.recipient_id',
        'api_entity' => 'Phone',
        'used_for' => 'donation',
      ],
      'external_identifier' => [
        'name' => 'external_identifier',
        'data_type' => 'String',
        'label' => E::ts('External identifier'),
        'description' => E::ts('Generally the identifier associated with the account with the gateway'),
        'used_for' => 'donation',
      ],
      'grant_provider' => [
        'name' => 'grant_provider',
        'data_type' => 'String',
        'label' => E::ts('Grant provider'),
        'description' => E::ts('The name provided for PayPal grants donations telling us who sent the organisation. This is then linked with a payment hand-entered from the PayPal grants console.'),
        'used_for' => 'audit message',
      ],
      'banking_institution' => [
        'name' => 'banking_institution',
        'data_type' => 'String',
        'label' => E::ts('Banking Institution'),
        'description' => E::ts('Offline gift provider. This is the provider the donor interacts with and we relate using soft credit'),
        'comment' => 'From the donor POV they likely have a relationship with this institution (e.g Fidelity) and select which charity/charities they want their gift to go to',
        'used_for' => 'audit message, offline gifts',
      ],
      'donor_advised_fund_name' => [
        'name' => 'donor_advised_fund_name',
        'data_type' => 'String',
        'label' => E::ts('Donor Advised Fund Name (DAF)'),
        'description' => E::ts('The name of the fund the donor has set up to give under'),
        'comment' => 'DAFs are US tax-friendly giving constructs managed by (e.g) Fidelity',
        'used_for' => 'audit message, offline gifts',
      ],
      'matching_gift_organization' => [
        'name' => 'matching_gift_organization',
        'data_type' => 'String',
        'label' => E::ts('Matching gift organization'),
        'description' => E::ts('The name of an organization matching the donation'),
        'used_for' => 'audit message, offline gifts',
      ],
      'is_daf' => [
        'name' => 'is_daf',
        'data_type' => 'Boolean',
        'label' => E::ts('Is gift a daf'),
        'description' => E::ts('Should we handle this through our DAF flow?'),
        'used_for' => 'audit message, offline gifts',
      ],
      'is_matching_gift' => [
        'name' => 'is_matching_gift',
        'data_type' => 'Boolean',
        'label' => E::ts('Is gift a matching gift'),
        'description' => E::ts('Should we handle this through our Matching Gift flow?'),
        'used_for' => 'audit message, offline gifts',
      ],
      'note' => [
        'name' => 'note',
        'data_type' => 'String',
        'label' => E::ts('Offline gift note'),
        'used_for' => 'audit message, offline gifts',
      ],
      'original_matching_gift_total_amount' => [
        'name' => 'original_matching_gift_total_amount',
        'data_type' => 'Float',
        'label' => E::ts('Amount given by matching gift entity (e.g. employer) in the original currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'original_matching_gift_fee_amount' => [
        'name' => 'original_matching_gift_fee_amount',
        'data_type' => 'Float',
        'label' => E::ts('Fee Amount given by matching gift entity (e.g. employer) in the original currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'original_matching_gift_net_amount' => [
        'name' => 'original_matching_gift_net_amount',
        'data_type' => 'Float',
        'label' => E::ts('Net Amount given by matching gift entity (e.g. employer) in the original currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'original_individual_gift_total_amount' => [
        'name' => 'original_individual_gift_total_amount',
        'data_type' => 'Float',
        'label' => E::ts('Amount given by the individual expecting to be matched in the original currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'original_individual_gift_net_amount' => [
        'name' => 'original_individual_gift_net_amount',
        'data_type' => 'Float',
        'label' => E::ts('Net Amount given by the individual expecting to be matched in the original currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'original_individual_gift_fee_amount' => [
        'name' => 'original_individual_gift_fee_amount',
        'data_type' => 'Float',
        'label' => E::ts('Fee Amount given by the individual expecting to be matched in the original currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'settled_matching_gift_total_amount' => [
        'name' => 'settled_matching_gift_total_amount',
        'data_type' => 'Float',
        'label' => E::ts('Amount given by matching gift entity (e.g. employer) in the settled currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'settled_matching_gift_fee_amount' => [
        'name' => 'settled_matching_gift_fee_amount',
        'data_type' => 'Float',
        'label' => E::ts('Fee Amount given by matching gift entity (e.g. employer) in the settled currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'settled_matching_gift_net_amount' => [
        'name' => 'settled_matching_gift_net_amount',
        'data_type' => 'Float',
        'label' => E::ts('Net Amount given by matching gift entity (e.g. employer) in the settled currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'settled_individual_gift_total_amount' => [
        'name' => 'settled_individual_gift_total_amount',
        'data_type' => 'Float',
        'label' => E::ts('Amount given by the individual expecting to be matched in the settled currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'settled_individual_gift_net_amount' => [
        'name' => 'settled_individual_gift_net_amount',
        'data_type' => 'Float',
        'label' => E::ts('Net Amount given by the individual expecting to be matched in the settled currency'),
        'used_for' => 'audit message, offline gifts',
      ],
      'settled_individual_gift_fee_amount' => [
        'name' => 'settled_individual_gift_fee_amount',
        'data_type' => 'Float',
        'label' => E::ts('Fee Amount given by the individual expecting to be matched in the settled currency'),
        'used_for' => 'audit message, offline gifts',
      ],
    ];
    $contactFields = Contact::getFields(FALSE)
      ->setLoadOptions(TRUE)
      ->setAction('save')->execute()->indexBy('name');
    $contributionFields = Contribution::getFields(FALSE)
      ->setLoadOptions(TRUE)
      ->setAction('save')->execute()->indexBy('name');
    $contributionRecurFields = ContributionRecur::getFields(FALSE)
      ->setLoadOptions(TRUE)
      ->setAction('save')->execute()->indexBy('name');
    foreach ($fields as $index => $field) {
      if (($field['api_entity'] ?? '') === 'Contact' && isset($contactFields[$field['api_field']])) {
        $field += $contactFields[$field['api_field']];
      }
      if (($field['api_entity'] ?? '') === 'Contribution' && !empty($field['api_field']) && isset($contributionFields[$field['api_field']])) {
        $field += $contributionFields[$field['api_field']];
      }
      if (($field['api_entity'] ?? '') === 'ContributionRecur' && !empty($field['api_field']) && isset($contributionRecurFields[$field['api_field']])) {
        $field += $contributionRecurFields[$field['api_field']];
      }
      $this->availableFields[$index] = $field;
    }
    return $this->availableFields;
  }

  /**
   * Set the contribution tracking ID.
   *
   * This would be used when the calling code has created a missing contribution
   * tracking ID.
   *
   * @param int|null $contributionTrackingID
   * @return void
   */
  public function setContributionTrackingID(?int $contributionTrackingID): void {
    $this->contributionTrackingID = $contributionTrackingID;
  }

  /**
   * @param array $field
   * @return array
   * @throws \CRM_Core_Exception
   */
  private function loadOptionsForField(array $field): array {
    if (!empty($field['option_group_id']) && (empty($field['options']) || !is_array($field['options']))) {
      // temporary handling while I adjust the code to apiv4.
      $entity = $field['custom_group']['extends'] === 'Contribution' ? 'Contribution' : 'Contact';
      $field['options'] = civicrm_api4($entity, 'getfields', [
        'loadOptions' => TRUE,
        'where' => [
          ['custom_field_id', '=', $field['id']],
        ],
        'checkPermissions' => FALSE,
      ])->first()['options'];
    }
    return $field;
  }

  protected function cleanMoney($value): float {
    return (float) str_replace(',', '', $value);
  }

  /**
   * Round the number based on currency.
   *
   * Note this could also be done using code that ships with Civi (BrickMoney)
   * or \Civi::format() functions - we use a thin wrapper so if we ever change
   * we can change it here only.
   *
   * @param float $amount
   * @param string $currency
   *
   * @return string
   */
  protected function round(float $amount, string $currency): string {
    return CurrencyRoundingHelper::round($amount, $currency);
  }

  public function getContactID(): ?int {
    if ($this->isDefined('Contact')) {
      return $this->lookup('Contact', 'id');
    }
    $contactID = $this->message['contact_id'] ?? NULL;
    if (!is_numeric($contactID) || !$contactID) {
      return NULL;
    }
    $contactID = (int) $contactID;
    if (!empty($this->message['contact_hash'])) {
      $contact = Contact::get(FALSE)
        ->addWhere('id', '=', $contactID)
        ->addWhere('hash', '=', $this->message['contact_hash'])
        ->addWhere('is_deleted', '=', FALSE)
        ->addSelect('email_primary.email')
        ->execute()->first();
      if ($contact) {
        // Store the values in case we want to look them up.
        $this->define('Contact', 'Contact', $contact);
        return $contactID;
      }
      return NULL;
    }
    if ($contactID && !empty($this->message['checksum'])) {
      if (!\CRM_Contact_BAO_Contact_Utils::validChecksum($contactID, $this->message['checksum'])) {
        return NULL;
      }
    }
    return $contactID;
  }

  public function filterNull($array): array {
    foreach ($array as $key => $value) {
      if ($value === NULL) {
        unset($array[$key]);
      }
    }
    return $array;
  }

  /**
   * Get the recurring contribution ID if it already exists.
   *
   * @return int|null
   */
  public function getContributionRecurID(): ?int {
    if (isset($this->contributionRecurID)) {
      return $this->contributionRecurID ?: NULL;
    }
    $this->contributionRecurID = !empty($this->message['contribution_recur_id']) ? (int) $this->message['contribution_recur_id'] : FALSE;

    $recurRecord = NULL;
    if (!$this->contributionRecurID && (!empty($this->message['subscr_id']) || (!empty($this->message['recurring_payment_token']) && !empty($this->message['trxn_id'])))) {
      $recurRecord = RecurHelper::getByGatewaySubscriptionId($this->getGateway(), $this->message['subscr_id'] ?? $this->message['trxn_id']);
    }
    // If the message is a subscr_cancel, look up the ID by the token. We have a test that locks in us NOT re-using the
    // recurring here - but that is problematic if we actually have a trxn_id that matches an existing recurring - which means we
    // SHOULD match - above not permits a recurring contribution look up by trxn_id to guard agains that.
    if (
      !$this->contributionRecurID &&
      !$recurRecord &&
      !empty($this->message['recurring_payment_token']) &&
      ($this->message['txn_type'] ?? '') === 'subscr_cancel'
    ) {
      $recurRecord = RecurHelper::getByGatewayToken(
        $this->getGateway(),
        $this->message['recurring_payment_token']
      );
    }
    if ($recurRecord) {
      // Since we have loaded this we should register it so we can lazy access it.
      $this->define('ContributionRecur', 'ContributionRecur', $recurRecord);
      $this->contributionRecurID = $recurRecord['id'];
    }
    return $this->contributionRecurID ?: NULL;
  }

  /**
   * Get the subscriber ID.
   *
   * @return string|null
   */
  public function getSubscriptionID(): ?string {
    return trim($this->message['subscr_id'] ?? '');
  }

  /**
   * @param string $value
   *   The value to fetch, in api v4 format (e.g supports contribution_status_id:name).
   *
   * @return mixed|null
   * @noinspection PhpDocMissingThrowsInspection
   * @noinspection PhpUnhandledExceptionInspection
   */
  public function getExistingContributionRecurValue(string $value) {
    if (!$this->getContributionRecurID()) {
      return NULL;
    }
    if (!$this->isDefined('ContributionRecur')) {
      $this->define('ContributionRecur', 'ContributionRecur', ['id' => $this->getContributionRecurID()]);
    }
    return $this->lookup('ContributionRecur', $value);
  }

  /**
   * Convert currency.
   *
   * This is a thin wrapper around our external function.
   *
   * @param string $currency
   * @param float $amount
   * @param int|null $timestamp
   *
   * @return float
   * @throws \Civi\ExchangeRates\ExchangeRatesException
   */
  protected function currencyConvert(string $currency, float $amount, ?int $timestamp = NULL): float {
    return (float) ExchangeRate::convert(FALSE)
      ->setFromCurrency($currency)
      ->setFromAmount($amount)
      ->setTimestamp('@' . ($timestamp ?: $this->getTimestamp()))
      ->execute()
      ->first()['amount'];
  }

  /**
   * Get the rate to convert the currency using.
   *
   * @throws \Civi\WMFException\WMFException
   */
  public function getConversionRate(): float {
    if (!$this->isExchangeRateConversionRequired()) {
      return 1;
    }
    try {
      return $this->currencyConvert($this->getOriginalCurrency(), 1, $this->getTimestamp()) / $this->currencyConvert($this->getReportingCurrency(), 1, $this->getTimestamp());
    }
    catch (ExchangeRatesException $e) {
      throw new WMFException(WMFException::INVALID_MESSAGE, "UNKNOWN_CURRENCY: '{$this->getOriginalCurrency()}': " . $e->getMessage());
    }
  }

  /**
   * Are we dealing with a message that had a currency other than our settlement currency.
   */
  public function isExchangeRateConversionRequired(): bool {
    return $this->getOriginalCurrency() !== $this->getReportingCurrency();
  }

  public function getReportingCurrency() {
    return 'USD';
  }

  /**
   * Get the time stamp for the message.
   *
   * @return int
   */
  public function getTimestamp(): int {
    $date = $this->message['date'] ?? NULL;
    if (is_numeric($date)) {
      return $date;
    }
    if (!$date) {
      // Fall back to now.
      return time();
    }
    try {
      // Convert strings to Unix timestamps.
      return $this->parseDateString($date);
    }
    catch (\Exception $e) {
      \Civi::log('wmf')->debug('wmf_civicrm: Could not parse date: {date} from {id}', [
        'date' => $this->message['date'],
        'id' => $this->message['contribution_tracking_id'],
      ]);
      // Fall back to now.
      return time();
    }
  }

  public function getDate(): string {
    return date('Y-m-d H:i:s', $this->getTimestamp());
  }

  /**
   * Run strtotime in UTC
   *
   * @param string $date Random date format you hope is parseable by PHP, and is
   * in UTC.
   *
   * @return int Seconds since Unix epoch
   * @throws \DateMalformedStringException
   */
  protected function parseDateString(string $date): int {
    // Funky hack to trim decimal timestamp.  More normalizations may follow.
    $text = preg_replace('/^(@\d+)\.\d+$/', '$1', $date);
    return (new \DateTime($text, new \DateTimeZone('UTC')))->getTimestamp();
  }

  public function isAmazon(): bool {
    return $this->isGateway('amazon');
  }

  public function isPaypal(): bool {
    return $this->isGateway('paypal') || $this->isGateway('paypal_ec');
  }

  public function isDlocal(): bool {
    return $this->isGateway('dlocal');
  }

  public function isGravyPaypal(): bool {
    return $this->isGateway('gravy') && $this->message['payment_method'] === 'paypal';
  }

  public function isGravyTrustly(): bool {
    return $this->message['gateway'] === 'gravy' && $this->getBackendProcessor() === 'trustly';
  }

  public function isBraintreeVenmo(): bool {
    return $this->isGateway('braintree') || $this->message['payment_method'] === 'venmo';
  }

  /**
   * Is this a recurring payment which the provider has been able to 'rescue'.
   *
   * Adyen is able to get the donor's failing recurring back on track in some
   * cases - these manifest as an auto-rescue.
   *
   * @return bool
   */
  public function isAutoRescue(): bool {
    return isset($this->message['is_successful_autorescue']) && $this->message['is_successful_autorescue'];
  }

  public function isSmsOptIn(): bool {
    return isset($this->message['sms_opt_in']) && $this->message['sms_opt_in'];
  }

  public function isGateway(string $gateway): bool {
    return $this->getGateway() === $gateway;
  }

  public function getGateway(): string {
    return trim($this->message['gateway']);
  }

  /**
   * Get the contribution tracking ID if it already exists.
   *
   * @return int|null
   */
  public function getContributionTrackingID(): ?int {
    if (isset($this->contributionTrackingID)) {
      return $this->contributionTrackingID;
    }
    return !empty($this->message['contribution_tracking_id']) ? (int) $this->message['contribution_tracking_id'] : NULL;
  }

  /**
   * Get the custom fields that belong on the ContributionRecur, in apiv4 style.
   *
   * @return array
   * @throws \CRM_Core_Exception
   */
  public function getContributionRecurCustomFields(): array {
    $recurCustomFields = (array) ContributionRecur::getFields(FALSE)
      ->addWhere('custom_field_id', 'IS NOT EMPTY')
      ->addSelect('name')
      ->execute()->indexBy('name');
    return array_intersect_key($this->getCustomFields(), $recurCustomFields);
  }

  /**
   * Get any keyed custom fields, transforming them to apiv4 style values.
   *
   * @return array
   * @throws \CRM_Core_Exception
   */
  public function getCustomFields(): array {
    $customFields = array_filter(['Gift_Data.Channel' => $this->getChannel()]);
    foreach ($this->message as $fieldName => $value) {
      if (str_contains($fieldName, '.')) {
        // It is already mapped to a v4 style custom field.
        // e.g in a double normalize situation.
        continue;
      }
      $field = $this->getCustomFieldMetadataByFieldName($fieldName);
      if (!empty($field['getter'])) {
        // Let's handle ones with getters explicitly at the top level...
        continue;
      }
      if ($field && !isset($this->message[$field['api_field']])) {
        if (in_array($field['data_type'], ['Date', 'Datetime']) && is_integer($value)) {
          $value = '@' . $value;
        }
        if (empty($field['options'])) {
          $customFields[$field['api_field']] = $value;
        }
        else {
          if ($value === '' || $value === NULL || !empty($field['options'][$value])) {
            $customFields[$field['api_field']] = $value;
          }
          elseif (in_array($value, $field['options'])) {
            $customFields[$field['api_field']] = array_search($value, $field['options']);
          }
          else {
            $found = FALSE;
            // Do a slower case-insensitve search before barfing
            foreach ($field['options'] as $optionValue) {
              if (mb_strtolower($optionValue) === mb_strtolower($value)) {
                $found = TRUE;
                $customFields[$field['api_field']] = $optionValue;
                break;
              }
            }
            if (!$found) {
              // @todo - maybe move to validate? Might be easier once separation from import has been done.
              $value = \CRM_Utils_Type::escape($value, 'String');
              if ($field['name'] === 'gateway_account') {
                $customFields[$field['api_field']] = $value;
                \Civi::log('wmf')->warning('invalid gateway account ' . $value);
                continue;
              }
              throw new WMFException(
                WMFException::INVALID_MESSAGE,
                "Invalid value ($value) submitted for custom field {$field['id']}:"
                . "{$field['custom_group']['title']} {$field['label']} - {$field['custom_group']['name']}.{$field['name']}"
              );
            }
          }
        }
      }
    }
    return $customFields;
  }

  public function getChannel(): string {
    if (!empty($this->message['Gift_Data.Channel'])) {
      return (string) $this->message['Gift_Data.Channel'];
    }
    if (!empty($this->message['channel'])) {
      return $this->message['channel'];
    }
    if ($this->isSubsequentRecurring()) {
      // The first recurring goes to the solicted channel. After that to Recurring Gift.
      return 'Recurring Gift';
    }
    $utmSource = $this->message['utm_source'] ?? '';
    $utmMedium = strtolower($this->message['utm_medium'] ?? '');

    if (!empty($this->message['recipient_id']) || $utmMedium === 'sms') {
      return 'SMS';
    }

    if ($utmMedium === 'mail' || str_contains($utmSource, 'DMURL')) {
      return 'Direct Mail';
    }

    if ($utmMedium === 'sitenotice'
      // Endowment gifts put endowment in the medium...
      || ($this->isEndowmentGift() && str_starts_with($utmSource, 'B'))
    ) {
      if (str_contains($utmSource, '_dsk_')) {
        return 'Desktop Banner';
      }
      if (str_contains($utmSource, '_m_')
        || str_contains($utmSource, '_mob_')
      ) {
        return 'Mobile Banner';
      }
      return 'Other Banner';
    }
    // Once the endowment banner check is done let's be case insensitive.
    $utmSource = strtolower($utmSource);
    if ($utmMedium === 'sidebar') {
      return 'Sidebar';
    }

    if (str_starts_with($utmSource, 'sp')
      || str_starts_with($utmSource, 'civi_mail')
      || $utmMedium === 'email') {
      return 'Email';
    }
    if ($utmMedium === 'portal') {
      if (($this->message['utm_campaign'] ?? '') === 'portalBanner') {
        return 'Portal Banner';
      }
      return 'Other Portal';
    }
    if ($utmMedium === 'wikimediaportal') {
      return 'Wikimedia Portal';
    }

    if (in_array($utmMedium, ['wikipediaapp', 'wikipediaappfeed'])) {
      return 'Wikipedia App';
    }

    if (in_array($utmMedium, ['google', 'facebook', 'instagram', 'tiktok', 'threads', 'reddit', 'twitter', 'socialmedia'])) {
      return 'Social Media';
    }

    return 'Other Online';
  }

  /**
   * Is the donation an endowment gift.
   *
   * @return bool
   */
  public function isEndowmentGift(): bool {
    return isset($this->message['utm_medium']) && $this->message['utm_medium'] === 'endowment';
  }

  /**
   * Is it recurring - we would be using the child class if it is.
   *
   * @return bool
   */
  public function isRecurring(): bool {
    return FALSE;
  }

  public function isSubsequentRecurring(): bool {
    return (bool) $this->getContributionRecurID();
  }

  public function getPhoneFields() : array {
    $phoneFields = [];
    if (!empty($this->message['phone'])) {
      $phoneFields['phone_primary.phone'] = $this->message['phone'];
      $phoneFields['phone_primary.phone_type_id:name'] = 'Phone';
      if ($this->isBraintreeVenmo()) {
        $phoneFields['phone_primary.phone_data.phone_source'] = 'Venmo';
      }
      if ($this->isPaypal()) {
        $phoneFields['phone_primary.phone_data.phone_source'] = 'Paypal';
      }

      if ($this->isSmsOptIn()) {
        $phoneFields['phone_primary.phone_data.phone_source'] = 'Payments Form';
        // Matching what acoustic consents look like
        $phoneFields['phone_primary.location_type_id:name'] = 'sms_mobile';
        $phoneFields['phone_primary.phone'] = \Civi\WMFHelper\Phone::splitUsNumber($this->message['phone'])['phone_number'];
      }
    }
    // The recipient ID is a value sent from Acoustic which can be used to look
    // up the actual phone number.
    $recipient_id = $this->message['recipient_id'] ?? NULL;
    if (!empty($recipient_id)) {
      // Depending on how the message originates from acoustic it can be numeric or base64 encoded
      if (!is_numeric($recipient_id)) {
        // There is a random? S0 at the end, remove it (it might not always be S0) T381931
        $recipient_id = substr($recipient_id, 0, -2);
        $recipient_id = base64_decode($recipient_id,'true');
        if (!$recipient_id) {
          throw new WMFException(
            WMFException::INVALID_MESSAGE,
            "Invalid value ($this->message['recipient_id']) for recipient_id"
          );
        }
      }

      $phoneFields['phone_primary.phone_data.recipient_id'] = $recipient_id;
      $phoneFields['phone_primary.phone_data.phone_source'] = 'Acoustic';
      $phoneFields['phone_primary.phone_type_id:name'] = 'Mobile';
      $phoneFields['phone_primary.location_type_id:name'] = 'sms_mobile';
      // Use a dummy value for the mandatory phone field.
      $phoneFields['phone_primary.phone'] = $phoneFields['phone_primary.phone'] ?? \CRM_Omnimail_Omnicontact::DUMMY_PHONE;
    }
    if (!empty($phoneFields)) {
      $phoneFields['phone_primary.phone_data.phone_update_date'] = 'now';
    }
    return $phoneFields;
  }

  /**
   * @throws \CRM_Core_Exception
   */
  public function getCustomFieldMetadataByFieldName(string $name): ?array {
    $declaredField = $this->getFields()[$name] ?? [];
    if (isset($declaredField['api_entity'])) {
      // Ideally this function would end after this if....
      return empty($declaredField['custom_field_id']) ? NULL : $declaredField;
    }
    $fieldsToMap = [
      'gift_source' => 'Gift_Data.Campaign',
      'restrictions' => 'Gift_Data.Fund',
      'gateway_status' => 'contribution_extra.gateway_status_raw',
      'do_not_solicit' => 'Communication.do_not_solicit',
      'opt_in' => 'Communication.opt_in',
    ];
    $mappedName = !empty($fieldsToMap[$name]) ? $fieldsToMap[$name] : $name;
    $parts = explode('.', $mappedName);
    if (count($parts) == 1) {
      $fieldID = \CRM_Core_BAO_CustomField::getCustomFieldID($parts[0]);
    }
    else {
      $fieldID = \CRM_Core_BAO_CustomField::getCustomFieldID($parts[1], $parts[0]);
    }
    if (!$fieldID) {
      return NULL;
    }
    $field = $this->getCustomFieldMetadata($fieldID);
    $field['api_field'] = $field ? $field['custom_group']['name'] . '.' . $field['name'] : NULL;
    if (!in_array($field['custom_group']['extends'], ['Contribution', 'ContributionRecur', 'Contact', 'Individual', 'Organization', 'Household'], TRUE)) {
      return NULL;
    }
    // Only pass through Contribution fields on the allow-list.
    // This filtering may or may not be a good idea but historically the
    // code has been permission on contact field pass-through &
    // restrictive on contribution fields.
    if ($field['custom_group']['extends'] === 'Contribution' && !in_array($field['name'], [
      'no_thank_you',
      'Donor_Specified',
      'Fund',
      'gateway_status_raw',
    ])) {
      \Civi::log('wmf')->info(static::class . ' undeclared field - please fix this ' . $field['name']);
      return NULL;
    }
    $this->availableFields[$name] = $this->loadOptionsForField($field);
    return $this->availableFields[$name];
  }

  public function getCustomFieldMetadata(int $id): array {
    return \CRM_Core_BAO_CustomField::getField($id);
  }

  /**
   * Clean up a string by
   *  - trimming preceding & ending whitespace
   *  - removing any in-string double whitespace
   *
   * @param string $string
   * @param int $length
   *
   * @return string
   */
  protected function cleanString(string $string, int $length): string {
    $replacements = [
      // Hex for &nbsp;
      '/\xC2\xA0/' => ' ',
      '/&nbsp;/' => ' ',
      // Replace multiple ideographic space with just one.
      '/(\xE3\x80\x80){2}/' => html_entity_decode("&#x3000;"),
      // Trim ideographic space (this could be done in trim further down but seems a bit fiddly)
      '/^(\xE3\x80\x80)/' => ' ',
      '/(\xE3\x80\x80)$/' => ' ',
      // Replace multiple space with just one.
      '/\s\s+/' => ' ',
      // And html ampersands with normal ones.
      '/&amp;/' => '&',
      '/&Amp;/' => '&',
    ];
    return mb_substr(trim(preg_replace(array_keys($replacements), $replacements, $string)), 0, $length);
  }

  public function getExternalIdentifierFields(): array {
    if (!$this->getGateway() || empty($this->message['external_identifier'])) {
      return [];
    }
    if ($this->isBraintreeVenmo()) {
      // Add @ to username if not starts with it to normalize the format
      if (!str_starts_with($this->message['external_identifier'], '@')) {
        $this->message['external_identifier'] = '@' . $this->message['external_identifier'];
      }
      return ['External_Identifiers.venmo_user_name' => $this->cleanString($this->message['external_identifier'], 64)];
    }
    // both paypal ec and gravy paypal return external identifier as paypal payer id
    if ($this->isPaypal() || $this->isGravyPaypal()) {
      return ['External_Identifiers.paypal_payer_id' => $this->cleanString($this->message['external_identifier'], 64)];
    }
    if (\CRM_Core_BAO_CustomField::getCustomFieldID($this->getGateway() . '_id')) {
      return ['External_Identifiers.' . $this->getGateway() . '_id' => $this->cleanString($this->message['external_identifier'], 64)];
    }
    return [];
  }

  public function getBackendProcessor(): ?string {
    return $this->message['backend_processor'] ?? NULL;
  }

  public function getBackendProcessorTxnID(): ?string {
    return $this->message['backend_processor_txn_id'] ?? NULL;
  }

  /**
   * @return void
   * @throws \ReflectionException
   */
  protected function populateSupportedFieldsFromDocBlock(): void {
    \Civi::$statics[static::class]['supportedFields'] = [];
    $messageProperty = ReflectionUtils::getCodeDocs((new \ReflectionProperty($this, 'message')), 'Property');
    if (isset($messageProperty['shape'])) {
      \Civi::$statics[static::class]['supportedFields'] = $messageProperty['shape'];
    }
  }

  protected function getBackendProcessorParentTxnID(): ?string {
    return $this->message['backend_processor_parent_id'] ?? NULL;
  }

  /**
   * Get the currency remitted by the donor.
   *
   * @return string
   */
  public function getOriginalCurrency(): ?string {
    return $this->message['original_currency'] ?? $this->message['currency'] ?? NULL;
  }

  /**
   * Get the original remitted amount in original currency.
   *
   * @return string
   */
  public function getOriginalAmount(): string {
    if (!empty($this->message['original_total_amount'])) {
      return $this->round($this->message['original_total_amount'], $this->message['original_currency']);
    }
    return !empty($this->message['original_gross']) ? $this->cleanMoney($this->message['original_gross']) : $this->cleanMoney($this->message['gross'] ?? 0);
  }

  /**
   * Get the amount of the donation in the currency it is settled in.
   *
   * @return float
   */
  public function getSettledAmount(): float {
    return $this->message['settled_total_amount'];
  }

  /**
   * Get the amount of the donation in the currency it is settled in.
   *
   * @return float
   */
  public function getReportingAmount(): float {
    if ($this->getSettlementCurrency() === 'USD' && !empty($this->message['settled_total_amount'])) {
      // If we already know the settled total amount (from the auditor) and it is already USD then return it.
      // It will already be a float in that case.
      return $this->message['settled_total_amount'];
    }
    if (empty($this->message['gross'])) {
      return 0.0;
    }
    return $this->cleanMoney($this->message['gross']) * $this->getConversionRate();
  }

  public function getSettledAmountRounded(): string {
    return $this->round($this->getSettledAmount(), $this->getSettlementCurrency());
  }

  /**
   * Get the currency the donation is settled into at the gateway.
   */
  public function getSettlementCurrency(): string {
    return $this->message['settled_currency'] ?? $this->message['gross_currency'] ?? 'USD';
  }

  public function getReportingAmountRounded(): string {
    return $this->round($this->getReportingAmount(), $this->getReportingCurrency());
  }

  /**
   * Get the fee amount charged by the processing gateway, when available
   */
  public function getSettledFeeAmount(): float {
    if (array_key_exists('fee', $this->message) && is_numeric($this->message['fee'])) {
      return $this->cleanMoney($this->message['fee']) * $this->getConversionRate();
    }
    if (array_key_exists('net', $this->message) && is_numeric($this->message['net'])) {
      return $this->getSettledAmount() - $this->getSettledNetAmount();
    }
    return 0.00;
  }

  public function getSettledFeeAmountRounded(): string {
    return $this->round($this->getSettledFeeAmount(), $this->getSettlementCurrency());
  }

  /**
   * Get the fee amount charged by the processing gateway, when available
   */
  public function getReportingFeeAmount(): float {
    if ($this->getSettlementCurrency() === 'USD' && !empty($this->message['settled_fee_amount'])) {
      // If we already know the settled fee (from the auditor) and it is already USD then return it.
      // It will already be a float in that case and it will be negative
      // (settled_total_amount + settled_fee_amount = settled_net_amount).
      return -$this->message['settled_fee_amount'];
    }
    if ($this->getOriginalFeeAmount() !== FALSE) {
      return $this->getOriginalFeeAmount() * $this->getConversionRate();
    }
    if (array_key_exists('net', $this->message) && is_numeric($this->message['net'])) {
      // @todo - this must be unreachable cos it looks a lot like a loop.
      return $this->getReportingAmount() - $this->getReportingFeeAmount();
    }
    return 0.00;
  }


  public function getReportingFeeAmountRounded(): string {
    return $this->round($this->getReportingFeeAmount(), $this->getReportingCurrency());
  }

  /**
   * Get amount less any fee charged by the processor.
   */
  public function getReportingNetAmount(): float {
    if ($this->getSettlementCurrency() === 'USD' && !empty($this->message['settled_net_amount'])) {
      // If we already know the settled fee (from the auditor) and it is already USD then return it.
      // It will already be a float in that case.
      return $this->message['settled_net_amount'];
    }
    if (array_key_exists('net', $this->message) && is_numeric($this->message['net'])) {
      return $this->cleanMoney($this->message['net']) * $this->getConversionRate();
    }
    if (array_key_exists('fee', $this->message) && is_numeric($this->message['fee'])) {
      return $this->getReportingAmount() - $this->getReportingFeeAmount();
    }
    return $this->getReportingAmount();
  }

  /**
   * Get amount less any fee charged by the processor.
   */
  public function getSettledNetAmount(): float {
    if (array_key_exists('net', $this->message) && is_numeric($this->message['net'])) {
      return $this->cleanMoney($this->message['net']) * $this->getConversionRate();
    }
    if (array_key_exists('fee', $this->message) && is_numeric($this->message['fee'])) {
      return $this->getSettledAmount() - $this->getSettledFeeAmount();
    }
    return $this->getSettledAmount();
  }

  public function getSettledNetAmountRounded(): string {
    return $this->round($this->getSettledNetAmount(), $this->getSettlementCurrency());
  }

  public function getReportingNetAmountRounded(): string {
    return $this->round($this->getReportingNetAmount(), $this->getReportingCurrency());
  }

  public function getSettlementFields(): array {
    $fields = [];
    if ($this->getSettledDate()) {
      foreach ($this->getAvailableFields() as $key => $spec) {
        if ($key === 'settled_date') {
          $fields['contribution_settlement.settlement_date'] = $this->getSettledDate();
        }
        elseif (($spec['used_for'] ?? NULL ) === 'settle' && isset($spec['api_field']) && isset($this->message[$key])) {
          $apiKey = $this->isReversal() ? ($spec['api_field_reversal'] ?? $spec['api_field']) : $spec['api_field'];
          $fields[$apiKey] = $this->message[$key];
        }
      }
    }
    return $fields;
  }

  /**
   * Get the source_* fields (added on queueing by SmashPig SourceFields) keyed by api field.
   */
  public function getSourceFields(): array {
    $fields = [];
    foreach (['source_name', 'source_type', 'source_host', 'source_run_id', 'source_version', 'source_enqueued_time'] as $key) {
      if (!empty($this->message[$key])) {
        $value = $this->message[$key];
        $fields['contribution_extra.' . $key] = ($key === 'source_enqueued_time' && is_int($value)) ? '@' . $value : $value;
      }
    }
    return $fields;
  }

  public function getSettledDate() : ?string {
    return empty($this->message['settled_date']) ? NULL : date('Y-m-d H:i:s T', $this->message['settled_date']);
  }

  /**
   * Is this a donation reversal?
   *
   * @return bool
   */
  public function isReversal(): bool {
    return FALSE;
  }

  /**
   * @return int|float|false
   */
  public function getOriginalFeeAmount(): int|float|false {
    if (array_key_exists('original_fee_amount', $this->message) && is_numeric($this->message['original_fee_amount'])) {
      return $this->cleanMoney($this->message['original_fee_amount']);
    }
    if (array_key_exists('fee', $this->message) && is_numeric($this->message['fee'])) {
      return $this->cleanMoney($this->message['fee']);
    }
    return FALSE;
  }

  /**
   * Get the message description for logging strings.
   *
   * Used for grafana processing timing messages.
   *
   * @return string
   */
  public function getMessageLoggingDescription(): string {
    return 'message';
  }

  public function getCheckNumber(): ?string {
    if (empty($this->message['check_number'])) {
      return NULL;
    }
    return ltrim((string) $this->message['check_number'], '0');
  }

}
