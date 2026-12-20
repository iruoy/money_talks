# Running Money Talks

[Quick start](../README.md#first-run) · [Imports](#exchange-rate-synchronization) · [Workers](#workers) · [Tests](#tests-and-quality-checks) · [Production](#production-configuration) · [Troubleshooting](#troubleshooting)

Run commands from the project root. Use the same environment and database
for the server, imports and workers. The Symfony CLI picks up the connection
settings of running Compose services.

## Local database

Use either of these PostgreSQL options before the [first run](../README.md#first-run).

- **Existing server.** Set `DATABASE_URL` in the ignored `.env.local` file.
  Point it at a dedicated local database. Leave the Compose database stopped
  so the Symfony CLI uses your connection. Environment variables take precedence.
- **Docker Compose.** Run `docker compose up -d --wait database` for the
  bundled PostgreSQL 18 service. Symfony CLI discovers the port automatically.

`symfony composer run setup` checks the environment (`dev` or `test`) and
the fixtures command. It then **drops and recreates the configured database**,
runs migrations, loads fixtures and builds CSS. The role needs permission to
create databases and must own the existing database.

To keep an existing database, skip setup. Install the dependencies, check
the database name and apply only pending migrations.

```sh
symfony composer install
symfony console dbal:run-sql 'SELECT current_database()'
symfony console doctrine:migrations:migrate --no-interaction
symfony console tailwind:build
symfony serve -d
```

Migrations alone leave a new installation without a user or IP entry.
See [first administrator](#first-administrator) for provisioning.

## Exchange rate synchronization

```sh
symfony console app:exchange-rates:update
```

This command runs immediately without a worker. It reads the
[FloatRates feed index](https://www.floatrates.com/json-feeds.html) and
imports valid quotes. Repeating the command with the same data is safe.
`Imported` counts new or updated pair publications. `Skipped` counts unchanged
publications. `Failed` counts errors and can exceed the number of failed feeds.

| Exit code | What to do |
| --- | --- |
| `0` | The run completed. Reload the converter. An unchanged feed can produce zero imports. |
| `1` | Inspect the logs for discovery, download, validation or storage failures. Valid quotes may already have been saved. Correct the cause and retry. |
| `75` | Another import holds the lock. Wait for it to finish before retrying. |

The default origin is `https://www.floatrates.com`. An override in
`FLOATRATES_ORIGIN` must be an HTTPS origin without a path or port.

### Import historical rates

Run the regular update first. To fill gaps for EUR, give a single past UTC
date or an inclusive range. The end date must be earlier than today in UTC,
even if your local clock has passed midnight. Start with a short range to
check the results.

```sh
symfony console app:exchange-rates:import-history EUR 2026-12-01 2026-12-15
```

The command works backwards using the date reported by
[FloatRates historical XML](https://www.floatrates.com/historical-exchange-rates.html).
It fills a day only when the pair has a newer stored quote and the day is
empty. It skips quotes rounded to zero in either direction. A long range
can take many requests and holds the shared import lock throughout.

Progress shows the date being fetched. Each date commits separately, so you
can repeat the range after an interruption. Exit `2` means invalid input.
Historical imports run only from the CLI. If the optional import interrupts
the quick start, run `symfony serve -d` and retry the import later. Running
setup again would erase the rates you already have.

## Workers

The converter, API and CLI imports work without background workers.
Run each worker you need in its own terminal. Use a process manager to keep
workers running after deployment.

### Admin imports and email

```sh
symfony console messenger:consume async
```

This worker handles **Synchronize now** and password reset emails. It uses
the Doctrine transport by default. Check **Synchronizations** in the admin
portal for the outcome of a queued import.

### Scheduler worker

```sh
symfony console messenger:consume scheduler_exchange_rates
```

This worker runs the regular import every 12 hours from startup. Restarting
resets the interval. Missed runs are skipped. Use the CLI update for an
immediate refresh. See [why 12 hours](architecture.md#synchronization).

Inspect the schedule with `symfony console debug:scheduler` and the message
handlers with `symfony console debug:messenger`.

## Password reset email

The default `MAILER_DSN=null://null` discards mail. To test recovery locally,
start Mailpit and find its browser port.

```sh
docker compose up -d mailer
docker compose port mailer 8025
```

Set `DEFAULT_URI` in `.env.local` to the browser URL printed by the server.
Restart the server and [async worker](#admin-imports-and-email) so Symfony CLI
can discover Mailpit. Give a test account a recovery email under **Users**.
Sign out, request a reset and open the email at the HTTP address returned by
the port command (for example, `http://127.0.0.1:49153`). Open the link from
an allowed IP.

## Tests and quality checks

Start the Compose database or set `DATABASE_URL` in `.env.test.local`.
Symfony ignores `.env.local` in tests. Doctrine appends `_test` to the base
database name. The tests use PostgreSQL and simulate FloatRates responses.

```sh
symfony console tailwind:build
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction
symfony composer run test
symfony composer run check
```

Use `symfony composer run test -- --filter CurrencyConverterTest` to run one
test class. The `check` script runs `phpstan`, `rector` and `php-cs-fixer-check`
without changing source files. **`symfony composer run fix` edits files.**

Check the service container, configuration, templates and database mapping
with these commands.

```sh
symfony console lint:container --env=test
symfony console lint:yaml config/ translations/ --env=test
symfony console lint:twig templates/ --env=test
symfony console doctrine:schema:validate --env=test
```

## Local server and assets

After the first run, start PostgreSQL and run `symfony serve -d`. Stop the
server with `symfony server:stop`. If you use Compose, `docker compose down`
stops the database and keeps its volume. A local restart with stored rates
took about 9 seconds, including the database health check.

For the optional `money-talks.wip` domain, run `symfony proxy:start` and set
the browser's automatic proxy URL to `http://127.0.0.1:7080/proxy.pac`.
If the browser does not trust the local certificate, run
`symfony server:ca:install`.

The server watches CSS through [its worker configuration](../.symfony.local.yaml).
The first build downloads the pinned Tailwind executable. The repository
includes the daisyUI plugin, so no Node.js installation is needed.
Keep complete class names in `templates/`, `src/` and `assets/` so Tailwind
can find them. Shared Twig components live in [templates/components](../templates/components/).
Icons load from [assets/icons](../assets/icons/) with remote lookup disabled.

## Production configuration

Set `APP_ENV=prod`, `APP_DEBUG=0`, `DATABASE_URL` and a private random
`APP_SECRET` in the deployment environment. Use the same secret on each
instance. Rotating it invalidates remember-me cookies. Serve the app over
HTTPS. For recovery, configure `MAILER_DSN`, `MAILER_FROM_ADDRESS` and
`DEFAULT_URI`, the public HTTPS origin used in email links.

Use migrations for deployments. **Keep local fixtures out of production.**
Build CSS before compiling assets so AssetMapper includes the new stylesheet.

```sh
symfony console doctrine:migrations:migrate --env=prod --no-interaction
symfony console tailwind:build --minify --env=prod
symfony console cache:clear --no-warmup --env=prod
symfony console asset-map:compile --env=prod
```

Run the [initial import](#exchange-rate-synchronization) and start the
[workers](#workers) in the production environment. The default `LOCK_DSN=flock`
coordinates processes sharing a lock directory on one host. Across hosts,
configure a shared non-expiring lock store such as PostgreSQL advisory locks.

### First administrator

A fresh installation denies all web requests until the allowlist has a match.
Use the deployment process to provision both records before opening the site.

1. Generate a password hash interactively with `symfony console security:hash-password --env=prod`.
2. Create an active row in `"user"` with a unique `username`, the hash in
   `password` and `["ROLE_ADMIN"]` in `roles`.
3. Add the administrator's client address to `allowed_ip.address`. Sign in
   from that address and manage further access in the [portal](guide.md#administration-portal).

If everyone loses access, restore the authorized account or IP entry through
the same deployment process. Preserve the existing database.

### IP allowlist

Behind a reverse proxy, set `SYMFONY_TRUSTED_PROXIES` to the controlled
proxy addresses. Set `SYMFONY_TRUSTED_HEADERS` to the headers those proxies
replace, including `x-forwarded-for` for the client IP and `x-forwarded-proto`
for TLS termination. Configure the proxies to overwrite incoming values.
The allowlist should contain the actual client addresses.

## Troubleshooting

| Symptom | First check |
| --- | --- |
| `403` on `/` or `/login` | Use the server's `127.0.0.1` URL. Verify the database, client IP and [trusted proxies](#ip-allowlist). The IP check runs before login. |
| No rates after setup | Fixtures create access only. Run [the update](#exchange-rate-synchronization) and reload. |
| Rates marked stale after an import | Check **Published at** in **Exchange rates**. The [48-hour limit](guide.md#read-the-rates) excludes weekends in UTC. |
| No Administration link | Sign out and sign back in with an active administrator's password. |
| Synchronization stays queued | Check that the [async worker](#admin-imports-and-email) runs against the same database as the web app. |
| Partial or failed import | Open **Synchronizations** and inspect `var/log/dev.log` locally or the worker's standard error in production. |
| No reset email | Check the account's recovery address, the mail transport, the async worker and the [request limits](guide.md#password-recovery). |
| Stale styles after a production build | Clear the generated `public/assets/` and `var/assets/` directories in the local checkout and rebuild CSS. |
