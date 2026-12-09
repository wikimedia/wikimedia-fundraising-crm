<?php

namespace Civi\WMF;

use Civi\Api4\Address;
use Civi\Api4\Batch;
use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\ContributionSoft;
use Civi\Api4\DedupeRule;
use Civi\Api4\DedupeRuleGroup;
use Civi\Api4\GatewayAccount;
use Civi\Api4\GroupContact;
use Civi\Api4\Import;
use Civi\Api4\Relationship;
use Civi\Api4\UserJob;
use Civi\Core\Event\GenericHookEvent;
use Civi\Core\Exception\DBQueryException;
use Civi\Test;
use Civi\Test\HeadlessInterface;
use Civi\Core\HookInterface;
use Civi\WMFEnvironmentTrait;
use PHPUnit\Framework\TestCase;

/**
 * Import tests for WMF user cases.
 *
 * Tips:
 *  - With HookInterface, you may implement CiviCRM hooks directly in the test
 * class. Simply create corresponding functions (e.g. "hook_civicrm_post(...)"
 * or similar).
 *
 * @group headless
 */
class ImportTest extends TestCase implements HeadlessInterface, HookInterface {

  use Test\EntityTrait;
  use Test\Api3TestTrait;
  use WMFEnvironmentTrait;

  /**
   * @var int
   */
  protected int $userJobID;

  /**
   * @var \CRM_Import_Controller
   */
  private \CRM_Import_Controller $formController;

  /**
   * @var bool
   */
  private bool $wasDebugEnabled;

  public function setUp(): void {
    $this->wasDebugEnabled = (bool)\Civi::settings()->get('debug_enabled');
    // Temporariliy disable debug to make these tests run faster. Core
    // import code needs to flush all entities, and with debug enabled
    // we always have to scan all the afform directories.
    \Civi::settings()->set('debug_enabled', FALSE);
    Contact::save(FALSE)
      ->setMatch(['organization_name', 'contact_type'])
      ->addRecord([
        'organization_name' => 'Fidelity Charitable Gift Fund',
        'is_deleted' => FALSE,
        'contact_type' => 'Organization',
      ])
      ->execute();
    DedupeRuleGroup::save(FALSE)
      ->addRecord([
        'contact_type' => 'Organization',
        'title' => 'Organization name & address',
        'threshold' => 10,
        'used' => 'General',
        'name' => 'OrganizationNameAddress',
      ])
      ->setMatch(['name'])->execute();
    DedupeRule::save(FALSE)
      ->addRecord([
        'dedupe_rule_group_id.name' => 'OrganizationNameAddress',
        'rule_table' => 'civicrm_contact',
        'rule_field' => 'organization_name',
        'rule_weight' => 5,
      ])
      ->setMatch(['dedupe_rule_group_id', 'rule_table', 'rule_field'])
      ->execute();
    DedupeRule::save(FALSE)
      ->addRecord([
        'dedupe_rule_group_id.name' => 'OrganizationNameAddress',
        'rule_table' => 'civicrm_address',
        'rule_field' => 'street_address',
        'rule_weight' => 5,
      ])
      ->setMatch(['dedupe_rule_group_id', 'rule_table', 'rule_field'])
      ->execute();

    DedupeRuleGroup::save(FALSE)
      ->addRecord([
        'contact_type' => 'Individual',
        'title' => 'Individual name & address',
        'threshold' => 15,
        'used' => 'General',
        'name' => 'IndividualNameAddress',
      ])
      ->setMatch(['name'])->execute();
    DedupeRule::save(FALSE)
      ->addRecord([
        'dedupe_rule_group_id.name' => 'IndividualNameAddress',
        'rule_table' => 'civicrm_contact',
        'rule_field' => 'first_name',
        'rule_weight' => 5,
      ])
      ->setMatch(['dedupe_rule_group_id', 'rule_table', 'rule_field'])
      ->execute();
    DedupeRule::save(FALSE)
      ->addRecord([
        'dedupe_rule_group_id.name' => 'IndividualNameAddress',
        'rule_table' => 'civicrm_contact',
        'rule_field' => 'last_name',
        'rule_weight' => 5,
      ])
      ->setMatch(['dedupe_rule_group_id', 'rule_table', 'rule_field'])
      ->execute();
    DedupeRule::save(FALSE)
      ->addRecord([
        'dedupe_rule_group_id.name' => 'IndividualNameAddress',
        'rule_table' => 'civicrm_address',
        'rule_field' => 'street_address',
        'rule_weight' => 5,
      ])
      ->setMatch(['dedupe_rule_group_id', 'rule_table', 'rule_field'])
      ->execute();
    parent::setUp();
  }

  /**
   * @return array
   */
  public function importBenevityFile(string $batchNumber = '1234'): array {
    $template = (require __DIR__ . '/../../../../managed/UserJobBenevityEndowment.mgd.php')[0]['params']['values']['metadata'];
    foreach ($template['import_mappings'] as &$mapping) {
      if ($mapping['name'] === 'Contribution.Gift_Information.import_batch_number') {
        // Imitate staff filling in the batch number.
        $mapping['default_value'] = $batchNumber;
      }
    }
    unset($mapping);
    return $this->importCSV('benevity.csv', $template['import_mappings'], [
      'dateFormats' => \CRM_Utils_Date::DATE_yyyy_mm_dd,
    ], $template['entity_configuration']);
  }

  /**
   * @param int|string $column
   *
   * @return string
   */
  public function getFieldName(int|string $column): string {
    $fieldName = substr(str_replace('.', '__', strtolower($column)), 0, 64);
    return $fieldName;
  }

  /**
   * Clean up after test.
   *
   * @throws DBQueryException
   * @throws \CRM_Core_Exception
   */
  protected function tearDown(): void {
    UserJob::delete(FALSE)->addWhere('metadata', 'LIKE', '%civicrm_tmp_d_wmf_import%')->execute();
    \CRM_Core_DAO::executeQuery('DROP TABLE IF EXISTS civicrm_tmp_d_wmf_import');
    \Civi::cache('metadata')->delete('civiimport_table_fieldscivicrm_tmp_d_wmf_import');
    if ($this->userJobID) {
      UserJob::delete(FALSE)->addWhere('id', '=', $this->userJobID)->execute();
    }
    Batch::delete(FALSE)->addWhere('name', 'LIKE', '%wire_batch_%')->execute();
    Batch::delete(FALSE)->addWhere('name', 'LIKE', '%FIDELITY INVESTMGrantPaymt%')->execute();
    Contribution::delete(FALSE)->addWhere('trxn_id', 'IN', ['1000000001', '1000000004'])->execute();
    $this->cleanupContact(['organization_name' => 'Endowmouse Family Fund']);
    $this->cleanupContact(['organization_name' => 'Endowduck Fund']);
    $this->cleanupContact(['display_name' => 'Patty Endowmouse']);
    $this->cleanupContact(['organization_name' => 'Nice Family Fund']);
    $this->cleanupContact(['organization_name' => 'Kind Family Charitable Fund']);
    $this->cleanupContact(['organization_name' => 'Generous Family Fund']);
    $this->cleanupContact(['organization_name' => 'Anonymous Fidelity Donor Advised Fund']);
    $this->cleanupContact(['display_name' => 'Pluto']);
    $this->cleanupContact(['display_name' => 'Hewey Duck']);
    $this->cleanupContact(['display_name' => 'Minnie Mouse']);
    $this->cleanupContact(['display_name' => 'Mickey Mouse Inc']);
    $this->cleanupContact(['display_name' => 'Donald Duck Inc']);
    $this->cleanupContact(['display_name' => 'Goofy Inc']);
    $this->cleanupContact(['display_name' => 'Uncle Scrooge Inc']);
    $this->cleanupContact(['display_name' => 'uncle@duck.org']);

    Address::delete(FALSE)
      ->addWhere('contact_id.last_name', '=', 'Anonymous')
      ->addWhere('contact_id.first_name', '=', 'Anonymous')->execute();

    Contribution::delete(FALSE)->addWhere('contact_id.nick_name', '=', 'Trading Name')->execute();
    Contribution::delete(FALSE)->addWhere('contact_id.organization_name', '=', 'Trading Name')->execute();
    Contribution::delete(FALSE)->addWhere('contact_id.last_name', '=', 'Doe')->execute();
    Contribution::delete(FALSE)->addWhere('check_number', '=', 123456)->execute();
    Contribution::delete(FALSE)->addWhere('total_amount', '=', 321.99)->execute();
    Contribution::delete(FALSE)->addWhere('trxn_id', '=', 'ach trxn-SNUFFLE')->execute();
    Contribution::delete(FALSE)->addWhere('trxn_id', '=', 'ach trxn-ARF')->execute();

    Contact::delete(FALSE)->addWhere('nick_name', '=', 'Trading Name')->setUseTrash(FALSE)->execute();
    Contact::delete(FALSE)->addWhere('organization_name', '=', 'Trading Name')->setUseTrash(FALSE)->execute();

    Contact::delete(FALSE)
      ->addWhere('first_name', '=', 'Jane')
      ->addWhere('last_name', '=', 'Doe')
      ->setUseTrash(FALSE)->execute();
    // Registering them all in ids['Contact'] is where the core helpers are going so
    // is preferred - we should migrate the rest over.
    \Civi::settings()->set('debug_enabled', $this->wasDebugEnabled);
    parent::tearDown();
    unset(\Civi::$statics['wmf_contact']);
  }

