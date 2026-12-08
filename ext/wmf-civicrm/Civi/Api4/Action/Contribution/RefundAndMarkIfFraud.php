<?php

namespace Civi\Api4\Action\Contribution;

use Civi\API\Exception\UnauthorizedException;
use Civi\Api4\Activity;
use Civi\Api4\Contribution;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\Api4\PaymentAttempt;
use Civi\Api4\PaymentProcessor;

/**
 * Refunds a transaction and potentially marks it as fraud
 *
 * @method setProcessorName(string $processorName)
 * @method setAmount(float $amount)
 * @method setInvoiceID(string $invoiceID)
 * @method setTransactionID(string $transactionID)
 * @method setContributionID(int $contributionID)
 * @method setIsFraud(bool $isFraud)
 */
class RefundAndMarkIfFraud extends AbstractAction {

  protected $processorName;
  protected $amount;
  protected $invoiceID;
  protected $transactionID;
  protected $contributionID;
  protected $isFraud;

  /**
   * @throws \CRM_Core_Exception
   * @throws UnauthorizedException
   */
  public function _run(Result $result): void {
    $processor = PaymentProcessor::get(FALSE)
      ->addWhere('name', '=', $this->processorName)
      ->addWhere('is_test', '=', FALSE)
      ->execute()->first();
    if (!$processor) {
      throw new \RuntimeException('No processor found for ' . $this->processorName);
    }
    $refundResult = PaymentProcessor::refund(FALSE)
      ->setPaymentProcessorID($processor['id'])
      ->setAmountToRefund($this->amount)
      ->setTransactionID($this->transactionID)
      ->execute();
    if ($refundResult['refund_status'] === 'Completed') {
      $this->markContributionRefunded((array) $refundResult);
      $this->addRefundActivity($refundResult['processor_id']);
      $this->labelAsFraudIfNeeded();
    }
    $result[] = $refundResult;
  }

  /**
   * @return array
   */
  public function getPermissions(): array {
    return ['refund contributions'];
  }

  /**
   * @param array $refundResult
   *   PaymentProcessor.refund result, with the reversal ids per field.
   * @throws \CRM_Core_Exception
   */
  public function markContributionRefunded(array $refundResult): void {
    $updateCall = Contribution::update(FALSE)
      ->addWhere('id', '=', $this->contributionID)
      ->addValue('cancel_date', date('Y-m-d H:i:s'))
      ->addValue('contribution_status_id:name', 'Refunded');
    if ($this->isFraud) {
      $updateCall->addValue('cancel_reason', 'fraud');
    }
    $reversalIDs = [];
    foreach (['backend_processor_reversal_id', 'payment_orchestrator_reversal_id'] as $fieldName) {
      if (!empty($refundResult[$fieldName])) {
        $reversalIDs[$fieldName] = $refundResult[$fieldName];
      }
    }
    if (!$reversalIDs && !empty($refundResult['processor_id'])) {
      // Processor didn't say which id is which - fall back to guessing from the processor.
      $fieldName = $this->processorName === 'gravy' ? 'payment_orchestrator_reversal_id' : 'backend_processor_reversal_id';
      $reversalIDs[$fieldName] = $refundResult['processor_id'];
    }
    foreach ($reversalIDs as $fieldName => $reversalID) {
      $updateCall->addValue("contribution_extra.$fieldName", $reversalID);
    }
    $updateCall->execute();
  }

  protected function addRefundActivity(?string $processorRefundID): void {
    $contribution = Contribution::get(FALSE)
      ->addWhere('id', '=', $this->contributionID)
      ->setSelect(['contact_id', 'invoice_id'])
      ->execute()->first();
    $contactID = $contribution['contact_id'];
    $details = "Contribution with merchant reference {$contribution['invoice_id']} " .
      "and $this->processorName transaction ID $this->transactionID was refunded.";
    if ($processorRefundID) {
      $details .= " The gateway refund ID was $processorRefundID.";
    }
    if ($this->isFraud) {
      $details .= " The transaction was also marked as fraudulent.";
    }
    Activity::create(FALSE)
      ->addValue('activity_type_id:name', 'Refund')
      ->addValue('source_record_id', $this->contributionID)
      ->addValue('source_contact_id', \CRM_Core_Session::getLoggedInContactID() ?? $contactID)
      ->addValue('target_contact_id', $contactID)
      ->addValue('subject', 'Contribution was refunded')
      ->addValue('details', $details)
      ->execute();
  }

  /**
   * Adds a PaymentAttemptLabel indicating that this one was fraudulent, overriding the
   * fact that it got through our and the processor's filters the first time around.
   *
   * @return void
   * @throws UnauthorizedException
   * @throws \CRM_Core_Exception
   */
  protected function labelAsFraudIfNeeded(): void {
    // Only label if it has a normal looking order_id
    if ($this->isFraud && preg_match('/^\d+.\d+$/', $this->invoiceID)) {
      // And the attempt exists in the table (i.e. not a subsequent recurring installment)
      if (
        PaymentAttempt::get(FALSE)
          ->setSelect(['id'])
          ->addWhere('order_id', '=', $this->invoiceID)
          ->execute()
          ->count()
      ) {
        PaymentAttempt::label(FALSE)
          ->setOrderID($this->invoiceID)
          ->setIsFraud(TRUE)
          ->execute();
      }
    }
  }
}
