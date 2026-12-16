<?php

namespace phpunit\Civi\WMFAudit;

use Civi\Api4\Batch;
use Civi\Api4\Contribution;
use Civi\Api4\ContributionSoft;
use Civi\Api4\MatchingGift;
use Civi\WMFAudit\BaseAuditTestCase;
use Civi\WMFHelper\Contact;

/**
 * @group Trustly
 * @group WmfAudit
 */
class ChariotAuditTest extends BaseAuditTestCase {

  protected string $gateway = 'chariot';

  protected array $batches = [
    'groundswell' => [
      'name' => 'chariot_01kqkvxnj5mc751be13egn6j6p_USD',
      'file' => '20260502081216-Groundswell-1000.00-deposit_01kqkvxnj5mc751be13egn6j6p.csv',
     ],
    'pinkaloo' => [
      'name' => 'chariot_01krysqhrtsdzva44bbaf37r4h_USD',
      'file' => '20260519123012-Ren_Pinkaloo_-50000.00-deposit_01krysqhrtsdzva44bbaf37r4h.csv',
    ],
    'fidelity' => [
        'name' => 'chariot_01ks0ckx633sqdjrmwews9cs49_USD',
        'file' => '20260520123012-Fidelity_Charitable-1696000.00-deposit_01ks0ckx633sqdjrmwews9cs49.csv',
      ],
    'benevity' => [
      'name' => 'chariot_01kt1vy6h4tez9jh2z51hvvpb0_USD',
      'file' => '20260602123036-Benevity-30497.00-deposit_01kt1vy6h4tez9jh2z51hvvpb0.csv',
    ],
    'digital_mailbox' => [
      'name' => 'chariot_01kwwd1w25edwcw8014yzm07em_USD',
      'file' => '20260709050004-Digital_Mailbox-10000-deposit_01kwwd1w25edwcw8014yzm07em.csv',
    ],
  ];

  /**
   * Nest audit files to parse in the incoming directory layout.
   *
   * @var bool
   */
  protected bool $useIncomingDirectory = FALSE;

  public function tearDown(): void {
    Contribution::delete(FALSE)
      ->addWhere('contribution_settlement.settlement_batch_reference', 'IN', $this->getBatchNames())
      ->execute();
    Batch::delete(FALSE)
      ->addWhere('name', 'IN', $this->getBatchNames())
      ->execute();
    $this->cleanupContact(['organization_name' => 'Existing Duplicate Org']);
    $this->cleanupContact(['organization_name' => 'Mickey Mouse & Donald McTest CHARITABLE FUND']);
    parent::tearDown();
  }

  public function testGroundswellMatchingGiftFile(): void {
    $this->runAuditBatch('', $this->getBatchFile('groundswell'));
    $contributions = Contribution::get(FALSE)
      ->setSelect(['*', 'payment_instrument_id:name', 'contribution_extra.*', 'Gift_Data.Channel:label', 'Gift_Data.*'])
      ->addWhere('contribution_settlement.settlement_batch_reference', '=', 'chariot_01kqkvxnj5mc751be13egn6j6p_USD')
      ->addOrderBy('id', 'ASC')
      ->execute()->indexBy('trxn_id');
    $this->assertCount(2, $contributions);
    $organizationGift = $contributions['CHARIOT donation_01kqjzr900nz46ss2441smgmc9_MATCHED'];
    $this->assertEquals('EFT', $organizationGift['payment_instrument_id:name']);
    $this->assertEquals('Workplace Giving', $organizationGift['Gift_Data.Channel:label']);
    $this->assertEquals('USD 5.00', $organizationGift['source']);
    $this->assertEquals('Matching Gift', $organizationGift['Gift_Data.Campaign']);
    $this->assertEquals('ABCD', $organizationGift['Gift_Data.Appeal']);

    $individualGift = $contributions['CHARIOT donation_01kqjzr900k1xtvvfx6j3cw2ry'];
    $this->assertEquals('EFT', $individualGift['payment_instrument_id:name']);
    $this->assertEquals('Workplace Giving', $individualGift['Gift_Data.Channel:label']);
    $this->assertEquals('USD 5.00', $individualGift['source']);
    $this->assertEquals('Employee Giving', $individualGift['Gift_Data.Campaign']);
    $this->assertEquals('White Mail', $individualGift['Gift_Data.Appeal']);

    // It should run again without error.
    $this->runAuditor($this->getBatchFile('groundswell'));
  }

