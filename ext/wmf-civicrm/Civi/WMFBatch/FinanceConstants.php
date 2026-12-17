<?php

namespace Civi\WMFBatch;

/**
 * Constants that more than one of the finance batch classes has to agree on.
 *
 * GL accounts and locations today - the class is named for that role rather
 * than for whatever happens to be in it.
 */
final class FinanceConstants {

  /**
   * Prefix for the lock keyed on Batch.name.
   *
   * Held while a batch is exported, and while a correction to one of its
   * contributions is recorded, so the two cannot interleave. Lives here
   * rather than on either of those because the lock only works if they name
   * it identically.
   */
  const BATCH_LOCK_PREFIX = 'data.finance_batch.';

  /**
   * Prefix for the lock keyed on a FinancialDataAdjustment id.
   *
   * Held while an adjustment is given a batch, so two reservation runs
   * cannot both decide the same adjustment still needs one.
   */
  const ADJUSTMENT_LOCK_PREFIX = 'data.finance_adjustment.';

  // Balancing accounts for a transfer between the wmf (foundation) and
  // endowment instances. Each instance uses the same balancing account
  // whichever direction the transfer is going.
  const GL_BALANCING_ACCOUNT_ENDOWMENT_INSTANCE = 11110;
  const GL_BALANCING_ACCOUNT_WMF_INSTANCE = 27375;

  const LOCATION_ID_WMF = '100-WMF';
  const LOCATION_ID_ENDOWMENT = '300-END';

  // Default GL account for a fee row (see getFeeAccountCodeClause()).
  const GL_FEE_DEFAULT = 60917;

  const GL_ENDOWMENT_MEMO_SUFFIX = 'Earmarked for Endowment from WMF';

  /**
   * Journal row types, with the label used in the details file.
   */
  const JOURNAL_ROW_TYPES = [
    'donation' => 'Donations',
    'refund' => 'Refunds',
    'donation_fee' => 'Donation Fees',
    'invoice_fee' => 'Invoice Fees',
    'adjustment' => 'Adjustment',
    'balancing' => 'Balancing',
  ];

  /**
   * The columns of a journal csv file, in order.
   *
   * Not all of these are used - they are part of the finance spec but when
   * we push journals to Intacct we only use a subset.
   */
  const JOURNAL_HEADERS = [
    'DONOTIMPORT',
    'JOURNAL',
    'DATE',
    'REVERSEDATE',
    'REFERENCE_NO',
    'LINE_NO',
    'ACCT_NO',
    'LOCATION_ID',
    'DEPT_ID',
    'DOCUMENT',
    'DEBIT',
    'CREDIT',
    'SOURCEENTITY',
    'CURRENCY',
    'EXCH_RATE_DATE',
    'EXCH_RATE_TYPE_ID',
    'EXCHANGE_RATE',
    'STATE',
    'ALLOCATION_ID',
    'BILLABLE',
    'GLDIMEVENT_ID',
    'GLDIMFUNDING',
    'GLENTRY_PROJECTID',
    'GLENTRY_CLASSID',
    'GLENTRY_CUSTOMERID',
    'GLENTRY_VENDORID',
    'GLENTRY_ITEMID',
    'GLENTRY_EMPLOYEEID',
    'DESCRIPTION',
    'MEMO',
  ];

  /**
   * The GL accounts that are major gifts.
   *
   * These take the major gifts cost centre rather than the online
   * fundraising one - see getDeptIDClause(). The account a row is coded to
   * is what decides that, not the gift's own is_major_gift flag, so that a
   * row coded to a major gifts account is costed as one however it got
   * there.
   */
  const GL_MAJOR_GIFTS_ACCOUNTS = [
    // Unrestricted - Large ($10K+) & Assigned.
    43485,
    // Unrestricted - Donor Advised Funds <$10K.
    43486,
    // Unrestricted - <$10K.
    43487,
    // Unrestricted - Workplace Giving.
    43488,
    // Unrestricted - Alternative and Other.
    43489,
    // Planned Gifts (bequests, retirement checks).
    43461,
    self::GL_MAJOR_GIFTS_RESTRICTED,
  ];

  /**
   * The major gifts account that is restricted funding based on the value in Gift_Data.Fund being 'Restricted'.
   *
   * Note that as of Dec 2026 it's unclear if this is being written entirely out of the spec
   * or kept for the 1-2 gifts per year that truly hold very specific restrictions.
   */
  const GL_MAJOR_GIFTS_RESTRICTED = 43428;

  /**
   * Planned Gifts (bequests, retirement checks).
   */
  const int GL_PLANNED_GIFTS = 43461;

  /**
   * Interest Income - e.g. interest paid on a bequest.
   */
  const int GL_INTEREST = 45050;

