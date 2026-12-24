<?php

namespace Civi\WMFBatch;

use Brick\Money\Money;
use Civi\Api4\BatchJournal;
use Civi\Api4\GatewayAccount;
use CRM_Core_DAO;
use League\Csv\Reader;
use League\Csv\Writer;

/**
 * Builds the journal rows for one settlement batch: runs the big UNION ALL
 * query (donations/refunds/fees/fee-reversals/invoice-fees/adjustments
 * sharing one settlement batch reference) and the account/dept/restriction
 * routing rules that feed it.
 *
 * Moved here from WMFAudit.GenerateBatch so the upcoming Batch.generateJournals
 * /validate actions can reuse it without going through that action. It also
 * answers the batch's gateway account lookups & file paths for GenerateBatch.
 */
class JournalGenerator {

  /**
   * The batch to generate journals for.
   *
   * @var array
   */
  private array $batch;

  /**
   * Added to the names of files not yet confirmed in Intacct - see getFilePath().
   */
  private const DRAFT_SUFFIX = '.draft';

  /**
   * The batch's GatewayAccount record - see getGatewayAccount().
   */
  private array $gatewayAccount;

  /**
   * See getRenderedSql().
   */
  private ?string $renderedSql = NULL;

  /**
   * Array of csv Writer objects to use.
   * @var array
   */
  private array $writers = [];

  public function __construct(array $batch) {
    $this->batch = $batch;
  }

  /**
   * @return array{rows: array, batchSummary: array, sql: string}
   *   'rows' are the csv rows; 'batchSummary' seeds the caller's per-batch
   *   currency/fee totals; 'sql' is the rendered query (for isOutputSql
   *   reporting).
   *
   * @throws \Brick\Money\Exception\UnknownCurrencyException
   * @throws \CRM_Core_Exception
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function getJournalRows(): array {
    $isEndowmentGateway = $this->isEndowmentGateway();
    $defaults = array_merge(array_fill_keys(FinanceConstants::JOURNAL_HEADERS, ''), [
      'JOURNAL' => 'CREV',
      'DATE' => $this->getBatchDate(),
      'LOCATION_ID' => $isEndowmentGateway ? FinanceConstants::LOCATION_ID_ENDOWMENT : FinanceConstants::LOCATION_ID_WMF,
      'DOCUMENT' => $this->batch['name'],
      'DEBIT' => 0,
      'CREDIT' => 0,
      'CURRENCY' => $this->batch['batch_data.settlement_currency'],
      'STATE' => 'Draft',
      'GLENTRY_VENDORID' => $this->getVendorCode(),
    ]);

    $batchSummary = [
      'currency' => $this->batch['batch_data.settlement_currency'],
      'annual_fund_fees' => Money::zero($this->batch['batch_data.settlement_currency']),
      'endowment_fund_fees' => Money::zero($this->batch['batch_data.settlement_currency']),
      'is_endowment_gateway' => $isEndowmentGateway,
    ];
    $renderedSql = $this->getRenderedSql();
    $batchedData = CRM_Core_DAO::executeQuery($renderedSql)->fetchAll();

    $rowNumber = 1;
    foreach ($batchedData as $index => $row) {
      $batchedData[$index] = [...$defaults, ...$row];
      // This requirement for adding contiguous line numbers is likely defunct.
      // It was part of the SFTP csv file upload spec and originally multiple
      // batches were in one file so the line number was per file, not per batch.
      // When using the api upload line no is not used. However, it might be
      // that finance still wish to see it in output file so retaining for now.
      $batchedData[$index]['LINE_NO'] = $rowNumber;
      $rowNumber += 2;
    }
    return [
      'rows' => $batchedData,
      'batchSummary' => $batchSummary,
      'sql' => $renderedSql,
    ];
  }

  /**
   * Get the donations less refunds journaled, & how many, per account & fund.
   *
   * @param array $journalRows
   *
   * @return array
   *   e.g. [43481 => ['annual_fund' => Money, 'endowment_fund' => Money,
   *   'item_count' => ['annual_fund' => 3, 'endowment_fund' => 0]]]
   */
  public function getAccountTotals(array $journalRows): array {
    $currency = $this->batch['batch_data.settlement_currency'];
    $accounts = [];
    foreach ($journalRows as $row) {
      if (!self::isRevenue($row) || empty($row['ACCT_NO'])) {
        continue;
      }
      $fund = $row['is_endowment'] ? 'endowment_fund' : 'annual_fund';
      $accounts[$row['ACCT_NO']] ??= [
        'annual_fund' => Money::zero($currency),
        'endowment_fund' => Money::zero($currency),
        'item_count' => ['annual_fund' => 0, 'endowment_fund' => 0],
      ];
      $accounts[$row['ACCT_NO']][$fund] = $accounts[$row['ACCT_NO']][$fund]->plus($row['CREDIT'] ?: 0)->minus($row['DEBIT'] ?: 0);
      $accounts[$row['ACCT_NO']]['item_count'][$fund] += (int) $row['item_count'];
    }
    return $accounts;
  }

  /**
   * The key a donation is totalled under in BatchFinancialBreakdown & the GL
   * code check - e.g. '43481 annual_fund', '43461 endowment_fund board_designated'.
   */
  public static function getBreakdownKey(string|int $glCode, bool $isEndowment, bool $isBoardDesignated = FALSE): string {
    return $glCode . ' ' . ($isEndowment ? 'endowment_fund' : 'annual_fund') . ($isBoardDesignated ? ' board_designated' : '');
  }

  /**
   * Is this fund_designation_basis board designated - see
   * BatchFinancialBreakdown.is_board_designated.
   */
  public static function isBoardDesignatedBasis(?string $fundDesignationBasis): bool {
    return $fundDesignationBasis === FinanceConstants::FUND_DESIGNATION_BASIS_BOARD_DESIGNATED;
  }

  /**
   * Donations less refunds & how many, per breakdown key - what
   * BatchFinancialBreakdown records.
   *
   * @return array[]
   *   Keyed by getBreakdownKey(), each with gl_code, is_endowment,
   *   is_board_designated, amount (Money) & item_count.
   */
  public function getBreakdownTotals(array $journalRows): array {
    $totals = [];
    foreach ($journalRows as $row) {
      if (!self::isRevenue($row) || empty($row['ACCT_NO'])) {
        continue;
      }
      $isEndowment = (bool) $row['is_endowment'];
      $isBoardDesignated = self::isBoardDesignatedBasis($row['fund_designation_basis'] ?? '');
      $key = self::getBreakdownKey($row['ACCT_NO'], $isEndowment, $isBoardDesignated);
      $totals[$key] ??= [
        'gl_code' => (string) $row['ACCT_NO'],
        'is_endowment' => $isEndowment,
        'is_board_designated' => $isBoardDesignated,
        'amount' => Money::zero($this->batch['batch_data.settlement_currency']),
        'item_count' => 0,
      ];
      $totals[$key]['amount'] = $totals[$key]['amount']->plus($row['CREDIT'] ?: 0)->minus($row['DEBIT'] ?: 0);
      $totals[$key]['item_count'] += (int) $row['item_count'];
    }
    return $totals;
  }

