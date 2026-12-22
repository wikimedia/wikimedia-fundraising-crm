<?php

namespace Civi\Api4\Action\WMFAudit;

use Civi\Api4\Batch;
use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\CustomValue;
use Civi\Api4\GatewayAccount;
use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\Api4\WMFAudit;
use Civi\WMFBatch\FinanceConstants;
use CRM_Wmf_ExtensionUtil as E;
use League\Csv\Reader;

/**
 * Generate the Intacct journals for a set of example scenarios & render them
 * as docs/journal-scenarios.
 *
 * Donations: one $10 gift per gift type, deposited to the foundation (Adyen,
 * $0.40 fee) & to the endowment (wire, no fee), & CC&K's bequests - three
 * gifts, two given on one date, & some interest - to each, through
 * GenerateBatch (dry run). Corrections: between the gift types (see
 * getCorrectionPairs()), for the Adyen & wire deposits, through
 * GenerateAdjustmentJournals. So the docs show what the code does -
 * JournalScenariosTest fails if the committed files are out of date.
 * Regenerate them with:
 *
 *   wmf-cv api4 WMFAudit.generateJournalScenarios isWrite=1
 *
 * The data is deleted afterwards (& first, in case an earlier run kept it)
 * unless isKeepData - then it's left to test against. Not where the
 * environment setting is Production, or unset.
 *
 * @method $this setIsWrite(bool $isWrite)
 * @method $this setIsKeepData(bool $isKeepData)
 */
class GenerateJournalScenarios extends AbstractAction {

  /**
   * Write the files to ext/wmf-civicrm/docs/journal-scenarios.
   *
   * @var bool
   */
  protected bool $isWrite = FALSE;

  /**
   * Leave the scenario contacts, contributions, batches & adjustments.
   *
   * @var bool
   */
  protected bool $isKeepData = FALSE;

  /**
   * Contact source of the scenario data, which is how it's found to delete.
   */
  private const string SOURCE = 'WMFAudit.generateJournalScenarios';

  private const string SETTLEMENT_DATE = '2026-12-10';

  /**
   * The deposits - each its gateway account, where it's deposited, the
   * gateway, the settlement currency, the fee per gift, the dates the gifts
   * were given, the GL codes it takes (all when NULL) & any interest paid
   * with them.
   *
   * CC&K deposits are bequests - three gifts, two given on one date & one on
   * another, & some interest - in USD & in EUR, as non-USD CC&K donation lines
   * other than interest take EXCH_RATE_DATE from the date given (see
   * FinanceConstants::CONTRIBUTION_DATE_EXCHANGE_RATE_GATEWAYS).
   */
  private const array DEPOSITS = [
    'adyen' => ['account' => 'adyen', 'deposit' => 'Foundation', 'via' => 'Adyen', 'currency' => 'USD', 'fee' => -0.40, 'dates' => [self::SETTLEMENT_DATE], 'gl_codes' => NULL, 'interest' => 0],
    'wireendowment' => ['account' => 'wireendowment', 'deposit' => 'Endowment', 'via' => 'Wire', 'currency' => 'USD', 'fee' => 0, 'dates' => [self::SETTLEMENT_DATE], 'gl_codes' => NULL, 'interest' => 0],
    'cck' => ['account' => 'cck', 'deposit' => 'Foundation', 'via' => 'CCK', 'currency' => 'USD', 'fee' => self::CCK_FEE, 'dates' => self::CCK_DATES, 'gl_codes' => self::CCK_GL_CODES, 'interest' => self::CCK_INTEREST],
    'cckendowment' => ['account' => 'cckendowment', 'deposit' => 'Endowment', 'via' => 'CCK', 'currency' => 'USD', 'fee' => self::CCK_FEE, 'dates' => self::CCK_DATES, 'gl_codes' => self::CCK_GL_CODES, 'interest' => self::CCK_INTEREST],
    'cck_eur' => ['account' => 'cck', 'deposit' => 'Foundation', 'via' => 'CCK', 'currency' => 'EUR', 'fee' => self::CCK_FEE, 'dates' => self::CCK_DATES, 'gl_codes' => self::CCK_GL_CODES, 'interest' => self::CCK_INTEREST],
    'cckendowment_eur' => ['account' => 'cckendowment', 'deposit' => 'Endowment', 'via' => 'CCK', 'currency' => 'EUR', 'fee' => self::CCK_FEE, 'dates' => self::CCK_DATES, 'gl_codes' => self::CCK_GL_CODES, 'interest' => self::CCK_INTEREST],
  ];