  /**
   * Why a contribution's money is in its fund - its fund_designation_basis.
   *
   * Donor specified: Gift_Data.Donor_Specified is set. Board designated: a
   * planned gift for the endowment that the donor didn't specify, so the
   * board's Remit of Planned Gifts resolution put it there. Otherwise blank.
   */
  const string FUND_DESIGNATION_BASIS_DONOR_SPECIFIED = 'donor_specified';
  const string FUND_DESIGNATION_BASIS_BOARD_DESIGNATED = 'board_designated';

  /**
   * Gift_Data.Donor_Specified values.
   */
  const string DONOR_SPECIFIED_ENDOWMENT_FUND = '1';
  const string DONOR_SPECIFIED_FOUNDATION = '2';

  /**
   * Board designated planned gifts: the foundation grants the revenue to the
   * endowment (Grant Expense), which holds it as Board Designated donations.
   */
  const int GL_GRANT_EXPENSE = 60333;
  const int GL_BOARD_DESIGNATED = 43433;

  /**
   * DEPT_ID on the board designated Grant Expense & payable lines - for now,
   * until Finance confirms it.
   */
  const string BOARD_DESIGNATED_DEPT_ID = 'CC-1004';

  /**
   * Intacct nsp::funding dimension keys, by GLDIMFUNDING label.
   *
   * Same in both instances - see FinanceIntegration.getFields & getFunding().
   */
  const array FUNDING_DIMENSION_KEYS = [
    self::FUNDING_TEMPORARILY_RESTRICTED => 10002,
    self::FUNDING_PERMANENTLY_RESTRICTED => 10003,
    self::FUNDING_UNRESTRICTED => 10004,
  ];

  /**
   * GLDIMFUNDING labels.
   */
  const string FUNDING_TEMPORARILY_RESTRICTED = 'Temporarily Restricted';
  const string FUNDING_PERMANENTLY_RESTRICTED = 'Permanently Restricted';
  const string FUNDING_UNRESTRICTED = 'Unrestricted';

  const BALANCING_ACCOUNT_HARD_CODED = 'determined_in_code';

  /**
   * Reversal/balancing account codes, by currency, for gateways whose
   * GatewayAccount.balancing_account_foundation is BALANCING_ACCOUNT_HARD_CODED
   * (varies by currency - not yet representable as a single value on the
   * GatewayAccount record, see GatewayAccount_paypal in GatewayAccount.mgd.php).
   */
  const PAYPAL_REVERSAL_ACCOUNT_CODES_BY_CURRENCY = [
    'USD' => 10900,
    'CAD' => 10901,
    'EUR' => 10902,
    'GBP' => 10903,
    'JPY' => 10904,
    'AUD' => 10906,
    'NZD' => 10907,
    'HKD' => 10908,
    'SGD' => 10909,
    'CHF' => 10910,
    'SEK' => 10911,
    'NOK' => 10912,
    'DKK' => 10913,
    'PLN' => 10914,
    'HUF' => 10915,
    'CZK' => 10916,
    'BRL' => 10917,
    'ILS' => 10918,
    'MXN' => 10919,
    'PHP' => 10920,
    'THB' => 10921,
    'TWD' => 10922,
    'ZAR' => 10925,
    'KRW' => 10926,
  ];

  /**
   * Gateway-keyed override of GL_FEE_DEFAULT, split by whether the batch's
   * own gateway account is a foundation or endowment account.
   *
   * Only CCK (Chisholm Chisholm & Kilpatrick, who process bequests) need this today.
   */
  const GATEWAY_ACCOUNTS_FEE_GL_CODES = [
    'cck' => 60931,
    'cckendowment' => 60932,
  ];

  /**
   * Audit gateways whose statements can arrive long after the gift (Finance's
   * "Foreign Exchange for Offline Donations"), so the EXCH_RATE_DATE of their
   * non-USD donation & fee lines is the date the gift was given - see
   * JournalGenerator::getExchangeRateDateClause().
   */
  const array CONTRIBUTION_DATE_EXCHANGE_RATE_GATEWAYS = ['cck'];

  /**
   * A line's GLDIMFUNDING.
   *
   * Per Finance only revenue (43xxx) is restricted: all of it in the
   * endowment, but in the foundation only a gift coded restricted (GL43428),
   * which Accounting instructs Advancement to do a couple of times a year
   * (e.g. a grant for a specific project). Fee, cash, balancing, transfer
   * (27375 / 11110) & Grant Expense lines are always Unrestricted.
   */
  public static function getFunding(int $account, bool $isEndowmentEntity): string {
    return self::isIncomeAccount($account) && ($isEndowmentEntity || $account === self::GL_MAJOR_GIFTS_RESTRICTED)
      ? self::FUNDING_TEMPORARILY_RESTRICTED : self::FUNDING_UNRESTRICTED;
  }

  /**
   * Is the GL account an income (43xxx) account - the only kind that can be
   * restricted, see getFunding().
   */
  public static function isIncomeAccount(int $account): bool {
    return $account >= 43000 && $account <= 43999;
  }

}
