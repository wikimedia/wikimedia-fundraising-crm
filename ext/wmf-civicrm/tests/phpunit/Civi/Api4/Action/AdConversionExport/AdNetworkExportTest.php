<?php

namespace Civi\Api4\Action\AdConversionExport;

use Civi\AdConversion\AdNetwork;
use Civi\AdConversion\GoogleDataManagerApi;
use Civi\AdConversion\MetaConversionsApi;
use Civi\Api4\AdConversionExport;
use Civi\Test\EntityTrait;
use Civi\Test\HeadlessInterface;
use Civi\WMFEnvironmentTrait;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @group headless
 */
class AdNetworkExportTest extends TestCase implements HeadlessInterface {

  use EntityTrait;
  use WMFEnvironmentTrait;

  private const ELIGIBLE_ADDRESS = [
    'address_primary.country_id:name' => 'United States',
    'address_primary.state_province_id:name' => 'California',
  ];

  private array $googleRequests = [];

  private array $metaRequests = [];

  private AdNetwork $google;

  private AdNetwork $meta;

  public function setUp(): void {
    parent::setUp();
    $this->setSetting('wmf_ad_conversion_appeals', ['paidsocial']);
    $this->mockGoogle(fn() => new Response(200, [], '{}'));
    $this->mockMeta(fn() => new Response(200, [], '{"events_received": 1}'));
  }

  /**
   * Conversion is sent to Google and recorded as sent.
   */
  public function testSendsGoogleConversion(): void {
    $receiveDate = date('Y-m-d H:i:s', strtotime('-1 day'));
    $contributionID = $this->createConversion('gclid', 'test-gclid', ['total_amount' => 25, 'receive_date' => $receiveDate]);

    $this->runExport();
    // Make sure it is only sent once.
    $this->runExport();

    $this->assertCount(1, $this->googleRequests);
    $body = $this->getBody($this->googleRequests[0]);
    $this->assertFalse($body['validateOnly']);
    $this->assertEquals([
      'adIdentifiers' => ['gclid' => 'test-gclid'],
      'conversionValue' => 25,
      'currency' => 'USD',
      'eventTimestamp' => (new \DateTime($receiveDate))->format(DATE_RFC3339),
      'transactionId' => (string) $contributionID,
      'eventSource' => 'WEB',
    ], $this->getEvent($body['events'], 'transactionId', $contributionID));
    $this->assertEquals('sent', $this->getExportStatus($contributionID, 'gclid'));
  }

  /**
   * Conversion is sent to Meta and recorded as sent.
   */
  public function testSendsMetaConversion(): void {
    $trackingDate = date('Y-m-d H:i:s', strtotime('-2 days'));
    $receiveDate = date('Y-m-d H:i:s', strtotime('-1 day'));
    $contributionID = $this->createConversion('fbclid', 'test-fbclid', ['total_amount' => 25, 'receive_date' => $receiveDate], 'default', $trackingDate);

    $this->runExport();
    // Make sure it is only sent once.
    $this->runExport();

    $this->assertCount(1, $this->metaRequests);
    $body = $this->getBody($this->metaRequests[0]);
    $this->assertEquals([
      'event_name' => 'Donate',
      'event_time' => strtotime($receiveDate),
      'event_id' => (string) $contributionID,
      'action_source' => 'website',
      'event_source_url' => 'https://donate.wikimedia.org/',
      'user_data' => ['fbc' => 'fb.1.' . (strtotime($trackingDate) * 1000) . '.test-fbclid'],
      'custom_data' => ['value' => 25, 'currency' => 'USD'],
    ], $this->getEvent($body['data'], 'event_id', $contributionID));
    $this->assertEquals('sent', $this->getExportStatus($contributionID, 'fbclid'));
  }

  /**
   * A rejected conversion is marked failed and the rest of its batch sent.
   */
  public function testRejectedGoogleConversionIsMarkedFailed(): void {
    $goodID = $this->createConversion('gclid', 'good-gclid', [], 'good');
    $badID = $this->createConversion('gclid', 'bad-gclid', [], 'bad');
    $this->mockGoogle(fn(RequestInterface $request) => str_contains((string) $request->getBody(), 'bad-gclid')
      ? new Response(400, [], '{"error": "invalid gclid"}')
      : new Response(200, [], '{}'));

    $this->runExport();

    $this->assertEquals('sent', $this->getExportStatus($goodID, 'gclid'));
    $this->assertEquals('failed', $this->getExportStatus($badID, 'gclid'));
  }