  private const array CCK_GL_CODES = ['GL43461'];

  /**
   * Interest paid with a CC&K bequest - its own contribution, coded to the
   * entity it's deposited to.
   */
  private const float CCK_INTEREST = 3.00;

  private const float CCK_FEE = -1.00;

  private const array CCK_DATES = ['2026-11-20', '2026-11-20', '2026-12-01'];

  /**
   * The deposits corrected between the gift types - USD.
   */
  private const array CORRECTED_DEPOSITS = ['adyen', 'wireendowment'];

  private const array VIAS = ['Adyen' => 'Adyen', 'Wire' => 'Wire', 'CCK' => 'CC&K'];

  /**
   * Gift types - GL code, who it's intended for & contribution values.
   */
  private const array GIFTS = [
    'Online gift' => ['GL43481', 'foundation', []],
    'Major gift, unrestricted' => ['GL43485', 'foundation', ['Gift_Data.is_major_gift' => 1]],
    'Major gift, restricted' => ['GL43428', 'foundation', ['Gift_Data.Fund' => 'Restricted - Something', 'Gift_Data.is_major_gift' => 1]],
    'Endowment gift, donor specified' => ['GL43481', 'donor_specified', ['financial_type_id:name' => 'Endowment Gift', 'Gift_Data.Donor_Specified' => '1']],
    'Major gift to the Endowment, donor specified' => ['GL43485', 'donor_specified', ['financial_type_id:name' => 'Endowment Gift', 'Gift_Data.Donor_Specified' => '1', 'Gift_Data.is_major_gift' => 1]],
    'Planned gift, kept by the Foundation' => ['GL43461', 'foundation', []],
    'Planned gift, donor specified for the Endowment' => ['GL43461', 'donor_specified', ['financial_type_id:name' => 'Endowment Gift', 'Gift_Data.Donor_Specified' => '1']],
    'Planned gift, board designated' => ['GL43461', 'board_designated', ['financial_type_id:name' => 'Endowment Gift']],
  ];

  /**
   * Gift types journaled like another but for the account - corrected only
   * to & from that one, rather than to & from every gift type.
   */
  private const array CORRECTION_PARTNERS = [
    'Major gift, unrestricted' => 'Online gift',
    'Major gift to the Endowment, donor specified' => 'Endowment gift, donor specified',
  ];

  private const array JOURNAL_LABELS = [
    'primary_journal' => 'Main journal',
    'foundation_to_endowment' => 'Transfer to the Endowment',
    'endowment_from_foundation' => 'Transfer from the Foundation',
    'endowment_to_foundation' => 'Transfer to the Foundation',
    'foundation_from_endowment' => 'Transfer from the Endowment',
    'foundation_board_designated' => 'Board designated',
    'endowment_board_designated' => 'Board designated',
  ];

  private const array INTENTS = [
    'foundation' => 'Foundation',
    'donor_specified' => 'Endowment, donor specified',
    'board_designated' => 'Endowment, board designated',
  ];