  /**
   * Batch.diagnose finds the deposit's file from the batch name.
   *
   * @throws \CRM_Core_Exception
   */
  public function testDiagnoseFindsDepositFile(): void {
    $this->runAuditBatch('', $this->getBatchFile('groundswell'));
    $diagnosis = Batch::diagnose(FALSE)
      ->addWhere('name', '=', $this->getBatchName('groundswell'))
      ->setIncomingDirectory($this->auditFileBaseDirectory)
      ->setIsAlwaysCompareFile(TRUE)
      ->execute()->single();
    $this->assertEquals([$this->getBatchFile('groundswell')], $diagnosis['file_check']['files'], print_r($diagnosis, TRUE));
  }

  /**
   * Tests a hopefully temporary situation where Digital Mailbox puts partner_name into full name.
   *
   * This has been raised with Chariot & when fixed the test can be removed along with the handling.
   *
   * @throws \CRM_Core_Exception
   */
  public function testDigitalMailboxPartnerNameHandling(): void {
    $this->runAuditBatch('', $this->getBatchFile('digital_mailbox'));
    $contributions = Contribution::get(FALSE)
      ->setSelect(['*', 'contact_id.display_name', 'payment_instrument_id:name'])
      ->addWhere('contribution_settlement.settlement_batch_reference', '=', $this->getBatchName('digital_mailbox'))
      ->addOrderBy('id', 'ASC')
      ->execute();
    $this->assertCount(4, $contributions);

    $this->assertEquals('Mickey Mouse & Donald McTest CHARITABLE FUND', $contributions->first()['contact_id.display_name']);

    $contributionSofts = ContributionSoft::get(FALSE)
      ->addWhere('contribution_id', 'IN', $contributions->column('id'))
      ->addWhere('soft_credit_type_id:name', '=', 'donor-advised_fund')
      ->setSelect(['*', 'contact_id.Partner.Partner', 'contact_id.display_name', 'contact_id.first_name', 'contact_id.last_name', 'contribution_id.trxn_id'])
      ->execute()->indexBy('contribution_id.trxn_id');
    $contributionSoft = $contributionSofts['CHARIOT donation_123'];
    $this->assertEquals('Donald', $contributionSoft['contact_id.first_name']);
    $this->assertEquals('McTest', $contributionSoft['contact_id.last_name']);
    $this->assertEquals('Donald McTest', $contributionSoft['contact_id.display_name']);
    $this->assertEquals('Mickey Mouse', $contributionSoft['contact_id.Partner.Partner']);

    $second = $contributionSofts['CHARIOT donation_234'];
    $this->assertEquals('Mickey', $second['contact_id.first_name']);
    $this->assertEquals('Mouse', $second['contact_id.last_name']);
    $this->assertEquals('Mickey Mouse', $second['contact_id.display_name']);
    $this->assertEquals('Minnie Mouse', $second['contact_id.Partner.Partner']);

    $second = $contributionSofts['CHARIOT donation_345'];
    $this->assertEquals('Donald', $second['contact_id.first_name']);
    $this->assertEquals('Mouse', $second['contact_id.last_name']);
    $this->assertEquals('Donald Mouse', $second['contact_id.display_name']);
    $this->assertEquals('Daisy Mouse', $second['contact_id.Partner.Partner']);

    $second = $contributionSofts['CHARIOT donation_456'];
    $this->assertEquals('Ronald', $second['contact_id.first_name']);
    $this->assertEquals('Mouse', $second['contact_id.last_name']);
    $this->assertEquals('Ronald Mouse', $second['contact_id.display_name']);
    $this->assertEquals('Hamburger Mouse', $second['contact_id.Partner.Partner']);
  }

  /**
   * The appeal is taken from utm_campaign or wmf_campaign on the DAFpay url, if present.
   *
   * @throws \CRM_Core_Exception
   */
  public function testDafPayUrlAppeal(): void {
    $this->runAuditBatch('', $this->getBatchFile('digital_mailbox'));
    $contributions = Contribution::get(FALSE)
      ->setSelect(['trxn_id', 'Gift_Data.Appeal', 'Gift_Data.Channel'])
      ->addWhere('contribution_settlement.settlement_batch_reference', '=', $this->getBatchName('digital_mailbox'))
      ->execute()->indexBy('trxn_id');
    $this->assertEquals('DAF25', $contributions['CHARIOT donation_234']['Gift_Data.Appeal']);
    $this->assertEquals('Direct Mail', $contributions['CHARIOT donation_234']['Gift_Data.Channel']);
    $this->assertEquals('DAF26', $contributions['CHARIOT donation_345']['Gift_Data.Appeal']);
    // An invalid channel is dropped & logged.
    $this->assertEquals('Other Offline', $contributions['CHARIOT donation_345']['Gift_Data.Channel']);
    $this->assertLoggedWarningThatContains("Invalid channel 'Nonsense' in DAFpay url for donation_345");
    $this->assertEquals('White Mail', $contributions['CHARIOT donation_123']['Gift_Data.Appeal']);
    // Existing appeals are matched case-insensitively.
    $this->assertEquals('White Mail', $contributions['CHARIOT donation_456']['Gift_Data.Appeal']);
  }

