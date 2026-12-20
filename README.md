# Money Talks

Convert one amount into every available currency. The app reads
[FloatRates](https://www.floatrates.com/json-feeds.html) quotes from PostgreSQL.

## First run

You need PHP 8.5 with PHP-FPM and `pdo_pgsql`, Composer, Symfony CLI and Docker Compose.

Run this in a fresh checkout. **`composer run setup` drops the configured database.**
Setup requires the dev or test environment and the Doctrine fixtures bundle.

```sh
docker compose up -d database &&
symfony composer install &&
composer run setup &&
composer run serve -- -d &&
symfony console app:exchange-rates:update
```

Open the `127.0.0.1` URL Symfony prints.
Sign in as **`admin`** with password **`password`**. Only `127.0.0.1` and `::1`
have access initially.

The last command imports rates. Reload the page once it finishes.

- Enter **100** and choose **EUR** under **From**. Choose **USD** under **To** to see its history, then swap currencies.
- Open **Administration** to manage users, IP addresses and subnets.
- Repeat `symfony console app:exchange-rates:update` to refresh rates.

## Run again

With dependencies installed and rates saved, startup took about 9 seconds locally.

```sh
docker compose up -d --wait database && composer run serve -- -d
```

Stop with `composer run stop && docker compose down`. The database volume persists.

## AI use and time spent

An AI system implemented every GitHub issue without my intervention.
[Local Codex logs](docs/architecture.md#development-time) show about
**4 hours 15 minutes** of activity, counting overlapping sessions once.

- **Money Talks (1 h 57 min)** covered local hosting (40 min), planning and
  writing issues (35 min), reviewer setup and docs (25 min), and tools (17 min).
- **Conductor (2 h 17 min more)** covered configuring the automation (22 min),
  fixing review and issue status updates (37 min), resolving merge conflicts
  and stalled runs (70 min), and improving the activity log (8 min).

## Further reading

[Architecture and trade-offs](docs/architecture.md) · [Tests](docs/operations.md#tests-and-quality-checks) · [Scheduled updates](docs/operations.md#scheduler-worker) · [API](docs/guide.md#read-only-api) · [Application guide](docs/guide.md)