  private const array ACCOUNT_NAMES = [
    '43481' => 'Online Banner',
    '43485' => 'Major Gifts - Large ($10K+) & Assigned',
    '43428' => 'Major Gifts - Restricted',
    '43461' => 'Planned Gifts',
    '43433' => 'Board Designated',
    '45050' => 'Interest Income',
    '11250' => 'Cash clearing (Adyen)',
    '11252' => 'Contributions Receivable - Offline',
    '60917' => 'Processing fees',
    '60931' => 'CCK Fees Foundation Incurred',
    '60932' => 'CCK Fees to Endowment',
    '27375' => 'Payable to Endowment',
    '11110' => 'Receivable from WMF',
    '60333' => 'Grant Expense',
  ];

  private const string BATCH_PREFIX = 'journalscenario';

  /**
   * @param \Civi\Api4\Generic\Result $result
   *   With isWrite, one record per file written: 'file' & 'bytes'.
   *   Otherwise one record: 'scenarios' & 'files' (name => content).
   *
   * @throws \CRM_Core_Exception
   */
  public function _run(Result $result): void {
    if (\CRM_Core_Config::environment() === 'Production' && CIVICRM_UF !== 'UnitTests') {
      throw new \CRM_Core_Exception('Journal scenarios create & delete data - not on production');
    }
    $this->deleteScenarioData();
    try {
      $donations = $this->generateDonations();
      $corrections = $this->generateCorrections();
    }
    finally {
      if (!$this->isKeepData) {
        $this->deleteScenarioData();
      }
    }
    $scenarios = $this->getScenarios($donations, $corrections);
    $files = [
      'scenarios.json' => self::encodeJson($scenarios) . "\n",
      'journal-scenarios.md' => $this->renderMarkdown($scenarios, $corrections),
      'intacct_journals.html' => $this->renderHtml($scenarios),
    ];
    if (!$this->isWrite) {
      $result[] = ['scenarios' => $scenarios, 'files' => $files];
      return;
    }
    if (!is_dir(self::getDocsDirectory())) {
      mkdir(self::getDocsDirectory(), 0777, TRUE);
    }
    foreach ($files as $name => $content) {
      file_put_contents(self::getDocsDirectory() . '/' . $name, $content);
      $result[] = ['file' => self::getDocsDirectory() . '/' . $name, 'bytes' => strlen($content)];
    }
  }

  public static function getDocsDirectory(): string {
    return E::path('docs/journal-scenarios');
  }

  /**
   * Each deposit & gift type's batch journals.
   *
   * @return array[]
   *   Keyed by deposit (see DEPOSITS) then gift type.
   *
   * @throws \CRM_Core_Exception
   */
  private function generateDonations(): array {
    $donations = [];
    $batchNumber = 0;
    foreach (self::DEPOSITS as $key => ['account' => $gatewayAccount, 'deposit' => $deposit, 'currency' => $currency, 'fee' => $fee, 'dates' => $dates, 'interest' => $interest]) {
      foreach ($this->getGifts($key) as $gift) {
        [$glCode, , $values] = self::GIFTS[$gift];
        $prefix = $gatewayAccount . '_' . self::BATCH_PREFIX . sprintf('%02d', ++$batchNumber);
        $batchName = $prefix . '_' . $currency;
        foreach ($dates as $date) {
          $this->createContribution($batchName, $glCode, $values + [
            'receive_date' => $date,
            'contribution_settlement.settlement_date' => $date,
            'contribution_settlement.settlement_currency' => $currency,
            'contribution_settlement.settled_fee_amount' => $fee,
          ]);
        }
        if ($interest) {
          // Interest stays in the entity it's deposited to.
          $this->createContribution($batchName, 'GL' . FinanceConstants::GL_INTEREST, [
            'financial_type_id:name' => $deposit === 'Endowment' ? 'Endowment Gift' : 'Cash',
            'Gift_Data.Channel' => 'Interest',
            'receive_date' => end($dates),
            'total_amount' => $interest,
            'contribution_settlement.settlement_date' => end($dates),
            'contribution_settlement.settlement_currency' => $currency,
            'contribution_settlement.settled_donation_amount' => $interest,
          ]);
        }
        $count = count($dates);
        $this->createBatch($batchName, [
          'batch_data.settlement_gateway_account_id' => GatewayAccount::get(FALSE)->addWhere('name', '=', $gatewayAccount)->execute()->single()['id'],
          'status_id:name' => 'total_verified',
          'item_count' => $count + ($interest ? 1 : 0),
          'batch_data.settlement_currency' => $currency,
          'batch_data.settled_donation_amount' => 10 * $count + $interest,
          'batch_data.settled_reversal_amount' => 0,
          'batch_data.settled_fee_amount' => $fee * $count,
          'batch_data.settled_net_amount' => (10 + $fee) * $count + $interest,
        ]);
        $generated = WMFAudit::generateBatch(FALSE)
          ->setBatchPrefix($prefix)
          ->setIsDryRun(TRUE)
          ->setIsOutputCsv(TRUE)
          ->setEmailSummaryAddress('')
          ->execute()->first();
        $donations[$key][$gift] = $this->readJournals($generated['csv'] ?? []);
        if (!($generated['is_valid'] ?? TRUE) || !$donations[$key][$gift]) {
          throw new \CRM_Core_Exception("No valid journals generated for $gift deposited to the $deposit (batch $batchName)");
        }
      }
    }
    return $donations;
  }

