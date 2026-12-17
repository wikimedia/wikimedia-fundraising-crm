# Finance integration

The primary documentation for gl_codes and finance integration is on
[wikitech](https://wikitech.wikimedia.org/wiki/Fundraising/Data_and_flow/Intacct) - these are the assets checked in here.

## Audit processing

[intact_process.mermaid](intact_process.mermaid) - how each row of a gateway audit file is processed.

## Batch export

[intact_batch.mermaid](intact_batch.mermaid) - how settlement batches are picked up & their journals generated for
Intacct.

## GL code allocation

`Civi\WMFHook\GLCode::getGLCode()` sets `Gift_Data.gl_code` on each contribution.
The first matching step decides the code. Source: [gl_code_allocation.mermaid](gl_code_allocation.mermaid).

![GL code allocation](../images/gl_code_allocation.svg)

## Journal scenarios

[journal_scenarios.md](journal_scenarios.md) - example Intacct journals for each gift type & correction, generated from
the journal code, & how to regenerate them.
