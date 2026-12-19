# Money Talks

## Install and run locally

Start from a fresh checkout and run the commands below from the project root.
You need PHP 8.5 or later, PHP-FPM, the PHP PostgreSQL driver (`pdo_pgsql`),
Composer, the Symfony CLI, Docker and Docker Compose. Composer checks the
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
terminal and enter the password twice when prompted. The allowlist starts empty;
add the actual client IP or network if accessing the app from another machine.
The initial rate sync downloads FloatRates data and reports any failures.

Start the application:

```sh
symfony serve
```

Open the URL printed by Symfony CLI and sign in with the username and password
you chose. Press Ctrl+C to stop the server.
If you used Docker, run `docker compose down` to stop the services and keep the data.
For production asset compilation, see [Build CSS](#build-css).

See [operations](docs/operations.md) for operational procedures and
[architecture](docs/architecture.md) for the application design.

## Manage application access

The allowlist starts empty. Symfony returns HTTP 403 to unlisted clients before
authentication, even if they have a session. The CLI remains available when the
list is empty. Run the commands against the same environment as the application.

Use an IPv4 or IPv6 address for one client, or a CIDR prefix for a network:

```sh
symfony console app:allowed-ip:add 192.0.2.0/24
symfony console app:allowed-ip:list
symfony console app:allowed-ip:remove 192.0.2.0/24
```

Behind a reverse proxy, set `SYMFONY_TRUSTED_PROXIES` to the addresses of
your proxies (comma-separated) and `SYMFONY_TRUSTED_HEADERS` to the headers
they set, for example `x-forwarded-for`. Make sure the proxy replaces untrusted
forwarding headers. Allow the client addresses, not the proxy address.

## Manage user accounts

Run the commands against the same environment as the application:

```sh
symfony console app:user:create alice
symfony console app:user:list
symfony console app:user:change-password alice
symfony console app:user:delete alice
```

Create and change-password ask for the new password twice in a terminal.
The prompts hide what you type. If the terminal cannot hide the input, the
command stops. Pass only the username on the command line.
The list command prints usernames only. Delete defaults to no and only deletes
the account when you answer `yes` or `y`.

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

## Update exchange rates

Run the database migrations, then synchronize the available FloatRates feeds:

```sh
symfony console app:exchange-rates:update
```

`FLOATRATES_ORIGIN` defaults to `https://www.floatrates.com`. To use another
origin, set an HTTPS URL with no path or port. `LOCK_DSN` defaults to `flock`,
which prevents overlapping runs on the same host when they share the lock
directory. If the command can run on multiple hosts, configure each to use
the same non-expiring lock store, such as a shared PostgreSQL advisory lock
backend (`postgresql+advisory://...`).

The command reports counts for imported (new or updated pair publications),
skipped (publications already stored without changes), and failed (discovery,
download, validation, or storage failures). Exit code `0` means no failures,
even if nothing was imported. Exit code `1` means the run failed or had partial
failures, which are recorded in the application logs. Exit code `75` means
another run holds the lock and this run did not start.

### Automatic synchronization worker

Run a long-lived worker:

```sh
symfony console messenger:consume scheduler_exchange_rates
```

The schedule dispatches `App\Message\SynchronizeExchangeRates` every 12 hours
starting from when the worker starts. Restarting the worker resets the interval;
missed runs are not replayed. Keep one scheduler worker running and use a process
manager to restart it if it exits. The worker shares the command's nonblocking lock.
A lock conflict, a synchronization error, or a nonzero failed count is logged
and reported to Messenger as a failed message. Inspect the schedule with `symfony console debug:scheduler` and handler registration with
`symfony console debug:messenger`.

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

For production, build the CSS before compiling AssetMapper assets. Clear the
production cache so AssetMapper does not reuse an older stylesheet:

```sh
symfony console tailwind:build --minify --env=prod
symfony console cache:clear --no-warmup --env=prod
symfony console asset-map:compile --env=prod
```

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

## Run tests

Build the Tailwind stylesheet for tests that render pages. Create and migrate
the test database before running database tests:

```sh
symfony console tailwind:build
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction
make test
```

To validate service wiring, configuration, templates and the migrated test schema:

```sh
symfony console lint:container --env=test
symfony console lint:yaml config/ --env=test
symfony console lint:twig templates/ --env=test
symfony console doctrine:schema:validate --env=test
```

## Make commands

| Command | Purpose |
| --- | --- |
| `make serve` | Start the Symfony server. |
| `make stop` | Stop the server from another terminal. |
| `make test` | Run PHPUnit. |
| `make check` | Run PHPStan, Rector and PHP CS Fixer without changing source files. |
| `make fix` | Apply refactoring and formatting fixes. |
