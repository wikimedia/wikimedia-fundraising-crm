<?php

namespace Civi\WMFAudit;

use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Civi\Api4\Contribution;
use Civi\Api4\ContributionTracking;
use Civi\Api4\WMFAudit;
use SmashPig\Core\DataStores\QueueWrapper;
use Civi\WMFException\WMFException;
use Civi\WMFTransaction;

abstract class BaseAuditProcessor {
  /**
   * @var int
   *   number of days of log to search in before transaction date
   */
  const LOG_SEARCH_WINDOW = 30;

  public const ADYEN_DAILY_SETTLEMENT_START = '2026-04-10';

  protected $options;

  protected $name;

  protected $ready_files;

  private array $missingTransactions = [];

  private array $statistics = ['total_records' => 0, 'total_missing' => 0];

  private array $timings = [];

  protected $cutoff = -3;

  /**
   * All settlement batches processed.
   *
   * These are per settled currency.
   *
   * If there is no settlement_batch provided then the batch is the file.
   *
   * @var array
   */
  protected array $batches = [];

  protected array $totals = [];

  /**
   * Cache of getValidBatches(), so the file-completion check in run() and
   * the later status persisted via getBatchInformation() agree, and a
   * mismatch only gets logged once.
   *
   * @var array|null
   */
  private ?array $validBatches = NULL;

  /**
   * Batches (keyed by batch name), populated alongside $validBatches, whose
   * settled total actually mismatched their declared total - as opposed to
   * a batch we simply have no total to compare against (no settlement/
   * aggregate row parsed for that currency), which is expected for some
   * payment files and is not itself a sign anything is wrong.
   *
   * @see getInvalidBatches()
   *
   * @var array
   */
  private array $invalidBatches = [];

  /**
   * @see getFilesHeldForVerificationFailure()
   *
   * @var string[]
   */
  private array $filesHeldForVerificationFailure = [];

  /**
   * Files (keyed by file, for uniqueness) where a row, or the file as a
   * whole, threw while being processed. Kept out of
   * $filesEligibleForCompletion regardless of how "complete" the file
   * otherwise looks, since a thrown error is itself a clear problem with
   * the file - but processing continues for the file's other rows, and
   * for other files, rather than aborting the run.
   *
   * @var array
   */
  private array $filesWithProcessingErrors = [];

  /**
   * Number of file to parse per run, absent any incoming parameter.
   *
   * Note that 0 is equivalent to all or no limit.
   *
   * @var int
   */
  protected int $fileLimit = 3;

  /**
   * @var string
   */
  private string $incomingDirectory = '';

  public function __construct($options) {
    $this->options = $options;
    if (is_numeric($options['file_limit'])) {
      $this->fileLimit = (int) $options['file_limit'];
    }
    \Civi::$statics['wmf_audit_runtime'] = $options;
  }

  /**
   * Return an object that performs the file parsing.
   */
  abstract protected function get_audit_parser();

  protected function get_log_distilling_grep_string(): string {
    return 'Redirecting for transaction:';
  }

  protected function get_log_line_grep_string(string $order_id): string {
    return ":$order_id Redirecting for transaction:";
  }

  /**
   * @throws \Civi\WMFException\WMFException
   */
  protected function parse_log_line(string $logline): array {
    return $this->parse_json_log_line($logline);
  }

  /**
   * Get some identifier for a given files to let us sort all
   * recon files for this processor chronologically.
   *
   * @param string $file name of the recon file
   *
   * @return string key for chronological sort
   */
  abstract protected function get_recon_file_sort_key($file);

  abstract protected function regexForFilesToProcess();

  /**
   * @param string $file
   *
   * @return false|int
   */
  public function sortByModifiedDate(string $file): int|false {
    // sort by the modified date to get the most recent files
    $directory = $this->getIncomingFilesDirectory();
    return filemtime($directory . '/' . $file);
  }

  /**
   * @param string $file
   * @param string $directory
   * @param bool $gzip
   *
   * @return true
   */
  protected function moveFile(string $file, string $directory, bool $gzip = FALSE): bool {
    if (!is_dir($directory)) {
      if (!mkdir($directory, 0770)) {
        $message = "Could not make $directory";
        $this->logError($message, 'FILE_PERMS');
        return FALSE;
      }
    }

    $filename = basename($file);
    $fileWithPath = $this->getIncomingFilesDirectory() . '/' . $filename;
    $newFile = $directory . '/' . $filename;
    if ($gzip === TRUE) {

      $gzFile   = $newFile . '.gz';
      $tempFile = $gzFile . '.tmp';

      $command = sprintf(
        'gzip -9 -c %s > %s',
        escapeshellarg($fileWithPath),
        escapeshellarg($tempFile)
      );

      exec($command, $output, $returnCode);

      if ($returnCode !== 0 || !file_exists($tempFile)) {
        @unlink($tempFile);
        $message = "Unable to gzip $fileWithPath to $gzFile using command $command with code $returnCode and output " . json_encode($output);
        $this->logError($message, 'FILE_GZIP');
        return FALSE;
      }

      // Atomic move into final filename
      rename($tempFile, $gzFile);

      // Remove original only after success
      if (!unlink($fileWithPath)) {
        $message = "Gzip succeeded but failed to delete original $fileWithPath";
        $this->logError($message, 'FILE_DELETE');
        return FALSE;
      }

      $this->echo("Gzipped and moved $fileWithPath to $gzFile");
      return TRUE;
    }
    if (!rename($fileWithPath, $newFile)) {
      $message = "Unable to move $fileWithPath to $newFile";

      $this->logError($message, 'FILE_PERMS');
      return FALSE;
    }
    $this->echo("Moved $fileWithPath to $newFile");
    return TRUE;
  }

  protected function regexForFilesToIgnore(): string {
    return '';
  }

