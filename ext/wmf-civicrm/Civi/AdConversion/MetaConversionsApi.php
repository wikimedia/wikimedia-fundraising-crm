<?php

namespace Civi\AdConversion;

use GuzzleHttp\Exception\ClientException;

/**
 * Sends click conversions to a Meta dataset via the Conversions API.
 */
class MetaConversionsApi extends AdNetwork {

  private const API_URL = 'https://graph.facebook.com/v26.0/';

  /**
   * Meta requires a source URL for website events.
   */
  private const EVENT_SOURCE_URL = 'https://donate.wikimedia.org/';

  public string $destination = 'fbclid';

  /**
   * Meta rejects the whole request if any event is more than 7 days old.
   */
  public string $maxAge = '-7 days';

  /**
   * Meta's limit on events per request.
   */
  public int $batchSize = 1000;

  protected array $requiredCredentials = ['dataset_id', 'access_token'];

  public function buildEvent(array $conversion): array {
    return [
      'event_name' => 'Donate',
      'event_time' => strtotime($conversion['receive_date']),
      'event_id' => (string) $conversion['contribution_id'],
      'action_source' => 'website',
      'event_source_url' => self::EVENT_SOURCE_URL,
      'user_data' => [
        // Meta wants the time we first saw the fbclid concatenated in here.
        'fbc' => 'fb.1.' . (strtotime($conversion['tracking_date']) * 1000) . '.' . $conversion['click_id'],
      ],
      'custom_data' => [
        'value' => $conversion['annual_value'],
        'currency' => 'USD',
      ],
    ];
  }

  public function send(array $events, bool $isDryRun): void {
    // Meta has no validate-only mode, so a dry run sends nothing.
    if ($isDryRun) {
      return;
    }
    $credentials = $this->getCredentials();
    $body = [
      'data' => $events,
      'access_token' => $credentials['access_token'],
    ];
    if (!empty($credentials['test_event_code'])) {
      $body['test_event_code'] = $credentials['test_event_code'];
    }
    try {
      $this->getClient()->post(self::API_URL . $credentials['dataset_id'] . '/events', ['json' => $body]);
    }
    catch (ClientException $e) {
      $response = (string) $e->getResponse()->getBody();
      // Graph API reports invalid events as error 100, invalid parameter.
      if ((json_decode($response, TRUE)['error']['code'] ?? NULL) === 100) {
        throw new RejectedEventsException($response);
      }
      throw $e;
    }
  }

}