  public function testFidelityFullNameHandling(): void {
    $this->runAuditBatch('', $this->getBatchFile('fidelity'));
    $contributions = Contribution::get(FALSE)
      ->setSelect(['*', 'contact_id.display_name', 'payment_instrument_id:name'])
      ->addWhere('contribution_settlement.settlement_batch_reference', '=', $this->getBatchName('fidelity'))
      ->addOrderBy('id', 'ASC')
      ->execute();
    $this->assertCount(3, $contributions);
    $contribution = $contributions->first();
    $this->assertEquals('The Firm', $contribution['contact_id.display_name']);
    $this->assertEquals('ACH', $contribution['payment_instrument_id:name']);
    $contributionSoft = ContributionSoft::get(FALSE)
      ->addWhere('contribution_id', '=', $contribution['id'])
      ->addWhere('soft_credit_type_id:name', '=', 'donor-advised_fund')
      ->setSelect(['*', 'contact_id.display_name', 'contact_id.first_name', 'contact_id.last_name', 'contact_id.address_primary.country_id:abbr', 'contact_id.address_primary.state_province_id:abbr'])
      ->execute()->single();
    $this->assertEquals('Marge', $contributionSoft['contact_id.first_name']);
    $this->assertEquals('Mouse', $contributionSoft['contact_id.last_name']);
    $this->assertEquals('Marge Mouse', $contributionSoft['contact_id.display_name']);
    $this->assertEquals('US', $contributionSoft['contact_id.address_primary.country_id:abbr']);
    $this->assertEquals('CA', $contributionSoft['contact_id.address_primary.state_province_id:abbr']);
  }

  /**
   * Test that when 2 existing organizations look likely we use selection methods
   * like address.
   *
   * @return void
   * @throws \CRM_Core_Exception
   */
  public function testFidelityOrganizationExistingMatch(): void {
    $this->createOrganization(['organization_name' => 'Existing Duplicate Org']);
    $this->createOrganization(['organization_name' => 'Existing Duplicate Org', 'address_primary.street_address' => '10 Downing St']);
    $this->runAuditBatch('', $this->getBatchFile('fidelity'));
    $contribution = Contribution::get(FALSE)
      ->setSelect(['*', 'contact_id.display_name', 'payment_instrument_id:name'])
      ->addWhere('contribution_settlement.settlement_batch_reference', '=', $this->getBatchName('fidelity'))
      ->addWhere('contact_id.display_name', '=', 'Existing Duplicate Org')
      ->execute()->single();

    $contributionSoft = ContributionSoft::get(FALSE)
      ->addWhere('contribution_id', '=', $contribution['id'])
      ->addWhere('soft_credit_type_id:name', '=', 'donor-advised_fund')
      ->setSelect(['*', 'contact_id.display_name', 'contact_id.first_name', 'contact_id.last_name'])
      ->execute()->single();
    $this->assertEquals('Lisa', $contributionSoft['contact_id.first_name']);
    $this->assertEquals('Mouse', $contributionSoft['contact_id.last_name']);
    $this->assertEquals('Lisa Mouse', $contributionSoft['contact_id.display_name']);
  }

  /**
   * Test an anonymous DAF goes against the anonymous individual not an org.
   *
   * @return void
   * @throws \CRM_Core_Exception
   */
  public function testFidelityOrganizationAnonymous(): void {
    $this->runAuditBatch('', $this->getBatchFile('fidelity'));
    $contribution = Contribution::get(FALSE)
      ->setSelect(['*', 'contact_id.display_name', 'payment_instrument_id:name'])
      ->addWhere('contribution_settlement.settlement_batch_reference', '=', $this->getBatchName('fidelity'))
      ->addWhere('contact_id.contact_type', '=', 'Individual')
      ->execute()->single();
    $this->assertEquals(Contact::getAnonymousContactID(), $contribution['contact_id']);
  }

