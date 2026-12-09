<?php

namespace Civi\Api4\Action\Contribution;

use Civi\Api4\Activity;
use Civi\Api4\Contribution;
use Civi\Api4\PaymentProcessor;
use Civi\Test\EntityTrait;
use Civi\Test\HeadlessInterface;
use Civi\WMFEnvironmentTrait;
use PHPUnit\Framework\TestCase;
use SmashPig\Core\Context;
use SmashPig\PaymentData\FinalStatus;
use SmashPig\PaymentProviders\Braintree\PaypalPaymentProvider;
use SmashPig\PaymentProviders\Braintree\VenmoPaymentProvider;
use SmashPig\PaymentProviders\Responses\RefundPaymentResponse;
use SmashPig\Tests\TestingProviderConfiguration;

/**
 * @group headless
 */
class RefundAndMarkIfFraudTest extends TestCase implements HeadlessInterface {

  use EntityTrait;
  use WMFEnvironmentTrait;

  public static function refundProvider(): array {
    return [
      'Braintree PayPal - both ids' => [
        'Paypal', PaypalPaymentProvider::class, 'BT-REFUND-1', 'PP-REFUND-1',
        ['backend_processor_reversal_id' => 'PP-REFUND-1', 'payment_orchestrator_reversal_id' => 'BT-REFUND-1'],
      ],
      'Venmo - orchestrator id only' => [
        'Venmo', VenmoPaymentProvider::class, 'BT-REFUND-2', NULL,
        ['backend_processor_reversal_id' => NULL, 'payment_orchestrator_reversal_id' => 'BT-REFUND-2'],
      ],
      'Neither id - falls back to processor_id' => [
        'Paypal', PaypalPaymentProvider::class, NULL, NULL,
        ['backend_processor_reversal_id' => 'GATEWAY-REFUND', 'payment_orchestrator_reversal_id' => NULL],
      ],
    ];
  }

  /**
   * Reversal ids from the processor's refund response are stored on the contribution.
   *
   * @dataProvider refundProvider
   */
  public function testRefundStoresReversalIDs(string $paymentInstrument, string $providerClass, ?string $orchestratorReversalID, ?string $backendReversalID, array $expected): void {
    // The managed braintree processor may already exist, depending on test order.
    if (!PaymentProcessor::get(FALSE)->addWhere('name', '=', 'braintree')->addWhere('is_test', '=', FALSE)->execute()->count()) {
      $this->createTestEntity('PaymentProcessor', [
        'name' => 'braintree',
        'payment_processor_type_id:name' => 'smashpig_braintree',
        'is_test' => FALSE,
      ], 'braintree');
    }
    $contribution = $this->createContribution([
      'total_amount' => 10,
      'trxn_id' => 'BRAINTREE abc123',
      'invoice_id' => '12345.1',
      'payment_instrument_id:name' => $paymentInstrument,
      'contribution_extra.gateway' => 'braintree',
      'contribution_extra.gateway_txn_id' => 'abc123',
    ]);

    $provider = $this->createMock($providerClass);
    $provider->expects($this->once())->method('refundPayment')->willReturn(
      (new RefundPaymentResponse())
        ->setGatewayRefundId('GATEWAY-REFUND')
        ->setPaymentOrchestratorReversalId($orchestratorReversalID)
        ->setBackendProcessorReversalId($backendReversalID)
        ->setStatus(FinalStatus::REFUNDED)
        ->setSuccessful(TRUE)
    );
    $providerConfig = TestingProviderConfiguration::createForProvider('braintree', Context::get()->getGlobalConfiguration());
    $providerConfig->overrideObjectInstance('payment-provider/' . mb_strtolower($paymentInstrument), $provider);
    Context::get()->overrideConfigurationForProvider($providerConfig);

    Contribution::refundAndMarkIfFraud(FALSE)
      ->setProcessorName('braintree')
      ->setAmount(10)
      ->setInvoiceID('12345.1')
      ->setTransactionID('BRAINTREE abc123')
      ->setContributionID($contribution['id'])
      ->setIsFraud(FALSE)
      ->execute();

    $refunded = Contribution::get(FALSE)
      ->addWhere('id', '=', $contribution['id'])
      ->addSelect('contribution_status_id:name', 'contribution_extra.backend_processor_reversal_id', 'contribution_extra.payment_orchestrator_reversal_id')
      ->execute()->single();
    $this->assertEquals('Refunded', $refunded['contribution_status_id:name']);
    $this->assertEquals($expected['backend_processor_reversal_id'], $refunded['contribution_extra.backend_processor_reversal_id']);
    $this->assertEquals($expected['payment_orchestrator_reversal_id'], $refunded['contribution_extra.payment_orchestrator_reversal_id']);
    $this->assertEquals(1, Activity::get(FALSE)
      ->addWhere('source_record_id', '=', $contribution['id'])
      ->addWhere('activity_type_id:name', '=', 'Refund')
      ->execute()->count());
  }

}
