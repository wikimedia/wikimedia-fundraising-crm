<?php

namespace phpunit\Civi\WMFAudit;

use Civi\Api4\Batch;
use Civi\Api4\Contribution;
use Civi\Api4\ContributionRecur;
use Civi\Api4\ContributionTracking;
use Civi\Api4\GrantTransaction;
use Civi\Api4\TransactionLog;
use Civi\WMFAudit\BaseAuditTestCase;
use Civi\WMFAudit\PaypalAuditProcessor;
use League\Csv\Exception;
use League\Csv\Reader;

/**
 * @group Adyen
 * @group WmfAudit
 */
class PaypalAuditTest extends BaseAuditTestCase {
  protected string $gateway = 'paypal';

  public function setUp(): void {
    parent::setUp();
  }

  public function tearDown(): void {
    Batch::delete(FALSE)
      ->addWhere('name', 'LIKE', 'paypal%_202601%')
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', '=', 'paypal_20261123_GBP')
      ->execute();
    $transactions = [
      'dHJhbnNhY3Rpb25fbG9va3Vw',
      '1V551844CE5526421',
      '5W55',
      '6WE406841H3050743',
      '9YY111222H3050700',
      '1V06',
      '8ZZ222333H4060811',
      'THROWROW0000001',
      'OKROW000000000001',
    ];
    TransactionLog::delete(FALSE)
      ->addWhere('gateway_txn_id', 'IN', $transactions)->execute();
    Contribution::delete(FALSE)
      ->addWhere('contribution_extra.gateway_txn_id', 'IN', $transactions)->execute();
    ContributionRecur::delete(FALSE)
      ->addWhere('trxn_id', 'IN', ['I-CRT'])->execute();
    GrantTransaction::delete(FALSE)
      ->addWhere('gateway_txn_id', '=', '1V06')->execute();
    parent::tearDown();
  }

  /**
   * Test basic trr donation file.
   * @throws \CRM_Core_Exception
   */
  public function testTRRFile(): void {
    $this->runAuditBatch('trr_file', 'trr_paypal_express_donation.csv');
    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_extra.*')
      ->addWhere('contribution_extra.gateway', '=', 'paypal_ec')
      ->addWhere('contribution_extra.gateway_txn_id', '=', '1V551844CE5526421')
      ->execute()->single();
    $this->assertEquals('JPY', $contribution['contribution_extra.original_currency']);
  }

  /**
   * Test that a paypal_express donation can be matched with an existing donation where paypal is the gateway.
   *
   * First - we check that when it is incoming with a TransactionLog that sets the gateway
   * to
   * @throws \CRM_Core_Exception
   */
  public function testTRRFileWithMismatchedGateway(): void {
    $fileName = 'trr_paypal_express_donation.csv';
    $this->prepareForAuditProcessing('trr_file', $fileName);
    $transactionLog = TransactionLog::get(FALSE)
      ->addWhere('gateway_txn_id', '=', '1V551844CE5526421')->execute()->single();
    TransactionLog::update(FALSE)
      ->addValue('gateway', 'paypal')
      ->addValue('message', ['gateway' => 'paypal'] + $transactionLog['message'])
      ->addWhere('gateway_txn_id', '=', '1V551844CE5526421')
      ->execute();
    $this->runAuditor($fileName);
    $this->processDonationsQueue();

    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_extra.*')
      ->addWhere('contribution_extra.gateway', '=', 'paypal')
      ->addWhere('contribution_extra.gateway_txn_id', '=', '1V551844CE5526421')
      ->execute()->single();
    $this->assertEquals('JPY', $contribution['contribution_extra.original_currency']);

    // Now run the batch again and check it does not queue anything because it should decide nothing
    // is missing.
    $this->runAuditor($fileName);
    $this->assertQueueEmpty('donations');
  }

