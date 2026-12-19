# Money Talks

Money Talks converts amounts using the latest stored FloatRates quotes and
charts the rate history collected by the application.

- [Install and run locally](#install-and-run-locally)
- [Manage users, IP access and production settings](docs/operations.md)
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
terminal and enter the password twice when prompted. The allowlist starts empty;
add the actual client IP or network if accessing the app from another machine.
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