  /**
   * The gift types a deposit takes - see DEPOSITS.
   *
   * @return string[]
   */
  private function getGifts(string $key): array {
    $glCodes = self::DEPOSITS[$key]['gl_codes'];
    $gifts = [];
    foreach (self::GIFTS as $gift => [$glCode]) {
      if ($glCodes === NULL || in_array($glCode, $glCodes, TRUE)) {
        $gifts[] = $gift;
      }
    }
    return $gifts;
  }

  /**
   * Corrections between the gift types (see getCorrectionPairs()), for each
   * of CORRECTED_DEPOSITS, & their journals.
   *
   * @return array[]
   *   Each with an id, deposit, before & after gift types & journals.
   *
   * @throws \CRM_Core_Exception
   */
  private function generateCorrections(): array {
    $corrections = [];
    $number = 0;
    foreach (self::CORRECTED_DEPOSITS as $gatewayAccount) {
      // The correction's memo & vendor come from the batch it corrects.
      $originalBatch = $gatewayAccount . '_' . self::BATCH_PREFIX . '00_USD';
      $this->createBatch($originalBatch, ['status_id:name' => 'Exported', 'batch_data.settlement_gateway' => $gatewayAccount]);
      foreach ($this->getCorrectionPairs($this->getGifts($gatewayAccount)) as [$before, $after]) {
        [$glCodeBefore, $intentBefore] = self::GIFTS[$before];
        [$glCodeAfter, $intentAfter] = self::GIFTS[$after];
        // The adjustment holds the coding - recoding the contribution in an
        // exported batch would record another adjustment.
        $contributionID = $this->createContribution($originalBatch);
        $adjustmentID = CustomValue::create('FinancialDataAdjustment', FALSE)->setValues([
          'entity_id' => $contributionID,
          'gl_code_before' => $glCodeBefore,
          'gl_code_after' => $glCodeAfter,
          'is_endowment_before' => $intentBefore !== 'foundation',
          'is_endowment_after' => $intentAfter !== 'foundation',
          'fund_designation_basis_before' => $intentBefore === 'foundation' ? '' : $intentBefore,
          'fund_designation_basis_after' => $intentAfter === 'foundation' ? '' : $intentAfter,
          'status' => 'pending',
          'original_batch' => $originalBatch,
          // The adjustment batch's date, so its journals' DATE & MEMO.
          'created_date' => self::SETTLEMENT_DATE,
          'modified_date' => self::SETTLEMENT_DATE,
        ])->execute()->first()['id'];
        $reserved = WMFAudit::reserveAdjustmentBatches(FALSE)->setId($adjustmentID)->execute()->first();
        if (empty($reserved['batch'])) {
          throw new \CRM_Core_Exception("No batch reserved for the $before to $after correction: " . ($reserved['message'] ?? "the adjustment wasn't reserved"));
        }
        $corrections[] = [
          'id' => sprintf('C%02d', ++$number),
          'gateway_account' => $gatewayAccount,
          'before' => $before,
          'after' => $after,
          'journals' => $this->readJournals(Batch::generateAdjustmentJournals(FALSE)->setName($reserved['batch'])->execute()->first()['csv']),
        ];
      }
    }
    return $corrections;
  }

