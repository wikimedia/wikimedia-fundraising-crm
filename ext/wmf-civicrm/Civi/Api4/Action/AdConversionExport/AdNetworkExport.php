<?php

namespace Civi\Api4\Action\AdConversionExport;

use Civi\AdConversion\AdNetwork;
use Civi\AdConversion\GoogleDataManagerApi;
use Civi\AdConversion\MetaConversionsApi;
use Civi\AdConversion\RejectedEventsException;
use Civi\Api4\AdConversionExport;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;

/**
 * Send completed ad click conversions to the ad network the click came from.
 *
 * @method $this setIsDryRun(bool $isDryRun)
 */
class AdNetworkExport extends AbstractAction {

  use ConversionsTrait;

  /**
   * Have the ad network validate the conversions without recording them.
   *
   * Google offers this option, Meta does not.
   *
   * @var bool
   */
  protected bool $isDryRun = FALSE;

  /**
   * @throws \CRM_Core_Exception
   */
  public function _run(Result $result): void {
    $failedNetworks = [];
    foreach ($this->getAdNetworks() as $network) {
      if (!$network->isConfigured()) {
        \Civi::log('wmf')->warning('Ad conversion export for {network} skipped, its credentials are not configured', [
          'network' => $network->getName(),
        ]);
        continue;
      }
      try {
        $result[] = $this->export($network);
      }
      catch (\Exception $e) {
        \Civi::log('wmf')->error('Ad conversion export for {network} failed: {message}', [
          'network' => $network->getName(),
          'message' => $e->getMessage(),
        ]);
        $failedNetworks[] = $network->getName();
      }
    }
    if ($failedNetworks) {
      throw new \CRM_Core_Exception('Ad conversion export failed for ' . implode(', ', $failedNetworks));
    }
  }

  /**
   * @return \Civi\AdConversion\AdNetwork[]
   */
  protected function getAdNetworks(): array {
    return [
      new GoogleDataManagerApi(),
      new MetaConversionsApi(),
    ];
  }

  /**
   * @throws \CRM_Core_Exception
   * @throws \GuzzleHttp\Exception\GuzzleException
   */
  private function export(AdNetwork $network): array {
    $sent = $failed = 0;
    foreach (array_chunk($this->getEvents($network), $network->batchSize, TRUE) as $batch) {
      if ($this->send($network, $batch)) {
        $statuses = array_fill_keys(array_keys($batch), 'sent');
      }
      elseif (count($batch) === 1) {
        $statuses = array_fill_keys(array_keys($batch), 'failed');
      }
      else {
        // Google rejects a whole batch if there are errors, so we retry one by one to find which.
        // Meta doesn't, but we still retry to find out which (re-sending them is no-op)
        $statuses = [];
        foreach ($batch as $contributionID => $event) {
          try {
            $statuses[$contributionID] = $this->send($network, [$contributionID => $event]) ? 'sent' : 'failed';
          }
          catch (\Exception $e) {
            // Record the ones already sent so they aren't sent again next run.
            if ($statuses && !$this->isDryRun) {
              $this->record($network->destination, $statuses);
            }
            throw $e;
          }
        }
        if (!in_array('sent', $statuses, TRUE)) {
          throw new \CRM_Core_Exception('Every ad conversion in the batch was rejected, check the configuration');
        }
      }
      if (!$this->isDryRun) {
        $this->record($network->destination, $statuses);
      }
      $sent += count(array_keys($statuses, 'sent', TRUE));
      $failed += count(array_keys($statuses, 'failed', TRUE));
    }
    return ['destination' => $network->destination, 'sent' => $sent, 'failed' => $failed];
  }

  /**
   * @return array
   *   Events keyed by contribution ID.
   *
   * @throws \CRM_Core_Exception
   */
  private function getEvents(AdNetwork $network): array {
    $events = [];
    foreach ($this->getConversions($network->destination, $network->maxAge, $network->destination) as $contributionID => $conversion) {
      $events[$contributionID] = $network->buildEvent($conversion);
    }
    return $events;
  }

  /**
   * @param \Civi\AdConversion\AdNetwork $network
   * @param array $events
   *   Keyed by contribution ID.
   *
   * @return bool
   *   FALSE if the network rejected the event(s) as invalid.
   *
   * @throws \CRM_Core_Exception
   * @throws \GuzzleHttp\Exception\GuzzleException
   */
  private function send(AdNetwork $network, array $events): bool {
    try {
      $network->send(array_values($events), $this->isDryRun);
      return TRUE;
    }
    catch (RejectedEventsException $e) {
      if (count($events) === 1) {
        \Civi::log('wmf')->error('{network} rejected ad conversion for contribution {id}: {rejection}', [
          'network' => $network->getName(),
          'id' => array_key_first($events),
          'rejection' => $e->getMessage(),
        ]);
      }
      else {
        \Civi::log('wmf')->info('{network} rejected a batch of {count} ad conversions, sending them one at a time: {rejection}', [
          'network' => $network->getName(),
          'count' => count($events),
          'rejection' => $e->getMessage(),
        ]);
      }
      return FALSE;
    }
  }

  /**
   * @throws \CRM_Core_Exception
   */
  private function record(string $destination, array $statuses): void {
    $records = [];
    foreach ($statuses as $contributionID => $status) {
      $records[] = [
        'contribution_id' => $contributionID,
        'destination_id:name' => $destination,
        'status_id:name' => $status,
        'export_date' => 'now',
      ];
    }
    AdConversionExport::save(FALSE)->setRecords($records)->execute();
  }

}
