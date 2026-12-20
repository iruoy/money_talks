# Application guide

See the [quick start](../README.md#first-run) for installation and the local
administrator account.

## Local configuration

The Symfony CLI reads the connection settings of running Compose services.
For a separate PostgreSQL 18 server, set `DATABASE_URL` in the ignored
`.env.local` file. Environment variables take precedence. The role used for
`composer run setup` needs permission to create databases and must own the
database if it already exists.

To keep existing data, use `symfony console doctrine:migrations:migrate` for
schema changes. Setup deletes the configured database. Change the default
password in **Administration** > **Users** before allowing
connections from another machine.

## Administration portal

Local setup creates an administrator and allows both loopback addresses.
For a fresh deployment or a lockout, see
[production configuration](operations.md#production-configuration).

To open `/admin`, sign in with an active administrator account from an
allowed IP address. If **Remember me** restored the session, sign out and
sign in again with your password.

Administrators can view dashboard counts and exchange rates and manage users
and allowed IP entries. On **Users**, create, edit or delete accounts, set
recovery email addresses, passwords, active status and administrator privileges.
Deleting an account requires confirmation. An administrator
cannot disable or delete their own account, and the last active administrator
cannot be disabled, deleted or stripped of administrator privileges.

On **Allowed IP entries**, add or edit IPv4/IPv6 addresses and CIDR networks,
add the current client IP, or check an address against the list. Removal requires
confirmation. Portal edits and removals must leave at least one entry covering
the current client IP. See [IP allowlist](operations.md#ip-allowlist) for
trusted proxy configuration.

### Portal synchronization

On the dashboard, **Synchronize now** queues a manual run. Keep the async
worker running in the same environment to process imports and recovery emails.

```sh
symfony console messenger:consume async
```

The default async transport uses Doctrine. Automatic updates need a separate
scheduler worker.

```sh
symfony console messenger:consume scheduler_exchange_rates
```

The schedule runs every 12 hours from worker startup. Restarting resets the
interval and missed runs are not replayed. Keep both workers running under a
process manager. The dashboard shows queued or running status, the latest
attempt and last success. **Synchronizations** shows portal, CLI and scheduler
attempts with UTC start time, outcome, duration, imported and skipped
publications, failed feeds and a failure summary. A partial run has failures
but also imported or skipped publications. A failed run has no such progress.

If a run remains queued, check the async worker and transport. If it fails or
is partial, inspect the history and application logs, fix the underlying feed,
network or storage problem, and retry. A concurrent run may prevent a new run
from starting. The CLI `symfony console app:exchange-rates:update` is an
alternative when the portal is unavailable. See
[exchange rate synchronization](operations.md#exchange-rate-synchronization)
for exit codes, locking and scheduler diagnostics.

## Password recovery

Run the database migrations when deploying recovery, including on an existing
installation.

```sh
symfony console doctrine:migrations:migrate --no-interaction --allow-no-migration
```

An account needs a recovery email address to receive a reset link.
Administrators can add a recovery address or change the password directly
in [Administration > Users](operations.md#users).

Set `MAILER_FROM_ADDRESS` to the sender address. Its default is
`no-reply@example.com`. Set `MAILER_DSN` to a working mail transport. Its
default, `null://null`, discards mail. Store transport credentials in the
deployment environment or Symfony's secrets vault. Set `DEFAULT_URI` to the trusted browser-facing origin,
including the scheme and any port, such as `https://money.example.com`.
Recovery emails use this origin for their links.

Email delivery is queued. Run a worker in the same environment as the
application and keep it running.

```sh
symfony console messenger:consume async
```

For local Docker testing, run `docker compose up -d mailer` in addition to
[the quick start](../README.md#first-run). Set `DEFAULT_URI` in `.env.local` to
the URL printed by `symfony serve` and start the worker in another terminal.
Symfony CLI detects the Docker Mailpit transport. Find the web interface port with
`docker compose port mailer 8025` and open the reported address in a browser.
Create a user with a recovery email, use **Forgot your password?** on the sign-in
page, and submit that address. Open the message in Mailpit, follow its link,
set a new password, and sign in with the username and new password.

Reset links expire after one hour. An account cannot request another reset
within one hour. The application processes at most five valid recovery form
submissions per IP address per hour. The response does not confirm
whether an address belongs to an account. The IP allowlist applies to every
recovery route, including the reset link.

## Sign-in security

Select **Remember me** on a trusted device to stay signed in after the session
ends. The signed cookie lasts 30 days. Signing out clears the cookie on that
device. Changing a user's password invalidates that user's existing cookies.
The IP allowlist still applies.

Set `APP_SECRET` to a private random value in production. Generate one with
`symfony php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'` and store it in
the deployment environment or Symfony's secrets vault. Do not reuse the
development or test values. Use the same secret on all instances. Changing
the secret invalidates all remember-me cookies.

Serve production over HTTPS. Symfony sets `Secure` on HTTPS requests and
uses `HttpOnly` and `SameSite=Lax` for remember-me cookies. If a trusted proxy
terminates TLS, configure it to replace `x-forwarded-proto` and include that
header in `SYMFONY_TRUSTED_HEADERS`.

Symfony limits failed sign-ins to five per minute for a username and client
IP, and 25 per minute across usernames for that IP. IPv6 addresses share
limits within a /64 network.

## Read-only API

The API uses the application's signed-in session and [IP allowlist](operations.md#ip-allowlist).
Follow [the quick start](../README.md#first-run) to sign in, then run this
request in the browser console on the same page.

```js
fetch('/api/v1/rates/EUR/USD').then(async response => console.log(response.status, await response.json()));
```

Replace the path with any request below. The browser sends the session cookie
automatically. Do not copy passwords or session cookies into commands, shared
scripts, or bug reports. Use HTTPS outside local development.

| Method | Example request | Result |
| --- | --- | --- |
| GET | `/api/v1/currencies` | Available currency codes and names |
| GET | `/api/v1/rates/EUR` | Latest rates for all available targets |
| GET | `/api/v1/rates/EUR/USD` | Latest EUR to USD rate |
| GET | `/api/v1/rates/EUR/USD/history?days=30` | Published EUR to USD quotes in chronological order |
| GET | `/api/v1/convert/EUR?amount=100` | Converted amounts for all available targets |
| GET | `/api/v1/convert/EUR/USD?amount=100` | One conversion from EUR to USD |

These example responses depend on the imported data. Rates and amounts are
decimal strings, and `publishedAt` is a UTC timestamp.

`GET /api/v1/currencies`:

```json
{"currencies":[{"code":"EUR","name":"Euro"},{"code":"JPY","name":"Japanese Yen"},{"code":"USD","name":"US Dollar"}]}
```

`GET /api/v1/rates/EUR`:

```json
{"source":"EUR","rates":[{"target":"JPY","rate":"173.01038838","publishedAt":"2026-12-18T12:55:10Z"},{"target":"USD","rate":"1.07275211","publishedAt":"2026-12-18T12:55:10Z"}]}
```

`GET /api/v1/rates/EUR/USD`:

```json
{"source":"EUR","target":"USD","rate":"1.07275211","publishedAt":"2026-12-18T12:55:10Z"}
```

`GET /api/v1/rates/EUR/USD/history?days=30`:

```json
{"source":"EUR","target":"USD","rates":[{"rate":"1.07000000","publishedAt":"2026-12-17T12:55:10Z"},{"rate":"1.07275211","publishedAt":"2026-12-18T12:55:10Z"}]}
```

`GET /api/v1/convert/EUR?amount=100`:

```json
{"source":"EUR","sourceAmount":"100.00","conversions":[{"target":"JPY","targetAmount":"17301","rate":"173.01038838","publishedAt":"2026-12-18T12:55:10Z"},{"target":"USD","targetAmount":"107.28","rate":"1.07275211","publishedAt":"2026-12-18T12:55:10Z"}]}
```

`GET /api/v1/convert/EUR/USD?amount=100`:

```json
{"source":"EUR","target":"USD","sourceAmount":"100.00","targetAmount":"107.28","rate":"1.07275211","publishedAt":"2026-12-18T12:55:10Z"}
```

Path currency codes must be available three-letter uppercase ASCII codes. Source
and target must differ. Conversion `amount` is required, is in the source
currency, and must be greater than zero. Use digits and an optional decimal
point, with no more fractional digits than the source currency supports.
History accepts `days=7`, `30`, or `90`; the default is `30`.
History returns an empty `rates` array when an existing pair has no quotes in
the period. All-target responses include only available rates or usable
conversions.

Errors use JSON such as
`{"code":"invalid_request","message":"The request parameters are invalid."}`.
HTTP 400 means invalid parameters, 401 means authentication is required, 403
means access is denied (including an unlisted IP), and 404 means a currency,
history pair, or route was not found. HTTP 503 means no rate or usable conversion
is available for the requested pair or source.

## Build CSS

The Symfony server watches for changes and rebuilds the CSS. TailwindBundle
downloads the pinned Tailwind CSS v4 executable on the first build. No Node.js
or npm install is needed.

Tailwind scans `templates/`, `src/` and `assets/` for complete class names. Keep
class names literal in Twig and JavaScript so Tailwind can find them. The daisyUI
v5.8.1 standalone plugin is checked in at `assets/styles/daisyui.mjs` as a
build-time dependency, following the [Symfony UX AssetMapper instructions](https://ux.symfony.com/toolkit/kits/daisyui-5).
To update daisyUI, replace the file with `daisyui.mjs` from the chosen
[daisyUI v5 release](https://github.com/saadeghi/daisyui/releases) and update
the version here.

For production, follow the [asset build steps](operations.md#production-configuration).

If you compile assets locally, remove the generated `public/assets/` and
`var/assets/` directories before returning to development. Otherwise the server
can keep serving the compiled production assets.

## Shared UI

Extend `base.html.twig` and fill the `title` and `body` blocks. Use the optional
`header_link` block for a page link and `navigation` for the admin menu.
The layout loads the `app` AssetMapper entry point and uses the light theme unless the browser
prefers dark. Use daisyUI color roles such as `bg-base-100` and `text-base-content`
so content adapts to both themes.

The [Symfony UX Toolkit daisyUI v5 components](https://ux.symfony.com/toolkit/kits/daisyui-5)
are copied into `templates/components/` and adapted here. Use `Card` with
`Card:Body`, `Card:Title` and optional `Card:Actions`. Use `Table` with a
`caption` prop and `scope` on header cells. For wide tables, use `table-stack`
and give each data cell a translated `data-label` for small screens. Leave
the actions cell unlabelled so it sits next to the row heading.

Use [Symfony UX Pagination](https://symfony.com/bundles/ux-pagination) for admin lists.
Users and synchronization history use the bundle’s LiveComponent trait.
The exchange rate tables use separate page parameters and `lookahead()`
so each table can advance without counting all rows.
`templates/pagination.html.twig` provides the daisyUI controls.

Use `Alert` with `color="success"` or
`color="info"` for status messages and `color="warning"` or `color="error"` for
messages that need immediate attention. Include text that explains the outcome
instead of relying on color alone.

Give each control a unique `id` and use the same value in the label's `for`
attribute. Add `aria-describedby` to link hint or validation text and
`aria-invalid="true"` on invalid controls. Buttons default to `type="button"`;
set `type="submit"` for form submission.

```twig
<twig:Label for="email">Email address</twig:Label>
<twig:Input class="w-full" id="email" name="email" type="email" autocomplete="email" required/>
<twig:Button color="primary" type="submit">Continue</twig:Button>
```

Keep SVG icons in `assets/icons/` and render them with `ux_icon()`. Remote
lookup at render time is disabled. Pair decorative icons with visible text
or give icon-only controls an accessible name.

## Optional local domain

To use [money-talks.wip](https://money-talks.wip), run `symfony proxy:start`
and set your browser’s automatic proxy configuration URL to
`http://127.0.0.1:7080/proxy.pac`. If needed, run `symfony server:ca:install`
to trust Symfony’s local certificate authority.

## Composer scripts

Before `composer run test`, [prepare the test database](operations.md#tests-and-quality-checks).

| Command | Purpose |
| --- | --- |
| `composer run setup` | Drop and recreate the database, run migrations, load fixtures and build CSS. |
| `composer run serve` | Start the Symfony server in the foreground. Append `-- -d` to run it in the background. |
| `composer run stop` | Stop the Symfony server. |
| `composer run test` | Run PHPUnit. |
| `composer run check` | Run all three checks below without changing source files. |
| `composer run phpstan` | Run static analysis. |
| `composer run rector` | Preview Rector changes. |
| `composer run php-cs-fixer-check` | Show coding style differences. |
| `composer run fix` | Apply Rector and PHP CS Fixer changes. |
