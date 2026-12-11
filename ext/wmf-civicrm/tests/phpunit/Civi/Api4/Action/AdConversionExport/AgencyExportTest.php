<?php

namespace Civi\Api4\Action\AdConversionExport;

use Civi\Api4\AdConversionExport;
use Civi\Api4\ExchangeRate;
use Civi\Test\EntityTrait;
use Civi\Test\HeadlessInterface;
use Civi\WMFEnvironmentTrait;
use League\Csv\Reader;
use PHPUnit\Framework\TestCase;

/**
 * @group headless
 */
class AgencyExportTest extends TestCase implements HeadlessInterface {

  use EntityTrait;
  use WMFEnvironmentTrait;

  private const ELIGIBLE_ADDRESS = [
    'address_primary.country_id:name' => 'United States',
    'address_primary.state_province_id:name' => 'California',
  ];

  public function setUp(): void {
    parent::setUp();
    $this->setSetting('wmf_ad_conversion_appeals', ['paidsocial']);
  }

  /**
   * One-time donation from a new contact is exported with its tracking details.
   */
  public function testOneTimeDonation(): void {
    $receiveDate = date('Y-m-d H:i:s', strtotime('-1 hour'));
    $contributionID = $this->createConversion(['total_amount' => 25, 'receive_date' => $receiveDate]);

    $this->assertEquals([
      'contribution_id' => $contributionID,
      'click_type' => 'gclid',
      'click_id' => 'test-click-id',
      'utm_campaign' => 'paidsocial',
      'utm_medium' => 'meta',
      'utm_source' => 'adcampaign-adsetname-adname',
      'is_new_contact' => 1,
      'date' => $receiveDate,
      'otg_amount' => '25.00',
      'monthly_amount' => NULL,
      'annual_amount' => NULL,
      'annual_value' => '25.00',
    ], $this->getExportedRow($contributionID));
  }

  /**
   * A recurring donation's first payment is exported as its monthly or annual amount, plus a year's value.
   */
  public function testRecurringDonation(): void {
    $contactID = $this->createIndividual(self::ELIGIBLE_ADDRESS);
    $monthlyID = $this->createConversion([
      'contact_id' => $contactID,
      'total_amount' => 10,
      'contribution_recur_id' => $this->createRecur($contactID, 'month', 'monthly'),
    ], 'monthly');
    $annualID = $this->createConversion([
      'contact_id' => $contactID,
      'total_amount' => 100,
      'contribution_recur_id' => $this->createRecur($contactID, 'year', 'annual'),
    ], 'annual');

    $monthly = $this->getExportedRow($monthlyID);
    $this->assertSame([NULL, '10.00', NULL, '120.00'], [$monthly['otg_amount'], $monthly['monthly_amount'], $monthly['annual_amount'], $monthly['annual_value']]);
    $annual = $this->getExportedRow($annualID);
    $this->assertSame([NULL, NULL, '100.00', '100.00'], [$annual['otg_amount'], $annual['monthly_amount'], $annual['annual_amount'], $annual['annual_value']]);
  }

  /**
   * A monthly convert after a one-time donation adds its monthly amount in USD, and 11 months of it to the annual value.
   */
  public function testMonthlyConvert(): void {
    $contactID = $this->createIndividual(self::ELIGIBLE_ADDRESS);
    $receiveDate = date('Y-m-d H:i:s', strtotime('-1 hour'));
    $invoiceID = uniqid('agency-export-');
    $contributionID = $this->createConversion([
      'contact_id' => $contactID,
      'total_amount' => 25,
      'invoice_id' => $invoiceID,
      'receive_date' => $receiveDate,
    ]);
    $this->createTestEntity('ContributionRecur', [
      'contact_id' => $contactID,
      'amount' => 5,
      'currency' => 'EUR',
      'frequency_unit' => 'month',
      'invoice_id' => $invoiceID,
    ], 'convert');
    $usdAmount = ExchangeRate::convert(FALSE)
      ->setFromAmount('5')
      ->setFromCurrency('EUR')
      ->setTimestamp($receiveDate)
      ->execute()->first()['amount'];

    $row = $this->getExportedRow($contributionID);
    $this->assertEquals('25.00', $row['otg_amount']);
    $this->assertEquals(number_format($usdAmount, 2, '.', ''), $row['monthly_amount']);
    $this->assertEquals(number_format(25 + 11 * $usdAmount, 2, '.', ''), $row['annual_value']);
  }

