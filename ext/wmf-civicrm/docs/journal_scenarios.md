# Journal scenarios

[journal-scenarios/](journal-scenarios) holds example Intacct journals, generated from the journal code:

- [journal-scenarios.md](journal-scenarios/journal-scenarios.md) - each scenario's journals as tables.
- [intacct_journals.html](journal-scenarios/intacct_journals.html) - the same scenarios with filters - open it in a browser.
  Links can set the filters - e.g. `intacct_journals.html?destination=foundation`, `?via=cck&currency=eur`,
  `?deposit=endowment&from_destination=board_designated` or `#C20` for one scenario - and the URL keeps them as you
  click, so copy it to link to a view.
- [scenarios.json](journal-scenarios/scenarios.json) - the data both are built from.

The `JournalScenariosTest` unit test generates the journals from the current code & fails if they differ from these
files - so they always show what the code does. A change that alters the journals needs to regenerate them & commit the
new version with the change.

## Regenerating

To regenerate the files:

```bash
wmf-cv api4 WMFAudit.generateJournalScenarios isWrite=1
```

The api creates contacts, contributions, batches & financial data adjustments, runs them through
`WMFAudit.generateBatch` (dry run) & `Batch.generateAdjustmentJournals`, reads the journals they write & then deletes it
all. It won't run where the `environment` setting is Production - or isn't set, as that counts as Production.

## Options

| Option | |
|---|---|
| `isWrite=1` | Write the files to `docs/journal-scenarios` & return their names & sizes. Without it the api returns the scenarios & the files' contents. |
| `isKeepData=1` | Leave the scenario data in place, to test against locally - contacts with source `WMFAudit.generateJournalScenarios` & their contributions, batches with `_journalscenario` in the name, & the corrections' financial data adjustments & their `adjustment_{id}_USD` batches. The next run deletes it first. The donation batches are left `total_verified` & the adjustments pending, so the next `WMFAudit.generateBatch` & `WMFAudit.generateAdjustmentBatch` runs would pick them up & push them. |

e.g. to set up the scenarios to test against:

```bash
wmf-cv api4 WMFAudit.generateJournalScenarios isWrite=1 isKeepData=1
```

## Adding scenarios

In `Civi\Api4\Action\WMFAudit\GenerateJournalScenarios`:

- `DEPOSITS` - the deposits: gateway account, which entity, the gateway, the currency, the fee, the dates the gifts
  were given, the GL codes it takes & any interest. CC&K takes bequests (43461) - three gifts, two given on one date,
  with a few dollars of interest (45050) - in USD & EUR, as its non-USD donation lines other than interest take
  EXCH_RATE_DATE from the date given.
- `GIFTS` - the gift types: GL code, who the gift is intended for & the contribution's values. Each is a donation
  scenario for every deposit that takes its GL code.
- `CORRECTED_DEPOSITS` - the deposits whose gift types are corrected between each other.
- `CORRECTION_PARTNERS` - corrections cover every pair of gift types, except these, which are only corrected to & from
  their partner.
- `ACCOUNT_NAMES` - the name shown for each account.

The explorer page is built from `templates/journal-scenarios/explorer.html` - add a new revenue account to its
`ACCOUNTS` filter there.
