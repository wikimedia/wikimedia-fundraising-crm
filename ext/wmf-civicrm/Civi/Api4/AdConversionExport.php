<?php

namespace Civi\Api4;

/**
 * AdConversionExport entity - ad click conversions exported to each destination.
 *
 * Provided by the WMF CiviCRM extension.
 * @searchable secondary
 * @package Civi\Api4
 */
class AdConversionExport extends Generic\DAOEntity {

  public static function permissions(): array {
    $permissions = parent::permissions();
    $permissions['get'] = ['access CiviContribute'];
    return $permissions;
  }

}
