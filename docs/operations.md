# Administration and operation

Run commands from the project root against the same environment and database as
the application. The examples use Symfony CLI, which exposes connection settings
from running Compose services. For production, select the production environment
and use the deployment's configuration, for example with `--env=prod`.

## Users

```sh
symfony console app:user:create alice
symfony console app:user:create bob --email=bob@example.com
symfony console app:user:list
symfony console app:user:change-email alice alice@example.com
symfony console app:user:change-password alice
symfony console app:user:delete alice
```

Create and change-password require an interactive terminal and prompt twice for
a hidden password. They fail if input cannot be hidden. Do not put passwords on
the command line. The list prints usernames only. Delete defaults to no; answer
`yes` or `y` to confirm. Changing a password invalidates that user's existing
remember-me cookies.

Recovery email addresses are optional and must be unique regardless of case.
Users sign in with their username, not their recovery email address.
See [Password recovery](../README.md#password-recovery) for mail configuration
and worker startup.

## IP allowlist

The allowlist is empty initially. HTTP requests from unlisted clients receive 403
before authentication, even with an existing session. Console commands remain
available so an administrator can restore access. Add IPv4 or IPv6 addresses or
CIDR networks, list entries, and remove entries:

```sh
symfony console app:allowed-ip:add 192.0.2.0/24
symfony console app:allowed-ip:add ::1
symfony console app:allowed-ip:list
symfony console app:allowed-ip:remove 192.0.2.0/24
```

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
Build CSS and clear the cache before compiling production assets so AssetMapper
does not reuse an older stylesheet:

```sh
symfony console tailwind:build --minify --env=prod
symfony console cache:clear --no-warmup --env=prod
symfony console asset-map:compile --env=prod
```

## Tests and quality checks

Build CSS and create and migrate the separate test database before running the
suite. Check the test database configuration before creating or migrating it.

```sh
symfony console tailwind:build
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction
make test
```

`make test` runs PHPUnit. `make check` runs PHPStan, Rector in dry-run mode and
PHP CS Fixer in check mode without changing source files. `make fix` applies
Rector and PHP CS Fixer changes. Validate the container, configuration, templates
and migrated test schema with:

```sh
make check
symfony console lint:container --env=test
symfony console lint:yaml config/ --env=test
symfony console lint:twig templates/ --env=test
symfony console doctrine:schema:validate --env=test
```
