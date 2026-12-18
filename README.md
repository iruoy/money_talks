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

| Command | Purpose |
| --- | --- |
| `make serve` | Start the Symfony server. |
| `make stop` | Stop the server from another terminal. |
| `make test` | Run PHPUnit. |
| `make check` | Run PHPStan, Rector and PHP CS Fixer without changing source files. |
| `make fix` | Apply refactoring and formatting fixes. |
