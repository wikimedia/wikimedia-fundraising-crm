# WMF CiviCRM — AI contributor notes

This repo is the Wikimedia Foundation fundraising CiviCRM site. CiviCRM core is in `core/`; WMF code is mostly in `ext/` (especially `ext/wmf-civicrm`). Also read `core/AGENTS.md` — tools don't pick it up from here automatically.

## Code style

Follow the Drupal coding standard, as CiviCRM does:

- Two-space indentation, no tabs, no trailing whitespace.
- Opening braces on the same line; `else`, `elseif`, `catch` and `finally` start a new line after the closing brace (`}` then `else {` on the next line).
- `TRUE`, `FALSE` and `NULL` in uppercase.
- A space after control keywords (`if (`, `foreach (`) and around operators; none inside parentheses.

## Core APIs

Before calling a CiviCRM core method, check its docblock for `@deprecated` and use the replacement it names. Deprecated methods are common in training data and older code in this repo, so "it's used elsewhere" is not a reason to use one.

Common cases:

- `CRM_Core_PseudoConstant::get()`, `::getKey()`, `::getName()` → `Civi::entity('Entity')->getOptions('field')`, which returns rows with `id`, `name` and `label`, e.g. `array_column(Civi::entity('Contribution')->getOptions('contribution_status_id'), 'id', 'name')`. In APIv4 calls, prefer the `:name` / `:label` field suffix over looking up IDs at all.
- Use APIv4 rather than APIv3 for new code.

## Strings

Use the multibyte functions — `mb_strtolower()`, `mb_strtoupper()`, `mb_substr()`, `mb_strlen()` etc. — rather than `strtolower()`, `strtoupper()`, `substr()`, `strlen()`. The plain functions work on bytes and only handle ASCII, so donor names, addresses and other international text get mangled or truncated mid-character. Use the multibyte versions even where the input is currently ASCII, so the code stays correct when it isn't.

`ucfirst()` and `ucwords()` have no direct `mb_` equivalent; use `mb_convert_case($s, MB_CASE_TITLE)` or `mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1)`.