  /**
   * Every pair of the gift types, except those in CORRECTION_PARTNERS - each
   * is corrected to & from its partner only.
   *
   * @param string[] $gifts
   *
   * @return string[][]
   *   [before, after] gift types.
   */
  private function getCorrectionPairs(array $gifts): array {
    $pairs = [];
    foreach ($gifts as $before) {
      foreach ($gifts as $after) {
        if ($before !== $after && !isset(self::CORRECTION_PARTNERS[$before]) && !isset(self::CORRECTION_PARTNERS[$after])) {
          $pairs[] = [$before, $after];
        }
      }
    }
    foreach (self::CORRECTION_PARTNERS as $gift => $partner) {
      $pairs[] = [$partner, $gift];
      $pairs[] = [$gift, $partner];
    }
    return $pairs;
  }

  /**
   * A $10 settled contribution from a new scenario contact.
   *
   * @throws \CRM_Core_Exception
   */
  private function createContribution(string $batchName, ?string $glCode = NULL, array $values = []): int {
    $contributionID = Contribution::create(FALSE)->setValues($values + [
      'contact_id' => Contact::create(FALSE)->setValues([
        'contact_type' => 'Individual',
        'first_name' => 'Journal',
        'last_name' => 'Scenario',
        'source' => self::SOURCE,
      ])->execute()->first()['id'],
      'receive_date' => self::SETTLEMENT_DATE,
      'total_amount' => 10,
      'currency' => 'USD',
      'financial_type_id:name' => 'Cash',
      'Gift_Data.Channel' => 'Mobile Banner',
      'Gift_Data.Fund' => 'Unrestricted',
      'Gift_Data.is_major_gift' => 0,
      'contribution_settlement.settlement_batch_reference' => $batchName,
      'contribution_settlement.settled_donation_amount' => 10,
      'contribution_settlement.settlement_currency' => 'USD',
      'contribution_settlement.settlement_date' => self::SETTLEMENT_DATE,
    ])->execute()->first()['id'];
    if ($glCode) {
      // Set after the GL code hook has coded it.
      Contribution::update(FALSE)->addWhere('id', '=', $contributionID)->addValue('Gift_Data.gl_code', $glCode)->execute();
    }
    return $contributionID;
  }

  /**
   * @throws \CRM_Core_Exception
   */
  private function createBatch(string $batchName, array $values): void {
    Batch::create(FALSE)->setValues($values + [
      'name' => $batchName,
      'mode_id:name' => 'Automatic Batch',
      'item_count' => 1,
      'batch_data.settlement_currency' => 'USD',
      'batch_data.settlement_date' => self::SETTLEMENT_DATE,
      'batch_data.settled_donation_amount' => 10,
    ])->execute();
  }