  /**
   * Donations less refunds per breakdown key in the batch's final details
   * file - what was exported.
   *
   * @return float[]
   *   Keyed by getBreakdownKey().
   *
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\Exception
   */
  public function getExportedAccountTotals(): array {
    $reader = $this->readDetailsFile();
    $revenueTypes = [FinanceConstants::JOURNAL_ROW_TYPES['donation'], FinanceConstants::JOURNAL_ROW_TYPES['refund']];
    $totals = [];
    foreach ($reader->getRecords() as $row) {
      // As getAccountTotals().
      if (!in_array($row['type'], $revenueTypes, TRUE) || empty($row['journal:ACCT_NO'])) {
        continue;
      }
      $key = self::getBreakdownKey($row['journal:ACCT_NO'], (bool) $row['is_endowment'], self::isBoardDesignatedBasis($row['fund_designation_basis'] ?? ''));
      $totals[$key] = ($totals[$key] ?? 0) + (float) $row['CREDIT'] - (float) $row['DEBIT'];
    }
    return $totals;
  }

  /**
   * The GL code & fund each contribution's donation was journaled to in the
   * final details file, & the contribution's donations less refunds there.
   *
   * @return array[]
   *   Keyed by contribution id, each with 'account' (its getBreakdownKey())
   *   & 'amount'.
   *
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\Exception
   */
  public function getExportedContributionAccounts(): array {
    $revenueTypes = [FinanceConstants::JOURNAL_ROW_TYPES['donation'], FinanceConstants::JOURNAL_ROW_TYPES['refund']];
    $accounts = [];
    foreach ($this->readDetailsFile()->getRecords() as $row) {
      if (!in_array($row['type'], $revenueTypes, TRUE) || empty($row['journal:ACCT_NO'])) {
        continue;
      }
      $contributionID = $row['contribution_id'];
      $accounts[$contributionID]['account'] = self::getBreakdownKey($row['journal:ACCT_NO'], (bool) $row['is_endowment'], self::isBoardDesignatedBasis($row['fund_designation_basis'] ?? ''));
      $accounts[$contributionID]['amount'] = ($accounts[$contributionID]['amount'] ?? 0) + (float) $row['CREDIT'] - (float) $row['DEBIT'];
    }
    return $accounts;
  }

  /**
   * The final details file, checked for the columns the GL code check reads.
   *
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\Exception
   */
  private function readDetailsFile(): Reader {
    $reader = Reader::from($this->getFilePath('details'));
    $reader->setHeaderOffset(0);
    $missing = array_diff(['contribution_id', 'type', 'journal:ACCT_NO', 'is_endowment', 'DEBIT', 'CREDIT'], $reader->getHeader());
    if ($missing) {
      throw new \CRM_Core_Exception('The details file has no ' . implode(', ', $missing) . ' column');
    }
    return $reader;
  }

  /**
   * Is the row donations or refunds, rather than fees, adjustments or balancing.
   */
  public static function isRevenue(array $row): bool {
    return in_array($row['row_type'], ['donation', 'refund'], TRUE);
  }

  /**
   * Is it a fee transaction.
   *
   * We loosely include adjustments here too as they are rare and like
   * fees affect our settlements but not our donations. The main difference being
   * that they are usually reversed again later (or re-adjusted).
   */
  public function isFee(array $row): bool {
    return !self::isRevenue($row);
  }

  /**
   * The batch's journal query, built once & shared by getJournalRows() &
   * getChangesSinceExport().
   *
   * @throws \CRM_Core_Exception
   */
  private function getRenderedSql(): string {
    $this->renderedSql ??= CRM_Core_DAO::composeQuery($this->getBatchSql(), [
      1 => [$this->batch['name'], 'String'],
    ]);
    return $this->renderedSql;
  }

  /**
   * @param string $renderedSql
   * @return array
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function getDetailData(string $renderedSql): array {
    $detailSQL = str_replace('GROUP BY ', 'GROUP BY c.id, ', $renderedSql);
    $endowmentFinancialType = \CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'financial_type_id', 'Endowment Gift');
    $locationID = $this->isEndowmentGateway() ? FinanceConstants::LOCATION_ID_ENDOWMENT : FinanceConstants::LOCATION_ID_WMF;
    $detailSQL = str_replace('GLDIMFUNDING', 'GLDIMFUNDING,
        "' . $locationID . '" as LOCATION_ID,
        "' . $this->getVendorCode() . '" as GL_VENDOR,
        IF(s.settlement_batch_reference = "' . $this->batch['name'] . '", s.settlement_date, "' . $this->batch['batch_data.settlement_date'] . ' 00:00:00") as settlement_date,
        c.id as contribution_id,
        c.invoice_id as order_id,
        t.id as contribution_tracking_id,
        gift.channel,
        gift.fund,
        gift.is_major_gift,
        gift.gl_code,
        IF(c.financial_type_id = ' . $endowmentFinancialType . ', 1, 0) as is_endowment,
        "' . $this->getGatewayAccountName() . '" as gateway,
        COALESCE(x.backend_processor, x.gateway) as backend_processor,
        COALESCE(x.backend_processor_txn_id, x.gateway_txn_id) as backend_processor_txn_id,
        IF(x.gateway = "gravy", "gravy", "") as payment_orchestrator,
        x.payment_orchestrator_reconciliation_id,
        x.original_amount,
        x.original_currency,
        settled_donation_amount,
        settled_fee_amount,
        settled_reversal_amount,
        settled_fee_reversal_amount ',
      $detailSQL
    );
    $detailSQL = str_replace(
      ' LEFT JOIN civicrm_value_1_gift_data_7 gift ON c.id = gift.entity_id',
      ' LEFT JOIN civicrm_value_1_gift_data_7 gift ON c.id = gift.entity_id
        LEFT JOIN wmf_contribution_extra x ON c.id = x.entity_id
        LEFT JOIN civicrm_contribution_tracking t ON t.contribution_id = c.id
        ',
      $detailSQL
    );
    $details = CRM_Core_DAO::executeQuery($detailSQL)->fetchAll();
    return $details;
  }

  /**
   * Compare the current detail rows with the exported details csv.
   *
   * @param bool $isDraft
   *   Compare with the draft details csv - what a Hung batch sent.
   *
   * @return array
   *   Keyed by contribution_id, each with its 'exported' & 'current' rows.
   *
   * @throws \League\Csv\Exception
   * @throws \Civi\Core\Exception\DBQueryException
   */
  public function getChangesSinceExport(bool $isDraft = FALSE): array {
    $file = $this->getFilePath('details', $isDraft);
    if (!file_exists($file)) {
      return [];
    }
    $reader = Reader::from($file);
    $reader->setHeaderOffset(0);
    $fields = ['type', 'journal:ACCT_NO', 'is_endowment', 'DEBIT', 'CREDIT'];
    // Details files from before fund_designation_basis was added don't have it.
    if (in_array('fund_designation_basis', $reader->getHeader(), TRUE)) {
      $fields[] = 'fund_designation_basis';
    }
    $exported = self::getComparableRowsByContribution(iterator_to_array($reader->getRecords(), FALSE), $fields);
    $currentRows = [];
    foreach ($this->getDetailData($this->getRenderedSql()) as $row) {
      $currentRows[] = self::reOrderFields($row);
    }
    $current = self::getComparableRowsByContribution($currentRows, $fields);
    $changes = [];
    foreach (array_keys($exported + $current) as $contributionID) {
      if (($exported[$contributionID] ?? []) !== ($current[$contributionID] ?? [])) {
        $changes[$contributionID] = ['exported' => $exported[$contributionID] ?? [], 'current' => $current[$contributionID] ?? []];
      }
    }
    return $changes;
  }

