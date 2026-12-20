# Administration and operation

Run commands from the project root against the same environment and database as
the application. The examples use Symfony CLI, which exposes connection settings
from running Compose services. For production, select the production environment
and use the deployment's configuration, for example with `--env=prod`.

## Users

Sign in as an administrator and open **Administration** > **Users** to create,
edit or delete accounts. Choose **Edit** to change a password, recovery email
or administrator privileges. Changing a password invalidates the user's
remember-me cookies.

Recovery email addresses are optional and must be unique regardless of case.
Users sign in with their username.
See [Password recovery](guide.md#password-recovery) for mail configuration
and worker startup.

## IP allowlist

Local setup allows `127.0.0.1` and `::1`. Unlisted clients receive HTTP 403
before authentication, even with an existing session.

Open **Administration** > **Allowed IP entries** to manage IPv4 addresses,
IPv6 addresses and CIDR networks. Check the new address before removing an
old entry. The portal requires at least one entry that covers your current IP.

Behind a reverse proxy, configure `SYMFONY_TRUSTED_PROXIES` with the proxy
addresses and `SYMFONY_TRUSTED_HEADERS` with the headers they set, for example
`x-forwarded-for`. Trust only controlled proxies and make sure they replace
untrusted forwarding headers. Allow client addresses, not proxy addresses. If a
trusted proxy terminates TLS, it must replace `x-forwarded-proto`, and that
header must be included in `SYMFONY_TRUSTED_HEADERS` so Symfony recognizes HTTPS.

## Exchange rate synchronization

Run migrations before synchronizing the available FloatRates feeds manually:

```sh
symfony console doctrine:migrations:migrate --no-interaction --allow-no-migration
symfony console app:exchange-rates:update
```

The command counts new or updated pair publications as imported and unchanged
publications as skipped. Failures include discovery, download, validation and
storage errors. Exit code 0 means no
failures, including when nothing was imported. Exit code 1 means an aborted or
partially failed run; check the application logs. Exit code 75 means another
run holds the lock and this run did not start.

`FLOATRATES_ORIGIN` defaults to `https://www.floatrates.com`. An alternative
must be an HTTPS origin without a path or port. `LOCK_DSN` defaults to `flock`,
which prevents overlapping runs on the same host when they share the lock
directory. For multiple hosts, configure a shared non-expiring lock store, such
as a PostgreSQL advisory lock backend (`postgresql+advisory://...`). The manual
command and scheduler worker use the same nonblocking lock.

### Import historical rates

Run the daily update first. To fill gaps for one base currency, pass the
currency code and either one past date or an inclusive range of UTC dates.

```sh
symfony console app:exchange-rates:import-history EUR 2026-12-01 2026-12-15
```

The command reads [FloatRates historical XML](https://www.floatrates.com/historical-exchange-rates.html)
from the last date backwards. It only inserts pairs that have a newer stored
quote and no quote on the reported day. It skips pairs if either rate rounds
to zero. Each date commits separately, so a failed run can be retried safely.
The command shares the daily update lock and runs only when invoked manually.

### Scheduler worker

Start one long-lived worker and use a process manager to restart it if it exits:

```sh
symfony console messenger:consume scheduler_exchange_rates
```

The schedule dispatches `App\Message\SynchronizeExchangeRates` every 12 hours
from worker startup.
Restarting resets the interval; missed runs are not replayed. A lock conflict,
synchronization error or nonzero failed count is logged and reported to Messenger
as a failed message. Inspect registration with:

```sh
symfony console debug:scheduler
symfony console debug:messenger
```

## Production configuration

Use `APP_ENV=prod`, a production `DATABASE_URL`, and a private random
`APP_SECRET`. Store secrets in the deployment environment or Symfony's secrets
vault, not committed files. Use the same secret on all instances; changing it
invalidates remember-me cookies. Serve the application over HTTPS and configure
trusted proxies as described above. Run migrations for the deployed database.

On a fresh database, migrations leave the user and IP allowlist tables empty.
Provision an active administrator and allow that administrator's client IP
during deployment. If every administrator loses access, restore the account
or allowlist entry through the deployment process. Local setup deletes the
database and installs a public development password.

Build CSS and clear the cache before compiling production assets so AssetMapper
does not reuse an older stylesheet:

```sh
symfony console tailwind:build --minify --env=prod
symfony console cache:clear --no-warmup --env=prod
symfony console asset-map:compile --env=prod
```

## Tests and quality checks

Start the Compose database or set `DATABASE_URL` in `.env.test.local` for a
local PostgreSQL server. Symfony ignores `.env.local` during tests. Doctrine
adds `_test` to the database name. Build CSS and prepare the test database
before the first run.

```sh
symfony console tailwind:build
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction
composer run test
```

`composer run check` runs PHPStan, Rector and PHP CS Fixer without changing
source files. Use `composer run fix` to apply the suggested code changes.
The [Composer scripts](guide.md#composer-scripts) also let you run each check
separately. Run the following commands to check the code, container,
configuration, templates and test schema.

```sh
composer run check
symfony console lint:container --env=test
symfony console lint:yaml config/ --env=test
symfony console lint:twig templates/ --env=test
symfony console doctrine:schema:validate --env=test
```
