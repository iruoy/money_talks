# Money Talks

Enter one amount to see its value in every available currency. The converter
reads [FloatRates](https://www.floatrates.com/json-feeds.html) quotes stored
in PostgreSQL. It keeps working when the provider is offline.

[Design decisions](docs/architecture.md) · [Application and API](docs/guide.md) · [Tests](docs/operations.md#tests-and-quality-checks) · [Operations](docs/operations.md)

## First run

Use PHP 8.5 with PHP-FPM, DOM and `pdo_pgsql`, Composer and Symfony CLI.

Configure a [dedicated PostgreSQL database](docs/operations.md#local-database).
**Setup drops and recreates the configured database.** For a quicker start,
omit the optional `import-history` line. It took 76 seconds in a local test.

```sh
symfony composer install &&
symfony composer run setup &&
symfony console app:exchange-rates:update &&
symfony console app:exchange-rates:import-history EUR 2026-01-01 2026-12-19 &&
symfony serve -d &&
symfony console messenger:consume async -vv
```

Open the URL printed by the server. Sign in with **`admin`** and **`password`**.
Local setup allows only `127.0.0.1` and `::1`.

- Enter **100** and choose **EUR** under **From** to see all conversions.
  Choose **USD** under **To** to see its history, then swap currencies.
- Open **Administration** to manage users and allowed IP addresses or subnets.
- [Refresh rates on demand or on a schedule](docs/operations.md#exchange-rate-synchronization).

## AI use and time spent

An AI system implemented every GitHub issue without my intervention.
[Local Codex activity in this repository](docs/architecture.md#development-time)
totaled about **3 hours 49 minutes**. The logs do not establish my personal
working time or the runtime of the automated issue implementations.