  /**
   * Test importing an organization with an individual being soft credited.
   *
   * We are looking to see that
   *
   * 1) the organization can be found based on a nick_name look up
   * 2) the contact can be found based on first name & last name match + relationship
   * 3) the contribution source is populated.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportOrganizationWithRelated(): void {
    $data = $this->setupImport();

    $this->createTestEntity('Contact', ['contact_type' => 'Organization', 'organization_name' => 'Long legal name', 'nick_name' => 'Trading Name'], 'organization');
    // Create 2 'Jane Doe' contacts - we test it finds the second one, who has an employer relationship.
    $this->createTestEntity('Contact', ['contact_type' => 'Individual', 'first_name' => 'Jane', 'last_name' => 'Doe'], 'jane_main');
    $this->createTestEntity('Contact', ['contact_type' => 'Individual', 'first_name' => 'Jane', 'last_name' => 'Doe', 'employer_id' => $this->ids['Contact']['organization']], 'jane_soft_credit');

    $this->runImport($data);
    $contribution = Contribution::get()->addWhere('contact_id', '=', $this->ids['Contact']['organization'])->addSelect(
      'contribution_extra.gateway',
      'contribution_extra.no_thank_you',
      'source'
    )->execute()->single();

    $this->assertEquals('USD 50.00', $contribution['source']);
    $this->assertEquals('bankcheck', $contribution['contribution_extra.gateway']);
    $this->assertEquals('Sent by portal (matching gift/ workplace giving)', $contribution['contribution_extra.no_thank_you']);

    $softCredits = ContributionSoft::get()->addWhere('contribution_id', '=', $contribution['id'])->execute();
    $this->assertCount(1, $softCredits);
    $softCredit = $softCredits->first();
    $this->assertEquals($this->ids['Contact']['jane_soft_credit'], $softCredit['contact_id']);
  }

  /**
   * Test importing an organization with the soft credit individual being a previous soft creditor.
   *
   * We are looking to see that
   *
   * 1) the organization can be found based on an organization_name look up
   * 2) the contact can be found based on first name & last name match + soft credit
   * 3) the relationship is created.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportOrganizationWithSoftCredit(): void {
    $data = $this->setupImport();

    $contributionID = $this->createSoftCreditConnectedContacts();

    $this->runImport($data);
    $contribution = Contribution::get()->addWhere('contact_id', '=', $this->ids['Organization'])
      ->addWhere('id', '>', $contributionID)
      ->addSelect(
        'contribution_extra.gateway',
        'source'
      )->execute()->first();

    $softCredits = ContributionSoft::get()->addWhere('contribution_id', '=', $contribution['id'])->execute();
    $this->assertCount(1, $softCredits);
    $softCredit = $softCredits->first();
    $this->assertEquals($this->ids['Contact']['has_soft_credit'], $softCredit['contact_id']);
    // Creating the soft credit should have created a relationship.
    $relationship = Relationship::get()->addWhere('contact_id_a', '=', $this->ids['Contact']['has_soft_credit'])->execute()->first();
    $this->assertEquals($this->ids['Organization'], $relationship['contact_id_b']);
  }

  /**
   * Test duplicates are not imported.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportDuplicates(): void {
    $data = $this->setupImport(['Contribution.contribution_extra.gateway_txn_id' => '123']);
    $this->fillImportRow($data);
    $this->createSoftCreditConnectedContacts();
    $this->runImport($data);
    $import = (array) Import::get($this->userJobID)->setSelect(['_status_message', '_status'])->execute();
    $this->assertEquals('soft_credit_imported', $import[0]['_status'], $import[0]['_status_message']);
    $this->assertEquals('ERROR', $import[1]['_status']);
  }

  /**
   * Test that a new contact is
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportDuplicateContactMatches(): void {
    $this->createIndividual(['email_primary.email' => 'jane@example.com']);
    $this->createIndividual(['email_primary.email' => 'jane@example.com'], 'duplicate');
    $data = $this->setupImport(['Contact.organization_name' => '', 'Contribution.contact_id' => '']);
    $this->runImport($data, 'Individual', 'save');
    $import = (array) Import::get($this->userJobID)
      ->setSelect(['_status_message', '_status'])
      ->execute();
    $this->assertEquals('soft_credit_imported', $import[0]['_status'], 'maybe our hack/patch got lost? ' . $import[0]['_status_message']);
    $contacts = GroupContact::get(FALSE)
      ->addWhere('contact_id', 'IN', $this->ids['Contact'])
      ->addWhere('group_id:name', '=', 'imported_duplicates')
      ->addWhere('status', '=', 'Added')
      ->execute();
    $this->assertCount(1, $contacts);
  }

  /**
   * @throws \CRM_Core_Exception
   */
  public function testIDUsedIfPresent(): void {
    $this->createOrganization();
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'employer_id' => $this->ids['Contact']['organization'],
    ], 'individual_1');
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'employer_id' => $this->ids['Contact']['organization'],
    ], 'individual_2');
    $data = $this->setupImport(['SoftCreditContact.id' => '']);
    $this->fillImportRow($data);
    $this->runImport($data);
    $import = (array) Import::get($this->userJobID)->setSelect(['_status'])->execute();
    // Soft credit will be for lower contact id
    $this->assertEquals('soft_credit_imported', $import[0]['_status']);
    $softCredits = ContributionSoft::get(FALSE)->addWhere('contact_id', '=', $this->ids['Contact']['individual_1'])->execute()->count();
    $this->assertEquals(2, $softCredits);

    // Re-run with the contact ID specified
    $data = $this->setupImport(['SoftCreditContact.id' => $this->ids['Contact']['individual_2']]);
    $this->fillImportRow($data);
    $this->runImport($data);
    $import = (array) Import::get($this->userJobID)->setSelect(['_status_message', '_status'])->execute();
    $this->assertEquals('soft_credit_imported', $import[0]['_status'], $import[0]['_status_message']);
    $softCredits = ContributionSoft::get(FALSE)->addWhere('contact_id', '=', $this->ids['Contact']['individual_2'])->execute()->count();
    $this->assertEquals(2, $softCredits);
  }

  /**
   * Test duplicates are imported for organizations.
   *
   * This reflects the likelihood that the check for one
   * organization could have been broken down into many rows with many spft credits.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportDuplicateOrganizationChecks(): void {
    $this->createOrganization();
    $data = $this->setupImport(['Contribution.contribution_extra.gateway_txn_id' => '', 'Contribution.check_number' => 123456]);
    $this->fillImportRow($data);
    $this->runImport($data);
    $import = (array) Import::get($this->userJobID)->setSelect(['_status_message', '_status'])->execute();
    $this->assertEquals('soft_credit_imported', $import[0]['_status']);
  }

  /**
   * Test duplicates are imported for Anonymous + check_number.
   *
   * This is because a check from an organization might be divided between
   * many individuals, more than one of whom could be anonymous.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportDuplicateAnonymous(): void {
    $this->imitateAdminUser();
    $this->createOrganization();
    $this->ensureAnonymousUserExists();
    $data = $this->setupImport(['Contribution.contribution_extra.gateway_txn_id' => '', 'Contact.email_primary.email' => '', 'Contribution.check_number' => 123456, 'Contact.first_name' => 'Anonymous', 'Contact.last_name' => 'Anonymous']);
    $this->fillImportRow($data);
    $this->runImport($data, 'Individual');
    $import = (array) Import::get($this->userJobID)->setSelect(['_status_message', '_status'])->execute();
    $this->assertEquals('soft_credit_imported', $import[0]['_status']);
  }


  /**
   * Test that an anonymous import is mapped to the standard anonymous contact and not a duplicate.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportToAnonymous(): void {
    $this->imitateAdminUser();
    $this->ensureAnonymousUserExists();
    $anonymousID = \Civi\WMFHelper\Contact::getAnonymousContactID();

    $data = [
      'Contribution.financial_type_id' => 'Donation',
      'Contribution.total_amount' => 321.99,
      'Contact.first_name' => 'Anonymous',
      'Contact.last_name' => 'Anonymous',
      'Contribution.receive_date' => '2024-01-31 00:00:00',
    ];

    $this->createImportTable($data);
    $this->runImport($data, 'Individual', 'save', FALSE);

    $contributions = Contribution::get()
      ->addWhere('total_amount', '=', 321.99)
      ->addWhere('receive_date', '=', '2024-01-31 00:00:00')
      ->addWhere('contact_id', '=', $anonymousID)
      ->execute();

    $this->assertCount(1, $contributions);
  }

  /**
   * Test importing an organization doing an id based lookup.
   *
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportOrganizationUsingID(): void {
    $this->imitateAdminUser();
    $this->createOrganization();
    $data = [
      'Contribution.financial_type_id' => 'Donation',
      'Contribution.total_amount' => 50,
      'Contribution.contact_id' => $this->ids['Organization'],
      'Contact.first_name' => 'Jane',
      'Contact.last_name' => 'Doe',
      'Contact.email_primary.email' => 'jane@example.com',
    ];
    $this->createImportTable($data);
    $this->runImport($data);
    $contributions = Contribution::get()->addWhere('contact_id', '=', $this->ids['Organization'])->execute();
    $this->assertCount(1, $contributions);
  }

  /**
   * Test importing an individual with the soft credit organization being a previous soft creditor.
   *
   * We are looking to see that
   *
   * 1) the organization can be found based on an organization_name look up
   * 2) the contact can be found based on first name & last name match + soft credit
   * 3) the relationship is created.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportIndividualWithSoftCredit(): void {
    $data = $this->setupImport(['Contact.email_primary.email' => '']);

    $contributionID = $this->createSoftCreditConnectedContacts();

    $this->runImport($data, 'Individual');
    // The contacts have 2 contributions with soft credits - use greater than filter
    // to exclude the one that already existed.
    $contribution = Contribution::get()->addWhere('contact_id', '=', $this->ids['Contact']['has_soft_credit'])
      ->addWhere('id', '>', $contributionID)
      ->addSelect(
        'contribution_extra.gateway',
        'source'
      )->execute()->first();

    $softCredits = ContributionSoft::get()->addWhere('contribution_id', '=', $contribution['id'])->execute();
    $this->assertCount(1, $softCredits);
    $softCredit = $softCredits->first();
    $this->assertEquals($this->ids['Organization'], $softCredit['contact_id']);
    // Creating the soft credit should have created a relationship.
    $relationship = Relationship::get()->addWhere('contact_id_a', '=', $this->ids['Contact']['has_soft_credit'])->execute()->first();
    $this->assertEquals($this->ids['Organization'], $relationship['contact_id_b']);
  }

  /**
   * Test that we can handling imports in non USD.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportFullName(): void {
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'full_name' => 'Jane Doe',
    ], 'individual_1');
    $data = $this->setupImport([
      'Contribution.trxn_id' => 'abc',
      'Contact.full_name' => 'Jane Doe',
      'Contribution.total_amount' => '50',
      'Contact.organization_name' => '',
      'Contact.first_name' => '',
      'Contact.last_name' => '',
    ]);

    $this->runImport($data, 'Individual');
    // The contacts have 2 contributions with soft credits - use greater than filter
    // to exclude the one that already existed.
    $contribution = Contribution::get()
      ->addWhere('trxn_id', '=', 'abc')
      ->addSelect(
        'custom.*',
        'source',
        'total_amount'
      )->execute()->first();
  }

  /**
   * Test that we can handling imports in non USD.
   *
   * @throws \CRM_Core_Exception
   */
  public function testCurrencySetsSource(): void {
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'email_primary.email' => 'jane@example.com',
    ], 'individual_1');
    $data = $this->setupImport([
      'Contribution.trxn_id' => 'abc',
      'Contribution.contribution_extra.original_currency' => 'PLN',
      'Contribution.contribution_extra.original_amount' => '200',
      'Contribution.total_amount' => '50',
      'Contact.organization_name' => '',
    ]);

    $this->runImport($data, 'Individual');
    // The contacts have 2 contributions with soft credits - use greater than filter
    // to exclude the one that already existed.
    $contribution = Contribution::get()
      ->addWhere('trxn_id', '=', 'abc')
      ->addSelect(
        'custom.*',
        'source',
        'total_amount'
      )->execute()->first();
    $this->assertEquals('PLN 200.00', $contribution['source']);
    $this->assertEquals(50, $contribution['total_amount']);
  }

  /**
   * Test that we can handling imports in non USD when the USD is not specified.
   *
   * @throws \CRM_Core_Exception
   */
  public function testCurrencyConversion(): void {
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'email_primary.email' => 'jane@example.com',
    ], 'individual_1');
    $data = $this->setupImport([
      'Contribution.trxn_id' => 'abc',
      'Contribution.contribution_extra.original_currency' => 'PLN',
      'Contribution.contribution_extra.original_amount' => '200',
      'Contact.organization_name' => '',
      'Contribution.total_amount' => '',
    ]);

    $this->setExchangeRate('PLN', .25);
    $this->runImport($data, 'Individual');
    // The contacts have 2 contributions with soft credits - use greater than filter
    // to exclude the one that already existed.
    $contribution = Contribution::get()
      ->addWhere('trxn_id', '=', 'abc')
      ->addSelect(
        'custom.*',
        'source',
        'total_amount'
      )->execute()->first();
    $this->assertEquals('PLN 200.00', $contribution['source']);
    $this->assertEquals(50, $contribution['total_amount']);
  }

  /**
   * A contribution import row carrying a settlement batch reference and a
   * recognised gateway_account should have the reference fixed up to
   * combine the account name, the raw reference and the currency - but no
   * Batch record is created or touched by this at all.
   *
   * @throws \CRM_Core_Exception
   */
  public function testSettlementBatchReferenceFixedUpWithGatewayAccount(): void {
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'email_primary.email' => 'jane.settlement@example.com',
    ], 'individual_1');

    $data = $this->setupImport([
      'Contribution.invoice_id' => 'settle1',
      'Contribution.contribution_extra.gateway_account' => 'wire',
      'Contribution.contribution_settlement.settlement_batch_reference' => '123',
      'Contribution.total_amount' => '45',
      'Contribution.contact_id' => $this->ids['Contact']['individual_1'],
    ]);
    $this->runImport($data, 'Individual');

    $contribution = Contribution::get(FALSE)
      ->addWhere('invoice_id', '=', 'settle1')
      ->addSelect('contribution_settlement.settlement_batch_reference', 'contribution_settlement.settlement_currency')
      ->execute()->single();
    $this->assertEquals('wire_123_USD', $contribution['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals('USD', $contribution['contribution_settlement.settlement_currency']);
  }

  /**
   * settled_donation_amount defaults from the contribution's own
   * total_amount, and settled_fee_amount defaults to 0, when a recognised
   * gateway_account fixes up the settlement reference - there's no other
   * source for these on a plain contribution import.
   *
   * settled_net_amount isn't set directly - it's the calculated
   * "settled_net_amount" field (see FinanceBatchReferenceSpecProvider),
   * derived from settled_donation_amount and settled_fee_amount, so it's
   * asserted here too as a check that the calculation reads back correctly
   * from what this import actually stored.
   *
   * Uses a total_amount distinct from other fixtures in this file, and
   * asserts against that same variable rather than a re-typed literal, so
   * the test can't coincidentally pass regardless of what
   * fillSettledAmounts() actually does with it.
   *
   * @throws \CRM_Core_Exception
   */
  public function testSettledAmountsDefaultedFromTotalAmount(): void {
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'email_primary.email' => 'jane.settledamounts@example.com',
    ], 'individual_1');
    $totalAmount = '187.34';

    $data = $this->setupImport([
      'Contribution.invoice_id' => 'settledamounts1',
      'Contribution.contribution_extra.gateway_account' => 'wire',
      'Contribution.contribution_settlement.settlement_batch_reference' => '456',
      'Contribution.total_amount' => $totalAmount,
      'Contribution.contact_id' => $this->ids['Contact']['individual_1'],
    ]);
    $this->runImport($data, 'Individual');

    $contribution = Contribution::get(FALSE)
      ->addWhere('invoice_id', '=', 'settledamounts1')
      ->addSelect(
        'contribution_settlement.settled_donation_amount',
        'contribution_settlement.settled_fee_amount',
        'settled_net_amount'
      )
      ->execute()->single();
    $this->assertEquals($totalAmount, $contribution['contribution_settlement.settled_donation_amount']);
    $this->assertEquals('0', $contribution['contribution_settlement.settled_fee_amount']);
    $this->assertEquals($totalAmount, $contribution['settled_net_amount']);
  }

  /**
   * When an import (e.g. Engage's individual-gift import, which has its own
   * "Fee Amount" column) maps a fee onto the core fee_amount field,
   * settled_fee_amount should default from it rather than to a flat 0 -
   * otherwise the batch export shows no fee despite one being recorded.
   *
   * fee_amount is positive, settled_fee_amount is the negative-sign
   * convention for the same fee - see fillSettledAmounts().
   *
   * @throws \CRM_Core_Exception
   */
  public function testSettledFeeAmountDefaultedFromFeeAmount(): void {
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'email_primary.email' => 'jane.settledfee@example.com',
    ], 'individual_1');
    $totalAmount = '100';
    $feeAmount = '2.50';

    $data = $this->setupImport([
      'Contribution.invoice_id' => 'settledfee1',
      'Contribution.contribution_extra.gateway_account' => 'wire',
      'Contribution.contribution_settlement.settlement_batch_reference' => '456',
      'Contribution.total_amount' => $totalAmount,
      'Contribution.fee_amount' => $feeAmount,
      'Contribution.contact_id' => $this->ids['Contact']['individual_1'],
    ]);
    $this->runImport($data, 'Individual');

    $contribution = Contribution::get(FALSE)
      ->addWhere('invoice_id', '=', 'settledfee1')
      ->addSelect('contribution_settlement.settled_fee_amount')
      ->execute()->single();
    $this->assertEquals('-' . $feeAmount, $contribution['contribution_settlement.settled_fee_amount']);
  }

  /**
   * Engage international checks settle in the original currency, so the batch
   * reference, settlement currency & settled amount come from it, not USD.
   *
   * @throws \CRM_Core_Exception
   */
  public function testEngageSettlesInOriginalCurrency(): void {
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'email_primary.email' => 'jane.engage@example.com',
    ], 'individual_1');
    $data = $this->setupImport([
      'Contribution.invoice_id' => 'engageaud1',
      'Contribution.contribution_extra.gateway_account' => 'engage',
      'Contribution.contribution_settlement.settlement_batch_reference' => '400630',
      'Contribution.contribution_extra.original_currency' => 'AUD',
      'Contribution.contribution_extra.original_amount' => '100',
      'Contribution.total_amount' => '',
      'Contribution.contact_id' => $this->ids['Contact']['individual_1'],
    ]);
    $this->setExchangeRate('AUD', .5);
    $this->runImport($data, 'Individual');

    $contribution = Contribution::get(FALSE)
      ->addWhere('invoice_id', '=', 'engageaud1')
      ->addSelect('total_amount', 'contribution_settlement.settlement_batch_reference', 'contribution_settlement.settlement_currency', 'contribution_settlement.settled_donation_amount')
      ->execute()->single();
    $this->assertEquals('engage_400630_AUD', $contribution['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals('AUD', $contribution['contribution_settlement.settlement_currency']);
    $this->assertEquals(100, $contribution['contribution_settlement.settled_donation_amount']);
    $this->assertEquals(50, $contribution['total_amount']);
  }

  /**
   * Picking a specific gateway account (rather than a plain gateway) is
   * enough on its own to derive the base gateway (backfilled onto the
   * contribution) as well as the identifier used to fix up the reference.
   *
   * @throws \CRM_Core_Exception
   */
  public function testSettlementBatchDerivesGatewayFromGatewayAccount(): void {
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'email_primary.email' => 'jane.endowment@example.com',
    ], 'individual_1');
    $inputReference = 'wire_batch_123';

    $data = $this->setupImport([
      'Contribution.contribution_extra.gateway_txn_id' => 'settle_endow',
      'Contribution.contribution_extra.gateway_account' => 'wireendowment',
      'Contribution.contribution_settlement.settlement_batch_reference' => $inputReference,
      'Contribution.contribution_settlement.settled_donation_amount' => '45',
      'Contribution.total_amount' => '45',
      'Contribution.contact_id' => $this->ids['Contact']['individual_1'],
    ]);
    $this->runImport($data, 'Individual');

    $contribution = Contribution::get(FALSE)
      ->addWhere('trxn_id', 'LIKE', '%settle_endow%')
      ->addSelect('contribution_extra.gateway', 'contribution_settlement.settlement_batch_reference')
      ->execute()->single();
    $this->assertEquals('wire', $contribution['contribution_extra.gateway']);
    $this->assertEquals('wireendowment_' . $inputReference . '_USD', $contribution['contribution_settlement.settlement_batch_reference']);
  }

  /**
   * A gateway account is required to create a contribution - a plain
   * contribution_extra.gateway is not enough.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportFailsWithoutGatewayAccount(): void {
    $this->assertImportFailsForGatewayValues(['Contribution.contribution_extra.gateway' => 'adyen'], 'A recognised gateway account is required');
  }

  /**
   * An unrecognised gateway_account (not a real GatewayAccount.name) fails the row.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportFailsWithUnrecognisedGatewayAccount(): void {
    $this->assertImportFailsForGatewayValues([
      'Contribution.contribution_extra.gateway' => 'adyen',
      'Contribution.contribution_extra.gateway_account' => 'not_a_real_account',
    ], 'A recognised gateway account is required');
  }

  /**
   * Import a single row with the given gateway values & check it errors without creating a contribution.
   *
   * @throws \CRM_Core_Exception
   */
  private function assertImportFailsForGatewayValues(array $gatewayValues, string $expectedMessage): void {
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'email_primary.email' => 'jane.nogatewayaccount@example.com',
    ], 'individual_1');

    $data = $this->setupImport(array_merge([
      'Contribution.invoice_id' => 'nogatewayaccount1',
      'Contribution.contribution_settlement.settlement_batch_reference' => '789',
      'Contribution.total_amount' => '45',
      'Contribution.contact_id' => $this->ids['Contact']['individual_1'],
    ], $gatewayValues));
    $this->runImport($data, 'Individual');

    $import = Import::get($this->userJobID)->setSelect(['_status_message', '_status'])->execute()->first();
    $this->assertEquals('ERROR', $import['_status']);
    $this->assertStringContainsString($expectedMessage, $import['_status_message']);
    $this->assertCount(0, Contribution::get(FALSE)->addWhere('invoice_id', '=', 'nogatewayaccount1')->execute());
  }

  /**
   * Falls back to Gift_Information.import_batch_number for the raw
   * reference value when contribution_settlement.settlement_batch_reference
   * itself is empty.
   *
   * @throws \CRM_Core_Exception
   */
  public function testSettlementReferenceFallsBackToImportBatchNumber(): void {
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'email_primary.email' => 'jane.importbatchnumber@example.com',
    ], 'individual_1');

    $data = $this->setupImport([
      'Contribution.invoice_id' => 'importbatchnum1',
      'Contribution.contribution_extra.gateway_account' => 'wire',
      'Contribution.Gift_Information.import_batch_number' => '999',
      'Contribution.total_amount' => '45',
      'Contribution.contact_id' => $this->ids['Contact']['individual_1'],
    ]);
    $this->runImport($data, 'Individual');

    $contribution = Contribution::get(FALSE)
      ->addWhere('invoice_id', '=', 'importbatchnum1')
      ->addSelect('contribution_settlement.settlement_batch_reference')
      ->execute()->single();
    $this->assertEquals('wire_999_USD', $contribution['contribution_settlement.settlement_batch_reference']);
  }

  /**
   * Test when there are multiple individual matches.
   *
   * If there are 2 employed individuals with the same name then
   * we should match on zip code if available.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportIndividualFindAmongMany(): void {
    $this->imitateAdminUser();
    $organizationID = (int) $this->createTestEntity('Contact', [
      'contact_type' => 'Organization',
      'organization_name' => 'The Firm',
    ])['id'];
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'employer_id' => $organizationID,
    ], 'individual_1');
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'employer_id' => $organizationID,
    ], 'individual_2');

    $this->callAPISuccess('Address', 'create', [
      'contact_id' => $this->ids['Contact']['individual_2'],
      'location_type_id' => 'Home',
      'is_primary' => 1,
      'postal_code' => '12345-1234',
    ]);

    $this->createSoftCreditLink($organizationID, $this->ids['Contact']['individual_2']);
    $data = $this->setupImport([
      'organization_id' => $organizationID,
      'Contact.address_primary.postal_code' => '12345',
      'Contact.email_primary.email' => '',
    ]);
    $this->runImport($data, 'Individual');
    $import = Import::get($this->userJobID)->setSelect(['_status_message', '_status'])->execute()->first();
    $this->assertEquals('soft_credit_imported', $import['_status'], $import['_status_message']);
    $contributions = Contribution::get(FALSE)->addWhere('contact_id', '=', $this->ids['Contact']['individual_2'])->execute()->count();
    $this->assertEquals(1, $contributions);

    // Let's now check that if we change individual2's relationship to be disabled
    // then it will select contact 1.
    $data = $this->setupImport([
      'organization_id' => $organizationID,
      'Contact.address_primary.postal_code' => '12345',
      'Contact.email_primary.email' => '',
    ]);
    Relationship::update()->setValues(['is_active' => FALSE])->addWhere('contact_id_a', '=', $this->ids['Contact']['individual_2'])->execute();
    $this->runImport($data, 'Individual');
    $import = Import::get($this->userJobID)->setSelect(['_status_message', '_status'])->execute()->first();
    $this->assertEquals('soft_credit_imported', $import['_status'], $import['_status_message']);
    $contributions = Contribution::get(FALSE)->addWhere('contact_id', '=', $this->ids['Contact']['individual_1'])->execute()->count();
    $this->assertEquals(1, $contributions);
  }

  /**
   * @throws \CRM_Core_Exception
   */
  public function testStockSetsTimeToNoon(): void {
    $this->imitateAdminUser();
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
    ], 'jane_doe');
    $data = [
      'Contribution.financial_type_id' => 'Stock',
      'Contribution.total_amount' => 50,
      'Contribution.contact_id' => $this->ids['Contact']['jane_doe'],
      'Contact.first_name' => 'Jane',
      'Contact.last_name' => 'Doe',
      'Contact.email_primary.email' => 'jane@example.com',
      'Contribution.receive_date' => '2024-01-31 00:00:00',
    ];
    $this->createImportTable($data);
    $this->runImport($data, 'Individual');
    $contributions = Contribution::get()->addWhere(
      'contact_id', '=', $this->ids['Contact']['jane_doe']
    )->execute();
    $this->assertCount(1, $contributions);
    $this->assertEquals('2024-01-31 12:00:00', $contributions[0]['receive_date']);
  }

  private function getSelectQuery($columns): string {
    $columnSQL = [];
    foreach ($columns as $column => $data) {
      $columnSQL[] = "'$data' as " . str_replace('.', '__', $column);
    }
    return 'SELECT ' . implode(',', $columnSQL) . ' FROM civicrm_contact LIMIT 1';
  }

  /**
   * Create the table that would be created on submitting the first (DataSource) form.
   *
   * @throws DBQueryException
   * @noinspection SqlResolve
   */
  protected function createImportTable($columns = []): void {
    $fieldSql = [];
    foreach (array_keys($columns) as $column) {
      $fieldName = $this->getFieldName($column);
      $fieldSql[] = '`' . $fieldName . '` VARCHAR(255) CHARACTER SET utf8mb4 NOT NULL';
    }
    \CRM_Core_DAO::executeQuery('DROP TABLE IF EXISTS civicrm_tmp_d_wmf_import');
    \CRM_Core_DAO::executeQuery('CREATE TABLE civicrm_tmp_d_wmf_import (
  ' . implode(',', $fieldSql) . ",
  `_entity_id` INT(11) DEFAULT NULL,
  `_status` VARCHAR(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'NEW',
  `_status_message` LONGTEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `_id` INT(11) NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`_id`),
  KEY `_id` (`_id`),
  KEY `_status` (`_status`)
) ");
    $this->fillImportRow($columns);
  }

  /**
   * Emulate a logged-in user since certain functions use that.
   * value to store a record in the DB (like activity)
   * CRM-8180
   *
   * @return int
   *   Contact ID of the created user.
   */
  public function imitateAdminUser(): int {
    $result = $this->callAPISuccess('UFMatch', 'get', [
      'uf_id' => 1,
      'sequential' => 1,
    ]);
    if (empty($result['id'])) {
      $contact = $this->callAPISuccess('Contact', 'create', [
        'first_name' => 'Super',
        'last_name' => 'Duper',
        'contact_type' => 'Individual',
        'api.UFMatch.create' => ['uf_id' => 1, 'uf_name' => 'Wizard'],
      ]);
      $contactID = $contact['id'];
    }
    else {
      $contactID = $result['values'][0]['contact_id'];
    }
    \CRM_Core_Session::singleton()->set('userID', $contactID);
    \CRM_Core_Config::singleton()->userPermissionClass = new \CRM_Core_Permission_UnitTests();
    \CRM_Core_Config::singleton()->userPermissionClass->permissions = [
      'edit all contacts',
      'access CiviCRM',
      'add contacts',
      'administer CiviCRM',
      'edit contributions',
      'access CiviContribute',
      'administer queues',
      'view all contacts',
    ];
    return $contactID;
  }

  /**
   * Get the soft credit type ID that would trigger relationship creation.
   *
   * @return int
   * @throws \CRM_Core_Exception
   */
  private function getEmploymentSoftCreditType(): int {
    $types = ContributionSoft::getFields(FALSE)
      ->setLoadOptions(['id', 'name'])
      ->addWhere('name', '=', 'soft_credit_type_id')
      ->execute()
      ->first()['options'];
    foreach ($types as $type) {
      if ($type['name'] === 'workplace') {
        return $type['id'];
      }
    }
    throw new \CRM_Core_Exception('workplace soft credit type does not exist');
  }

  /**
   * Batches imported as total_verified record the verification date.
   *
   * @throws \CRM_Core_Exception
   */
  public function testBatchImportSetsTotalVerificationDate(): void {
    $this->imitateAdminUser();
    $data = [
      'Batch.batch_data.settlement_date' => '2026-10-07',
      'Batch.batch_data.settlement_gateway_account_id' => GatewayAccount::get(FALSE)->addWhere('name', '=', 'wire')->execute()->single()['id'],
      'Batch.title' => 'wire_batch_verified',
      'Batch.total' => '100',
      'Batch.item_count' => '1',
      'Batch.status_id' => 'total_verified',
    ];
    $row = $this->importBatch($data);
    $batch = Batch::get(FALSE)
      ->addSelect('status_id:name', 'batch_data.last_successful_total_verification_date')
      ->addWhere('id', '=', $row['_entity_id'])
      ->execute()->single();
    $this->assertEquals('total_verified', $batch['status_id:name']);
    $this->assertNotEmpty($batch['batch_data.last_successful_total_verification_date']);
  }

  /**
   * Batch.name can be imported, as the Finance Spreadsheet does, and is used as is
   * (other than cleaning url-unsafe characters - see testBatchImportCleansName()).
   *
   * @throws \CRM_Core_Exception
   */
  public function testBatchImportWithName(): void {
    $this->imitateAdminUser();
    $name = 'wire_batch_WIRE FROM_USD';
    $data = [
      'Batch.name' => $name,
      'Batch.title' => $name,
      'Batch.batch_data.settlement_date' => '2026-10-07',
      'Batch.batch_data.settlement_gateway_account_id' => GatewayAccount::get(FALSE)->addWhere('name', '=', 'wire')->execute()->single()['id'],
      'Batch.total' => '100',
      'Batch.item_count' => '1',
      'Batch.status_id' => 'total_verified',
    ];
    $row = $this->importBatch($data);
    $batch = Batch::get(FALSE)
      ->addSelect('name', 'title')
      ->addWhere('id', '=', $row['_entity_id'])
      ->execute()->single();
    $this->assertEquals($name, $batch['name']);
    $this->assertEquals($name, $batch['title']);
  }

  /**
   * Characters that break the batch name (and title) as a url argument are replaced with '-'.
   *
   * @throws \CRM_Core_Exception
   */
  public function testBatchImportCleansName(): void {
    $this->imitateAdminUser();
    $title = 'wire_batch_cleaned';
    $row = $this->importBatch([
      'Batch.batch_data.settlement_date' => '2026-10-07',
      'Batch.batch_data.settlement_gateway_account_id' => GatewayAccount::get(FALSE)->addWhere('name', '=', 'wire')->execute()->single()['id'],
      'Batch.title' => $title . ' Public #2 from 1/ANNA?&%+=',
      'Batch.total' => '100',
      'Batch.item_count' => '1',
      'Batch.status_id' => 'total_verified',
    ]);
    $batch = Batch::get(FALSE)
      ->addSelect('name', 'title')
      ->addWhere('id', '=', $row['_entity_id'])
      ->execute()->single();
    $this->assertEquals('wire_' . $title . ' Public -2 from 1-ANNA-----_USD', $batch['name']);
    $this->assertEquals($batch['name'], $batch['title']);
  }

  /**
   * Batch names over the Intacct limit are shortened before the date.
   *
   * @throws \CRM_Core_Exception
   */
  public function testBatchImportShortensLongName(): void {
    $this->imitateAdminUser();
    $title = 'wire_batch_long ' . str_repeat('x', 100) . ' 11/30/2026';
    $row = $this->importBatch([
      'Batch.batch_data.settlement_date' => '2026-11-30',
      'Batch.batch_data.settlement_gateway_account_id' => GatewayAccount::get(FALSE)->addWhere('name', '=', 'wire')->execute()->single()['id'],
      'Batch.title' => $title,
      'Batch.total' => '100',
      'Batch.item_count' => '1',
      'Batch.status_id' => 'total_verified',
    ]);
    $batch = Batch::get(FALSE)
      ->addSelect('name')
      ->addWhere('id', '=', $row['_entity_id'])
      ->execute()->single();
    $this->assertEquals(95, mb_strlen($batch['name']));
    $this->assertStringStartsWith('wire_wire_batch_', $batch['name']);
    $this->assertStringEndsWith('x 11-30-2026_USD', $batch['name']);
  }

  /**
   * Import one batch row, mapping each column to the field it is keyed by.
   *
   * @throws \CRM_Core_Exception
   */
  private function importBatch(array $data): array {
    $this->createImportTable($data);
    $importMappings = [];
    foreach (array_keys($data) as $index => $columnName) {
      $importMappings[] = ['name' => $columnName, 'default_value' => NULL, 'column_number' => $index, 'entity_data' => []];
    }
    $this->userJobID = UserJob::create(FALSE)->setValues([
      'job_type' => 'import_generic',
      'status_id' => 1,
      'metadata' => [
        'submitted_values' => ['dataSource' => 'CRM_Import_DataSource_SQL', 'dateFormats' => \CRM_Utils_Date::DATE_yyyy_mm_dd],
        'base_entity' => 'Batch',
        'Template' => ['mapping_id' => NULL],
        'DataSource' => ['table_name' => 'civicrm_tmp_d_wmf_import', 'column_headers' => array_keys($data), 'number_of_columns' => count($data)],
        'sqlQuery' => $this->getSelectQuery($data),
        'entity_configuration' => ['Batch' => ['action' => 'create']],
        'import_mappings' => $importMappings,
      ],
    ])->execute()->first()['id'];
    Import::import($this->userJobID)->execute();
    $row = Import::get($this->userJobID, FALSE)->execute()->first();
    $this->assertEquals('IMPORTED', $row['_status'], $row['_status_message']);
    return $row;
  }

  /**
   * Helper to run the import.
   *
   * @param array $data
   * @param string $mainContactType
   * @param string $contactAction
   * @param bool $addSoftCredit
   *
   * @throws \API_Exception
   * @throws \CRM_Core_Exception
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  private function runImport(array $data, string $mainContactType = 'Organization', string $contactAction = 'select', bool $addSoftCredit = TRUE): void {
    $softCreditTypeID = $this->getEmploymentSoftCreditType();
    $softCreditEntityParams = ['soft_credit' => ['soft_credit_type_id' => $softCreditTypeID]];
    $importMappings = [];
    foreach (array_keys($data) as $index => $columnName) {
      switch ($columnName) {
        case 'Contact.organization_name':
          $importMappings[] = [
            'name' => $mainContactType === 'Organization' ? 'Contact.organization_name' : 'SoftCreditContact.organization_name',
            'default_value' => NULL,
            'column_number' => $index,
            'entity_data' => $mainContactType === 'Organization' ? [] : $softCreditEntityParams,
          ];
          break;

        case 'organization_id':
          $importMappings[] = [
            'name' => $mainContactType === 'Organization' ? 'Contact.id' : 'SoftCreditContact.id',
            'default_value' => NULL,
            'column_number' => $index,
            'entity_data' => $mainContactType === 'Organization' ? [] : ['soft_credit' => ['soft_credit_type_id' => $softCreditTypeID]],
          ];
          break;

        case 'first_name':
        case 'last_name':
          $importMappings[] = [
            'name' => $mainContactType === 'Organization' ? 'SoftCreditContact.' . $columnName : 'Contact.' . $columnName,
            'default_value' => NULL,
            'column_number' => $index,
            'entity_data' => $mainContactType === 'Organization' ? $softCreditEntityParams : [],
          ];
          break;

        default:
          $importMappings[] = [
            'name' => $columnName,
            'default_value' => NULL,
            'column_number' => $index,
            'entity_data' => str_starts_with($columnName, 'SoftCreditContact.') ?$softCreditEntityParams : [],
          ];
      }
    }
    if (!isset($data['Contribution.contribution_extra.gateway']) && !isset($data['Contribution.contribution_extra.gateway_account'])) {
      // Unmapped column - so the default is used.
      $importMappings[] = ['name' => 'Contribution.contribution_extra.gateway_account', 'default_value' => 'bankcheck', 'column_number' => count($data)];
    }
    $params = [
      'job_type' => 'contribution_import',
      'status_id' => 1,
      'metadata' => [
        'submitted_values' => [
          'contactType' => $mainContactType,
          'dateFormats' => 1,
          'dataSource' => 'CRM_Import_DataSource_SQL',
          'onDuplicate' => 1,
        ],
        'Template' => ['mapping_id' => NULL],
        'DataSource' => [
          'table_name' => 'civicrm_tmp_d_wmf_import',
          'column_headers' => array_keys($data),
          'number_of_columns' => count($data),
        ],
        'sqlQuery' => $this->getSelectQuery($data),
        'bundled_actions' => [['action' => 'add_to_group.imported_duplicates', 'condition' => 'on_multiple_match', 'entity' => 'Contact']],
        'entity_configuration' => [
          'Contribution' => ['action' => 'create'],
          'Contact' => [
            'action' => $contactAction,
            'contact_type' => $mainContactType,
            'dedupe_rule' => $mainContactType . 'Unsupervised.first',
          ],
        ],
        'import_mappings' => $importMappings,
      ],
    ];
    if ($addSoftCredit) {
      $params['metadata']['entity_configuration']['SoftCreditContact'] = [
        'contact_type' => $mainContactType === 'Organization' ? 'Individual' : 'Organization',
        'soft_credit_type_id' => $softCreditTypeID,
        'action' => 'save',
        'entity' => ['entity_data' => ['soft_credit_type_id' => $softCreditTypeID]],
      ];
    }
    $this->userJobID = UserJob::create()->setValues($params)->execute()->first()['id'];
    Import::import($this->userJobID)->execute();
  }

  /**
   * Test that when importing contacts with an NCOA address.
   *
   * The expectation is that any old address is re-located rather
   * than deleted. This happens using the contact import
   * as that is how we bring in DataAxle data.
   *
   * @return void
   * @throws \CRM_Core_Exception
   */
  public function testContactImportAddressHook(): void {
    $contactID = $this->createIndividual(['address_primary.street_address' => 'Bumble Lane']);
    $this->doContactImport([
      'id' => $contactID,
      \CRM_Core_BAO_CustomField::getShortNameFromLongName('address_data.address_source') => 'NCOA_update',
      \CRM_Core_BAO_CustomField::getShortNameFromLongName('address_data.address_update_date') => '20240101',
      'street_address' => '123 Main St',
      'country' => 'United States',
    ]);
    $addresses = Address::get(FALSE)
      ->addWhere('contact_id', '=', $contactID)
      ->addSelect('*', 'custom.*', 'location_type_id:name')
      ->addOrderBy('is_primary', 'DESC')
      ->execute();
    $this->assertCount(2, $addresses);
    $newAddress = $addresses[0];
    $oldAddress = $addresses[1];
    $this->assertEquals('ncoa', $newAddress['address_data.address_source']);
    $this->assertEquals('123 Main St', $newAddress['street_address']);
    $this->assertEquals('Bumble Lane', $oldAddress['street_address']);
    $this->assertEquals('Old_' . date('Y'), $oldAddress['location_type_id:name']);
    $this->assertFalse($oldAddress['is_primary']);
  }

  /**
   * @throws \CRM_Core_Exception
   * @throws \Civi\Core\Exception\DBQueryException
   */
  private function doContactImport($data): void {
    $this->imitateAdminUser();
    $this->createImportTable($data + ['_related_contact_created' => 0, '_related_contact_matched' => 0]);
    $this->runContactImport($data);
  }

  /**
   * Helper to run the import.
   *
   * @param array $data
   * @param string $mainContactType
   *
   * @throws \CRM_Core_Exception
   */
  private function runContactImport(array $data, string $mainContactType = 'Individual'): void {
    try {
      $importMappings = [];
      $mapper = [];
      foreach (array_keys($data) as $index => $columnName) {
        $importMappings[] = [
          'name' => $columnName,
          'default_value' => NULL,
          'column_number' => $index,
          'entity_data' => [],
        ];
        $mapper[] = [$columnName];
      }
      $this->userJobID = UserJob::create()->setValues([
        'job_type' => 'contact_import',
        'status_id' => 1,
        'metadata' => [
          'submitted_values' => [
            'contactType' => $mainContactType,
            'contactSubType' => '',
            'dateFormats' => 1,
            'dataSource' => 'CRM_Import_DataSource_SQL',
            'onDuplicate' => \CRM_Import_Parser::DUPLICATE_UPDATE,
            'disableUSPS' => '',
            'doGeocodeAddress' => 1,
            'mapper' => $mapper,
          ],
          'Template' => ['mapping_id' => NULL],
          'DataSource' => [
            'table_name' => 'civicrm_tmp_d_wmf_import',
            'column_headers' => array_keys($data),
            'number_of_columns' => count($data),
          ],
          'sqlQuery' => $this->getSelectQuery($data),
          'import_mappings' => $importMappings,
        ],
      ])->execute()->first()['id'];
      Import::import($this->userJobID)->execute();
    }
    catch (DBQueryException $e) {
      $this->fail('query error ' . $e->getMessage() . $e->getSQL());
    }
  }

  /**
   * @return int
   * @throws \CRM_Core_Exception
   */
  private function createSoftCreditConnectedContacts(): int {
    $this->createOrganization();
    // Create 2 'Jane Doe' contacts - we test it finds the second one, who has an employer relationship.
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
    ], 'no_soft_credit');
    $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
    ], 'has_soft_credit');
    return $this->createSoftCreditLink($this->ids['Contact']['organization'], $this->ids['Contact']['has_soft_credit']);
  }

  private function createOrganization(): void {
    $this->ids['Organization'] = $this->createTestEntity('Contact', [
      'contact_type' => 'Organization',
      'organization_name' => 'Trading Name',
    ], 'organization')['id'];
  }

  /**
   * @param array $data
   * @return array
   * @throws DBQueryException
   */
  protected function setupImport(array $data = []): array {
    $this->imitateAdminUser();
    $data = array_merge([
      'Contribution.financial_type_id' => 'Donation',
      'Contribution.total_amount' => 50,
      'Contact.organization_name' => 'Trading Name',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
      'Contact.email_primary.email' => 'jane@example.com',
    ], $data);
    $this->createImportTable($data);
    return $data;
  }

  /**
   * @param int $organizationID
   * @param int $individualID
   *
   * @return int
   * @throws \CRM_Core_Exception
   */
  private function createSoftCreditLink(int $organizationID, int $individualID): int {
    // Link the second contact by a pre-existing soft credit.
    $contributionID = Contribution::create()->setValues([
      'contact_id' => $organizationID,
      'financial_type_id:name' => 'Donation',
      'total_amount' => 700,
    ])->execute()->first()['id'];
    ContributionSoft::create()->setValues([
      'contact_id' => $individualID,
      'contribution_id' => $contributionID,
      'amount' => 700,
    ])->execute()->first()['id'];
    return $contributionID;
  }

  /**
   * @param $columns
   *
   * @throws DBQueryException
   */
  protected function fillImportRow($columns): void {
    $fieldNames = [];
    foreach (array_keys($columns) as $column) {
      $fieldNames[] = $this->getFieldName($column);
    }
    \CRM_Core_DAO::executeQuery('INSERT INTO civicrm_tmp_d_wmf_import (' . str_replace('.', '__', implode(',', $fieldNames)) . ') ' . $this->getSelectQuery($columns));
  }

  /**
   * @throws \CRM_Core_Exception
   */
  protected function ensureAnonymousUserExists(): void {
    if (!\Civi\WMFHelper\Contact::getAnonymousContactID()) {
      $this->ids['Contact']['anonymous'] = Contact::create([
        'first_name' => 'Anonymous',
        'last_name' => 'Anonymous',
        'contact_type' => 'Individual',
        'email_primary.email' => 'fakeemail@wikimedia.org',
      ])->execute();
    }
  }

  /**
   * This tests some features for the Fidelity import:
   *  1 - The soft credit to the Fidelity contact is added
   *  2 - The Fidelity - address is used for both contact & soft credit
   *  3 - A donor advised fund relationship is created between the soft credit
   *      and the fund.
   *
   * Note that the hook function self::hook_civicrm_importAlterMappedRow will alter the receive
   * date from that in the csv.
   *
   * @throws \CRM_Core_Exception
   *
   * @return void
   */
  public function testImportFidelity(): void {
    $this->imitateAdminUser();
    // Add hook to set our donation to be current (so ContributionSoft hook fires).
    \Civi::dispatcher()->addListener('hook_civicrm_importAlterMappedRow', [__CLASS__, 'hook_importAlterMappedRow'], 300);
    $template = (require __DIR__ . '/../../../../managed/UserJobFidelityEndowment.mgd.php')[0]['params']['values']['metadata'];
    $importRows = $this->importCSV('fidelity.csv', $template['import_mappings'], [
      'dateFormats' => \CRM_Utils_Date::DATE_mm_dd_yy,
    ], $template['entity_configuration']);

    $this->assertNotEmpty($importRows[1]['_entity_id'], print_r($importRows, TRUE));

    $contribution = Contribution::get(FALSE)
      ->addSelect('contact_id', 'donor_advised_fund.owns_donor_advised_for')
      ->addSelect('contact_id.address_primary.street_address')
      ->addSelect('Gift_Data.*')
      ->addWhere('id', '=', $importRows[1]['_entity_id'])
      ->execute()->single();
    $this->assertEquals('Endowment Fund', $contribution['Gift_Data.Fund']);
    $this->assertTrue($contribution['Gift_Data.is_major_gift']);
    $this->assertEquals('Other Offline', $contribution['Gift_Data.Channel']);
    $this->assertEquals('75 Big Way', $contribution['contact_id.address_primary.street_address']);
    $softCredit = ContributionSoft::get(FALSE)
      ->addWhere('contribution_id', '=', $contribution['id'])
      ->addWhere('soft_credit_type_id:name', '=', 'donor-advised_fund')
      ->addSelect('contact_id', 'contact_id.address_primary.street_address')
      ->execute()->single();

    $this->assertEquals('75 Big Way', $softCredit['contact_id.address_primary.street_address']);
    $relationship = Relationship::get(FALSE)
      ->addSelect('relationship_type_id:name')
      ->addWhere('contact_id_b', '=', $softCredit['contact_id'])
      ->addWhere('contact_id_a', '=', $contribution['contact_id'])
      ->execute()->single();
    $this->assertEquals('Holds a Donor Advised Fund of', $relationship['relationship_type_id:name']);

    // Check that the anonymous record went to the Anonymous fidelity donor.
    Contribution::get(FALSE)
      ->addWhere('contact_id.display_name', '=', 'Anonymous Fidelity Donor Advised Fund')
      ->execute()->single();

    $niceContributions = (array) Contribution::get(FALSE)
      ->addWhere('contact_id.display_name', '=', 'Nice Family Fund')
      ->execute()->indexBy('id');
    $this->assertCount(2, $niceContributions);

    $niceSoftCredits = ContributionSoft::get(FALSE)
      ->addWhere('contribution_id', 'IN', array_keys($niceContributions))
      ->addWhere('soft_credit_type_id:name', '=', 'donor-advised_fund')
      ->addSelect('contact_id.display_name', 'contact_id.contact_type')
      ->addWhere('contact_id.display_name', '=', 'Mr. Patrick Mouse')
      ->addWhere('contact_id.contact_type', '=', 'Individual')
      ->execute();
    $this->assertCount(2, $niceSoftCredits);

    $fidelitySoftCredits = ContributionSoft::get(FALSE)
      ->addWhere('contribution_id', 'IN', array_keys($niceContributions))
      ->addWhere('soft_credit_type_id:name', '=', 'Banking Institution')
      ->addWhere('contact_id.display_name', '=', 'Fidelity Charitable Gift Fund')
      ->addWhere('contact_id.contact_type', '=', 'Organization')
      ->execute();
    $this->assertCount(2, $fidelitySoftCredits);

    $anonymousContribution = Contribution::get(FALSE)
      ->addWhere('contact_id.display_name', '=', 'Anonymous Fidelity Donor Advised Fund')
      ->execute()->single();
    $softCredit = ContributionSoft::get(FALSE)
      ->addWhere('contribution_id', '=', $anonymousContribution['id'])
      ->addWhere('soft_credit_type_id:name', '!=', 'Banking Institution')
      ->execute();
    $this->assertCount(0, $softCredit);
  }

  /**
   * Fidelity Endowment rows link to the ACH batch from the Finance Spreadsheet.
   *
   * The batch name holds the bank description, which contains the ACH Group Id.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportFidelityEndowmentLinksToAchBatch(): void {
    $batchNames = [
      '4210946' => 'achendowment_ACH-FIDELITY INVESTMGrantPaymt1014264210946 2026-10-14 0_USD',
      '4214908' => 'achendowment_ACH-FIDELITY INVESTMGrantPaymt1015264214908 2026-10-15 0_USD',
    ];
    foreach ($batchNames as $batchName) {
      $this->createTestEntity('Batch', ['name' => $batchName, 'title' => $batchName, 'mode_id:name' => 'Manual Batch', 'status_id:name' => 'total_verified'], $batchName);
    }
    // Same group id but a different gateway account - should not be matched.
    $this->createTestEntity('Batch', ['name' => 'ach_ACH-FIDELITY INVESTMGrantPaymt1015264214908 2026-10-15 0_USD', 'mode_id:name' => 'Manual Batch', 'status_id:name' => 'total_verified']);

    $template = (require __DIR__ . '/../../../../managed/UserJobFidelityEndowment.mgd.php')[0]['params']['values']['metadata'];
    $this->importCSV('fidelity_endowment.csv', $template['import_mappings'], [
      'dateFormats' => \CRM_Utils_Date::DATE_mm_dd_yyyy,
    ], $template['entity_configuration']);

    $contributions = (array) Contribution::get(FALSE)
      ->addWhere('contribution_extra.gateway_txn_id', 'IN', ['29848064', '29854393', '29859367', '29899682'])
      ->addSelect('contribution_extra.gateway_txn_id', 'contribution_extra.gateway', 'contribution_extra.backend_processor', 'contribution_settlement.settlement_batch_reference', 'contact_id.display_name')
      ->execute()->indexBy('contribution_extra.gateway_txn_id');
    $this->assertCount(4, $contributions);
    $this->assertEquals('Fidelity', $contributions['29848064']['contribution_extra.backend_processor']);
    $this->assertEquals('Anonymous Fidelity Donor Advised Fund', $contributions['29899682']['contact_id.display_name']);
    $this->assertCount(1, Batch::get(FALSE)->addWhere('name', 'LIKE', 'achendowment\_%4210946%\_USD')->execute());
    $this->assertEquals($batchNames['4210946'], $contributions['29848064']['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals($batchNames['4210946'], $contributions['29854393']['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals($batchNames['4214908'], $contributions['29859367']['contribution_settlement.settlement_batch_reference']);
    // No batch imported for this group, so we fall back to the composite reference.
    $this->assertEquals('achendowment_4227728_USD', $contributions['29899682']['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals('ach', $contributions['29848064']['contribution_extra.gateway']);

    $this->assertCount(4, ContributionSoft::get(FALSE)
      ->addWhere('contribution_id', 'IN', array_column($contributions, 'id'))
      ->addWhere('soft_credit_type_id:name', '=', 'Banking Institution')
      ->addWhere('contact_id.display_name', '=', 'Fidelity Charitable Gift Fund')
      ->execute());
  }

  /**
   * Citibank rows get the batch reference the Finance Spreadsheet import names the batch with.
   *
   * Citibank settles in the original currency, so the reference, settlement
   * currency and settled amount come from Curr & Txn Amt, not the USD Debit.
   *
   * @throws \CRM_Core_Exception
   */
  public function testImportCitibankInternationalSettlesInOriginalCurrency(): void {
    $template = (require __DIR__ . '/../../../../managed/UserJobCitibankInternational.mgd.php')[0]['params']['values']['metadata'];
    $this->importCSV('citibank_international.csv', $template['import_mappings'], [
      'dateFormats' => \CRM_Utils_Date::DATE_mm_dd_yy,
    ], $template['entity_configuration']);

    $contributions = (array) Contribution::get(FALSE)
      ->addWhere('trxn_id', 'IN', ['1000000001', '1000000004'])
      ->addSelect('trxn_id', 'total_amount', 'contribution_settlement.settlement_batch_reference', 'contribution_settlement.settlement_currency', 'contribution_settlement.settled_donation_amount')
      ->execute()->indexBy('trxn_id');
    $this->assertCount(2, $contributions);
    $this->assertEquals('citibank-public2_Citibank - EUR Public -2 Donation Received from 1-ANNA MOUSE 10-02-2026_EUR', $contributions['1000000001']['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals('EUR', $contributions['1000000001']['contribution_settlement.settlement_currency']);
    $this->assertEquals(5, $contributions['1000000001']['contribution_settlement.settled_donation_amount']);
    $this->assertEquals(5.64, $contributions['1000000001']['total_amount']);
    $this->assertEquals('citibank-public2_Citibank - GBP Public -2 Donation Received from DONALD DUCK 10-07-2026_GBP', $contributions['1000000004']['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals('GBP', $contributions['1000000004']['contribution_settlement.settlement_currency']);
    $this->assertEquals(26.31, $contributions['1000000004']['contribution_settlement.settled_donation_amount']);
  }

  /**
   * This tests some features for the Benevity import.
   *
   * @return void
   * @throws \CRM_Core_Exception
   */
  public function testImportBenevitySucceedAll(): void {
    $this->imitateAdminUser();
    // Add hook to set our donation to be current (so ContributionSoft hook fires).
    \Civi::dispatcher()->addListener('hook_civicrm_importAlterMappedRow', [__CLASS__, 'hook_importAlterMappedRow'], 300);
    $this->createAllBenevityImportOrganizations();
    $this->setExchangeRate('CAD', .9, '-1 day');
    $this->createTestEntity('Contact', [
      'first_name' => 'Minnie',
      'last_name' => 'Mouse',
      'contact_type' => 'Individual',
      'email_primary.email' => 'minnie@mouse.org',
      'employer_id' => $this->ids['Contact']['mouse'],
    ]);

    $importedRows = $this->importBenevityFile();
    $this->assertCount(5, $importedRows);
    foreach ($importedRows as $importedRow) {
      $expectedOutcome = (int) $importedRow['_id'] === 4 ? 'IMPORTED' : 'soft_credit_imported';
      $this->assertEquals($expectedOutcome, $importedRow['_status'], 'row ' . $importedRow['_id'] . ':' . $importedRow['_status_message']);
    }

    // Row 1 Check Donald Duck's individual contribution with a soft credit.
    // There is no gift against the organization here.
    // In addition the gift type here is mapped.
    $contribution = Contribution::get(FALSE)
      ->addSelect('fee_amount', 'total_amount', 'Gift_Data.Campaign', 'net_amount', 'contribution_extra.gateway', 'contribution_settlement.*')
      ->addWhere('trxn_id', '=', 'ach trxn-QUACK')
      ->execute()->single();
    $this->assertEquals(1080, $contribution['total_amount']);
    $this->assertEquals(9.9, $contribution['fee_amount']);
    $this->assertEquals(1070.1, $contribution['net_amount']);
    $this->assertEquals('ach', $contribution['contribution_extra.gateway']);
    $this->assertEquals('achendowment_1234_USD', $contribution['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals(1080, $contribution['contribution_settlement.settled_donation_amount']);
    $this->assertEquals(-9.9, $contribution['contribution_settlement.settled_fee_amount']);
    $this->assertEquals('Individual Gift', $contribution['Gift_Data.Campaign']);
    $softCredit = ContributionSoft::get(FALSE)->addWhere('contribution_id', '=', $contribution['id'])->execute();
    $this->assertCount(1, $softCredit);
    $contribution = Contribution::get(FALSE)
      ->addWhere('contact_id.display_name', '=', 'Donald Duck Inc')
      ->execute();
    $this->assertCount(0, $contribution);

    // Row 2 Check Minnie Mouse's individual contribution with a soft credit to Mickey Mouse Inc.
    // No gift source provided.
    $contribution = Contribution::get(FALSE)
      ->addSelect('fee_amount', 'total_amount','Gift_Data.Campaign', 'net_amount', 'contact_id', 'contact_id.email_primary.email', 'contact_id.address_primary.street_address', 'contact_id.employer_id.display_name')
      ->addWhere('trxn_id', '=', 'ach trxn-SQUEAK')
      ->execute()->single();
    $this->assertEquals('Individual Gift', $contribution['Gift_Data.Campaign']);
    $this->assertEquals(.09, $contribution['fee_amount']);
    $this->assertEquals(89.91, $contribution['net_amount']);
    $this->assertEquals(90, $contribution['total_amount']);
    $softCredit = ContributionSoft::get(FALSE)->addWhere('contribution_id', '=', $contribution['id'])->execute();
    $this->assertCount(1, $softCredit);
    $this->assertEquals('2 Cheesy Place', $contribution['contact_id.address_primary.street_address']);
    $this->assertEquals('Mickey Mouse Inc', $contribution['contact_id.employer_id.display_name']);
    // Relationship should be created.
    Relationship::get(FALSE)->addWhere('contact_id_a', '=', $contribution['contact_id'])->execute()->single();

    // The CAD 1,000 match is settled in USD.
    $contribution = Contribution::get(FALSE)
      ->addSelect('total_amount', 'contribution_settlement.*')
      ->addWhere('trxn_id', '=', 'ach trxn-SQUEAK_MATCHED')
      ->execute()->single();
    $this->assertEquals(900, $contribution['total_amount']);
    $this->assertEquals('achendowment_1234_USD', $contribution['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals(900, $contribution['contribution_settlement.settled_donation_amount']);
    $this->assertEquals(0, $contribution['contribution_settlement.settled_fee_amount']);

    // Row 3 Check Pluto's individual contribution with a soft credit to Goofy Inc
    // PLUS a contribution for Goofy Inc soft credited back to Pluto.
    // A new contact will have been created for Pluto.
    // It should have an address & a relationship & be soft-credited.
    $contribution = Contribution::get(FALSE)
      ->addSelect('total_amount', 'net_amount', 'fee_amount', 'contact_id.display_name', 'contact_id', 'trxn_id')
      ->addWhere('contact_id.display_name', '=', 'Pluto')
      ->execute()->single();
    $this->assertEquals(22, $contribution['total_amount']);
    $this->assertEquals(20.41, $contribution['net_amount']);
    $this->assertEquals(1.59, $contribution['fee_amount']);
    $this->assertEquals('ach trxn-WOOF', $contribution['trxn_id']);
    $softCredit = ContributionSoft::get(FALSE)->addWhere('contribution_id', '=', $contribution['id'])->addSelect('soft_credit_type_id:name')->execute();
    $this->assertCount(1, $softCredit);
    $this->assertEquals('workplace', $softCredit->first()['soft_credit_type_id:name']);;
    // Use single to check the address & relationship exist.
    Address::get(FALSE)->addWhere('contact_id', '=', $contribution['contact_id'])->execute()->single();
    Relationship::get(FALSE)->addWhere('contact_id_a', '=',$contribution['contact_id'])->execute()->single();

    // Now get the organization contribution.
    $contribution = Contribution::get(FALSE)
      ->addSelect('fee_amount', 'total_amount', 'Gift_Data.Campaign', 'net_amount', 'receive_date', 'contact_id', 'contact_id.display_name', 'contribution_settlement.*')
      ->addWhere('trxn_id', '=', 'ach trxn-WOOF_MATCHED')
      ->execute()->single();

    $this->assertEquals(25, $contribution['total_amount']);
    $this->assertEquals(0, $contribution['fee_amount']);
    $this->assertEquals(25, $contribution['net_amount']);
    $this->assertEquals('achendowment_1234_USD', $contribution['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals(25, $contribution['contribution_settlement.settled_donation_amount']);
    $this->assertEquals(0, $contribution['contribution_settlement.settled_fee_amount']);
    $this->assertEquals('Goofy Inc', $contribution['contact_id.display_name']);
    $softCredit = ContributionSoft::get(FALSE)->addWhere('contribution_id', '=', $contribution['id'])->addSelect('soft_credit_type_id:name')->execute();
    $this->assertCount(1, $softCredit);
    $this->assertEquals('matched_gift', $softCredit->first()['soft_credit_type_id:name']);

    // Row 4 Check contribution from Uncle Scrooge Inc.
    // In this case there is no individual contribution and, since the potential
    // individual soft credit would be to the anonymous donor this does not get a soft credit.
    // The trxn_id has _MATCHED appended to it, so there is no contribution
    // with 'ach trxn-ARF' as the trxn_id.
    $contribution = Contribution::get(FALSE)
      ->addSelect('fee_amount', 'total_amount','Gift_Data.Campaign', 'net_amount')
      ->addWhere('trxn_id', '=', 'ach trxn-ARF')
      ->execute();
    $this->assertCount(0, $contribution);

    // Now get the organization donation that was swapped in.
    $contribution = Contribution::get(FALSE)
      ->addSelect('fee_amount', 'total_amount', 'Gift_Data.Campaign', 'net_amount', 'receive_date', 'contact_id', 'contribution_settlement.*')
      ->addWhere('trxn_id', '=', 'ach trxn-ARF_MATCHED')
      ->execute()->single();
    $this->assertEquals(.5, $contribution['total_amount']);
    $this->assertEquals(.33, $contribution['fee_amount']);
    $this->assertEquals(.17, $contribution['net_amount']);
    $this->assertEquals('achendowment_1234_USD', $contribution['contribution_settlement.settlement_batch_reference']);
    $this->assertEquals(.5, $contribution['contribution_settlement.settled_donation_amount']);
    $this->assertEquals(-.33, $contribution['contribution_settlement.settled_fee_amount']);

    // No address should have been created for the organization.
    $organizationAddress = Address::get(FALSE)->addWhere('contact_id', '=', $contribution['contact_id'])->execute();
    $this->assertCount(0, $organizationAddress, print_r($organizationAddress->first(), TRUE));

    // No soft credit as the individual is anonymous.
    $softCredit = ContributionSoft::get(FALSE)->addWhere('contribution_id', '=', $contribution['id'])->execute();
    $this->assertCount(0, $softCredit);

    // No address should have been attached to the anonymous donor.
    $anonymousContact = Contact::get(FALSE)
      ->addWhere('email_primary.email', '=', 'fakeemail@wikimedia.org')->execute()->single();
    $this->assertEquals('Anonymous', $anonymousContact['first_name']);
    $this->assertEquals('Anonymous', $anonymousContact['last_name']);
    $address = Address::get(FALSE)->addWhere('contact_id', '=', $anonymousContact['id'])->execute();
    $this->assertCount(0, $address, print_r($address->first(), TRUE));

    // No soft credit should have been attached to the anonymous donor.
    $relationships = Relationship::get(FALSE)->addWhere('contact_id_a', '=', $anonymousContact['id'])->execute();
    $this->assertCount(0, $relationships);

    // Row 5 check that an organization contribution is created with a soft credit
    // to the individual (uncle@duck.org). In this case we only have the organization
    // contribution but we have enough detail to match it.
    $contribution = Contribution::get(FALSE)
      ->addSelect('fee_amount', 'total_amount','Gift_Data.Campaign', 'net_amount', 'contact_id.display_name', 'contact_id.email_primary.email', 'contact_id.address_primary.street_address', 'contact_id.employer_id.display_name')
      ->addWhere('trxn_id', '=', 'ach trxn-SNUFFLE_MATCHED')
      ->execute()->single();
    $softCredit = ContributionSoft::get(FALSE)->addSelect('contact_id.display_name', 'amount', 'soft_credit_type_id:name')->addWhere('contribution_id', '=', $contribution['id'])->execute();
    $this->assertCount(1, $softCredit);
    $this->assertEquals(.45, $softCredit->first()['amount']);
    $this->assertEquals('uncle@duck.org', $softCredit->first()['contact_id.display_name']);
    $this->assertEquals('matched_gift', $softCredit->first()['soft_credit_type_id:name']);
  }

  /**
   * Create the organizations referenced in the benevity.csv.
   */
  protected function createAllBenevityImportOrganizations(): void {
    $this->createTestEntity('Contact', [
      'organization_name' => 'Mickey Mouse Inc',
      'contact_type' => 'Organization',
    ], 'mouse');
    $this->createTestEntity('Contact', [
      'organization_name' => 'Goofy Inc',
      'contact_type' => 'Organization',
    ], 'dog');
    $this->createTestEntity('Contact', [
      'organization_name' => 'Donald Duck Inc',
      'contact_type' => 'Organization',
    ], 'duck');
    $this->createTestEntity('Contact', [
      'organization_name' => 'Uncle Scrooge Inc',
      'contact_type' => 'Organization',
    ], 'scrooge');
  }

  /**
   * Alter our import rows to have a recent receive date.
   *
   * We do this because the donor-advised-fund relationship is only created for recent contributions.
   *
   * @param \Civi\Core\Event\GenericHookEvent $event
   *
   * @return void
   */
  public static function hook_importAlterMappedRow(GenericHookEvent $event): void {
    if (in_array($event->mappedRow['Contribution']['contribution_extra.backend_processor'] ?? '', ['Fidelity', 'Benevity'], TRUE)) {
      $event->mappedRow['Contribution']['receive_date'] = date('Y-m-d H:i:s', strtotime('-1 day'));
    }
  }

  /**
   * Import the csv file values.
   *
   * This function uses a flow that mimics the UI flow.
   *
   * @param string $csv Name of csv file.
   * @param array $fieldMappings
   * @param array $submittedValues
   * @param array $entityConfiguration
   *
   * @return array
   */
  protected function importCSV(string $csv, array $fieldMappings, array $submittedValues, array $entityConfiguration): array {
    try {
      \Civi::dispatcher()->addListener('hook_civicrm_alterRedirect', [$this, 'avoidRedirect']);
      $this->imitateAdminUser();
      $submittedValues = array_merge([
        'skipColumnHeader' => TRUE,
        'fieldSeparator' => ',',
        'contactType' => 'Individual',
        'mapper' => $this->getMapperFromFieldMappings($fieldMappings),
        'dataSource' => 'CRM_Import_DataSource_CSV',
        'file' => ['name' => $csv],
        'dateFormats' => \CRM_Utils_Date::DATE_yyyy_mm_dd,
        'onDuplicate' => \CRM_Import_Parser::DUPLICATE_SKIP,
        'groups' => [],
      ], $submittedValues);
      $this->submitDataSourceForm($csv, $submittedValues);

      $userJob = UserJob::get(FALSE)
        ->addWhere('id', '=', $this->userJobID)
        ->execute()->single();
      $userJob['metadata']['entity_configuration'] = $entityConfiguration;
      $userJob['metadata']['import_mappings'] = $fieldMappings;
      foreach ($userJob['metadata']['import_mappings'] as $key => $value) {
        if (!isset($value['column_number'])) {
          $userJob['metadata']['import_mappings'][$key]['column_number'] = $key;
        }
      }
      UserJob::update(FALSE)
        ->setValues(['metadata' => $userJob['metadata']])
        ->addWhere('id', '=', $this->userJobID)
        ->execute();
      $form = $this->getMapFieldForm($submittedValues);
      $form->setUserJobID($this->userJobID);
      $form->buildForm();
      $this->assertTrue($form->validate(), print_r($form->_errors, TRUE));
      $form->postProcess();
      $this->submitPreviewForm($submittedValues);
      return $this->getDataSource()->getRows(FALSE);
    }
    catch (\CRM_Core_Exception $e) {
      $this->fail($e->getMessage());
    }
  }

  /** @noinspection PhpUnusedParameterInspection */
  public static function avoidRedirect($parsedUrl, &$context) {
    throw new \CRM_Core_Exception_PrematureExitException();
  }

  /**
   * Submit the preview form, triggering the import.
   *
   * @param array $submittedValues
   *
   * @throws \CRM_Core_Exception
   */
  protected function submitPreviewForm(array $submittedValues): void {
    $form = $this->getPreviewForm($submittedValues);
    $form->setUserJobID($this->userJobID);
    $form->buildForm();
    $this->assertTrue($form->validate());
    $this->originalSettings['enableBackgroundQueue'] = \Civi::settings()
      ->get('enableBackgroundQueue');
    \Civi::settings()->set('enableBackgroundQueue', 1);
    try {
      $form->postProcess();
      $this->fail('Exception expected');
    }
    catch (\CRM_Core_Exception_PrematureExitException $e) {
      $queue = \Civi::queue('user_job_' . $this->userJobID);
      $this->assertGreaterThan(0, \CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_queue_item'), 'items are not queued, they may have failed validation');
      $runner = new \CRM_Queue_Runner([
        'queue' => $queue,
        'errorMode' => \CRM_Queue_Runner::ERROR_ABORT,
      ]);
      $result = $runner->runAll();
      $this->assertTrue($result, $result === TRUE ? '' : \CRM_Core_Error::formatTextException($result['exception']));
    }
  }

  /**
   * @param array $mappings
   *
   * @return array
   */
  protected function getMapperFromFieldMappings(array $mappings): array {
    $mapper = [];
    foreach ($mappings as $mapping) {
      $fieldInput = [$mapping['name'] ?? ''];
      if (!empty($mapping['soft_credit_type_id'])) {
        $fieldInput[1] = $mapping['soft_credit_type_id'];
      }
      $mapper[] = $fieldInput;
    }
    return $mapper;
  }

  /**
   * @return \CRM_Import_DataSource
   */
  protected function getDataSource(): \CRM_Import_DataSource {
    return new \CRM_Import_DataSource_CSV($this->userJobID);
  }

  /**
   * Submit the data source form.
   *
   * @param string $csv
   * @param array $submittedValues
   */
  protected function submitDataSourceForm(string $csv, array $submittedValues): void {
    $directory = __DIR__ . '/../../..';
    $submittedValues = array_merge([
      'uploadFile' => ['name' => $directory . '/data/' . $csv],
      'skipColumnHeader' => TRUE,
      'fieldSeparator' => ',',
      'contactType' => 'Individual',
      'dataSource' => 'CRM_Import_DataSource_CSV',
      'file' => ['name' => $csv],
      'dateFormats' => \CRM_Utils_Date::DATE_yyyy_mm_dd,
      'onDuplicate' => \CRM_Import_Parser::DUPLICATE_SKIP,
      'groups' => [],
    ], $submittedValues);
    $form = $this->getDataSourceForm($submittedValues);
    $values = $_SESSION['_' . $form->controller->_name . '_container']['values'];
    $form->buildForm();
    $form->postProcess();
    $this->userJobID = $form->getUserJobID();
    // This gets reset in DataSource so re-do....
    $_SESSION['_' . $form->controller->_name . '_container']['values'] = $values;
  }

  /**
   * Get the import's datasource form.
   *
   * Defaults to contribution - other classes should override.
   *
   * @param array $submittedValues
   *
   * @return \CRM_Contribute_Import_Form_DataSource
   */
  protected function getDataSourceForm(array $submittedValues): \CRM_Contribute_Import_Form_DataSource {
    return $this->getFormObject('CRM_Contribute_Import_Form_DataSource', $submittedValues);
  }

  /**
   * Get the import's mapField form.
   *
   * Defaults to contribution - other classes should override.
   *
   * @param array $submittedValues
   *
   * @return \CRM_Contribute_Import_Form_MapField
   */
  protected function getMapFieldForm(array $submittedValues): \CRM_Contribute_Import_Form_MapField {
    /** @var \CRM_Contribute_Import_Form_MapField $form */
    $form = $this->getFormObject('CRM_Contribute_Import_Form_MapField', $submittedValues);
    return $form;
  }

  /**
   * Get the import's preview form.
   *
   * Defaults to contribution - other classes should override.
   *
   * @param array $submittedValues
   *
   * @return \CRM_CiviImport_Form_Generic_Preview
   */
  protected function getPreviewForm(array $submittedValues): \CRM_CiviImport_Form_Generic_Preview {
    /** @var \CRM_CiviImport_Form_Generic_Preview $form */
    $form = $this->getFormObject('CRM_CiviImport_Form_Generic_Preview', $submittedValues);
    return $form;
  }

  /**
   * Instantiate form object.
   *
   * We need to instantiate the form to run preprocess, which means we have to trick it about the request method.
   *
   * @param string $class
   *   Name of form class.
   *
   * @param array $formValues
   *
   * @param array $urlParameters
   *
   * @return \CRM_Contribute_Import_Form_DataSource|\CRM_Contribute_Import_Form_MapField|\CRM_CiviImport_Form_Generic_Preview
   */
  public function getFormObject(string $class, array $formValues = [], array $urlParameters = []): \CRM_CiviImport_Form_Generic_Preview|\CRM_Contribute_Import_Form_DataSource|\CRM_Contribute_Import_Form_MapField {
    try {
      $_POST = $formValues;
      /** @var \CRM_Contribute_Import_Form_DataSource|\CRM_Contribute_Import_Form_MapField|\CRM_CiviImport_Form_Generic_Preview $form */
      $form = new $class();
      $_SERVER['REQUEST_METHOD'] = 'GET';
      $_REQUEST += $urlParameters;
      if (isset($this->formController)) {
        // Add to the existing form controller.
        $form->controller = $this->formController;
      }
      else {
        $form->controller = new \CRM_Import_Controller('import contributions', ['entity' => 'Contribution']);
        $form->controller->setStateMachine(new \CRM_Core_StateMachine($form->controller));
        $this->formController = $form->controller;
      }
      // The submitted values should be set on one or the other of the forms in the flow.
      // For test simplicity we set on all rather than figuring out which ones go where....
      $_SESSION['_' . $form->controller->_name . '_container']['values']['DataSource'] = $formValues;
      $_SESSION['_' . $form->controller->_name . '_container']['values']['MapField'] = $formValues;
      $_SESSION['_' . $form->controller->_name . '_container']['values']['Preview'] = $formValues;
      return $form;
    }
    catch (\CRM_Core_Exception $e) {
      $this->fail('unable to construct form ' . $e->getMessage());
    }
  }

}
