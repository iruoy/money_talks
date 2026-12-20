# Money Talks

Money Talks converts amounts using the latest stored FloatRates quotes and
charts the rate history collected by the application.

- [Install and run locally](#install-and-run-locally)
- [Use and recover the administration portal](#administration-portal)
- [Manage users, IP access and production settings](docs/operations.md)
- [Set up password recovery](#password-recovery)
- [Use the read-only API](#read-only-api)
- [Update rates manually or run the scheduler](docs/operations.md#exchange-rate-synchronization)
- [Run tests and quality checks](docs/operations.md#tests-and-quality-checks)
- [Understand the architecture and trade-offs](docs/architecture.md)

## Install and run locally

Start from a fresh checkout and run the commands below from the project root.
You need PHP 8.5 or later, PHP-FPM, the PHP PostgreSQL driver (`pdo_pgsql`),
Composer, the Symfony CLI, Docker and Docker Compose. Install `make` for
the test and quality commands. Composer checks the
remaining PHP extension requirements. PostgreSQL 18 is used by the default
Compose configuration. Internet access is needed to install dependencies,
download the Tailwind executable and fetch exchange rates.

```sh
symfony composer install
docker compose up -d --wait
```

Composer installs PHP dependencies and runs `importmap:install` to download
frontend dependencies. Compose starts PostgreSQL and Mailpit. The Symfony CLI
detects their connection settings when you use `symfony console` and
`symfony serve`.

The committed `.env` and `.env.dev` files provide development defaults. Put
local overrides in the ignored `.env.local` file, not in committed files. Real
environment variables take precedence. For example, set `DATABASE_URL` there
if you use a separate database. Use a private `APP_SECRET` outside development;
see [Sign-in security](#sign-in-security).

Alternatively, use a local PostgreSQL 18 server instead of Compose. Configure
`DATABASE_URL` in `.env.local` if its connection details differ from `.env`,
and create the database with
`symfony console doctrine:database:create --if-not-exists`.

Run the migrations, allow local connections, create the first user, fetch
exchange rates and build the CSS:

```sh
symfony console doctrine:migrations:migrate --no-interaction --allow-no-migration
symfony console app:allowed-ip:add 127.0.0.1
symfony console app:allowed-ip:add ::1
symfony console app:user:create alice
symfony console app:exchange-rates:update
symfony console tailwind:build
```

Replace `alice` with the desired username. Create the user in an interactive
terminal and enter the password twice when prompted. The allowlist starts
empty; add the actual client IP or network before
signing in if accessing the app from another machine.
The initial sync can exit with code `1` if some FloatRates feeds return
invalid JSON. If the command reports imported publications, you can continue
with `symfony console tailwind:build` and use the available rates. Check
`var/log/dev.log` for rejected feeds and [retry the sync](docs/operations.md#exchange-rate-synchronization)
later. A retry skips unchanged publications. Without any stored rates, you can
sign in but cannot convert amounts.

Start the application:

```sh
symfony serve
```

Open the URL printed by Symfony CLI and sign in with the username and password
you chose. Press Ctrl+C to stop the server.
If you used Docker, run `docker compose down` to stop the services and keep the data.

The web server does not refresh rates. For automatic updates every 12 hours,
run the [scheduler worker](docs/operations.md#scheduler-worker) separately.

## Administration portal

The portal is optional. Accounts are ordinary users by default. After allowing
your client IP as shown above, create the first administrator in a terminal:

```sh
symfony console app:user:create admin --admin
```

Alternatively, promote an existing active user with
`symfony console app:user:grant-admin alice`.
Application access, including sign-in and the portal, requires an
allowed client IP. An active administrator must sign in with a password to use
`/admin`: a remembered session alone is not fully authenticated. Sign out and
sign in again if necessary. Ordinary users cannot access the portal.

Administrators can view dashboard counts and exchange rates and manage users
and allowed IP entries. On **Users**, create, edit or delete accounts, set
recovery email addresses, passwords, active status and administrator privileges.
Changes to existing accounts and deletion require confirmation. An administrator
cannot disable or delete their own account, and the last active administrator
cannot be disabled, deleted or stripped of administrator privileges.

On **Allowed IP entries**, add or edit IPv4/IPv6 addresses and CIDR networks,
add the current client IP, or check an address against the list. Removal requires
confirmation. Portal edits and removals must leave at least one entry covering
the current client IP. Configure trusted proxies correctly so that this is the
real client address; see [IP allowlist](docs/operations.md#ip-allowlist).

If locked out, use console commands against the same environment and database;
they are not subject to the HTTP allowlist:

```sh
symfony console app:allowed-ip:list
symfony console app:allowed-ip:add 192.0.2.10
symfony console app:user:create replacement --admin
```

Replace the example IP and username. Create a new account only if needed;
alternatively grant administrator access to an existing active user or reset
that user's password with `symfony console app:user:change-password alice`.
Password commands require an interactive terminal. To
revoke privileges when another active administrator remains, use
`symfony console app:user:revoke-admin admin` and confirm. See
[user operations](docs/operations.md#users) for other console commands.

### Portal synchronization

On the dashboard, **Synchronize now** queues a manual run; it does not perform
the import in the browser. Run the async worker continuously in the same
environment (it also handles recovery emails):

```sh
symfony console messenger:consume async
```

The default async transport uses Doctrine. The separate scheduled worker is
still required for automatic updates:

```sh
symfony console messenger:consume scheduler_exchange_rates
```

The schedule runs every 12 hours from worker startup; restarting resets the
interval and missed runs are not replayed. Keep both workers running under a
process manager. The dashboard shows queued or running status, the latest
attempt and last success. **Synchronizations** shows portal, CLI and scheduler
attempts with UTC start time, outcome, duration, imported and skipped
publications, failed feeds and a failure summary. A partial run has failures
but also imported or skipped publications; a failed run has no such progress.

If a run remains queued, check the async worker and transport; if it fails or
is partial, inspect the history and application logs, fix the underlying feed,
network or storage problem, and retry. A concurrent run may prevent a new run
from starting. The CLI `symfony console app:exchange-rates:update` is an
alternative when the portal is unavailable. See
[exchange rate synchronization](docs/operations.md#exchange-rate-synchronization)
for exit codes, locking and scheduler diagnostics.

## Password recovery

Run the database migrations when deploying recovery, including on an existing
installation:

```sh
symfony console doctrine:migrations:migrate --no-interaction --allow-no-migration
```

An account needs a recovery email address to receive a reset link. An
administrator can add or update the optional, case-insensitively unique address
with the [user commands](docs/operations.md#users). For an account without a recovery address, an
administrator can change the password with `app:user:change-password`. Users
still sign in with their username.

Set `MAILER_FROM_ADDRESS` to the sender address. Its default is
`no-reply@example.com`. Set `MAILER_DSN` to a working mail transport. Its
default, `null://null`, discards mail. Store transport credentials in the
deployment environment or Symfony's secrets vault, not in this README or
committed files. Set `DEFAULT_URI` to the trusted browser-facing origin,
including the scheme and any port, such as `https://money.example.com`.
Recovery emails use this origin for their links.

Email delivery is queued. Run a worker in the same environment as the
application and keep it running:

```sh
symfony console messenger:consume async
```

For local Docker testing, start the services and application as described in
[Install and run locally](#install-and-run-locally), set `DEFAULT_URI` in `.env.local` to the URL printed by
`symfony serve`, and start the worker in another terminal. Symfony CLI detects
the Docker Mailpit transport. Find the Mailpit web interface port with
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

The API uses the application's signed-in session and IP allowlist. Add the
client IP to the [allowlist](docs/operations.md#ip-allowlist), start the app, and
sign in through the browser as described in [Install and run locally](#install-and-run-locally). From the signed-in
page, open the browser developer console and run a same-origin request:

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

For production, follow the [asset build steps](docs/operations.md#production-configuration).

If you compile assets locally, remove the generated `public/assets/` and
`var/assets/` directories before returning to development. Otherwise the server
can keep serving the compiled production assets.

## Shared UI

Extend `base.html.twig` and fill the `title` and `body` blocks. Use the optional
`header_actions` block for page-specific header controls. The layout loads the
`app` AssetMapper entry point and uses the light theme unless the browser
prefers dark. Use daisyUI color roles such as `bg-base-100` and `text-base-content`
so content adapts to both themes.

The [Symfony UX Toolkit daisyUI v5 components](https://ux.symfony.com/toolkit/kits/daisyui-5)
are copied into `templates/components/` and adapted here. Use `Card` with
`Card:Body`, `Card:Title` and optional `Card:Actions`. Use `Table` with a
`caption` prop and `scope` on header cells. The table scrolls horizontally when
its content is wider than the page. Use `Alert` with `color="success"` or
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

## Make commands

Before `make test`, [prepare the test database](docs/operations.md#tests-and-quality-checks).

| Command | Purpose |
| --- | --- |
| `make serve` | Start the Symfony server. |
| `make stop` | Stop the server from another terminal. |
| `make test` | Run PHPUnit. |
| `make check` | Run PHPStan, Rector and PHP CS Fixer without changing source files. |
| `make fix` | Apply refactoring and formatting fixes. |
