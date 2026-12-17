<?php

namespace Civi\WMFBatch;

use Civi\Api4\FinanceIntegration;
use Civi\FinanceIntegration\JournalMismatchException;

/**
 * Work out where a settlement batch is in exporting its journals to Intacct.
 *
 * The state comes from the batch's files, its confirmed journals
 * (BatchJournal) & what Intacct holds - not from the batch status.
 *
 * @see https://wikitech.wikimedia.org/wiki/Fundraising/Data_and_flow/Intacct
 */
class BatchState {

  /**
   * No files - or final files from before drafts, with no remote identifier.
   */
  public const INITIAL = 'initial';

  /**
   * No files, but a remote identifier is recorded.
   */
  public const ORPHANED_REMOTE_ID = 'orphaned_remote_id';

  /**
   * Draft files, & Intacct has no journal for the batch.
   */
  public const DRAFTED = 'drafted';

  /**
   * Draft files, & Intacct has the journal with matching totals - the run
   * that pushed it stopped before finalising.
   */
  public const HUNG = 'hung';

  /**
   * Final files & every journal confirmed.
   */
  public const EXPORTED = 'finalised_exported';

  /**
   * Final files & only some journals confirmed.
   */
  public const PARTIALLY_EXPORTED = 'finalised_partially_exported';

  /**
   * Final files that no longer validate, or drafts whose totals differ from
   * the journal Intacct holds.
   */
  public const BROKEN = 'broken';

  private array $batch;

  private JournalGenerator $journalGenerator;

  private string $explanation = '';

  public function __construct(array $batch, JournalGenerator $journalGenerator) {
    $this->batch = $batch;
    $this->journalGenerator = $journalGenerator;
  }

  /**
   * @param bool $isValid
   *   Whether the batch validates (see BatchValidator).
   *
   * @throws \CRM_Core_Exception
   *   If Intacct can't be checked for a batch with draft files.
   */
  public function get(bool $isValid): string {
    $hasRemoteJournal = $this->journalGenerator->hasRemoteJournal();
    if (file_exists($this->journalGenerator->getFilePath('primary_journal'))) {
      if (!$hasRemoteJournal) {
        // Written before drafts existed & never pushed.
        return self::INITIAL;
      }
      if (!$isValid) {
        $this->explanation = 'The batch no longer validates against its exported files.';
        return self::BROKEN;
      }
      $confirmedTypes = $this->journalGenerator->getConfirmedJournalTypes();
      foreach ($this->journalGenerator->getJournalFiles() as $journal) {
        if (!in_array($journal['journal_type'], $confirmedTypes, TRUE)) {
          return self::PARTIALLY_EXPORTED;
        }
      }
      return self::EXPORTED;
    }
    if (file_exists($this->journalGenerator->getFilePath('primary_journal', TRUE))) {
      return $this->getDraftState();
    }
    return $hasRemoteJournal ? self::ORPHANED_REMOTE_ID : self::INITIAL;
  }

  /**
   * Why the batch is Broken.
   */
  public function getExplanation(): string {
    return $this->explanation;
  }

  /**
   * Ask Intacct whether it has the batch's draft journals.
   *
   * A dry run with no CiviCRM batch name only looks - nothing is posted or
   * recorded.
   *
   * @throws \CRM_Core_Exception
   */
  private function getDraftState(): string {
    $isInIntacct = FALSE;
    foreach ($this->journalGenerator->getJournalFiles(TRUE) as $journal) {
      try {
        $results = FinanceIntegration::pushJournal(FALSE)
          ->setJournalFile($journal['file'])
          ->setIsDryRun(TRUE)
          ->setInstance($journal['instance'])
          ->setBatchName($this->batch['name'] . $journal['suffix'])
          ->execute();
      }
      catch (JournalMismatchException $e) {
        $this->explanation = $e->getMessage();
        return self::BROKEN;
      }
      foreach ($results as $result) {
        if (($result['status'] ?? '') === 'Valid Remotely') {
          $isInIntacct = TRUE;
        }
      }
    }
    return $isInIntacct ? self::HUNG : self::DRAFTED;
  }

}