  /**
   * The journals among a batch's generated files, as the docs show them.
   *
   * @throws \League\Csv\Exception
   */
  private function readJournals(array $csvFiles): array {
    $journals = [];
    foreach ($csvFiles as $file) {
      if (empty($file['is_journal'])) {
        continue;
      }
      $reader = Reader::from($file['file']);
      $reader->setHeaderOffset(0);
      $lines = [];
      $location = '';
      foreach ($reader as $row) {
        if (empty($row['ACCT_NO'])) {
          // A row the batch couldn't code - not a journal to document.
          throw new \CRM_Core_Exception('A ' . $file['journal_type'] . ' journal line has no account: ' . $file['file']);
        }
        $location = $row['LOCATION_ID'];
        $lines[] = [
          'acct' => $row['ACCT_NO'],
          'dr' => (float) $row['DEBIT'] ? $row['DEBIT'] : '',
          'cr' => (float) $row['CREDIT'] ? $row['CREDIT'] : '',
          'dept' => $row['DEPT_ID'],
          'funding' => $row['GLDIMFUNDING'],
          'exch' => $row['EXCH_RATE_DATE'],
          'memo' => $row['MEMO'],
          'vendor' => $row['GLENTRY_VENDORID'],
        ];
      }
      $journals[] = [
        'type' => $file['journal_type'],
        'label' => self::JOURNAL_LABELS[$file['journal_type']] ?? $file['journal_type'],
        'suffix' => $file['suffix'],
        'loc' => $location,
        'lines' => $lines,
      ];
    }
    return $journals;
  }

  /**
   * The scenarios the explorer filters - every donation, & every correction
   * for each deposit, with the original journals it corrects.
   */
  private function getScenarios(array $donations, array $corrections): array {
    $scenarios = [];
    $number = 0;
    foreach (self::DEPOSITS as $key => ['deposit' => $deposit, 'via' => $via, 'currency' => $currency]) {
      foreach ($this->getGifts($key) as $gift) {
        $scenarios[] = [
          'id' => sprintf('D%02d', ++$number),
          'event' => 'donation',
          'deposit' => $deposit,
          'via' => $via,
          'currency' => $currency,
          'gift' => $this->getGiftLabel($gift),
        ] + array_filter(['note' => $this->getNote($key)]) + [
          'before' => $this->getCoding($gift),
          'journals' => $donations[$key][$gift],
        ];
      }
    }
    foreach ($corrections as $correction) {
      $scenarios[] = [
        'id' => $correction['id'],
        'event' => 'correction',
        'deposit' => self::DEPOSITS[$correction['gateway_account']]['deposit'],
        'via' => self::DEPOSITS[$correction['gateway_account']]['via'],
        'currency' => self::DEPOSITS[$correction['gateway_account']]['currency'],
        'gift' => $this->getGiftLabel($correction['before']),
        'after_gift' => $this->getGiftLabel($correction['after']),
        'before' => $this->getCoding($correction['before']),
        'after' => $this->getCoding($correction['after']),
        'original' => $donations[$correction['gateway_account']][$correction['before']],
        'net' => $correction['journals'],
      ];
    }
    return $scenarios;
  }

  private function getGiftLabel(string $gift): string {
    return $gift . ' (' . mb_substr(self::GIFTS[$gift][0], 2) . ')';
  }

  private function getCoding(string $gift): array {
    return ['intent' => self::GIFTS[$gift][1], 'acct' => mb_substr(self::GIFTS[$gift][0], 2)];
  }