  /**
   * Test basic trr donation file.
   * @throws \CRM_Core_Exception
   */
  public function testTRRFileRecurringPayment(): void {
    $contactID = $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'John',
      'last_name' => 'Mouse',
    ], 'john')['id'];
    $this->createTestEntity('ContributionRecur', [
      'processor_id' => 'I-CRT',
      'trxn_id' => 'I-CRT',
      'amount' => 10,
      'contact_id' => $contactID,
    ], 'recur');
    $this->createTestEntity('Contribution', [
      'contribution_recur_id' => $this->ids['ContributionRecur']['recur'],
      'contact_id' => $contactID,
      'total_amount' => 10,
      'financial_type_id:name' => 'Recurring Gift',
      'contribution_extra.channel' => 'Email',
    ]);
    $this->runAuditBatch('trr_recur_payment', 'TRR-20260125.01.008.CSV');
    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_extra.*', 'contribution_recur_id', 'Gift_Data.*', 'financial_type_id:name')
      ->addWhere('contribution_extra.gateway', '=', 'paypal_ec')
      ->addWhere('contribution_extra.gateway_txn_id', '=', '5W55')
      ->execute()->single();
    $this->assertEquals('Recurring Gift - Cash', $contribution['financial_type_id:name']);
    $this->assertEquals('Recurring Gift', $contribution['Gift_Data.Channel']);
    $this->assertEquals($this->ids['ContributionRecur']['recur'], $contribution['contribution_recur_id']);
  }

  public function testSTLFile(): void {
    $this->runAuditBatch('stl_file', 'STL-20260106.01.009.csv', '20260106');
    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_extra.*')
      ->addWhere('contribution_extra.gateway', '=', 'paypal')
      ->addWhere('contribution_extra.gateway_txn_id', '=', '8MV64')
      ->execute()->single();
    $this->assertEquals('BRL', $contribution['contribution_extra.original_currency']);
  }

  public function testSTLFileWithGatewayAccountString(): void {
    $this->useIncomingDirectory = FALSE;
    $this->runAuditBatch('stl_file', 'STL-20260106.01.009.csv', '20260106', 'frup');

    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_extra.*', 'contribution_settlement.*')
      ->addWhere('contribution_extra.gateway', '=', 'paypal')
      ->addWhere('contribution_extra.gateway_txn_id', '=', '8MV64')
      ->execute()->single();
    $this->assertEquals('paypalfrup_20260106_BRL', $contribution['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals('frup', $contribution['contribution_extra.gateway_account']);
    // Check batch exists.
    Batch::get(FALSE)
      ->addWhere('name', '=', 'paypalfrup_20260106_BRL')
      ->execute()->single();
  }

  /**
   * An unsolicited 'Send Money' donation seen only in the STL file has no
   * order id or email, so there's nothing to build a contribution from -
   * it's left alone rather than auto-created.
   *
   * @see https://phabricator.wikimedia.org/T437215
   */
  public function testSTLFileUnsolicitedDonationIgnored(): void {
    $this->runAuditBatch('stl_unsolicited_donation', 'STL-20260904.01.001.csv');
    $contributions = Contribution::get(FALSE)
      ->addWhere('contribution_extra.gateway_txn_id', '=', '6WE406841H3050743')
      ->execute();
    $this->assertCount(0, $contributions);
  }

  /**
   * The same transaction also appears in the TRR file, which does carry an
   * email (PayPal's "Payer's Account ID"), so it gets created there even
   * though isMakeMissing defaults to FALSE.
   *
   * @see https://phabricator.wikimedia.org/T437215
   */
  public function testTRRFileUnsolicitedDonation(): void {
    // Runs first, as it would for real - still ignored with no email yet.
    $this->runAuditBatch('stl_unsolicited_donation', 'STL-20260904.01.001.csv');

    $this->runAuditBatch('trr_unsolicited_donation', 'TRR-20260904.01.001.csv');
    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_extra.*', 'total_amount')
      ->addWhere('contribution_extra.gateway', '=', 'paypal')
      ->addWhere('contribution_extra.gateway_txn_id', '=', '6WE406841H3050743')
      ->execute()->single();
    $this->assertEquals('USD', $contribution['contribution_extra.original_currency']);
    $this->assertEquals(10.40, $contribution['total_amount']);
  }

  /**
   * A row with no order id but a real PayPal Reference ID
   * (backend_processor_txn_id) is a checkout donation whose Invoice ID just
   * didn't come through, not a genuine unsolicited one - it must not be
   * auto-created via that path, even though it also has an email.
   *
   * @see https://phabricator.wikimedia.org/T437215
   */
  public function testMissingOrderIdWithReferenceIsNotAutoCreated(): void {
    $this->runAuditBatch('trr_missing_order_id_with_reference', 'TRR-20260905.01.001.csv');
    $contributions = Contribution::get(FALSE)
      ->addWhere('contribution_extra.gateway_txn_id', '=', '9YY111222H3050700')
      ->execute();
    $this->assertCount(0, $contributions);
  }

  /**
   * A PayPal DAF grant ('X has sent you money') that happens to carry an
   * email must still only become a GrantTransaction, not also a duplicate
   * Cash contribution via the unsolicited-donation path.
   *
   * @see https://phabricator.wikimedia.org/T437215
   */
  public function testGrantWithEmailIsNotDuplicatedAsDonation(): void {
    $this->runAuditBatch('trr_grant_with_email', 'TRR-20260906.01.001.csv');
    $contributions = Contribution::get(FALSE)
      ->addWhere('contribution_extra.gateway_txn_id', '=', '1V06')
      ->execute();
    $this->assertCount(0, $contributions);
    GrantTransaction::get(FALSE)
      ->addWhere('gateway', '=', 'paypal DAF')
      ->addWhere('gateway_txn_id', '=', '1V06')
      ->execute()->single();
  }

  /**
   * A transaction with no order_id is unfindable in the payments log and
   * would otherwise be silently dropped - but is created directly when an
   * operator passes its gateway_txn_id in via --forceCreateReference,
   * having confirmed by hand that it's genuine.
   *
   * @see https://phabricator.wikimedia.org/T436889
   */
  public function testForceCreateReferenceCreatesTargetedDonation(): void {
    $this->runAuditBatch('force_create_reference', 'TRR-20260907.01.001.csv', '', '', FALSE, '8ZZ222333H4060811');
    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_extra.*', 'total_amount')
      ->addWhere('contribution_extra.gateway', '=', 'paypal')
      ->addWhere('contribution_extra.gateway_txn_id', '=', '8ZZ222333H4060811')
      ->execute()->single();
    $this->assertEquals('USD', $contribution['contribution_extra.original_currency']);
    $this->assertEquals(20.00, $contribution['total_amount']);
  }

  /**
   * A row that throws while being processed must not stop the file's
   * other rows from being processed - but the file itself must not be
   * moved to completed, since something clearly went wrong with it.
   */
  public function testRowErrorDoesNotStopOtherRowsOrFile(): void {
    $directory = 'row_processing_error';
    $fileName = 'TRR-20260910.01.001.csv';
    $this->prepareForAuditProcessing($directory, $fileName);
    // Normally done by WMFAudit.Parse::_run() - replicated here since this
    // test instantiates the processor directly to access
    // getFilesWithProcessingErrors() after the run.
    \CRM_SmashPig_ContextWrapper::createContext('paypal_audit', 'paypal');

    $processor = new class([
      'file' => $fileName,
      'incoming_directory' => '',
      'gateway_account' => '',
      'settle_mode' => 'queue',
      'is_move_completed_file' => FALSE,
      'is_check_log_files' => TRUE,
      'is_save_settlement_transaction' => FALSE,
      'is_stop_on_first_missing' => FALSE,
      'is_completed' => FALSE,
      'makemissing' => FALSE,
      'recon_complete_count' => 0,
      'file_limit' => NULL,
      'row_limit' => NULL,
      'row_offset' => 0,
      'log_search_past_days' => 7,
      'progress_log_count' => 10000,
      'force_create_reference' => NULL,
    ]) extends PaypalAuditProcessor {
      protected function queueUnrebuildableDonation(array $message): void {
        if (($message['gateway_txn_id'] ?? NULL) === 'THROWROW0000001') {
          throw new \RuntimeException('Simulated row failure');
        }
        parent::queueUnrebuildableDonation($message);
      }
    };
    $processor->run();
    $this->processQueues();

    $this->assertNotEmpty($processor->getFilesWithProcessingErrors(), 'File should be flagged as having a row processing error');

    $okContribution = Contribution::get(FALSE)
      ->addWhere('contribution_extra.gateway_txn_id', '=', 'OKROW000000000001')
      ->execute();
    $this->assertCount(1, $okContribution, 'The other row in the same file should still have been processed');

    $failedContribution = Contribution::get(FALSE)
      ->addWhere('contribution_extra.gateway_txn_id', '=', 'THROWROW0000001')
      ->execute();
    $this->assertCount(0, $failedContribution, 'The throwing row should not have created a contribution');
  }

  /**
   * We cannot rely on order ID for PayPal because it does not increment the order ID.
   *
   * Check it does not increment the value.
   *
   * @return void
   */
  public function testOrderIdIgnored(): void {
    $contactID = $this->createIndividual();
    $this->createTestEntity('ContributionRecur', [
      'processor_id' => 'I-CRT',
      'trxn_id' => 'I-CRT',
      'amount' => 10,
      'contact_id' => $contactID,
    ], 'recur');

    // Create donation with different gateway_txn_id but with the same order_id.
    // (the incoming one *should* be 2335.7)
    $this->createTestEntity('Contribution', [
      'contribution_extra.gateway' => 'paypal',
      'contribution_extra.gateway_txn_id' => 'ABCD',
      'invoice_id' => '2335.1',
      'total_amount' => 17,
      'contact_id' => $contactID,
      'financial_type_id:name' => 'Cash',
      'contribution_recur_id' => $this->ids['ContributionRecur']['recur'],
    ], 'recur');

    // Create actual match.
    $this->createTestEntity('Contribution', [
      'contribution_extra.gateway' => 'paypal',
      'contribution_extra.gateway_txn_id' => '8MV64',
      'invoice_id' => '2335.7',
      'total_amount' => 17,
      'contact_id' => $contactID,
      'financial_type_id:name' => 'Cash',
      'contribution_recur_id' => $this->ids['ContributionRecur']['recur'],
    ], 'actual');
    $this->runAuditBatch('stl_order_recur', 'STL-20260106.01.009.csv');
    $originalContribution = Contribution::get(FALSE)
      ->addSelect('contribution_settlement.*', 'invoice_id')
      ->addWhere('id', '=', $this->ids['Contribution']['recur'])
      ->execute()->single();
    $this->assertEquals('2335.1', $originalContribution['invoice_id']);
    $this->assertEmpty($originalContribution['contribution_settlement.settlement_batch_reference']);

    $actualContribution = Contribution::get(FALSE)
      ->addSelect('contribution_settlement.*', 'invoice_id')
      ->addWhere('id', '=', $this->ids['Contribution']['actual'])
      ->execute()->single();
    $this->assertEquals('paypal_20260106_USD', $actualContribution['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals('2335.7', $actualContribution['invoice_id']);
  }

  /**
   * In this situation we are testing our handling of being charged a chargeback
   * hold which was later reversed and settled as a chargeback.
   *
   * In the real-world scenario these were in different settlements
   *
   * Bug: T418191
   *
   * @return void
   * @throws \CRM_Core_Exception
   */
  public function testSTLFileOddChargebacks(): void {
    // Run three times to pick up chargeback variants.
    $this->runAuditBatch('stl_chargeback_variants', 'STL-20260106.01.009.csv');
    $this->runAuditBatch('stl_chargeback_variants', 'STL-20260106.01.009.csv');
    $this->runAuditBatch('stl_chargeback_variants', 'STL-20260106.01.009.csv', 'paypal_20260221_EUR');
    $contributions = Contribution::get(FALSE)
      ->addWhere('finance_batch', '=', 'paypal_20260221_EUR')
      ->addSelect('*', 'contribution_settlement.*', 'contribution_extra.*', 'contribution_status_id:name')
      ->execute()->indexBy('contribution_status_id:name');
    // Expect 1 completed donation, 1 charged back donation and 2 orphans (reversed, reversed_reversed)
    $this->assertCount(4, $contributions);
    $this->assertEquals('PAYPAL ABCD', $contributions['Completed']['trxn_id']);
    $this->assertEquals('RFD REVERSAL PAYPAL 9TA257', $contributions['Reversal']['trxn_id']);
    $this->assertEquals('9TA257', $contributions['Reversal']['contribution_extra.backend_processor_reversal_id']);
    $this->assertEquals('REVERSAL_REVERSAL PAYPAL 9TA257', $contributions['reversal_reversal']['trxn_id']);
    $this->assertEquals('PAYPAL 1VR655', $contributions['Chargeback']['trxn_id']);
  }

  /**
   * In some cases PayPal does more than one transaction as part of a chargeback - check these are recorded.
   *
   * @return void
   */
  public function testDuplicateValidReversals(): void {
    $this->createTestEntity('Contribution', [
      'contribution_extra.gateway' => 'gravy',
      'trxn_id' => 'GRAVY 706eff86-4496-4f08-8597-dc0d5530a479',
      'contribution_extra.backend_processor_id' => 'paypal',
      'contribution_extra.original_currency' => 'EUR',
      'contribution_extra.original_amount' => 5.20,
      'contribution_extra.backend_txn_id' => 'ABC',
      'contribution_extra.payment_orchestrator_reconciliation_id' => '3Q9rkQDRAGUNMZSFdtWau9',
      'contribution_extra.gateway_txn_id' => '706eff86-4496-4f08-8597-dc0d5530a479',
      'invoice_id' => '2290.1',
      'contact_id' => $this->createIndividual([], 'donor'),
      'financial_type_id:name' => 'Cash',
    ], 'donation');
    $this->runAuditBatch('stl_chargeback_double_transaction', 'STL-20260106.01.009.csv', 'paypal_20260221');
    $contributions = Contribution::get(FALSE)
      ->addOrderBy('id')
      ->addWhere('contact_id', '=', $this->ids['Contact']['donor'])
      ->addSelect('contribution_status_id:name', '*', 'contribution_settlement.*', 'contribution_extra.*')
      ->execute();
    $this->assertCount(2, $contributions);
    $originalContribution = $contributions[0];
    $secondRefundPayment = $contributions[1];
    $this->assertEquals('Chargeback', $originalContribution['contribution_status_id:name']);
    $this->assertEquals('Chargeback', $secondRefundPayment['contribution_status_id:name']);
    $this->assertEquals('paypal_20260221_EUR', $originalContribution['contribution_settlement.settlement_batch_reversal_reference']);
    $this->assertEquals('paypal_20260221_EUR', $secondRefundPayment['contribution_settlement.settlement_batch_reversal_reference']);
    $this->assertEquals(-4.8, $originalContribution['contribution_settlement.settled_reversal_amount']);
    $this->assertEquals(1, $originalContribution['contribution_settlement.settled_fee_reversal_amount']);
    $this->assertEquals(-.4, $secondRefundPayment['contribution_settlement.settled_reversal_amount']);
    $this->assertEquals(0, $secondRefundPayment['contribution_settlement.settled_fee_reversal_amount']);
    $this->assertEquals('FIRST', $originalContribution['contribution_extra.backend_processor_reversal_id']);
    $this->assertEquals('SECOND', $secondRefundPayment['contribution_extra.backend_processor_reversal_id']);
  }

  /**
   * Braintree PayPal donation refunded via PayPal's STL file.
   *
   * The contribution is gateway=braintree with the PayPal auth ID as
   * backend_processor_txn_id. The T1107 refund row references the PayPal
   * capture, so it is matched via capture_id and actioned via the refund queue.
   *
   * The audit is run twice - the second run should find the contribution
   * already refunded and not create anything further.
   *
   * @see https://phabricator.wikimedia.org/T444253
   */
  public function testSTLBraintreePaypalRefund(): void {
    $contributionID = $this->createTestEntity('Contribution', [
      'contact_id' => $this->createIndividual([], 'donor'),
      'financial_type_id:name' => 'Cash',
      'total_amount' => 1.81,
      'currency' => 'USD',
      'source' => 'USD 1.81',
      'receive_date' => '2026-11-06 15:22:24',
      'invoice_id' => '254999860.1',
      'trxn_id' => 'BRAINTREE dHJhbnNhY3Rpb25fa2ozcmIyZnA',
      'contribution_extra.gateway' => 'braintree',
      'contribution_extra.gateway_txn_id' => 'dHJhbnNhY3Rpb25fa2ozcmIyZnA',
      'contribution_extra.original_currency' => 'USD',
      'contribution_extra.original_amount' => 1.81,
      'contribution_extra.backend_processor' => 'paypal',
      'contribution_extra.backend_processor_txn_id' => '89C82974XN013664S',
      'contribution_extra.capture_id' => '2PP23694K2023181B',
    ], 'braintree_paypal')['id'];

    $this->runAuditBatch('stl_braintree_paypal_refund', 'STL-20261106.01.009.csv');
    $this->runAuditBatch('stl_braintree_paypal_refund', 'STL-20261106.01.009.csv');

    $contributions = Contribution::get(FALSE)
      ->addWhere('contact_id', '=', $this->ids['Contact']['donor'])
      ->addSelect('contribution_status_id:name', 'contribution_settlement.*', 'contribution_extra.*')
      ->execute();
    $this->assertCount(1, $contributions, 'refund should update the original, not create a new contribution');
    $contribution = $contributions->first();
    $this->assertEquals($contributionID, $contribution['id']);
    $this->assertEquals('Refunded', $contribution['contribution_status_id:name']);
    $this->assertEquals('7UE0604858585801J', $contribution['contribution_extra.backend_processor_reversal_id']);
    // Gateway details of the original are untouched.
    $this->assertEquals('braintree', $contribution['contribution_extra.gateway']);
    $this->assertEquals('89C82974XN013664S', $contribution['contribution_extra.backend_processor_txn_id']);
    // Both the donation and the refund settle in the PayPal batch.
    $this->assertEquals('paypal_20261106_USD', $contribution['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals('paypal_20261106_USD', $contribution['contribution_settlement.settlement_batch_reversal_reference']);
    $this->assertEquals(-1.81, $contribution['contribution_settlement.settled_reversal_amount']);
    $this->assertEquals(0.28, $contribution['contribution_settlement.settled_fee_reversal_amount']);
  }

  /**
   * Braintree PayPal donation settled via PayPal's STL file.
   *
   * The contribution has the capture as backend_processor_txn_id while the
   * STL row has the auth - the matching capture_id should win.
   *
   * @see https://phabricator.wikimedia.org/T444253
   */
  public function testSTLBraintreePaypalDonation(): void {
    $contributionID = $this->createTestEntity('Contribution', [
      'contact_id' => $this->createIndividual([], 'donor'),
      'financial_type_id:name' => 'Cash',
      'total_amount' => 2,
      'currency' => 'GBP',
      'source' => 'GBP 2.00',
      'receive_date' => '2026-11-23 13:26:57',
      'invoice_id' => '255504595.1',
      'trxn_id' => 'BRAINTREE dHJhbnNhY3Rpb25fdGVzdA',
      'contribution_extra.gateway' => 'braintree',
      'contribution_extra.gateway_txn_id' => 'dHJhbnNhY3Rpb25fdGVzdA',
      'contribution_extra.original_currency' => 'GBP',
      'contribution_extra.original_amount' => 2,
      'contribution_extra.backend_processor' => 'paypal',
      'contribution_extra.backend_processor_txn_id' => '3CC11111K1111111A',
      'contribution_extra.auth_id' => '4AA22222K2222222B',
      'contribution_extra.capture_id' => '3CC11111K1111111A',
    ], 'braintree_paypal')['id'];

    $this->runAuditBatch('stl_braintree_paypal_donation', 'STL-20261123.01.009.csv');

    $contribution = Contribution::get(FALSE)
      ->addWhere('contact_id', '=', $this->ids['Contact']['donor'])
      ->addSelect('contribution_settlement.settlement_batch_reference')
      ->execute()->single();
    $this->assertEquals($contributionID, $contribution['id']);
    $this->assertEquals('paypal_20261123_GBP', $contribution['contribution_settlement.settlement_batch_reference']);
  }

  /**
   * A missing Braintree PayPal donation in the STL file is rebuilt from its braintree TransactionLog entry.
   *
   * The log is under gateway braintree with Braintree's id, PayPal's reference as auth_id & matching order_id.
   *
   * @see https://phabricator.wikimedia.org/T446793
   * @throws \CRM_Core_Exception
   */
  public function testSTLMissingBraintreePaypalDonation(): void {
    $fileName = 'STL-20261123.01.009.csv';
    $this->prepareForAuditProcessing('stl_braintree_paypal_donation', $fileName);
    $transactionLog = TransactionLog::get(FALSE)
      ->addWhere('gateway_txn_id', '=', '3CC11111K1111111A')->execute()->single();
    $message = ['gateway' => 'braintree', 'gateway_txn_id' => 'dHJhbnNhY3Rpb25fbG9va3Vw', 'backend_processor' => 'paypal', 'auth_id' => '4AA22222K2222222B', 'payment_method' => 'paypal', 'payment_submethod' => ''] + $transactionLog['message'];
    unset($message['backend_processor_txn_id']);
    TransactionLog::update(FALSE)
      ->addWhere('id', '=', $transactionLog['id'])
      ->setValues(['gateway' => 'braintree', 'gateway_txn_id' => 'dHJhbnNhY3Rpb25fbG9va3Vw', 'message' => $message])
      ->execute();

    $this->runAuditor($fileName);
    $this->processDonationsQueue();

    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_extra.*', 'contribution_settlement.settlement_batch_reference')
      ->addWhere('contribution_extra.gateway_txn_id', '=', 'dHJhbnNhY3Rpb25fbG9va3Vw')
      ->execute()->single();
    $this->assertEquals('braintree', $contribution['contribution_extra.gateway']);
    $this->assertEquals('paypal', $contribution['contribution_extra.backend_processor']);
    $this->assertEquals('3CC11111K1111111A', $contribution['contribution_extra.capture_id']);
    $this->assertEquals('4AA22222K2222222B', $contribution['contribution_extra.auth_id']);
    $this->assertEquals('paypal_20261123_GBP', $contribution['contribution_settlement.settlement_batch_reference']);

    // A second run finds the contribution - nothing more is queued.
    $this->runAuditor($fileName);
    $this->assertQueueEmpty('donations');
  }

  /**
   * A failing batch is explained in plain English, naming the STL file to check against.
   *
   * @throws \CRM_Core_Exception
   */
  public function testValidateExplainsDiscrepancy(): void {
    $this->testSTLBraintreePaypalDonation();
    $this->createExtraSettledContribution();

    $result = Batch::validate(FALSE)
      ->addWhere('name', '=', 'paypal_20261123_GBP')
      ->execute()->single();

    $this->assertStringStartsWith('CiviCRM has 1 more transaction than the batch expects (donations +GBP 2.00, fees +GBP 0.45, net +GBP 1.55).', $result['explanation']);
    $this->assertStringContainsString('Batch file: ' . $this->getIncomingPath('stl_braintree_paypal_donation') . 'STL-20261123.01.009.csv.', $result['explanation']);
  }

  /**
   * Batch.diagnose pins a one-transaction discrepancy on the contribution that is not in the STL file.
   *
   * @throws \CRM_Core_Exception
   */
  public function testDiagnoseExtraCiviContribution(): void {
    $this->testSTLBraintreePaypalDonation();
    $extraID = $this->createExtraSettledContribution();

    $diagnosis = Batch::diagnose(FALSE)
      ->addWhere('name', '=', 'paypal_20261123_GBP')
      ->execute()->single();

    $this->assertFalse($diagnosis['is_valid']);
    $this->assertEquals(['count' => 1, 'gross' => 2.0, 'refunds' => 0.0, 'fee' => 0.45, 'net' => 1.55], $diagnosis['civicrm_minus_expected']);
    $this->assertEquals(['STL-20261123.01.009.csv'], $diagnosis['file_check']['files']);
    $this->assertCount(1, $diagnosis['file_check']['civicrm_only'], print_r($diagnosis, TRUE));
    $this->assertEquals($extraID, $diagnosis['file_check']['civicrm_only'][0]['contribution_id']);
    $this->assertEmpty($diagnosis['file_check']['file_only']);
    $this->assertEmpty($diagnosis['file_check']['amount_mismatch']);
    $this->assertEquals($diagnosis['civicrm_minus_expected'], $diagnosis['file_check']['explained']);
    $this->assertContains('The transactions listed fully account for the discrepancy.', $diagnosis['summary']);
  }

  /**
   * Batch.diagnose blames the double-reversal, not the original, when both share the file's refund row.
   *
   * The original holds Braintree's refund id, so the STL refund was recorded again as an RFD contribution
   * carrying PayPal's refund id. Matching on that id alone would leave the original as the 'extra' one.
   *
   * @see https://phabricator.wikimedia.org/T444253
   * @throws \CRM_Core_Exception
   */
  public function testDiagnoseDoubleReversal(): void {
    $this->testSTLBraintreePaypalRefund();
    $parentID = $this->ids['Contribution']['braintree_paypal'];
    Contribution::update(FALSE)
      ->addWhere('id', '=', $parentID)
      ->addValue('contribution_extra.backend_processor_reversal_id', 'braintree_refund_id')
      ->execute();
    $doubleReversalID = $this->createTestEntity('Contribution', [
      'contact_id' => $this->ids['Contact']['donor'],
      'financial_type_id:name' => 'Cash',
      'total_amount' => 1.81,
      'contribution_status_id:name' => 'Refunded',
      'receive_date' => '2026-11-06 15:50:06',
      'trxn_id' => 'RFD BRAINTREE 7UE0604858585801J',
      'contribution_extra.parent_contribution_id' => $parentID,
      'contribution_extra.backend_processor_reversal_id' => '7UE0604858585801J',
      'contribution_settlement.settlement_batch_reversal_reference' => 'paypal_20261106_USD',
      'contribution_settlement.settlement_currency' => 'USD',
      'contribution_settlement.settled_reversal_amount' => -1.81,
      'contribution_settlement.settled_fee_reversal_amount' => 0.28,
    ], 'double_reversal')['id'];

    $diagnosis = Batch::diagnose(FALSE)
      ->addWhere('name', '=', 'paypal_20261106_USD')
      ->execute()->single();

    $this->assertFalse($diagnosis['is_valid']);
    $this->assertCount(1, $diagnosis['file_check']['civicrm_only'], print_r($diagnosis, TRUE));
    $this->assertEquals($doubleReversalID, $diagnosis['file_check']['civicrm_only'][0]['contribution_id']);
    $this->assertEquals([$parentID], $diagnosis['file_check']['civicrm_only'][0]['file_row_matched_to']);
    $this->assertEmpty($diagnosis['file_check']['file_only']);
    $this->assertStringContainsString("It is a double-reversal of contribution $parentID, whose reversal matched the file row - probably a duplicate.", implode("\n", $diagnosis['summary']));
  }

  /**
   * Settle a 2.00 GBP (0.45 fee) contribution to paypal_20261123_GBP that is not in its STL file.
   */
  private function createExtraSettledContribution(): int {
    return $this->createTestEntity('Contribution', [
      'contact_id' => $this->ids['Contact']['donor'],
      'financial_type_id:name' => 'Cash',
      'total_amount' => 2,
      'currency' => 'GBP',
      'receive_date' => '2026-11-23 14:00:00',
      'trxn_id' => 'PAYPAL EXTRA0000000001',
      'contribution_extra.gateway' => 'paypal',
      'contribution_extra.gateway_txn_id' => 'EXTRA0000000001',
      'contribution_settlement.settlement_batch_reference' => 'paypal_20261123_GBP',
      'contribution_settlement.settlement_currency' => 'GBP',
      'contribution_settlement.settled_donation_amount' => 2,
      'contribution_settlement.settled_fee_amount' => -0.45,
    ], 'extra')['id'];
  }

  /**
   * Test batch of BRL transactions converted to USD creates a BRL not USD batch.
   *
   * https://phabricator.wikimedia.org/T418556#11683676
   *
   * @return void
   * @throws \CRM_Core_Exception
   */
  public function testSTLBatchForBRLTransaction(): void {
    $this->runAuditBatch('stl_file', 'STL-BRL-convert.csv', 'paypal_20260305');
    // Only BRL batch created.
    $batch = Batch::get(FALSE)
      ->addWhere('name', 'LIKE', 'paypal_20260304%')
      ->addSelect('*', 'batch_data.*')
      ->execute()->single();
    $this->assertEquals('BRL', $batch['batch_data.settlement_currency']);
    $this->assertEquals(60, $batch['batch_data.settled_donation_amount']);
  }

  /**
   * In this situation we have been charged a chargeback for a non-captured
   * donation. The chargeback was reversed but there was a fee difference left.
   *
   * At this point we are testing the reversal is brought in - but have not quite
   * figured out how to tell the difference between a chargeback that is waiting
   * for the original donation to be created vs one where it never will - do we
   * need to manually intervene? Do we create them if x time has passed?
   *
   * Bug: T417347
   *
   * @return void
   * @throws \CRM_Core_Exception
   */
  public function testSTLFileOrphanChargebacks(): void {
    $this->runAuditBatch('stl_chargeback_orphan', 'STL-20260106.01.009.csv');
    $contributions = Contribution::get(FALSE)
      ->addWhere('finance_batch', '=', 'paypal_20260221_GBP')
      ->addSelect('*', 'contribution_settlement.*', 'contribution_extra.*', 'contribution_status_id:name')
      ->execute()->indexBy('contribution_status_id:name');
    // We really should have 2 here but we haven't solved the chargeback challenge yet.
    // The issue there is that the original transaction is not coming (never captured).
    // This is an anomaly so it's hard to draw conclusions about how we might identify
    // this if it happens again.
    $this->assertCount(1, $contributions);
  }

  public function testPaypalGrants() {
    $this->createTestEntity('Contribution', [
      'contact_id' => $this->createIndividual(),
      'total_amount' => 500,
      'financial_type_id:name' => 'Cash',
      'contribution_extra.gateway' => 'Paypal DAF',
      // This is intentionally two days earlier. It starts on the actual day & then day-by-day
      // increases the range until the number of transactions to find = the number found
      // before declaring a match.
      'receive_date' => '2026-01-21 15:45:43',
    ], 'grant');
    $this->createTestEntity('Contact', ['contact_type' => 'Organization', 'organization_name' => 'Acme Endowment Program'], 'acme');
    $this->createTestEntity('ContributionSoft', [
      'contribution_id' => $this->ids['Contribution']['grant'],
      'soft_credit_type_id:name' => 'Banking Institution',
      'contact_id' => $this->ids['Contact']['acme'],
      'amount' => 500,
    ]);
    $this->runAuditBatch('trr_grant', 'trr_grant.csv', '20260106');
    $grantTransaction = GrantTransaction::get(FALSE)
      ->addWhere('gateway', '=', 'paypal DAF')
      ->addWhere('gateway_txn_id', '=', '1V05')
      ->execute()->single();

    $this->assertEquals('Acme Endowment Program', $grantTransaction['grant_provider']);
    $possibleMatches = GrantTransaction::getMatches()->execute();
    $this->assertCount(1, $possibleMatches);
    GrantTransaction::getMatches()->setIsDryRun(FALSE)->execute();
    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_settlement.*')
      ->addWhere('contribution_extra.gateway', '=', 'paypal DAF')
      ->addWhere('contribution_extra.gateway_txn_id', '=', '1V05')
      ->execute()->single();
    $this->assertEquals('paypal_20260123_USD', $contribution['contribution_settlement.settlement_batch_reference']);
  }

  /**
   * @param string $directory
   * @param string $fileName
   * @return Reader
   */
  public function getRows(string $directory, string $fileName): array {
    $this->setAuditDirectory($directory);
    // First let's have a process to create some TransactionLog entries.
    $file = $this->auditFileBaseDirectory . DIRECTORY_SEPARATOR . $directory . DIRECTORY_SEPARATOR . $this->gateway . DIRECTORY_SEPARATOR . 'incoming' . DIRECTORY_SEPARATOR . $fileName;
    $columnHeaders = [];
    $rows = [];
    try {
      $csv = Reader::from($file, 'r');
      $file = fopen( $file, 'r' );
      while ( ( $line = fgetcsv( $file, 0, ',', '"', '\\' ) ) !== false ) {
        // skip empty lines
        if ($line === [NULL]) {
          continue;
        }

        $recordType = $line[0] ?? '';
        // Remove UTF-8 BOM if present
        $recordType = preg_replace('/^\xEF\xBB\xBF/', '', $recordType);
        if ($recordType === 'CH') {
          $columnHeaders = $line;
        }
        if ($recordType === 'SB') {
          $rows[] = array_combine($columnHeaders, $line);
        }

      }
    } catch (Exception $e) {
      $this->fail('Failed to read csv' . $file . ': ' . $e->getMessage());
    }
    return $rows;
  }

  public function createTransactionLog(array $row): void {
    $orderID = $row['Invoice ID'];
    $trackingID = explode('.', $orderID)[0];
    $isGravy = !is_numeric($trackingID);
    if ($isGravy) {
      $trackingID = $this->getNextContributionTrackingID();
    }
    $utmSource = "B2526_082914_esLA_m_p1_lg_twn_twin1_optIn0.no-LP.apple_amex";
    $this->ids['ContributionTracking'][] = ContributionTracking::save(FALSE)
      ->addRecord([
        'id' => $trackingID,
        'utm_source' => $utmSource,
      ])
      ->execute()->first()['id'];
    $isExpress = ($row['Payment Source'] ?? '' === 'Express Checkout') || str_starts_with($row['PayPal Reference ID'] ?? '', 'I');
    $gateway = $isGravy ? 'gravy' : ($isExpress ? 'paypal_ec' : 'paypal');
    $gatewayTxnID = $row['Transaction ID'];
    $this->createTestEntity('TransactionLog', [
      'date' => $row['Transaction Initiation Date'],
      'gateway' => $gateway,
      'gateway_account' => 'WikimediaDonations',
      'order_id' => $trackingID . '.1',
      'gateway_txn_id' => $gatewayTxnID,
      'message' => [
        "gateway_txn_id" => $gatewayTxnID,
        "response" => FALSE,
        "gateway_account" => "WikimediaDonations",
        "fee" => 0,
        "gross" => $row['Gross Transaction Amount'] / 100,
        "backend_processor" => $isGravy ? $this->gateway : NULL,
        "backend_processor_txn_id" => $isGravy ? $row['Transaction ID'] : NULL,
        "contribution_tracking_id" => $trackingID,
        "payment_orchestrator_reconciliation_id" => $isGravy ? $row['Transaction ID'] : NULL,
        "currency" => $row['Gross Transaction Currency'],
        "order_id" => $trackingID . '.1',
        "payment_method" => "apple",
        "payment_submethod" => "amex",
        "email" => $gatewayTxnID . "@wikimedia.org",
        "first_name" => $gatewayTxnID,
        "gateway" => $gateway,
        "last_name" => "Mouse",
        "user_ip" => "169.255.255.255",
        "utm_campaign" => "WMF_FR_C2526_esLA_m_0805",
        "utm_medium" => "sitenotice",
        "utm_source" => $utmSource,
        "date" => strtotime($row['Transaction Initiation Date']),
      ],
    ], $gatewayTxnID);
  }

}
