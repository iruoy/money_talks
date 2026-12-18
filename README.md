# Money Talks

## Run locally

You need PHP 8.5 with PHP-FPM and `pdo_pgsql`, Composer and the Symfony CLI.

Run `symfony composer install` from the project root. Choose one of the following
ways to run PostgreSQL 18.

- For **local PostgreSQL**, keep `.env` unchanged. Use `.env.local` to override
  settings such as `DATABASE_URL` only if needed. To create the database,
  run `symfony console doctrine:database:create --if-not-exists`.
- For **Docker Compose**, run `docker compose up -d --wait` to start PostgreSQL
  and Mailpit. Symfony CLI detects their connection settings automatically.

Run the migrations, allow local connections, create the first user, build the
CSS and start the application.

```sh
symfony console doctrine:migrations:migrate --no-interaction --allow-no-migration
symfony console app:allowed-ip:add 127.0.0.1
symfony console app:allowed-ip:add ::1
symfony console app:user:create alice
symfony console tailwind:build
symfony serve
```

Open the URL printed by Symfony CLI and sign in with the username and password
you chose. Press Ctrl+C to stop the server.
If you used Docker, run `docker compose down` to stop the services and keep the data.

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
symfony console app:user:create bob --email=bob@example.com
symfony console app:user:list
symfony console app:user:change-email alice alice@example.com
symfony console app:user:change-password alice
symfony console app:user:delete alice
```

Create and change-password ask for the new password twice in a terminal.
The prompts hide what you type. If the terminal cannot hide the input, the
command stops. Do not pass passwords on the command line.
Recovery email addresses are optional and must be unique regardless of case.
Users sign in with their username, not their recovery email address.
The list command prints usernames only. Delete defaults to no and only deletes
the account when you answer `yes` or `y`.

## Password recovery

Run the database migrations when deploying recovery, including on an existing
installation:

```sh
symfony console doctrine:migrations:migrate --no-interaction --allow-no-migration
```

An account needs a recovery email address to receive a reset link. An
administrator can add or update the optional, case-insensitively unique address
with the user commands above. For an account without a recovery address, an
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
**Run locally**, set `DEFAULT_URI` in `.env.local` to the URL printed by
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

Before running database tests, create and migrate the test database:

```sh
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction
make test
```

## Make commands

Before running the tests, create and migrate the test database:

```sh
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction
```

| Command | Purpose |
| --- | --- |
| `make serve` | Start the Symfony server. |
| `make stop` | Stop the server from another terminal. |
| `make test` | Run PHPUnit. |
| `make check` | Run PHPStan, Rector and PHP CS Fixer without changing source files. |
| `make fix` | Apply refactoring and formatting fixes. |