  /**
   * Reduce detail rows to what this batch journaled for each contribution,
   * grouped by contribution & sorted so row order doesn't matter.
   *
   * The amounts come from the row's DEBIT & CREDIT rather than the
   * contribution's settled_* fields, which also pick up e.g. a refund
   * settled later in another batch.
   */
  private static function getComparableRowsByContribution(array $rows, array $fields): array {
    $byContribution = [];
    foreach ($rows as $row) {
      $comparable = [];
      foreach ($fields as $field) {
        $value = (string) ($row[$field] ?? '');
        $comparable[$field] = in_array($field, ['DEBIT', 'CREDIT'], TRUE) ? number_format((float) $value, 2, '.', '') : $value;
      }
      $byContribution[$row['contribution_id']][] = $comparable;
    }
    foreach ($byContribution as &$contributionRows) {
      sort($contributionRows);
    }
    return $byContribution;
  }

  /**
   * Put a detail row's fields in the order written to the details csv.
   */
  public static function reOrderFields(array $row): array {
    $reordered = [
      'gateway' => $row['gateway'],
      'settlement_date' => $row['settlement_date'],
      'type' => FinanceConstants::JOURNAL_ROW_TYPES[$row['row_type']],
      'DEBIT' => $row['DEBIT'],
      'CREDIT' => $row['CREDIT'],
    ];
    unset($row['type'], $row['row_type'], $row['gateway'], $row['settlement_date'], $row['DESCRIPTION'], $row['MEMO'], $row['DEBIT'], $row['CREDIT'], $row['item_count']);

    $glFields = ['ACCT_NO', 'LOCATION_ID', 'DEPT_ID', 'CURRENCY', 'EXCH_RATE_DATE', 'GLDIMFUNDING', 'GL_VENDOR', 'GLENTRY_PROJECTID'];
    foreach ($glFields as $field) {
      $reordered['journal:' . $field] = $row[$field];
      unset($row[$field]);
    }
    $reordered += $row;
    return $reordered;
  }

  /**
   * @return string
   */
  private function getBatchSql(): string {
    $accountCodeClause = $this->getGLCodeClause();
    $deptIDClause = $this->getDeptIDClause();
    $feeDeptIDClause = $this->getFeeDeptIDClause();
    $restrictionsClause = $this->getRestrictionsClause();
    $unrestricted = "'" . FinanceConstants::FUNDING_UNRESTRICTED . "'";
    $dateDescription = $this->batch['date_description'];
    $gatewayLevelTrxnExcludeClause = ' AND ' . $this->getGatewayLevelTransactionExcludeClause() . ' AND ' . $this->getGatewayLevelTransactionExcludeAdjustmentClause();
    $gatewayLevelTrxnIncludeClause = ' AND ' . $this->getGatewayLevelTrxnIncludeClause();
    $endowmentFinancialType = \CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'financial_type_id', 'Endowment Gift');
    $feeAccountCodeClause = $this->getFeeAccountCode();
    $fundDesignationBasisClause = $this->getFundDesignationBasisClause();
    // Finance's memo for interest, e.g. 'cck | 06/26/2026 | Interest' - the deposit date.
    $interestMemo = "CONCAT(SUBSTRING_INDEX(%1, '_', 1), ' | " . $this->getBatchDate() . " | Interest')";
    $exchangeRateDateClause = $this->getExchangeRateDateClause();
    // Reversals, invoice fees & adjustments take the batch's.
    $batchExchangeRateDateClause = "'" . $this->getBatchDate() . "'";

