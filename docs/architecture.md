# Architecture and trade-offs

Money Talks is a Symfony application backed by PostgreSQL. Twig and Symfony UX
Live Components render the converter and history view. Choosing a target or
selecting a result opens the history for that pair. Swapping currencies keeps
the entered amount and uses the stored reverse quote. Both views query stored quotes, so
using the application does not depend on FloatRates responding at request time.
See [operations](operations.md) for synchronization and deployment commands.

## Synchronization

The manual command and the Symfony Scheduler worker call the same synchronizer.
Both try to take the same nonblocking lock before contacting FloatRates. The
default file lock coordinates runs on one host. Deployments that run the
command on multiple hosts need a shared non-expiring lock store. The worker
runs every 12 hours from startup and does not replay missed runs.

Each run reads the FloatRates JSON feed index. The index includes currencies
that FloatRates no longer quotes. The client skips source codes that Brick
Money marks as withdrawn and requests all other feeds, including new codes
that Brick Money does not recognize yet.

The client downloads feeds in batches of up to six concurrent requests.
Requests have time limits and do not follow redirects. Transport failures and
selected HTTP errors get one retry, except that HTTP errors with a
`Retry-After` header are left to a later run. A discovery failure stops the
run. If individual downloads or observations fail, the remaining valid
observations can still be imported.

The importer groups observations by canonical pair and publication time.
Doctrine DBAL uses PostgreSQL bulk upserts in batches of 1,000 publications.
This avoids a database round trip per quote at the cost of PostgreSQL-specific
SQL. The `exchange_rate` table is excluded from ORM schema comparisons, so
changes to that table require explicit migrations.
All database writes for a run share one transaction, so a storage failure
rolls back the run rather than leaving a partially written batch. Repeating an
import with identical data does not add rows or refresh retrieval times.

## Pairs and directional quotes

A pair contains two distinct currency codes in alphabetical order, so
`EUR/USD` and `USD/EUR` share a pair record. Each publication stores two
separate quotes, one for each direction. The application reads the stored
quote for the requested direction rather than dividing by the opposite quote.

When both source feeds report the same publication instant, a direction's
direct `rate` takes precedence over the other feed's `inverseRate`. If only
one feed reports that instant, its `inverseRate` fills the other direction.
A later import of the same publication can replace that fallback with a direct
quote. The importer keeps an already stored direct quote and logs conflicting
values. Quotes from different publication times are not combined into a single
row, even when the pair is the same.

## Monetary precision and rounding

The parser preserves the rate tokens as decimal strings before decoding JSON
can turn them into PHP floats. PostgreSQL stores the quotes as `NUMERIC`
without a fixed scale and returns them as strings. Brick Math and Brick Money
use decimal arithmetic for conversion.

Input must be a positive decimal with no more fraction digits than the source
currency supports. Excess input precision is rejected, not rounded. Conversion
rounds the result once, to the target currency's default fraction digits,
using half-even rounding. Exact ties round to the nearest even last digit
instead of always rounding up. For example, at two decimal places `1.005`
becomes `1.00` and `1.015` becomes `1.02`.

A feed may include currencies that Brick Money does
not recognize. Their quotes can be stored, but they are not offered for
conversion. The Chart.js plot is a visual approximation and does not feed
back into monetary calculation.

## History storage and queries

The `exchange_rate` table has one row per pair and provider publication
instant. It stores both directional quotes, flags for direct quotes, the
publication instant and the retrieval instant. PostgreSQL stores both times
as `TIMESTAMPTZ`, and the repository reads them in UTC. A direct-quote
replacement updates the same publication row and sets its retrieval time to
the new import time. The table is a history of publications, not an audit log
of every retrieval or revision.

Conversion picks the newest publication for each pair independently, so one
set of results can contain quotes from different publication times. History
lists the selected pair and direction in publication order. The 7-, 30- and
90-day views use inclusive publication-time bounds. The all-time view shows
the stored observations up to the current time. No rows are generated for
missing dates.

## Limitations and possible improvements

- FloatRates is the only provider. The [historical import](operations.md#import-historical-rates)
  fills gaps using daily averages from XML. The XML has lower precision than
  the daily JSON and reports only a date. The importer records that date at
  midnight UTC and leaves existing quotes and the latest rates unchanged.
  The converter marks quotes published more than 48 hours ago as stale.
- Conversion needs a stored pair. The app does not infer a rate through a
  third currency. Any future cross-rate calculations would need explicit
  rules for differing publication times and rounding.
- History has no retention limit. The all-time view reads and plots every
  stored observation for the selected pair. Measure query and chart costs as
  history grows, then consider pagination or downsampling. If audit history is
  needed, store revisions separately instead of changing publication records
  in place.

## Development time

Local Codex logs show about **6 hours 6 minutes** of activity from 18 to
20 December 2026, through commit `8a0811f`. I counted overlapping sessions
once and grouped each request by its main purpose. The logs cannot establish
personal working time or how long the AI system spent implementing each issue.

### Work on Money Talks

Four local sessions recorded **3 hours 49 minutes** of activity in this
repository. The durations of 119 Codex turns added up to 9 hours 35 minutes.
I excluded two gaps with no recorded events (1 hour 56 minutes and
3 hours 50 minutes) and counted the automated review once.

| Time | Work |
| ---: | --- |
| 40 min | Tried Docker and FrankenPHP, checked ports and TLS certificates, then simplified local hosting with Symfony CLI and PostgreSQL. |
| 35 min | Reviewed the assignment, decided how to store currency pairs and preserve precision, and wrote GitHub issues for the converter, API and admin portal. |
| 25 min | Diagnosed the database and IP access problems, added login fixtures and the CSS build, and tested the setup instructions in a fresh checkout. |
| 17 min | Updated dependencies, configured PHPStan, Rector and PHP CS Fixer, and organized the changes into commits. |
| 12 min | Moved Make targets to Composer scripts, updated the guides, checked the time estimates and split the changes into commits. |
| 19 min | Skipped withdrawn currencies in daily feeds, added historical imports and investigated long runs. |
| 8 min | Checked English translations across the application and removed duplicate translation of form errors. |
| 5 min | Removed account and IP commands already covered by the admin portal. |
| 28 min | Updated responsive layouts, added Symfony UX Pagination and stabilized the admin tables during page changes. |
| 11 min | Added a target currency selector and a swap button to the converter. |
| 29 min | Reviewed the changes, fixed five findings, tested imports under Czech collation and measured quote lookups on later pages. |

### Work on Conductor

Conductor automated the GitHub issues. Two Codex sessions in that project
included 21 requests that mentioned Money Talks or FloatRates. They took
2 hours 22 minutes. About 5 minutes overlapped with the sessions above,
leaving **2 hours 17 minutes** of additional activity.

| Additional time | Work |
| ---: | --- |
| 22 min | Set issue dependencies, chose models and configured separate PostgreSQL databases and test commands for each workspace. |
| 37 min | Fixed how Conductor handled GitHub status updates that arrived out of order and verified that approved pull requests merged. |
| 70 min | Resolved merge conflicts, recovered stalled runs and enabled automatic fixes for review findings. |
| 8 min | Changed how Conductor displayed messages from AI agents in its activity log. |

All times are rounded to the nearest minute.