  /**
   * A Meta invalid parameter error marks the conversion failed.
   */
  public function testRejectedMetaConversionIsMarkedFailed(): void {
    $goodID = $this->createConversion('fbclid', 'good-fbclid', [], 'good');
    $badID = $this->createConversion('fbclid', 'bad-fbclid', [], 'bad');
    $this->mockMeta(fn(RequestInterface $request) => str_contains((string) $request->getBody(), 'bad-fbclid')
      ? new Response(400, [], '{"error": {"code": 100, "message": "Invalid parameter"}}')
      : new Response(200, [], '{"events_received": 1}'));

    $this->runExport();

    $this->assertEquals('sent', $this->getExportStatus($goodID, 'fbclid'));
    $this->assertEquals('failed', $this->getExportStatus($badID, 'fbclid'));
  }

  /**
   * Every conversion rejected throws rather than marking them failed.
   */
  public function testAllConversionsRejectedThrows(): void {
    $this->createConversion('gclid', 'test-gclid-1', [], 'first');
    $this->createConversion('gclid', 'test-gclid-2', [], 'second');
    $this->mockGoogle(fn() => new Response(400, [], '{"error": "invalid conversion action"}'));

    $this->expectException(\CRM_Core_Exception::class);
    $this->runExport();
  }

  /**
   * Dry run asks Google to validate only, sends nothing to Meta and records nothing.
   */
  public function testDryRunRecordsNothing(): void {
    $googleID = $this->createConversion('gclid', 'test-gclid', [], 'google');
    $metaID = $this->createConversion('fbclid', 'test-fbclid', [], 'meta');

    $this->runExport(TRUE);

    $this->assertTrue($this->getBody($this->googleRequests[0])['validateOnly']);
    $this->assertCount(0, $this->metaRequests);
    $this->assertNull($this->getExportStatus($googleID, 'gclid'));
    $this->assertNull($this->getExportStatus($metaID, 'fbclid'));
  }

  private function createConversion(string $adParam, string $clickID, array $contribution = [], string $identifier = 'default', string $trackingDate = 'now'): int {
    $contribution['contact_id'] ??= $this->createIndividual(self::ELIGIBLE_ADDRESS, $identifier);
    $contributionID = $this->createContribution($contribution + ['Gift_Data.Appeal' => 'paidsocial'], $identifier)['id'];
    // Older than the export's wait for monthly converts.
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution SET created_date = %1 WHERE id = %2', [
      1 => [date('YmdHis', strtotime('-10 minutes')), 'Timestamp'],
      2 => [$contributionID, 'Integer'],
    ]);
    $this->createContributionTracking([
      'contribution_id' => $contributionID,
      'tracking_date' => $trackingDate,
      'ad_param_id:name' => $adParam,
      'ad_click_identifier' => $clickID,
    ], $identifier);
    return $contributionID;
  }

  private function getBody(array $transaction): array {
    return json_decode((string) $transaction['request']->getBody(), TRUE);
  }

  private function getEvent(array $events, string $idKey, int $contributionID): ?array {
    foreach ($events as $event) {
      if ($event[$idKey] === (string) $contributionID) {
        return $event;
      }
    }
    return NULL;
  }

  private function getExportStatus(int $contributionID, string $destination): ?string {
    return AdConversionExport::get(FALSE)
      ->addSelect('status_id:name')
      ->addWhere('contribution_id', '=', $contributionID)
      ->addWhere('destination_id:name', '=', $destination)
      ->execute()->first()['status_id:name'] ?? NULL;
  }

  /**
   * Run the export against the mocked networks.
   */
  private function runExport(bool $isDryRun = FALSE): void {
    $action = new class('AdConversionExport', 'adNetworkExport', [$this->google, $this->meta]) extends AdNetworkExport {

      public function __construct(string $entityName, string $actionName, private readonly array $networks) {
        parent::__construct($entityName, $actionName);
      }

      protected function getAdNetworks(): array {
        return $this->networks;
      }

    };
    $action->setCheckPermissions(FALSE)->setIsDryRun($isDryRun)->execute();
  }

  private function mockGoogle(callable $respond): void {
    $this->google = new class($this->mockClient($respond, $this->googleRequests)) extends GoogleDataManagerApi {

      public function __construct(private readonly Client $mockClient) {}

      protected function getClient(): Client {
        return $this->mockClient;
      }

      protected function getCredentials(): array {
        return array_fill_keys($this->requiredCredentials, 'test');
      }

    };
  }

  private function mockMeta(callable $respond): void {
    $this->meta = new class($this->mockClient($respond, $this->metaRequests)) extends MetaConversionsApi {

      public function __construct(private readonly Client $mockClient) {}

      protected function getClient(): Client {
        return $this->mockClient;
      }

      protected function getCredentials(): array {
        return array_fill_keys($this->requiredCredentials, 'test');
      }

    };
  }

  private function mockClient(callable $respond, array &$history): Client {
    $handlerStack = HandlerStack::create(fn(RequestInterface $request) => Create::promiseFor($respond($request)));
    $handlerStack->push(Middleware::history($history));
    return new Client(['handler' => $handlerStack]);
  }

}