    return "SELECT
    CONCAT('Contribution Revenue ', '{$dateDescription}') as DESCRIPTION,
    $accountCodeClause AS ACCT_NO,
    $deptIDClause as DEPT_ID,
    IF(gift.gl_code = 'GL" . FinanceConstants::GL_INTEREST . "', $interestMemo,
      CONCAT(SUBSTRING_INDEX(%1, '_', 1) , ' | ', s.settlement_currency, ' | $dateDescription | ', COUNT(*), ' | ', ' Donations', IF(c.financial_type_id = $endowmentFinancialType, ' " . FinanceConstants::GL_ENDOWMENT_MEMO_SUFFIX . "', ''))) as MEMO,
    IF(SUM(COALESCE(settled_donation_amount, 0)) >= 0, 0, -SUM(COALESCE(settled_donation_amount, 0)))  as DEBIT,
    IF(SUM(COALESCE(settled_donation_amount, 0)) >= 0, SUM(COALESCE(settled_donation_amount, 0)), 0) as CREDIT,
    s.settlement_currency as CURRENCY,
    $exchangeRateDateClause as EXCH_RATE_DATE,
    '' as GLENTRY_PROJECTID,
    IF(c.financial_type_id = $endowmentFinancialType , 1, 0) as is_endowment,
    $fundDesignationBasisClause as fund_designation_basis,
    COUNT(*) as item_count,
    'donation' as row_type,
    $restrictionsClause as GLDIMFUNDING
FROM civicrm_value_contribution_settlement s
  LEFT JOIN civicrm_contribution c ON c.id = s.entity_id
         LEFT JOIN civicrm_value_1_gift_data_7 gift ON c.id = gift.entity_id
WHERE (%1 = s.settlement_batch_reference)
  AND (COALESCE(settled_donation_amount, 0) <> 0)
  AND is_template = 0
GROUP BY gift.gl_code, CASE WHEN c.financial_type_id = $endowmentFinancialType THEN 1 ELSE 0 END, fund_designation_basis, EXCH_RATE_DATE

UNION ALL
  SELECT
   CONCAT('Contribution Revenue ', '{$dateDescription}' ) as DESCRIPTION,
   $accountCodeClause AS ACCT_NO,
    $deptIDClause as DEPT_ID,
    CONCAT(SUBSTRING_INDEX(%1, '_', 1) , ' | ', s.settlement_currency, ' | $dateDescription | ', COUNT(*), ' | ', ' Refunds', IF(c.financial_type_id = $endowmentFinancialType, '" . FinanceConstants::GL_ENDOWMENT_MEMO_SUFFIX . "', '')) as MEMO,

