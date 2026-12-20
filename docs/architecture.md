# Architecture and trade-offs

[Run the app](../README.md#first-run) · [Try the API](guide.md#read-only-api) · [Run the tests](operations.md#tests-and-quality-checks) · [Development time](#development-time)

A conversion reads from PostgreSQL. Only an import contacts FloatRates.
This keeps a slow feed out of the request path and lets users work during
an outage. The cost is that a working converter can show old rates. Each
result shows when FloatRates published its quote.

## From input to result

1. The [converter](../src/Twig/Components/CurrencyConverter.php) sends the amount
   and currency selection to the server through Symfony UX Live Components.
   Twig renders the updated values. This keeps validation and rounding in PHP
   at the cost of a server request when the input changes.
2. The [amount validator](../src/Conversion/MonetaryAmountValidator.php) checks
   the source currency's precision. The [rate repository](../src/Repository/ExchangeRateRepository.php)
   reads the latest quote for each pair in one query. A missing pair affects
   only that result.
3. The [amount converter](../src/Conversion/AmountConverter.php) applies the
   quotes and rounds each result. The [JSON API](../src/Controller/Api/)
   calls the same conversion code, so the two interfaces agree on the amount.

A target selection opens history without hiding the other results. The
component processes source and target changes together after hydration.
This preserves an explicit target when the browser sends both changes in one
request. A source change alone clears the old selection.

## Monetary precision and rounding

The [feed parser](../src/ExchangeRate/FloatRates/FloatRatesParser.php) preserves
decimal tokens before JSON decoding can turn them into binary floating-point
numbers. PostgreSQL stores rates as `NUMERIC` without a fixed scale. Brick Math
and Brick Money calculate with decimals. The API returns decimal strings so
clients can preserve the same precision.

A user entering `1.005` EUR gets a validation error. Rounding the input would
change the amount they asked to convert. The result is rounded once, to the
target currency's fraction digits. Half-even rounding avoids always rounding
exact ties upward. At two decimal places, `1.005` becomes `1.00` and `1.015`
becomes `1.02`.

For example, `100.00` EUR at `1.07116605` gives `107.116605` USD, displayed
as **107.12 USD**. Chart.js uses approximate values for plotting only.

## Pairs and directional quotes

[CurrencyPair](../src/Entity/CurrencyPair.php) stores EUR/USD and USD/EUR under
one key. PHP compares the codes byte by byte. PostgreSQL uses the `C` collation
for pair ordering so a database locale cannot change the key.

A publication stores both directions. Computing the reverse by division can
lose precision because the provider has already rounded its quotes.

- For the same publication time, each source feed's `rate` takes priority.
  If only the EUR feed arrives, its `inverseRate` supplies USD to EUR.
- A later USD feed can replace that fallback for the same instant. If two
  direct quotes disagree, the first stays in place and the importer logs the
  conflict.
- A different publication time creates a separate observation. Each pair can
  therefore have a different latest timestamp.

The [synchronizer tests](../tests/ExchangeRate/ExchangeRateSynchronizerTest.php)
cover both arrival orders, partial feeds, retries and conflicting quotes.

## Synchronization

[FloatRates](https://www.floatrates.com/json-feeds.html) updates its free JSON
feeds every 12 hours. The [scheduler](../src/Scheduler/ExchangeRateSchedule.php)
uses the same interval to avoid repeatedly fetching unchanged quotes. It
counts from worker startup. A check just before publication can leave the
previous quote on screen for nearly another 12 hours.

The CLI and scheduler run the import directly. The dashboard queues a job so
the administrator can leave the page while feeds download. The default
Doctrine transport lets the [queue](../src/ExchangeRate/PortalSynchronizationQueue.php)
save the job and its status in one transaction. This needs a running
[worker](operations.md#workers). Password recovery uses the same queue to keep
mail delivery outside the web request.

All imports share a [nonblocking lock](../src/ExchangeRate/LockedExchangeRateSynchronizer.php).
A competing run stops immediately. If the dashboard worker dies after writing
rates, Messenger may deliver the job again. The handler can mark the interrupted
attempt as failed without repeating the import. An operator can then retry.

The [client](../src/ExchangeRate/FloatRates/FloatRatesClient.php) discovers
feeds from the index. It skips withdrawn currencies that still have links
but accepts new codes. It limits concurrency to six downloads and retries
transport failures and selected HTTP errors once. A `Retry-After` response
leaves the feed for a later run.

| Failure | Outcome |
| --- | --- |
| The feed index is unavailable | The run stops. Existing quotes remain available. |
| A feed or individual quote is invalid | Valid observations can still be imported. The run reports the failures. |
| A database write fails during a regular import | The transaction rolls back the currency, pair and rate changes together. The run record is separate so the failure stays visible. |

## History storage and queries

Doctrine ORM handles users, IP entries, currencies, pairs and synchronization
runs. Importing thousands of observations as individual entities would add
work for the ORM and database. The [importer](../src/Repository/ExchangeRateImport.php)
uses Doctrine DBAL and PostgreSQL bulk upserts in batches of 1,000 publications.
The trade-off is PostgreSQL-specific SQL. The ORM schema comparison excludes
`exchange_rate`, so changes to that table require explicit migrations.

Each observation has a pair ID, a publication timestamp and a retrieval
timestamp. The first two identify the observation. Importing identical data
again leaves the row and its retrieval time unchanged. This makes retries safe
and keeps history focused on published rates.

The [rate repository](../src/Repository/ExchangeRateRepository.php) uses the
pair and publication time index to find the newest quote in either direction.
On the admin page it selects a page of pairs before fetching their quotes.
Symfony UX Pagination requests one extra row to decide whether to show **Next**.
With 11,175 pairs and 90 observations per pair, a local PostgreSQL 18
`EXPLAIN ANALYZE` at offset 9,990 showed that paging first cut quote lookups
from 10,006 to 16. Query time fell from about 31 ms to 1 ms.

## Access control

The [IP allowlist](../src/EventListener/IpAllowlistListener.php) runs before
routing, session handling and authentication. This puts sign-in, recovery,
API calls and Live Component actions behind the same restriction. The server
checks the list on each request so a removal takes effect even for an active
session. The extra database read is a deliberate cost for a small allowlist.

The [security rules](../config/packages/security.yaml) require an active
administrator with a full login for both admin pages and their component
actions. A remembered session is enough to convert money. Changing users or
network access requires signing in again after a cookie restores the session.

Two safeguards reduce the risk of locking everyone out. The
[account manager](../src/Security/AccountManager.php) locks administrator
rows in a fixed order so concurrent edits cannot remove the last active
administrator. The [IP manager](../src/Security/AllowedIpManager.php)
serializes edits and checks that the current client will still have access.

## Limitations and possible improvements

- The converter needs a stored pair and currency metadata for rounding.
  A rate can appear in the API even if Brick Money cannot convert it.
  Computing cross rates would require a policy for combining timestamps.
- [Historical XML](operations.md#import-historical-rates) has lower precision
  and only a date. It fills gaps at midnight UTC for pairs with newer quotes.
  It cannot replace a live quote or supply a missing latest rate.
- History has no retention limit. The all-time chart reads every stored
  observation for the pair. Longer histories may need downsampling for display.

## Development time

Local Codex logs show about **3 hours 49 minutes** in this repository from
18 to 20 December 2026, through commit `8a0811f`. This measures recorded
activity. The logs cannot establish my personal working time or the runtime
of the AI system that implemented each issue.

| Time | Work |
| ---: | --- |
| 40 min | Tried Docker and FrankenPHP, checked ports and TLS, then configured Symfony CLI and PostgreSQL. |
| 35 min | Reviewed the assignment, designed currency storage and precision rules, and wrote GitHub issues. |
| 25 min | Diagnosed database and IP access problems, added fixtures and CSS builds, and tested a fresh checkout. |
| 17 min | Updated dependencies and configured PHPStan, Rector and PHP CS Fixer. |
| 12 min | Moved Make targets to Composer, wrote setup instructions, checked the time estimate and organized commits. |
| 19 min | Handled withdrawn currencies, added historical imports and investigated long runs. |
| 8 min | Checked English translations and removed duplicate translation of form errors. |
| 5 min | Removed account and IP commands already covered by the admin portal. |
| 28 min | Updated responsive layouts, added Symfony UX Pagination and stabilized admin tables. |
| 11 min | Added target selection and currency swapping. |
| 29 min | Reviewed the changes, fixed five findings, tested Czech collation and measured query performance. |

Across four sessions, 119 turns totaled 9 hours 35 minutes. I excluded two
gaps without events (1 hour 56 minutes and 3 hours 50 minutes), counted the
automated review once and rounded each category to the nearest minute.
