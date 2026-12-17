<?php

namespace Civi\Api4;

/**
 * BatchJournal entity - the journals Intacct has confirmed for a batch.
 *
 * Provided by the WMF CiviCRM extension.
 * @searchable secondary
 * @package Civi\Api4
 */
class BatchJournal extends Generic\DAOEntity {

  public static function permissions(): array {
    $permissions = parent::permissions();
    $permissions['get'] = ['access CiviContribute'];
    return $permissions;
  }

}
