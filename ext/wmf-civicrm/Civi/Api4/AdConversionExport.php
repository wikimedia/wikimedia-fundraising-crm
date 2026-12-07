<?php

namespace Civi\Api4;

use Civi\Api4\Action\AdConversionExport\AdNetworkExport;
use Civi\Api4\Action\AdConversionExport\AgencyExport;

/**
 * AdConversionExport entity - ad click conversions exported to each destination.
 *
 * Provided by the WMF CiviCRM extension.
 * @searchable secondary
 * @package Civi\Api4
 */
class AdConversionExport extends Generic\DAOEntity {

  public static function adNetworkExport(bool $checkPermissions = TRUE): AdNetworkExport {
    return (new AdNetworkExport(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  public static function agencyExport(bool $checkPermissions = TRUE): AgencyExport {
    return (new AgencyExport(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

}
