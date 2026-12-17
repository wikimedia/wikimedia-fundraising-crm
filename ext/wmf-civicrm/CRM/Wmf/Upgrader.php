<?php /** @noinspection PhpUnused */

use Civi\Api4\Contribution;
use Civi\Api4\ContributionRecur;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\ExchangeRate;
use Civi\Api4\Group;
use Civi\Api4\Managed;
use Civi\Api4\OptionGroup;
use Civi\Api4\OptionValue;
use Civi\Api4\LocationType;
use Civi\Api4\WMFConfig;
use Civi\Api4\WMFContact;
use Civi\Api4\Email;
use Civi\Api4\Contact;
use Civi\Api4\Activity;
use Civi\Api4\ActivityContact;
use Civi\Api4\WMFDonor;
use Civi\Api4\Address;
use Civi\Api4\Country;
use Civi\Api4\Relationship;
use Civi\Api4\RelationshipType;
use Civi\Api4\UFField;
use Civi\QueueHelper;
use Civi\WMFHook\CalculatedData;
use CRM_Wmf_ExtensionUtil as E;
use League\Csv\Reader;

/**
 * Collection of upgrade steps.
 */
class CRM_Wmf_Upgrader extends CRM_Extension_Upgrader_Base {

  // By convention, functions that look like "function upgrade_NNNN()" are
  // upgrade tasks. They are executed in order (like Drupal's hook_update_N).

  /**
   * Example: Run an external SQL script when the module is installed.
   *
   * @throws \CRM_Core_Exception
   */
  public function install(): void {
    $settings = new CRM_Wmf_Upgrader_Settings();
    $settings->setWmfSettings();
    $this->addCustomFields();
    // Reset navigation on install.
    civicrm_api3('Navigation', 'reset', ['for' => 'report']);

    // Update es_MX display name to "Spanish (Latin America)"
    OptionValue::update(FALSE)
      ->addWhere('option_group_id:name', '=', 'languages')
      ->addWhere('name', '=', 'es_MX')
      ->addValue('label', 'Spanish (Latin America)')
      ->addValue('value', 'es_MX')
      ->execute();

    // Our name formatter likes to go dotless. Add this here so
    // it runs for dev installs but not again on prod
    OptionValue::update(FALSE)
      ->addWhere('option_group_id:name', '=', 'individual_suffix')
      ->addWhere('name', '=', 'Jr.')
      ->addValue('label', 'Jr')
      ->addValue('name', 'Jr')
      ->execute();

    // Bug: T115044 Add index to nick_name column as we have decided to use it for Benevity imports.
    CRM_Core_BAO_SchemaHandler::createIndexes(['civicrm_contact' => ['nick_name']]);

    // Bug: T228106 Add index to civicrm_activity.location.
    CRM_Core_BAO_SchemaHandler::createIndexes(['civicrm_activity' => ['location']]);

    /**
     * Add index to civicrm_country.iso_code.
     *
     * To hone the silverpop queries we really want to join on this so we need an index.
     *
     * Bug: T253152
     */
    $tables = ['civicrm_country' => ['iso_code']];
    CRM_Core_BAO_SchemaHandler::createIndexes($tables);
    $sql = file_get_contents(__DIR__ . '/../../../../vendor/wikimedia/smash-pig/Schema/mysql/001_CreatePendingTable.sql');
    $sql = preg_replace('/EXISTS pending/', 'EXISTS smashpig.pending', $sql);
    $this->executeSql($sql);
  }

  /**
   * Create WMF specific custom fields.
   *
   * @throws \CRM_Core_Exception
   */
  public function addCustomFields(): void {
    WMFConfig::syncCustomFields(FALSE)->execute();
  }

  /**
   * Create WMF specific custom fields.
   *
   * @throws \CRM_Core_Exception
   */
  public function syncGeocoders(): void {
    WMFConfig::syncGeocoders(FALSE)->execute();
  }

  /**
   * Example: Work with entities usually not available during the install step.
   *
   * This method can be used for any post-install tasks. For example, if a step
   * of your installation depends on accessing an entity that is itself
   * created during the installation (e.g., a setting or a managed entity), do
   * so here to avoid order of operation problems.
   *
   * In our case we should be confident the wmf donor table exists before adding
   * an index.
   */
  public function postInstall(): void {
    $this->syncGeocoders();
    /* Add combined index on entity_id and lifetime_including_endowment on wmf_donor table.
     *
     * In testing this made a significant difference when filtering for donors with
     * giving over x - which is a common usage.
     *
    */
    CRM_Core_DAO::executeQuery('ALTER TABLE wmf_donor ADD INDEX entity_total (entity_id, lifetime_including_endowment)');
    CRM_Core_BAO_SchemaHandler::safeRemoveFK('civicrm_activity', 'FK_civicrm_activity_original_id');
    $this->upgrade_4640();
  }

  /**
   * Example: Run an external SQL script when the module is uninstalled.
   */
  // public function uninstall() {
  //  $this->executeSqlFile('sql/my-uninstall.sql');
  // }

  /**
   * Example: Run a simple query when a module is enabled.
   */
  // public function enable() {
  //  CRM_Core_DAO::executeQuery('UPDATE foo SET is_active = 1 WHERE bar = "whiz"');
  // }

  /**
   * Example: Run a simple query when a module is disabled.
   */
  // public function disable() {
  //   CRM_Core_DAO::executeQuery('UPDATE foo SET is_active = 0 WHERE bar = "whiz"');
  // }

  /**
   * Run sql to remove end dates from ongoing recurring contributions.
   *
   * This appears to be a historical housekeeping issue. Some ongoing
   * contributions have end dates that appear to have been added a while ago.
   *
   * Bug: T283798
   *
   * @return TRUE on success
   * @throws Exception
   */
  public function upgrade_4200(): bool {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur
SET end_date = NULL WHERE id IN
(
  SELECT cr.id
  FROM civicrm_contribution_recur cr
  INNER JOIN civicrm_contribution c ON c.contribution_recur_id = cr.id
    AND cr.end_date IS NOT NULL
    AND cr.contribution_status_id NOT IN (3, 4)
    AND cr.cancel_reason IS NULL
  GROUP BY cr.id
  HAVING max(receive_date) > '2021-05-01'
);");
    return TRUE;
  }

  /**
   * Run sql to add end dates to old recurring contributions.
   *
   * This just adds them to those that are a couple of years
   * in an attempt to deal with the more legacy data.
   *
   * Bug: T283798
   *
   * @return TRUE on success
   * @throws Exception
   * @noinspection SqlWithoutWhere
   */
  public function upgrade_4201(): bool {
    // tested on staging Query OK, 4040 rows affected (24.646 sec)
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_contribution_recur cr
      INNER JOIN (
        SELECT cr.id, MAX(receive_date) mx
        FROM civicrm_contribution_recur cr
          LEFT JOIN civicrm_contribution c ON c.contribution_recur_id = cr.id
        WHERE end_date IS NULL
        AND cr.cancel_date IS NULL AND cr.contribution_status_id NOT IN(3,4)
        GROUP BY cr.id HAVING mx < '2019-06-01'
      ) as a
        ON a.id = cr.id
      SET cr.end_date = a.mx
    ");
    return TRUE;
  }

  /**
   * Run sql to remove end dates from ongoing recurring contributions.
   *
   * This appears to be a historical housekeeping issue. Some ongoing
   * contributions have end dates that appear to have been added a while ago.
   *
   * Note that the above query did this but required cancel_reason to be null.
   * There are 8796 rows where cancel reason is one of the 2 in the new query.
   * All of these have cancel_dates in 2018 and in fact the inclusion of both
   * cr.end_date < '2019-01-01' AND
   * cr.cancel_reason IN ('(auto) backfilled automated cancel', '(auto) backfilled automated Expiration notification')
   *
   * is for clarity - either can be removed without altering the result set.
   *
   * Bug: T283798
   *
   * @return TRUE on success
   * @throws Exception
   *
   * @noinspection SqlWithoutWhere
   */
  public function upgrade_4203(): bool {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur
SET end_date = NULL WHERE id IN
(
  SELECT cr.id
  FROM civicrm_contribution_recur cr
  INNER JOIN civicrm_contribution c ON c.contribution_recur_id = cr.id
    AND cr.end_date IS NOT NULL
    AND cr.end_date < '2019-01-01'
    AND cr.contribution_status_id NOT IN (3, 4)
    AND cr.cancel_reason IN ('(auto) backfilled automated cancel', '(auto) backfilled automated Expiration notification')
  GROUP BY cr.id
  HAVING max(receive_date) > '2021-05-01'
);");

    // Also set contribution_status_id to IN PROGRESS for contributions
    // with future planned payments and a status of 'Completed'
    // I found 328 of these - all created before our fix to have
    // a default of 'Pending' in Feb 2021.
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET contribution_status_id = 5  WHERE next_sched_contribution_date > '2021-09-01' AND contribution_status_id = 1");

    // And set end dates for past 'completed' recurring contributions.
    // 4084 rows in set (0.267 sec)
    // Note I'm setting the goal of all completed contributions
    // having an end_date to get us to some sort of data integrity.
    // This doesn't quite get us there - but gets the number down
    // for a bit more analysis
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_contribution_recur cr
      INNER JOIN (
        SELECT cr.id, cr.contact_id, start_date, MAX(receive_date) mx
        FROM civicrm_contribution_recur cr
          LEFT JOIN civicrm_contribution c ON c.contribution_recur_id = cr.id
        WHERE end_date IS NULL
        AND cr.cancel_date IS NULL
        AND cr.contribution_status_id = 1
        AND next_sched_contribution_date < '2021-05-01'
        GROUP BY cr.id HAVING mx < '2021-05-01'
      ) as a
        ON a.id = cr.id
      SET cr.end_date = a.mx
    ");

    return TRUE;
  }

  /**
   * Run sql to update the contribution_status of duplicated Adyen records to cancelled (3)
   *
   * Bug: T290177
   *
   * @return TRUE on success
   * @throws Exception
   */
  public function upgrade_4205(): bool {
    // 144 expected updates
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_contribution c_payments
      SET
          c_payments.contribution_status_id = 3
      WHERE
          id IN (SELECT
                  c_payments.id
              FROM
                  civicrm_contribution c_payments
                      INNER JOIN
                  wmf_contribution_extra x_payments ON x_payments.entity_id = c_payments.id
                      AND x_payments.source_type = 'payments'
                      AND x_payments.gateway = 'adyen'
                      INNER JOIN
                  civicrm_contribution c_ipn ON c_payments.contact_id = c_ipn.contact_id
                      AND c_payments.total_amount = c_ipn.total_amount
                      AND c_ipn.receive_date > '2021-08-31'
                      INNER JOIN
                  wmf_contribution_extra x_ipn ON x_ipn.entity_id = c_ipn.id
                      AND x_ipn.source_type = 'listener'
              WHERE
                  c_payments.receive_date > '2021-08-31'
              GROUP BY c_payments.id
              ORDER BY c_payments.id DESC)");
    return TRUE;
  }

  /**
   * Fix up the last 'completed' oddities for 'Completed' recurring contributions.
   *
   * After previous fix ups we still have 1971 'completed' contributions with
   * no end date or cancel date. I have determined that 10 of these are in progress
   * and the rest should have an end date. The 3 queries in this update should clear
   * them all out & we should hopefully be done with this data snafu.
   * Bug: T283798
   *
   * @return TRUE on success
   * @noinspection SqlWithoutWhere
   */
  public function upgrade_4206(): bool {
    // Step 1 - set status to 'in progress' where the contributions are genuinely ongoing
    // there are 10 of these (only!).
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_contribution_recur SET contribution_status_id = 5
      WHERE id IN (
        SELECT cr.id
        FROM civicrm_contribution_recur cr
          LEFT JOIN civicrm_contribution c ON c.contribution_recur_id = cr.id
        WHERE end_date IS NULL
           AND cr.cancel_date IS NULL
           AND cr.contribution_status_id = 1
           AND next_sched_contribution_date > NOW()
        GROUP BY cr.id HAVING max(receive_date) > '2021-08-01'
        )
    ");

    // Step 2 - set end_date to max(receive_date) where contributions have been
    // received but have stopped (76)
    // This is the same query as in 4203 but considering the ones
    // with no payments since the start of August as being completed.
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_contribution_recur cr
      INNER JOIN (
        SELECT cr.id, cr.contact_id, start_date, MAX(receive_date) mx
        FROM civicrm_contribution_recur cr
          LEFT JOIN civicrm_contribution c ON c.contribution_recur_id = cr.id
        WHERE end_date IS NULL
        AND cr.cancel_date IS NULL
        AND cr.contribution_status_id = 1
        AND next_sched_contribution_date < NOW()
        GROUP BY cr.id HAVING mx < '2021-08-01'
      ) as a
        ON a.id = cr.id
      SET cr.end_date = a.mx
    ");

    // Step 3 - update those with no contributions. Note that none of these started
    // after 28 Jan
    // 1885 rows.
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_contribution_recur SET end_date = start_date WHERE id IN (
        SELECT cr.id
        FROM civicrm_contribution_recur cr
          LEFT JOIN civicrm_contribution c ON c.contribution_recur_id = cr.id
        WHERE end_date IS NULL
          AND cr.cancel_date IS NULL
          AND cr.contribution_status_id = 1
          -- The start date filter is for clarity only
          -- no additional rows are filtered as a result
          AND cr.start_date < '2021-02-01'
          AND c.id IS NULL
     )
    ");
    return TRUE;
  }

  /**
   * Drop indexes on wmf_donor fields identified as not required to be searchable.
   *
   * Bug: T288721
   *
   * @return TRUE on success
   */
  public function upgrade_4207(): bool {
    $indexesToDrop = [
      'total_2006_2007',
      'total_2007_2008',
      'total_2008_2009',
      'total_2009_2010',
      'total_2010_2011',
      'total_2011_2012',
      'total_2012_2013',
      'total_2013_2014',
      'total_2014_2015',
      'total_2006',
      'total_2007',
      'total_2008',
      'total_2009',
      'total_2010',
      'total_2011',
      'total_2012',
      'total_2013',
      'total_2014',
      'change_2017_2018',
      'change_2018_2019',
      'change_2019_2020',
      'change_2020_2021',
      'change_2021_2022',
    ];

    $this->dropIndexes($indexesToDrop, 'wmf_donor');

    return TRUE;
  }

  /**
   * Drop indexes on wmf_donor fields identified as not required to be searchable.
   *
   * Bug: T288721
   *
   * @return TRUE on success
   */
  public function upgrade_4208(): bool {
    $this->dropIndexes(['total_2015', 'total_2014_2015'], 'wmf_donor');
    return TRUE;
  }

  /**
   * Drop indexes.
   *
   * @param array $oldIndexes
   * @param string $table
   */
  protected function dropIndexes(array $oldIndexes, string $table): void {
    $actions = [];
    foreach ($oldIndexes as $index) {
      if (CRM_Core_BAO_SchemaHandler::checkIfIndexExists($table, $index)) {
        $actions[] = ' DROP INDEX ' . $index;
      }
      if (CRM_Core_BAO_SchemaHandler::checkIfIndexExists($table, 'index_' . $index)) {
        $actions[] = ' DROP INDEX index_' . $index;
      }
    }
    CRM_Core_DAO::executeQuery('ALTER TABLE ' . $table . ' ' . implode(',', $actions));
  }

