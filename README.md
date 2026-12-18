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

Run the migrations, allow local connections, build the CSS and start the application.

```sh
symfony console doctrine:migrations:migrate --no-interaction --allow-no-migration
symfony console app:allowed-ip:add 127.0.0.1
symfony console app:allowed-ip:add ::1
symfony console tailwind:build
symfony serve
```

The Symfony server watches for changes and rebuilds the CSS. For a production
build, run `symfony console tailwind:build --minify --env=prod` before
`symfony console asset-map:compile --env=prod`.

Open the URL printed by Symfony CLI. Press Ctrl+C to stop the server.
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