  private function renderMarkdown(array $scenarios, array $corrections): string {
    $donations = $donationLinks = [];
    foreach ($scenarios as $scenario) {
      if ($scenario['event'] === 'donation') {
        $donations[] = $scenario;
        $donationLinks[$scenario['deposit'] . $scenario['via'] . $scenario['currency']][$scenario['gift']] = '[' . $scenario['id'] . '](#' . mb_strtolower($scenario['id']) . ')';
      }
    }
    $md = "# Intacct journals\n\n"
      . "Generated from the journal code by `WMFAudit.generateJournalScenarios` - don't edit by hand. Regenerate with "
      . "`wmf-cv api4 WMFAudit.generateJournalScenarios isWrite=1`. [intacct_journals.html](intacct_journals.html) is the same scenarios with filters.\n\n"
      . "Every example is one \\\$10.00 USD gift settled " . date('m/d/Y', strtotime(self::SETTLEMENT_DATE))
      . ", deposited to the Foundation (Adyen, \\\$0.40 fee) or the Endowment (wire, no fee), unless its note says otherwise.\n\n"
      . "## Donations\n\n| Scenario | Deposited to | Via | Currency | Gift | Intended for |\n|---|---|---|---|---|---|\n";
    foreach ($donations as $scenario) {
      $md .= '| [' . $scenario['id'] . '](#' . mb_strtolower($scenario['id']) . ') | ' . $scenario['deposit'] . ' | ' . self::VIAS[$scenario['via']] . ' | ' . $scenario['currency'] . ' | ' . $scenario['gift'] . ' | ' . self::INTENTS[$scenario['before']['intent']] . " |\n";
    }
    $md .= "\n## Corrections\n\n"
      . "Journals generated by the update.\n\n"
      . "| Correction | Deposited to | From | To | Original journals |\n|---|---|---|---|---|\n";
    foreach ($corrections as $correction) {
      $before = $this->getGiftLabel($correction['before']);
      ['deposit' => $deposit, 'via' => $via, 'currency' => $currency] = self::DEPOSITS[$correction['gateway_account']];
      $md .= '| [' . $correction['id'] . '](#' . mb_strtolower($correction['id']) . ') | ' . $deposit . ' | ' . $before . ' | ' . $this->getGiftLabel($correction['after']) . ' | ' . $donationLinks[$deposit . $via . $currency][$before] . " |\n";
    }
    $md .= "\n## Donation journals\n";
    foreach ($donations as $scenario) {
      $md .= "\n### " . $scenario['id'] . "\n\n" . $scenario['gift'] . ', deposited to the ' . $scenario['deposit'] . ' via ' . self::VIAS[$scenario['via']] . ($scenario['currency'] === 'USD' ? '' : ' in ' . $scenario['currency']) . ".\n"
        . (isset($scenario['note']) ? "\n" . str_replace('$', '\\$', $scenario['note']) . "\n" : '') . $this->renderMarkdownJournals($scenario['journals']);
    }
    $md .= "\n## Correction journals\n";
    foreach ($corrections as $correction) {
      $md .= "\n### " . $correction['id'] . "\n\n" . $this->getGiftLabel($correction['before']) . ', deposited to the ' . self::DEPOSITS[$correction['gateway_account']]['deposit'] . ', corrected to ' . $this->getGiftLabel($correction['after']) . ".\n" . $this->renderMarkdownJournals($correction['journals']);
    }
    return $md;
  }

  private function renderMarkdownJournals(array $journals): string {
    $md = '';
    foreach ($journals as $journal) {
      $md .= "\n**" . $journal['loc'] . ' ' . $journal['label'] . '** (`' . $journal['type'] . '`' . ($journal['suffix'] ? ', suffix ' . $journal['suffix'] : '') . ")\n\n"
        . "| Account | Debit | Credit | DEPT_ID | GLDIMFUNDING | EXCH_RATE_DATE | Memo | Vendor |\n|---|--:|--:|---|---|---|---|---|\n";
      foreach ($journal['lines'] as $line) {
        $md .= '| ' . trim($line['acct'] . ' ' . (self::ACCOUNT_NAMES[$line['acct']] ?? '')) . ' | ' . $line['dr'] . ' | ' . $line['cr'] . ' | ' . $line['dept'] . ' | ' . $line['funding'] . ' | ' . $line['exch']
          . ' | ' . str_replace('|', '\|', $line['memo']) . ' | ' . $line['vendor'] . " |\n";
      }
    }
    return $md;
  }