  /**
   * Fill new wmf_donor fields.
   *
   * Bug: T288721
   *
   * @return TRUE on success
   * @noinspection SqlWithoutWhere
   */
  public function upgrade_4209(): bool {
    CRM_Core_DAO::executeQuery("UPDATE wmf_donor
SET
    all_funds_total_2018_2019 = endowment_total_2018_2019 + total_2018_2019,
    all_funds_total_2019_2020 = endowment_total_2019_2020 + total_2019_2020,
    all_funds_total_2020_2021 = endowment_total_2020_2021 + total_2020_2021,
    all_funds_total_2021_2022 = endowment_total_2021_2022 + total_2021_2022,
    endowment_change_2020_2021 = endowment_total_2021 - endowment_total_2020,
    all_funds_change_2018_2019 = endowment_total_2019 + total_2019 - endowment_total_2018 - total_2018,
    all_funds_change_2019_2020 = endowment_total_2020 + total_2020 - endowment_total_2019 - total_2019,
    all_funds_change_2020_2021 = endowment_total_2021 + total_2021 - endowment_total_2020 - total_2020,
    all_funds_largest_donation = endowment_largest_donation + wmf_donor.largest_donation,
    all_funds_last_donation_date = IF(endowment_last_donation_date IS NOT NULL AND endowment_last_donation_date > last_donation_date, endowment_last_donation_date, last_donation_date),
    all_funds_first_donation_date = IF(endowment_first_donation_date IS NOT NULL AND endowment_first_donation_date < first_donation_date, endowment_first_donation_date, first_donation_date),
    all_funds_number_donations = number_donations + wmf_donor.endowment_number_donations
");
    return TRUE;
  }

  /**
   * Remove legacy field while triggers are off.
   *
   * Bug: T288721
   *
   * @return TRUE on success
   */
  public function upgrade_4210(): bool {
    CRM_Core_BAO_SchemaHandler::dropColumn('civicrm_event_carts', 'coupon_code');
    return TRUE;
  }

  /**
   * Fix column field type.
   *
   * Bug: T288721
   *
   * @return TRUE on success
   */
  public function upgrade_4212(): bool {
    CRM_Core_DAO::executeQuery(
      'ALTER TABLE wmf_donor

  MODIFY COLUMN `change_2017_2018` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `change_2018_2019` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `change_2019_2020` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `change_2020_2021` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `change_2021_2022` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `all_funds_change_2018_2019` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `all_funds_change_2019_2020` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `endowment_change_2020_2021` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `all_funds_change_2020_2021` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `all_funds_total_2021_2022` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `endowment_change_2021_2022` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `all_funds_change_2021_2022` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `change_2022_2023` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `endowment_change_2022_2023` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `all_funds_change_2022_2023` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `change_2023_2024` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `endowment_change_2023_2024` decimal(20,2) DEFAULT 0.00,
  MODIFY COLUMN `all_funds_change_2023_2024` decimal(20,2) DEFAULT 0.00

      '
    );
    return TRUE;
  }

  /**
   * Fix column field type in custom field table.
   *
   * Bug: T288721
   *
   * @return TRUE on success
   */
  public function upgrade_4215(): bool {
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_custom_field SET data_type = 'Money'
      WHERE data_type = 'Float' AND name IN (
      'change_2017_2018',
      'change_2018_2019',
      'change_2019_2020',
      'change_2020_2021',
      'change_2021_2022',
      'all_funds_change_2018_2019',
      'all_funds_change_2019_2020',
      'endowment_change_2020_2021',
      'all_funds_change_2020_2021',
      'all_funds_total_2021_2022',
      'endowment_change_2021_2022',
      'all_funds_change_2021_2022',
      'change_2022_2023',
      'endowment_change_2022_2023',
      'all_funds_change_2022_2023',
      'change_2023_2024',
      'endowment_change_2023_2024',
      'all_funds_change_2023_2024'
      )
    ");
    return TRUE;
  }

  /**
   * Run sql to reset the accidentally cancelled ideal recurring contributions during the token update when switching
   * from Adyen to Adyen Checkout
   *
   * Bug: T277120
   *
   * @return TRUE on success
   * @throws Exception
   */
  public function upgrade_4217(): bool {
    // 61 records
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_contribution_recur
      SET
          cancel_date = NULL,
          failure_count = 2,
          cancel_reason = NULL,
          contribution_status_id = 5,
          next_sched_contribution_date = '2021-10-08 00:00:00'
      WHERE
          id IN (SELECT
                  civicrm_contribution_recur.id
              FROM
                  civicrm_contribution_recur
                      INNER JOIN
                  civicrm_contact ON civicrm_contribution_recur.contact_id = civicrm_contact.id
              WHERE civicrm_contribution_recur.cycle_day = 2
                  AND civicrm_contribution_recur.payment_processor_id = 1
                  AND civicrm_contribution_recur.invoice_id IS NOT NULL
                  AND civicrm_contribution_recur.cancel_date > '2021-10-04 00:00'
                  AND civicrm_contribution_recur.cancel_date < '2021-10-04 23:59'
                  AND civicrm_contribution_recur.currency = 'EUR'
                  AND civicrm_contact.preferred_language = 'nl_NL')");
    return TRUE;
  }

  /**
   * Example: Run a slow upgrade process by breaking it up into smaller chunk.
   *
   * @return TRUE on success
   * @throws Exception
   */
  // public function upgrade_4202() {
  //   $this->ctx->log->info('Planning update 4202'); // PEAR Log interface

  //   $this->addTask(E::ts('Process first step'), 'processPart1', $arg1, $arg2);
  //   $this->addTask(E::ts('Process second step'), 'processPart2', $arg3, $arg4);
  //   $this->addTask(E::ts('Process second step'), 'processPart3', $arg5);
  //   return TRUE;
  // }
  // public function processPart1($arg1, $arg2) { sleep(10); return TRUE; }
  // public function processPart2($arg3, $arg4) { sleep(10); return TRUE; }
  // public function processPart3($arg5) { sleep(10); return TRUE; }

  /**
   * Example: Run an upgrade with a query that touches many (potentially
   * millions) of records by breaking it up into smaller chunks.
   *
   * @return TRUE on success
   * @throws Exception
   */
  // public function upgrade_4203() {
  //   $this->ctx->log->info('Planning update 4203'); // PEAR Log interface

  //   $minId = CRM_Core_DAO::singleValueQuery('SELECT coalesce(min(id),0) FROM civicrm_contribution');
  //   $maxId = CRM_Core_DAO::singleValueQuery('SELECT coalesce(max(id),0) FROM civicrm_contribution');
  //   for ($startId = $minId; $startId <= $maxId; $startId += self::BATCH_SIZE) {
  //     $endId = $startId + self::BATCH_SIZE - 1;
  //     $title = E::ts('Upgrade Batch (%1 => %2)', array(
  //       1 => $startId,
  //       2 => $endId,
  //     ));
  //     $sql = '
  //       UPDATE civicrm_contribution SET foobar = whiz(wonky()+wanker)
  //       WHERE id BETWEEN %1 and %2
  //     ';
  //     $params = array(
  //       1 => array($startId, 'Integer'),
  //       2 => array($endId, 'Integer'),
  //     );
  //     $this->addTask($title, 'executeSql', $sql, $params);
  //   }
  //   return TRUE;
  // }

  public function upgrade_4218(): bool {
    $oldOptionGroupId = CRM_Core_DAO::singleValueQuery(
      "SELECT option_group_id FROM civicrm_custom_field WHERE name = 'Endowment_Level'");
    if (!$oldOptionGroupId) {
      CRM_Core_DAO::executeQuery("INSERT INTO civicrm_option_group ( `name`, `title`, `is_active` ) VALUES ('Benefactor_Page_Listing_Endowment_Level', 'Benefactor Page Listing :: Endowment Level', 1)");
      $newOptionGroupId = CRM_Core_DAO::singleValueQuery(
        "SELECT id FROM civicrm_option_group WHERE name = 'Benefactor_Page_Listing_Endowment_Level'");
      if ($newOptionGroupId) {
        CRM_Core_DAO::executeQuery("INSERT INTO civicrm_option_value ( `option_group_id`, `label`, `value`, `name`, `filter`, `is_default`, `weight`, `description`, `is_optgroup`, `is_reserved`, `is_active` )
  VALUES ($newOptionGroupId, '$5m+', 1, '$5m+',  0,  0, 1, '', 0, 0, 1)");
        CRM_Core_DAO::executeQuery("INSERT INTO civicrm_option_value ( `option_group_id`, `label`, `value`, `name`, `filter`, `is_default`, `weight`, `description`, `is_optgroup`, `is_reserved`, `is_active` )
  VALUES ($newOptionGroupId, '$1m+', 2, '$5m+',  0,  0, 2, '', 0, 0, 1)");
        CRM_Core_DAO::executeQuery("INSERT INTO civicrm_option_value ( `option_group_id`, `label`, `value`, `name`, `filter`, `is_default`, `weight`, `description`, `is_optgroup`, `is_reserved`, `is_active` )
  VALUES ($newOptionGroupId, '$100k+', 3, '$5m+',  0,  0, 3, '', 0, 0, 1)");
        CRM_Core_DAO::executeQuery("INSERT INTO civicrm_option_value ( `option_group_id`, `label`, `value`, `name`, `filter`, `is_default`, `weight`, `description`, `is_optgroup`, `is_reserved`, `is_active` )
  VALUES ($newOptionGroupId, '$50k+', 4, '$5m+',  0,  0, 4, '', 0, 0, 1)");
        CRM_Core_DAO::executeQuery("INSERT INTO civicrm_option_value ( `option_group_id`, `label`, `value`, `name`, `filter`, `is_default`, `weight`, `description`, `is_optgroup`, `is_reserved`, `is_active` )
  VALUES ($newOptionGroupId, '$5k+', 5, '$5m+',  0,  0, 5, '', 0, 0, 1)");
        CRM_Core_DAO::executeQuery("INSERT INTO civicrm_option_value ( `option_group_id`, `label`, `value`, `name`, `filter`, `is_default`, `weight`, `description`, `is_optgroup`, `is_reserved`, `is_active` )
  VALUES ($newOptionGroupId, '$1k+', 6, '$5m+',  0,  0, 6, '', 0, 0, 1)");
        CRM_Core_DAO::executeQuery("UPDATE civicrm_custom_field SET option_group_id=$newOptionGroupId, html_type='Select' WHERE name = 'Endowment_Level'");
      }
    }
    return TRUE;
  }

  /**
   * @return true
   * remove the trailing number from email
   */
  public function upgrade_4219(): bool {
    // replace c0m to com
    CRM_Core_DAO::executeQuery("update civicrm_email set email = replace(email,'c0m' , 'com'), on_hold=0, hold_date=NULL where email like ('%@%.c0m')");
    // remove trailing number from domain if email contains '@'
    CRM_Core_DAO::executeQuery("update civicrm_email set email = left( email, length(email) - length(REGEXP_SUBSTR(reverse(email),'[0-9]+'))), on_hold=0, hold_date=NULL where SUBSTRING(email, length(email), 1) REGEXP '[0-9]' and email LIKE '%@%.%'");
    return TRUE;
  }

  /**
   * Remove unused option values.
   *
   * @return true
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4220(): bool {
    $optionGroups = OptionGroup::get(FALSE)
      ->addWhere('name', 'IN', [
        'individual_prefix',
        'individual_suffix',
        'languages',
      ])
      ->addSelect('id', 'name')->execute()->indexBy('name');

    $prefixOptions = $this->getInUseOptions('prefix_id');
    CRM_Core_DAO::executeQuery('
      DELETE FROM civicrm_option_value
      WHERE option_group_id = ' . $optionGroups['individual_prefix']['id'] . '
        AND value NOT IN (' . implode(',', $prefixOptions) . ')');

    $suffixOptions = $this->getInUseOptions('suffix_id');
    CRM_Core_DAO::executeQuery('
      DELETE FROM civicrm_option_value
      WHERE option_group_id = ' . $optionGroups['individual_suffix']['id'] . '
        AND value NOT IN (' . implode(',', $suffixOptions) . ')');

    $languages = $this->getInUseOptions('preferred_language');
    CRM_Core_DAO::executeQuery("
      DELETE FROM civicrm_option_value
      WHERE option_group_id = {$optionGroups['languages']['id']}
        -- extra cautionary check - only ones with cruft-for-labels
        AND label = name
        AND name NOT IN ('" . implode("', '", $languages) . "')");

    return TRUE;
  }

  /**
   * Remove unused option values.
   *
   * @return true
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4222(): bool {
    OptionValue::update(FALSE)
      ->addWhere('option_group_id.name', '=', 'email_greeting')
      ->addWhere('is_default', '=', TRUE)
      ->addWhere('filter', '=', 1)
      ->setValues([
        'label' => "Dear {if {contact.first_name|boolean} && {contact.last_name|boolean}}{contact.first_name}{else}donor{/if}",
        // Only the label really seems to matter but both feels more
        // consistent with the others.
        'name' => "Dear {if {contact.first_name|boolean} && {contact.last_name|boolean}}{contact.first_name}{else}donor{/if}",
      ])
      ->execute();
    return TRUE;
  }

  /**
   * Remove unused option values.
   *
   * @return true
   */
  public function upgrade_4230(): bool {
    CRM_Core_DAO::executeQuery(
      "UPDATE civicrm_address
      SET street_address = NULL
      WHERE street_address IN
      ('" . implode("','", $this->getBadStrings()) . "')"
    );
    return TRUE;
  }

  /**
   * Upgrade 4240 - Re-add new contribution tracking table, with minor tweaks.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4246(): bool {
    $this->ctx->log->info('Re-Add the contribution tracking table.');
    CRM_Core_DAO::executeQuery('DROP TABLE IF EXISTS civicrm_contribution_tracking');
    if (!CRM_Core_DAO::singleValueQuery("SHOW TABLES LIKE 'civicrm_contribution_tracking'")) {
      $this->executeSqlFile('sql/auto_install.sql');
    }
    return TRUE;
  }

  /**
   * Update addresses whose geocoding has gotten out of sync over the years.
   *
   * Bug: T334152
   *
   * On staging this was not insanely slow but we should probably turn
   * off queues to run.
   *
   * Query OK, 1102514 rows affected (1 min 24.345 sec)
   * Rows matched: 1102514  Changed: 1102514  Warnings: 0
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4250(): bool {
    CRM_Core_DAO::executeQuery('
      UPDATE civicrm_address a
      LEFT JOIN civicrm_geocoder_zip_dataset z
        ON z.postal_code = a.postal_code
      SET a.geo_code_1 = latitude,  a.geo_code_2 = longitude
      WHERE country_id = 1228 AND a.postal_code IS NOT NULL
        AND (z.latitude <> a.geo_code_1 OR z.longitude <> a.geo_code_2)
    ');
    return TRUE;
  }

  /**
   * Force dlocal trxn_id back to normal case instead of upper
   * for both civicrm_contribution trxn_id and wmf_contribution_extra gateway_txn_id
   * (see T335057)
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4251(): bool {
    CRM_Core_DAO::executeQuery(
      "UPDATE civicrm_contribution
       SET trxn_id=CONCAT(UPPER(SUBSTRING(trxn_id,1,POSITION('-' IN trxn_id))),LOWER(SUBSTRING(trxn_id,POSITION('-' IN trxn_id)+1)))
       WHERE trxn_id like '%DLOCAL%';"
    );
    CRM_Core_DAO::executeQuery(
      "UPDATE wmf_contribution_extra
       SET gateway_txn_id=CONCAT(UPPER(SUBSTRING(gateway_txn_id,1,1)),LOWER(SUBSTRING(gateway_txn_id,2)))
       WHERE gateway = 'dlocal';"
    );
    return TRUE;
  }

  /**
   * Set duplicate email thank you dates from accidental audit import. This will stop us from sending donors a
   * second thank you email.
   *
   * Bug:T324347
   *
   * There should be 3301 that did not get the second thank you email
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4253(): bool {
    CRM_Core_DAO::executeQuery('
      UPDATE civicrm_contribution
      SET thankyou_date="2023-04-22"
      WHERE trxn_id LIKE "DLOCAL 3%"
        AND thankyou_date IS NULL
        AND receive_date > "2023-04-20"
        AND receive_date < "2023-04-24"
    ');
    return TRUE;
  }

  /**
   * Restore some values that Rosie inadvertently deleted when she deleted the wrong option value.
   *
   * See https://phabricator.wikimedia.org/T337051#8915540
   *
   * Bug: T337051
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4260(): bool {
    CRM_Core_DAO::executeQuery("CREATE TEMPORARY TABLE rosie
     Select entity_id as contribution_id
      FROM log_civicrm_value_1_gift_data_7
     LEFT JOIN civicrm_contribution c ON c.id = entity_id
     WHERE log_conn_id ='6454c2d96e481JbZa'");
    CRM_Core_DAO::executeQuery('ALTER TABLE rosie ADD INDEX(contribution_id)');
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_value_1_gift_data_7
      INNER JOIN rosie ON entity_id = contribution_id
      SET appeal = 'Annual Fund Appeal 2022 - Mailing'
    ");
    return TRUE;
  }

  /**
   * T336891 Data Axle project - List pull from Civi.
   *
   * Segment 1 (GROUP ID: 1685 Gift of $50+ cumulatively in the last 5 years (Jan 1, 2018 - today)
   * Segment 6 (GROUP ID: 1686) Given at least $20+ each year for the last 3 years
   */
  public function upgrade_4284(): bool {
    // Segment 1 (GROUP ID: 1685 Gift of $50+ cumulatively in the last 5 years (Jan 1, 2018 - today)
    $segmentOneGroupId = CRM_Core_DAO::singleValueQuery(
      "SELECT id FROM civicrm_group WHERE title = 'Data Axle $50+ cumulative gift since 2018 T336891'");
    // below for local test, otherwise civicrm production already have this id as 1685 created
    if (!$segmentOneGroupId) {
      CRM_Core_DAO::executeQuery(
        "INSERT INTO civicrm_group (`name`, `title`, `description`, `is_active`, `visibility`, `group_type`) VALUES ('Data_Axle_50_cumulative_gift_si_1685' ,'Data Axle $50+ cumulative gift since 2018 T336891', 'Gift of $50+ cumulatively in the last 5 years (Jan 1, 2018 - today)', 1, 'User and User Admin Only', '1')");
      $segmentOneGroupId = CRM_Core_DAO::singleValueQuery(
        "SELECT id FROM civicrm_group WHERE title = 'Data Axle $50+ cumulative gift since 2018 T336891'");
    }
    $segmentOneContacts = CRM_Core_DAO::executeQuery(
      "SELECT a.id FROM civicrm_contact a JOIN (SELECT contact_id FROM civicrm_contribution WHERE receive_date > '2018-01-01' GROUP BY contact_id HAVING sum(total_amount) >= 50) b ON a.id = b.contact_id
    JOIN civicrm_address ca ON a.id = ca.id AND ca.is_primary = 1
    AND ca.country_id = 1228 AND ca.street_address <> ''
    WHERE a.contact_type = 'Individual' AND a.is_deceased = 0 AND a.is_deleted = 0
    AND a.is_opt_out = 0;");
    $segmentOneContactIds = [];
    while ($segmentOneContacts->fetch()) {
      if (isset($segmentOneContacts->id)) {
        $segmentOneContactIds[] = $segmentOneContacts->id;
      }
    }
    $this->insertContacts($segmentOneContactIds, $segmentOneGroupId);

    // Segment 6 (GROUP ID: 1686) Given at least $20+ each year for the last 3 years
    $segmentSixGroupId = CRM_Core_DAO::singleValueQuery(
      "SELECT id FROM civicrm_group WHERE title = 'Data Axle $20+ each year since 2020 T336891'");
    // below for local test, otherwise civicrm production already have this id as 1686 created
    if (!$segmentSixGroupId) {
      CRM_Core_DAO::executeQuery(
        "INSERT INTO civicrm_group (`name`, `title`, `description`, `is_active`, `visibility`, `group_type`) VALUES ('Data_Axle_20_each_year_since_20_1686', 'Data Axle $20+ each year since 2020 T336891', 'Given at least $20+ each year for the last 3 years', 1, 'User and User Admin Only', '1')");
      $segmentSixGroupId = CRM_Core_DAO::singleValueQuery(
        "SELECT id FROM civicrm_group WHERE title = 'Data Axle $20+ each year since 2020 T336891'");
    }
    $segmentSixContacts = CRM_Core_DAO::executeQuery(
      "SELECT a.id FROM civicrm_contact a JOIN (SELECT contact_id as contact2223, sum(total_amount) AS amount2223 FROM civicrm_contribution WHERE receive_date BETWEEN '2022-06-08' AND '2023-06-07' GROUP BY contact_id HAVING amount2223 >= 20) b ON b.contact2223 = a.id
    JOIN (SELECT contact_id AS contact2122, sum(total_amount) AS amount2122 FROM civicrm_contribution WHERE receive_date BETWEEN '2021-06-08' AND '2022-06-07' GROUP BY contact_id HAVING amount2122 >= 20) c ON c.contact2122 = a.id
    JOIN (SELECT contact_id AS contact2021, sum(total_amount) AS amount2021 FROM civicrm_contribution WHERE receive_date BETWEEN '2020-06-08' AND '2021-06-07' GROUP BY contact_id HAVING amount2021 >= 20) d ON d.contact2021 = a.id
    JOIN civicrm_address ca ON a.id = ca.id AND ca.is_primary = 1
    AND ca.country_id = 1228 AND ca.street_address <> ''
    WHERE a.contact_type = 'Individual' AND a.is_deceased = 0 AND a.is_deleted = 0
    AND a.is_opt_out = 0");
    $segmentSixContactIds = [];
    while ($segmentSixContacts->fetch()) {
      if (isset($segmentSixContacts->id)) {
        $segmentSixContactIds[] = $segmentSixContacts->id;
      }
    }
    $this->insertContacts($segmentSixContactIds, $segmentSixGroupId);
    return TRUE;
  }

  /**
   * T336891 Data Axle project
   *
   * NEW Segment 1 (GROUP ID: 1685 Gift at least $50+ each year in the last 5 years (Jan 1, 2018 - today)
   *
   * @return bool
   */
  public function upgrade_4286(): bool {
    // NEW Segment 1 (GROUP ID: 1685 Gift at least $50+ each year in the last 5 years (Jan 1, 2018 - today)
    $segmentOneGroupId = CRM_Core_DAO::singleValueQuery(
      "SELECT id FROM civicrm_group WHERE title = 'Data Axle $50+ each year since 2018 T336891'");
    // below for local test, otherwise civicrm production already have this id as 1685 created
    if (!$segmentOneGroupId) {
      CRM_Core_DAO::executeQuery(
        "INSERT INTO civicrm_group (`name`, `title`, `description`, `is_active`, `visibility`, `group_type`) VALUES ('Data_Axle_50_each_year_since_20_1703' ,'Data Axle $50+ each year since 2018 T336891', 'Given at least $50+ each year for the last 5 years (Jan 1, 2018 - today)', 1, 'User and User Admin Only', '1')");
      $segmentOneGroupId = CRM_Core_DAO::singleValueQuery(
        "SELECT id FROM civicrm_group WHERE title = 'Data Axle $50+ each year since 2018 T336891'");
    }
    // remove
    $segmentOneContacts = CRM_Core_DAO::executeQuery(
      "SELECT a.id FROM civicrm_contact a JOIN (SELECT contact_id as contact2223, sum(total_amount) AS amount2223 FROM civicrm_contribution WHERE receive_date BETWEEN '2022-06-13' AND '2023-06-12' GROUP BY contact_id HAVING amount2223 >= 50) b ON b.contact2223 = a.id
    JOIN (SELECT contact_id AS contact2122, sum(total_amount) AS amount2122 FROM civicrm_contribution WHERE receive_date BETWEEN '2021-06-13' AND '2022-06-12' GROUP BY contact_id HAVING amount2122 >= 50) c ON c.contact2122 = a.id
    JOIN (SELECT contact_id AS contact2021, sum(total_amount) AS amount2021 FROM civicrm_contribution WHERE receive_date BETWEEN '2020-06-13' AND '2021-06-12' GROUP BY contact_id HAVING amount2021 >= 50) d ON d.contact2021 = a.id
    JOIN (SELECT contact_id AS contact1920, sum(total_amount) AS amount1920 FROM civicrm_contribution WHERE receive_date BETWEEN '2019-06-13' AND '2020-06-12' GROUP BY contact_id HAVING amount1920 >= 50) e ON e.contact1920 = a.id
    JOIN (SELECT contact_id AS contact1819, sum(total_amount) AS amount1819 FROM civicrm_contribution WHERE receive_date BETWEEN '2018-06-13' AND '2019-06-12' GROUP BY contact_id HAVING amount1819 >= 50) f ON f.contact1819 = a.id
    JOIN civicrm_address ca ON a.id = ca.id AND ca.is_primary = 1
    AND ca.country_id = 1228 AND ca.street_address <> ''
    WHERE a.contact_type = 'Individual' AND a.is_deceased = 0 AND a.is_deleted = 0
    AND a.is_opt_out = 0");
    $segmentOneContactIds = [];
    while ($segmentOneContacts->fetch()) {
      if (isset($segmentOneContacts->id)) {
        $segmentOneContactIds[] = $segmentOneContacts->id;
      }
    }
    $this->insertContacts($segmentOneContactIds, $segmentOneGroupId);
    return TRUE;
  }

  /**
   * Add Contacts to Group
   *
   * @param array $contacts
   * @param int $groupId
   */
  protected function insertContacts(array $contacts, int $groupId): void {
    if (count($contacts) > 0) {
      $sql = 'INSERT INTO civicrm_group_contact (`group_id`, `contact_id`, `status`) VALUES ';
      foreach ($contacts as $contact_id) {
        $sql .= '(' . $groupId . ',' . $contact_id . ', "Added"),';
      }
      $sql = substr_replace($sql, ';', -1);
      CRM_Core_DAO::executeQuery($sql);
    }
  }

  /**
   * Remove indexes from WMF Donor fields to permit adding new ones...
   *
   * Bug: T331919
   *
   * @return bool
   */
  public function upgrade_4300(): bool {
    $this->dropIndexes([
      'total_2015_2016',
      'total_2016',
      'total_2016_2017',
      'total_2017',
      'total_2017_2018',
      'total_2018',
      'total_2018_2019',
      'total_2019',
      'total_2019_2020',
      'total_2020',
      'total_2021',
      'total_2022',
      'all_funds_change_2018_2019',
      'all_funds_change_2019_2020',
      'all_funds_total_2018_2019',
      'all_funds_total_2019_2020',
      'endowment_total_2018',
      'endowment_total_2018_2019',
      'endowment_total_2019',
      'endowment_total_2019_2020',
      'endowment_total_2020',
      'endowment_total_2021',
      'endowment_total_2022',
    ], 'wmf_donor');
    return TRUE;
  }

  /**
   * Add new segment & wmf donor fields
   *
   * Bug: T331919 & T339067
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4305(): bool {
    $this->addCustomFields();
    return TRUE;
  }

  /**
   * Add new segment & status labels
   *
   * Bug: T339067
   *
   * Add the missing labels for segment fields.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4310(): bool {
    $fieldFinder = new CalculatedData();
    $fields = $fieldFinder->getWMFDonorFields();
    foreach (['donor_segment_id', 'donor_status_id'] as $fieldName) {
      $optionGroupID = CustomField::get(FALSE)
        ->addWhere('name', '=', $fieldName)
        ->addSelect('option_group_id')
        ->execute()->first()['option_group_id'];
      foreach ($fields[$fieldName]['option_values'] as $values) {
        $values['option_group_id'] = $optionGroupID;
        OptionValue::create(FALSE)
          ->setValues($values)->execute();
      }
    }
    return TRUE;
  }

  /**
   * Get the values actually used for the option.
   *
   * @param string $field
   *
   * @return array
   */
  private function getInUseOptions(string $field): array {
    $dbResult = CRM_Core_DAO::executeQuery("
      SELECT distinct $field as option_field FROM civicrm_contact
      WHERE $field IS NOT NULL
    ");
    $usedOptions = [];
    while ($dbResult->fetch()) {
      $usedOptions[] = $dbResult->option_field;
    }
    return $usedOptions;
  }

  /**
   * Use default in tokens rather than Smarty to prevent bus errors.
   *
   * Token defaults were added in our last upgrade or two.
   *
   * This is less nuanced than our earlier 'if first & last name, use first name'
   * but it allows us to use the templating system & skip calling smarty.
   *
   * The bus errors are coming from Smarty - although I think upgrading to smarty
   * 3 would likely address.
   *
   * @return true
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4320(): bool {
    OptionValue::update(FALSE)
      ->addWhere('option_group_id.name', '=', 'email_greeting')
      ->addWhere('is_default', '=', TRUE)
      ->addWhere('filter', '=', 1)
      ->setValues([
        'label' => 'Dear {contact.first_name|default:"donor"}',
        // Only the label really seems to matter but both feels more
        // consistent with the others.
        'name' => 'Dear {contact.first_name|default:"donor"}',
      ])
      ->execute();
    return TRUE;
  }

  /**
   * Get strings that can be considered non-data in street address.
   *
   * @return string[]
   */
  protected function getBadStrings(): array {
    return [
      'n/a',
      '123 Fake Street',
      'A',
      'Anonymous',
      'C',
      'X',
      'NA',
      'xxx',
      'z',
      '1',
      '3',
      'Q',
      'r',
      'aa',
      'k',
      'asd',
      'w',
    ];
  }

  /**
   * Queue updates to change tax amount to 0 where it is NULL.
   *
   * This is an upgrade that we skipped during our last update to run during maintenance.
   *
   * However, the main point of this it to establish a method of queuing sql updates
   * with the actual update being trivial.
   *
   * Note that the helper class is likely to be incorporated into core in
   * some form in future - but we can proceed with our flavour until that
   * is worked through.
   *
   * For local dev testing run `UPDATE civicrm_contribution SET tax_amount = NULL`.
   * before starting... Depending on the state of your database you may need to first run
   * `alter table civicrm_contribution modify total_amount decimal(20,2) not null`
   *
   * @return bool
   */
  public function upgrade_4325(): bool {
    $sql = 'UPDATE civicrm_contribution SET tax_amount = 0
      WHERE tax_amount IS NULL
      -- limit to 10k records for now as we actually want to deploy this live in a measured fashion
      AND id < 10000 LIMIT 10';

    $this->queueSQL($sql);
    return TRUE;
  }

  /***
   * Update recurring contributions financial type & campaign.
   *
   * https://phabricator.wikimedia.org/T344012
   *
   * - financial type = Recurring Gift (31)
   * - campaign = OnlineGift
   *
   * Note we join onto civicrm_contribution with recurring in the same
   * series with a lower receive data to find the first in the series
   * (ie there are no entries in the joined table).
   *
   * Then we do a similar join to find those that DO have earlier gifts.
   *
   * Note that these are kinda crazy without the group by but the batch size is
   * so small that hopefully it's worth running lots of small batches over
   * an expensive distinct.
   *
   * @return bool
   */
  public function upgrade_4330(): bool {
    $recurringGiftTypeID = CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'financial_type_id', 'Recurring Gift');
    $recurringCashTypeID = CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'financial_type_id', 'Recurring Gift - Cash');
    // To see what is found swap the first part with
    // SELECT a.id as `id`, a.contribution_recur_id, a.receive_date, a.contact_id FROM
    $sql = '
     UPDATE
     civicrm_contribution a
       -- join to previous contributions with the same contribution recur id which happened before the given one
       LEFT JOIN civicrm_contribution c2 ON c2.contribution_recur_id = a.contribution_recur_id AND c2.receive_date < a.receive_date
       LEFT JOIN `civicrm_value_1_gift_data_7` Gift_Data
       ON a.id = Gift_Data.entity_id
     SET a.financial_type_id = ' . $recurringGiftTypeID . ',
         Gift_Data.campaign = "Online Gift"
     WHERE `a`.`receive_date` > "20230701000000"
       AND `a`.`contribution_recur_id` > 0
       -- financial type not already of recurring type
       AND `a`.`financial_type_id` NOT IN(' . $recurringGiftTypeID . ')
       AND `a`.`is_test` = 0
       AND c2.id IS NULL
        LIMIT 5000';

    $this->queueSQL($sql);

    $sql = '
     UPDATE
     civicrm_contribution a
       -- join to previous contributions with the same contribution recur id which happened before the given one
       LEFT JOIN civicrm_contribution c2 ON c2.contribution_recur_id = a.contribution_recur_id
       AND c2.receive_date < a.receive_date
       LEFT JOIN `civicrm_value_1_gift_data_7` Gift_Data
       ON a.id = Gift_Data.entity_id
     SET a.financial_type_id = ' . $recurringCashTypeID . ',
         Gift_Data.campaign = "Online Gift"
     WHERE `a`.`receive_date` > "20230701000000"
       AND `a`.`contribution_recur_id` > 0
       -- financial type not already of recurring type
       AND `a`.`financial_type_id` NOT IN(' . $recurringCashTypeID . ')
       AND `a`.`is_test` = 0
       AND c2.id IS NOT NULL
        LIMIT 5000';
    $this->queueSQL($sql);
    return TRUE;
  }

  /**
   * Update all places where gift source is community gift or benefactor gift.
   *
   * The goal is that from 1 July these should all be online gift.
   *
   * T344012
   *
   * @return bool
   */
  public function upgrade_4335(): bool {
    $sql = "
     UPDATE
     civicrm_contribution a
       LEFT JOIN `civicrm_value_1_gift_data_7` Gift_Data
       ON a.id = Gift_Data.entity_id
     SET Gift_Data.campaign = 'Online Gift'
     WHERE
       (Gift_Data.campaign IN ('Community Gift', 'Benefactor Gift') OR Gift_Data.campaign IS NULL)
       AND `a`.`receive_date` > '20230701000000'
     LIMIT 1000";
    $this->queueSQL($sql);
    return TRUE;
  }

  /**
   * Ensure gift source (campaign) is broadly set to online gift.
   *
   * We are always setting it for recurring & hopefully all online
   * contributions now but the above only did updates, not inserts.
   *
   * - sql to track gift sources:
   * SELECT campaign, count(*),contact_id FROM civicrm_contribution a
   * LEFT JOIN `civicrm_value_1_gift_data_7` Gift_Data
   * ON a.id = Gift_Data.entity_id
   * WHERE `a`.`receive_date` > "20230701000000" GROUP BY campaign;
   *
   * Since production has default values for 3 fields in the GiftData
   * set I have set the other 2 fields to their default values.
   *
   * The field default for gift source/ campaign is Individual Gift.
   * Presumably anyone manually entering gifts saves this & the rest
   * should be Online Gift. However, I did a check on payment instruments
   * and have excluded 'Cash', 'Check' and 'Stock' from the update.
   *
   * SELECT value,name,label  FROM civicrm_option_value
   * WHERE option_group_id = 10
   *   AND value IN (
   *     SELECT payment_instrument_id FROM civicrm_contribution a
   *       LEFT JOIN `civicrm_value_1_gift_data_7` Gift_Data ON a.id = Gift_Data.entity_id
   *     WHERE `a`.`receive_date` > '20230701000000' AND campaign_id IS NULL
   *     GROUP BY payment_instrument_id)
   *
   * +-------+--------------------------------+--------------------------------+
   * | value | name                           | label                          |
   * +-------+--------------------------------+--------------------------------+
   * | 1     | Credit Card                    | Credit Card                    |
   * | 3     | Cash                           | Cash                           |
   * | 4     | Check                          | Check                          |
   * | 5     | EFT                            | EFT                            |
   * | 9     | iDeal                          | iDeal                          |
   * | 14    | Bank Transfer                  | Bank Transfer                  |
   * | 15    | Credit Card: Visa              | Credit Card: Visa              |
   * | 16    | Credit Card: MasterCard        | Credit Card: MasterCard        |
   * | 17    | Credit Card: American Express  | Credit Card: American Express  |
   * | 21    | Credit Card: JCB               | Credit Card: JCB               |
   * | 22    | Credit Card: Discover          | Credit Card: Discover          |
   * | 23    | Credit Card: Carte Bleue       | Credit Card: Carte Bleue       |
   * | 25    | Paypal                         | Paypal                         |
   * | 31    | Boleto                         | Boleto                         |
   * | 188   | Stock                          | Stock                          |
   * | 189   | Amazon                         | Amazon                         |
   * | 193   | Citibank International         | Citibank International         |
   * | 195   | Credit Card: Visa Electron     | Credit Card: Visa Electron     |
   * | 196   | Credit Card: Visa Debit        | Credit Card: Visa Debit        |
   * | 197   | Credit Card: MasterCard Debit  | Credit Card: MasterCard Debit  |
   * | 198   | Credit Card: Diners            | Credit Card: Diners            |
   * | 205   | Credit Card: Elo               | Credit Card: Elo               |
   * | 216   | Bancomer                       | Bancomer                       |
   * | 219   | OXXO                           | OXXO                           |
   * | 223   | Rapi Pago                      | Rapi Pago                      |
   * | 224   | Santander                      | Santander                      |
   * | 235   | Bank Transfer: Netbanking      | Bank Transfer: Netbanking      |
   * | 236   | Bank Transfer: PayTM Wallet    | Bank Transfer: PayTM Wallet    |
   * | 237   | Credit Card: RuPay             | Credit Card: RuPay             |
   * | 238   | Bank Transfer: UPI             | Bank Transfer: UPI             |
   * | 239   | Money Order                    | Money Order                    |
   * | 240   | Apple Pay                      | Apple Pay                      |
   * | 241   | Abitab                         | Abitab                         |
   * | 242   | Pago Efectivo                  | Pago Efectivo                  |
   * | 243   | Google Pay                     | Google Pay                     |
   * | 248   | Bank Transfer: Banco do Brasil | Bank Transfer: Banco do Brasil |
   * | 251   | Bank Transfer: Bradesco        | Bank Transfer: Bradesco        |
   * | 253   | Bank Transfer: Itau            | Bank Transfer: Itau            |
   * | 257   | Bank Transfer: PSE             | Bank Transfer: PSE             |
   * | 258   | Bank Transfer: Santander       | Bank Transfer: Santander       |
   * | 260   | Apple Pay: Visa                | Apple Pay: Visa                |
   * | 261   | Apple Pay: American Express    | Apple Pay: American Express    |
   * | 263   | Apple Pay: Carte Bleue         | Apple Pay: Carte Bleue         |
   * | 264   | Apple Pay: Discover            | Apple Pay: Discover            |
   * | 266   | Apple Pay: JCB                 | Apple Pay: JCB                 |
   * | 267   | Apple Pay: MasterCard          | Apple Pay: MasterCard          |
   * | 268   | Google Pay: American Express   | Google Pay: American Express   |
   * | 269   | Google Pay: Discover           | Google Pay: Discover           |
   * | 272   | Google Pay: MasterCard         | Google Pay: MasterCard         |
   * | 273   | Google Pay: Visa               | Google Pay: Visa               |
   * | 274   | Venmo                          | Venmo                          |
   * +-------+--------------------------------+--------------------------------+
   *
   * T344012
   *
   * @return bool
   */
  public function upgrade_4340(): bool {
    $sql = "
     INSERT INTO
      `civicrm_value_1_gift_data_7` (entity_id, fund, campaign, appeal)
      SELECT a.id, 'Unrestricted - General', 'Online Gift', 'spontaneousdonation'
       FROM civicrm_contribution a
       LEFT JOIN `civicrm_value_1_gift_data_7` Gift_Data
       ON a.id = Gift_Data.entity_id
       WHERE Gift_Data.id IS NULL
       AND `a`.`receive_date` > '20230701000000'
       AND a.payment_instrument_id NOT IN (
         -- cash
         3,
         -- check
         4,
         -- stock
         188
       )
       LIMIT 1000";
    $this->queueSQL($sql);
    return TRUE;
  }

  /**
   * Let's bring our mailing id  & mailing_job.id for thank you back to 1 for simplicity.
   *
   * We need to do these steps with the queue off & then can continue on
   * & new ones should be attached to these, allowing us to move the existing
   * records over via co-worker.
   *
   * Bug: T346194
   *
   * @return bool
   */
  public function upgrade_4350(): bool {
    // First change the name of the mailing that is operating as our main mailing to something pattern-similar to the others.
    CRM_Core_DAO::executeQuery('UPDATE civicrm_mailing SET NAME = "thank_you|thank_you.en.html|123456" WHERE id = 102297');
    CRM_Core_DAO::executeQuery("INSERT INTO civicrm_mailing
      (id, domain_id, name, subject, body_html, is_completed, scheduled_id, visibility, email_selection_method, template_type)
      VALUES(1, 1, 'thank_you', 'Thank you for your gift', 'WMF Thank you message', 1, 1, 'User and User Admin Only', 'automatic',  'traditional')");
    CRM_Core_DAO::executeQuery("INSERT INTO civicrm_mailing_job (id, mailing_id, start_date, end_date, status)
    -- start date & end date are dummy fields here.
    VALUES(1, 1, NOW(), NOW(),'complete')");
    return TRUE;
  }

  /**
   * Update mailing job records to link to the same queue.
   *
   * Note this just brings across the one update we already started into
   * this upgrader. The next goal is to figure out all the records to
   * consolidate.
   *
   * Bug: T346194
   *
   * @return bool
   */
  public function upgrade_4355(): bool {
    $sql = 'UPDATE  civicrm_mailing_event_queue queue
INNER JOIN civicrm_mailing_job j ON j.id = queue.job_id
  SET job_id = 1
WHERE j.mailing_id = 373 AND job_id <> 1
LIMIT 2000';
    $this->queueSQL($sql);
    return TRUE;
  }

  /**
   * Fix the field default for the campaign field.
   *
   * Note this was basically instant on staging.
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4360(): bool {
    CRM_Core_DAO::executeQuery("ALTER TABLE civicrm_value_1_gift_data_7 MODIFY COLUMN campaign varchar(255) DEFAULT 'Online Gift'");
    // And re-run this update to get any that are left.
    return $this->upgrade_4335();
  }

  /**
   * Fix mis-coded subsequent recurring contributions.
   *
   * Our original fix for the recurring contributions was mis-coding
   * some subsequent contributions to 'Recurring Gift' (31) rather
   * than 'Recurring Gift - Cash' (32).
   *
   * This is hopefully fixed as of
   * https://gerrit.wikimedia.org/r/c/wikimedia/fundraising/crm/+/963428/
   * but we need to fix the mis-coded ones. This just re-runs the earlier update
   * - which has been broadened to only treat the 'right' financial type as 'done'
   * in the where clause (it was previously excluding those with type 31 OR 32
   * regardless of which was correct in the instance).
   *
   * Note running this will add the new tasks into the queue. The old ones will
   * continue to take turns with them until done. We could kill the one ones in
   * favour of the new - but the old ones are still doing updates towards
   * the general goal each time they run so hey.
   *
   * @return bool
   */
  public function upgrade_4370(): bool {
    return $this->upgrade_4330();
  }

  /**
   * Queue updates to change tax amount to 0 where it is NULL.
   *
   * As with the previous tax_amount update update this is primary for local dev
   * testing purposes - ie it is easier to test the iteration mechanism on this locally
   * than it is for the next queued update.
   *
   * For local dev testing run `UPDATE civicrm_contribution SET tax_amount = NULL`.
   * before starting... Depending on the state of your database you may need to first run
   * `alter table civicrm_contribution modify total_amount decimal(20,2) not null`
   *
   * @return bool
   */
  public function upgrade_4375(): bool {
    $sql = 'UPDATE civicrm_contribution SET tax_amount = 0
      WHERE tax_amount IS NULL
      -- limit to the next 10k records for now as we actually want to deploy this live in a measured fashion
      AND id BETWEEN %1 AND %2';

    $this->queueSQL($sql, [
      1 => [
        'value' => 0,
        'type' => 'Integer',
        'increment' => 5,
      ],
      2 => [
        'value' => 5,
        'type' => 'Integer',
        'increment' => 5,
      ],
    ],
      [
        'sql_returns_none' => '
        SELECT id FROM civicrm_contribution
      WHERE tax_amount IS NULL AND id < 11000 LIMIT 1',
      ]);
    return TRUE;
  }

  /**
   * Update mailing job records to link to the same queue.
   *
   * Note this just brings across the one update we already started into
   * this upgrader. The next goal is to figure out all the records to
   * consolidate.
   *
   * Bug: T346194
   *
   * @return bool
   */
  public function upgrade_4380(): bool {
    $sql = 'UPDATE  civicrm_mailing_event_queue queue
INNER JOIN civicrm_mailing_job j ON j.id = queue.job_id
INNER JOIN civicrm_mailing m ON j.mailing_id = m.id
  SET job_id = 1
WHERE m.name LIKE "thank_you|thank_you%" AND job_id <> 1
  -- this job _id seems to help the query speed.
  -- some runs might be have less than 2k in them
AND queue.id BETWEEN %1 AND %2';
    $this->queueSQL($sql, [
      1 => [
        'value' => 0,
        'type' => 'Integer',
        'increment' => 2000,
      ],
      2 => [
        'value' => 2000,
        'type' => 'Integer',
        'increment' => 2000,
      ],
    ],
      [
        'sql_returns_none' => 'SELECT queue.id FROM civicrm_mailing_event_queue queue
INNER JOIN civicrm_mailing_job j ON j.id = queue.job_id
INNER JOIN civicrm_mailing m ON j.mailing_id = m.id
WHERE m.name LIKE "thank_you|thank_you%" AND job_id <> 1 LIMIT 1',
      ], 2);
    return TRUE;
  }

  /**
   * Delete now-orphaned records in civicrm_mailing.
   *
   * @return bool
   */
  public function upgrade_4385(): bool {
    $sql = 'DELETE j
      FROM civicrm_mailing_job j
      LEFT JOIN civicrm_mailing_event_queue q ON q.job_id = j.id
      WHERE q.id IS NULL
        AND j.id BETWEEN %1 AND %2';
    $this->queueSQL($sql, [
      1 => [
        'value' => 0,
        'type' => 'Integer',
        'increment' => 2000,
      ],
      2 => [
        'value' => 2000,
        'type' => 'Integer',
        'increment' => 2000,
      ],
    ],
      [
        'sql_returns_none' => '
           SELECT j.id
           FROM civicrm_mailing_job j
           LEFT JOIN civicrm_mailing_event_queue q ON q.job_id = j.id
           WHERE q.id IS NULL LIMIT 1',
      ], 20);
    return TRUE;
  }

  /**
   *
   * Cull some mailing details.
   *
   * Even though we are busily updating the job_id on the civicrm_mailing_event_queue
   * table I've concluded we could slip in a delete to run before it
   * and delete a bunch of mailing queue records to save us updating them.
   *
   * I'm giving this job a weight of -1 so that once we deploy it it
   * will actually get preference over the already running (at least on
   * staging, not yet +2d for prod) updates above it. This is fun.
   *
   * The query at https://wikitech.wikimedia.org/wiki/Fundraising/Internal-facing/CiviCRM#CiviMail_records
   * finds we have a tonne of mailing rows.
   *
   * | civicrm_mailing_event_bounce             | 2023-10-10 02:10:04 | 2008-10-31 05:00:02 |  1333353 |
   * | civicrm_mailing_event_delivered          | 2023-10-10 02:20:26 | 2008-10-25 08:10:11 | 52720715 |
   * | civicrm_mailing_event_forward            | NULL                | NULL                |        0 |
   * | civicrm_mailing_event_opened             | 2013-04-10 21:15:40 | 2008-10-25 08:20:54 |   421457 |
   * | civicrm_mailing_event_reply              | 2023-06-11 12:55:03 | 2008-10-31 05:00:03 |      402 |
   * | civicrm_mailing_event_subscribe          | NULL                | NULL                |        0 |
   * | civicrm_mailing_event_trackable_url_open | 2018-08-22 03:12:33 | 2008-10-25 13:26:52 |    62816 |
   * | civicrm_mailing_event_unsubscribe        | 2021-11-16 17:10:23 | 2008-10-28 04:38:05 |     9168 |
   *
   * Per comments on wikitech these are of little value except when current.
   * The exception is that bounce & reply information do give us some valuable contact
   * history - this is now captured in activities.
   *
   * This change removes queue &, by cascade delete, mailing event data where the email
   * was delivered more than a year ago. I think there is an appetite for a more aggressive
   * approach
   */
  public function upgrade_4390(): bool {
    $sql = "DELETE q
FROM civicrm_mailing_event_queue q
LEFT JOIN civicrm_mailing_event_delivered d ON d.event_queue_id = q.id

WHERE
d.time_stamp < DATE_SUB(CURDATE(), INTERVAL 1 YEAR)
AND q.id BETWEEN %1 AND %2";
    $this->queueSQL($sql, [
      1 => [
        'value' => 0,
        'type' => 'Integer',
        'increment' => 2000,
      ],
      2 => [
        'value' => 2000,
        'type' => 'Integer',
        'increment' => 2000,
      ],
    ],
      [
        'sql_returns_none' => '
         SELECT q.id
         FROM civicrm_mailing_event_queue q
           LEFT JOIN civicrm_mailing_event_delivered d ON d.event_queue_id = q.id
         WHERE d.time_stamp < DATE_SUB(CURDATE(), INTERVAL 1 YEAR) LIMIT 1',
      ],
      -5);
    return TRUE;
  }

  public function upgrade_4391(): bool {
    return $this->upgrade_4390();
  }

  /**
   * Disable the fields that we intend to delete during maintenance window.
   *
   * This is mostly by way of confirming agreement on the affected fields.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4395(): bool {
    $fieldsToDisable = [
      'all_funds_change_2018_2019',
      'all_funds_change_2019_2020',
      'all_funds_change_2020_2021',
      'all_funds_change_2021_2022',
      'change_2017_2018',
      'change_2018_2019',
      'change_2019_2020',
      'change_2020_2021',
      'change_2021_2022',
      'total_2006',
      'total_2007',
      'total_2008',
      'total_2009',
      'total_2010',
      'total_2011',
      'total_2012',
      'total_2013',
      'total_2014',
      'total_2015',
      'total_2016',
      'total_2017',
      'total_2018',
      'total_2019',
      'total_2020',
      'total_2021',
      'total_2022',
      'endowment_total_2018',
      'endowment_total_2019',
      'endowment_total_2020',
      'endowment_total_2021',
      'endowment_total_2022',
      'total_2006_2007',
      'total_2007_2008',
      'total_2008_2009',
      'total_2009_2010',
      'total_2010_2011',
      'total_2011_2012',
      'total_2012_2013',
      'total_2013_2014',
      'total_2014_2015',
      'total_2015_2016',
      'total_2016_2017',
    ];
    CRM_Core_DAO::executeQuery('
      UPDATE civicrm_custom_field SET is_active = 0
      WHERE name in ("' . implode('", "', $fieldsToDisable) . '")');
    return TRUE;
  }

  /**
   * Add an index for lookup up payment tokens. This should speed up donations queue processing
   * for initial recurring donations.
   *
   * @return bool
   */
  public function upgrade_4400(): bool {
    $tables = ['civicrm_payment_token' => ['token']];
    CRM_Core_BAO_SchemaHandler::createIndexes($tables);
    return TRUE;
  }

  public function upgrade_4405(): bool {
    $fieldsToDrop = [
      'all_funds_change_2018_2019',
      'all_funds_change_2019_2020',
      'all_funds_change_2020_2021',
      'all_funds_change_2021_2022',
      'change_2017_2018',
      'change_2018_2019',
      'change_2019_2020',
      'change_2020_2021',
      'change_2021_2022',
      'total_2006',
      'total_2007',
      'total_2008',
      'total_2009',
      'total_2010',
      'total_2011',
      'total_2012',
      'total_2013',
      'total_2014',
      'total_2015',
      'total_2016',
      'total_2017',
      'total_2018',
      'total_2019',
      'total_2020',
      'total_2021',
      'total_2022',
      'endowment_total_2018',
      'endowment_total_2019',
      'endowment_total_2020',
      'endowment_total_2021',
      'endowment_total_2022',
      'total_2006_2007',
      'total_2007_2008',
      'total_2008_2009',
      'total_2009_2010',
      'total_2010_2011',
      'total_2011_2012',
      'total_2012_2013',
      'total_2013_2014',
      'total_2014_2015',
      'total_2015_2016',
      'total_2016_2017',
    ];
    foreach ($fieldsToDrop as $fieldName) {
      if (CRM_Core_BAO_SchemaHandler::checkIfFieldExists('wmf_donor', $fieldName, FALSE)) {
        $dropSQL[] = ' DROP COLUMN ' . $fieldName;
      }
    }
    if (!empty($dropSQL)) {
      $sql = ' ALTER TABLE wmf_donor ' . implode(",\n", $dropSQL);
      CRM_Core_DAO::executeQuery($sql);
    }
    CRM_Core_DAO::executeQuery('DELETE f FROM civicrm_custom_field f INNER JOIN civicrm_custom_group g ON f.custom_group_id = g.id AND g.name = "wmf_donor"
      WHERE f.name IN ("' . implode('", "', $fieldsToDrop) . '")
   ');
    civicrm_api3('System', 'flush');
    return TRUE;
  }

  /**
   * Rename External_Identifiers table to wmf_external_contact_identifiers
   *
   * @return bool
   * @throws CRM_Core_Exception
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4402(): bool {
    // Bail out if not needed
    $currentTableName = CRM_Core_DAO::singleValueQuery(
      "SELECT table_name FROM civicrm_custom_group WHERE name='External_Identifiers'"
    );
    if ($currentTableName === 'wmf_external_contact_identifiers') {
      return TRUE;
    }
    CRM_Core_DAO::executeQuery("
      CREATE TABLE `wmf_external_contact_identifiers` (
        `id` int(10) unsigned NOT NULL AUTO_INCREMENT COMMENT 'Default MySQL primary key',
        `entity_id` int(10) unsigned NOT NULL COMMENT 'Table that this extends',
        `fundraiseup_id` varchar(255) DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `unique_entity_id` (`entity_id`),
        KEY `index_fundraiseup_id` (`fundraiseup_id`),
        CONSTRAINT `FK_wmf_external_contact_identifiers_entity_id` FOREIGN KEY (`entity_id`) REFERENCES `civicrm_contact` (`id`) ON DELETE CASCADE
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    // Move over the data
    CRM_Core_DAO::executeQuery("
      INSERT INTO wmf_external_contact_identifiers (entity_id, fundraiseup_id)
      SELECT entity_id, fundraiseup_id
      FROM External_Identifiers
    ");
    // Triggers are not yet applied to the old table, so the old log table is empty
    CRM_Core_DAO::executeQuery("
      CREATE TABLE `log_wmf_external_contact_identifiers` (
        `id` int(10) unsigned DEFAULT NULL COMMENT 'Default MySQL primary key',
        `entity_id` int(10) unsigned DEFAULT NULL COMMENT 'Table that this extends',
        `log_date` timestamp NOT NULL DEFAULT current_timestamp(),
        `log_conn_id` varchar(17) DEFAULT NULL,
        `log_user_id` int(11) DEFAULT NULL,
        `log_action` enum('Initialization','Insert','Update','Delete') DEFAULT NULL,
        `fundraiseup_id` varchar(255) DEFAULT NULL,
        KEY `index_id` (`id`),
        KEY `index_log_conn_id` (`log_conn_id`),
        KEY `index_log_date` (`log_date`),
        KEY `index_entity_id` (`entity_id`)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4
    ");
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_custom_group
      SET table_name = 'wmf_external_contact_identifiers' WHERE name='External_Identifiers'
    ");

    return TRUE;
  }

  /**
   * Clean up some unused tables
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4404(): bool {
    CRM_Core_DAO::executeQuery('DROP TABLE IF EXISTS T349358');
    CRM_Core_DAO::executeQuery('DROP TABLE IF EXISTS External_Identifiers');
    CRM_Core_DAO::executeQuery('DROP TABLE IF EXISTS log_External_Identifiers');
    return TRUE;
  }

  /**
   * Run the recurring gift financial type update once more.
   *
   * After the last fix on monthly convert ones they don't seem
   * to be being created anymore but 1550 remain to be fixed up.
   *
   * Note I found one that would be recoded possibly incorrectly through this
   * - ie
   * https://civicrm.wikimedia.org/civicrm/contact/view/contribution?reset=1&id=96033970&cid=26220292&action=view&context=contribution&selectedChild=contribute
   * - perhaps the type is correct given the first in the series was a refund
   * but it is a $1 test transaction so we can ignore that I think.
   *
   * SQL to find
   * SELECT count(*),max(a.receive_date)
   * FROM   civicrm_contribution a
   * LEFT JOIN civicrm_contribution c2 ON c2.contribution_recur_id = a.contribution_recur_id
   *  AND c2.receive_date < a.receive_date
   * LEFT JOIN `civicrm_value_1_gift_data_7` Gift_Data
   *   ON a.id = Gift_Data.entity_id
   * WHERE `a`.`receive_date` > "20230701000000"
   *   AND `a`.`contribution_recur_id` > 0
   *   AND `a`.`financial_type_id` NOT IN (31)   AND `a`.`is_test` = 0   AND c2.id IS NULL
   *
   * @return bool
   */
  public function upgrade_4410(): bool {
    return $this->upgrade_4330();
  }

  /**
   * Re-run upgrade 4405 - I forgot to clean up civicrm_custom_field.
   *
   * Bug: T347724
   *
   * @return bool
   */
  public function upgrade_4415(): bool {
    return $this->upgrade_4405();
  }

  /**
   * Mop up mailing_event_queue records with no mailing_id.
   *
   * We added the new columns to civicrm_mailing_event_queue before
   * we applied the full CiviCRM upgrade. During this window 4918
   * civicrm_mailing_event_queue records were created. These records have
   * no value in the mailing_id field.
   *
   * We can just run the query without queueing as it only affects < 5k rows.
   *
   * Bug: T350209
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4420(): bool {
    CRM_Core_DAO::executeQuery('
      UPDATE civicrm_mailing_event_queue
      SET mailing_id = 1
      -- this job_id = 1 does not actually further reduce the results
      -- so it is mostly there for clarity that we are actually
      -- only altering rows with job_id = 1
      WHERE job_id = 1
        AND mailing_id IS NULL');
    return TRUE;
  }

  /**
   * external data from fundraiseup's venmo should still fill to
   * fundraiseup_id instead of venmo_user_name.
   *
   * Bug: T351345
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4425(): bool {
    CRM_Core_DAO::executeQuery('
    UPDATE wmf_external_contact_identifiers
    SET fundraiseup_id = venmo_user_name, venmo_user_name = NULL
    WHERE venmo_user_name <> ""
     AND venmo_user_name NOT LIKE "@%"
     AND LENGTH(venmo_user_name) = 8
     ');
    return TRUE;
  }

  /**
   * Update the value for the realized planned giving option to match the database.
   *
   * On 2023-11-29 22:44:57 Melanie did 'something' that altered the values in the
   * database for the users with this option value from 'Realized PG Gift' to
   * 'Realized Bequest'. However, the option value value was not updated.
   *
   * I don't feel like this should have been possible through the UI - so will ask
   * more questions. However, in the meantime we can need to update
   * one of the tables to get them back in sync & changing the option value table
   * gets them to the preferred value.
   *
   * SELECT * FROM log_civicrm_value_1_gift_data_7 WHERE log_conn_id = '6567bee97431be0YY';
   *
   * Bug: TT352343
   * Bug: T352574
   *
   * @return bool
   *
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4430(): bool {
    CRM_Core_DAO::executeQuery('
    UPDATE civicrm_option_value SET value = "Realized Bequest", name = "Realized_Bequest" WHERE id = 7009');
    return TRUE;
  }

  /**
   * Fix deprecation notices in our civi-log.
   *
   * Port https://github.com/civicrm/civicrm-core/pull/28491
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4435(): bool {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_custom_field SET default_value = NULL WHERE default_value = '' AND data_type = 'Float'");
    return TRUE;
  }

  /**
   * Add options for Employee Giving Volunteer match.
   *
   * https://phabricator.wikimedia.org/T354911
   *
   * Bug: T354911
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4440(): bool {
    $optionGroupID = CustomField::get(FALSE)
      ->addSelect('option_group_id')
      ->addWhere('name', '=', 'Campaign')
      ->execute()
      ->first()['option_group_id'];
    OptionValue::create(FALSE)->setValues([
      'option_group_id' => $optionGroupID,
      'label' => 'Employee Giving',
      'value' => 'Employee Giving',
      'name' => 'Employee_Giving',
    ])->execute();
    OptionValue::create(FALSE)->setValues([
      'option_group_id' => $optionGroupID,
      'label' => 'Volunteer Match',
      'value' => 'Volunteer Match',
      'name' => 'Volunteer_Match',
    ])->execute();
    return TRUE;
  }

  /**
   * Set Financial Type to Cash for contribution recur records with NULL
   * Should update 1512116 rows.
   *
   * @return bool
   */
  public function upgrade_4450(): bool {
    $cashId = CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'financial_type_id', 'Cash');
    $sql = "UPDATE civicrm_contribution_recur SET financial_type_id = $cashId
      WHERE financial_type_id IS NULL
      LIMIT 2000";

    $this->queueSQL($sql);
    return TRUE;
  }

  /**
   * Allow manual creation of 'Recurring Upgrade Decline' activities
   *
   * Bug: T362087
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4460(): bool {
    CRM_Core_DAO::executeQuery('
    UPDATE civicrm_option_value
    SET is_reserved = 0, filter = 0
    WHERE name=\'Recurring Upgrade Decline\'
    ');
    return TRUE;
  }

  /**
   * Backfill payment_instrument_id on contribution_recur
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4475(): bool {
    CRM_Core_DAO::executeQuery(
      "UPDATE civicrm_contribution_recur cr
      INNER JOIN wmf_contribution_extra x ON x.gateway_txn_id = cr.processor_id
      INNER JOIN civicrm_contribution c ON c.id = x.entity_id
      SET cr.payment_instrument_id = c.payment_instrument_id
      WHERE cr.payment_instrument_id IS NULL
      AND cr.create_date > '2024-03-01'"
    );
    return TRUE;
  }

  public function upgrade_4480(): bool {
    $optionValues = ['option_group_id:name' => 'Address_Data_Source', 'is_active' => TRUE];
    $paypal = [
      'label' => 'PayPal',
      'name' => 'paypal',
      'value' => 'paypal',
    ] + $optionValues;
    $fundraiseUp = [
      'label' => 'Fundraise Up',
      'name' => 'fundraiseup',
      'value' => 'fundraiseup',
    ] + $optionValues;
    OptionValue::create(FALSE)
      ->setValues($paypal)
      ->execute();
    OptionValue::create(FALSE)
      ->setValues($fundraiseUp)
      ->execute();
    return TRUE;
  }

  public function upgrade_4484(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_contribution_tracking', 'banner_history_log_id', FALSE)) {
      CRM_Core_DAO::executeQuery("
        ALTER TABLE civicrm_contribution_tracking ADD COLUMN
         `banner_history_log_id` varchar(255) COMMENT 'Temporary banner history log ID to associate banner history EventLogging events.'
      ");
    }
    global $databases;
    CRM_Core_DAO::executeQuery("
        UPDATE civicrm_contribution_tracking t
        LEFT JOIN " . $databases['default']['default']['database'] . ".banner_history_contribution_associations b
          ON b.contribution_tracking_id = t.id
        SET t.banner_history_log_id = b.banner_history_log_id
        WHERE t.banner_history_log_id IS NULL
    ");
    return TRUE;
  }

  /**
   * Copy existing exchange rates from drupal table
   * @return bool
   */
  public function upgrade_4485(): bool {
    // Skip if old table is already gone
    if (!CRM_Core_DAO::singleValueQuery(
      "SELECT 1 FROM information_schema.tables WHERE table_schema='drupal' AND table_name='exchange_rates'"
    )) {
      return TRUE;
    }
    $existingRates = CRM_Core_DAO::executeQuery('SELECT * FROM drupal.exchange_rates');
    while ($existingRates->fetch()) {
      ExchangeRate::create(FALSE)->setValues([
        'currency' => $existingRates->currency,
        'value_in_usd' => $existingRates->value_in_usd,
        'bank_update' => date('Y-m-d H:i:s', $existingRates->bank_update),
        'local_update' => date('Y-m-d H:i:s', $existingRates->local_update),
      ])->execute();
    }
    return TRUE;
  }

  /**
   * Copy existing exchange rates from drupal table
   * @return bool
   */
  public function upgrade_4490(): bool {
    OptionValue::update(FALSE)
      ->addWhere('name', '=', 'NOCA_update')
      ->setValues([
        'name' => 'NCOA_update',
        'value' => 'ncoa',
        'label' => 'NCOA Update',
      ])->execute();
    CRM_Core_DAO::executeQuery('UPDATE civicrm_value_address_data SET source = "ncoa" WHERE source = "noca"');
    return TRUE;
  }

  /**
   * Update segment values.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4495(): bool {
    OptionValue::update(FALSE)
      ->addWhere('name', '=', 'recurring_active')
      ->setValues([
        'value' => 2,
      ])->execute();
    OptionValue::update(FALSE)
      ->addWhere('name', '=', 'recurring_delinquent')
      ->addWhere('value', '=', 85)
      ->setValues([
        'value' => 4,
      ])->execute();
    OptionValue::update(FALSE)
      ->addWhere('name', '=', 'recurring_lapsed_recent')
      ->setValues([
        'value' => 6,
      ])->execute();
    OptionValue::update(FALSE)
      ->addWhere('name', '=', 'recurring_delinquent')
      ->addWhere('value', '=', 95)
      ->setValues([
        'value' => 8,
        'name' => 'recurring_deep_lapsed',
      ])->execute();
    return TRUE;
  }

  /**
   * Update segment values for non-donors.
   *
   * These have generally NOT been populated but
   * obviously in some early runs we got some donor
   * segments populated without the donor status.
   *
   * The script won't touch these unless we merge
   * https://gerrit.wikimedia.org/r/c/wikimedia/fundraising/crm/+/1034643
   * but there are only 200 k of these so let's just tidy
   * them up.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4500(): bool {
    CRM_Core_DAO::executeQuery(
      'UPDATE wmf_donor SET donor_status_id = 100 WHERE donor_segment_id = 1000 AND donor_status_id IS NULL'
    );
    return TRUE;
  }

  /**
   * Delete bad contributions caused by IPN boolean parsing bug
   * Bug: T365519
   *
   * @return bool
   */
  public function upgrade_4510(): bool {
    $sql = 'DELETE FROM civicrm_contribution WHERE id in (
SELECT contribution_id FROM T365519 t WHERE t.id BETWEEN %1 AND %2)';

    $this->queueSQL($sql, [
      1 => [
        'value' => 0,
        'type' => 'Integer',
        'increment' => 200,
      ],
      2 => [
        'value' => 200,
        'type' => 'Integer',
        'increment' => 200,
      ],
    ]);
    return TRUE;
  }

  /**
   * Another attempt to delete bad contributions caused by IPN boolean parsing bug
   * Bug: T365519
   *
   * @return bool
   */
  public function upgrade_4511(): bool {
    if (!CRM_Core_DAO::singleValueQuery('SHOW TABLES LIKE "T365519"')) {
      return TRUE;
    }
    $queue = new QueueHelper(\Civi::queue('wmf_data_upgrades', [
      'type' => 'Sql',
      'runner' => 'task',
      'retry_limit' => 100,
      'reset' => FALSE,
      'error' => 'abort',
    ]));
    $contributionsToDelete = CRM_Core_DAO::executeQuery('SELECT distinct contribution_id FROM T365519');
    while ($contributionsToDelete->fetch()) {
      $queue->api4('Contribution', 'delete', [
        'where' => [['id', '=', $contributionsToDelete->contribution_id]],
        'checkPermissions' => FALSE,
      ], ['weight' => 100]);
    }
    return TRUE;
  }

  /**
   * Cancel recurring subscriptions with autorescue ended IPNs.
   * Bug: T367451
   *
   * @return bool
   */
  public function upgrade_4516(): bool {
    if (!CRM_Core_DAO::singleValueQuery('SHOW TABLES LIKE "T365519"')) {
      return TRUE;
    }
    $queue = new QueueHelper(\Civi::queue('wmf_data_upgrades', [
      'type' => 'Sql',
      'runner' => 'task',
      'retry_limit' => 100,
      'reset' => FALSE,
      'error' => 'abort',
    ]));
    $recursToCancel = CRM_Core_DAO::executeQuery(
      'SELECT contribution_recur_id, date FROM T367451 WHERE contribution_recur_id IS NOT NULL');
    while ($recursToCancel->fetch()) {
      $queue->api4('ContributionRecur', 'update', [
        'values' => [
          'cancel_date' => $recursToCancel->date,
          'cancel_reason' => 'Payment cannot be rescued: maximum failures reached',
          // Cancelled
          'contribution_status_id' => 3,
          'contribution_recur_smashpig.rescue_reference' => '',
        ],
        'where' => [['id', '=', $recursToCancel->contribution_recur_id]],
        'checkPermissions' => FALSE,
      ], ['weight' => 100]);
    }
    return TRUE;
  }

  /**
   * Annual upgrade for the WMF Donor segment & status.
   *
   * Bug: T368974
   * @return bool
   */
  public function upgrade_4520(): bool {
    // The highest contact ID at the point at which the triggers were updated.
    // $maxContactID = 64261802;
    // This is set low for testing - when testing is done we can re-queue with a larger number
    // and also larger increments.
    $maxContactID = 20000;
    $this->queueApi4('WMFDonor', 'update', [
      'values' => [
        'donor_segment_id' => '',
        'donor_status_id' => '',
      ],
      'where' => [
        ['id', 'BETWEEN', ['%1', '%2']],
      ],
    ],
    [
      1 => [
        'value' => 0,
        'type' => 'Integer',
        'increment' => 2,
        'max' => $maxContactID,
      ],
      2 => [
        'value' => 2,
        'type' => 'Integer',
        'increment' => 2,
      ],
    ]);
    return TRUE;
  }

  /**
   * Annual upgrade for the WMF Donor segment & status.
   *
   * Take 2 - try a bunch more in larger batches, see how we go
   *
   * Bug: T368974
   * @return bool
   */
  public function upgrade_4525(): bool {
    // The highest contact ID at the point at which the triggers were updated.
    // $maxContactID = 64261802;
    // This is set low for testing - when testing is done we can re-queue with a larger number
    // and also larger increments.
    $maxContactID = 2000000;
    $this->queueApi4('WMFDonor', 'update', [
      'values' => [
        'donor_segment_id' => '',
        'donor_status_id' => '',
      ],
      'where' => [
        ['id', 'BETWEEN', ['%1', '%2']],
      ],
    ],
      [
        1 => [
          'value' => 20000,
          'type' => 'Integer',
          'increment' => 10000,
          'max' => $maxContactID,
        ],
        2 => [
          'value' => 30000,
          'type' => 'Integer',
          'increment' => 10000,
        ],
      ]);
    return TRUE;
  }

  /**
   * Annual upgrade for the WMF Donor segment & status.
   *
   * Take 2 - try a bunch more in larger batches, see how we go
   *
   * Bug: T368974
   * @return bool
   */
  public function upgrade_4530(): bool {
    // The highest contact ID at the point at which the triggers were updated.
    // $maxContactID = 64261802;
    // This is set low for testing - when testing is done we can re-queue with a larger number
    // and also larger increments.
    $maxContactID = 20000000;
    $this->queueApi4('WMFDonor', 'update', [
      'values' => [
        'donor_segment_id' => '',
        'donor_status_id' => '',
      ],
      'where' => [
        ['id', 'BETWEEN', ['%1', '%2']],
      ],
    ],
      [
        1 => [
          'value' => 2000000,
          'type' => 'Integer',
          'increment' => 100000,
          'max' => $maxContactID,
        ],
        2 => [
          'value' => 2100000,
          'type' => 'Integer',
          'increment' => 100000,
        ],
      ]);
    return TRUE;
  }

  /**
   * Annual upgrade for the WMF Donor segment & status.
   *
   * This increment seems to be churning through pretty smoothly - let's
   * let her rip.
   *
   * Bug: T368974
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4535(): bool {
    $this->doAnnualWMFDonorRollover();
    return TRUE;
  }

  /**
   * Retry dropping the event cart tables, field now the triggers are gone.
   *
   * Bug: T368999
   *
   * @return bool
   */
  public function upgrade_4550(): bool {
    // This delete is slightly more aggressive than the upstream ... cos.
    CRM_Core_DAO::executeQuery("DELETE FROM civicrm_msg_template WHERE workflow_name = 'event_registration_receipt'");
    CRM_Core_DAO::executeQuery('DROP table IF EXISTS log_civicrm_event_cart_participant');
    CRM_Core_DAO::executeQuery('DROP table IF EXISTS  log_civicrm_event_carts');
    \CRM_Core_BAO_SchemaHandler::safeRemoveFK('civicrm_participant', 'FK_civicrm_participant_cart_id');
    \CRM_Core_BAO_SchemaHandler::dropColumn('civicrm_participant', 'cart_id', FALSE, TRUE);
    return TRUE;
  }

  /**
   * Fix cancel dates for already cancelled paypal recurrings
   * Bug: T367623
   *
   * @return bool
   */
  public function upgrade_4555(): bool {
    // Get all the paypal recurrings that were automatically cancelled between 2024-05-23 and 2024-06-19
    // 15079 in total
    $contributionRecurs = ContributionRecur::get(TRUE)
      ->addSelect('id')
      ->addWhere('payment_processor_id:name', 'IN', ['paypal', 'paypal_ec'])
      ->addWhere('cancel_date', '>', '2024-05-22')
      ->addWhere('cancel_date', '<', '2024-06-20')
      ->addWhere('cancel_reason', '=', 'Automatically cancelled for inactivity')
      ->execute();

    foreach($contributionRecurs as $recur) {
      $cancel_date = CRM_Core_DAO::singleValueQuery(
        'SELECT cancel_date FROM log_civicrm_contribution_recur WHERE id='.$recur['id'].'
        AND cancel_date IS NOT NULL AND cancel_date < "2024-05-24" LIMIT 1');

      if ($cancel_date) {
        ContributionRecur::update(FALSE)
          ->addWhere('id', '=', $recur['id'])
          ->setValues([
            'cancel_date' => $cancel_date,
          ])->execute();
      }
    }

    return TRUE;
  }

  /**
   * Fix dlocal emails that got updated to 0000@dlocal.com
   * Bug: T371911
   *
   * @return bool
   */
  public function upgrade_4560(): bool {
    // Get all the contacts that were affected, they are in the group 0000@dlocal email addresses
    // 3159 in total
    // $emails = \Civi\Api4\Contact::get(TRUE)
    //   ->addSelect('email_primary')
    //   ->addWhere('groups:name', 'IN', ['0000_dlocal_com_email_addresses_2158'])
    //   ->execute();
    //
    // foreach($emails as $email) {
    //   $emailAddress = CRM_Core_DAO::singleValueQuery(
    //     'SELECT email FROM log_civicrm_email WHERE id='.$email['email_primary'].'
    //     AND log_date < "2024-07-30" LIMIT 1');
    //
    //   if ($emailAddress) {
    //     \Civi\Api4\Email::update(FALSE)
    //       ->addWhere('id', '=', $email['email_primary'])
    //       ->setValues([
    //         'email' => $emailAddress,
    //       ])->execute();
    //   }
    // }
    //
    return TRUE;
  }

  /**
   * Add last-name, first_name index for improved dedupe queries.
   *
   * This took about a minute of doing a dedupe find on the first_name,
   *
   * Bug: T353971
   *
   * @return bool
   */
  public function upgrade_4565(): bool {
    CRM_Core_BAO_SchemaHandler::createIndexes(['civicrm_contact' => [['last_name', 'first_name']]]);
    return TRUE;
  }

  /**
   * Alter column_name of new fields to be saner.
   *
   * These were created through the UI by Nora & hence got the appended _377, _378.
   *
   * Since we will have to interact with these using code it makes sense to use cleaner names
   * for these fields.
   *
   * Bug: T353971
   *
   * @return bool
   */
  public function upgrade_4570(): bool {
    $isAdded = CRM_Core_DAO::executeQuery("SHOW columns FROM civicrm_value_1_gift_data_7 WHERE Field LIKE 'package_377' OR Field LIKE 'channel_378'");
    if ($isAdded->N) {
      CRM_Core_DAO::executeQuery('ALTER TABLE  civicrm_value_1_gift_data_7
        ADD COLUMN package varchar(255) DEFAULT NULL,
        ADD COLUMN channel varchar(255) DEFAULT NULL,
        ADD INDEX `index_package` (`package`),
        ADD INDEX `index_channel` (`channel`)
      ');
      CRM_Core_DAO::executeQuery('UPDATE civicrm_custom_field SET column_name = "package" WHERE column_name = "package_377"');
      CRM_Core_DAO::executeQuery('UPDATE civicrm_custom_field SET column_name = "channel" WHERE column_name = "channel_378"');
      civicrm_api3('System', 'flush');
      CRM_Core_DAO::executeQuery('UPDATE civicrm_value_1_gift_data_7 SET package = package_377 WHERE package_377 IS NOT NULL');

      CRM_Core_DAO::executeQuery('UPDATE civicrm_value_1_gift_data_7 SET channel = channel_378 WHERE civicrm_value_1_gift_data_7.channel_378 IS NOT NULL');
      CRM_Core_DAO::executeQuery('ALTER TABLE civicrm_value_1_gift_data_7
         DROP INDEX index_package_377,
         DROP INDEX index_channel_378');

      // We also want to drop columns - but AFTER triggers are re-loaded
      // DROP COLUMN package_377,
      // DROP COLUMN channel_378,
    }
    return TRUE;
  }

  /**
   * Finish removing the fields from 4570.
   *
   * Bug: T353971
   *
   * @return bool
   */
  public function upgrade_4575(): bool {
    $isAdded = CRM_Core_DAO::executeQuery("SHOW columns FROM civicrm_value_1_gift_data_7 WHERE Field LIKE 'package_377' OR Field LIKE 'channel_378'");
    if ($isAdded) {
      CRM_Core_DAO::executeQuery('ALTER TABLE civicrm_value_1_gift_data_7
         DROP column package_377,
         DROP column channel_378');
    }
    return TRUE;
  }

  /**
   * Finish finishing removing the fields from 4570.
   *
   * Bug: T353971
   *
   * @return bool
   */
  public function upgrade_4580(): bool {
    $isAdded = CRM_Core_DAO::executeQuery("SHOW columns FROM log_civicrm_value_1_gift_data_7 WHERE Field LIKE 'package_377' OR Field LIKE 'channel_378'");
    if ($isAdded) {
      CRM_Core_DAO::executeQuery('ALTER TABLE log_civicrm_value_1_gift_data_7
         DROP column package_377,
         DROP column channel_378');
    }
    return TRUE;
  }

  /**
   * Add labels for new status and segment options
   * @return bool
   * @throws CRM_Core_Exception
   */
  public function upgrade_4585(): bool {
    $fieldFinder = new CalculatedData();
    $fields = $fieldFinder->getWMFDonorFields();
    foreach (['donor_segment_id', 'donor_status_id'] as $fieldName) {
      $optionGroupID = CustomField::get(FALSE)
        ->addWhere('name', '=', $fieldName)
        ->addSelect('option_group_id')
        ->execute()->first()['option_group_id'];
      foreach ($fields[$fieldName]['option_values'] as $values) {
        if (in_array($values['name'], ['recurring_annual', 'annual_recurring_active'])) {
          $values['option_group_id'] = $optionGroupID;
          OptionValue::create( FALSE )
            ->setValues( $values )->execute();
        }
      }
    }
    return TRUE;
  }

  /**
   * Fix value for 'Other Offline' gift data option
   * @return bool
   * @throws CRM_Core_Exception
   */
  public function upgrade_4590(): bool {
    CRM_Core_DAO::executeQuery(
      "UPDATE civicrm_value_1_gift_data_7 SET channel='Other Offline' WHERE channel='1'"
    );
    CRM_Core_DAO::executeQuery(
      "UPDATE civicrm_option_value SET value='Other Offline' WHERE name='Other Offline'"
    );
    return TRUE;
  }

  /**
   * Adjust stock_qty to float to deal with fractional amounts.
   *
   * Bug: T380804
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4595(): bool {
    CRM_Core_DAO::executeQuery("ALTER TABLE civicrm_value_1_stock_information_10 MODIFY COLUMN stock_qty DOUBLE DEFAULT NULL");
    CRM_Core_DAO::executeQuery("ALTER TABLE log_civicrm_value_1_stock_information_10 MODIFY COLUMN stock_qty DOUBLE DEFAULT NULL");
    CRM_Core_DAO::executeQuery("UPDATE civicrm_custom_field SET data_type= 'Float' WHERE column_name = 'stock_qty'");
    return TRUE;
  }

  /**
   * Fix invalid receipt dates.
   *
   * I checked a couple of these & the are old & we don't really use receipt_date anyway.
   *
   * Bug: T383162
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4600(): bool {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET receipt_date = NULL
      WHERE day(receipt_date) = 0");
    return TRUE;
  }


  /**
   * Fix invalid source_record_id.
   *
   * As of writing we have around 23,000 activity records with the invalid value of 0 in the source record_id column
   * SELECT activity_type_id, MIN(activity_date_time), MAX(activity_date_time),
   * count(*) FROM civicrm_activity WHERE source_record_id = 0 GROUP BY activity_type_id;
   * +------------------+-------------------------+-------------------------+----------+
   * | activity_type_id | MIN(activity_date_time) | MAX(activity_date_time) | count(*) |
   * +------------------+-------------------------+-------------------------+----------+
   * |               80 | 2024-10-09 07:40:02     | 2025-01-14 00:08:03     |     2141 |
   * |              129 | 2020-10-28 00:00:00     | 2020-10-28 00:00:00     |    21604 |
   *
   * The 2 activity types have different origin stories. The ones that have activity_type_id are old. End of.
   *
   * The ones with activity_type_id = 80 started in October last year after
   * 35b0ba5ddd29879a730d4b3d6b8003f18b675c92 was deployed. That commit mistakenly mapped
   * the transaction id value to source_record_id instead of the contribution_id (fixed in prior patch).
   * In most cases the transaction ID was not also a valid contribution ID - however as of writing there are 4
   * instances
   * where it is - ie - the 2141 above is 2155 below.
   *
   * select count(*),max(activity_date_time), MIN(activity_date_time), MAX(source_record_id), MIN(source_record_id)
   * FROM civicrm_activity WHERE subject = 'refund reason';
   * +----------+-------------------------+-------------------------+-----------------------+-----------------------+
   * | count(*) | max(activity_date_time) | MIN(activity_date_time) | MAX(source_record_id) | MIN(source_record_id) |
   * +----------+-------------------------+-------------------------+-----------------------+-----------------------+
   * |     2145 | 2025-01-14 00:08:03     | 2024-10-09 07:40:02     |               7569094 |                     0 |
   *
   * I did a spot check and in these cases the non-NULL value is A valid contribution ID but not THE valid
   * contribution ID - so they should be set to NULL too - hence the query does an OR to pick these up too.
   *
   * Bug: T383162
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4605(): bool {
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_activity SET source_record_id = NULL
      WHERE activity_date_time > '2024-10-09'
      AND (subject = 'refund reason' OR source_record_id = 0)
      AND activity_type_id IN (80, 129)
    ");
    return TRUE;
  }

  /**
   * Clean up empty website records.
   *
   * select count(*) FROM civicrm_website WHERE url IS NULL OR url = '';
   * +----------+
   * | count(*) |
   * +----------+
   * |    10693 |
   * +----------+
   *
   * Bug: T385898
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4610(): bool {
    CRM_Core_DAO::executeQuery("
      DELETE FROM civicrm_website WHERE url IS NULL OR url = ''
    ");
    return TRUE;
  }

  /**
   * Fix the data type of the original_amount field.
   *
   * Note that on our locals this is already 'Money' and the
   * data type of the field in wmf_contribution_extra and
   * log_wmf_contribution_extra is already correct - ie.
   * `original_amount` decimal(20,2) DEFAULT NULL,
   *
   * I avoided the api as the underlying table field is correct already.
   *
   * Also note that some cache clearing was required on staging before the notices
   * disappeared.
   *
   * Bug: T385898
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4615(): bool {
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_custom_field SET data_type = 'Money' WHERE name = 'original_amount'
    ");
    return TRUE;
  }

  /**
   * Bug: T383195
   *
   * Update WMF donor values for new financial year.
   *
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4620(): bool {
    $this->doAnnualWMFDonorRollover();
    return TRUE;
  }

  /**
   * Remove old prospect fields
   *
   * Bug: T395961
   *
   * @return bool
   * @throws CRM_Core_Exception
   */
  public function  upgrade_4630(): bool {
    CustomField::delete(FALSE)
      ->addWhere('is_active', '=', FALSE)
      ->addWhere('name', 'IN', [
        // disabled Mar 2024 was marked 'Legacy data point - Disable by 2023'
        'Steward',
        // disabled Feb 2024
        'Endowment_Stage',
        'Net_Worth',
        'data_axle_net_worth',
        'data_axle_expendable_income',
        'data_axle_donation_interest',
        'data_axle_is_single',
        'data_axle_is_grandparent',
        'data_axle_is_parent',
        'data_axle_number_children',
        'data_axle_security_investor_likelihood',
        'data_axle_stock_investor_likelihood',
        'data_axle_homeowner_investor_likelihood',
        'data_axle_marital_status',
      ])
      ->execute();
    return TRUE;
  }

  /**
   * Install settlement transactions table.
   *
   * This table is likely to be a temporary table but I think it will be
   * helpful as we work through this process for validation.
   */
  public function upgrade_4635(): bool {
    $this->ctx->log->info('Applying update 1001: Create transactions table');
    E::schema()->createEntityTable('schema/SettlementTransaction.entityType.php');
    return TRUE;
  }

  public function upgrade_4640() : bool {
    // On new installs the managed TransactionLog entityType will have created
    // a regular table, but we just want the view.
    CRM_Core_DAO::executeQuery("DROP TABLE IF EXISTS civicrm_transaction_log");
    CRM_Core_DAO::executeQuery("CREATE VIEW civicrm_transaction_log as
      SELECT *
      FROM smashpig.pending");
    return TRUE;
  }

  public function upgrade_4650() : bool {
    $contributionRecurs = ContributionRecur::get(FALSE)
      ->addSelect('address.country_id:abbr', 'contact_id', 'contribution_status_id:name', 'contact.legal_identifier', 'currency')
      ->addJoin('Contact AS contact', 'LEFT', ['contact_id', '=', 'contact.id'])
      ->addJoin('Address AS address', 'LEFT', ['address.contact_id', '=', 'contact.id'], ['address.is_primary', '=', 1])
      ->addWhere('payment_processor_id', '=', 19)
      ->addWhere('contribution_status_id:name', 'IN', ['Pending', 'In Progress', 'Failing'])
      ->addWhere('contribution_recur_smashpig.original_country', 'IS EMPTY')
      ->addWhere('contact.legal_identifier', 'IS NOT EMPTY')
      ->execute();
    foreach ($contributionRecurs as $contributionRecur) {
      // For donors in a country with a fiscal_number mapping, just set the original_country to current country
      if (in_array($contributionRecur['address.country_id:abbr'], ['AR', 'BR', 'CL', 'CO', 'IN', 'MX', 'ZA', 'UY', 'PE'])) {
        ContributionRecur::update(FALSE)
          ->addWhere('id', '=', $contributionRecur['id'])
          ->addValue('contribution_recur_smashpig.original_country:abbr', $contributionRecur['address.country_id:abbr'])
          ->execute();
      }
      else {
        // Guess from currency code
        ContributionRecur::update(FALSE)
          ->addWhere('id', '=', $contributionRecur['id'])
          ->addValue('contribution_recur_smashpig.original_country:abbr', substr($contributionRecur['currency'], 0, 2))
          ->execute();
      }
    }
    return TRUE;
  }

  /**
   * Fix opt_in values skipped because of WmfContact::save update handling
   * Bug: T401353
   *
   * @return bool
   */
  public function upgrade_4655(): bool {
    if (!file_exists('/tmp/optins_to_backfill.csv')) {
      return TRUE;
    }
    $queue = new QueueHelper(\Civi::queue('wmf_data_upgrades', [
      'type' => 'Sql',
      'runner' => 'task',
      'retry_limit' => 10,
      'reset' => FALSE,
      'error' => 'abort',
    ]));
    $queue->setRunAs(['contactId' => CRM_Core_Session::getLoggedInContactID()]);
    $reader = Reader::from('/tmp/optins_to_backfill.csv');

    foreach ($reader->getRecords(['email','timestamp','opt_in']) as $record) {
      $queue->api4('WMFContact', 'BackfillOptIn', [
        'email' => $record['email'],
        'date' => $record['timestamp'],
        'opt_in' => (bool)$record['opt_in'],
      ], [], ['weight' => 100]);
    }
    return TRUE;
  }

  /**
   * Add indexes to civicrm_phone_consent.
   *
   * Bug: T379702
   *
   * @return bool
   */
  public function upgrade_4660(): bool {
    CRM_Core_BAO_SchemaHandler::createIndexes(['civicrm_phone_consent' => ['master_recipient_id', 'phone_number']]);
    return TRUE;
  }

  /**
   * Drop 2020_2021 indexes from wmf_donor, make custom fields non-searchable
   * Bug: T404925
   *
   * @return bool
   */
  public function upgrade_4665(): bool {
    CRM_Core_BAO_SchemaHandler::dropIndexIfExists('wmf_donor', 'total_2020_2021');
    CRM_Core_BAO_SchemaHandler::dropIndexIfExists('wmf_donor', 'INDEX_endowment_total_2020_2021');
    CRM_Core_BAO_SchemaHandler::dropIndexIfExists('wmf_donor', 'INDEX_all_funds_total_2020_2021');
    CRM_Core_BAO_SchemaHandler::dropIndexIfExists('wmf_donor', 'index_all_funds_total_2019_2020');

    \Civi\Api4\CustomField::update(FALSE)
      ->addValue('is_searchable', FALSE)
      ->addWhere('name', 'LIKE', '%2020_2021%')
      ->execute();
    return TRUE;
  }

  public function upgrade_4670(): bool {
    $this->ctx->log->info('Applying update 4670: disable obsolete financial types');
    CRM_Core_DAO::executeQuery("
    UPDATE civicrm_financial_type
    SET is_active = 0
    WHERE name IN (
      'reversal',
      'admin_fraud_reversal',
      'unauthorized_spoof',
      'admin_reversal'
    )
  ");
    return TRUE;
  }

  public function upgrade_4675(): bool {
    $this->ctx->log->info('Applying update 4675: Add contribution_id index to settlement_transaction table');
    CRM_Core_BAO_SchemaHandler::createIndexes(['settlement_transaction' => ['contribution_id']]);
    return TRUE;
  }

  public function upgrade_4680(): bool {
    $this->ctx->log->info('Applying update 4680: Clear out test data from ');
    CRM_Core_DAO::executeQuery('TRUNCATE civicrm_value_contribution_settlement');
    return TRUE;
  }

  /**
   * Update channel to email where the mailing_identifier is set.
   *
   * I did some checks and these are all currently empty - ie
   * select channel, count(*) FROM civicrm_contribution_tracking
   * LEFT JOIN civicrm_value_1_gift_data_7 ON entity_id = contribution_id
   * WHERE mailing_identifier LIKE '%' GROUP BY channel;
   * +---------+----------+
   * | channel | count(*) |
   * +---------+----------+
   * | NULL    | 24356733 |
   * |         |      183 |
   *
   * I agreed with Joseph that we should set the channel for these - going forwards we
   * will set on ingress. In testing the lowest relevant ID is
   * 3573301 so this will start from 3500000 and update in batches of 250k until
   * it runs a query with no affected rows. At 250k rows the query took about 1 second
   * on staging and I think we should be safe assuming no unaffected rows will
   * be in a 250k batch prior to the end of the road... However, if we update the
   * bulk & then need to pick up a few later that's OK - this will happen anyway if
   * we deploy the update before the ingress code goes out.
   *
   * Bug: T406193
   *
   * @return bool
   */
  public function upgrade_4690(): bool {
    $sql = '
      UPDATE civicrm_value_1_gift_data_7 gift
      INNER JOIN civicrm_contribution_tracking ON entity_id = contribution_id SET channel = "Email"
      WHERE mailing_identifier IS NOT NULL
      AND gift.id BETWEEN %1 AND %2';
    $this->queueSQL($sql, [
      1 => [
        'value' => 3500000,
        'type' => 'Integer',
        'increment' => 250000,
      ],
      2 => [
        'value' => 3750000,
        'type' => 'Integer',
        'increment' => 250000,
      ],
    ]);
    return TRUE;
  }

  /**
   * Bug: T406193
   *
   * @return bool
   */
  public function upgrade_4695(): bool {
    $sql = '
      UPDATE civicrm_value_1_gift_data_7 gift
      INNER JOIN civicrm_contribution_tracking ON entity_id = contribution_id SET channel = "Sidebar"
      WHERE utm_medium = "sidebar"
        AND channel IS NULL
      AND gift.id BETWEEN %1 AND %2';
    $this->queueSQL($sql, [
      1 => [
        'value' => 3500000,
        'type' => 'Integer',
        'increment' => 250000,
      ],
      2 => [
        'value' => 3750000,
        'type' => 'Integer',
        'increment' => 250000,
      ],
    ]);
    return TRUE;
  }

  /**
   * Bug: T408769
   * Set donor_status_id to correct 1000 when incorrectly set to 100.
   * Update database field default to 1000.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_4705(): bool {
    CRM_Core_DAO::executeQuery(
      'ALTER TABLE wmf_donor ALTER COLUMN donor_status_id SET DEFAULT 1000'
    );
    CRM_Core_DAO::executeQuery(
      'UPDATE wmf_donor SET donor_status_id = 1000 WHERE donor_segment_id = 1000 AND donor_status_id = 100'
    );
    return TRUE;
  }

  /**
   * Bug: T406193
   *
   * Set channel = 'Recurring Gift' for all non-first recurrings.
   *
   * On digging this will change 1495 that are currently email
   * and 343 that are currently sidebar - I think that are just ones that happened
   * very recently & hopefully were teething. With the email ones I specifically
   * missed off checking channel is NULL when doing the update.
   *
   * @return bool
   */
  public function upgrade_4731(): bool {
    $sql = '
      UPDATE civicrm_value_1_gift_data_7 gift
      INNER JOIN civicrm_contribution current ON current.id = gift.entity_id
        AND current.contribution_recur_id IS NOT NULL
      INNER JOIN civicrm_contribution first
        ON first.contribution_recur_id = current.contribution_recur_id
        AND first.id < current.id
        AND first.receive_date < current.receive_date
      SET channel = "Recurring Gift"
      WHERE (channel IS NULL OR channel <> "Recurring Gift")
      AND gift.id BETWEEN %1 AND %2';
    $this->queueSQL($sql, [
      1 => [
        'value' => 22000000,
        'type' => 'Integer',
        'increment' => 1000000,
      ],
      2 => [
        'value' => 23000000,
        'type' => 'Integer',
        'increment' => 1000000,
      ],
    ]);
    return TRUE;
  }

  /**
   * Bug: T406193
   *
   * Set channel = 'Direct_Mail' WHERE utm_medium = 'mail'
   *
   * Note that it might be we update to 'Direct Mail' - I'm just trying
   * to clarify with others but we will need to do an update on existing
   * 'Direct_Mail' at that point anyway so let's knock this off.
   *
   * There are < 2000 affected so let's not batch. The source ones are a bit
   * slow so looking at the approach there.
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4735(): bool {
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_value_1_gift_data_7 gift
      INNER JOIN civicrm_contribution c ON c.id = gift.entity_id
      INNER JOIN civicrm_contribution_tracking t ON t.contribution_id = c.id
       SET channel = 'Direct_Mail'
      WHERE (t.utm_medium = 'mail')
        AND (channel IS NULL OR channel <>'')
    ");

    // There are literally 10 of these...
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_value_1_gift_data_7 gift
      INNER JOIN civicrm_contribution c ON c.id = gift.entity_id
      INNER JOIN civicrm_contribution_tracking t ON t.contribution_id = c.id
       SET channel = 'Direct_Mail'
      WHERE (t.utm_medium = 'DMURL')
        AND (channel IS NULL OR channel <>'')
    ");

    // and only 19 of these. Count is the same for '%dmurl%'.
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_value_1_gift_data_7 gift
      INNER JOIN civicrm_contribution c ON c.id = gift.entity_id
      INNER JOIN civicrm_contribution_tracking t ON t.contribution_id = c.id
       SET channel = 'Direct_Mail'
      WHERE (t.utm_medium = 'endowment' AND utm_source LIKE 'dmurl.%')
        AND (channel IS NULL OR channel <>'')
    ");

    return TRUE;
  }

  /**
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4740(): bool {
    $this->ctx->log->info('Applying update 4740: Tie all venmo usernames to use @ as prefix');
    CRM_Core_DAO::executeQuery("
    UPDATE wmf_external_contact_identifiers
    SET venmo_user_name = CONCAT('@', TRIM(venmo_user_name))
    WHERE venmo_user_name IS NOT NULL
      AND TRIM(venmo_user_name) != ''
      AND LEFT(TRIM(venmo_user_name), 1) != '@'
    ");
    return TRUE;
  }

  /**
   * Fix some missing mailing identifiers.
   *
   * Bug: T406193
   */
  public function upgrade_4745(): bool {
    $queries = [
      "UPDATE civicrm_contribution_tracking LEFT JOIN civicrm_value_1_gift_data_7 ON entity_id = contribution_id SET mailing_identifier = 'sp73493245', channel = 'Email' WHERE utm_source = 'sp73493245'",
      "UPDATE civicrm_contribution_tracking LEFT JOIN civicrm_value_1_gift_data_7 ON entity_id = contribution_id SET mailing_identifier = 'sp74626175', channel = 'Email' WHERE utm_source = 'sp74626175'",
      "UPDATE civicrm_contribution_tracking LEFT JOIN civicrm_value_1_gift_data_7 ON entity_id = contribution_id SET mailing_identifier = 'sp74626242', channel = 'Email' WHERE utm_source = 'sp74626242'",
      "UPDATE civicrm_contribution_tracking LEFT JOIN civicrm_value_1_gift_data_7 ON entity_id = contribution_id SET mailing_identifier = 'sp74626249', channel = 'Email' WHERE utm_source = 'sp74626249'",
    ];
    foreach ($queries as $query) {
      CRM_Core_DAO::executeQuery($query);
    }
    return TRUE;
  }

  /**
   * Bug: T406193
   *
   * Update channel for banners, portals, apps.
   *
   * This leaves some minor cleanups but should mean most online gifts have channels,
   * excepting the ones that will wind up as 'Other Online'. There are a few email ones that
   * might need some cleaning up
   *
   * @return bool
   */
  public function upgrade_4751(): bool {
    $sql = "UPDATE
    civicrm_value_1_gift_data_7 gift
        INNER JOIN civicrm_contribution c ON c.id = gift.entity_id
        INNER JOIN civicrm_contribution_tracking t ON t.contribution_id = c.id
    SET channel =
       CASE
           WHEN utm_medium = 'wikimediaportal'
             THEN 'Wikimedia Portal'

           WHEN utm_medium = 'portal' AND utm_campaign = 'portalBanner'
             THEN 'Portal Banner'

           WHEN utm_medium = 'portal'
             THEN 'Other Portal'

           WHEN utm_medium IN ('wikipediaapp', 'wikipediaappfeed')
             THEN 'Wikipedia App'

           WHEN utm_medium IN ('google', 'facebook', 'instagram', 'tiktok', 'threads')
             THEN 'Social Media'

           WHEN utm_medium = 'pagelink'
             THEN 'Other Online'

           -- from here down is implicitly utm_medium sitenotice or endowment + utm_source LIKE B%
           WHEN utm_source LIKE '%\_m\_%'
               OR utm_source LIKE '%mob%'
               THEN 'Mobile Banner'

           WHEN utm_source LIKE '%dsk%'
               THEN 'Desktop Banner'

           ELSE 'Other Banner'
           END

WHERE (
  utm_medium IN (
      'sitenotice',
      'wikimediaportal', 'portal'
      'wikipediaapp', 'wikipediaappfeed',
      'google', 'facebook', 'instagram', 'tiktok', 'threads',
      'pagelink'
    )
    OR (utm_medium = 'endowment' AND utm_source LIKE 'B%')
  )
  AND (gift.channel = '' OR gift.channel IS NULL)
        AND gift.id BETWEEN %1 AND %2";
    $this->queueSQL($sql, [
      1 => [
        'value' => 1,
        'type' => 'Integer',
        'increment' => 300000,
      ],
      2 => [
        'value' => 300000,
        'type' => 'Integer',
        'increment' => 300000,
      ],
    ]);
    return TRUE;
  }

  /**
   * Backfill is_major_gift.
   *
   * Bug: T406193
   *
   * (4.192 sec)
   *
   * @return bool
   */
  public function upgrade_4761(): bool {
    $sql = 'UPDATE civicrm_value_1_gift_data_7 gift
    INNER JOIN civicrm_contribution_tracking t ON t.contribution_id = gift.entity_id
    SET is_major_gift = 1
    WHERE utm_medium LIKE "MG%"
      AND utm_medium NOT LIKE "mgbxb8%"
    ';
    CRM_Core_DAO::executeQuery($sql);

    // All major gifts 10k+ except chapter gifts.
    $sql = "UPDATE civicrm_contribution c
    LEFT JOIN  civicrm_contribution_tracking t ON t.contribution_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 gift ON gift.entity_id = c.id
SET is_major_gift = 1
WHERE total_amount >= 10000
AND channel <> 'Chapter Gifts'";

    // lower threshold in the past - backfill.
    CRM_Core_DAO::executeQuery($sql);
    $sql = "UPDATE civicrm_contribution c
    LEFT JOIN  civicrm_contribution_tracking t ON t.contribution_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 gift ON gift.entity_id = c.id
SET is_major_gift = 1
WHERE total_amount >= 1000
  AND receive_date < '2023-07-01'
AND channel <> 'Chapter Gifts'";
    CRM_Core_DAO::executeQuery($sql);

    $sql = "UPDATE civicrm_contribution c
    LEFT JOIN  civicrm_contribution_tracking t ON t.contribution_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 gift ON gift.entity_id = c.id
SET is_major_gift = 1
WHERE gift.appeal LIKE 'mg%'
AND channel <> 'Chapter Gifts'";
    CRM_Core_DAO::executeQuery($sql);

    $sql = "UPDATE civicrm_contribution c
    LEFT JOIN  civicrm_contribution_tracking t ON t.contribution_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 gift ON gift.entity_id = c.id
SET is_major_gift = 1
WHERE utm_medium LIKE 'mg%'
AND channel <> 'Chapter Gifts'";
    CRM_Core_DAO::executeQuery($sql);

    // Legacy clean up - no need for ongoing handling of these.
    $sql = "UPDATE civicrm_contribution c
    LEFT JOIN  civicrm_contribution_tracking t ON t.contribution_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 gift ON gift.entity_id = c.id
SET is_major_gift = 1
WHERE utm_medium = 'email'
  AND utm_campaign LIKE 'm%'
  AND utm_campaign NOT LIKE 'missedyou%'
AND channel <> 'Chapter Gifts'";
    CRM_Core_DAO::executeQuery($sql);

    // Legacy clean up - no need for ongoing handling of these.
    $sql = "UPDATE civicrm_contribution c
    LEFT JOIN  civicrm_contribution_tracking t ON t.contribution_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 gift ON gift.entity_id = c.id
SET is_major_gift = 1
WHERE package like 'NOV3%'
   OR package like 'DEC3%'
   OR package like 'FEB3%'
   OR package like 'MAR3%'
   OR package = 'MARND26'
   OR package like 'MAY3%'
   OR package = 'DECND26'
AND channel <> 'Chapter Gifts'";
    CRM_Core_DAO::executeQuery($sql);

    // This pattern is in use in 2026 & hopefully will be going forwards.
    // However getChannel() could change to Direct Mail and we might add
    // str_ends_with($appeal, 'MGF') on the principle we should show endowment
    // is_major_gift vs not is_major_gift.
    // Note previous updates should cause the source like dmurl to be picked up.
    $sql = "UPDATE civicrm_contribution c
    LEFT JOIN  civicrm_contribution_tracking t ON t.contribution_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 gift ON gift.entity_id = c.id
SET is_major_gift = 1
WHERE gift.appeal like '%MGF' AND channel in ('Direct Mail', 'Direct_Mail')
AND channel <> 'Chapter Gifts'";
    CRM_Core_DAO::executeQuery($sql);

    // Legacy clean up - no need for ongoing handling of these.
    // Direct_Mail not really a thing here but for completeness.
    $sql = "UPDATE civicrm_contribution c
    LEFT JOIN  civicrm_contribution_tracking t ON t.contribution_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 gift ON gift.entity_id = c.id
SET is_major_gift = 1
WHERE gift.appeal in ('WMF0824', 'WMF0924RE') AND channel in ('Direct Mail', 'Direct_Mail')
AND channel <> 'Chapter Gifts'";
    CRM_Core_DAO::executeQuery($sql);

    // This pattern is in use in 2026 & seems ongoing
    $sql = "UPDATE civicrm_contribution c
    LEFT JOIN  civicrm_contribution_tracking t ON t.contribution_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 gift ON gift.entity_id = c.id
SET is_major_gift = 1
WHERE (
  gift.appeal in ('WMF1124RE' , 'White Mail')
  OR gift.appeal LIKE '%WM')
  AND channel in ('Direct Mail', 'Direct_Mail')
  AND total_amount >= 250
AND channel <> 'Chapter Gifts'";
    CRM_Core_DAO::executeQuery($sql);
    return TRUE;
  }

  /**
   * Fix Direct_Mail to Direct Mail.
   *
   * Bug: T406193
   *
   * @return bool
   */
  public function upgrade_4755(): bool {
    CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_value_1_gift_data_7 gift SET channel = "Direct Mail" WHERE channel = "Direct_Mail"'
    );
    return TRUE;
  }

  /**
   * Bug: T406193
   *
   * Set channel = 'Recurring Gift' for all non-first recurrings.
   *
   * There are just a few more of these that need to be set.
   * It should just take a few minutes to do these.
   *
   * @return bool
   */
  public function upgrade_4760(): bool {
    $sql = '
      UPDATE civicrm_value_1_gift_data_7 gift
      INNER JOIN civicrm_contribution current ON current.id = gift.entity_id
        AND current.contribution_recur_id IS NOT NULL
      INNER JOIN civicrm_contribution first
        ON first.contribution_recur_id = current.contribution_recur_id
        AND first.id < current.id
        AND first.receive_date < current.receive_date
      SET channel = "Recurring Gift"
      WHERE (channel IS NULL OR channel <> "Recurring Gift")';
    CRM_Core_DAO::executeQuery($sql);
    return TRUE;
   }

  /**
   * Bug: T406193
   *
   * Set channel = 'Recurring Gift' for all non-first recurrings.
   *
   * There are just a few more of these that need to be set.
   * It should just take a few minutes to do these.
   *
   * @return bool
   */
  public function upgrade_4767(): bool {
    $sql = 'INSERT INTO civicrm_value_1_gift_data_7
    (entity_id, channel, campaign)
    SELECT DISTINCT current.id, "Recurring Gift", "Online Gift"
    FROM civicrm_contribution current
    INNER JOIN civicrm_contribution first
      ON first.contribution_recur_id = current.contribution_recur_id
      AND first.contribution_recur_id > 0
      AND current.contribution_recur_id IS NOT NULL
      AND first.id < current.id
    --   Not needed - I checked -- AND first.receive_date < current.receive_date
    LEFT JOIN civicrm_value_1_gift_data_7 gift
      ON gift.entity_id = current.id
      WHERE gift.channel IS NULL OR gift.channel <> "Recurring Gift"
      AND current.id BETWEEN %1 AND %2
      ON DUPLICATE KEY UPDATE
  channel = VALUES(channel)
    ';

        $this->queueSQL($sql, [
          1 => [
            'value' => 16960000,
            'type' => 'Integer',
            'increment' => 300000,
          ],
          2 => [
            'value' => 17260000,
            'type' => 'Integer',
            'increment' => 300000,
          ],
        ]);
    return TRUE;
  }

  /**
   * Bug: T406193
   *
   * Set channel = 'Recurring Gift' for all non-first recurrings.
   *
   * There are just a few more of these that need to be set.
   * It should just take a few minutes to do these.
   *
   * @return bool
   */
  public function upgrade_4770(): bool {
    $sql = '
    UPDATE civicrm_contribution current
    INNER JOIN civicrm_contribution first
      ON first.contribution_recur_id = current.contribution_recur_id
      AND first.contribution_recur_id > 0
      AND current.contribution_recur_id IS NOT NULL
      AND first.id < current.id
    --   Not needed - I checked -- AND first.receive_date < current.receive_date
    LEFT JOIN civicrm_value_1_gift_data_7 gift
      ON gift.entity_id = current.id
    SET channel = "Recurring Gift"
      WHERE (gift.channel <> "Recurring Gift")

    ';
    CRM_Core_DAO::executeQuery($sql);
    return TRUE;
  }

  /**
   * Update channel to email where the mailing_identifier is set.
   *
   * Similar to 4690 but this covers the INSERT.
   *
   * Bug: T406193
   *
   * @return bool
   */
  public function upgrade_4775(): bool {
    $sql = '
      INSERT INTO civicrm_value_1_gift_data_7 (entity_id, channel, campaign)
      SELECT DISTINCT contribution_id,
             "Email",
             "Online Gift"
      FROM civicrm_contribution_tracking
      LEFT JOIN civicrm_value_1_gift_data_7 gift
        ON entity_id = contribution_id
      WHERE mailing_identifier IS NOT NULL
        AND (gift.channel IS NULL OR gift.channel = "")
      AND contribution_id BETWEEN %1 AND %2
      ON DUPLICATE KEY UPDATE
       channel = VALUES(channel)
      ';
    $this->queueSQL($sql, [
      1 => [
        'value' => 4900000,
        'type' => 'Integer',
        'increment' => 500000,
      ],
      2 => [
        'value' => 5400000,
        'type' => 'Integer',
        'increment' => 500000,
      ],
    ]);
    return TRUE;
  }


  /**
   * Bug: T406193
   *
   * @return bool
   */
  public function upgrade_4780(): bool {
    $sql = '
     INSERT INTO civicrm_value_1_gift_data_7 (entity_id, channel, campaign)
      SELECT DISTINCT
        contribution_id,
         CASE
           WHEN utm_medium = "sidebar" THEN "Sidebar"
           WHEN utm_medium = "portal" AND utm_campaign = "portalBanner" THEN "Portal Banner"
           WHEN utm_medium = "portal" THEN "Other Portal"
           WHEN utm_medium = "WikipediaApp" THEN "WikipediaApp"
           WHEN utm_medium = "WikipediaAppFeed" THEN "WikipediaApp"
           WHEN utm_medium = "wmfSite" THEN "Other Online"
           WHEN utm_medium = "Waystogive" THEN "Other Online"
           WHEN utm_medium = "spontaneous" THEN "Other Online"
           WHEN utm_medium = "donatewiki_page" THEN "Other Online"
           WHEN utm_medium = "sitenotice" AND (utm_source LIKE "%\_m\_%" OR utm_source LIKE "%mob%")
               THEN "Mobile Banner"
           WHEN utm_medium = "sitenotice" AND utm_source LIKE "%dsk%"
               THEN "Desktop Banner"
           WHEN utm_medium = "sitenotice" THEN "Other Banner"
           WHEN utm_medium = "SocialMedia" THEN "Social Media"
           END as channel,
         "Online Gift"
      FROM civicrm_contribution_tracking
      LEFT JOIN civicrm_value_1_gift_data_7 gift
        ON entity_id = contribution_id
      WHERE utm_medium IN (
        "sidebar", "portal", "WikipediaApp", "wmfSite", "WikipediaAppFeed",
           "Waystogive",
           "sitenotice",
           "spontaneous",
           "donatewiki_page",
           "SocialMedia"
        )
        AND (gift.channel IS NULL OR gift.channel = "")
      AND contribution_id BETWEEN %1 AND %2
      ON DUPLICATE KEY UPDATE
       channel = VALUES(channel)';

    $this->queueSQL($sql, [
      1 => [
        'value' => 250000,
        'type' => 'Integer',
        'increment' => 250000,
      ],
      2 => [
        'value' => 500000,
        'type' => 'Integer',
        'increment' => 250000,
      ],
    ]);
    return TRUE;
  }

  /**
   * Bug: T410566
   *
   * Clean up supplemental address 1 data where it is equal to contact display name.
   * *
   * @return bool
   */
  public function upgrade_4785(): bool {
    CRM_Core_DAO::executeQuery('CREATE TEMPORARY TABLE addr_to_fix (id INT PRIMARY KEY)');
    $sql = '
      INSERT INTO addr_to_fix (id)
      SELECT a.id
      FROM civicrm_address a
      JOIN civicrm_contact c ON a.contact_id = c.id
      WHERE a.supplemental_address_1 = c.display_name
        AND a.supplemental_address_1 <> ""
        AND a.supplemental_address_1 IS NOT NULL
      ';
    CRM_Core_DAO::executeQuery($sql);
    $sql = '
      UPDATE civicrm_address
      SET supplemental_address_1 = NULL
      WHERE id IN (SELECT id FROM addr_to_fix)
      ';
    CRM_Core_DAO::executeQuery($sql);
    CRM_Core_DAO::executeQuery('DROP TABLE addr_to_fix');
    return TRUE;
  }


  /**
   * Bug: T412539
   *
   * Correct cancellation reasons for cancelled Paypal recurring contributions since Sept 2022.
   * *
   * @return bool
   */
  public function upgrade_4791(): bool {
    CRM_Core_DAO::executeQuery('CREATE TEMPORARY TABLE tmp_recur_cancel_reason (recur_id INT PRIMARY KEY, cancel_reason VARCHAR(255))');
    $sql = "
      INSERT INTO tmp_recur_cancel_reason (recur_id, cancel_reason)
      SELECT
        recur_id,
        cancel_reason
      FROM (
        SELECT
          r.id AS recur_id,
          lr1.cancel_reason,
          ROW_NUMBER() OVER (
            PARTITION BY r.id
            ORDER BY lr1.log_date
          ) AS rn
        FROM civicrm_contribution_recur r
        INNER JOIN log_civicrm_contribution_recur lr1
          ON lr1.id = r.id
        INNER JOIN log_civicrm_contribution_recur lr2
          ON lr2.id = r.id
          AND lr2.log_date > lr1.log_date
          AND lr2.log_date <= lr1.log_date + INTERVAL 24 HOUR
        WHERE r.contribution_status_id = 3
          AND r.payment_processor_id IN (6,7)
          AND r.cancel_reason = '(auto) User Cancelled via Gateway'
          AND r.cancel_date > '2022-09-01'
          AND lr1.cancel_reason IS NOT NULL
          AND lr1.cancel_reason <> '(auto) User Cancelled via Gateway'
          AND lr2.cancel_reason = '(auto) User Cancelled via Gateway'
      ) t
      WHERE rn = 1
    ";
    CRM_Core_DAO::executeQuery($sql);
    $sql = '
      UPDATE civicrm_contribution_recur r
      JOIN tmp_recur_cancel_reason t
        ON t.recur_id = r.id
      SET r.cancel_reason = t.cancel_reason
    ';
    CRM_Core_DAO::executeQuery($sql);
    CRM_Core_DAO::executeQuery('DROP TEMPORARY TABLE tmp_recur_cancel_reason');
    return TRUE;
  }


  /**
   * Convert active BGN recurring contributions to EUR
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4790(): bool {
    $sql = "UPDATE civicrm_contribution_recur
    SET currency = 'EUR',
        amount = ROUND(0.512 * amount, 2)
    WHERE currency = 'BGN'
    AND contribution_status_id = 5";
    CRM_Core_DAO::executeQuery($sql);
    return TRUE;
  }

  /**
   * Bug: T408141
   *
   * Backfill missing all_funds_last_donation_date and all_funds_first_donation_date (about 650k rows, missing for
   * older endowment donors).
   * *
   * @return bool
   */
  public function upgrade_4795(): bool {
    $sql = '
    UPDATE wmf_donor w
    JOIN (
        SELECT
            c.contact_id AS contact_id,
            MAX(c.receive_date) AS latest_date
        FROM civicrm_contribution c
        WHERE c.contribution_status_id = 1
        AND c.total_amount > 0
        AND (c.trxn_id IS NULL OR c.trxn_id NOT LIKE "RFD %")
        GROUP BY c.contact_id
    ) sub ON w.entity_id = sub.contact_id
    SET w.all_funds_last_donation_date = sub.latest_date
    WHERE w.all_funds_last_donation_date IS NULL
    OR w.all_funds_last_donation_date < sub.latest_date
      ';
    CRM_Core_DAO::executeQuery($sql);
    $sql = '
    UPDATE wmf_donor w
    JOIN (
        SELECT
            c.contact_id AS contact_id,
            MIN(c.receive_date) AS first_date
        FROM civicrm_contribution c
        WHERE c.contribution_status_id = 1
        AND c.total_amount > 0
        AND (c.trxn_id IS NULL OR c.trxn_id NOT LIKE "RFD %")
        GROUP BY c.contact_id
    ) sub ON w.entity_id = sub.contact_id
    SET w.all_funds_first_donation_date = sub.first_date
    WHERE w.all_funds_first_donation_date IS NULL
    OR w.all_funds_first_donation_date > sub.first_date
      ';
    CRM_Core_DAO::executeQuery($sql);
    return TRUE;
  }


  /**
   * Bug: T412767
   *
   * Update incorrect DM package codes on contributions
   * Get the corrected DM packaged code from the DM activity in the relevant time period
   * and apply it to the contribution. REGEX filters only codes needing correction.
   *
   * @return bool
   */
  public function upgrade_4800(): bool {
    $sql = '
    UPDATE civicrm_contribution cont
    INNER JOIN civicrm_value_1_gift_data_7 gd
      ON cont.id = gd.entity_id
    INNER JOIN civicrm_activity_contact ac
      ON ac.contact_id = cont.contact_id
    INNER JOIN civicrm_activity act
      ON act.id = ac.activity_id
     AND act.activity_type_id = 181
     AND act.activity_date_time BETWEEN "2025-11-10" AND "2025-12-05"
    INNER JOIN civicrm_value_direct_mail_data dmact
      ON dmact.entity_id = act.id
    SET gd.package = dmact.direct_mail_package
    WHERE gd.package REGEXP "^MV[P0-9][123]$|^[ABCDEF][1-6]$|^ND7$"
      AND cont.receive_date > "2025-11-10 00:00:00"
      ';
    CRM_Core_DAO::executeQuery($sql);
    return TRUE;
  }


  /**
   * Fix non-USD donations which were initially recorded correctly but later
   * incorrectly updated to set the USD total_amount to the original_amount
   *
   * @see https://phabricator.wikimedia.org/T412025
   * @return bool
   */
  public function upgrade_4805(): bool {
    $sql = "SELECT c.id, l.total_amount
        FROM civicrm_contribution c
        INNER JOIN wmf_contribution_extra x ON x.entity_id=c.id
        INNER JOIN log_civicrm_contribution l ON l.id = c.id AND l.log_action = 'insert'
        WHERE x.original_currency NOT IN ('USD', 'PAB', 'BMD') -- two currencies pegged to dollar
        AND c.total_amount = x.original_amount
        AND c.receive_date between '2025-07-01' and '2025-12-01'";
    $result = CRM_Core_DAO::executeQuery($sql);
    while ($result->fetch()) {
      $this->queueApi4('Contribution', 'update', [
          'values' => [
            'total_amount' => $result->total_amount,
          ],
          'where' => [
            ['id', '=', $result->id],
          ],
        ]
      );
    }
    return TRUE;
  }

  /**
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4810(): bool {
    CRM_Core_DAO::executeQuery("UPDATE wmf_external_contact_identifiers
        SET venmo_user_name = CONCAT('@', TRIM(venmo_user_name))
        WHERE venmo_user_name IS NOT NULL
        AND TRIM(venmo_user_name) != ''
        AND LEFT(TRIM(venmo_user_name), 1) != '@'
    ");
    return TRUE;
  }

/**
 * Bug: T386031
 *
 * We have two appeals: White Mail and whitemail.
 * Let's just make them all White Mail (which is most commonly used now)
 *
 * @return bool
 */
  public function upgrade_4815(): bool {
    $sql = '
    UPDATE civicrm_value_1_gift_data_7
    SET appeal = "White Mail"
    WHERE appeal = "whitemail";
    ';
    CRM_Core_DAO::executeQuery($sql);
    return TRUE;
  }

  /**
   * Bug: T394731
   *
   * Merge all anonymous contacts who have no address except country = US and no email or phone into contact ID 72.
   * Just over 2000 contacts.
   *
   * @return bool
   */
  public function upgrade_4820() : bool {
    $contactIds = \Civi\Api4\Contact::get(FALSE)
      ->addSelect('id')
      ->addWhere('first_name', '=', 'Anonymous')
      ->addWhere('last_name', '=', 'Anonymous')
      ->addWhere('email_primary', 'IS EMPTY')
      ->addWhere('phone_primary', 'IS EMPTY')
      ->addClause('OR', ['address_primary.country_id', '=', 1228], ['address_primary.country_id', 'IS EMPTY'])
      ->addWhere('address_primary.street_address', 'IS EMPTY')
      ->addWhere('address_primary.city', 'IS EMPTY')
      ->addWhere('address_primary.postal_code', 'IS EMPTY')
      ->addWhere('is_deleted', '=', FALSE)
      ->execute()->column('id');
    foreach ($contactIds as $contactId) {
      \Civi\Api4\Contact::mergeDuplicates(FALSE)
        ->setContactId(72)
        ->setDuplicateId($contactId)
        ->setMode('safe')
        ->execute();
    }
    return TRUE;
  }

  /**
   * Create or update GrantTransaction table from entityType.
   */
  public function upgrade_4830() {
    $filePath = __DIR__ . "/../../schema/GrantTransaction.entityType.php";
    $entityDefn = include $filePath;
    $sql = Civi::schemaHelper()->arrayToSql($entityDefn);
    CRM_Core_DAO::executeQuery($sql);
    return TRUE;
  }

  /**
   * Bug: T415642
   *
   * Delete all the snooze activities that are repeats.
   * Find the lowest id activity when grouping by contact_id and activity subject (which contains the snooze until
   * date), then delete all the activities with higher ids.
   *
   * @return bool
   */
  public function upgrade_4835(): bool {
    $sql = '
      CREATE TEMPORARY TABLE duplicate_activities AS
      SELECT ac.contact_id, a.subject, MIN(a.id) AS min_id
      FROM civicrm_activity a
      INNER JOIN civicrm_activity_contact ac
        ON ac.activity_id = a.id
        AND ac.record_type_id = 2
      WHERE a.activity_type_id = 174
        AND a.subject LIKE "Email snoozed until %"
      GROUP BY ac.contact_id, a.subject
      HAVING COUNT(a.id) > 1
    ';
    CRM_Core_DAO::executeQuery($sql);
    CRM_Core_DAO::executeQuery('ALTER TABLE duplicate_activities ADD INDEX idx_lookup (contact_id, subject)');
    $sql = '
    DELETE a
    FROM civicrm_activity a
    INNER JOIN civicrm_activity_contact ac
      ON ac.activity_id = a.id
      AND ac.record_type_id = 2
    INNER JOIN duplicate_activities keeper
      ON keeper.contact_id = ac.contact_id
      AND keeper.subject = a.subject
    WHERE a.activity_type_id = 174
      AND a.subject LIKE "Email snoozed until %"
      AND a.id != keeper.min_id
    ';
    CRM_Core_DAO::executeQuery($sql);
    CRM_Core_DAO::executeQuery('DROP TEMPORARY TABLE duplicate_activities');
    return TRUE;
  }

  /**
   * Save screen height and width in their own contribution tracking fields
   *
   *
   * Bug: T411901
   *
   * @return bool
   */
  public function upgrade_4840(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_contribution_tracking', 'screen_height', FALSE)) {
      CRM_Core_DAO::executeQuery("
        ALTER TABLE civicrm_contribution_tracking ADD COLUMN screen_height
        varchar(255) COMMENT 'Device screen height.' DEFAULT NULL;
      ");
    }
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_contribution_tracking', 'screen_width', FALSE)) {
      CRM_Core_DAO::executeQuery("
        ALTER TABLE civicrm_contribution_tracking ADD COLUMN screen_width
        varchar(255) COMMENT 'Device screen width.' DEFAULT NULL;
      ");
    }
    return TRUE;
  }

  /**
   * Bug: T416018
   *
   * Add target contact (same as source contact) to existing double opt in activities
   *
   * @return bool
   */
  public function upgrade_4845(): bool {
    $sql = '
      INSERT INTO civicrm_activity_contact (activity_id, contact_id, record_type_id)
      SELECT
          ac.activity_id,
          ac.contact_id,
          3
      FROM civicrm_activity_contact ac
      INNER JOIN civicrm_activity a ON ac.activity_id = a.id
      WHERE a.activity_type_id = 220
        AND ac.record_type_id = 2
    ';
    CRM_Core_DAO::executeQuery($sql);
    return TRUE;
  }

  /**
   * Bug: T416722
   *
   * Fix bad data in contribution_tracking source and banner for app donations.
   *
   * @return bool
   */
  public function upgrade_4850(): bool {
    // 51 rows
    $contributionTrackings = \Civi\Api4\ContributionTracking::get(FALSE)
      ->addSelect('utm_source', 'banner')
      ->addWhere('banner', 'REGEXP', 'enCA_CA_2025_1215_Test[Ai]')
      ->addWhere('utm_medium', '=', 'WikipediaApp')
      ->execute();
    foreach ($contributionTrackings as $tracking) {
      \Civi\Api4\ContributionTracking::update(FALSE)
        ->addValue('utm_source', str_replace('Test', 'Test_', $tracking['utm_source']))
        ->addValue('banner', str_replace('Test', 'Test_', $tracking['banner']))
        ->addWhere('id', '=', $tracking['id'])
        ->execute();
    }
    // 3942 rows
    $contributionTrackings = \Civi\Api4\ContributionTracking::get(FALSE)
      ->addSelect('utm_source', 'banner')
      ->addWhere('banner', 'REGEXP', '_2025_121[58]_')
      ->addWhere('utm_medium', '=', 'WikipediaApp')
      ->execute();
    foreach ($contributionTrackings as $tracking) {
      \Civi\Api4\ContributionTracking::update(FALSE)
        ->addValue('utm_source', str_replace('2025_12', '2025_B2526_12', $tracking['utm_source']))
        ->addValue('banner', str_replace('2025_12', '2025_B2526_12', $tracking['banner']))
        ->addWhere('id', '=', $tracking['id'])
        ->execute();
    }
    return TRUE;
  }

  /**
   * Bug: T417595
   *
   * Fix inconsistency with Wikipedia App channel.
   *
   * Took almost no time on staging
   * Query OK, 14098 rows affected (8.055 sec)
   * Rows matched: 14098  Changed: 14098  Warnings: 0
   *
   * @return bool
   */
  public function upgrade_4855(): bool {
    CRM_Core_DAO::executeQuery(
      "UPDATE civicrm_value_1_gift_data_7 SET channel = 'Wikipedia App'  WHERE channel = 'WikipediaApp'"
    );
    return TRUE;
  }

  /**
   * Use api-valid option value names.
   *
   * Per https://lab.civicrm.org/dev/core/-/issues/6342 we have some option_value names
   * that cannot easily be reproduced on staging using the api.
   *
   * I don't believe changing them on prod would cause any problems as it
   * is the value that is saved in the DB and don't interact with these ones via code.
   *
   * @return bool
   */
  public function upgrade_4860(): bool {
    $pairs = [
      '>$5B' => 'gt_5b',
      '>$1B' => 'gt_1b',
      '>$10B' => 'gt_10b',
      '$100 Million +' => '_100_Million_plus',
    ];
    foreach ($pairs as $old => $new) {
      CRM_Core_DAO::executeQuery(
        "UPDATE civicrm_option_value SET name = '{$new}'
        WHERE name = '{$old}' AND option_group_id = 130"
      );
    }
    $pairs = [
      '$250-999' => '250_999',
      'Under $250' => 'Under_250',
    ];
    foreach ($pairs as $old => $new) {
      CRM_Core_DAO::executeQuery(
        "UPDATE civicrm_option_value SET name = '{$new}'
        WHERE name = '{$old}' AND option_group_id = 34"
      );
    }
    return TRUE;
  }

  public function upgrade_4870(): bool {
    CRM_Core_DAO::executeQuery("
      ALTER TABLE civicrm_phone_consent
      MODIFY COLUMN master_recipient_id bigint(20) unsigned DEFAULT NULL COMMENT 'ID of the recipient that contains consent history'");
    return TRUE;
  }

  /**
   * Make activity tracking extend more subtypes
   */
  public function upgrade_4880(): bool {
    $this->addCustomFields();
    $recurringCancelActivityId = OptionValue::get(FALSE)
      ->addWhere('name', '=', 'Cancel Recurring Contribution')
      ->execute()
      ->first()['value'];
    $recurringModifyActivityId = OptionValue::get(FALSE)
      ->addWhere('name', '=', 'Update Recurring Contribution')
      ->execute()
      ->first()['value'];

    CustomGroup::update(FALSE)
      ->addWhere('name', '=', 'activity_tracking')
      ->addValue('extends_entity_column_value', [
        165, // Recurring Upgrade
        166, // Recurring Upgrade Decline
        168, // Recurring Downgrade
        201, // Recurring Paused
        220, // Double Opt-In
        230, // Recurring Annual Conversion
        $recurringCancelActivityId,
        $recurringModifyActivityId,
      ])
      ->execute();
    return TRUE;
  }

  /**
   * The Trustly settlement process incorrectly picked up some original transactions
   * rather than the newer ones because the gravy ID related to the original.
   *
   * I originally thought they were only when they were subsequent recurrings but
   * in some cases the original has the same trxn_id as the recurring but is not linked to it.
   *
   * Since these are all ones where
   * 1) they are USD
   * 2) there is no reason for them to have changed
   * 3) we have no legit fee or settlement info
   *
   * I think we can just update them back to the original amount - I find 284.
   *
   * Note that this leaves some odd financial_trxn records. Since I ALSO fixed a handful
   * manually, leaving the same odd records I think getting this out quickly and then a slower
   * clean up on them makes sense. It's kinda optional to fix them.
   *
   * Bug: T418332
   *
   * @return bool
   */
  public function upgrade_4890(): bool {
    $badTrustlyBadBadTrustly = CRM_Core_DAO::executeQuery(
      "select c.id, c.contact_id, c.receive_date, c.total_amount, original_amount, r.trxn_id, MAX(log_date) as ld FROM wmf_contribution_extra x INNER JOIN civicrm_contribution c ON c.id =x.entity_id AND x.backend_processor= 'trustly' LEFT  JOIN civicrm_contribution_recur r ON r.id = c.contribution_recur_id LEFT JOIN log_civicrm_contribution l ON l.id=c.id AND log_action = 'update' WHERE c.total_amount != original_amount AND original_currency = 'USD' GROUP BY c.id HAVING ld > '2026-02-16'"
    );
    while ($badTrustlyBadBadTrustly->fetch()) {
      Contribution::update(FALSE)
        ->addWhere('id', '=', $badTrustlyBadBadTrustly->id)
        ->setValues([
          'total_amount' => $badTrustlyBadBadTrustly->original_amount,
          'fee_amount' => 0,
          'contribution_settlement.settlement_batch_reference' => '',
          'contribution_settlement.settlement_batch_reversal_reference' => '',
          'contribution_settlement.settled_donation_amount' => '',
          'contribution_settlement.settled_fee_amount' => '',
          'contribution_settlement.settled_fee_reversal_amount' => '',
          'contribution_settlement.settlement_date' => '',
          'contribution_settlement.settlement_currency' => '',
        ])
        ->execute();
    }
    return TRUE;
  }

  /**
   * Importing contributions by id resulted in 1185 contributions having their contact_id
   * changed to 72/anonymous. Reset them to the original contact_id.
   *
   * Bug: T419299
   *
   * @return bool
   */
  public function upgrade_4900(): bool {
    $sql = '
        CREATE TEMPORARY TABLE contact_reset AS
        SELECT lc.contact_id as contact_id, lc.id as id
        FROM log_civicrm_contribution lc
        INNER JOIN (
            SELECT id, log_date
            FROM log_civicrm_contribution
            WHERE log_user_id = 47095239
                AND log_date BETWEEN "2026-03-06 21:24:00" AND "2026-03-06 21:49:00"
        ) AS last_log
        ON lc.id = last_log.id
        WHERE lc.log_date = (
            SELECT MAX(lc2.log_date)
            FROM log_civicrm_contribution lc2
            WHERE lc2.id = lc.id
                AND lc2.log_date < last_log.log_date
        )
    ';
    CRM_Core_DAO::executeQuery($sql);
    $sql = '
        UPDATE civicrm_contribution c
            INNER JOIN contact_reset
            ON c.id = contact_reset.id
        SET c.contact_id = contact_reset.contact_id
        WHERE c.contact_id = 72
    ';
    CRM_Core_DAO::executeQuery($sql);
    CRM_Core_DAO::executeQuery('DROP TEMPORARY TABLE contact_reset');
    return TRUE;
  }

  public function upgrade_4905(): bool {
    CRM_Core_DAO::executeQuery('ALTER TABLE civicrm_batch_data MODIFY exchange_rate_source varchar(32)');
    CRM_Core_DAO::executeQuery('ALTER TABLE log_civicrm_batch_data MODIFY exchange_rate_source varchar(32)');
    CRM_Core_DAO::executeQuery('UPDATE civicrm_custom_field SET data_type = "String" WHERE name = "exchange_rate_source"');
    return TRUE;
  }

  /**
   * Add gl_code field.
   *
   * Bug: T420156
   *
   * @return bool
  */
  public function upgrade_4910(): bool {
    return TRUE;
    CRM_Core_DAO::executeQuery('ALTER table civicrm_value_1_gift_data_7 ADD COLUMN gl_code VARCHAR(32) NULL,
      ADD INDEX index_gl_code(gl_code)');
    CRM_Core_DAO::executeQuery('ALTER table log_civicrm_value_1_gift_data_7 add gl_code VARCHAR(32) NULL');
    return TRUE;
  }

  /**
   * Add utm_source index to contribution tracking.
   * Bug: T420289
   *
   * @return true
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4915(): true {
    if (!CRM_Core_BAO_SchemaHandler::checkIfIndexExists('civicrm_contribution_tracking', 'utm_source')) {
      CRM_Core_DAO::executeQuery('CREATE INDEX utm_source
      ON civicrm_contribution_tracking (utm_source)');
    }
    return TRUE;
  }

  /**
   * Add new tracking columns to wmf_contribution_extra.
   *
   * Bug: T419649
   *
   * @return true
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4920(): true {
    CRM_Core_DAO::executeQuery('
      ALTER TABLE wmf_contribution_extra
      ADD COLUMN backend_processor_reversal_id VARCHAR(255) NULL,
      ADD COLUMN payment_orchestrator_reversal_id VARCHAR(255) NULL,
      ADD COLUMN auth_id VARCHAR(255) NULL,
      ADD COLUMN capture_id VARCHAR(255) NULL,
      ADD INDEX index_backend_processor_reversal_id (backend_processor_reversal_id),
      ADD INDEX index_payment_orchestrator_reversal_id (payment_orchestrator_reversal_id),
      ADD INDEX index_auth_id (auth_id),
      ADD INDEX index_capture_id (capture_id)
    ');
    CRM_Core_DAO::executeQuery('
      ALTER TABLE log_wmf_contribution_extra
      ADD COLUMN backend_processor_reversal_id VARCHAR(255) NULL,
      ADD COLUMN payment_orchestrator_reversal_id VARCHAR(255) NULL,
      ADD COLUMN auth_id VARCHAR(255) NULL,
      ADD COLUMN capture_id VARCHAR(255) NULL;
   ');
    return TRUE;
  }

  /**
   * Add fields to the smashpig pending table.
   * Bug: T420057
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_4925(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_transaction_log', 'backend_processor')) {
      CRM_Core_DAO::executeQuery('
        ALTER TABLE smashpig.pending
          ADD COLUMN backend_processor VARCHAR(255) NULL,
          ADD COLUMN backend_processor_txn_id VARCHAR(255) NULL,
          ADD COLUMN payment_orchestrator_reconciliation_id VARCHAR(255) NULL,
          ADD INDEX index_backend_processor (backend_processor),
          ADD INDEX index_backend_processor_txn_id (backend_processor_txn_id),
          ADD INDEX index_payment_orchestrator_reconciliation_id (payment_orchestrator_reconciliation_id);
      ');
    }
    return TRUE;
  }

  /**
   * Set gift data for all subsequent recurring gifts correctly.
   *
   * Note that I'm updating gl_code if updating other fields but if other
   * fields are correct I'll get it in a different update.
   *
   * We are identifying these by financial type (32) and setting the following:
   *
   * is_major_gift = false
   * channel = Recurring Gift,
   * gl_code = GL43480
   *
   * The expected impacted rows are
   * select c.id, contact_id, receive_date, channel, is_major_gift, count(*) FROM civicrm_contribution c LEFT JOIN civicrm_value_1_gift_data_7 v ON v.entity_id = c.id
   * WHERE financial_type_id = 32 AND   (channel <> 'Recurring Gift' OR channel IS NULL  OR
   * is_major_gift=1) GROUP BY channel, is_major_gift;
   * +----------+------------+---------------------+----------------+---------------+----------+
   * | id       | contact_id | receive_date        | channel        | is_major_gift | count(*) |
   * +----------+------------+---------------------+----------------+---------------+----------+
   * | 90200804 |   39180477 | 2023-07-01 00:30:27 | NULL           |             0 |     4542 |
   * | 95743085 |    5200390 | 2023-10-21 09:03:04 | Recurring Gift |             1 |     2652 |
   * +----------+------------+---------------------+----------------+---------------+----------+
   * 2 rows in set (1 min 53.367 sec)
   *
   * @return bool
   *
   * Bug: T409994
   */
  public function upgrade_4930(): true {
    CRM_Core_DAO::executeQuery('
      UPDATE civicrm_contribution c
        LEFT JOIN civicrm_value_1_gift_data_7 v ON v.entity_id = c.id
      SET v.channel = "Recurring Gift",
          v.gl_code = "GL43480",
          v.is_major_gift = 0
      WHERE financial_type_id = 32 AND
          (channel <> "Recurring Gift" OR channel IS NULL  OR is_major_gift=1)

    ');
    return TRUE;
  }

  /**
   * Set is_major_gift for MGGO appeals to TRUE.
   *
   * SELECT Appeal, c.id, contact_id, receive_date, channel, is_major_gift, count(*) FROM civicrm_contribution c LEFT JOIN civicrm_value_1_gift_data_7 v ON v.entity_id = c.id WHERE Appeal LIKE 'MGGO%' AND is_major_gift = 0 GROUP BY channel, is_major_gift
   * ;
   * +--------+-----------+------------+---------------------+------------------+---------------+----------+
   * | Appeal | id        | contact_id | receive_date        | channel          | is_major_gift | count(*) |
   * +--------+-----------+------------+---------------------+------------------+---------------+----------+
   * | MGGO23 |  95455051 |     470229 | 2023-10-16 12:29:44 | NULL             |             0 |       94 |
   * | MGGO25 | 127152911 |     862070 | 2025-07-23 19:17:33 | Desktop Banner   |             0 |       15 |
   * | MGGO26 | 137570627 |     412044 | 2026-01-01 16:56:04 | Email            |             0 |        1 |
   * | MGGO25 | 134582060 |    9618537 | 2025-12-02 22:28:25 | Mobile Banner    |             0 |       10 |
   * | MGGO24 | 100822702 |   51337370 | 2023-12-18 00:00:00 | Other Offline    |             0 |       30 |
   * | MGGO23 |  93801255 |   38042682 | 2023-09-17 20:40:38 | Other Online     |             0 |       36 |
   * | MGGO24 |  93503886 |    3091200 | 2023-09-13 13:19:33 | Other Portal     |             0 |        2 |
   * | MGGO25 | 135401003 |    3601459 | 2025-12-01 00:00:00 | Planned Giving   |             0 |        2 |
   * | MGGO23 |  96495152 |    1155145 | 2023-11-06 20:59:00 | Portal Banner    |             0 |       24 |
   * | MGGO25 | 136375024 |    3117452 | 2025-12-19 02:03:10 | Sidebar          |             0 |        4 |
   * | MGGO26 | 139109177 |   50662898 | 2026-01-29 00:00:00 | Workplace Giving |             0 |        1 |
   *
   * @return bool
   *
   * Bug: T409994
   */
  public function upgrade_4935(): true {
    CRM_Core_DAO::executeQuery("
    UPDATE civicrm_contribution c
    LEFT JOIN civicrm_value_1_gift_data_7 v
      ON v.entity_id = c.id
    SET
      v.is_major_gift = 1,
      v.channel = CASE
         WHEN v.channel IS NULL THEN 'Other Online'
         ELSE v.channel
         END
    WHERE
      v.Appeal LIKE 'MGGO%' AND v.is_major_gift = 0");
    return TRUE;
  }

  /**
   * Treat all 'civi_mail%' utm_source as major gifts email.
   *
   * SELECT channel,utm_medium, MIN(receive_date), MAX(receive_date), COUNT(*) FROM civicrm_contribution_tracking t
   * LEFT JOIN civicrm_value_1_gift_data_7 v
   * ON v.entity_id = t.contribution_id
   * LEFT JOIN civicrm_contribution c ON t.contribution_id = c.id WHERE utm_source LIKE ( 'civi_mail%')  GROUP BY channel, utm_medium;
   * +--------------+------------+---------------------+---------------------+----------+
   * | channel      | utm_medium | MIN(receive_date)   | MAX(receive_date)   | COUNT(*) |
   * +--------------+------------+---------------------+---------------------+----------+
   * | NULL         | endowment  | NULL                | NULL                |       60 |
   * | NULL         | MGFE       | NULL                | NULL                |       92 |
   * | Email        | endowment  | 2024-11-26 15:51:15 | 2025-01-15 01:45:16 |      463 |
   * | Email        | MGFE       | 2024-11-26 15:49:06 | 2025-01-24 15:10:41 |      359 |
   * | Other Online | endowment  | 2026-03-02 14:25:17 | 2026-03-02 14:25:17 |        1 |
   * | Other Online | MGFE       | 2025-11-02 18:07:38 | 2025-11-02 18:07:38 |        1 |
   *
   * @return bool
   *
   * Bug: T409994
 */
  public function upgrade_4940(): bool {
    // Joseph changed his mind
    return TRUE;
    CRM_Core_DAO::executeQuery("
    UPDATE civicrm_contribution_tracking t
     LEFT JOIN civicrm_contribution c on t.contribution_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 v
      ON v.entity_id = c.id
    SET
      v.is_major_gift = 1,
      v.channel = 'Email',
      v.gl_code = 'GL43485'
      WHERE t.utm_source LIKE 'civi_mail%'");
    return TRUE;
  }

  /**
   * Update our offline gifts to have offline for channel, is_major_gift = TRUE.
   *
   * Bug: T409994
   *
   * @return bool
   */
  public function upgrade_4945(): bool {
    $sql = "UPDATE civicrm_contribution c
    INNER JOIN wmf_contribution_extra x ON x.entity_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 v
    ON v.entity_id = c.id
SET
    v.channel = 'Other Offline',
    v.is_major_gift = 1,
  v.gl_code = 'GL43485'
WHERE
    v.channel IS NULL AND x.gateway IN (
      'benevity'
      , 'check'
      , 'citibank'
      , 'eft daf'
      , 'eft individual'
      , 'eft organization'
      , 'engage'
      , 'engage daf'
      , 'engage dm'
      , 'overflow'
      , 'printed check'
    ) AND c.id BETWEEN %1 AND %2";
    $this->queueSQL($sql, [
      1 => [
        'value' => 0,
        'type' => 'Integer',
        'increment' => 20000,
      ],
      2 => [
        'value' => 20000,
        'type' => 'Integer',
        'increment' => 20000,
      ],
    ],
      [
        // This is the max ID we need to update - once we get here we
        // are done on this query.
        'sql_returns_none' => "SELECT c.id FROM civicrm_contribution c
    INNER JOIN wmf_contribution_extra x ON x.entity_id = c.id
    LEFT JOIN civicrm_value_1_gift_data_7 v
    ON v.entity_id = c.id
WHERE
    v.channel IS NULL AND x.gateway IN (
                                        'benevity'
    , 'check'
    , 'citibank'
    , 'eft daf'
    , 'eft individual'
    , 'eft organization'
    , 'engage'
    , 'engage daf'
    , 'engage dm'
    , 'overflow'
    , 'printed check'
    )
AND c.id = 122844672",
      ], 2);
    return TRUE;
  }

  /**
   * Update the rest of gifts with a contribution tracking to Other Online.
   *
   * Bug: T409994
   *
   * @return bool
   */
  public function upgrade_4950(): bool {
    $sql = "UPDATE
civicrm_contribution c
INNER JOIN civicrm_contribution_tracking ct ON c.id = ct.contribution_id
LEFT JOIN civicrm_value_1_gift_data_7 v
  ON v.entity_id = c.id
SET v.channel = 'Other Online'
    WHERE
v.channel IS NULL AND c.id BETWEEN %1 AND %2";
    $this->queueSQL($sql, [
      1 => [
        'value' => 116000,
        'type' => 'Integer',
        'increment' => 20000,
      ],
      2 => [
        'value' => 136000,
        'type' => 'Integer',
        'increment' => 20000,
      ],
    ],
      [
        // This is the max ID we need to update - once we get here we
        // are done on this query.
        'sql_returns_none' => "SELECT c.id
    FROM
civicrm_contribution c
INNER JOIN civicrm_contribution_tracking ct ON c.id = ct.contribution_id
LEFT JOIN civicrm_value_1_gift_data_7 v
  ON v.entity_id = c.id

    WHERE
v.channel IS NULL AND c.id = 131486342;",
      ], 2);
    return TRUE;
  }

  /**
   * Backfill email location types for existing contacts based on latest donation payment method.
   *
   * This covers Venmo, Google Pay, Apple Pay and Paypal, but not ACH, which is more complex.
   *
   * Bug: T420992
   *
   * @return bool
   */
  public function upgrade_4960(): bool {
    $typesToCheck = ['paypal']; // ['venmo','google','apple','paypal'] originally
    $maxContactId = CRM_Core_DAO::singleValueQuery('SELECT MAX(id) FROM civicrm_contact');
    $chunkSize = 500000;

    foreach ($typesToCheck as $type) {
      $paymentInstrumentIDs = OptionValue::get(FALSE)
        ->addSelect('value')
        ->addWhere('name', 'LIKE', $type . '%')
        ->addWhere('name', '!=', 'Paypal Grants')
        ->addWhere('option_group_id:name', '=', 'payment_instrument')
        ->execute()->column('value');
      $paymentInstrumentIDsList = implode(',', $paymentInstrumentIDs);
      $locationTypeID = LocationType::get(FALSE)
        ->addSelect('id')
        ->addWhere('name', '=', $type)
        ->execute()->first()['id'];

      for ($start = 0; $start <= $maxContactId; $start += $chunkSize) {
        $end = $start + $chunkSize - 1;
        CRM_Core_DAO::executeQuery("
          UPDATE civicrm_email e
            INNER JOIN (
              SELECT contact_id
              FROM (
                SELECT contact_id, payment_instrument_id,
                       ROW_NUMBER() OVER (PARTITION BY contact_id ORDER BY receive_date DESC) AS rn
                FROM civicrm_contribution
                WHERE contact_id BETWEEN %1 AND %2
              ) ranked
              WHERE rn = 1
                AND payment_instrument_id IN ({$paymentInstrumentIDsList})
            ) qualified ON e.contact_id = qualified.contact_id
          SET e.location_type_id = {$locationTypeID}
          WHERE e.is_primary = 1
            AND e.location_type_id = 1 -- Home
        ", [1 => [$start, 'Integer'], 2 => [$end, 'Integer']]);
      }
    }
    return TRUE;
  }

   /**
    * Backfill email location types for existing contacts based on latest donation payment method when it is ach.
    *
    * Finds contacts with primary emails currently set to Home (default),
    * retrieves their latest contribution payment method, and updates the
    * email location type for trusted payment methods ach.
    *
    * Bug: T420992
    *
    * @return bool
    */
   public function upgrade_4965(): bool {
     $scriptPath = __DIR__ . '/../../scripts/T420992/backfill_email_location_types.php';
     require_once $scriptPath;
     $minContact = (int) \CRM_Core_DAO::singleValueQuery("SELECT MIN(contact_id) FROM civicrm_email");
     $maxContact = (int) \CRM_Core_DAO::singleValueQuery("SELECT MAX(contact_id) FROM civicrm_email");
     // get the group id once than repeat in real query here
     $paymentInstrumentGroupId = (int) \CRM_Core_DAO::singleValueQuery(
       "SELECT id FROM civicrm_option_group WHERE name = 'payment_instrument'"
     );
     $locationTypes = implode(', ', LocationType::get(FALSE)
       ->addSelect('id')
       ->addWhere('name', 'IN', ['Home'])
       ->execute()->column('id'));

     $blockSize = 1000000; // Process 1m contacts at a time
     echo "start ach backfill: " . time() . "\n";
     for ($i = $minContact; $i <= $maxContact; $i += $blockSize) {
       $upperBound = $i + $blockSize - 1;

       // Pass the range
       backfillEmailRange($i, $upperBound, $paymentInstrumentGroupId, $locationTypes);

       // small pause to reduce lock pressure
       usleep(200000); // 200ms
     }
     echo "end ach backfill: " .time() . "\n";

     return TRUE;
   }

  /**
   * Backfill email location types for existing contacts based on latest donation payment method.
   *
   * This covers only contacts with a Main or Billing type primary email
   * and Venmo, Google Pay, Apple Pay and Paypal, but not ACH, which is more complex.
   *
   * Bug: T420992
   *
   * @return bool
   */
  public function upgrade_4970(): bool {
    $typesToCheck = ['venmo','google','apple','paypal'];
    $maxContactId = CRM_Core_DAO::singleValueQuery('SELECT MAX(id) FROM civicrm_contact');
    $chunkSize = 1000000;
    $locationTypes = implode(', ', LocationType::get(FALSE)
      ->addSelect('id')
      ->addWhere('name', 'IN', ['Main', 'Billing'])
      ->execute()->column('id'));

    foreach ($typesToCheck as $type) {
      $paymentInstrumentIDs = OptionValue::get(FALSE)
        ->addSelect('value')
        ->addWhere('name', 'LIKE', $type . '%')
        ->addWhere('name', '!=', 'Paypal Grants')
        ->addWhere('option_group_id:name', '=', 'payment_instrument')
        ->execute()->column('value');
      $paymentInstrumentIDsList = implode(',', $paymentInstrumentIDs);
      $locationTypeID = LocationType::get(FALSE)
        ->addSelect('id')
        ->addWhere('name', '=', $type)
        ->execute()->first()['id'];

      for ($start = 0; $start <= $maxContactId; $start += $chunkSize) {
        $end = $start + $chunkSize - 1;
        CRM_Core_DAO::executeQuery("
          UPDATE civicrm_email e
            INNER JOIN (
              SELECT contact_id
              FROM (
                SELECT contact_id, payment_instrument_id,
                       ROW_NUMBER() OVER (PARTITION BY contact_id ORDER BY receive_date DESC) AS rn
                FROM civicrm_contribution
                WHERE contact_id BETWEEN %1 AND %2
              ) ranked
              WHERE rn = 1
                AND payment_instrument_id IN ({$paymentInstrumentIDsList})
            ) qualified ON e.contact_id = qualified.contact_id
          SET e.location_type_id = {$locationTypeID}
          WHERE e.is_primary = 1
            AND e.location_type_id IN ({$locationTypes})
        ", [1 => [$start, 'Integer'], 2 => [$end, 'Integer']]);
      }
    }
    return TRUE;
  }

  /**
   * Backfill email location types for existing contacts based on latest donation payment method when it is ach.
   *
   * Finds contacts with primary emails currently set to Main or Billing,
   * retrieves their latest contribution payment method, and updates the
   * email location type for trusted payment methods ach.
   *
   * Bug: T420992
   *
   * @return bool
   */
  public function upgrade_4975(): bool {
    $scriptPath = __DIR__ . '/../../scripts/T420992/backfill_email_location_types.php';
    require_once $scriptPath;
    $minContact = (int) \CRM_Core_DAO::singleValueQuery("SELECT MIN(contact_id) FROM civicrm_email");
    $maxContact = (int) \CRM_Core_DAO::singleValueQuery("SELECT MAX(contact_id) FROM civicrm_email");
    // get the group id once than repeat in real query here
    $paymentInstrumentGroupId = (int) \CRM_Core_DAO::singleValueQuery(
      "SELECT id FROM civicrm_option_group WHERE name = 'payment_instrument'"
    );
    $locationTypes = implode(', ', LocationType::get(FALSE)
      ->addSelect('id')
      ->addWhere('name', 'IN', ['Main', 'Billing'])
      ->execute()->column('id'));

    $blockSize = 1000000; // Process 1m contacts at a time
    echo "start ach backfill: " . time() . "\n";
    for ($i = $minContact; $i <= $maxContact; $i += $blockSize) {
      $upperBound = $i + $blockSize - 1;

      // Pass the range
      backfillEmailRange($i, $upperBound, $paymentInstrumentGroupId, $locationTypes);

      // small pause to reduce lock pressure
      usleep(200000); // 200ms
    }
    echo "end ach backfill: " .time() . "\n";

    return TRUE;
  }

  /**
   * Restore description_of_stock field values incorrectly deleted.
   *
   * Bug: T426417
   *
   * @return bool
   */
  public function upgrade_4985(): bool {
    CRM_Core_DAO::executeQuery("
      CREATE TEMPORARY TABLE tmp_stock_update AS
      SELECT log.entity_id, log.description_of_stock
      FROM log_civicrm_value_1_stock_information_10 log
      INNER JOIN (
          SELECT entity_id, MAX(log_id) AS max_log_id
          FROM log_civicrm_value_1_stock_information_10
          WHERE description_of_stock IS NOT NULL
          AND description_of_stock <> ''
          GROUP BY entity_id
      ) latest ON latest.entity_id = log.entity_id AND latest.max_log_id = log.log_id
      INNER JOIN civicrm_contribution c ON c.id = log.entity_id");
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_value_1_stock_information_10 stock
      INNER JOIN tmp_stock_update src ON src.entity_id = stock.entity_id
      SET stock.description_of_stock = src.description_of_stock");
    CRM_Core_DAO::executeQuery("DROP TEMPORARY TABLE tmp_stock_update");
    return TRUE;
  }

  /**
   * Find contacts with two emails of the same type and address and merge them with Email::Clean.
   *
   * Bug: T425190
   *
   * @return bool
   */
  public function upgrade_4990(): bool {
    $maxContactID = CRM_Core_DAO::singleValueQuery('SELECT MAX(id) FROM civicrm_contact');
    $chunkSize = 100000;
    for ($minID = 0; $minID <= $maxContactID; $minID += $chunkSize) {
      $contactIDs = array_column(CRM_Core_DAO::executeQuery('
        SELECT c.id FROM civicrm_contact c
        INNER JOIN civicrm_email e1 ON c.id = e1.contact_id
        INNER JOIN civicrm_email e2 ON c.id = e2.contact_id
          AND e2.location_type_id = e1.location_type_id
          AND e2.email = e1.email
          AND e2.id <> e1.id
        WHERE c.is_deleted = 0
          AND c.id BETWEEN %1 AND %2
        GROUP BY c.id',
        [1 => [$minID, 'Integer'], 2 => [$minID + $chunkSize - 1, 'Integer']]
      )->fetchAll(), 'id');
      if (!empty($contactIDs)) {
        Email::clean(FALSE)
          ->setContactIDs($contactIDs)
          ->execute();
      }
    }
    return TRUE;
  }

  /**
   * Find contacts whose most recent donation is endowment
   * and update their last_donation_currency, last_donation_amount and last_donation_usd fields.
   *
   * Triggers were updated on 5/14, so contacts modified before 2026-05-15 09:00:00 definitely covers all.
   *
   * Bug: T426189
   *
   * @return bool
   */
  public function upgrade_4995(): bool {
    $contactIds = Contact::get(FALSE)
      ->addSelect('id')
      ->addWhere('modified_date', '<', '2026-05-15 09:00:00')
      ->addJoin('Contribution AS endowment', 'INNER',
        ['id', '=', 'endowment.contact_id'],
        ['endowment.financial_type_id:name', '=', '"Endowment Gift"'],
        ['endowment.contribution_status_id:name', '=', '"Completed"']
      )
      ->addJoin('Contribution AS non_endowment', 'EXCLUDE',
        ['id', '=', 'non_endowment.contact_id'],
        ['non_endowment.financial_type_id:name', 'IN', ['Cash', 'Chargeback Reversal', 'Donation', 'Recurring Gift', 'Recurring Gift - Cash', 'Refund Reversal', 'Reversal Reversal', 'Stock']],
        ['non_endowment.contribution_status_id:name', '=', '"Completed"'],
        ['non_endowment.receive_date', '>', 'endowment.receive_date']
      )
      ->addGroupBy('id')
      ->execute()
      ->column('id');
    foreach (array_chunk($contactIds, 10000) as $chunk) {
      WMFDonor::update(FALSE)
        ->addValue('last_donation_currency', TRUE)
        ->addValue('last_donation_amount', TRUE)
        ->addValue('last_donation_usd', TRUE)
        ->addWhere('id', 'IN', $chunk)
        ->execute();
    }
    return TRUE;
  }

  /**
   * Delete contents of thank you emails (annual and one time) where sent more than 3 months ago
   *
   * This is just an intermediate step, in the future we will store only a few details for each receipt.
   *
   * Bug: T421558
   *
   * @return bool
   */
  public function upgrade_5000(): bool {
    $activityTypes = OptionValue::get(FALSE)
      ->addSelect('value')
      ->addWhere('option_group_id:name', '=', 'activity_type')
      ->addWhere('name', 'IN', ['Thank you email', 'wmf_eoy_receipt_sent'])
      ->execute()->column('value');
    $activityTypeIDsList = implode(',', $activityTypes);
    $maxId = CRM_Core_DAO::singleValueQuery("
      SELECT MAX(id) FROM civicrm_activity
      WHERE activity_date_time < DATE_SUB(NOW(), INTERVAL 3 MONTH)");
    $minId = CRM_Core_DAO::singleValueQuery("
      SELECT MIN(id) FROM civicrm_activity
      WHERE activity_type_id IN ({$activityTypeIDsList})");
    for ($min = $minId; $min <= $maxId; $min += 100000) {
      CRM_Core_DAO::executeQuery("
        UPDATE civicrm_activity
        SET details = NULL
        WHERE id BETWEEN {$min} AND " . ($min + 99999) . "
        AND activity_type_id IN ({$activityTypeIDsList})
        AND activity_date_time < DATE_SUB(NOW(), INTERVAL 3 MONTH)");
    }
    return TRUE;
  }

  /**
   * Link the Prospect Stage custom field to its option group on dev installs.
   *
   * The Stage field was previously in CustomGroups without the linked option group..
   * This will link the option group from the new mgd to the existing custom field.
   * Does nothing on prod, because the option group is already linked.
   *
   *  Bug: T386961
   *
   * @return bool
   */
  public function upgrade_5005(): bool {
    \CRM_Core_ManagedEntities::singleton(TRUE)->reconcile();
    $optionGroupID = OptionGroup::get(FALSE)
      ->addSelect('id')
      ->addWhere('name', '=', 'stage_20080616181942')
      ->execute()->first()['id'] ?? NULL;
    if ($optionGroupID) {
      CustomField::update(FALSE)
        ->addWhere('name', '=', 'Stage')
        ->addWhere('custom_group_id.name', '=', 'Prospect')
        ->setValues(['option_group_id' => $optionGroupID])
        ->execute();
    }
    return TRUE;
  }

  /**
   * Backfill Prospect MG Stage Change activities for contacts with a current stage.
   *
   *  Bug: T386961
   *
   * @return bool
   */
  public function upgrade_5010(): bool {
    // These contact ids are in the logs as the log_user_id but are now deleted/merged.
    $deletedStaffContactIds = [
      34488457 => 34448858,
      21041858 => 64711375,
      46364655 => 64711375,
      28019671 => 11863262,
    ];
    $optionValues = OptionValue::get(FALSE)
      ->addSelect('value', 'label')
      ->addWhere('option_group_id:name', '=', 'stage_20080616181942')
      ->execute()->indexBy('value');
    $contactIDs = Contact::get(FALSE)
      ->addSelect('id')
      ->addWhere('Prospect.Stage', 'IS NOT EMPTY')
      ->addJoin(
        'Activity AS Contact_ActivityContact_Activity_01',
        'EXCLUDE',
        'ActivityContact',
        ['id', '=', 'Contact_ActivityContact_Activity_01.contact_id'],
        ['Contact_ActivityContact_Activity_01.record_type_id:name', '=', '"Activity Targets"'],
        ['Contact_ActivityContact_Activity_01.activity_type_id:name', '=', '"MG Stage Change"']
      )
      ->execute()->column('id');
    foreach ($contactIDs as $contactID) {
      $dao = CRM_Core_DAO::executeQuery("
        SELECT stage, log_date, log_user_id FROM log_civicrm_value_1_prospect_5
        WHERE entity_id = {$contactID}
        ORDER BY log_date ASC");
      $previousStage = NULL;
      while ($dao->fetch()) {
        $newStage = $dao->stage ?: NULL;
        // Some older values are stored as 'declined' which must have been changed, but no current values.
        $newStage = ($newStage === 'declined') ? 'Disqualified' : $newStage;
        if ($newStage !== $previousStage) {
          $previousLabel = $optionValues[$previousStage]['label'] ?? 'None';
          $newLabel = $optionValues[$newStage]['label'] ?? 'None';
          $sourceContactID = $deletedStaffContactIds[$dao->log_user_id] ?? $dao->log_user_id ?? $contactID;
          Activity::create(FALSE)
            ->addValue('target_contact_id', $contactID)
            ->addValue('source_contact_id', $sourceContactID)
            ->addValue('activity_type_id:name', 'MG Stage Change')
            ->addValue('activity_date_time', $dao->log_date)
            ->addValue('MG_Stage.Changed_to', $newStage)
            ->addValue('subject', 'From ' . $previousLabel . ' to ' . $newLabel)
            ->execute();
          $previousStage = $newStage;
        }
      }
    }
    return TRUE;
  }

  /**
   * Backfill missing state on US addresses that have a postal_code.
   *
   * Bug: T397493
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5020(): bool {
    $usCountryID = Country::get(FALSE)
      ->addSelect('id')
      ->addWhere('iso_code', '=', 'US')
      ->execute()
      ->first()['id'];

    $addresses = Address::get(FALSE)
      ->addSelect('id', 'postal_code', 'city')
      ->addWhere('country_id', '=', $usCountryID)
      ->addWhere('postal_code', 'IS NOT EMPTY')
      ->addWhere('state_province_id', 'IS EMPTY')
      ->execute();

    foreach ($addresses as $address) {
      Address::update(FALSE)
        ->addWhere('id', '=', $address['id'])
        ->addValue('country_id', $usCountryID)
        ->execute();
    }
    return TRUE;
  }

  /**
   * Create or update PaymentAttempt table from entityType.
   */
  public function upgrade_5025() {
    E::schema()->createEntityTable('schema/PaymentAttempt.entityType.php');
    E::schema()->createEntityTable('schema/PaymentAttemptLabel.entityType.php');
    return TRUE;
  }

  /**
   * Add the 'Reason for MG Stage change' custom field on existing installs.
   *
   * Bug: T386961
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5030(): bool {
    $stage = CustomField::get(FALSE)
      ->addSelect('weight', 'custom_group_id')
      ->addWhere('name', '=', 'Stage')
      ->addWhere('custom_group_id.name', '=', 'Prospect')
      ->execute()->first();
    $exists = (bool) CustomField::get(FALSE)
      ->addWhere('name', '=', 'Stage_Change_Reason')
      ->addWhere('custom_group_id.name', '=', 'Prospect')
      ->execute()->first();
    if ($exists || !$stage) {
      return TRUE;
    }
    CustomField::create(FALSE)
      ->setValues([
        'custom_group_id' => $stage['custom_group_id'],
        'name' => 'Stage_Change_Reason',
        'label' => 'Reason for MG Stage change',
        'data_type' => 'Memo',
        'html_type' => 'TextArea',
        'is_searchable' => FALSE,
        'note_columns' => 60,
        'note_rows' => 2,
        'weight' => $stage['weight'] + 1,
      ])
      ->execute();
    return TRUE;
  }

  /**
   * Change past recurrings with status Completed to Cancelled or Cancelled to Failed based on cancel reason.
   *
   * Also backfill the previous cancel reason for EOT cancels from Paypal where we overwrote
   * the actual cancel reason with the generic EOT one.
   * Update the cancel_date to the log date and set end_date to NULL.
   * There are a small number of these that have a gap of more than 2 months between the
   * original cancel and the log date, but only 52 and checking a few shows they were
   * actually cancelled at the earlier date, so update is correct.
   *
   * Bug: T429806
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5035(): bool {
    CRM_Core_DAO::executeQuery("
        CREATE TEMPORARY TABLE tmp_recur_cancel_reason AS
        SELECT id, cancel_reason, log_date
        FROM (
          SELECT
            l.id,
            l.cancel_reason,
            l.log_date,
            ROW_NUMBER() OVER (PARTITION BY l.id ORDER BY l.log_date DESC) AS rn
           FROM log_civicrm_contribution_recur l
           INNER JOIN civicrm_contribution_recur cr ON cr.id = l.id
           WHERE l.cancel_reason IS NOT NULL
             AND l.cancel_reason != ''
             AND l.cancel_reason != '(auto) Expiration notification'
             AND cr.contribution_status_id IN (1, 3)
             AND cr.cancel_reason = '(auto) Expiration notification'
        ) ranked
        WHERE rn = 1
      ");

    CRM_Core_DAO::executeQuery("
        UPDATE civicrm_contribution_recur cr
        INNER JOIN tmp_recur_cancel_reason chosen
        ON chosen.id = cr.id
        SET cr.cancel_reason = chosen.cancel_reason,
        cr.contribution_status_id = 3,
        cr.cancel_date = chosen.log_date,
        cr.end_date = NULL
      ");

    CRM_Core_DAO::executeQuery('DROP TEMPORARY TABLE IF EXISTS tmp_recur_cancel_reason');

    $reasons = [
      [
        'from' => 1, // Completed
        'to' => 3, // Cancelled
        'reasons' => [
          ['=', '(auto) backfilled automated cancel'],
          ['=', '(auto) backfilled automated Expiration notification'],
          ['=', '(auto) Expiration notification'],
        ],
      ],
      [
        'from' => 3, // Cancelled
        'to' => 4, // Failed
        'reasons' => [
          ['=', '(auto) maximum failures reached'],
          ['=', '(auto) un-retryable card decline reason code'],
          ['=', 'Automatically cancelled for inactivity'],
          ['LIKE', 'Failed: %'],
          ['LIKE', 'Payment cannot be rescued: %'],
        ],
      ],
    ];

    foreach ($reasons as $reason) {
      foreach ($reason['reasons'] as [$operator, $cancelReason]) {
        CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution_recur
          SET contribution_status_id = ' . $reason['to'] . '
          WHERE contribution_status_id = ' . $reason['from'] . '
            AND cancel_reason ' . $operator . ' "' . $cancelReason . '"');
      }
    }
    return TRUE;
  }

  /**
   * Create the wmf_donor_history table.
   */
  public function upgrade_5040(): bool {
    E::schema()->createEntityTable('schema/WMFDonorHistory.entityType.php');
    return TRUE;
  }

  /**
   * Update wmf_donor data for all contacts.
   */
  public function upgrade_5045(): bool {
    $this->doAnnualWMFDonorRollover();
    return TRUE;
  }

  /**
   * Backfill wmf_donor.last_recurring_amount_change and _date.
   *
   * Within each contribution_recur, detect an amount change as a log row whose
   * amount differs from the immediately preceding log row for that same recur.
   * Per contact, keep the most recent such change and store its delta and date.
   * Join to the current recur so we assign to the current owner of the recur
   * in case of past merges.
   * Only fill rows where the values are not already set.
   * The earliest real changes are 2024-03, so not looking back further than 2023-09
   * is enough to ensure we have a pre-change row to compare to as
   * there were no annual donations at the time.
   *
   * Bug: T430877
   */
  public function upgrade_5050(): bool {
    // Don't lock the recur or log recur table on read
    CRM_Core_DAO::executeQuery("SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED");
    try {
      CRM_Core_DAO::executeQuery("
        CREATE TEMPORARY TABLE tmp_recur_amount_change (PRIMARY KEY (contact_id)) AS
        SELECT contact_id, change_amount, change_date
        FROM (
          SELECT
            cr.contact_id,
            history.amount - history.prev_amount AS change_amount,
            history.log_date AS change_date,
            ROW_NUMBER() OVER (PARTITION BY cr.contact_id ORDER BY history.log_date DESC) AS rn
          FROM (
            SELECT
              id,
              amount,
              frequency_unit,
              log_date,
              LAG(amount) OVER w AS prev_amount,
              LAG(frequency_unit) OVER w AS prev_frequency_unit
            FROM log_civicrm_contribution_recur
            WHERE log_date >= '2023-09-01'
            WINDOW w AS (PARTITION BY id ORDER BY log_date)
          ) history
          INNER JOIN civicrm_contribution_recur cr ON cr.id = history.id
          INNER JOIN civicrm_contact c ON c.id = cr.contact_id AND c.is_deleted = 0
          WHERE history.prev_amount IS NOT NULL
            AND history.amount <> history.prev_amount
            AND history.frequency_unit = history.prev_frequency_unit
        ) ranked
        WHERE rn = 1
      ");
      CRM_Core_DAO::executeQuery('
        UPDATE wmf_donor d
        INNER JOIN tmp_recur_amount_change t ON t.contact_id = d.entity_id
        SET d.last_recurring_amount_change = t.change_amount,
            d.last_recurring_amount_change_date = DATE(t.change_date)
        WHERE d.last_recurring_amount_change IS NULL
          AND d.last_recurring_amount_change_date IS NULL
      ');
      CRM_Core_DAO::executeQuery('DROP TEMPORARY TABLE tmp_recur_amount_change');
    }
    finally {
      CRM_Core_DAO::executeQuery('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    return TRUE;
  }

  /**
   * Add donor_status_recur_overall to the wmf_donor_history table.
   */
  public function upgrade_5055(): bool {
    $fields = (require E::path('schema/WMFDonorHistory.entityType.php'))['getFields']();
    E::schema()->alterSchemaField('WMFDonorHistory', 'donor_status_recur_overall', $fields['donor_status_recur_overall'], "AFTER `donor_status_recur_year`");
    return TRUE;
  }

  /**
   * Fix dlocal / gravy payments mistakenly coded as 'Cash'
   */
  public function upgrade_5060(): bool {
    Contribution::update(FALSE)
      ->addValue('payment_instrument_id:name', 'Bank Transfer: Pix')
      ->addWhere('contribution_extra.backend_processor', '=', 'dlocal')
      ->addWhere('payment_instrument_id:name', '=', 'Cash')
      ->addWhere('receive_date', '>', '2025-01-01')
      ->execute();
    return TRUE;
  }

  /**
   * Backfill source_record_id on 'Contact Merged' activities.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5065(): bool {
    $mergeActivityTypeID = OptionValue::get(FALSE)
      ->addSelect('value')
      ->addWhere('option_group_id:name', '=', 'activity_type')
      ->addWhere('name', '=', 'Contact Merged')
      ->execute()->first()['value'];

    $sql = "
      UPDATE civicrm_activity a
      SET a.source_record_id = CAST(REGEXP_SUBSTR(a.subject, '[0-9]+') AS UNSIGNED)
      WHERE a.activity_type_id = {$mergeActivityTypeID}
        AND a.source_record_id IS NULL
      LIMIT 50000";
    $this->queueSQL($sql);
    return TRUE;
  }

  /**
   * Update date_of_largest_donation for donors whose largest is endowment.
   *
   * This needs to be done because this formerly depended on largest_donation,
   * which was foundation only, but now will depend on all_funds_largest_donation.
   *
   * Bug: T418885
   *
   * @return bool
   */
  public function upgrade_5070(): bool {
    $contactIds = Contact::get(FALSE)
      ->addSelect('id')
      ->addJoin('Contribution AS endowment', 'INNER',
        ['id', '=', 'endowment.contact_id'],
        ['endowment.financial_type_id:name', '=', '"Endowment Gift"']
      )
      ->addJoin('Contribution AS non_endowment', 'EXCLUDE',
        ['id', '=', 'non_endowment.contact_id'],
        ['non_endowment.financial_type_id:name', '!=', '"Endowment Gift"'],
        ['non_endowment.total_amount', '>', 'endowment.total_amount']
      )
      ->addGroupBy('id')
      ->execute()
      ->column('id');
    foreach (array_chunk($contactIds, 10000) as $chunk) {
      WMFDonor::update(FALSE)
        ->addValue('date_of_largest_donation', TRUE)
        ->addWhere('id', 'IN', $chunk)
        ->execute();
    }
    return TRUE;
  }

  /**
   * Fix option values whose name has diverged from its label.
   *
   * Stricter import validation has resulted in errors because
   * it matches both the label Mr. and the name Mr. (different option)
   *
   * Bug: T434727
   *
   * @return bool
   */
  public function upgrade_5085(): bool {
    CRM_Core_DAO::executeQuery('
      UPDATE civicrm_option_value
      SET name = label
      WHERE option_group_id IN (6, 7)
        AND name <> label');
    return TRUE;
  }

  /**
   * Create GatewayAccount table from entityType.
   */
  public function upgrade_5095(): bool {
    E::schema()->createEntityTable('schema/GatewayAccount.entityType.php');
    return TRUE;
  }

  /**
   * Save app_install_id to its own contribution_tracking field
   *
   *
   * Bug: T433883
   *
   * @return bool
   */
  public function upgrade_5105(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_contribution_tracking', 'app_install_id', FALSE)) {
      $fields = (require E::path('schema/ContributionTracking.entityType.php'))['getFields']();
      E::schema()->alterSchemaField('ContributionTracking', 'app_install_id', $fields['app_install_id']);
    }
    return TRUE;
  }

  /**
   * Backfill Consent_source on existing SMS consent activities.
   *
   * All current ones are from Acoustic except a small number that look to be testing.
   *
   * Bug: T423967
   *
   * @return bool
   */
  public function upgrade_5110(): bool {
    Activity::update(FALSE)
      ->addWhere('activity_type_id:name', 'IN', ['sms_consent_given', 'sms_consent_revoked'])
      ->addWhere('details', 'REGEXP', 'Acoustic')
      ->addValue('SMS_consent.Consent_source:name', 'Acoustic')
      ->execute();
    return TRUE;
  }

  /**
   * Backfill batch_data.settlement_gateway_account_id from the existing
   * batch_data.settlement_gateway name, for batches that predate the new
   * field. Civi\WMFHook\Data::batchPre() keeps the two in sync going
   * forward, but that only fires on save - this is a one-off catch-up for
   * existing rows.
   */
  public function upgrade_5115(): bool {
    CRM_Core_DAO::executeQuery('
      UPDATE civicrm_batch_data bd
      INNER JOIN civicrm_gateway_account ga ON ga.name = bd.settlement_gateway
      SET bd.settlement_gateway_account_id = ga.id
      WHERE bd.settlement_gateway IS NOT NULL
      AND bd.settlement_gateway_account_id IS NULL
    ');
    return True;
  }

  /*
   * Backfill OS, browser, and versions on payment_attempt table
   *
   * Bug: T423967
   *
   * @return bool
   */
  public function upgrade_5120(): bool {
    $sql = "
      UPDATE civicrm_payment_attempt a
      JOIN civicrm_contribution_tracking t on a.contribution_tracking_id = t.id
      SET a.browser = t.browser,
          a.browser_version = t.browser_version,
          a.os = t.os,
          a.os_version = t.os_version
      WHERE (a.browser IS NULL AND t.browser IS NOT NULL)
        OR (a.os IS NULL AND t.os IS NOT NULL)
        OR (a.browser_version IS NULL AND t.browser_version IS NOT NULL)
        OR (a.os_version IS NULL AND t.os_version IS NOT NULL)
      LIMIT 50000";
    $this->queueSQL($sql);
    return TRUE;
  }

  /**
   * Add GatewayAccount.gateway - the trxn_id prefix used by the audit
   * process for this account. Usually the same as name, but for accounts
   * like stripemg the underlying transactions are still audited (and
   * trxn_id-prefixed) as 'stripe'.
   *
   * Bug: T432813
   *
   * @return bool
   */
  public function upgrade_5125(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_gateway_account', 'gateway', FALSE)) {
      $fields = (require E::path('schema/GatewayAccount.entityType.php'))['getFields']();
      E::schema()->alterSchemaField('GatewayAccount', 'gateway', $fields['gateway']);
    }
    CRM_Core_DAO::executeQuery('UPDATE civicrm_gateway_account SET gateway = name WHERE gateway IS NULL OR gateway = \'\'');
    CRM_Core_DAO::executeQuery('UPDATE civicrm_gateway_account SET gateway = \'stripe\' WHERE name = \'stripemg\'');
    return TRUE;
  }

  /**
   * Fix custom group style casing so Adjustment & Gift_Data show on the
   * Contribution view/edit screen on existing dev installs.
   *
   * @return bool
   */
  public function upgrade_5130(): bool {
    CustomGroup::update(FALSE)
      ->addWhere('name', 'IN', ['Adjustment', 'Gift_Data'])
      ->addWhere('style', '=', 'inline')
      ->addValue('style', 'Inline')
      ->execute();
    return TRUE;
  }

  /**
   * Oops, we meant to exclude this table from logging but typo-ed the name
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_5135(): bool {
    CRM_Core_BAO_SchemaHandler::dropTable('log_civicrm_payment_attempt');
    return TRUE;
  }

  /**
   * Create or update PaymentAttemptModelScore table from entityType.
   */
  public function upgrade_5140() {
    $filePath = __DIR__ . '/../../schema/PaymentAttemptModelScore.entityType.php';
    $entityDefn = include $filePath;
    $sql = Civi::schemaHelper()->arrayToSql($entityDefn);
    CRM_Core_DAO::executeQuery($sql);
    $this->queueSQL(
      "INSERT INTO civicrm_payment_attempt_model_score (order_id, score, model_role, model_version)
      SELECT a.order_id, MAX(pfb.risk_score) / 10, 'production', '0.2'
      FROM civicrm_payment_attempt a
      INNER JOIN payments_fraud pf ON pf.order_id = a.order_id
      INNER JOIN payments_fraud_breakdown pfb ON pfb.payments_fraud_id = pf.id
        AND pfb.filter_name = 'ml_service'
      LEFT JOIN civicrm_payment_attempt_model_score ms ON ms.order_id = a.order_id
        AND ms.model_version = '0.2'
      WHERE ms.id IS NULL
      GROUP BY a.order_id
      LIMIT 50000"
    );
    return TRUE;
  }

  /**
   * Add JA4 fields for civicrm_payment_attempt
   *
   * @return bool
   */
  public function upgrade_5145(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_payment_attempt', 'ja4', FALSE)) {
      $fields = (require E::path('schema/PaymentAttempt.entityType.php'))['getFields']();
      E::schema()->alterSchemaField('PaymentAttempt', 'ja4', $fields['ja4']);
      E::schema()->alterSchemaField('PaymentAttempt', 'ja4h', $fields['ja4h']);
    }
    return TRUE;
  }

  /**
   * Add browser, os, and version fields for civicrm_payment_attempt (omitted in previous patch)
   *
   * @return bool
   */
  public function upgrade_5150(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_payment_attempt', 'os', FALSE)) {
      $fields = (require E::path('schema/PaymentAttempt.entityType.php'))['getFields']();
      E::schema()->alterSchemaField('PaymentAttempt', 'browser', $fields['browser']);
      E::schema()->alterSchemaField('PaymentAttempt', 'browser_version', $fields['browser_version']);
      E::schema()->alterSchemaField('PaymentAttempt', 'os', $fields['os']);
      E::schema()->alterSchemaField('PaymentAttempt', 'os_version', $fields['os_version']);
    }
    return TRUE;
  }

  /**
   * Add repeat counts for JA4 headers (using executeQuery to only alter table once)
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_5155(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_payment_attempt', 'ja4_repeat', FALSE)) {
      CRM_Core_DAO::executeQuery("
        ALTER TABLE civicrm_payment_attempt
        ADD COLUMN ja4_repeat int(7) unsigned default 0,
        ADD COLUMN ja4_repeat_fraud int(7) unsigned default 0,
        ADD COLUMN ja4_repeat_decline int(7) unsigned default 0,
        ADD COLUMN ja4_repeat_blocked int(7) unsigned default 0,
        ADD COLUMN ja4h_repeat int(7) unsigned default 0,
        ADD COLUMN ja4h_repeat_fraud int(7) unsigned default 0,
        ADD COLUMN ja4h_repeat_decline int(7) unsigned default 0,
        ADD COLUMN ja4h_repeat_blocked int(7) unsigned default 0;
      ");
    }
    return TRUE;
  }

  /**
   * Another table that doesn't need to be logged
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_5160(): bool {
    CRM_Core_BAO_SchemaHandler::dropTable('log_civicrm_payment_attempt_model_score');
    return TRUE;
  }

  /**
   * Fix Major Gifts Engagement activity type name (was missing spaces)
   * and option group for Gift_Data.Appeal.
   *
   * Already fixed or not an issue on prod, but this will fix dev environments.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5165(): bool {
    OptionValue::update(FALSE)
      ->addWhere('option_group_id:name', '=', 'activity_type')
      ->addWhere('name', '=', 'MajorGiftsEngagement')
      ->addWhere('value', '=', 94)
      ->addValue('name', 'Major Gifts Engagement')
      ->execute();
    CustomField::update(FALSE)
      ->addValue('option_group_id.name', 'appeal_20080709183729')
      ->addWhere('name', '=', 'Appeal')
      ->addWhere('custom_group_id:name', '=', 'Gift_Data')
      ->execute();
    OptionGroup::delete(FALSE)
      ->addWhere('name', '=', 'Gift_Data_Direct_Mail_Appeal')
      ->execute();
    return TRUE;
  }

  /**
   * Add column for storing a JSON blob of features that a specific ML model calculated for a payment attempt
   *
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_5170(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_payment_attempt_model_score', 'features', FALSE)) {
      $fields = (require E::path('schema/PaymentAttemptModelScore.entityType.php'))['getFields']();
      E::schema()->alterSchemaField('PaymentAttemptModelScore', 'features', $fields['features']);
    }
    return TRUE;
  }

  /**
   * Add missing Gift_Data.Package option values for Direct Mail package codes.
   *
   * Activity.direct_mail_data.direct_mail_package is currently free text, but
   * should be an option value. This adds the missing ones as option values in
   * preparation for switching the field.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5175(): bool {
    $packageOptionGroupID = OptionGroup::get(FALSE)
      ->addWhere('name', '=', 'Gift_Data_Package')
      ->execute()->single()['id'];

    $missingPackages = CRM_Core_DAO::executeQuery("
      SELECT DISTINCT dm.direct_mail_package AS package_value
      FROM civicrm_value_direct_mail_data dm
      LEFT JOIN civicrm_option_value ov
        ON ov.value = dm.direct_mail_package AND ov.option_group_id = $packageOptionGroupID
      WHERE dm.direct_mail_package IS NOT NULL
        AND dm.direct_mail_package != ''
        AND ov.id IS NULL
    ");
    while ($missingPackages->fetch()) {
      OptionValue::create(FALSE)
        ->addValue('option_group_id', $packageOptionGroupID)
        ->addValue('name', $missingPackages->package_value)
        ->addValue('label', $missingPackages->package_value)
        ->addValue('value', $missingPackages->package_value)
        ->execute();
    }
    return TRUE;
  }

  /**
   * Restrict Activity.direct_mail_data.direct_mail_appeal/direct_mail_package
   * to the same option groups as Gift_Data.Appeal/Package.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5180(): bool {
    CustomField::update(FALSE)
      ->addValue('html_type', 'Select')
      ->addValue('option_group_id.name', 'appeal_20080709183729')
      ->addWhere('name', '=', 'direct_mail_appeal')
      ->addWhere('custom_group_id:name', '=', 'direct_mail_data')
      ->execute();
    CustomField::update(FALSE)
      ->addValue('html_type', 'Select')
      ->addValue('option_group_id.name', 'Gift_Data_Package')
      ->addWhere('name', '=', 'direct_mail_package')
      ->addWhere('custom_group_id:name', '=', 'direct_mail_data')
      ->execute();
    return TRUE;
  }

  /**
   * Re-do the direct_mail_appeal field type change as it was
   * rolled back due to side effects
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5181(): bool {
    CustomField::update(FALSE)
      ->addValue('html_type', 'Select')
      ->addValue('option_group_id.name', 'appeal_20080709183729')
      ->addWhere('name', '=', 'direct_mail_appeal')
      ->addWhere('custom_group_id:name', '=', 'direct_mail_data')
      ->execute();
    return TRUE;
  }

  /**
   * Add fields to make PaymentAttempt entity more useful for calculating auth rates
   *
   * @return bool
   */
  public function upgrade_5185(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_payment_attempt', 'auth_success', FALSE)) {
      CRM_Core_DAO::executeQuery('
        ALTER TABLE civicrm_payment_attempt
        ADD COLUMN auth_success tinyint default 0,
        ADD COLUMN backend_processor varchar(32) CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci,
        ADD COLUMN error_category varchar(32) CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci,
        ADD COLUMN raw_error_message varchar(64) CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci;
      ');
    }
    return TRUE;
  }

  /**
   * Convert 'Manages Donor Advised Fund' relationships from an Individual
   * to 'Owns the Donor Advised Fund', swapping A and B because these are
   * ordered in the opposite way.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5190(): bool {
    $managesTypeID = RelationshipType::get(FALSE)
      ->addWhere('label_a_b', '=', 'Manages Donor Advised Fund')
      ->execute()->single()['id'];
    $ownsTypeID = RelationshipType::get(FALSE)
      ->addWhere('label_a_b', '=', 'Is the Donor Advised Fund of')
      ->execute()->single()['id'];
    $relationships = Relationship::get(FALSE)
      ->addSelect('id', 'contact_id_a', 'contact_id_b')
      ->addWhere('relationship_type_id', '=', $managesTypeID)
      ->addWhere('contact_id_a.contact_type', '=', 'Individual')
      ->execute();
    foreach ($relationships as $relationship) {
      Relationship::update(FALSE)
        ->addWhere('id', '=', $relationship['id'])
        ->addValue('relationship_type_id', $ownsTypeID)
        ->addValue('contact_id_a', $relationship['contact_id_b'])
        ->addValue('contact_id_b', $relationship['contact_id_a'])
        ->execute();
    }
    return TRUE;
  }

  /**
   * Backfill the new 'foundation'-named batch_data journal fields from the
   * old 'main'-named ones, now that GenerateBatch writes to the former.
   *
   * The old fields are left populated for now - removing them is a
   * follow-up once nothing is relying on them.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5195(): bool {
    civicrm_api4('WMFConfig', 'SyncCustomFields');
    CRM_Core_DAO::executeQuery('
      UPDATE civicrm_batch_data
      SET remote_url_foundation = remote_url_main,
        remote_identifier_foundation = remote_identifier_main,
        remote_url_to_foundation = remote_url_to_main,
        remote_identifier_to_foundation = remote_identifier_to_main,
        amount_journaled_to_foundation = amount_journaled_to_main
      WHERE remote_url_foundation IS NULL
    ');
    return TRUE;
  }

  /**
   * Change Gift_Data.Donor_Specified from CheckBox to Radio and remove the
   * unused Unrestricted Fund option.
   *
   * No contributions have both options selected on prod.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5200(): bool {
    CustomField::update(FALSE)
      ->addValue('html_type', 'Radio')
      ->addValue('serialize', 0)
      ->addWhere('custom_group_id:name', '=', 'Gift_Data')
      ->addWhere('name', '=', 'Donor_Specified')
      ->execute();
    OptionValue::delete(FALSE)
      ->addWhere('option_group_id:name', '=', 'Gift_Data_Donor_Specified')
      ->addWhere('value', '=', '2')
      ->execute();
    return TRUE;
  }

  /**
   * Rename the generated Gift_Data.Campaign (Gift Type) option group on dev
   * to match prod.
   *
   * Won't do anything on prod as there is no OptionGroup with that name.
   * If managed entities were reconciled first, the campaign_20080709183311
   * group now exists, so point the field at it and delete the generated one
   * instead.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5205(): bool {
    $groupNames = OptionGroup::get(FALSE)
      ->addWhere('name', 'IN', ['Gift_Data_Gift_Type', 'campaign_20080709183311'])
      ->execute()->column('name');
    if (!in_array('Gift_Data_Gift_Type', $groupNames, TRUE)) {
      return TRUE;
    }
    if (in_array('campaign_20080709183311', $groupNames, TRUE)) {
      CustomField::update(FALSE)
        ->addValue('option_group_id.name', 'campaign_20080709183311')
        ->addWhere('custom_group_id:name', '=', 'Gift_Data')
        ->addWhere('name', '=', 'Campaign')
        ->execute();
      OptionGroup::delete(FALSE)
        ->addWhere('name', '=', 'Gift_Data_Gift_Type')
        ->execute();
    }
    else {
      OptionGroup::update(FALSE)
        ->addValue('name', 'campaign_20080709183311')
        ->addWhere('name', '=', 'Gift_Data_Gift_Type')
        ->execute();
    }
    return TRUE;
  }

  /**
   * Increase the length of Batch.name - 64 characters is tight for an
   * import batch's programmatic name, especially when it's auto-generated
   * from a file name or label.
   *
   * Ported ahead of core 6.21: https://github.com/civicrm/civicrm-core/pull/37770
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5210(): bool {
    E::schema()->alterSchemaField('Batch', 'name', [
      'title' => ts('Batch Name'),
      'sql_type' => 'varchar(255)',
      'input_type' => 'Text',
      'description' => ts('Variable name/programmatic handle for this batch.'),
      'add' => '3.3',
    ]);
    return TRUE;
  }

  /**
   * Add the FinancialDataAdjustment custom group - see the GL Code &
   * Financial Type Correction Plan.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5215(): bool {
    civicrm_api4('WMFConfig', 'SyncCustomFields');
    return TRUE;
  }

  /**
   * Add ad click tracking fields to contribution_tracking.
   *
   * @return bool
   */
  public function upgrade_5220(): bool {
    $fields = (require E::path('schema/ContributionTracking.entityType.php'))['getFields']();
    foreach (['ad_param_id', 'ad_click_identifier'] as $field) {
      if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_contribution_tracking', $field, FALSE)) {
        E::schema()->alterSchemaField('ContributionTracking', $field, $fields[$field]);
      }
    }
    return TRUE;
  }

  /**
   * Re-push active snoozes so Acoustic's snooze_end_date is stored as mm/dd/yyyy.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5225(): bool {
    $queue = \Civi::queue('omni-snooze', [
      'type' => 'Sql',
      'runner' => 'task',
      'retry_limit' => 3,
      'retry_interval' => 60,
      'error' => 'abort',
    ]);
    $snoozedEmails = Email::get(FALSE)
      ->addSelect('email', 'email_settings.snooze_date')
      ->addWhere('email_settings.snooze_date', '>', 'now')
      ->addWhere('is_primary', '=', TRUE)
      ->addChain('emailable', WMFContact::bulkEmailable(FALSE)->setEmail('$email')->setCheckSnooze(FALSE))
      ->execute();
    foreach ($snoozedEmails as $snoozedEmail) {
      if (!$snoozedEmail['emailable'][0]) {
        continue;
      }
      $queue->createItem(new \CRM_Queue_Task('civicrm_api4_queue', [
        'Omnicontact',
        'create',
        [
          'email' => $snoozedEmail['email'],
          'checkPermissions' => FALSE,
          // create formats correctly
          'values' => ['snooze_end_date' => $snoozedEmail['email_settings.snooze_date']],
        ],
      ], 'Re-push snooze end date'), ['weight' => 200]);
    }
    return TRUE;
  }

  /**
   * Queue rebuilding wmf_donor_history for contacts up to id 500,000, up to now.
   *
   * On a parallel queue, in batches of a few minutes each.
   *
   * @return bool
   */
  public function upgrade_5230(): bool {
    $queue = \Civi::queue('wmf_donor_history_backfill', [
      'type' => 'SqlParallel',
      'runner' => 'task',
      'retry_limit' => 3,
      'retry_interval' => 300,
      'error' => 'abort',
    ]);
    $lastContactID = 0;
    do {
      $contactIDs = Contact::get(FALSE)
        ->addSelect('id')
        ->addWhere('id', '>', $lastContactID)
        ->addWhere('id', '<=', 500000)
        ->addWhere('is_deleted', '=', FALSE)
        ->addOrderBy('id')
        ->setLimit(5000)
        ->execute()->column('id');
      if ($contactIDs) {
        $queue->createItem(new \CRM_Queue_Task('civicrm_api4_queue',
          ['WMFDonor', 'rebuildHistory', ['contactIds' => $contactIDs, 'checkPermissions' => FALSE]],
          'Rebuild donor history from contact ' . $contactIDs[0]
        ));
        $lastContactID = end($contactIDs);
      }
    } while ($contactIDs);
    return TRUE;
  }

  /**
   * Queue rebuilding wmf_donor_history for contacts with ids 500,001 to 1,000,000, up to now.
   *
   * In batches of a few minutes each, spread over plain Sql queues so one batch
   * per queue runs at a time (maybe once coworker is upgraded, this will work in parallel).
   *
   * @return bool
   */
  public function upgrade_5235(): bool {
    $queueCount = 3;
    $queues = [];
    for ($i = 1; $i <= $queueCount; $i++) {
      $queues[] = \Civi::queue('wmf_donor_history_backfill_' . $i, [
        'type' => 'Sql',
        'runner' => 'task',
        'retry_limit' => 3,
        'retry_interval' => 300,
        'error' => 'abort',
      ]);
    }
    $batch = 0;
    $lastContactID = 500000;
    do {
      $contactIDs = Contact::get(FALSE)
        ->addSelect('id')
        ->addWhere('id', '>', $lastContactID)
        ->addWhere('id', '<=', 1000000)
        ->addWhere('is_deleted', '=', FALSE)
        ->addOrderBy('id')
        ->setLimit(5000)
        ->execute()->column('id');
      if ($contactIDs) {
        $queues[$batch % $queueCount]->createItem(new \CRM_Queue_Task('civicrm_api4_queue',
          ['WMFDonor', 'rebuildHistory', ['contactIds' => $contactIDs, 'checkPermissions' => FALSE]],
          'Rebuild donor history from contact ' . $contactIDs[0]
        ));
        $lastContactID = end($contactIDs);
        $batch++;
      }
    } while ($contactIDs);
    return TRUE;
  }

  /**
   * Set zero recurring start and create dates to the recurring's first contribution date.
   *
   * Rebuilding donor history fails on the start dates.
   *
   * @return bool
   */
  public function upgrade_5240(): bool {
    $recurs = CRM_Core_DAO::executeQuery("
      SELECT r.id, MIN(c.receive_date) AS first_receive_date
      FROM civicrm_contribution_recur r
      INNER JOIN civicrm_contribution c ON c.contribution_recur_id = r.id
      WHERE r.start_date < '1900-01-01'
      GROUP BY r.id
    ")->fetchAll();
    foreach ($recurs as $recur) {
      CRM_Core_DAO::executeQuery("
        UPDATE civicrm_contribution_recur
        SET start_date = %1, create_date = %1
        WHERE id = %2
      ", [
        1 => [$recur['first_receive_date'], 'String'],
        2 => [$recur['id'], 'Integer'],
      ]);
    }
    return TRUE;
  }

  /**
   * Queue rebuilding wmf_donor_history for contacts up to id 1-1.5m, up to now.
   *
   * On a parallel queue, in batches of a few minutes each.
   *
   * @return bool
   */
  public function upgrade_5245(): bool {
    $queue = \Civi::queue('wmf_donor_history_backfill', [
      'type' => 'SqlParallel',
      'runner' => 'task',
      'retry_limit' => 3,
      'retry_interval' => 300,
      'error' => 'abort',
    ]);
    $lastContactID = 1000000;
    do {
      $contactIDs = Contact::get(FALSE)
        ->addSelect('id')
        ->addWhere('id', '>', $lastContactID)
        ->addWhere('id', '<=', 1500000)
        ->addWhere('is_deleted', '=', FALSE)
        ->addOrderBy('id')
        ->setLimit(5000)
        ->execute()->column('id');
      if ($contactIDs) {
        $queue->createItem(new \CRM_Queue_Task('civicrm_api4_queue',
          ['WMFDonor', 'rebuildHistory', ['contactIds' => $contactIDs, 'checkPermissions' => FALSE]],
          'Rebuild donor history from contact ' . $contactIDs[0]
        ));
        $lastContactID = end($contactIDs);
      }
    } while ($contactIDs);
    return TRUE;
  }

  /**
   * Queue rebuilding wmf_donor_history for contacts for id 1.5m+, up to now.
   *
   * On a parallel queue, in batches of a few minutes each.
   *
   * @return bool
   */
  public function upgrade_5250(): bool {
    $queue = \Civi::queue('wmf_donor_history_backfill', [
      'type' => 'SqlParallel',
      'runner' => 'task',
      'retry_limit' => 3,
      'retry_interval' => 300,
      'error' => 'abort',
    ]);
    $lastContactID = 1500000;
    do {
      $contactIDs = Contact::get(FALSE)
        ->addSelect('id')
        ->addWhere('id', '>', $lastContactID)
        ->addWhere('is_deleted', '=', FALSE)
        ->addOrderBy('id')
        ->setLimit(5000)
        ->execute()->column('id');
      if ($contactIDs) {
        $queue->createItem(new \CRM_Queue_Task('civicrm_api4_queue',
          ['WMFDonor', 'rebuildHistory', ['contactIds' => $contactIDs, 'checkPermissions' => FALSE]],
          'Rebuild donor history from contact ' . $contactIDs[0]
        ));
        $lastContactID = end($contactIDs);
      }
    } while ($contactIDs);
    return TRUE;
  }

  /**
   * Clear wmf_donor_history for the contacts excluded from it.
   *
   * @return bool
   */
  public function upgrade_5255(): bool {
    $excludedContactIDs = CalculatedData::getExcludedContactIDs();
    if ($excludedContactIDs) {
      CRM_Core_DAO::executeQuery('DELETE FROM wmf_donor_history WHERE entity_id IN (' . implode(',', $excludedContactIDs) . ')');
    }
    return TRUE;
  }

  /**
   * Create BatchFinancialBreakdown table from entityType.
   */
  public function upgrade_5260(): bool {
    E::schema()->createEntityTable('schema/BatchFinancialBreakdown.entityType.php');
    return TRUE;
  }

  /**
   * Queue re-sending Adyen data deletion requests for contacts forgotten since 2022-10-20.
   *
   * Only contributions received up to each contact's latest forget date are sent.
   *
   * @return bool
   */
  public function upgrade_5265(): bool {
    $queue = new QueueHelper(\Civi::queue('wmf_forgetme_adyen_backfill', [
      'type' => 'Sql',
      'runner' => 'task',
      'retry_limit' => 3,
      'retry_interval' => 300,
      'error' => 'abort',
    ]));
    $forgotten = ActivityContact::get(FALSE)
      ->addSelect('contact_id', 'MAX(activity_id.activity_date_time) AS forget_date')
      ->addJoin('Contribution AS contribution', 'INNER',
        ['contribution.contact_id', '=', 'contact_id'],
        ['contribution.receive_date', '<=', 'activity_id.activity_date_time']
      )
      ->addWhere('record_type_id:name', '=', 'Activity Targets')
      ->addWhere('activity_id.activity_type_id:name', '=', 'forget_me')
      ->addWhere('activity_id.activity_date_time', '>=', '2022-10-20')
      ->addClause('OR',
        ['contribution.contribution_extra.gateway', '=', 'adyen'],
        ['contribution.contribution_extra.backend_processor', '=', 'adyen']
      )
      ->addGroupBy('contact_id')
      ->execute();
    foreach ($forgotten as $row) {
      $queue->api3('Contribution', 'forgetme', [
        'contact_id' => $row['contact_id'],
        'receive_date' => ['<=' => $row['forget_date']],
      ], 'Re-send Adyen data deletion for contact ' . $row['contact_id']);
    }
    return TRUE;
  }

  /**
   * Backfill payment_instrument_id on contribution_recur for pre-2024-03
   *
   * Follow up on upgrade_4475, but going back for all time and using the
   * latest contribution just in case. Also don't update modified date.
   *
   * This doesn't change future charges (which use the last contribution as a
   * template), this is just for analytics and to show in donor portal.
   * I sampled a few hundred of these over the years and all the values to
   * insert look reasonable.
   *
   * Bug: T444431
   *
   * @return bool
   */
  public function upgrade_5270(): bool {
    $this->queueSQL(
      "UPDATE civicrm_contribution_recur cr
        SET cr.payment_instrument_id = (
            SELECT c.payment_instrument_id
            FROM civicrm_contribution c
            WHERE c.contribution_recur_id = cr.id
            ORDER BY c.id DESC
            LIMIT 1
          ),
          cr.modified_date = cr.modified_date
        WHERE cr.payment_instrument_id IS NULL
        AND cr.create_date < '2024-03-01'
        AND EXISTS (SELECT 1 FROM civicrm_contribution c WHERE c.contribution_recur_id = cr.id)
        LIMIT 10000"
    );
    return TRUE;
  }

  /**
   * Queue setting the GL code for contributions received this fiscal year.
   *
   * @return bool
   */
  public function upgrade_5280(): bool {
    $queue = new QueueHelper(\Civi::queue('wmf_gl_code_backfill', [
      'type' => 'SqlParallel',
      'runner' => 'task',
      'retry_limit' => 3,
      'retry_interval' => 300,
      'error' => 'abort',
    ]));
    $startContributionID = (int) CRM_Core_DAO::singleValueQuery("SELECT MIN(id) - 1 FROM civicrm_contribution WHERE receive_date >= '2026-07-01'");
    do {
      $contributionIDs = Contribution::get(FALSE)
        ->addSelect('id')
        ->addWhere('id', '>', $startContributionID)
        ->addWhere('receive_date', '>=', '2026-07-01')
        ->addOrderBy('id')
        ->setLimit(1000)
        ->execute()->column('id');
      if ($contributionIDs) {
        $queue->api4('Contribution', 'backfillGLCode', [
          'where' => [['id', 'IN', $contributionIDs]],
          'isOverwrite' => FALSE,
        ]);
        $startContributionID = end($contributionIDs);
      }
    } while ($contributionIDs);
    return TRUE;
  }

  /**
   * Remove the adjustments the GL code backfill (upgrade_5280) recorded for
   * gateway fees - they had no GL code before, so nothing was journalled.
   *
   * @return bool
   */
  public function upgrade_5285(): bool {
    CRM_Core_DAO::executeQuery("DELETE FROM civicrm_financial_data_adjustment WHERE gl_code_before IS NULL AND gl_code_after = 'GL60917'");
    return TRUE;
  }

  /**
   * Replace the Prospect.Relationship_Manager option list with a contact entity reference.
   *
   * Converting the column in place would rebuild civicrm_value_1_prospect_5
   * with writes blocked, so instead the old field is renamed and made view-only
   * (to be removed disabled later after legacy searches etc updated) and a new
   * column is added.
   *
   * Values without a mapped contact on this site (i.e. all of them on dev)
   * are not copied.
   *
   * SearchKits using Prospect.Relationship_Manager:label or :name are switched
   * to the contact's display_name. Follow up will be required to adjust any that
   * filter on a specific value (not empty checks will still work). Profile
   * fields are updated.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5290(): bool {
    $contactIDs = [
      '20' => 4846156,
      '31' => 39449118,
      '35' => 46766367,
      '41' => 57821764,
      '42' => 64014651,
      '43' => 55250634,
      '44' => 19459897,
      '45' => 70168169,
      '46' => 51097111,
      '49' => 71905919,
    ];
    $existingIDs = Contact::get(FALSE)
      ->addWhere('id', 'IN', $contactIDs)
      ->execute()->column('id');
    Managed::reconcile(FALSE)->setModules([E::LONG_NAME])->execute();
    $groupID = Group::get(FALSE)
      ->addWhere('name', '=', 'mg_relationship_managers')
      ->execute()->single()['id'];
    CRM_Contact_BAO_GroupContact::addContactsToGroup($existingIDs, $groupID);
    $legacyField = CustomField::get(FALSE)
      ->addSelect('id', 'custom_group_id', 'name', 'weight')
      ->addWhere('custom_group_id:name', '=', 'Prospect')
      ->addWhere('column_name', '=', 'relationship_manager_284')
      ->execute()->single();
    if ($legacyField['name'] === 'Relationship_Manager') {
      CustomField::update(FALSE)
        ->addWhere('id', '=', $legacyField['id'])
        ->addValue('name', 'Relationship_Manager_Legacy')
        ->addValue('label', 'Relationship Manager (legacy)')
        ->execute();
    }
    $newFieldID = $this->addProspectContactField($legacyField['custom_group_id'], 'Relationship_Manager', 'Relationship Manager', 'relationship_manager', $legacyField['weight'], 'The WMF staff member who manages our relationship with the donor.');
    UFField::update(FALSE)
      ->addWhere('field_name', '=', 'custom_' . $legacyField['id'])
      ->addValue('field_name', 'custom_' . $newFieldID)
      ->execute();
    foreach ($contactIDs as $value => $contactID) {
      if (in_array($contactID, $existingIDs, TRUE)) {
        Contact::update(FALSE)
          ->addValue('Prospect.Relationship_Manager', $contactID)
          ->addWhere('is_deleted', 'IN', [TRUE, FALSE])
          ->addWhere('Prospect.Relationship_Manager_Legacy', '=', $value)
          ->execute();
      }
    }
    CustomField::update(FALSE)
      ->addWhere('id', '=', $legacyField['id'])
      ->addValue('is_view', TRUE)
      ->execute();
    foreach (['civicrm_saved_search' => 'api_params', 'civicrm_search_display' => 'settings'] as $table => $column) {
      foreach (['label', 'name'] as $suffix) {
        CRM_Core_DAO::executeQuery("
          UPDATE $table
          SET $column = REPLACE($column, 'Prospect.Relationship_Manager:$suffix', 'Prospect.Relationship_Manager.display_name')
          WHERE $column LIKE '%Prospect.Relationship_Manager:$suffix%'
        ");
      }
    }
    return TRUE;
  }

  /**
   * Add Prospect.Followed_by, a relationship manager contact reference.
   *
   * The fields below Relationship Manager move down one to make room.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5295(): bool {
    $fields = CustomField::get(FALSE)
      ->addSelect('id', 'custom_group_id', 'name', 'weight')
      ->addWhere('custom_group_id:name', '=', 'Prospect')
      ->execute()->indexBy('name');
    $customGroupID = $fields['Relationship_Manager']['custom_group_id'];
    $weight = $fields['Relationship_Manager']['weight'] + 1;
    if (!isset($fields['Followed_by'])) {
      CRM_Core_DAO::executeQuery('UPDATE civicrm_custom_field SET weight = weight + 1 WHERE custom_group_id = %1 AND weight >= %2', [
        1 => [$customGroupID, 'Integer'],
        2 => [$weight, 'Integer'],
      ]);
      Civi::cache('metadata')->clear();
    }
    $this->addProspectContactField($customGroupID, 'Followed_by', 'Followed by', 'followed_by', $weight, "The follower sees the donor's contributions, but the donor does not warrant a portfolio assignment at the moment.");
    return TRUE;
  }

  /**
   * Fill empty GL codes on contributions received before this fiscal year.
   *
   * upgrade_5280 ran the full GLCode rules for this fiscal year. For earlier
   * years we only apply the simple rules:
   *  - is_major_gift = 1 => GL43485
   *  - otherwise the channel's GL code (the Gift_Data_Channel option
   *    description).
   *
   * Existing GL codes are not changed. Rows with no is_major_gift and no
   * mappable channel are left empty. This writes to the table directly, so no
   * hooks run and FinancialDataChange records no adjustments.
   *
   * @return bool
   */
  public function upgrade_5300(): bool {
    $channelGLCodes = array_filter(\CRM_Core_OptionGroup::values('Gift_Data_Channel', labelColumnName: 'description', onlyActive: FALSE));
    $quote = fn($value) => "'" . CRM_Core_DAO::escapeString($value) . "'";
    $cases = [];
    foreach ($channelGLCodes as $channel => $glCode) {
      $cases[] = 'WHEN ' . $quote($channel) . ' THEN ' . $quote($glCode);
    }
    $channelList = implode(', ', array_map($quote, array_keys($channelGLCodes)));

    $maxContributionID = (int) CRM_Core_DAO::singleValueQuery("SELECT MAX(id) FROM civicrm_contribution WHERE receive_date < '2026-07-01'");
    $queue = new QueueHelper(\Civi::queue('wmf_gl_code_backfill', [
      'type' => 'SqlParallel',
      'runner' => 'task',
      'retry_limit' => 3,
      'retry_interval' => 300,
      'error' => 'abort',
    ]));
    $batchSize = 20000;
    for ($start = 0; $start <= $maxContributionID; $start += $batchSize) {
      $queue->sql("
        UPDATE civicrm_value_1_gift_data_7 v
          INNER JOIN civicrm_contribution c ON c.id = v.entity_id
        SET v.gl_code = IF(v.is_major_gift = 1, 'GL43485', CASE v.channel " . implode(' ', $cases) . " END)
        WHERE v.entity_id > %1 AND v.entity_id <= %2
          AND c.receive_date < '2026-07-01'
          AND (v.gl_code IS NULL OR v.gl_code = '')
          AND (v.is_major_gift = 1 OR v.channel IN ($channelList))",
        [
          1 => ['value' => $start, 'type' => 'Integer'],
          2 => ['value' => $start + $batchSize, 'type' => 'Integer'],
        ]
      );
    }
    return TRUE;
  }

  /**
   * Bump modified_date on contacts with their most recent donation (in 2026) being endowment.
   *
   * Bug: T446739
   *
   * @return bool
   */
  public function upgrade_5305(): bool {
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_contact c
      INNER JOIN (
        SELECT DISTINCT c1.contact_id
        FROM civicrm_contribution c1
        WHERE c1.financial_type_id = 26
          AND c1.receive_date >= '2026-01-01' AND c1.receive_date < '2027-01-01'
          AND NOT EXISTS (
            SELECT 1
            FROM civicrm_contribution c2
            WHERE c2.contact_id = c1.contact_id
              AND c2.receive_date > c1.receive_date
              AND c2.financial_type_id != 26
              AND c2.contribution_recur_id IS NULL
          )
      ) endowment ON endowment.contact_id = c.id
      SET c.modified_date = NOW()
    ");
    return TRUE;
  }

  /**
   * Create AdConversionExport table from entityType.
   */
  public function upgrade_5315(): bool {
    E::schema()->createEntityTable('schema/AdConversionExport.entityType.php');
    return TRUE;
  }

  /**
   * @return bool
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function upgrade_5320(): bool {
    CRM_Core_BAO_SchemaHandler::createIndexes(['civicrm_payment_attempt' => ['contribution_tracking_id']]);
    CRM_Core_BAO_SchemaHandler::createIndexes(['civicrm_payment_attempt' => ['ts']]);
    return TRUE;
  }

  /**
   * Add log_date index to wmf_donor_history.
   *
   * @return bool
   */
  public function upgrade_5325(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfIndexExists('wmf_donor_history', 'index_log_date')) {
      CRM_Core_DAO::executeQuery('ALTER TABLE wmf_donor_history ADD INDEX index_log_date (log_date), ALGORITHM=INPLACE, LOCK=NONE');
    }
    return TRUE;
  }

  /**
   * Index contribution_tracking.ad_param_id, so the ad conversion exports can
   * start from the few tracked ad clicks rather than a month of contributions.
   *
   * Bug: T444743
   *
   * @return bool
   */
  public function upgrade_5330(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfIndexExists('civicrm_contribution_tracking', 'index_ad_param_id')) {
      CRM_Core_DAO::executeQuery('ALTER TABLE civicrm_contribution_tracking ADD INDEX index_ad_param_id (ad_param_id), ALGORITHM=INPLACE, LOCK=NONE');
    }
    return TRUE;
  }

  /**
   * Delete employer relationships from donors picking a misleading
   * employer field option, e.g. "Life Technologies (acquired and retired for
   * informational purposes)" when typing "retired".
   *
   * Keep contacts with matched gift or workplace soft credits, just to be sure.
   *
   * Bug: T447773
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5335(): bool {
    $relationshipIDs = Relationship::get(FALSE)
      ->addSelect('id')
      ->addJoin('ContributionSoft AS contribution_soft', 'EXCLUDE',
        ['contribution_soft.contact_id', '=', 'contact_id_a'],
        ['contribution_soft.soft_credit_type_id:name', 'IN', ['matched_gift', 'workplace']]
      )
      ->addWhere('relationship_type_id:name', '=', 'Employee of')
      ->addWhere('contact_id_b.organization_name', 'IN', [
        'Thermo Fisher',
        'AARP Employee Giving Campaign',
        'Westinghouse SURE',
        'The J.M. Smucker Company',
        'NCR Corporation',
        'The David J. Joseph Company',
        'Marsh',
        'Arcadia Group Limited',
        'CNA Financial Corporation',
        'Danone North America',
        'Albemarle Foundation',
        'Sentry Self Storage',
      ])
      ->addClause('OR',
        ['contact_id_a.Communication.Employer_Name', 'CONTAINS', 'retired'],
        ['contact_id_a.Communication.Employer_Name', 'CONTAINS', 'n/a'],
        [
          'AND',
          [
            ['contact_id_a.Communication.Employer_Name', 'CONTAINS', 'Self'],
            ['contact_id_a.Communication.Employer_Name', 'NOT CONTAINS', 'Sentry Self Storage'],
          ],
        ],
        [
          'AND',
          [
            ['contact_id_a.Communication.Employer_Name', 'CONTAINS', 'None'],
            ['contact_id_a.Communication.Employer_Name', 'NOT CONTAINS', 'Danone'],
          ],
        ]
      )
      ->execute()->column('id');

    foreach (array_chunk($relationshipIDs, 1000) as $batch) {
      $this->queueApi4('Relationship', 'delete', ['where' => [['id', 'IN', $batch]]]);
    }
    return TRUE;
  }

  /**
   * Set provided_by_donor on employer relationships created from online
   * donations between August 2025 and T421187, while messages from Gravy
   * (job-runner), the audit and listeners were not flagged.
   *
   * A relationship counts as from the donation form if the donor has a
   * contribution from one of those sources in the day before it was created.
   *
   * @return bool
   */
  public function upgrade_5340(): bool {
    $relationshipIDs = array_column(CRM_Core_DAO::executeQuery("
      SELECT r.id
      FROM civicrm_relationship r
        INNER JOIN civicrm_relationship_type rt ON rt.id = r.relationship_type_id AND rt.name_a_b = 'Employee of'
        LEFT JOIN civicrm_value_relationship_metadata rm ON rm.entity_id = r.id
      WHERE r.created_date >= '2025-08-01' AND r.created_date < '2026-03-27'
        AND (rm.provided_by_donor = 0 OR rm.provided_by_donor IS NULL)
        AND EXISTS (
          SELECT 1
          FROM civicrm_contribution c
            INNER JOIN wmf_contribution_extra x ON x.entity_id = c.id
          WHERE c.contact_id = r.contact_id_a
            AND c.receive_date BETWEEN r.created_date - INTERVAL 1 DAY AND r.created_date + INTERVAL 1 HOUR
            AND (x.source_type IN ('payments', 'job-runner', 'audit', 'listener') OR x.source_name = 'pendingresolver')
        )
    ")->fetchAll(), 'id');

    foreach (array_chunk($relationshipIDs, 1000) as $batch) {
      $this->queueSQL('
        INSERT INTO civicrm_value_relationship_metadata (entity_id, provided_by_donor)
        SELECT id, 1 FROM civicrm_relationship WHERE id IN (' . implode(',', $batch) . ')
        ON DUPLICATE KEY UPDATE provided_by_donor = 1'
      );
    }
    return TRUE;
  }

  /**
   * Create the BatchJournal table & backfill it from the batch_data
   * remote_identifier_* / remote_url_* field pairs.
   *
   * Journal types match the journal file types (JournalGenerator::getFilePath()).
   * A transfer's source journal is pushed before its destination, so where
   * one is recorded the same-instance pair is the destination, otherwise
   * the primary journal.
   *
   * Bug: T447894
   */
  public function upgrade_5345(): bool {
    E::schema()->createEntityTable('schema/BatchJournal.entityType.php');
    // upgrade_5195 copied the old 'main' fields to the 'foundation' ones only
    // where the url was empty - finish that for identifiers it missed.
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_batch_data
      SET remote_identifier_foundation = remote_identifier_main,
        remote_url_foundation = IF(remote_url_foundation <> '', remote_url_foundation, remote_url_main)
      WHERE remote_identifier_main <> '' AND IFNULL(remote_identifier_foundation, '') = ''");
    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_batch_data
      SET remote_identifier_to_foundation = remote_identifier_to_main,
        remote_url_to_foundation = IF(remote_url_to_foundation <> '', remote_url_to_foundation, remote_url_to_main)
      WHERE remote_identifier_to_main <> '' AND IFNULL(remote_identifier_to_foundation, '') = ''");

    // NULL <> '' is not true, so these also skip NULLs. A batch's journals
    // share its currency & posting date, so its one exchange rate is theirs.
    // IGNORE only matters on a re-run: otherwise (batch, journal_type) can't
    // collide, as both same-instance pairs only map to 'primary_journal' if a
    // transfer destination was confirmed without its source, & PushToFinance
    // pushes the source first & stops at a failure.
    $insert = 'INSERT IGNORE INTO civicrm_batch_journal (batch_id, journal_type, instance, suffix, remote_identifier, remote_url, exchange_rate)';
    CRM_Core_DAO::executeQuery("$insert
      SELECT entity_id, 'foundation_to_endowment', 'foundation', 'e', remote_identifier_to_endowment, remote_url_to_endowment, exchange_rate
      FROM civicrm_batch_data WHERE remote_identifier_to_endowment <> ''");
    CRM_Core_DAO::executeQuery("$insert
      SELECT entity_id, 'endowment_to_foundation', 'endowment', 'f', remote_identifier_to_foundation, remote_url_to_foundation, exchange_rate
      FROM civicrm_batch_data WHERE remote_identifier_to_foundation <> ''");
    // The foundation pair is the batch journal, or the transfer in when the
    // endowment sent one.
    CRM_Core_DAO::executeQuery("$insert
      SELECT entity_id,
        IF(remote_identifier_to_foundation <> '', 'foundation_from_endowment', 'primary_journal'),
        'foundation',
        IF(remote_identifier_to_foundation <> '', 'f', ''),
        remote_identifier_foundation, remote_url_foundation, exchange_rate
      FROM civicrm_batch_data WHERE remote_identifier_foundation <> ''");
    // Likewise the endowment pair.
    CRM_Core_DAO::executeQuery("$insert
      SELECT entity_id,
        IF(remote_identifier_to_endowment <> '', 'endowment_from_foundation', 'primary_journal'),
        'endowment',
        IF(remote_identifier_to_endowment <> '', 'e', ''),
        remote_identifier_endowment_instance, remote_url_endowment_instance, exchange_rate
      FROM civicrm_batch_data WHERE remote_identifier_endowment_instance <> ''");
    return TRUE;
  }

  /**
   * Add fund_designation_basis_before & _after to FinancialDataAdjustment.
   *
   * Bug: T447894
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5350(): bool {
    civicrm_api4('WMFConfig', 'SyncCustomFields');
    return TRUE;
  }

  /**
   * Add BatchFinancialBreakdown.is_board_designated, & to its unique index.
   *
   * Bug: T447894
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  public function upgrade_5355(): bool {
    $fields = (require E::path('schema/BatchFinancialBreakdown.entityType.php'))['getFields']();
    E::schema()->alterSchemaField('BatchFinancialBreakdown', 'is_board_designated', $fields['is_board_designated'], 'AFTER `is_endowment`');
    // Add the new index first - the old one is what the batch_id foreign key
    // uses, so it can't be dropped until another index starts with batch_id.
    if (!CRM_Core_BAO_SchemaHandler::checkIfIndexExists('civicrm_batch_financial_breakdown', 'UI_batch_gl_code_endowment_board_designated')) {
      CRM_Core_DAO::executeQuery('ALTER TABLE civicrm_batch_financial_breakdown ADD UNIQUE INDEX UI_batch_gl_code_endowment_board_designated (batch_id, gl_code, is_endowment, is_board_designated)');
    }
    if (CRM_Core_BAO_SchemaHandler::checkIfIndexExists('civicrm_batch_financial_breakdown', 'UI_batch_gl_code_endowment')) {
      CRM_Core_DAO::executeQuery('ALTER TABLE civicrm_batch_financial_breakdown DROP INDEX UI_batch_gl_code_endowment');
    }
    return TRUE;
  }

  /**
   * Add a Prospect contact reference field limited to relationship managers, if not already added.
   *
   * Core adds a custom field's column and foreign key in one ALTER, which
   * rebuilds the whole table (slow, blocking). Run separately, adding the
   * column is instant and adding the foreign key only builds its index.
   * Foreign key checks can be off because the new column is all NULL.
   *
   * @param int $customGroupID
   * @param string $name
   * @param string $label
   * @param string $column
   * @param int $weight
   * @param string|null $helpPost
   *
   * @return int
   *   The field ID.
   * @throws \CRM_Core_Exception
   */
  private function addProspectContactField(int $customGroupID, string $name, string $label, string $column, int $weight, ?string $helpPost = NULL): int {
    $table = 'civicrm_value_1_prospect_5';
    $fieldID = CustomField::get(FALSE)
      ->addWhere('custom_group_id:name', '=', 'Prospect')
      ->addWhere('column_name', '=', $column)
      ->execute()->first()['id'] ?? NULL;
    if (!$fieldID) {
      $fkName = 'FK_' . CRM_Core_BAO_SchemaHandler::getIndexName($table, $column);
      $lockWaitTimeout = CRM_Core_DAO::singleValueQuery('SELECT @@SESSION.lock_wait_timeout');
      // So we fail fast if we can't get a lock
      CRM_Core_DAO::executeQuery('SET SESSION lock_wait_timeout = 30');
      try {
        if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists($table, $column)) {
          CRM_Core_DAO::executeQuery("ALTER TABLE $table ADD COLUMN `$column` int unsigned NULL, ALGORITHM=INSTANT");
        }
        if (!CRM_Core_BAO_SchemaHandler::checkFKExists($table, $fkName)) {
          CRM_Core_DAO::executeQuery('SET foreign_key_checks = 0');
          try {
            CRM_Core_DAO::executeQuery("ALTER TABLE $table ADD CONSTRAINT $fkName FOREIGN KEY (`$column`) REFERENCES civicrm_contact (id) ON DELETE SET NULL, ALGORITHM=NOCOPY, LOCK=NONE");
          }
          finally {
            CRM_Core_DAO::executeQuery('SET foreign_key_checks = 1');
          }
        }
      }
      finally {
        CRM_Core_DAO::executeQuery("SET SESSION lock_wait_timeout = $lockWaitTimeout");
      }
      // Not API4, which would add the column and foreign key itself in one ALTER.
      $fieldID = CRM_Core_DAO_CustomField::writeRecord([
        'custom_group_id' => $customGroupID,
        'name' => $name,
        'label' => $label,
        'data_type' => 'EntityReference',
        'html_type' => 'Autocomplete-Select',
        'fk_entity' => 'Contact',
        'filter' => '[["groups:name", "IN", ["mg_relationship_managers"]]]',
        'is_searchable' => TRUE,
        'is_active' => TRUE,
        'weight' => $weight,
        'column_name' => $column,
        'help_post' => $helpPost,
      ])->id;
    }
    if (CRM_Core_Config::singleton()->logging) {
      (new CRM_Logging_Schema())->fixSchemaDifferencesFor($table, ['ADD' => [$column]]);
    }
    Civi::service('sql_triggers')->rebuild($table, TRUE);
    Civi::rebuild(['system' => TRUE])->execute();
    Civi::cache('metadata')->clear();
    return $fieldID;
  }

  /**
    * Queue up an API4 update.
    *
    * @param string $entity
    * @param $action
    * @param array $params
    * @param array $incrementParameters
    */
  private function queueApi4(string $entity, $action, array $params = [], array $incrementParameters = []): void {
    $queue = new QueueHelper(\Civi::queue('wmf_data_upgrades', [
      'type' => 'Sql',
      'runner' => 'task',
      // This is kinda high but while debugging I was seeing sometime coworker
      // causing this to increment too quickly while debugging. This could be
      // due to the break point process but let's go with this for now.
      'retry_limit' => 100,
      'reset' => FALSE,
      'error' => 'abort',
    ]));
    $queue->setRunAs(['contactId' => 1]);
    $queue->api4($entity, $action, $params, $incrementParameters);
  }

  /**
   * Queue up an SQL update.
   *
   * @param string $sql
   * @param array $queryParameters
   *   Parameters to interpolate in with the keys
   *    - value
   *    - type (Integer, String, etc)
   *    - increment (optional, if present this is added to the value on each subsequent run.
   * @param array $doneCondition
   *   Criteria to determine when it is done. Currently supports one key
   *   - sql_returns_none - a query that should return empty when done.
   * @param int $weight
   */
  private function queueSQL(string $sql, array $queryParameters = [], $doneCondition = [], int $weight = 0): void {
    $queue = new QueueHelper(\Civi::queue('wmf_data_upgrades', [
      'type' => 'Sql',
      'runner' => 'task',
      // This is kinda high but while debugging I was seeing sometime coworker
      // causing this to increment too quickly while debugging. This could be
      // due to the break point process but let's go with this for now.
      'retry_limit' => 100,
      'reset' => FALSE,
      'error' => 'abort',
    ]));
    $queue->sql($sql, $queryParameters, empty($doneCondition) ? QueueHelper::ITERATE_UNTIL_DONE : QueueHelper::ITERATE_UNTIL_TRUE, $doneCondition, $weight);
  }

  /**
   * @return void
   * @throws \CRM_Core_Exception
   */
  public function doAnnualWMFDonorRollover(): void {
    // The highest contact ID at the point at which the triggers were updated.
    $maxContactID = CRM_Core_DAO::singleValueQuery('SELECT MAX(id) FROM civicrm_contact');
    $this->queueApi4('WMFDonor', 'update', [
      'values' => [
        'donor_segment_id' => TRUE,
        'donor_status_id' => TRUE,
        'donor_segment_overall' => TRUE,
        'donor_status_overall' => TRUE,
        'donor_status_otg' => TRUE,
        'donor_status_recur_overall' => TRUE,
        'donor_status_recur_month' => TRUE,
        'donor_status_recur_year' => TRUE,
        'years_consecutive' => TRUE,
        'last_otg_donation_date' => TRUE,
        'first_donation_was_recur' => TRUE,
      ],
      'where' => [
        ['id', 'BETWEEN', ['%1', '%2']],
      ],
    ],
      [
        1 => [
          'value' => 0,
          'type' => 'Integer',
          'increment' => 100000,
          'max' => $maxContactID,
        ],
        2 => [
          'value' => 100000,
          'type' => 'Integer',
          'increment' => 100000,
        ],
      ]);
  }

}
