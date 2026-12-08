<?php

namespace Civi\Api4\Action\AdConversionExport;

use Civi\Api4\ContributionTracking;
use Civi\Api4\ExchangeRate;

/**
 * Gets completed ad click conversions not yet exported to a destination.
 */
trait ConversionsTrait {

  /**
   * US states whose privacy laws prevent us from sharing these conversions.
   */
  private const EXCLUDED_STATES = ['CO', 'DE', 'MD', 'MN', 'NJ', 'OR'];

  /**
   * Wait this long after a donation is recorded, so we have time for
   * monthly convert and auto-merge to happen.
   */
  private const MIN_AGE = '-6 minutes';

  /**
   * @param string $destination
   *   The ad_param option name of the export destination.
   * @param string $maxAge
   *   Conversions older than this strtotime offset are skipped.
   * @param string|null $clickType
   *   Only conversions from this kind of click, e.g. gclid, or NULL for all.
   *
   * @return array
   *   Conversions keyed by contribution ID, with amounts in USD.
   *
   * @throws \CRM_Core_Exception
   */
  private function getConversions(string $destination, string $maxAge, ?string $clickType = NULL): array {
    $query = ContributionTracking::get(FALSE)
      ->addSelect(
        'contribution_id', 'ad_param_id:name', 'ad_click_identifier', 'tracking_date', 'utm_campaign', 'utm_medium', 'utm_source',
        'contribution_id.receive_date', 'contribution_id.total_amount', 'contribution_id.contribution_recur_id',
        'contribution_id.contact_id.created_date', 'recur.frequency_unit',
        'ppmc.id', 'ppmc.amount', 'ppmc.currency', 'ppmc.frequency_unit'
      )
      ->addJoin('ContributionRecur AS recur', 'LEFT', ['recur.id', '=', 'contribution_id.contribution_recur_id'])
      // A monthly convert after a one-time donation is created with the donation's order ID.
      ->addJoin('ContributionRecur AS ppmc', 'LEFT', ['ppmc.invoice_id', '=', 'contribution_id.invoice_id'])
      ->addJoin('AdConversionExport AS export', 'LEFT',
        ['export.contribution_id', '=', 'contribution_id'],
        ['export.destination_id', '=', \CRM_Core_PseudoConstant::getKey('CRM_Wmf_DAO_AdConversionExport', 'destination_id', $destination)]
      )
      ->addWhere('export.id', 'IS NULL')
      ->addWhere('contribution_id.contribution_status_id:name', '=', 'Completed')
      ->addWhere('contribution_id.Gift_Data.Appeal', 'IN', \Civi::settings()->get('wmf_ad_conversion_appeals'))
      // A primary address in the US, outside the excluded states. No state or
      // no country is also excluded.
      ->addWhere('contribution_id.contact_id.address_primary.country_id.iso_code', '=', 'US')
      ->addWhere('contribution_id.contact_id.address_primary.state_province_id.abbreviation', 'NOT IN', self::EXCLUDED_STATES)
      ->addWhere('contribution_id.receive_date', '>=', $maxAge)
      ->addWhere('contribution_id.created_date', '<', self::MIN_AGE)
      ->addOrderBy('contribution_id');
    if ($clickType) {
      $query->addWhere('ad_param_id:name', '=', $clickType);
    }
    else {
      $query->addWhere('ad_param_id', 'IS NOT NULL');
    }

    $conversions = [];
    foreach ($query->execute() as $row) {
      $receiveDate = $row['contribution_id.receive_date'];
      $otgAmount = $recurringAmount = $frequency = NULL;
      if ($row['contribution_id.contribution_recur_id']) {
        $recurringAmount = $row['contribution_id.total_amount'];
        $frequency = $row['recur.frequency_unit'];
        $annualValue = $frequency === 'month' ? $recurringAmount * 12 : $recurringAmount;
      }
      else {
        $otgAmount = $annualValue = $row['contribution_id.total_amount'];
        if ($row['ppmc.id']) {
          $recurringAmount = $row['ppmc.amount'];
          if ($row['ppmc.currency'] !== 'USD') {
            $recurringAmount = ExchangeRate::convert(FALSE)
              ->setFromAmount((string) $recurringAmount)
              ->setFromCurrency($row['ppmc.currency'])
              ->setTimestamp($receiveDate)
              ->execute()->first()['amount'];
          }
          $frequency = $row['ppmc.frequency_unit'];
          if ($frequency === 'month') {
            // PPMC doesn't start until the next month, so only 11 in the year
            $annualValue += $recurringAmount * 11;
          }
        }
      }
      $conversions[$row['contribution_id']] = [
        'contribution_id' => $row['contribution_id'],
        'click_type' => $row['ad_param_id:name'],
        'click_id' => $row['ad_click_identifier'],
        'tracking_date' => $row['tracking_date'],
        'utm_campaign' => $row['utm_campaign'],
        'utm_medium' => $row['utm_medium'],
        'utm_source' => $row['utm_source'],
        'receive_date' => $receiveDate,
        'contact_created_date' => $row['contribution_id.contact_id.created_date'],
        'otg_amount' => $otgAmount,
        'monthly_amount' => $frequency === 'month' ? $recurringAmount : NULL,
        'annual_amount' => $frequency === 'year' ? $recurringAmount : NULL,
        'annual_value' => round($annualValue, 2),
      ];
    }
    return $conversions;
  }

}