    IF (SUM(-COALESCE(settled_reversal_amount, 0)) >=0, SUM(-COALESCE(settled_reversal_amount, 0)),0) as DEBIT,
    IF (SUM(-COALESCE(settled_reversal_amount, 0)) >=0, 0, SUM(-COALESCE(settled_reversal_amount, 0)))  as CREDIT,
    s.settlement_currency as CURRENCY,
    $batchExchangeRateDateClause as EXCH_RATE_DATE,
    '' as GLENTRY_PROJECTID,
    IF(c.financial_type_id = $endowmentFinancialType , 1, 0) as is_endowment,
    $fundDesignationBasisClause as fund_designation_basis,
    COUNT(*) as item_count,
    'refund' as row_type,
    $restrictionsClause as GLDIMFUNDING
FROM civicrm_value_contribution_settlement s
  LEFT JOIN civicrm_contribution c ON c.id = s.entity_id
         LEFT JOIN civicrm_value_1_gift_data_7 gift ON c.id = gift.entity_id
WHERE (%1 = s.settlement_batch_reversal_reference)
  AND (COALESCE(settled_reversal_amount, 0) <> 0)
  AND is_template = 0
GROUP BY gift.gl_code, CASE WHEN c.financial_type_id = $endowmentFinancialType THEN 1 ELSE 0 END, fund_designation_basis, EXCH_RATE_DATE

UNION ALL

-- Fee transactions part.
SELECT
-- note GROUP BY here....
    CONCAT('Contribution Revenue ', '{$dateDescription}' ) as DESCRIPTION,
    $feeAccountCodeClause as ACCT_NO,
    $feeDeptIDClause as DEPT_ID,
    -- @todo - not always donations at the end of memo
    CONCAT(SUBSTRING_INDEX(%1, '_', 1) , ' | ', s.settlement_currency, ' | $dateDescription | ', COUNT(*), ' | ', ' Donation Fees') as MEMO,
    IF (SUM(-COALESCE(settled_fee_amount, 0)) >= 0, SUM(-COALESCE(settled_fee_amount, 0)), 0) as DEBIT,
    IF (SUM(-COALESCE(settled_fee_amount, 0)) >= 0, 0, SUM(COALESCE(settled_fee_amount, 0))) as CREDIT,
    s.settlement_currency as CURRENCY,
    $exchangeRateDateClause as EXCH_RATE_DATE,
    IF(c.financial_type_id =  $endowmentFinancialType , 'FR-EI-EN', '') as GLENTRY_PROJECTID,
    IF(c.financial_type_id =  $endowmentFinancialType , 1, 0) as is_endowment,
    '' as fund_designation_basis,
    COUNT(*) as item_count,
    'donation_fee' as row_type,
    $unrestricted as GLDIMFUNDING
FROM civicrm_value_contribution_settlement s
  LEFT JOIN civicrm_contribution c ON c.id = s.entity_id
  LEFT JOIN civicrm_value_1_gift_data_7 gift ON c.id = gift.entity_id
WHERE (%1 = settlement_batch_reference)
  AND ( settled_fee_amount <> 0)
  $gatewayLevelTrxnExcludeClause
  AND is_template = 0
GROUP BY s.settlement_batch_reference, CASE WHEN c.financial_type_id = $endowmentFinancialType THEN 1 ELSE 0 END, EXCH_RATE_DATE

UNION ALL

SELECT
-- note GROUP BY here....
    CONCAT('Contribution Revenue ', '{$dateDescription}') as DESCRIPTION,
    $feeAccountCodeClause as ACCT_NO,
    $feeDeptIDClause as DEPT_ID,
    -- @todo - not always donations at the end of memo
    CONCAT(SUBSTRING_INDEX(%1, '_', 1) , ' | ', s.settlement_currency, ' | $dateDescription | ', COUNT(*), ' | ', ' Donation Fees') as MEMO,
    -- @todo obv some cleaup in here
    IF(SUM(-COALESCE(settled_fee_reversal_amount, 0)) >= 0, SUM(-COALESCE(settled_fee_reversal_amount, 0)), 0) as DEBIT,
    IF(SUM(-COALESCE(settled_fee_reversal_amount, 0)) >= 0, 0, SUM(COALESCE(settled_fee_reversal_amount, 0)))  as CREDIT,
    s.settlement_currency as CURRENCY,
    $batchExchangeRateDateClause as EXCH_RATE_DATE,
    IF(c.financial_type_id =  $endowmentFinancialType , 'FR-EI-EN', '') as GLENTRY_PROJECTID,
    IF(c.financial_type_id =  $endowmentFinancialType , 1, 0) as is_endowment,
    '' as fund_designation_basis,
    COUNT(*) as item_count,
    'donation_fee' as row_type,
    $unrestricted as GLDIMFUNDING
FROM civicrm_value_contribution_settlement s
  LEFT JOIN civicrm_contribution c ON c.id = s.entity_id
  LEFT JOIN civicrm_value_1_gift_data_7 gift ON c.id = gift.entity_id
WHERE (%1 = settlement_batch_reversal_reference)
  AND ( settled_fee_reversal_amount <> 0)
  $gatewayLevelTrxnExcludeClause
  AND is_template = 0
GROUP BY s.settlement_batch_reversal_reference, CASE WHEN c.financial_type_id = $endowmentFinancialType THEN 1 ELSE 0 END, EXCH_RATE_DATE

UNION ALL
-- Fee transactions part.
SELECT
-- note GROUP BY here....
    CONCAT('Contribution Revenue ', '{$dateDescription}' ) as DESCRIPTION,
    60917 as ACCT_NO,
    $feeDeptIDClause as DEPT_ID,
    -- @todo - not always donations at the end of memo
    CONCAT(SUBSTRING_INDEX(%1, '_', 1) , ' | ', s.settlement_currency, ' | $dateDescription | ', COUNT(*), ' | ', ' Invoice Fees') as MEMO,
    -- @todo obv some cleaup in here
    IF(SUM(COALESCE(-settled_fee_amount, 0)) >= 0, SUM(COALESCE(-settled_fee_amount, 0)),0) as DEBIT,
    IF(SUM(COALESCE(-settled_fee_amount, 0)) >= 0, 0, SUM(COALESCE(settled_fee_amount, 0)))  as CREDIT,
    s.settlement_currency as CURRENCY,
    $batchExchangeRateDateClause as EXCH_RATE_DATE,
    '' as GLENTRY_PROJECTID,
    0 as is_endowment,
    '' as fund_designation_basis,
    COUNT(*) as item_count,
    'invoice_fee' as row_type,
    $unrestricted as GLDIMFUNDING
FROM civicrm_value_contribution_settlement s
  LEFT JOIN civicrm_contribution c ON c.id = s.entity_id
  LEFT JOIN civicrm_value_1_gift_data_7 gift ON c.id = gift.entity_id
WHERE (%1 = settlement_batch_reference)
  AND ( settled_fee_amount <> 0)
  $gatewayLevelTrxnIncludeClause
  AND is_template = 0
GROUP BY s.settlement_batch_reference, EXCH_RATE_DATE
UNION ALL
-- Adjustments part.
-- Deposit Corrections GL code 43495.
-- dept_id based on fees until advised otherwise
SELECT
-- note GROUP BY here....
    CONCAT('Contribution Revenue ', '{$dateDescription}' ) as DESCRIPTION,
    43495 as ACCT_NO,
    $feeDeptIDClause as DEPT_ID,
    -- @todo - not always donations at the end of memo
    CONCAT(SUBSTRING_INDEX(%1, '_', 1) , ' | ', s.settlement_currency, ' | $dateDescription | ', COUNT(*), ' | ', ' Adjustment') as MEMO,
    IF(SUM(COALESCE(-settled_fee_amount, 0)) >= 0, SUM(COALESCE(-settled_fee_amount, 0)),0) as DEBIT,
    IF(SUM(COALESCE(-settled_fee_amount, 0)) >= 0, 0, SUM(COALESCE(settled_fee_amount, 0)))  as CREDIT,
    s.settlement_currency as CURRENCY,
    $batchExchangeRateDateClause as EXCH_RATE_DATE,
    '' as GLENTRY_PROJECTID,
    0 as is_endowment,
    '' as fund_designation_basis,
    COUNT(*) as item_count,
    'adjustment' as row_type,
    $unrestricted as GLDIMFUNDING
FROM civicrm_value_contribution_settlement s
  LEFT JOIN civicrm_contribution c ON c.id = s.entity_id
  LEFT JOIN civicrm_value_1_gift_data_7 gift ON c.id = gift.entity_id
WHERE (%1 = settlement_batch_reference)
  AND ( settled_fee_amount <> 0)
  AND trxn_id LIKE 'adyen adjustment%'
  AND is_template = 0
GROUP BY s.settlement_batch_reference, EXCH_RATE_DATE
";
  }

  /**
   * Get the relevant clause to separate gateway level transactions into separate rows.
   *
   * Get the clause that finds the fees imposed that are not tied to transactions, rounding
   * or adjustments that are not tied to transactions.
   *
   * We exclude them from the main select & add them in by union to give the right memo details.
   * @return void
   */
  private function getGatewayLevelTransactionExcludeClause(): string {
    $gateway = $this->getAuditGateway();
    // COALESCE guards against NULL trxn_id, where "NULL NOT LIKE '...'" is
    // NULL, silently dropping the row from this clause and its inverse below.
    return "(COALESCE(trxn_id, '') NOT LIKE '{$gateway} transaction%'
      AND COALESCE(trxn_id, '') NOT LIKE '{$gateway} invoice%'
      AND COALESCE(trxn_id, '') NOT LIKE '{$gateway} rounding%'
      AND COALESCE(trxn_id, '') NOT LIKE '{$gateway} fee%'
      AND COALESCE(trxn_id, '') NOT LIKE '{$gateway} deposit%'
    )";
  }

  private function getGatewayLevelTransactionExcludeAdjustmentClause(): string {
    $gateway = $this->getAuditGateway();
    return "(
      COALESCE(trxn_id, '') NOT LIKE '{$gateway} adjustment%'
    )";
  }

  /**
   * @return array|string|string[]|null
   */
  private function getGatewayLevelTrxnIncludeClause(): string|array|null {
    $gatewayLevelTrxnIncludeClause = str_replace('NOT LIKE', 'LIKE', $this->getGatewayLevelTransactionExcludeClause());
    return str_replace(' AND ', ' OR ', $gatewayLevelTrxnIncludeClause);
  }

  /**
   * The account the contribution is coded to, from Gift_Data.gl_code.
   *
   * The stored code has a GL prefix (GL43485) that the journal doesn't use.
   * A contribution with no GL code gets an empty ACCT_NO, which is reported
   * as an error and stops the batch closing.
   *
   * @return string
   */
  private function getGLCodeClause(): string {
    return 'SUBSTRING(gift.gl_code, 3)';
  }

  /**
   * A contribution's fund_designation_basis - see FinanceConstants.
   *
   * The same rule as getFundDesignationBasisClause(), for one contribution.
   */
  public static function getFundDesignationBasis(bool $isEndowmentGift, ?string $glCode, ?string $donorSpecified): string {
    if ((string) $donorSpecified !== '') {
      return FinanceConstants::FUND_DESIGNATION_BASIS_DONOR_SPECIFIED;
    }
    if ($isEndowmentGift && $glCode === 'GL' . FinanceConstants::GL_PLANNED_GIFTS) {
      return FinanceConstants::FUND_DESIGNATION_BASIS_BOARD_DESIGNATED;
    }
    return '';
  }

  /**
   * The row's fund_designation_basis - see getFundDesignationBasis().
   *
   * An empty Donor Specified is NULL or '' - neither is <> ''.
   */
  private function getFundDesignationBasisClause(): string {
    $endowmentFinancialType = array_column(\Civi::entity('Contribution')->getOptions('financial_type_id'), 'id', 'name')['Endowment Gift'];
    return "CASE
      WHEN gift.donor_specified_340 <> '' THEN '" . FinanceConstants::FUND_DESIGNATION_BASIS_DONOR_SPECIFIED . "'
      WHEN c.financial_type_id = $endowmentFinancialType AND gift.gl_code = 'GL" . FinanceConstants::GL_PLANNED_GIFTS . "' THEN '" . FinanceConstants::FUND_DESIGNATION_BASIS_BOARD_DESIGNATED . "'
      ELSE '' END";
  }

  /**
   * EXCH_RATE_DATE of a donation or its fee - in a non-USD batch of a gateway
   * in FinanceConstants::CONTRIBUTION_DATE_EXCHANGE_RATE_GATEWAYS, the date
   * the gift was given: its settlement date, else its receive date. Lines are
   * grouped by it. Otherwise, & for interest, the batch's - USD needs no
   * exchange rate.
   *
   * @throws \CRM_Core_Exception
   */
  private function getExchangeRateDateClause(): string {
    $batchDate = "'" . $this->getBatchDate() . "'";
    if ($this->batch['batch_data.settlement_currency'] === 'USD'
      || !in_array($this->getAuditGateway(), FinanceConstants::CONTRIBUTION_DATE_EXCHANGE_RATE_GATEWAYS, TRUE)) {
      return $batchDate;
    }
    return "IF(gift.gl_code = 'GL" . FinanceConstants::GL_INTEREST . "', $batchDate, DATE_FORMAT(COALESCE(s.settlement_date, c.receive_date), '%m/%d/%Y'))";
  }

  /**
   * The batch's settlement date, m/d/Y.
   */
  private function getBatchDate(): string {
    return date('m/d/Y', strtotime($this->batch['batch_data.settlement_date']));
  }

  /**
   * Is the row coded to a major gifts account?
   *
   * Note getGLCodeClause()
   */
  private function getIsMajorGift(): string {
    return $this->getGLCodeClause() . ' IN (' . implode(', ', FinanceConstants::GL_MAJOR_GIFTS_ACCOUNTS) . ')';
  }

  /**
   * @return string
   */
  private function getDeptIDClause(): string {
    // Endowment journals carry no cost centre. This is the SQL empty-string
    // literal, not a PHP empty string - the clause is interpolated as
    // "$deptIDClause as DEPT_ID", so dropping it would leave a bare alias.
    return $this->isEndowmentGateway() ? "''" : "-- cost centre: CC-1004 for major gifts, CC-1005 for online fundraising.
    IF(" . $this->getIsMajorGift() . ", 'CC-1004', 'CC-1005')";
  }

  /**
   * DEPT_ID for a foundation line coded to $account - the rule
   * getDeptIDClause() applies in SQL. Endowment lines have none.
   */
  public static function getFoundationDeptID(string|int $account): string {
    return in_array((int) $account, FinanceConstants::GL_MAJOR_GIFTS_ACCOUNTS, TRUE) ? 'CC-1004' : 'CC-1005';
  }

  /**
   * Cost centre for fee, invoice-fee & adjustment rows: CC-1014, or none on
   * endowment journals (CC-1014 is not a valid department there - T444243).
   */
  private function getFeeDeptIDClause(): string {
    return $this->isEndowmentGateway() ? "''" : "'CC-1014'";
  }

  /**
   * GLDIMFUNDING for a revenue row of the batch's own journal - as
   * FinanceConstants::getFunding(): all revenue in the endowment, only GL43428
   * in the foundation.
   */
  private function getRestrictionsClause(): string {
    $isRestricted = $this->isEndowmentGateway()
      ? $this->getGLCodeClause() . ' BETWEEN 43000 AND 43999'
      : $this->getGLCodeClause() . ' = ' . FinanceConstants::GL_MAJOR_GIFTS_RESTRICTED;
    return 'IF(' . $isRestricted . ", '" . FinanceConstants::FUNDING_TEMPORARILY_RESTRICTED . "', '" . FinanceConstants::FUNDING_UNRESTRICTED . "')";
  }

  /**
   * GL Code for a fee row: generally GL_FEE_DEFAULT except for cck
   * which has different overrides for foundation & endowment accounts.
   *
   * @return string
   */
  private function getFeeAccountCode(): string {
    return (string) (FinanceConstants::GATEWAY_ACCOUNTS_FEE_GL_CODES[$this->getGatewayAccountName()] ?? FinanceConstants::GL_FEE_DEFAULT);
  }

  /**
   * @return string
   * @throws \CRM_Core_Exception
   */
  private function getVendorCode(): string {
    $account = $this->getGatewayAccount();
    if ($this->isEndowmentGateway() && !empty($account['vendor_code_endowment'])) {
      return $account['vendor_code_endowment'];
    }
    // Vendor code is optional - e.g. wire & ach have no vendor in Intacct.
    return (string) ($account['vendor_code_foundation'] ?? '');
  }

  /**
   * Is this batch's gateway account an Endowment gateway account.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  private function isEndowmentGateway(): bool {
    return (bool) $this->getGatewayAccountValue('is_endowment');
  }

  /**
   * The gateway the audit process uses as the trxn_id prefix, e.g. stripe
   * for the stripemg account.
   *
   * @throws \CRM_Core_Exception
   */
  public function getAuditGateway(): string {
    return $this->getGatewayAccountValue('gateway');
  }

  /**
   * The name of the batch's gateway account, e.g. paypalfrup.
   *
   * @throws \CRM_Core_Exception
   */
  public function getGatewayAccountName(): string {
    return $this->getGatewayAccountValue('name');
  }

  /**
   * Get the appropriate csv writer.
   *
   * The writer is specific to the file and on instantiation creates the header.
   *
   * It WILL overwrite an existing file.
   *
   * @param string $type
   * @param string $sourceInstance
   * @param string $destinationInstance
   *
   * @return Writer
   * @throws \League\Csv\Exception
   */
  public function getWriter(string $type, string $sourceInstance, string $destinationInstance): Writer {
    // Named for the instance the journal is pushed to.
    $fromTo = $type === 'source' ? "{$sourceInstance}_to_{$destinationInstance}" : "{$destinationInstance}_from_{$sourceInstance}";
    if (!isset($this->writers[$fromTo])) {
      $this->writers[$fromTo] = self::createJournalCsvWriter($this->getFilePath($fromTo, TRUE));
    }
    return $this->writers[$fromTo];
  }

  /**
   * Get the writer for this batch's reclassification journals.
   *
   * Normal gateways reclassify endowment rows from the foundation to the
   * endowment instance, endowment gateways the reverse.
   *
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\Exception
   */
  public function getJournalWriter(): JournalWriter {
    [$source, $destination] = $this->isEndowmentGateway() ? ['endowment', 'foundation'] : ['foundation', 'endowment'];
    return new JournalWriter($this->getWriter('source', $source, $destination), $this->getWriter('destination', $source, $destination), $source, $destination, $this->getGatewayAccount());
  }

  /**
   * Create a journal csv file, overwriting any existing one.
   *
   * Rows are written as FinanceConstants::JOURNAL_HEADERS - other keys
   * (e.g is_endowment) are left out.
   *
   * @throws \League\Csv\Exception
   */
  public static function createJournalCsvWriter(string $filePath): Writer {
    $writer = Writer::from($filePath, 'w');
    $writer->insertOne(FinanceConstants::JOURNAL_HEADERS);
    $writer->addFormatter(fn(array $row): array => array_map(fn(string $header) => $row[$header] ?? '', FinanceConstants::JOURNAL_HEADERS));
    return $writer;
  }

  /**
   * The batch's primary journal, pushed to the instance its gateway deposits to.
   *
   * @throws \CRM_Core_Exception
   */
  public function getPrimaryJournalFile(bool $isDraft = FALSE): array {
    $isEndowmentGateway = $this->isEndowmentGateway();
    return [
      'file' => $this->getFilePath('primary_journal', $isDraft),
      'is_journal' => TRUE,
      'instance' => $isEndowmentGateway ? 'endowment' : 'foundation',
      'suffix' => '',
      'journal_type' => 'primary_journal',
    ];
  }

  /**
   * The batch's journal files on disk, as drafts or final files. e.g. for
   * adyen_1235_USD there will be a primary journal file and other types as
   * relevant.
   *
   * [
   *   'journal_file' => [
   *     'file' => '/path/adyen_1235_USD_primary_journal.csv',
   *     'is_journal' => TRUE,
   *     'instance' => 'foundation',
   *     'suffix' => '',
   *     'journal_type' => 'primary_journal',
   *   ],
   *   // As relevant from the list below.
   *   'journal_foundation_to_endowment' => [...],
   *   'journal_endowment_from_foundation' => [...],
   *   'journal_foundation_board_designated' => [...],
   *   'journal_endowment_board_designated' => [...],
   * ]
   *
   * @throws \CRM_Core_Exception
   */
  public function getJournalFiles(bool $isDraft = FALSE): array {
    $journalFiles = ['journal_file' => $this->getPrimaryJournalFile($isDraft)];
    foreach ($this->getTransferJournalFiles($isDraft) + $this->getBoardDesignatedJournalFiles($isDraft) as $key => $file) {
      if (file_exists($file['file'])) {
        $journalFiles[$key] = $file;
      }
    }
    return $journalFiles;
  }

  /**
   * The pair of journal files for board designated gifts on an endowment
   * gateway - see BoardDesignationJournalWriter.
   */
  public function getBoardDesignatedJournalFiles(bool $isDraft = FALSE): array {
    $files = [];
    foreach (['foundation', 'endowment'] as $instance) {
      $journalType = $instance . '_board_designated';
      $files['journal_' . $journalType] = ['file' => $this->getFilePath($journalType, $isDraft), 'is_journal' => TRUE, 'instance' => $instance, 'suffix' => 'b', 'journal_type' => $journalType];
    }
    return $files;
  }

  /**
   * @throws \CRM_Core_Exception
   * @throws \League\Csv\Exception
   */
  public function getBoardDesignationJournalWriter(): BoardDesignationJournalWriter {
    return new BoardDesignationJournalWriter(
      $this->getJournalTypeWriter('foundation_board_designated'),
      $this->getJournalTypeWriter('endowment_board_designated'),
      $this->getGatewayAccount()
    );
  }

  /**
   * The draft journal csv for a journal type, created once.
   *
   * @throws \League\Csv\Exception
   */
  private function getJournalTypeWriter(string $journalType): Writer {
    if (!isset($this->writers[$journalType])) {
      $this->writers[$journalType] = self::createJournalCsvWriter($this->getFilePath($journalType, TRUE));
    }
    return $this->writers[$journalType];
  }

  /**
   * Is the row board designated revenue - see FinanceConstants.
   */
  public static function isBoardDesignated(array $row): bool {
    return ($row['fund_designation_basis'] ?? '') === FinanceConstants::FUND_DESIGNATION_BASIS_BOARD_DESIGNATED
      && in_array($row['row_type'], ['donation', 'refund'], TRUE);
  }

  /**
   * Has Intacct confirmed any of the batch's journals?
   *
   * @throws \CRM_Core_Exception
   */
  public function hasRemoteJournal(): bool {
    return (bool) $this->getConfirmedJournalTypes();
  }

  /**
   * The types of the batch's journals Intacct has confirmed - see BatchJournal.
   *
   * @return string[]
   * @throws \CRM_Core_Exception
   */
  public function getConfirmedJournalTypes(): array {
    return BatchJournal::get(FALSE)
      ->addSelect('journal_type')
      ->addWhere('batch_id', '=', $this->batch['id'])
      ->addWhere('remote_identifier', 'IS NOT EMPTY')
      ->execute()->column('journal_type');
  }

  /**
   * The pair of journal files for this batch's cross-instance transfer.
   *
   * Each is named for the instance it is pushed to - e.g. on a normal
   * gateway foundation_to_endowment is the foundation side.
   *
   * @throws \CRM_Core_Exception
   */
  public function getTransferJournalFiles(bool $isDraft = FALSE): array {
    $isEndowmentGateway = $this->isEndowmentGateway();
    $from = $isEndowmentGateway ? 'endowment' : 'foundation';
    $to = $isEndowmentGateway ? 'foundation' : 'endowment';
    $suffix = $isEndowmentGateway ? 'f' : 'e';
    return [
      "journal_{$from}_to_{$to}" => ['file' => $this->getFilePath("{$from}_to_{$to}", $isDraft), 'is_journal' => TRUE, 'instance' => $from, 'suffix' => $suffix, 'journal_type' => "{$from}_to_{$to}"],
      "journal_{$to}_from_{$from}" => ['file' => $this->getFilePath("{$to}_from_{$from}", $isDraft), 'is_journal' => TRUE, 'instance' => $to, 'suffix' => $suffix, 'journal_type' => "{$to}_from_{$from}"],
    ];
  }

  /**
   * @param string $type
   * @param bool $isDraft
   *   Files are written as drafts, & only finalised (see finaliseFile())
   *   once Intacct confirms a journal - so the final files are always what
   *   was sent.
   */
  public function getFilePath(string $type, bool $isDraft = FALSE): string {
    return self::getRenamedLegacyFile(\Civi::settings()->get('wmf_audit_intact_files') . '/' . $this->getSafeFileName($this->batch['name']) . '_' . $type . ($isDraft ? self::DRAFT_SUFFIX : '') . '.csv');
  }

  /**
   * Primary journal files were _journals.csv until named for their journal
   * type - rename an old one as it's accessed, or use it as is if that fails.
   *
   * Temporary, until the old files have all been renamed.
   */
  public static function getRenamedLegacyFile(string $path): string {
    $legacyPath = preg_replace('/_primary_journal(' . preg_quote(self::DRAFT_SUFFIX, '/') . ')?\.csv$/', '_journals$1.csv', $path);
    if ($legacyPath === $path || file_exists($path) || !file_exists($legacyPath)) {
      return $path;
    }
    return rename($legacyPath, $path) ? $path : $legacyPath;
  }

  /**
   * The batch's generated files on disk (journals, details & transfers).
   *
   * @return array{final: string[], draft: string[]}
   */
  public function getFilesOnDisk(): array {
    $files = ['final' => [], 'draft' => []];
    foreach (glob(\Civi::settings()->get('wmf_audit_intact_files') . '/' . $this->getSafeFileName($this->batch['name']) . '_*.csv') ?: [] as $file) {
      $files[str_ends_with($file, self::DRAFT_SUFFIX . '.csv') ? 'draft' : 'final'][] = $file;
    }
    return $files;
  }

  /**
   * Remove the batch's files, draft & final.
   *
   * For use before regenerating an unlocked batch, when no file on disk is
   * the record of what was sent - e.g. a transfer journal from an earlier
   * generation that this one won't write.
   */
  public function deleteFiles(): void {
    foreach ([TRUE, FALSE] as $isDraft) {
      $files = [$this->getFilePath('primary_journal', $isDraft), $this->getFilePath('details', $isDraft)];
      foreach ($this->getTransferJournalFiles($isDraft) + $this->getBoardDesignatedJournalFiles($isDraft) as $journalFile) {
        $files[] = $journalFile['file'];
      }
      foreach ($files as $file) {
        if (file_exists($file) && !unlink($file)) {
          throw new \CRM_Core_Exception('Could not delete ' . $file);
        }
      }
    }
  }

  /**
   * Rename a draft file to its final name.
   *
   * @return string
   *   The final path.
   *
   * @throws \CRM_Core_Exception
   */
  public function finaliseFile(string $draftPath): string {
    $draftEnding = self::DRAFT_SUFFIX . '.csv';
    if (!str_ends_with($draftPath, $draftEnding)) {
      return $draftPath;
    }
    $finalPath = substr($draftPath, 0, -strlen($draftEnding)) . '.csv';
    if (!rename($draftPath, $finalPath)) {
      throw new \CRM_Core_Exception('Could not finalise ' . $draftPath);
    }
    return $finalPath;
  }

  /**
   * Batch names follow gateway_middle_currency (e.g adyen_1128_USD), but the
   * middle piece of a Manual Batch can be free text (e.g a wire description)
   * containing characters - "/" in particular - that aren't safe as part of
   * a path. Sanitize only that middle piece, replacing anything that isn't
   * alphanumeric (including any "_" already in there) with "-", so the
   * gateway_..._currency structure (relied on elsewhere, e.g.
   * BatchFileComparer) stays intact and the only underscores left are the
   * two delimiters.
   *
   * e.g "wire_WIRE FROM 1/MICHAEL BERNARD_USD" becomes
   * "wire_WIRE-FROM-1-MICHAEL-BERNARD_USD".
   */
  private function getSafeFileName(string $batchName): string {
    $parts = explode('_', $batchName);
    if (count($parts) < 3) {
      return preg_replace('/[^a-zA-Z0-9_-]+/', '-', $batchName);
    }
    $gateway = array_shift($parts);
    $currency = array_pop($parts);
    $middle = preg_replace('/[^a-zA-Z0-9-]+/', '-', implode('_', $parts));
    return $gateway . '_' . $middle . '_' . $currency;
  }

  /**
   * The batch's GatewayAccount record, loaded once.
   *
   * @throws \CRM_Core_Exception
   */
  private function getGatewayAccount(): array {
    if (isset($this->gatewayAccount)) {
      return $this->gatewayAccount;
    }
    $accountID = $this->batch['batch_data.settlement_gateway_account_id'] ?? NULL;
    if (!$accountID) {
      throw new \CRM_Core_Exception(ts('No gateway account set for batch %1', [1 => $this->batch['name']]));
    }
    $gatewayAccount = GatewayAccount::get(FALSE)
      ->addSelect('name', 'gateway', 'is_endowment', 'vendor_code_foundation', 'vendor_code_endowment', 'balancing_account_foundation')
      ->addWhere('id', '=', $accountID)
      ->execute()->first();
    if (!$gatewayAccount) {
      throw new \CRM_Core_Exception(ts('Gateway account %1 not found for batch %2', [1 => $accountID, 2 => $this->batch['name']]));
    }
    return $this->gatewayAccount = $gatewayAccount;
  }

  private function getGatewayAccountValue(string $value): mixed {
    return $this->getGatewayAccount()[$value];
  }

  /**
   * The account the batch's balancing (reversal) rows are journaled to.
   *
   * @throws \CRM_Core_Exception
   */
  public function getBalancingAccountCode(string $currency): int {
    $balancingAccount = $this->getGatewayAccountValue('balancing_account_foundation');
    if ($balancingAccount === FinanceConstants::BALANCING_ACCOUNT_HARD_CODED) {
      // Varies by currency - not yet representable as a single value on the
      // GatewayAccount record (see GatewayAccount_paypal in GatewayAccount.mgd.php).
      $balancingAccount = FinanceConstants::PAYPAL_REVERSAL_ACCOUNT_CODES_BY_CURRENCY[$currency] ?? NULL;
    }
    if (!$balancingAccount) {
      throw new \CRM_Core_Exception('No balancing account for batch ' . $this->batch['name'] . ' in ' . $currency);
    }
    return (int) $balancingAccount;
  }

}
