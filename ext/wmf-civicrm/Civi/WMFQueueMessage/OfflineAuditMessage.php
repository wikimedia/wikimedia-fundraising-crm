<?php

namespace Civi\WMFQueueMessage;

use Civi\Api4\Contribution;

class OfflineAuditMessage extends AuditMessage {

  public bool $isLogUnavailableFields = TRUE;

  protected bool $isRestrictToSupportedFields = TRUE;

  /**
   * WMF Audit message incoming from our smashpig audit reconciliation framework.
   *
   * @var array{
   *    gateway: string,
   *    audit_file_gateway: string,
   *    is_daf: boolean,
   *    is_matching_gift: boolean,
   *    banking_institution: string,
   *    matching_gift_organization: string,
   *    donor_advised_fund_name: string,
   *    note: string,
   *    backend_processor: string,
   *    backend_processor_txn_id: string,
   *    backend_processor_parent_id: string,
   *    backend_processor_reversal_id: string,
   *    gateway_txn_id: string,
   *    payment_method: string,
   *    direct_mail_appeal: string,
   *    dafpay_url: string,
   *    check_number: string,
   *    type: string,
   *    manual_review: string,
   *    original_currency: string,
   *    settled_currency: string,
   *    settlement_batch_reference: string,
   *    settled_fee_amount: float,
   *    settled_net_amount: float,
   *    settled_total_amount: float,
   *    settled_matching_gift_total_amount: float,
   *    settled_matching_gift_fee_amount: float,
   *    settled_matching_gift_net_amount: float,
   *    settled_individual_gift_total_amount: float,
   *    settled_individual_gift_fee_amount: float,
   *    settled_individual_gift_net_amount: float,
   *    original_net_amount: float,
   *    original_fee_amount: float,
   *    original_total_amount: float,
   *    original_matching_gift_total_amount: float,
   *    original_matching_gift_fee_amount: float,
   *    original_matching_gift_net_amount: float,
   *    original_individual_gift_total_amount: float,
   *    original_individual_gift_fee_amount: float,
   *    original_individual_gift_net_amount: float,
   *    exchange_rate: float,
   *    settled_date: string,
   *    external_identifier: string,
   *    date: string,
   *    first_name: string,
   *    last_name: string,
   *    full_name: string,
   *    email: string,
   *    prefix: string,
   *    phone: string,
   *    country: string,
   *    postal_code: string,
   *    state_province: string,
   *    city: string,
   *    street_address: string,
   *    supplemental_address_1: string,
   *    partner_full_name: string,
   *    gift_source: string,
   *    gateway_account: string,
   *    stock_holdings: array<array{ticker: string, quantity: ?float}>,
   *    }
   */
  protected array $message;

  public function normalize(): array {
    $message = parent::normalize();
    if ($message['backend_processor'] === 'Digital Mailbox' && empty($message['partner_full_name']) && !empty($message['full_name'])) {
      // Digital mailbox have been putting the names in the wrong places. Let's handle for now
      // and push Chariot to resolve upstream... this might get some wrong but less tha not doing it.
      $fullNameParts = explode(' ', $message['full_name']);
      if (count($fullNameParts) >= 4 && str_contains($message['first_name'] ?? '', ' ') && str_contains($message['last_name'], ' ')) {
        // At this point we assume that one person is in the first name & one in the second
        $message['full_name'] = $message['first_name'];
        $message['partner_full_name'] = $message['last_name'];
        unset($message['first_name'], $message['last_name']);
      }
    }
    $message['check_number'] = $this->getCheckNumber();
    // Calling getAppeal here will ensure it exists... The incoming value is
    // direct_mail_appeal.
    $message['direct_mail_appeal'] = $this->getAppeal();
    $channel = $this->getDafPayUrlChannel();
    if ($channel) {
      $message['channel'] = $channel;
    }
    return $message;
  }

  /**
   * Get the channel from the DAFpay url, matching value, name or label case-insensitively.
   */
  private function getDafPayUrlChannel(): ?string {
    $channel = $this->getDafPayUrlParameter('channel');
    if (!$channel) {
      return NULL;
    }
    $options = Contribution::getFields(FALSE)
      ->setLoadOptions(['id', 'name', 'label'])
      ->addWhere('name', '=', 'Gift_Data.Channel')
      ->execute()->first()['options'] ?? [];
    foreach ($options as $option) {
      foreach ([$option['id'], $option['name'], $option['label']] as $candidate) {
        if (mb_strtolower((string) $candidate) === mb_strtolower($channel)) {
          return (string) $option['id'];
        }
      }
    }
    \Civi::log('wmf')->warning("Invalid channel '$channel' in DAFpay url for {$this->message['gateway_txn_id']} - ignored");
    return NULL;
  }

  /**
   * @return string
   * @throws \CRM_Core_Exception
   */
  public function getAppeal(): string {
    $urlAppeal = $this->getDafPayUrlParameter('wmf_campaign') ?: $this->getDafPayUrlParameter('utm_campaign');
    if (empty($this->message['direct_mail_appeal']) && $urlAppeal) {
      $this->message['direct_mail_appeal'] = $urlAppeal;
    }
    return parent::getAppeal() ?: 'White Mail';
  }

  /**
   * Get a query parameter from the DAFpay url, if any.
   */
  private function getDafPayUrlParameter(string $name): string {
    parse_str((string) parse_url($this->message['dafpay_url'] ?? '', PHP_URL_QUERY), $query);
    return is_string($query[$name] ?? NULL) ? mb_trim($query[$name]) : '';
  }

  /**
   * @return array|null
   * @throws \CRM_Core_Exception
   * @throws \Civi\WMFException\WMFException
   */
  public function getExistingContribution(): ?array {
    if ($this->hasMatchingOrganizationGift()) {
      // Check first that the matching gift exists. If not return NULL - the
      // row needs to be processed.
      $contribution = $this->lookupByMatchingBackendProcessorTrxnId();
      if (!$contribution || !$this->hasIndividualGift()) {
        return $contribution;
      }
      // If there is an organization gift but an individual gift is expected,
      // but not found, then let the parent find the individual gift.

    }
    return parent::getExistingContribution();
  }

  public function hasMatchingOrganizationGift(): bool {
    return $this->hasAmount('original_matching_gift_total_amount');
  }

  public function hasIndividualGift(): bool {
    return $this->hasAmount('original_individual_gift_total_amount');
  }

  private function hasAmount(string $name): bool {
    return !empty($this->message[$name]) && $this->message[$name] !== '0.00';
  }

  /**
   * @return array|null
   * @throws \CRM_Core_Exception
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  private function lookupByMatchingBackendProcessorTrxnId(): ?array {
    $matchingGiftBackendProcessorTrxnId =  $this->getBackendProcessorTxnID() . '_MATCHED';
    return Contribution::get(FALSE)
      ->setSelect($this->getContributionSelectFields())
      ->addWhere('contribution_extra.backend_processor', '=', $this->getBackendProcessor())
      ->addWhere('contribution_extra.backend_processor_txn_id', '=', $matchingGiftBackendProcessorTrxnId)
      ->execute()->first();
  }

}
