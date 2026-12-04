<?php

namespace Civi\AdConversion;

use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;

/**
 * Sends click conversions to a Google Ads conversion action via the Data Manager API.
 */
class GoogleDataManagerApi extends AdNetwork {

  private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

  private const INGEST_URL = 'https://datamanager.googleapis.com/v1/events:ingest';

  private const SCOPE = 'https://www.googleapis.com/auth/datamanager';

  public string $destination = 'gclid';

  public string $maxAge = '-30 days';

  /**
   * Google allows more, but this is plenty.
   */
  public int $batchSize = 2000;

  protected array $requiredCredentials = ['client_email', 'private_key', 'customer_id', 'conversion_action_id'];

  private ?Client $client = NULL;

  public function buildEvent(array $conversion): array {
    return [
      'adIdentifiers' => ['gclid' => $conversion['click_id']],
      'conversionValue' => $conversion['annual_value'],
      'currency' => 'USD',
      'eventTimestamp' => (new \DateTime($conversion['receive_date']))->format(DATE_RFC3339),
      'transactionId' => (string) $conversion['contribution_id'],
      'eventSource' => 'WEB',
    ];
  }

  public function send(array $events, bool $isDryRun): void {
    $credentials = $this->getCredentials();
    $client = $this->getClient();
    try {
      $client->post(self::INGEST_URL, [
        'json' => [
          'destinations' => [
            [
              'operatingAccount' => [
                'accountType' => 'GOOGLE_ADS',
                'accountId' => $credentials['customer_id'],
              ],
              'productDestinationId' => $credentials['conversion_action_id'],
            ],
          ],
          'events' => $events,
          'validateOnly' => $isDryRun,
        ],
      ]);
    }
    catch (ClientException $e) {
      if ($e->getResponse()->getStatusCode() !== 400) {
        throw $e;
      }
      throw new RejectedEventsException((string) $e->getResponse()->getBody());
    }
  }

  /**
   * @throws \CRM_Core_Exception
   * @throws \GuzzleHttp\Exception\GuzzleException
   */
  protected function getClient(): Client {
    if (!$this->client) {
      $this->client = new Client([
        'headers' => ['Authorization' => 'Bearer ' . $this->getAccessToken()],
        'timeout' => self::TIMEOUT,
      ]);
    }
    return $this->client;
  }

  /**
   * Exchange a JWT signed with the service account key for an access token.
   *
   * @throws \CRM_Core_Exception
   * @throws \GuzzleHttp\Exception\GuzzleException
   */
  private function getAccessToken(): string {
    $credentials = $this->getCredentials();
    $now = time();
    $assertion = JWT::encode([
      'iss' => $credentials['client_email'],
      'scope' => self::SCOPE,
      'aud' => self::TOKEN_URL,
      'iat' => $now,
      'exp' => $now + 3600,
    ], $credentials['private_key'], 'RS256');
    $response = (new Client(['timeout' => self::TIMEOUT]))->post(self::TOKEN_URL, [
      'form_params' => [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $assertion,
      ],
    ]);
    return json_decode((string) $response->getBody(), TRUE)['access_token'];
  }

}