  /**
   * A contact created more than 30 minutes before the donation is not new.
   */
  public function testExistingContact(): void {
    $contributionID = $this->createConversion(['receive_date' => date('Y-m-d H:i:s', strtotime('+1 hour'))]);

    $this->assertSame(0, $this->getExportedRow($contributionID)['is_new_contact']);
  }

  /**
   * Contacts outside the US or in an excluded state are not exported.
   */
  public function testIneligibleContactsAreNotExported(): void {
    $oregonID = $this->createConversion(['contact_id' => $this->createIndividual([
      'address_primary.country_id:name' => 'United States',
      'address_primary.state_province_id:name' => 'Oregon',
    ], 'oregon')], 'oregon');
    $canadaID = $this->createConversion(['contact_id' => $this->createIndividual([
      'address_primary.country_id:name' => 'Canada',
    ], 'canada')], 'canada');

    $this->assertNull($this->getExportedRow($oregonID));
    $this->assertNull($this->getExportedRow($canadaID));
  }

  /**
   * Conversions are uploaded as a CSV and recorded, so the next export skips them.
   */
  public function testUploadsAndRecords(): void {
    $contributionID = $this->createConversion(['total_amount' => 25]);

    $uploads = $this->runExport();
    $this->assertCount(1, $uploads);
    $this->assertMatchesRegularExpression('/^wmf_ad_conversions_\d{8}_\d{6}\.csv$/', array_key_first($uploads));
    $rows = iterator_to_array(Reader::fromString(reset($uploads))->setHeaderOffset(0)->getRecords(), FALSE);
    $this->assertContains((string) $contributionID, array_column($rows, 'contribution_id'));
    $this->assertEquals('sent', AdConversionExport::get(FALSE)
      ->addSelect('status_id:name')
      ->addWhere('contribution_id', '=', $contributionID)
      ->addWhere('destination_id:name', '=', 'agency')
      ->execute()->single()['status_id:name']);

    $this->assertCount(0, $this->runExport());
  }

  /**
   * Run the export with the SFTP upload replaced.
   *
   * @return array
   *   CSV contents keyed by file name.
   */
  private function runExport(): array {
    $action = new class('AdConversionExport', 'agencyExport') extends AgencyExport {

      public array $uploads = [];

      protected function upload(string $fileName, string $csv): void {
        $this->uploads[$fileName] = $csv;
      }

    };
    $action->setCheckPermissions(FALSE)->execute();
    return $action->uploads;
  }

  private function createConversion(array $contribution, string $identifier = 'default'): int {
    $contribution['contact_id'] ??= $this->createIndividual(self::ELIGIBLE_ADDRESS, $identifier);
    $contributionID = $this->createContribution($contribution + ['Gift_Data.Appeal' => 'paidsocial'], $identifier)['id'];
    // Older than the export's 5 minute wait.
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution SET created_date = %1 WHERE id = %2', [
      1 => [date('YmdHis', strtotime('-10 minutes')), 'Timestamp'],
      2 => [$contributionID, 'Integer'],
    ]);
    $this->createContributionTracking([
      'contribution_id' => $contributionID,
      'ad_param_id:name' => 'gclid',
      'ad_click_identifier' => 'test-click-id',
      'utm_campaign' => 'paidsocial',
      'utm_medium' => 'meta',
      'utm_source' => 'adcampaign-adsetname-adname.no-LP.cc',
    ], $identifier);
    return $contributionID;
  }

  private function createRecur(int $contactID, string $frequencyUnit, string $identifier): int {
    return $this->createTestEntity('ContributionRecur', [
      'contact_id' => $contactID,
      'amount' => 10,
      'currency' => 'USD',
      'frequency_unit' => $frequencyUnit,
    ], $identifier)['id'];
  }

  private function getExportedRow(int $contributionID): ?array {
    foreach (AdConversionExport::agencyExport(FALSE)->setIsDryRun(TRUE)->execute() as $row) {
      if ($row['contribution_id'] === $contributionID) {
        return $row;
      }
    }
    return NULL;
  }

}
