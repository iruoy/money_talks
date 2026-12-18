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

Run the migrations, build the CSS and start the application.

```sh
symfony console doctrine:migrations:migrate --no-interaction --allow-no-migration
symfony console tailwind:build
symfony serve
```

The Symfony server watches for changes and rebuilds the CSS. For a production
build, run `symfony console tailwind:build --minify --env=prod` before
`symfony console asset-map:compile --env=prod`.

Open the URL printed by Symfony CLI. Press Ctrl+C to stop the server.
If you used Docker, run `docker compose down` to stop the services and keep the data.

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

| Command | Purpose |
| --- | --- |
| `make serve` | Start the Symfony server. |
| `make stop` | Stop the server from another terminal. |
| `make test` | Run PHPUnit. |
| `make check` | Run PHPStan, Rector and PHP CS Fixer without changing source files. |
| `make fix` | Apply refactoring and formatting fixes. |
