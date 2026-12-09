<?php

namespace Civi\WMFHelper;

use Civi\Core\Exception\DBQueryException;
use Civi\Core\Transaction\Manager;

class Database {

  /**
   * Multiple-database transaction around your callback.
   *
   * FIXME: This is not even two-phase locking.  If any commit fails, the dbs
   * become inconsistent.
   *
   * @param callable $callback
   * @param array $params
   *
   * @return mixed
   *   The result of the function call.
   *
   * @throws \Exception
   */
  static function transactionalCall($callback, $params) {
    \Civi::log('wmf')->info('Beginning DB transaction');
    $native_civi_transaction = new \CRM_Core_Transaction();

    try {
      // Do the thing itself
      $result = call_user_func_array($callback, $params);

      // Detect if anything has marked the native Civi transaction for
      // rollback, and do not proceed if so.
      if (self::isNativeTxnRolledBack()) {
        throw new \RuntimeException(
          'Civi Transaction was marked for rollback and Exception was suppressed'
        );
      }
    }
    catch (\Exception $ex) {
      \Civi::log('wmf')->info('wmf_common: Aborting DB transaction.');
      $native_civi_transaction->rollback();
      throw $ex;
    }

    \Civi::log('wmf')->info('wmf_common: Committing DB transaction');
    $native_civi_transaction->commit();
    return $result;
  }

  public static function isNativeTxnRolledBack() {
    if (!empty($GLOBALS['CIVICRM_TEST_CASE'])) {
      return FALSE;
    }
    $frame = Manager::singleton()->getFrame();
    return $frame && $frame->isRollbackOnly();
  }

  /**
   * Is this database contention?
   *
   * Constraint violations occur when data is rolled back to resolve a deadlock.
   * 1467 "Failed to read auto-increment value" is a timeout on the table's
   * auto-increment lock, e.g. while a large insert ... select holds it.
   */
  public static function isDatabaseContention(\Throwable $e): bool {
    return $e instanceof DBQueryException
      && (in_array($e->getDBErrorMessage(), ['constraint violation', 'deadlock', 'database lock timeout'], TRUE)
        || $e->getSQLErrorCode() === 1467);
  }

}