  public function testPinkalooDAFFile(): void {
    $this->runAuditBatch('', $this->getBatchFile('pinkaloo'));
    $contribution = Contribution::get(FALSE)
      ->setSelect(['*', 'contribution_extra.*', 'payment_instrument_id:name'])
      ->addWhere('contribution_settlement.settlement_batch_reference', '=', 'chariot_01krysqhrtsdzva44bbaf37r4h_USD')
      ->addOrderBy('id', 'DESC')
      ->execute()->single();
    $this->assertEquals('Check', $contribution['payment_instrument_id:name']);
    $softCredit = ContributionSoft::get(FALSE)
      ->addWhere('contribution_id', '=', $contribution['id'])
      ->addSelect('soft_credit_type_id:name', 'contact_id.display_name', 'amount')
      ->execute()->indexBy('contact_id.display_name');
    $this->assertCount(2, $softCredit);
    $this->assertEquals('donor-advised_fund', $softCredit['Homer Simpson']['soft_credit_type_id:name']);
    $this->assertEquals('Banking Institution', $softCredit['Morgan Stanley GIFT']['soft_credit_type_id:name']);

    $this->assertLoggedInfoThatContains('endowment');
  }

  public function testBenevityFile(): void {
    // set up some duplicate organizations.
    $this->createTestEntity('Contact', ['organization_name' => 'Mouse'], 'mouse_1');
    $this->createTestEntity('Contact', ['organization_name' => 'Mouse'], 'mouse_2');

    $this->runAuditBatch('', $this->getBatchFile('benevity'),  $this->getBatchPrefix('benevity'));
    $contributions = (array) Contribution::get(FALSE)
      ->setSelect(['*', 'contribution_extra.*', 'payment_instrument_id:name', 'financial_type_id:name', 'Gift_Data.*'])
      ->addWhere('contribution_settlement.settlement_batch_reference', '=', $this->getBatchName('benevity'))
      ->addOrderBy('id')
      ->execute()->indexBy('trxn_id');
    // 3 individual gifts, 2 matching gifts, 1 fee row.
    $this->assertCount(6, $contributions);
    $this->assertEquals('Employee Giving', $contributions['CHARIOT donation_01krmexm00xcfaqg']['Gift_Data.Campaign']);
    $this->assertEquals('Workplace Giving', $contributions['CHARIOT donation_01krmexm00xcfaqg']['Gift_Data.Channel']);
    $this->assertEquals('Workplace Giving', $contributions['CHARIOT donation_01krmexm00xcfaqg_MATCHED']['Gift_Data.Channel']);
    $this->assertEquals('Matching Gift', $contributions['CHARIOT donation_01krmexm00xcfaqg_MATCHED']['Gift_Data.Campaign']);

    $contributionSoft = ContributionSoft::get(FALSE)
      ->addWhere('contribution_id', 'IN', \CRM_Utils_Array::collect('id', $contributions))
      ->addSelect('*', 'soft_credit_type_id:name', 'contact_id.display_name')
      ->execute()->indexBy('contact_id.display_name');
    $this->assertCount(5, $contributionSoft);
    $this->assertEquals('workplace', $contributionSoft['ABC']['soft_credit_type_id:name']);
    $this->assertEquals('matched_gift', $contributionSoft['Sara Mouse']['soft_credit_type_id:name']);

    // Check it runs again without error.
    $this->runAuditBatch('', $this->getBatchFile('benevity'));
  }

  public function testMatchingGiftSave(): void {
    $fields = MatchingGift::getFields(FALSE)->execute()->indexBy('name');
    $this->assertEquals('String', $fields['banking_institution']['data_type']);
  }

  public function createTransactionLog(array $row): void {}

  /**
   * @param string $directory
   * @param string $fileName
   *
   * @return array
   */
  public function getRows(string $directory, string $fileName): array {
    return [];
  }

  public function getBatchFile($batch): string {
    return $this->batches[$batch]['file'];
  }

  public function getBatchName($batch): string {
    return $this->batches[$batch]['name'];
  }

  public function getBatchPrefix($batch): string {
    return substr($this->batches[$batch]['name'], 0, -4);
  }

  public function getBatchNames(): array {
    $names = [];
    foreach ($this->batches as $batch) {
      $names[] = $batch['name'];
    }
    return $names;
  }

}
