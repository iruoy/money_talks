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

Open the URL printed by Symfony CLI. Press Ctrl+C to stop the server.
If you used Docker, run `docker compose down` to stop the services and keep the data.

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

## Optional local domain

To use [money-talks.wip](https://money-talks.wip), run `symfony proxy:start`
and set your browser’s automatic proxy configuration URL to
`http://127.0.0.1:7080/proxy.pac`. If needed, run `symfony server:ca:install`
to trust Symfony’s local certificate authority.

## Make commands

| Command | Purpose |
| --- | --- |
| `make serve` | Start the Symfony server. |
| `make stop` | Stop the server from another terminal. |
| `make test` | Run PHPUnit. |
| `make check` | Run PHPStan, Rector and PHP CS Fixer without changing source files. |
| `make fix` | Apply refactoring and formatting fixes. |