  /**
   * Pretty-printed JSON with each flat object - a journal line, a coding - on
   * one line, so a changed journal line diffs as one line.
   */
  private static function encodeJson(array $data, int $flags = 0): string {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | $flags);
    return preg_replace_callback('/\{\n\s+([^{}\[\]]*?)\n\s*\}/',
      fn(array $match): string => '{' . preg_replace('/,\n\s+/', ', ', $match[1]) . '}', $json);
  }

  private function renderHtml(array $scenarios): string {
    return strtr(file_get_contents(E::path('templates/journal-scenarios/explorer.html')), [
      '/*SCENARIOS*/' => self::encodeJson($scenarios, JSON_HEX_TAG),
      '/*ACCOUNT_NAMES*/' => json_encode(self::ACCOUNT_NAMES, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG),
      '/*SETTLEMENT_DATE*/' => date('m/d/Y', strtotime(self::SETTLEMENT_DATE)),
    ]);
  }

  /**
   * An explainer for a donation that isn't the usual one $10 gift, e.g.
   * CC&K's - NULL for the usual.
   */
  private function getNote(string $key): ?string {
    ['currency' => $currency, 'dates' => $dates, 'fee' => $fee, 'interest' => $interest] = self::DEPOSITS[$key];
    if (count($dates) === 1) {
      return NULL;
    }
    $given = [];
    foreach (array_count_values($dates) as $date => $count) {
      $given[] = $count . ' given ' . date('m/d/Y', strtotime($date));
    }
    $settlementDate = date('m/d/Y', strtotime(self::SETTLEMENT_DATE));
    $note = count($dates) . ' ' . $this->formatMoney(10, $currency) . ' gifts - ' . implode(' & ', $given) . ' - with a ' . $this->formatMoney(-$fee, $currency) . ' fee each'
      . ($interest ? ', & ' . $this->formatMoney($interest, $currency) . ' of interest (45050)' : '') . '. ';
    if ($currency === 'USD') {
      return $note . "USD needs no exchange rate, so every line keeps the settlement date ($settlementDate) as EXCH_RATE_DATE & the gifts share a line.";
    }
    return $note . "Donation & fee lines take EXCH_RATE_DATE from the date given, so the gifts given on the same date share lines. Interest keeps the settlement date ($settlementDate).";
  }

  /**
   * E.g. $10.00 or 10.00 EUR.
   */
  private function formatMoney(float $amount, string $currency): string {
    return $currency === 'USD' ? '$' . number_format($amount, 2) : number_format($amount, 2) . ' ' . $currency;
  }

  /**
   * Delete the scenario contacts, contributions, adjustments, batches & files.
   *
   * @throws \CRM_Core_Exception
   */
  private function deleteScenarioData(): void {
    $contactIDs = Contact::get(FALSE)->addWhere('source', '=', self::SOURCE)->addSelect('id')->execute()->column('id');
    $batchNames = (array) Batch::get(FALSE)->addWhere('name', 'LIKE', '%\_' . self::BATCH_PREFIX . '%')->addSelect('name')->execute()->column('name');
    if ($contactIDs) {
      $contributionIDs = Contribution::get(FALSE)->addWhere('contact_id', 'IN', $contactIDs)->addSelect('id')->execute()->column('id');
      if ($contributionIDs) {
        foreach (CustomValue::get('FinancialDataAdjustment', FALSE)->addWhere('entity_id', 'IN', $contributionIDs)->addWhere('adjustment_batch_reference', 'IS NOT NULL')->execute() as $adjustment) {
          $batchNames[] = $adjustment['adjustment_batch_reference'];
        }
        Contribution::delete(FALSE)->addWhere('id', 'IN', $contributionIDs)->execute();
      }
      Contact::delete(FALSE)->setUseTrash(FALSE)->addWhere('id', 'IN', $contactIDs)->execute();
    }
    if ($batchNames) {
      Batch::delete(FALSE)->addWhere('name', 'IN', $batchNames)->execute();
      foreach ($batchNames as $batchName) {
        foreach (glob(\Civi::settings()->get('wmf_audit_intact_files') . '/' . $batchName . '_*.csv') ?: [] as $file) {
          unlink($file);
        }
      }
    }
  }

}