  /**
   * Check for consistency
   *
   * @param array $log_data Transaction data from payments log
   * @param array $audit_file_data Transaction data from the audit file
   *
   * @return boolean true if data is good, false if something went wrong
   */
  protected function check_consistency($log_data, $audit_file_data) {
    if (empty($log_data) || empty($audit_file_data)) {
      $message = ": Missing one of the required arrays.\nLog Data: "
        . print_r($log_data, TRUE)
        . "\nAudit file Data: " . print_r($audit_file_data, TRUE);
      $this->logError(__FUNCTION__ . $message, 'DATA_WEIRD');
      return FALSE;
    }

    //Cross-reference log and audit file data and complain loudly if something doesn't match.
    //@TODO: see if there's a way we can usefully use [settlement_currency] and [settlement_amount]
    //from the recon file. This is actually super useful, but might require new import code and/or schema change.

    $cross_check = [
      'currency',
      'gross',
    ];

    foreach ($cross_check as $field) {
      if (array_key_exists($field, $log_data) && array_key_exists($field, $audit_file_data)) {
        if (is_numeric($log_data[$field])) {
          //I actually hate everything.
          //Floatval all by itself doesn't do the job, even if I turn the !== into !=.
          //"Data mismatch between normal gross (5) and recon gross (5)."
          $log_data[$field] = (string) floatval($log_data[$field]);
          $audit_file_data[$field] = (string) floatval($audit_file_data[$field]);
        }
        if ($log_data[$field] !== $audit_file_data[$field]) {
          $this->logError("Data mismatch between log and audit $field ({$log_data[$field]} != {$audit_file_data[$field]}). Investigation required. " . print_r($audit_file_data, TRUE), 'DATA_INCONSISTENT');
          return FALSE;
        }
      }
      else {
        $this->logError("Audit data is expecting $field but at least one is missing. Investigation required. " . print_r($audit_file_data, TRUE), 'DATA_INCONSISTENT');
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Logs the errors we get in a consistent way
   *
   * @param string $message The message we want to log. Should be
   * descriptive enough that we can bug hunt without having to go all cowboy in
   * prod.
   * @param string $errorCode If this code is fatal (According to
   * wmf_audit_error_isfatal), this will result in the whole script dying.
   * @param string $subject
   * @param array $errorValues
   */
  protected function logError($message, $errorCode, string $subject = '', array $errorValues = []): void {
    $subject = implode(': ', array_filter([$this->name . '_audit', $subject]));
    $errorValues += ['message' => $message, 'code' => $errorCode, 'subject' => $subject];
    \Civi::log('wmf')
      ->error('{subject} {message}', $errorValues);

    //Maybe explode
    //All of these "nonfatal" things are meant to be nonfatal to the *job*, and
    //not nonfatal to the contribution itself. We hit one of these,
    //the contribution will be skipped, and we move to the next one.
    //ALL OTHER CODES will cause the process to come to a screeching halt.
    $nonfatal = [
      'DATA_INCONSISTENT',
      'DATA_INCOMPLETE',
      'DATA_WEIRD',
      'MISSING_PAYMENTS_LOG',
      'MISSING_MANDATORY_DATA',
      'UTM_DATA_MISMATCH',
      'NORMALIZE_DATA',
    ];
    if (!in_array($errorCode, $nonfatal)) {
      \Civi::log('wmf')->alert('{subject} {message}',
        $errorValues);
      die("\n*** Fatal Error $errorCode: $message");
    }
  }

  /**
   * Counts the missing transactions in the main array of missing transactions.
   * This is annoying and needed its own function, because the $missing array goes
   * $missing[$type]=> array of transactions.
   * Naturally, we're not checking to see that $type is one of the big three that
   * we expect, so it's possible to use this badly. So, don't.
   *
   * @param array $missing An array of missing transactions by type.
   *
   * @return int The total missing transactions in a missing transaction array
   */
  protected function countMissing($missing) {
    $count = 0;
    if (!is_array($missing) || empty($missing)) {
      return 0;
    }
    foreach ($missing as $type => $data) {
      $count += count($missing[$type]);
    }
    return $count;
  }

  /**
   * Merge the data loaded from the TransactionLog into the incoming audit data.
   *
   * We
   * 1) fill in any missing keys or ones where the value is NULL or ''
   * 2) take some fields from the log data that are either perceived as likely
   * more accurate from the log data (email, first_name, last_name, payment method & submethod)
   * or are locked in by tests (looking at you gateway_account)
   * 3) some historical things we haven't had the courage to touch.
   *
   * @param array $log_data
   * @param array $audit_file_data
   *
   * @return array
   */
  protected function merge_data($log_data, $audit_file_data) {
    // Using + fills in any missing keys - so now we only need to worry about ensuring that
    // any that are NULL or '' are filled in.
    // Historically this function has preserved values from `log_data` by preference.
    // However, it's hard to make the case to prefer log data over incoming data in most cases.
    // Possible exceptions are personal details the contact might have filled in.
    $merged = $audit_file_data + $log_data;
    $fieldsToPreferFromLog = [
      'email',
      'first_name',
      'last_name',
      'phone',
      'payment_submethod',
      'payment_method',
      // Probably not but ... tests.
      'gateway_account',
    ];
    foreach ($log_data as $key => $value) {
      if (in_array($key, ['invoice_id', 'date', 'recurring'], TRUE) && in_array($audit_file_data['type'] ?? NULL, ['chargeback_reversed', 'refund_reversed', 'reversal_reversed'], TRUE)) {
        // Don't overwrite invoice_id, date for reversals... ever? Well not for now at least, as we add a
        // '-cr' suffix to the $audit_file_data['invoice_id']. Always leave recurring as false.
        continue;
      }
      $logDataNotBlank = ($value !== '');
      if ($value === FALSE && $key === 'gateway_txn_id') {
        // Unclear whether we should apply this to other keys as well but in gateway_txn_id
        // we definitely have cases of it being false in the json rather than an empty string
        $logDataNotBlank = FALSE;
      }
      $isPreferLog = $logDataNotBlank && (in_array($key, $fieldsToPreferFromLog) || in_array($merged[$key], [NULL, '']));
      if ($isPreferLog) {
        $merged[$key] = $value;
      }
    }

    return $merged;
  }

  /**
   * Returns the configurable path to the recon files
   *
   * @return string Path to the directory
   * @throws \CRM_Core_Exception
   */
  protected function getIncomingFilesDirectory(): string {
    if ($this->incomingDirectory) {
      return $this->incomingDirectory;
    }
    $specifiedDirectory = rtrim((string) $this->get_runtime_options('incoming_directory'), DIRECTORY_SEPARATOR);
    if (str_contains($specifiedDirectory, '..')) {
      throw new \CRM_Core_Exception('Directory may not contain ".."' . $specifiedDirectory);
    }
    $auditRoot = rtrim((string) \Civi::settings()->get('wmf_audit_directory_audit'), DIRECTORY_SEPARATOR);
    if (!$auditRoot) {
      throw new \CRM_Core_Exception('Audit path not set - set it using wmf-cv Setting:set wmf_audit_directory_audit=yourpath');
    }
    // Checking the path is sort of security - but probably if someone can run this file we
    // aren't much protected anyway.
    if ($specifiedDirectory) {
      $this->echo('Looking in your specified directory ' . $specifiedDirectory);
      if (str_contains($specifiedDirectory, '/tests/')
        || str_starts_with($specifiedDirectory, $auditRoot)
      ) {
        $this->incomingDirectory = $specifiedDirectory;
        return $this->incomingDirectory;
      }
      throw new \CRM_Core_Exception('Directory must be in /tests/ or within ' . $auditRoot . DIRECTORY_SEPARATOR);
    }
    $subdirectory = $this->get_runtime_options('is_completed') ? 'completed' : 'incoming';
    $this->incomingDirectory = $auditRoot . DIRECTORY_SEPARATOR . $this->name . DIRECTORY_SEPARATOR . $subdirectory . DIRECTORY_SEPARATOR;
    return $this->incomingDirectory;
  }

  /**
   * Returns the configurable path to the completed recon files
   *
   * @return string Path to the directory
   */
  protected function getCompletedFilesDirectory(): string {
    return str_replace('incoming', 'completed', $this->getIncomingFilesDirectory()) . DIRECTORY_SEPARATOR;
  }

  /**
   * Returns the configurable path to the completed recon files
   *
   * @return string Path to the directory
   */
  protected function getIgnoredFilesDirectory(): string {
    return str_replace('incoming', 'ignored', $this->getIncomingFilesDirectory()) . DIRECTORY_SEPARATOR;
  }

  /**
   * Returns the configurable path to the working log dir, or false if not needed.
   *
   * @return string Path to the directory
   */
  protected function getWorkingLogDirectory(): string {
    return \Civi::settings()->get('wmf_audit_directory_working_log') . DIRECTORY_SEPARATOR . $this->name . DIRECTORY_SEPARATOR;
  }

  /**
   * The regex to use to determine if a file is a working log for this gateway.
   *
   * @return string regular expression
   */
  protected function regex_for_working_log() {
    return "/\d{8}_{$this->name}[.]working/";
  }

  /**
   * Returns the configurable number of days we want to jump back in to the
   * past, to look for transactions in the payments logs.
   *
   * @return int Number of days
   */
  protected function get_log_days_in_past(): int {
    if (isset($this->options['log_search_past_days'])) {
      $this->echo('got log_search_past_days from command line: ') . $this->options['log_search_past_days'] ?? '';
    }
    else {
      $this->echo('defaulting to 7 days');
    }
    return (int) ($this->options['log_search_past_days'] ?? 7);
  }

  /**
   * Wrapper for echo
   * Lets us switch on things we only want to see in verbose mode.
   *
   * @param string $string The thing you want to echo. Single chars will be added to
   * the current line, while longer strings will get their own new line.
   * @param boolean $verbose If true, this message will only appear when we are
   * running in verbose mode. The verbose option is set at the command line.
   */
  protected function echo(string $string, bool $verbose = FALSE): void {
    if ($verbose) {
      \Civi::log('wmf')->info($string);
    }
    else {
      \Civi::log('wmf')->notice($string);
    }
  }

  /**
   * Given the name of a working log file, pull out the date portion.
   *
   * @param string $file Name of the working log file (not full path)
   *
   * @return string date in YYYYMMDD format
   */
  protected function get_working_log_file_date($file) {
    // '/\d{8}_GATEWAY\.working/';
    $parts = explode('_', $file);
    return $parts[0];
  }

  /**
   * Get the names of compressed log files based on the supplied date.
   * Needs to return the same number of entries as the next two fns.
   *
   * @param string $date date in YYYYMMDD format
   *
   * @return string[] Names of the files we're looking for
   */
  protected function get_compressed_log_file_names($date) {
    // payments-worldpay-20140413.gz
    return ["payments-{$this->name}-{$date}.gz"];
  }

  /**
   * Get the names of uncompressed log files based on the supplied date.
   * Needs to return the same number of entries as the above and below fns.
   *
   * @param string $date date in YYYYMMDD format
   *
   * @return string[] Names of the files we're looking for
   */
  protected function get_uncompressed_log_file_names($date) {
    // payments-worldpay-20140413 - no extension. Weird.
    return ["payments-{$this->name}-{$date}"];
  }

  /**
   * Get the names of working log files based on the supplied date.
   * Needs to return the same number of entries as the last two fns.
   *
   * @param string $date date in YYYYMMDD format
   *
   * @return string[] Names of the files we're looking for
   */
  protected function get_working_log_file_names($date) {
    // '/\d{8}_worldpay\.working/';
    return ["{$date}_{$this->name}.working"];
  }

  /**
   * Checks the array to see if the data inside is describing a cancel.
   *
   * @param array $record The transaction we would like to know is a cancel or
   * not.
   *
   * @return boolean true if it is, otherwise false
   */
  protected function record_is_cancel($record) {
    return (array_key_exists('type', $record) && $record['type'] === 'cancel');
  }

  /**
   * Return a date in the format YYYYMMDD for the given record
   *
   * @param array $record A transaction, or partial transaction
   *
   * @return string Date in YYYYMMDD format
   */
  protected function get_record_human_date($record) {
    if (array_key_exists('date', $record)) {
      //date format defined in wmf_dates
      return date('Ymd', $record['date']);
    }

    echo print_r($record, TRUE);
    throw new \Exception(__FUNCTION__ . ': No date present in the record. This seems like a problem.');
  }

  /**
   * Normalize refund/chargeback messages before sending
   *
   * @param array $record transaction data
   *
   * @return array The normalized data we want to send
   */
  protected function normalize_negative($record) {
    // @todo - move all this to the AuditMessage
    $send_message = [
      // FIXME: Use WmfTransaction
      'gross' => $record['gross'],
      //amount
      'date' => $record['date'],
      //timestamp
      // 'gateway_account' => $record['gateway_account'], //BOO. @TODO: Later.
      // 'payment_method' => $record['payment_method'], //Argh. Not telling you.
      // 'payment_submethod' => $record['payment_submethod'], //Still not telling you.
      'type' => $record['type'],
      'gateway_parent_id' => $record['gateway_parent_id'],
      //This actually works here. Weird, right?
    ];
    if (isset($record['gateway'])) {
      $send_message['gateway'] = $record['gateway'];
    }
    else {
      $send_message['gateway'] = $this->name;
    }
    // for now, just don't try to normalize if it's already normal
    if (isset($record['gateway_refund_id'])) {
      $send_message['gateway_refund_id'] = $record['gateway_refund_id'];
    }
    elseif (isset($record['gateway_txn_id'])) {
      //Notes from a previous version: "after intense deliberation, we don't actually care what this is at all."
      $send_message['gateway_refund_id'] = $record['gateway_txn_id'];
    }
    if (isset($record['gross_currency'])) {
      $send_message['gross_currency'] = $record['gross_currency'];
    }
    else {
      $send_message['gross_currency'] = $record['currency'];
    }
    $allowList = [
      'parent_contribution_id',
      'backend_processor_reversal_id',
      'payment_orchestrator_reversal_id',
      'settlement_batch_reference',
      'settled_total_amount',
      'settled_fee_amount',
      'settled_net_amount',
      'settled_currency',
      'original_currency',
      'settled_date',
      'original_net_amount',
      'original_fee_amount',
      'original_total_amount',
    ];
    foreach ($allowList as $item) {
      $send_message[$item] = $record[$item] ?? NULL;
    }

    return $send_message;
  }

  /**
   * Used in makemissing mode
   * This should take care of any extra data not sent in the recon file, that
   * will actually make qc choke. Not so necessary with WP, but this will need
   * to happen elsewhere, probably. Just thinking ahead.
   *
   * @param array $record transaction data
   *
   * @return array The normalized data we want to send.
   */
  protected function normalize_partial($record) {
    //@TODO: Still need gateway account to go in here when that happens.
    return $record;
  }

  protected function get_runtime_options($name) {
    if (isset($this->options[$name])) {
      return $this->options[$name];
    }
    else {
      return NULL;
    }
  }

  /**
   * The main function, intended to be called straight from the drush command
   * and nowhere else.
   *
   * @throws \Exception
   */
  public function run() {

    //make sure all the things we need are there.
    if (!$this->setup_required_directories()) {
      throw new \Exception('Missing required directories');
    }

    $recon_file_stats = [];
    $files = $this->getReconciliationFiles();
    if (empty($files)) {
      return;
    }
    // Files aren't actually moved to completed until the very end of the run
    // (see below) - not as each one is processed - so that a later file's
    // exception, or a batch that fails total verification, can't leave an
    // earlier file archived out of incoming while its own batch was never
    // confirmed / persisted as total_verified.
    $filesEligibleForCompletion = [];
    foreach ($files as $file) {
      try {
        //parse the recon files into something relatively reasonable.
        [$parsed, $file] = $this->parseReconciliationFile($file);
        if (empty($parsed)) {
          $this->echo(__FUNCTION__ . $file . ': No transactions to find. Returning.');
          $filesEligibleForCompletion[] = $file;
          continue;
        }

        //remove transactions we already know about
        $this->startTiming(' get missing on ' . $file);
        $missingCount = $this->getMissingTransactions($parsed, $file);

        $recon_file_stats[$file] = $this->getFileStatistic($file, 'total_missing');
        $time = $this->stopTiming(' get missing on ' . $file);
        $this->echo($missingCount . ' missing transactions (of a possible ' . $this->getFileStatistic($file, 'total_records') . ") identified in $time seconds\n");
        if ($this->getFileStatistic($file, 'total_missing')) {
          $queuedFromTransactionLog = $this->getFileStatistic($file, 'total_queued_from_transaction_log');
          $this->echo($queuedFromTransactionLog . ' donations were found in the transaction log and queued. Still to find in logs: ' . (((int) $this->getFileStatistic($file, 'total_missing')) - $queuedFromTransactionLog));
        }
        //If the file is empty, move it off.
        // Note that we are not archiving files that have missing transactions,
        // which might be resolved below. Those are archived on the next run,
        // once we can confirm they have hit Civi and are no longer missing.
        // A file where a row (or the file itself) threw is never eligible,
        // however complete it otherwise looks - that's a clear problem with
        // the file, not something to silently archive away.
        if (empty($this->filesWithProcessingErrors[$file])
          && $missingCount <= $this->get_runtime_options('recon_complete_count')
          && !$this->get_runtime_options('is_stop_on_first_missing')
        ) {
          $filesEligibleForCompletion[] = $file;
        }
      }
      catch (\Throwable $e) {
        // Don't let one file's problem stop the rest of this run's files
        // from being processed.
        $this->filesWithProcessingErrors[$file] = TRUE;
        \Civi::log('wmf')->error('Error processing file {file}: {message}', [
          'file' => $file,
          'message' => $e->getMessage(),
        ]);
      }
    }
    $this->echo($this->statistics['total_missing'] . " total missing transactions identified at start");

    //get the date distribution on what's left... for ***main transactions only***
    //That should be to say: The things that are totally in the payments logs.
    //Other things, we will have to look other places, or just rebuild.
    $missing_by_date = $this->getMissingByDate();

    $remaining = NULL;
    if (!empty($missing_by_date) && $this->get_runtime_options('is_check_log_files')) {
      $remaining['main'] = $this->log_hunt_and_send($missing_by_date);
    }

    //@TODO: Handle the recurring type, once we have a gateway that gives some of those to us.
    //
    //Handle the negatives now. That way, the parent transactions will probably exist.
    $this->handleNegatives($remaining);

    $this->completeEligibleFiles($filesEligibleForCompletion);

    //Wrap it up and put a bow on it.
    //@TODO much later: Make a fredge table for these things and dump some messages over there about what we just did.
    $missing_main = 0;
    $missing_negative = 0;
    $missing_recurring = 0;
    $missing_at_end = 0;
    if (is_array($remaining) && !empty($remaining)) {
      foreach ($remaining as $type => $data) {
        $count = $this->countMissing($data);
        ${'missing_' . $type} = $count;
        $missing_at_end += $count;
      }
    }
    $total_donations_found_in_log = $this->statistics['total_missing'] - $missing_at_end;
    $wrap_up = "\nDone! Final stats:\n";
    $wrap_up .= "Total number of donations in audit file: " . $this->statistics['total_records'] . "\n";
    $wrap_up .= "Number missing from database: {$this->statistics['total_missing']}\n";
    $wrap_up .= 'Missing transactions found in logs: ' . $total_donations_found_in_log . "\n";
    $wrap_up .= 'Missing transactions not found in logs: ' . $missing_at_end . "\n\n";

    if ($missing_at_end > 0) {
      $wrap_up .= "Missing transaction summary:\n";
      $wrap_up .= "Regular donations: $missing_main\n";
      if ($missing_main > 0) {
        foreach ($remaining['main'] as $date => $missing) {
          if (count($missing) > 0) {
            $wrap_up .= "\t$date: " . count($missing) . "\n";
          }
        }
      }
      $wrap_up .= "Refunds and chargebacks: $missing_negative\n";
      if ($missing_negative > 0) {
        foreach ($remaining['negative'] as $date => $missing) {
          if (count($missing) > 0) {
            $wrap_up .= "\t$date: " . count($missing) . "\n";
          }
        }
      }
      $wrap_up .= "Recurring donations: $missing_recurring\n";
      if ($missing_recurring > 0) {
        foreach ($remaining['recurring'] as $date => $missing) {
          if (count($missing) > 0) {
            $wrap_up .= "\t$date: " . count($missing) . "\n";
          }
        }
      }

      $wrap_up .= "Missing Transaction IDs:\n";
      foreach ($remaining as $transactions) {
        foreach ($transactions as $missing) {
          foreach ($missing as $transaction) {
            try {
              // For when gravy is the gateway txn ID but, we don't know it...
              // This is only for logging output.
              $transaction['gateway_txn_id'] = $transaction['gateway_txn_id'] ?: 'BE-' . $transaction['backend_processor_txn_id'];
              $wrap_up .= "\t" . WMFTransaction::from_message($transaction)->get_unique_id() . $this->getMissingTransactionDetail($transaction) . "\n";
            }
            catch (WMFException $e) {
              \Civi::log('wmf')->warning($e->getMessage() . "\n {transaction}", ['transaction' => $transaction]);
              throw $e;
            }
          }
        }
      }

      $wrap_up .= 'Initial stats on recon files: ' . print_r($recon_file_stats, TRUE) . "\n";
    }

    $this->echo($wrap_up);
  }

  /**
   * Get the other ids for a missing transaction, to help track it down.
   *
   * e.g. ' gateway_parent_id: 7UE0604858585801J, invoice_id: 123.1, contribution_tracking_id: 123'
   */
  private function getMissingTransactionDetail(array $transaction): string {
    $keys = ['gateway_parent_id', 'gateway_refund_id', 'invoice_id', 'order_id', 'contribution_tracking_id', 'backend_processor_txn_id'];
    $details = [];
    foreach ($keys as $key) {
      if (!empty($transaction[$key]) && ($key !== 'order_id' || ($transaction['invoice_id'] ?? NULL) !== $transaction['order_id'])) {
        $details[] = $key . ': ' . $transaction[$key];
      }
    }
    return $details ? ' ' . implode(', ', $details) : '';
  }

  protected function handleNegatives(&$remaining) {
    $this->echo("Processing 'negative' transactions");
    $numberProcessed = 0;
    $numberSkipped = 0;
    foreach ($this->getMissingReversals() as $record) {
      //check to see if the parent exists. If it does, normalize and send.
      $parentByInvoice = [];
      $foundParent = (bool) $record['parent_contribution_id'];
      if (!$foundParent && !empty($record['invoice_id'])) {
        // Sometimes it's difficult to find a parent transaction by the
        // gateway-side ID, for example for Ingenico recurring refunds.
        // Try again by invoice ID.
        if (!empty($record['invoice_id'])) {
          $parentByInvoice = Contribution::get(FALSE)
            ->addSelect('trxn_id', 'contribution_status_id:name')
            ->addClause(
              'OR',
              ['invoice_id', '=', $record['invoice_id']],
              // For recurring payments, we sometimes append a | and a random
              // number after the invoice ID
              ['invoice_id', 'LIKE', $record['invoice_id'] . '|%']
            )
            ->execute()
            ->first();
          if (!empty($parentByInvoice) && $parentByInvoice['trxn_id']) {
            // $parentByInvoice['trxn_id'] has extra information in it for example
            // RECURRING INGENICO 000000123410000010640000200001
            // Need to get just the transaction id after the processor name
            $record['gateway_parent_id'] = (WMFTransaction::from_unique_id($parentByInvoice['trxn_id']))->gateway_txn_id;
            $record['gateway_refund_id'] = $record['gateway_parent_id'];
            $foundParent = TRUE;
          }
        }
      }
      if ($foundParent) {
        if (
          count($parentByInvoice)
          && (($record['type'] === 'chargeback' && $parentByInvoice['contribution_status_id:name'] === 'Chargeback')
            || ($record['type'] === 'refund' && $parentByInvoice['contribution_status_id:name'] === 'Refunded')
            || ($record['type'] === 'cancel' && $parentByInvoice['contribution_status_id:name'] === 'Cancelled')
            || ($record['type'] === 'reversal' && $parentByInvoice['contribution_status_id:name'] === 'Reversal')
          )
        ) {
          continue;
        }
        $normal = $this->normalize_negative($record);
        $this->send_queue_message($normal, 'negative');
        $numberProcessed += 1;
      }
      else {
        // Ignore cancels with no parents because they must have
        // been cancelled before reaching Civi.
        if (!$this->record_is_cancel($record)) {
          //@TODO: Some version of makemissing should make these, too. Gar.
          $remaining['negative'][$this->get_record_human_date($record)][] = $record;
          $numberSkipped++;
        }
      }
    }
    $this->echo("Processed $numberProcessed 'negative' transactions\n");
    $this->echo("Skipped $numberSkipped 'negative' transactions (no parent record to cancel, probably cancelled before reaching CiviCRM)\n");
  }

  /**
   * Returns an array of the full paths of the files to reconcile.
   *
   * The files returned will be the latest files, sorted in chronological order, up
   * to the number of files defined in the fileLimit (if it is not 0/unlimited).
   *
   * @return array
   *   Full paths to the files to reconcile.
   * @throws \CRM_Core_Exception
   */
  protected function getReconciliationFiles(): array {
    $files_directory = $this->getIncomingFilesDirectory();
    $fileFromCommandLine = $this->get_runtime_options('file');
    if ($fileFromCommandLine) {
      $file = $files_directory . DIRECTORY_SEPARATOR . $fileFromCommandLine;
      $this->echo('Processing file specified with --file ' . $file);
      return [$file];
    }
    $this->echo('Processing files in ' . $files_directory);
    //foreach file in the directory, if it matches our pattern, add it to the array.
    $files_by_sort_key = [];
    if ($handle = opendir($files_directory)) {
      while (($file = readdir($handle)) !== FALSE) {
        // ignore hidden files
        if (substr($file, 0, 1) == '.') {
          continue;
        }
        if ($this->regexForFilesToIgnore() && preg_match($this->regexForFilesToIgnore(), $file)) {
          $this->moveFile($file, $this->getIgnoredFilesDirectory(), TRUE);
        }
        elseif (preg_match($this->regexForFilesToProcess(), $file)) {
          // sort the files depending on how each processor handles the file names
          // the last three files in $files_by_sort_key will be the ones looked at
          $sort_key = $this->get_recon_file_sort_key($file);
          $files_by_sort_key[$sort_key][] = $files_directory . '/' . $file;
        }
      }
      closedir($handle);
      krsort($files_by_sort_key);
      $this->echo(count($files_by_sort_key) . ' files found');
      // now flatten it
      $files = [];

      foreach ($files_by_sort_key as $key_files) {
        foreach ($key_files as $file) {
          $files[] = $file;
          if ($this->fileLimit !== 0 && count($files) === $this->fileLimit) {
            // Hit the limit, that's enough.
            return $files;
          }
        }
      }
      return $files;
    }
    else {
      //can't open the directory at all. Problem.
      //should be fatal
      $this->logError("Can't open directory $files_directory", 'FILE_DIR_MISSING');
    }
    return [];
  }

  /**
   * Go transaction hunting in the payments logs. This is by far the most
   * processor-intensive part, but we have some timesaving new near-givens to
   * work with. Things to remember: The date on the payments log, probably
   * doesn't contain much of that actual date. It's going to be the previous
   * day, mostly. For some offline payment methods, the log entry might be from
   * a month or so before the posted transaction date, so we search logs up to
   * LOG_SEARCH_WINDOW days before. Also, remember logrotate exists, so it
   * might be the next day before we get the payments log we would be most
   * interested in today.
   *
   * @param array $missing_by_date An array of all the missing transactions we
   * have pulled out of the nightlies, indexed by the standard WMF date format.
   *
   * @return mixed
   *   An array of transactions we couldn't find or deal with (by date),
   *   or false on error
   */
  protected function log_hunt_and_send($missing_by_date) {
    if (empty($missing_by_date)) {
      $this->echo(__FUNCTION__ . ': No missing transactions sent to this function. Aborting.');
      return FALSE;
    }

    ksort($missing_by_date);

    //output the initial counts for each index...
    $earliest = NULL;
    $latest = NULL;
    foreach ($missing_by_date as $audit_date => $data) {
      if (is_null($earliest)) {
        $earliest = $audit_date;
      }
      $latest = $audit_date;
      $this->echo($audit_date . " : " . count($data));
    }
    $this->echo("\n");

    //REMEMBER: Log date is a liar!
    //Stepping backwards, log date really means "Now you have all the data for
    //this date, and some from the previous."
    //Stepping forwards, it means "Now you have all the data from the previous
    //date, and some from the next."
    //
    //Come up with the full range of logs to grab
    //go back the number of days we have configured to search in the past for the
    //current gateway
    $earliest = $this->dateAddDays($earliest, -1 * $this->get_log_days_in_past());

    //and add one to the latest to compensate for logrotate... unless that's the future.
    $today = $this->wmf_common_date_get_today_string();
    $latest = $this->dateAddDays($latest, 1);
    if ($today < $latest) {
      $latest = $today;
    }

    //Correct for the date gap function being exclusive on the starting date param
    //More explain above.
    $earliest -= 1;

    //get the array of all the logs we want to check
    $logs_to_grab = $this->wmf_common_date_get_date_gap($earliest, $latest);

    if (empty($logs_to_grab)) {
      $this->logError(__FUNCTION__ . ': No logs identified as grabbable. Aborting.', 'RUNTIME_ERROR');
      return FALSE;
    }

    //want the latest first, from now on.
    rsort($logs_to_grab);
    krsort($missing_by_date);

    //Foreach log by date DESC, check all the transactions we are missing that might possibly be in this log.
    //This is going to look a little funny, because the logs are date-named and stamped after the day they rotate; Not after the dates for all the data in them.
    //As such, they mostly contain data for the previous day (but not exclusively, and not all of it)
    $tryme = [];
    foreach ($logs_to_grab as $log_date) {
      //Add to the pool of what's possible to find in this log, as we step backward through the log dates.
      //If the log date is less than or equal to the date on the transaction
      //(which may or may not be when it was initiated, but that's the past-iest
      //option), and it hasn't already been added to the pool, add it to the pool.
      //As we're stepping backward, we should look for transactions that come
      //from the current log date, or LOG_SEARCH_WINDOW days before.
      foreach ($missing_by_date as $audit_date => $data) {
        $window_end = $this->dateAddDays($audit_date, 1);
        $window_start = $this->dateAddDays($audit_date, -1 * self::LOG_SEARCH_WINDOW);
        if ($window_end >= $log_date && $window_start <= $log_date) {
          if (!array_key_exists($audit_date, $tryme)) {
            $this->echo("Adding date $audit_date to the date pool for log date $log_date");
            $tryme[$audit_date] = $data;
          }
        }
        else {
          break;
        }
      }

      //log something sensible out for what we're about to do
      $display_dates = [];
      if (!empty($tryme)) {
        foreach ($tryme as $audit_date => $thing) {
          if (count($thing) > 0) {
            $display_dates[$audit_date] = count($thing);
          }
        }
      }
      $logs = FALSE;
      if (!empty($display_dates)) {
        $message = "Checking log $log_date for missing transactions that came in with the following dates: ";
        foreach ($display_dates as $display_date => $local_count) {
          $message .= "\n\t$display_date : $local_count";
        }
        $this->echo($message);

        // now actually check the log from $log_date, for the missing transactions in $tryme
        // Get the prepped log(s) with the current date, returning false if it's not there.
        $logs = $this->get_logs_by_date($log_date);
      }

      if ($logs) {
        //check to see if the missing transactions we're trying now, are in there.
        //Echochar with results for each one.
        foreach ($tryme as $audit_date => $missing) {
          if (!empty($missing)) {
            $this->echo("Log Date: $log_date: About to check " . count($missing) . " missing transactions from $audit_date", TRUE);
            $checked = 0;
            $found = 0;
            foreach ($missing as $id => $transaction) {
              $checked += 1;
              //reset vars used below, for extra safety
              $data = FALSE;
              $all_data = FALSE;
              $contribution_tracking_data = FALSE;
              try {
                if (!$transaction['order_id']) {
                  throw new WMFException(
                    WMFException::MISSING_MANDATORY_DATA,
                    'Could not get an order id for the following transaction ' . print_r($transaction, TRUE)
                  );
                }
                $data = $this->get_log_data_by_order_id($transaction['order_id'], $logs, $transaction);

                if (!$data) {
                  //no data found in this log, which is expected and normal and not a problem.
                  continue;
                }
                $data['order_id'] = $transaction['order_id'];
                //if we have data at this point, it means we have a match in the logs
                $found += 1;

                $all_data = $this->merge_data($data, $transaction);
                //lookup contribution_tracking data, and fill it in with audit markers if there's nothing there.
                $contribution_tracking_data = $this->getContributionTrackingData($all_data);

                if (!$contribution_tracking_data) {
                  throw new WMFException(
                    WMFException::MISSING_MANDATORY_DATA,
                    'No contribution tracking data retrieved for transaction ' . print_r($all_data, TRUE)
                  );
                }

                //Now that we've made it this far: Easy check to make sure we're even looking at the right thing...
                //I'm not totally sure this is going to be the right thing to do, though. Intended fragility.
                $method = $all_data['payment_method'];
                // FIXME: should deal better with recurring. For now, we only
                // get initial recurring records for GlobalCollect via these
                // parsers, and we can treat those almost the same as one-time
                // donations, just with 'recurring' => 1 in the message.
                if (!empty($all_data['recurring'])) {
                  // Limit the bandaid to ONLY deal with first installments
                  if (!empty($all_data['installment']) && $all_data['installment'] > 1) {
                    throw new WMFException(
                      WMFException::INVALID_RECURRING,
                      "Audit parser found recurring order {$transaction['order_id']} with installment {$all_data['installment']}"
                    );
                  }
                  $method = 'r' . $method;
                }

                unset($contribution_tracking_data['utm_payment_method']);
                // On the next line, the date field from all_data will win, which we totally want.
                // I had thought we'd prefer the contribution tracking date, but that's just silly.
                // However, I'd just like to point out that it would be terribly enlightening for some gateways to log the difference...
                // ...but not inside the char block, because it'll break the pretty.
                $all_data = array_merge($contribution_tracking_data, $all_data);

                //Send to queue.
                $this->send_queue_message($all_data, 'main');
                unset($tryme[$audit_date][$id]);
                $this->echo('!');
              }
              catch (WMFException $ex) {
                // End of the transaction search/destroy loop. If we're here and have
                // an error, we found something and the re-fusion didn't work.
                // Handle consistently, and definitely don't try looking in other
                // logs.
                $this->logError($ex->getMessage(), $ex->getErrorName());
                unset($tryme[$audit_date][$id]);
                $this->echo('X');
              }
            }
            $this->echo("Log Date: $log_date: Checked $checked missing transactions from $audit_date, and found $found\n");
          }
        }
      }
    }

    //That loop has been stepping back in to the past. So, use what we have...
    $this->removeOldLogs($log_date, $this->read_working_logs_dir());

    //if we are running in makemissing mode: make the missing transactions.
    if ($this->get_runtime_options('makemissing')) {
      $missing_count = $this->countMissing($tryme);
      if ($missing_count === 0) {
        $this->echo('No further missing transactions to make.');
      }
      else {
        //today minus three. Again: The three is because Shut Up.
        $this->echo("Making up to $missing_count missing transactions:");
        $made = 0;
        $cutoff = $this->dateAddDays($this->wmf_common_date_get_today_string(), $this->cutoff);
        foreach ($tryme as $audit_date => $missing) {
          if ((int) $audit_date <= (int) $cutoff) {
            foreach ($missing as $id => $message) {
              if (empty($message['contribution_tracking_id'])) {
                $contribution_tracking_data = $this->makeContributionTrackingData($message);
                $all_data = array_merge($message, $contribution_tracking_data);
              }
              else {
                $all_data = $message;
              }
              $sendme = $this->normalize_partial($all_data);
              if (!empty($sendme['recurring']) && $sendme['recurring'] === '1') {
                $this->send_queue_message($sendme, 'recurring');
              }
              else {
                $this->send_queue_message($sendme, 'main');
              }

              $made += 1;
              unset($tryme[$audit_date][$id]);
            }
          }
        }
        $this->echo("Made $made missing transactions\n");
      }
    }
    //this will contain whatever is left, if we haven't errored out at this point.
    return $tryme;
  }

  /**
   * Returns the contribution tracking data for $record, if we can find it.
   * If we can't find it fabricate something and send it to the queue.
   *
   * @param array $record The re-fused and normal transaction that doesn't yet
   * exist in civicrm.
   *
   * @return array
   */
  private function getContributionTrackingData($record): array {

    $contributionTrackingId = $record['contribution_tracking_id'];
    $result = ContributionTracking::get(FALSE)->addWhere('id', '=', $contributionTrackingId)->execute()->first();

    if (!$result) {
      return $this->createContributionTracking($contributionTrackingId, $record['payment_method'] ?? '', $record['date'] ?? NULL, $record['language'] ?? NULL, $record['country'] ?? NULL);
    }

    $this->echo("Found Contribution Tracking data. ID='$contributionTrackingId'", TRUE);
    // Some of the normalization below has been done in the civicrm contribution tracking table
    if (!is_null($result['utm_source'])) {
      $utm_payment_method = explode('.', $result['utm_source']);
      //...sure.
      $utm_payment_method = $utm_payment_method[2];
    }
    else {
      //probably one of us silly people doing things in testing...
      $utm_payment_method = NULL;
    }

    // The audit is expecting a date in Unix timestamp format
    $result['date'] = strtotime($result['tracking_date'] ?? 'now');

    $keep = [
      'utm_source',
      'utm_medium',
      'utm_campaign',
      'language',
      'date',
    ];

    $ret = [];
    foreach ($keep as $thing) {
      $ret[$thing] = $result[$thing];
    }

    //and then, so we can double-check ourselves on the outside...
    $ret['utm_payment_method'] = $utm_payment_method;
    return $ret;
  }

  /**
   * Makes everything we need to fake contribution tracking data.
   * So: Mostly the timestamp.
   *
   * @param array $record Transaction parsed into an array
   *
   * @return array utm and date data appropriate for $record
   */
  private function makeContributionTrackingData($record) {
    $utm_stuffer = $this->name . '_audit';
    //anything we don't put in here should be handled by the universal defaults on
    //import. And that's good.
    $return = [
      'utm_source' => $record['utm_source'] ?? $utm_stuffer,
      'utm_medium' => $record['utm_medium'] ?? $utm_stuffer,
      'utm_campaign' => $record['utm_campaign'] ?? $utm_stuffer,
    ];

    if (!array_key_exists('date', $record)) {
      $this->logError(__FUNCTION__ . ": Record has no date field. Weirdness probably ensues", 'DATA_WEIRD');
    }
    else {
      $return['date'] = $record['date'];
    }

    return $return;
  }

  /**
   * Remove all distilled logs older than the oldest date ($date)
   * Not even a big deal if we overshoot and remove too many, because we'll just
   * remake them next time if they're missing.
   *
   * @param string $date The date string for the oldest log we want to keep
   * @param array $working_logs list of working log files by date
   */
  public function removeOldLogs($date, $working_logs) {
    if (!empty($working_logs)) {
      foreach ($working_logs as $logdate => $files) {
        foreach ($files as $file) {
          if ((int) $logdate < (int) $date) {
            unlink($file);
          }
        }
      }
    }
  }

  /**
   * Both groom and return a distilled working payments log ready to be searched
   * for missing transaction data
   *
   * @param string $date The date of the log we want to grab
   *
   * @return string[]|false
   *   Full paths to all logs for the given date, or false
   *   if something went wrong.
   */
  protected function get_logs_by_date($date) {
    //Could be distilled already.
    //Could be either in .gz format in the archive
    //check for the distilled version first
    //check the local static cache to see if the file we want is available in distilled format.

    if (is_null($this->ready_files)) {
      $this->ready_files = $this->read_working_logs_dir();
    }

    $compressed_filenames = $this->get_compressed_log_file_names($date);
    $uncompressed_filenames = $this->get_uncompressed_log_file_names($date);
    $distilled_filenames = $this->get_working_log_file_names($date);
    $count = count($compressed_filenames);
    if (
      $count !== count($uncompressed_filenames) ||
      $count !== count($distilled_filenames)
    ) {
      throw new WMFException(
        WMFException::UNKNOWN,
        'Bad programmer! Get_X_log_file_names return inconsistent counts'
      );
    }

    // simple case: They're already ready, or none are ready
    // When we can have multiple patterns for a day, make sure we've got all of
    // them. If we just have one of two, we'll overwrite the existing one, but
    // that's OK.
    if (
      !is_null($this->ready_files) &&
      array_key_exists($date, $this->ready_files) &&
      count($this->ready_files[$date]) == $count
    ) {
      return $this->ready_files[$date];
    }

    // This date is not ready yet. Get the zipped versions from the archive,
    // unzip to the working directory, and distill.
    $full_distilled_paths = [];
    for ($i = 0; $i < $count; $i++) {
      $compressed_filename = $compressed_filenames[$i];
      $full_archive_path = $this->getLogArchiveDirectory() . '/' . $compressed_filename;
      $working_directory = $this->getWorkingLogDirectory();
      // Add files we want to make sure aren't there anymore when we're done here.
      $cleanup = [];
      if (file_exists($full_archive_path)) {
        $this->echo("Retrieving $full_archive_path");
        $cmd = "cp $full_archive_path " . $working_directory;
        exec(escapeshellcmd($cmd), $ret, $errorlevel);
        $full_compressed_path = $working_directory . '/' . $compressed_filename;
        if (!file_exists($full_compressed_path)) {
          $this->logError("FILE PROBLEM: Trying to get log archives, and something went wrong with $cmd", 'FILE_MOVE');
          return FALSE;
        }
        else {
          $cleanup[] = $full_compressed_path;
        }
        //uncompress
        $this->echo("Gunzipping $full_compressed_path");
        $cmd = "gunzip -f $full_compressed_path";
        exec(escapeshellcmd($cmd), $ret, $errorlevel);
        //now check to make sure the file you expect, actually exists
        $uncompressed_file = $uncompressed_filenames[$i];
        $full_uncompressed_path = $working_directory . '/' . $uncompressed_file;
        if (!file_exists($full_uncompressed_path)) {
          $this->logError("FILE PROBLEM: Something went wrong with uncompressing logs: $cmd : $full_uncompressed_path doesn't exist.", 'FILE_UNCOMPRESS');
        }
        else {
          $cleanup[] = $full_uncompressed_path;
        }

        //distill & cache locally
        $distilled_file = $distilled_filenames[$i];
        $full_distilled_path = $working_directory . $distilled_file;
        //Can't escape the hard-coded string we're grepping for, because it breaks terribly.
        $cmd = "grep '" . $this->get_log_distilling_grep_string() . "' " . escapeshellcmd($full_uncompressed_path) . " > " . escapeshellcmd($full_distilled_path);

        $this->echo($cmd);
        $ret = [];
        exec($cmd, $ret, $errorlevel);
        chmod($full_distilled_path, 0770);
        $this->ready_files[$date] = $full_distilled_path;

        //clean up
        if (!empty($cleanup)) {
          foreach ($cleanup as $deleteme) {
            if (file_exists($deleteme)) {
              unlink($deleteme);
            }
          }
        }
        $full_distilled_paths[] = $full_distilled_path;
      }
      else {
        //this happens if the archive file doesn't exist. Definitely not the end of the world, but we should probably log about it.
        $this->logError("Archive file $full_archive_path seems not to exist\n", 'MISSING_PAYMENTS_LOG');
      }
    }
    //return
    return $full_distilled_paths;
  }

  /**
   * Construct an array of all the distilled working logs we have in the working
   * directory.
   *
   * @return array
   *   Array of date => array of full paths to file for all
   *   distilled working logs
   */
  protected function read_working_logs_dir() {
    $working_logs = [];
    $working_dir = $this->getWorkingLogDirectory();
    //do the directory read and cache the results in the static
    if (!$handle = opendir($working_dir)) {
      throw new Exception(__FUNCTION__ . ": Can't open directory. We should have noticed earlier (in setup_required_directories) that this wasn't going to work. \n");
    }
    while (($file = readdir($handle)) !== FALSE) {
      $temp_date = FALSE;
      if (preg_match($this->regex_for_working_log(), $file)) {
        $full_path = $working_dir . '/' . $file;
        $temp_date = $this->get_working_log_file_date($file);
      }
      if (!$temp_date) {
        continue;
      }
      $working_logs[$temp_date][] = $full_path;
    }
    return $working_logs;
  }

  /**
   * Moves recon files to the completed directory. This should probably only be
   * done at the beginning of a run: If we're running in queue flood mode, we
   * don't know if the data will actually make it all the way in.
   *
   * @param string $file Full path to the file we want to move off
   *
   * @return boolean true on success, otherwise false
   */
  protected function move_completed_recon_file(string $file): bool {
    if (!$this->isMoveCompletedFile()) {
      // Generally in unit tests we want the files left unmoved.
      return TRUE;
    }
    return $this->moveFile($file, $this->getCompletedFilesDirectory(), TRUE);
  }

  /**
   * Move each file to completed, unless any batch it contributed to failed
   * total verification - in which case it's left in incoming so the next
   * run retries it, rather than being archived while its batch is stuck
   * unverified with nothing left to re-check it against.
   *
   * A batch we simply couldn't validate at all (no settlement/aggregate
   * row parsed for that currency) does not hold the file back - that's
   * expected for some payment files, and there's nothing a later run could
   * find to resolve it.
   *
   * @param string[] $files
   *
   * @return void
   */
  protected function completeEligibleFiles(array $files): void {
    $invalidBatches = $this->getInvalidBatches();
    foreach ($files as $file) {
      $fileBatchNames = array_keys($this->batches[$file] ?? []);
      $failedBatches = array_intersect($fileBatchNames, $invalidBatches);
      if ($failedBatches) {
        $this->echo("Not moving $file to completed - failed total verification for batch(es): " . implode(', ', $failedBatches));
        $this->filesHeldForVerificationFailure[] = $file;
        continue;
      }
      $this->move_completed_recon_file($file);
    }
  }

  /**
   * Make sure all the directories we need are there.
   *
   * @return boolean true on success, otherwise false
   */
  protected function setup_required_directories() {
    $directories = [
      'log_archive' => $this->getLogArchiveDirectory(),
      'recon' => $this->getIncomingFilesDirectory(),
      'log_working' => $this->getWorkingLogDirectory(),
    ];
    if ($this->isMoveCompletedFile()) {
      $directories['recon_completed'] = $this->getCompletedFilesDirectory();
    }

    foreach ($directories as $id => $dir) {
      if ($dir && !is_dir($dir)) {
        if ($id === 'log_archive' || $id === 'recon') {
          //already done. We don't want to try to create these, because required files come from here.
          $this->logError("Missing required directory $dir", 'MISSING_DIR_' . strtoupper($id));
          return FALSE;
        }

        if (!mkdir($dir, 0770)) {
          $this->logError("Missing and could not create required directory $dir", 'MISSING_DIR_' . strtoupper($id));
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * Get the payments log archive directory. Same across all gateways.
   *
   * @return string
   */
  protected function getLogArchiveDirectory() {
    return \Civi::settings()->get('wmf_audit_directory_payments_log');
  }

  /**
   * Check the database to see if we have already recorded the transactions
   * present in the recon files.
   *
   * @param array $transactions An array of transactions we have already parsed
   * out from the recon files.
   *
   * @return array|false
   *   An array of transactions that are not in the database
   *   already, or false if something goes wrong enough
   */
  protected function getMissingTransactions(array $transactions, string $file) {
    //go through the transactions and check to see if they're in civi
    $counter = $count = 0;
    $timer = microtime(true);
    $rowLimit = $this->get_runtime_options('row_limit') ?? 0;
    $offset = $this->get_runtime_options('row_offset') ?? 0;
    foreach ($transactions as $rowNumber => $transaction) {
      if ($offset && $rowNumber < $offset) {
        continue;
      }
      $isHitRowLimit = FALSE;
      try {
        // Intersperse any string to differentiate between (e.g.) main paypal account & fundraise up.
        $auditRecord = WMFAudit::audit(FALSE)
          ->setValues($transaction)
          ->setGatewayAccountString((string) $this->get_runtime_options('gateway_account'))
          ->setProcessSettlement($this->get_runtime_options('settle_mode'))
          ->setIsSaveSettlementTransaction($this->get_runtime_options('is_save_settlement_transaction'))
          ->execute()->single();
        $counter++;
        $count++;
        if (($this->get_runtime_options('progress_log_count') ?: 100000) === $counter) {
          $this->echo('Get missing progress : ' . $count . '   seconds taken ' . (microtime(true) - $timer) . '    number of missing found : ' . (count($this->missingTransactions['main'] ?? []) + count($this->missingTransactions['negative'] ?? [])));
          $counter = 0;
          $timer = microtime(true);
        }

        $this->recordStatistic($auditRecord, $file);

        $messageType = $auditRecord['message']['type'] ?? NULL;
        $isHitRowLimit = ($rowLimit && $count === $rowLimit);
        if ($auditRecord['is_missing']) {

          if (!$isHitRowLimit && ($messageType === 'fee' || $messageType === 'adjustment')) {
            // I went back and forth on pushing this into the queue consumer.
            // These are super low volume and it felt like a contortion to get the DonationQueueConsumer
            // to handle them.
            Contribution::save(FALSE)
              ->addRecord([
                'total_amount' => 0,
                'net_amount' => $auditRecord['message']['settled_fee_amount'],
                'fee_amount' => -$auditRecord['message']['settled_fee_amount'],
                'contribution_settlement.settled_fee_amount' => $auditRecord['message']['settled_fee_amount'],
                'source' => $auditRecord['message']['settlement_batch_reference'] . ' fee ' . -$auditRecord['message']['settled_fee_amount'],
                // We record this fee transaction against the gateway contact.
                'contact_id' => \Civi\WMFHelper\Contact::getGatewayContactID(),
                // fee is unique within a batch but description might be date specific.
                'trxn_id' => strtoupper($auditRecord['message']['audit_file_gateway']) . ' ' . $auditRecord['message']['gateway_txn_id'],
                'contribution_extra.gateway' => $auditRecord['message']['audit_file_gateway'],
                'contribution_extra.gateway_txn_id' => $auditRecord['message']['gateway_txn_id'],
                'receive_date' => '@' . $auditRecord['message']['settled_date'],
                'contribution_settlement.settlement_batch_reference' => $auditRecord['message']['settlement_batch_reference'],
                'contribution_settlement.settlement_date' => '@' . $auditRecord['message']['settled_date'],
                'contribution_settlement.settlement_currency' => $auditRecord['message']['settled_currency'],
                'financial_type_id:name' => ($messageType === 'adjustment') ? 'Adjustment': 'Cash',
                'contribution_status_id:name' => ($messageType === 'adjustment') ? 'adjustment': 'Completed',
                'payment_instrument_id:name' => 'Cash',
                'Gift_Data.Channel' => 'Gateway Fee',
              ])->setMatch(['trxn_id'])->execute();
            continue;
          }

          if (!$isHitRowLimit && $messageType === 'aggregate') {
            // These are totals - we track them in recordStatistic but then discard.
            continue;
          }

          if ($this->isForceCreateTarget($auditRecord)) {
            $this->forceCreateDonation($auditRecord['message']);
            $this->statistics[$file]['total_queued_from_transaction_log']++;
            $this->echo('F');
          }
          elseif ($this->isQueueableWithoutLogLookup($auditRecord)) {
            $this->queueMissingAuditMessage($auditRecord['message']);
            $this->statistics[$file]['total_queued_from_transaction_log']++;
            $this->echo('%');
          }
          elseif ($this->isUnrebuildableDonation($auditRecord)) {
            $this->queueUnrebuildableDonation($auditRecord['message']);
            $this->statistics[$file]['total_queued_from_transaction_log']++;
            $this->echo('+');
          }
          else {
            $key = $auditRecord['is_negative'] ? 'negative' : 'main';
            $this->missingTransactions[$key][] = $auditRecord['message'];
          }
          if ($this->get_runtime_options('is_stop_on_first_missing')) {
            \Civi::log('wmf')->info('stopping on first missing', $auditRecord + ['transaction' => $transaction]);
            break;
          }
        }
      }
      catch (\Throwable $e) {
        // Don't let one bad row stop the rest of this file's rows from
        // being processed - but the file itself is now a clear problem,
        // so it must not be archived to completed this run.
        $this->filesWithProcessingErrors[$file] = TRUE;
        \Civi::log('wmf')->error('Error processing row {row_number} of {file}: {message}', [
          'row_number' => $rowNumber,
          'file' => $file,
          'message' => $e->getMessage(),
        ]);
        continue;
      }
      if ($isHitRowLimit) {
        break;
      }
    }

    $this->echo('Transactions');
    $this->echoFileSummaryRow($file, 'main');
    $this->echoFileSummaryRow($file, 'refund');
    $this->echoFileSummaryRow($file, 'cancel');
    $this->echoFileSummaryRow($file, 'chargeback');
    $this->echoFileSummaryRow($file, 'reversal');

    return $this->statistics[$file]['total_missing'];
  }

  private function recordStatistic(array $auditRecord, string $file): void {
    $fileStatistics = &$this->statistics[$file];
    $paymentMethod = $auditRecord['payment_method'];
    $transaction = $auditRecord['message'];
    $type = $auditRecord['audit_message_type'];
    if ($type === 'aggregate') {
      $this->totals[$file][$transaction['settlement_batch_reference']][$transaction['settled_currency']] ??= Money::zero($transaction['settled_currency']);
      $this->totals[$file][$transaction['settlement_batch_reference']][$transaction['settled_currency']] = $this->totals[$file][$transaction['settlement_batch_reference']][$transaction['settled_currency']]->plus($transaction['settled_total_amount'], RoundingMode::HalfUp);
      $this->setBatchValue($file, $transaction['settlement_batch_reference'], $transaction, ['settlement_date' => date('Ymd', $transaction['settled_date'])]);
      return;
    }
    if (isset($transaction['audit_file_gateway']) && !empty($transaction['settlement_batch_reference'])) {
      $this->addToBatch($transaction, $file);
    }
    if (!isset($fileStatistics[$type]['by_payment'][$paymentMethod])) {
      $fileStatistics[$type]['by_payment'][$paymentMethod] = ['missing' => 0, 'found' => 0];
    }
    if ($auditRecord['is_missing']) {
      $fileStatistics[$type]['missing']++;
      $fileStatistics['total_missing']++;
      $fileStatistics[$type]['total']++;
      $fileStatistics[$type]['by_payment'][$paymentMethod]['missing']++;
      $this->statistics['total_missing']++;
      if ($auditRecord['is_negative']) {
        $fileStatistics['missing_negative']++;
      }
      else {
        $fileStatistics['missing_main']++;
      }
    }
    else {
      if (!isset($fileStatistics[$type]['found'])) {
        $this->logError('key found not present for type ' . $type, 'DATA_WEIRD');
      }
      $fileStatistics[$type]['found']++;
      $fileStatistics[$type]['total']++;
      $fileStatistics[$type]['by_payment'][$paymentMethod]['found']++;
    }
  }

  /**
   * Returns supplemental data for the relevant order id from the specified
   * payments log, if there is any in there. This is the only sure place we can
   * catch data we didn't save, as we're basically grepping for the exact data
   * we sent to the gateway. It should be noted that this function makes no
   * attempt to normalize the data. If this log doesn't contain data for the
   * order_id in question, return false.
   *
   * @param string $order_id The order id (transaction id) of the missing
   *   payment
   * @param string[] $logs The full paths to the log we want to search
   * @param $audit_data array the data from the audit file.
   *
   * @return array|bool
   *   The data we sent to the gateway for that order id, or
   *   false if we can't find it there.
   */
  protected function get_log_data_by_order_id($order_id, $logs, $audit_data) {
    if (!$order_id) {
      return FALSE;
    }

    // grep in all of the date's files at once
    $logPaths = implode(' ', $logs);
    // -h means don't print the file name prefix when grepping multiple files
    $cmd = 'grep -h \'' . $this->get_log_line_grep_string($order_id) . '\' ' . $logPaths;

    $ret = [];
    exec($cmd, $ret, $errorlevel);

    if (count($ret) > 0) {
      //In this wonderful new world, we only expect one line.
      if (count($ret) > 1) {
        $this->echo("Odd: More than one logline returned for $order_id. Investigation Required.");
      }
      $raw_data = [];

      // Get a log line that is consistent with the data from the audit file
      // Count backwards, because we used to only take the last one.
      foreach (array_reverse($ret) as $line) {
        // $linedata for *everything* from payments goes Month, day, time, box, bucket, CTID:OID, absolute madness with lots of unpredictable spaces.
        // Hack: logs space-pad single digit days, so we collapse all repeated spaces
        $unspaced = preg_replace('/ +/', ' ', $line);
        $linedata = explode(' ', $unspaced);
        $contribution_id = explode(':', $linedata[5]);
        $contribution_id = $contribution_id[0];

        $raw_data = $this->parse_log_line($line);

        if (empty($raw_data)) {
          $this->logError(
            "We found a transaction in the logs for $order_id, but there's nothing left after we tried to grab its data. Investigation required.",
            'DATA_WEIRD'
          );
        }
        else {
          if ($this->check_consistency($raw_data, $audit_data)) {
            $raw_data['contribution_tracking_id'] = $contribution_id;
            return $raw_data;
          }
        }
      }
      // We have log data, but nothing matches. This is too weird.
      throw new WMFException(
        WMFException::DATA_INCONSISTENT,
        'Inconsistent data. Skipping the following: ' . print_r($audit_data, TRUE) . "\n" . print_r($raw_data, TRUE)
      );
    }
    //no big deal, it just wasn't there. This will happen most of the time.
    return FALSE;
  }

  /**
   * @param $file
   * @param string $statistic
   *
   * @return mixed
   */
  public function getFileStatistic($file, string $statistic) {
    return $this->statistics[$file][$statistic];
  }

  /**
   * @param string $name
   */
  protected function startTiming(string $name): void {
    $this->echo('Starting process: ' . $name);
    $this->timings[$name]['start'] = microtime(TRUE);
  }

  protected function stopTiming(string $name): float {
    $this->timings[$name]['stop'] = microtime(TRUE);
    return $this->timings[$name]['stop'] - $this->timings[$name]['start'];
  }

  /**
   * Output the statistics for this type of transaction.
   *
   * @param string $file
   * @param string $type
   *
   * @return void
   */
  public function echoFileSummaryRow(string $file, string $type): void {
    $fileStatistics = $this->statistics[$file][$type];
    $foundByType = $missingByType = [];
    foreach ($fileStatistics['by_payment'] as $paymentType => $number) {
      if ($number['found']) {
        $foundByType[] = $paymentType . ': ' . $number['found'];
      }
      if ($number['missing']) {
        $missingByType[] = $paymentType . ': ' . $number['missing'];
      }
    }
    $foundByTypeString = $foundByType ? '(' . implode(',', $foundByType) . ')' : '';
    $missingByTypeString = $missingByType ? '(' . implode(',', $missingByType) . ')' : '';
    $this->echo($type . "|  total : {$fileStatistics['total']}    | found : {$fileStatistics['found']}  $foundByTypeString     | missing: {$fileStatistics['missing']} $missingByTypeString");
  }

  /**
   * @return array
   */
  public function getMissingDonations(): array {
    return $this->missingTransactions['main'] ?? [];
  }

  /**
   * Files withheld from move_completed_recon_file() this run because a
   * batch they contributed to failed total verification.
   *
   * @return string[]
   */
  public function getFilesHeldForVerificationFailure(): array {
    return $this->filesHeldForVerificationFailure;
  }

  /**
   * Files where a row, or the file as a whole, threw while being
   * processed this run.
   *
   * @return string[]
   */
  public function getFilesWithProcessingErrors(): array {
    return array_keys($this->filesWithProcessingErrors);
  }

  /**
   * @return array
   */
  public function getMissingReversals(): array {
    return $this->missingTransactions['negative'] ?? [];
  }

  /**
   * @param 'donation'|'reversal' $type
   *
   * @return array
   * @throws \Exception
   */
  public function getMissingByDate(): array {
    $missingByDate = [];
    foreach ($this->getMissingDonations() as $record) {
      $missingByDate[$this->get_record_human_date($record)][] = $record;
    }
    return $missingByDate;
  }

  /**
   * @param array $transaction
   * @return void
   */
  protected function addToBatch(array $transaction, string $file): void {
    $batchName = $transaction['settlement_batch_reference'];
    $this->ensureBatchExists($file, $batchName, $transaction);

    $this->batches[$file][$batchName]['transaction_count']++;
    if (!isset($transaction['settled_total_amount'])) {
      \Civi::log('wmf')->warning('missing total_amount for {transaction}', ['transaction' => $transaction]);
    }
    else {
      $this->batches[$file][$batchName]['settled_total_amount'] = $this->batches[$file][$batchName]['settled_total_amount']->plus($transaction['settled_total_amount'], RoundingMode::HalfUp);
      if ($transaction['settled_total_amount'] < 0) {
        $this->batches[$file][$batchName]['settled_reversal_amount'] = $this->batches[$file][$batchName]['settled_reversal_amount']->plus($transaction['settled_total_amount'], RoundingMode::HalfUp);
      }
      else {
        $this->batches[$file][$batchName]['settled_donation_amount'] = $this->batches[$file][$batchName]['settled_donation_amount']->plus($transaction['settled_total_amount'], RoundingMode::HalfUp);
      }
    }
    // These will be wrong if they are not set right - but that is OK for now as it will highlight
    // where the gaps are and it is informational.
    $this->batches[$file][$batchName]['settled_fee_amount'] = $this->batches[$file][$batchName]['settled_fee_amount']->plus($transaction['settled_fee_amount'] ?? 0, RoundingMode::HalfUp);
    $this->batches[$file][$batchName]['settled_net_amount'] = $this->batches[$file][$batchName]['settled_net_amount']->plus($transaction['settled_net_amount'] ?? 0, RoundingMode::HalfUp);
  }

  /**
   * @param mixed $contributionTrackingId
   * @param array $record
   * @return array
   * @throws \SmashPig\Core\ConfigurationKeyException
   * @throws \SmashPig\Core\DataStores\DataStoreException
   */
  public function createContributionTracking(mixed $contributionTrackingId, string $paymentMethod, ?int $timestamp, ?string $language, ?string $country): array{
    $this->logError("Missing Contribution Tracking data. Supposed ID='$contributionTrackingId'", 'DATA_INCOMPLETE');
    $fallbackContributionTrackingData = [
      'id' => $contributionTrackingId,
      'utm_medium' => 'audit',
      'utm_source' => "audit..$paymentMethod",
      'payment_method' => $paymentMethod,
      'tracking_date' => date('Y-m-d H:i:s', $timestamp ?? time()),
      'language' => $language,
      'country' => $country,
    ];
    QueueWrapper::push('contribution-tracking', $fallbackContributionTrackingData);
    $fallbackContributionTrackingData['date'] = $timestamp;
    $fallbackContributionTrackingData['utm_payment_method'] = $paymentMethod;
    foreach (['language', 'ts', 'id', 'payment_method'] as $unsetme) {
      unset($fallbackContributionTrackingData[$unsetme]);
    }
    return $fallbackContributionTrackingData;
  }

  /**
   * @return bool
   */
  public function isMoveCompletedFile(): bool {
    return $this->get_runtime_options('is_move_completed_file');
  }

  protected function parse_json_log_line($line) {
    $matches = [];
    if (!preg_match('/[^{]*([{].*)/', $line, $matches)) {
      throw new WMFException(
        WMFException::MISSING_MANDATORY_DATA,
        "JSON data not found in $line"
      );
    }
    $log_data = json_decode($matches[1], TRUE);
    if (!$log_data) {
      throw new WMFException(
        WMFException::MISSING_MANDATORY_DATA,
        "Could not parse JSON data in $line"
      );
    }
    // Filter field names
    $filter = [
      'gross',
      'city',
      'country',
      'currency',
      'email',
      'first_name',
      'frequency_interval',
      'frequency_unit',
      'gateway',
      'gateway_account',
      'gross',
      'language',
      'last_name',
      'payment_method',
      'payment_submethod',
      'postal_code',
      'recurring',
      'recurring_payment_token',
      'state_province',
      'street_address',
      'user_ip',
      'utm_campaign',
      'utm_medium',
      'utm_source',
      'opt_in',
    ];
    $filtered = [];
    foreach ($filter as $fieldName) {
      if (isset($log_data[$fieldName])) {
        $filtered[$fieldName] = $log_data[$fieldName];
      }
    }
    return $filtered;
  }

  /**
   * Parse single reconciliation file.
   *
   * @param string $originalFilePath Absolute location of the recon file you want to parse
   *
   * @return array An array of date loaded from the reconciliation file.
   */
  protected function parseReconciliationFile(string $originalFilePath): array {
    $filePath = $this->decompressFileIfCompressed($originalFilePath);
    $fileName = basename($filePath);
    $this->startTiming("Parsing $fileName");
    $records = [];

    if ($this instanceof MultipleFileTypeParser) {
      $this->setFilePath($filePath);
    }
    $recon_parser = $this->get_audit_parser();

    try {
      $records = $recon_parser->parseFile($filePath);
    }
    catch (\OutOfBoundsException $e) {
      $this->logError(
        "Data issue in audit file "
        . "processing $originalFilePath: \"{$e->getMessage()}\"",
        'RECON_PARSE_ERROR',
        $e->getMessage(),
        ['file_path' => $originalFilePath, 'file_name' => $fileName],
      );
    }
    catch (\Exception $e) {
      $this->logError(
        "Something went amiss with the recon parser while "
        . "processing $originalFilePath: \"{$e->getMessage()}\"",
        'RECON_PARSE_ERROR',
        '',
        ['file_path' => $originalFilePath, 'file_name' => $fileName],
      );
    }

    $time = $this->stopTiming("Parsing $fileName");
    $this->echo(count($records) . " results found in $time seconds\n");

    $this->statistics[$fileName] = [
      'missing_negative' => 0,
      'missing_main' => 0,
      'total_missing' => 0,
      'total_queued_from_transaction_log' => 0,
      'total_records' => count($records),
    ];
    $types = [
      'main',
      'cancel',
      'chargeback',
      'chargeback_reversed',
      'refund_reversed',
      'refund',
      'fee',
      'reversal',
      'reversal_reversed',
      'adjustment',
    ];

    foreach ($types as $type) {
      $this->statistics[$fileName][$type] = ['found' => 0, 'missing' => 0, 'total' => 0, 'by_payment' => []];
    }
    $this->statistics[$fileName]['total_records'] = count($records);
    $this->statistics['total_records'] += $this->statistics[$fileName]['total_records'];
    return [$records, $fileName];
  }

  /**
   * Send the message in $body to appropriate message queues.
   *
   * @param array $body An array representing the transaction we're trying to
   * send.
   * @param string $type The type of transaction. 'main'|'negative'|'recurring'.
   *
   * @throws \Exception
   */
  protected function send_queue_message($body, $type) {
    static $isFirstHere = TRUE;
    if ($isFirstHere) {
      \Civi::log('wmf')->info("Queued missing contribution {gateway} and gateway_txn_id {gateway_txn_id}\n", [
        'gateway' => $body['gateway'],
        'gateway_txn_id' => $body['gateway_txn_id'] ?? NULL,
        'backend_processor' => $body['backend_processor'] ?? NULL,
        'backend_txn_id' => $body['backend_txn_id'] ?? NULL,
        'contribution_tracking_id' => $body['contribution_tracking_id'] ?? NULL,
        'invoice_id' => $body['invoice_id'] ?? NULL,
      ]);
      $isFirstHere = FALSE;
    }
    $queueNames = [
      'main' => 'donations',
      'negative' => 'refund',
      'recurring' => 'recurring',
      'recurring-modify' => 'recurring-modify',
    ];

    if (!array_key_exists($type, $queueNames)) {
      throw new \Exception(__FUNCTION__ . ": Unhandled message type '$type'");
    }

    QueueWrapper::push($queueNames[$type], $body, TRUE);
  }

  /**
   * Returns today's date string value
   *
   * @return int Today's date in the format yyyymmdd.
   */
  private function wmf_common_date_get_today_string() {
    $timestamp = time();
    return $this->wmf_common_date_format_string($timestamp);
  }

  /**
   * Get an array of all the valid dates between $start(exclusive) and
   * $end(inclusive)
   *
   * @param int $start Date string in the format yyyymmdd
   * @param int $end Date string in the format yyyymmdd
   *
   * @return array all date strings between the $start and $end values
   */
  private function wmf_common_date_get_date_gap($start, $end) {
    $startdate = date_create_from_format('Ymd', (string) $start);
    $enddate = date_create_from_format('Ymd', (string) $end);

    $next = $startdate;
    $interval = new \DateInterval('P1D');
    $ret = [];
    while ($next < $enddate) {
      $next = date_add($next, $interval);
      $ret[] = $this->wmf_common_date_format_string($next);
    }
    return $ret;
  }

  /**
   * Converts various kinds of dates to our favorite string format.
   *
   * @param mixed $date An integer in ***timestamp*** format, or a DateTime
   *   object.
   *
   * @return string The date in the format yyyymmdd.
   */
  private function wmf_common_date_format_string($date) {
    if (is_numeric($date)) {
      return date('Ymd', $date);
    }
    elseif (is_object($date)) {
      return date_format($date, 'Ymd');
    }
  }

  /**
   * Adds a number of days to a specified date
   *
   * @param string $date Date in a format that date_create recognizes.
   * @param int $add Number of days to add
   *
   * @return string|false Date in 'Ymd'
   */
  private function dateAddDays($date, $add) {
    $date = date_create($date);
    date_add($date, date_interval_create_from_date_string("$add days"));

    return date_format($date, 'Ymd');
  }

  public function getBatchInformation(): array {
    if ($this->get_runtime_options('is_stop_on_first_missing')) {
      return [];
    }
    // Start with the valid batches & add in any other batches, if not present in valid batches.
    $batches = $this->getValidBatches();
    foreach ($this->batches as $fileBatches) {
      $batches += $fileBatches;
    }
    return array_values($batches);
  }

  private function moveToNextFriday($dateString): string {
    $date = new \DateTime($dateString);
    // Check if the current day is already Friday
    if ((int) $date->format('N') !== 5) {
      // Modify to next Friday
      $date->modify('next Friday');
    }
    return $date->format('Ymd');
  }

  /**
   * Batches whose settled total mismatched their declared total.
   *
   * This deliberately excludes batches we simply couldn't validate at all
   * (no settlement/aggregate row parsed for that currency) - that's
   * expected for some payment files and is not a real verification
   * failure, so it must not hold a file back from being archived.
   *
   * @return string[]
   */
  public function getInvalidBatches(): array {
    $this->getValidBatches();
    return array_keys($this->invalidBatches);
  }

  public function getValidBatches(): array {
    if ($this->validBatches !== NULL) {
      return $this->validBatches;
    }
    $validBatches = [];
    foreach ($this->batches as $fileName => $fileBatches) {
      foreach ($fileBatches as $batchName => $batch) {
        if (empty($this->totals[$fileName][$batchName][$batch['settlement_currency']])
          && !empty($this->totals[$fileName]) && $batch['settled_net_amount']->isZero()
        ) {
          // A settlement file has no payout row for a currency that nets to zero
          // (e.g. a batch that is just chargebacks can't do a negative payment - here we see a ReserveAdjustment instead).
          $this->totals[$fileName][$batchName][$batch['settlement_currency']] = Money::zero($batch['settlement_currency']);
        }
        if (empty($this->totals[$fileName][$batchName][$batch['settlement_currency']])) {
          \Civi::log('wmf')->info("Unable to validate batch for {currency} - settlement row not parsed. This is expected for payment files", [
            'currency' => $batch['settlement_currency'],
          ]);
          continue;
        }
        $currency = $batch['settlement_currency'];
        /** @var Money $expectedAmount */
        $expectedAmount = $this->totals[$fileName][$batchName][$currency];
        /** @var Money $settledNetAmount */
        $settledNetAmount = $batch['settled_net_amount'];
        if ($expectedAmount->compareTo($settledNetAmount) === 0) {
          if ($batch['settlement_gateway'] === 'adyen'
            && strtotime($batch['settlement_date']) < strtotime(self::ADYEN_DAILY_SETTLEMENT_START)) {
            $batch['settlement_date'] = $this->moveToNextFriday($batch['settlement_date']);
          }
          $batch['status_id:name'] = 'total_verified';
          $batch['last_successful_total_verification_date'] = date('Y-m-d H:i:s');
          $validBatches[$batchName] = $batch;
        }
        else {
          $this->invalidBatches[$batchName] = TRUE;
          $difference = $expectedAmount->minus($settledNetAmount, RoundingMode::HalfUp)->getAmount();
          // A partial parse (offset / row limit) can't total correctly so don't alert.
          $isPartialParse = $this->get_runtime_options('row_offset') || $this->get_runtime_options('row_limit');
          \Civi::log('wmf')->log($isPartialParse ? 'info' : 'alert', 'Batch total mismatch. {currency} is out by {difference}. Expected {expected} vs Actual {actual}', [
            'subject' => $batchName . ' batch total mismatch of ' . $difference,
            'difference' => $difference,
            'expected' => $expectedAmount->getAmount(),
            'actual' => $settledNetAmount->getAmount(),
            'currency' => $currency,
            'batch' => $batchName,
            'file' => $fileName,
          ]);
        }
      }
    }
    $this->validBatches = $validBatches;
    return $validBatches;
  }

  /**
   * @param string $file
   *
   * @return string
   */
  public function decompressFileIfCompressed(string $file): string {
    $output = $returnCode = NULL;
    // If gzipped, decompress in-place and delete the .gz
    if (str_ends_with($file, '.gz')) {
      $unzippedFile = substr($file, 0, -3);

      $command = sprintf(
        'gzip -d %s',
        escapeshellarg($file)
      );

      exec($command, $output, $returnCode);

      if ($returnCode !== 0 || !file_exists($unzippedFile)) {
        $this->logError("Failed to decompress $file", 'FILE_GUNZIP');
      }
      // switch to decompressed file
      $file = $unzippedFile;
    }
    return $file;
  }

  /**
   * Is the information adequate to queue without attempting any log diving.
   *
   * Ideally this would always be true as we have deprecated looking in the log files.
   *
   * @param array $auditRecord
   *
   * @return bool
   */
  protected function isQueueableWithoutLogLookup(array $auditRecord): bool {
    return !$auditRecord['is_negative'] && !empty($auditRecord['message']['transaction_details']);
  }

  /**
   * Is this a donation with no order id at all, that we know can never be
   * found by searching the payments logs (for example an unsolicited
   * donation made directly via the gateway's own 'send money' style
   * feature, which never came through our normal checkout flow).
   *
   * Defaults to FALSE - gateways need to opt in, since for most gateways a
   * missing order id on a main donation is unexpected and we would rather
   * leave it for makemissing mode / manual review than auto-create it.
   *
   * @param array $auditRecord
   *
   * @return bool
   */
  protected function isUnrebuildableDonation(array $auditRecord): bool {
    return FALSE;
  }

  /**
   * Queue a donation that can never be rebuilt from the payments logs.
   *
   * @see isUnrebuildableDonation()
   *
   * @param array $message
   *
   * @return void
   * @throws \CRM_Core_Exception
   */
  protected function queueUnrebuildableDonation(array $message): void {
    if (empty($message['contribution_tracking_id'])) {
      $message = array_merge($message, $this->makeContributionTrackingData($message));
    }
    $sendMe = $this->normalize_partial($message);
    unset($sendMe['transaction_details']);
    $this->send_queue_message($sendMe, 'main');
  }

  /**
   * Does this missing transaction match --forceCreateReference?
   *
   * Checked against gateway_txn_id, backend_processor_txn_id, or
   * payment_orchestrator_reconciliation_id - whichever the operator has on
   * hand. Excludes negatives; this is for resurrecting a missing donation,
   * not actioning a refund/chargeback.
   *
   * @param array $auditRecord
   *
   * @return bool
   */
  protected function isForceCreateTarget(array $auditRecord): bool {
    $forceCreateReference = $this->get_runtime_options('force_create_reference');
    if (!$forceCreateReference || $auditRecord['is_negative']) {
      return FALSE;
    }
    $message = $auditRecord['message'];
    foreach (['gateway_txn_id', 'backend_processor_txn_id', 'payment_orchestrator_reconciliation_id'] as $field) {
      if (($message[$field] ?? NULL) === $forceCreateReference) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Force-create a donation matched by --forceCreateReference, skipping the
   * payments-log lookup - an operator has already confirmed this specific
   * record by hand.
   *
   * Still gets the normal smash-pig source fields, with the source name
   * suffixed so the resulting contribution is easy to find later.
   *
   * @param array $message
   *
   * @return void
   * @throws \CRM_Core_Exception
   */
  protected function forceCreateDonation(array $message): void {
    $this->echo("Force-creating donation for {$this->get_runtime_options('force_create_reference')}");
    if (empty($message['contribution_tracking_id'])) {
      $message = array_merge($message, $this->makeContributionTrackingData($message));
    }
    $sendMe = $this->normalize_partial($message);
    unset($sendMe['transaction_details']);
    \CRM_SmashPig_ContextWrapper::setMessageSource('audit', $this->name . ' Recon Auditor - forced incomplete donation');
    $this->send_queue_message($sendMe, 'main');
  }

  /**
   * Send the missing audit message to the appropriate queue.
   *
   * @param array $message
   *
   * @return void
   * @throws \CRM_Core_Exception
   * @throws \SmashPig\Core\ConfigurationKeyException
   * @throws \SmashPig\Core\DataStores\DataStoreException
   */
  protected function queueMissingAuditMessage(array $message): void {
    $fullRecord = $this->merge_data($message['transaction_details']['message'], $message);
    if ($this->get_runtime_options('gateway_account')) {
      // So for fundraise up this would be passed in as part of the audit job and this would be
      // more reliable that the contribution tracking record...
      $fullRecord['gateway_account'] = $this->get_runtime_options('gateway_account');
    }
    if (empty($fullRecord['contribution_tracking']) && !empty($fullRecord['contribution_tracking_id'])) {
      $result = ContributionTracking::get(FALSE)
        ->addWhere('id', '=', $fullRecord['contribution_tracking_id'])
        ->execute()
        ->first();
      if (!$result) {
        $this->createContributionTracking($fullRecord['contribution_tracking_id'], $fullRecord['payment_method'] ?? '', $fullRecord['date'] ?? NULL, $fullRecord['language'] ?? NULL, $fullRecord['country'] ?? NULL);
      }
    }
    unset($fullRecord['transaction_details'], $fullRecord['contribution_tracking']);
    $this->send_queue_message($fullRecord, 'main');
  }

  /**
   * @param string $file
   * @param string $batchName
   * @param array $transaction
   *
   * @return void
   */
  public function ensureBatchExists(string $file, string $batchName, array $transaction): void {
    if (!isset($this->batches[$file][$batchName])) {
      $this->batches[$file][$batchName] = [
        'transaction_count' => 0,
        'settled_total_amount' => Money::zero($transaction['settled_currency']),
        'settled_fee_amount' => Money::zero($transaction['settled_currency']),
        'settled_net_amount' => Money::zero($transaction['settled_currency']),
        'settled_reversal_amount' => Money::zero($transaction['settled_currency']),
        'settled_donation_amount' => Money::zero($transaction['settled_currency']),
        'settlement_currency' => $transaction['settled_currency'],
        'settlement_date' => date('Ymd', $transaction['settled_date']),
        'settlement_batch_reference' => $batchName,
        'settlement_gateway' => $transaction['audit_file_gateway'],
        'status_id:name' => 'Open',
      ];
    }
  }

  /**
   * @param string $file
   * @param string $batchName
   * @param array $transaction
   * @param array $values
   *
   * @return void
   */
  public function setBatchValue(string $file, string $batchName, array $transaction, array $values): void {
    $this->ensureBatchExists($file, $batchName, $transaction);
    $this->batches[$file][$batchName] = $values + $this->batches[$file][$batchName];
  }

  /**
   * Audit files (full paths, incoming & completed) for a settlement batch.
   *
   * Gateways opt in by overriding this - the default empty array means 'no file lookup for this gateway yet'.
   *
   * @param string $batchName e.g. paypal_20261120_USD
   *
   * @return array{primary?: string[], other?: string[]}
   *   primary - the files the batch's expected totals were built from;
   *   other - where a stray transaction might really belong (e.g. neighbouring days, PayPal TRR vs STL).
   */
  public function getFilesForSettlementBatch(string $batchName): array {
    return [];
  }

  /**
   * Parse an audit file with the gateway's SmashPig parser - the same parse the batch's expected totals came from.
   *
   * @param string $path may be gzipped
   *
   * @return array
   */
  public function parseFileForDiagnosis(string $path): array {
    // fopen in the SmashPig parsers handles the zlib wrapper, so .gz files need no temp copy.
    return $this->get_audit_parser()->parseFile(str_ends_with($path, '.gz') ? 'compress.zlib://' . $path : $path);
  }

  /**
   * Copy matching incoming/completed audit files to the ignored directory with emails redacted.
   *
   * Each email becomes donor_<hash>@example.org. The hash is salted per call, so rows for one
   * donor still correlate but the tokens can't be matched against known emails.
   *
   * @param string $pattern file name or glob (SQL-style % is accepted as *)
   *
   * @return array{source: string, redacted: string, possible_remaining_emails: int}[]
   *   possible_remaining_emails - lines still containing an @, to check by hand before sharing.
   * @throws \CRM_Core_Exception
   */
  public function redactAuditFiles(string $pattern): array {
    if (str_contains($pattern, '/')) {
      throw new \CRM_Core_Exception('File pattern may not contain a directory');
    }
    $pattern = str_replace('%', '*', $pattern);
    $directory = $this->getIgnoredFilesDirectory();
    if (!is_dir($directory) && !mkdir($directory, 0770, TRUE)) {
      throw new \CRM_Core_Exception("Could not make $directory");
    }
    $salt = random_bytes(32);
    $results = [];
    foreach ($this->findAuditFiles([$pattern, $pattern . '.gz']) as $file) {
      $target = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'redacted_' . preg_replace('/\.gz$/', '', basename($file));
      // gzopen reads uncompressed files too.
      $input = gzopen($file, 'r');
      $output = fopen($target, 'w');
      if (!$input || !$output) {
        throw new \CRM_Core_Exception("Could not redact $file to $target");
      }
      $possibleRemainingEmails = 0;
      while (($line = gzgets($input)) !== FALSE) {
        // No dot required after the @ - invalid emails like bob@example still identify donors.
        $line = preg_replace_callback('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*/', fn($match) => 'donor_' . substr(hash('sha256', $salt . mb_strtolower($match[0])), 0, 12) . '@example.org', $line);
        if (str_contains(preg_replace('/donor_[0-9a-f]{12}@example\.org/', '', $line), '@')) {
          $possibleRemainingEmails++;
        }
        fwrite($output, $line);
      }
      gzclose($input);
      fclose($output);
      $results[] = ['source' => $file, 'redacted' => $target, 'possible_remaining_emails' => $possibleRemainingEmails];
    }
    return $results;
  }

  /**
   * Glob the incoming & completed directories for files matching any of the patterns.
   *
   * @param string[] $patterns
   *
   * @return string[]
   */
  protected function findAuditFiles(array $patterns): array {
    $files = [];
    $incoming = rtrim($this->getIncomingFilesDirectory(), DIRECTORY_SEPARATOR);
    foreach ([$incoming, rtrim(str_replace('incoming', 'completed', $incoming), DIRECTORY_SEPARATOR)] as $directory) {
      foreach ($patterns as $pattern) {
        foreach (glob($directory . DIRECTORY_SEPARATOR . $pattern) ?: [] as $file) {
          $files[basename($file)] = $file;
        }
      }
    }
    ksort($files);
    return array_values($files);
  }

}
