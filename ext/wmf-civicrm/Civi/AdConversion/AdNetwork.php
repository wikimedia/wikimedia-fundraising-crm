<?php

namespace Civi\AdConversion;

use GuzzleHttp\Client;

/**
 * An ad network that accepts click conversions.
 *
 * To add a network, extend this and add it to AdNetworkExport::getAdNetworks().
 */
abstract class AdNetwork {

  /**
   * The ad_param option name of this network's click ID, also its export destination.
   */
  public string $destination;

  /**
   * Conversions older than this strtotime offset are not sent.
   */
  public string $maxAge;

  public int $batchSize;

  /**
   * Keys that must be set in this network's ad_network_credentials for it to be used.
   */
  protected array $requiredCredentials;

  /**
   * Seconds to wait for a response, so a stalled connection can't hang the job.
   */
  protected const TIMEOUT = 30;

  public function isConfigured(): bool {
    $credentials = $this->getCredentials();
    foreach ($this->requiredCredentials as $key) {
      if (empty($credentials[$key])) {
        return FALSE;
      }
    }
    return TRUE;
  }

  abstract public function buildEvent(array $conversion): array;

  /**
   * @throws \Civi\AdConversion\RejectedEventsException
   *   If the network rejected the events as invalid.
   * @throws \CRM_Core_Exception
   * @throws \GuzzleHttp\Exception\GuzzleException
   */
  abstract public function send(array $events, bool $isDryRun): void;

  protected function getCredentials(): array {
    return \CRM_Utils_Constant::value('AD_NETWORK_CREDENTIALS', [])[mb_strtolower($this->getName())] ?? [];
  }

  protected function getClient(): Client {
    return new Client(['timeout' => self::TIMEOUT]);
  }

  /**
   * The destination's option label, e.g. Google.
   */
  public function getName(): string {
    return array_column(\Civi::entity('AdConversionExport')->getOptions('destination_id'), 'label', 'name')[$this->destination];
  }

}
