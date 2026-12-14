# wmf-civicrm

This extension is intended as a catch-all for WMF functionality that does not fit well elsewhere.
The goal is over time to move functionality from the drupal modules and to eventually
discontinue them to facilitate our move away from Drupal 7 & reduce CMS dependence.

## GL code allocation

The primary documentation for gl_codes and finance integration in on [wikitech](https://wikitech.wikimedia.org/wiki/Fundraising/Data_and_flow/Intacct)
but the flow chart assets are checked in here

`Civi\WMFHook\GLCode::getGLCode()` sets `Gift_Data.gl_code` on each contribution.
The first matching step decides the code. Source: [docs/gl_code_allocation.mermaid](docs/gl_code_allocation.mermaid).

![GL code allocation](images/gl_code_allocation.svg)

## Installation (CLI, Git)

Sysadmins and developers may clone the [Git](https://en.wikipedia.org/wiki/Git) repo for this extension and
install it with the command-line tool [cv](https://github.com/civicrm/cv).

```bash
git clone https://github.com/FIXME/wmf-civicrm.git
cv en wmf_civicrm
```

## Usage

(* FIXME: Where would a new user navigate to get started? What changes would they see? *)

## Known Issues

(* FIXME *)
