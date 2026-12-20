# Application and API guide

[First run](../README.md#first-run) · [Administration](#administration-portal) · [API](#read-only-api) · [Troubleshooting](operations.md#troubleshooting)

## Convert an amount

1. Open `/` and sign in. The local fixtures create the user `admin` with
   password `password`. Choose **Remember me** only on a trusted device.
2. Enter `100` under **Amount** and choose **EUR** under **From**. Leave
   **To** on **All currencies** to see every available conversion. The table
   scrolls independently of the page.
3. Choose **USD** under **To**, or click **View history** on the USD row.
   The selected result shows the converted amount and the rate for one EUR.
   The full results table stays available.
4. Click **Swap currencies**. You are now converting **100 USD to EUR**.
   The number you entered stays the same, and the app reads the USD to EUR quote.

Use a positive amount with a decimal point if needed. For example, `10.25` is
valid for EUR. JPY takes whole units. Changing the source can change which
amounts are valid.

## Read the rates

**Published at** tells you when FloatRates issued the quote. **Retrieved at**
in the admin portal tells you when the app stored it. The converter marks a
quote **Stale** after 48 hours from publication, excluding Saturdays and
Sundays in UTC. For example, a quote published at 15:00 UTC on Friday stays
current through 15:00 UTC on Tuesday. Checking the same quote again does
not reset its age.

The chart starts at **30 days**. Choose **7 days**, **90 days** or **All time**
to change the window. The quick start imports history for EUR pairs. Other
pairs may have a single point until you [import their history](operations.md#import-historical-rates)
or collect more updates.

## Administration portal

Open **Administration** or `/admin`. You need an active administrator account
and a full login. If a remember-me cookie restored your session, sign out and
sign in with your password.

| Page | What to try |
| --- | --- |
| Dashboard | Compare the latest attempt with the last successful import. **Synchronize now** queues a job for the [async worker](operations.md#admin-imports-and-email). |
| Users | Create a user, set an optional recovery email, change a password, or grant administrator access. Leave the password blank when editing to keep it. Deletion requires confirmation. |
| Allowed IP entries | Manage IPv4, IPv6 and CIDR entries. In a local checkout, add `192.0.2.0/24` and enter `192.0.2.17` in **Check IP access**. Remove the example when finished. |
| Exchange rates | Search for `EUR` or `EUR/USD`. Compare both quotes and their timestamps. Open history and choose **Switch direction** to see the other quote. |
| Synchronizations | Check the trigger, duration, imported and skipped publications, failed feeds and failure summary for each run. |

You cannot disable or delete your own account. The last active administrator
must keep access. Editing or removing an IP entry must leave a rule covering
your current address. [Access control](architecture.md#access-control)
explains how the app enforces these rules.

## Sign-in security

Users sign in with their username. An optional recovery email must be unique
regardless of case. **Remember me** lasts 30 days. Signing out clears the
cookie on that device. Changing the password invalidates the account's
existing remember-me cookies. The IP allowlist applies on every request.

Repeated failed sign-ins trigger throttling. The limits are five attempts per
minute for a username and client IP and 25 per minute across usernames for
that IP. IPv6 clients share limits within a `/64` network.

## Password recovery

Choose **Forgot your password?** and enter the recovery email. The response
is the same whether an account matches or not. Follow the emailed link from
an allowed IP. [Local mail setup](operations.md#password-reset-email) uses
Mailpit and a worker.

Links expire after one hour. The app limits new links to one per account per
hour and processes up to five valid recovery form submissions per IP per hour.
Changing the password or recovery email revokes outstanding links.

## Read-only API

The API uses the browser session and IP allowlist. After signing in, run this
in the browser console on the app's page. The browser sends the session cookie.

```js
const response = await fetch('/api/v1/convert/EUR/USD?amount=100');
console.log(response.status, await response.json());
```

This example uses a stored quote from 18 December 2026. Your rate will vary.

```json
{
  "source": "EUR",
  "target": "USD",
  "sourceAmount": "100.00",
  "targetAmount": "107.12",
  "rate": "1.07116605",
  "publishedAt": "2026-12-18T22:55:02Z"
}
```

All six endpoints accept `GET`. Amounts and rates are decimal strings.
`publishedAt` is a UTC timestamp.

| Request | Response |
| --- | --- |
| `/api/v1/currencies` | `currencies` with a code and name for each stored currency |
| `/api/v1/rates/EUR` | `source` and the latest `rates` by target |
| `/api/v1/rates/EUR/USD` | A directed rate and publication time for one pair |
| `/api/v1/rates/EUR/USD/history?days=30` | The pair's `rates` in chronological order |
| `/api/v1/convert/EUR?amount=100` | `source`, `sourceAmount` and all usable `conversions` |
| `/api/v1/convert/EUR/USD?amount=100` | One conversion, as shown above |

Use three uppercase letters per code and different source and target currencies.
Conversions require `amount` and use the same precision rules as the form.
History accepts `days=7`, `30` or `90` and defaults to `30`. An existing pair
with no observations in the window returns `200` and an empty `rates` array.

For example, `/api/v1/convert/EUR/USD?amount=1.001` returns HTTP 400 with this body.

```json
{"code":"invalid_request","message":"The request parameters are invalid."}
```

| Status | Meaning |
| --- | --- |
| 400 | Invalid code format, identical currencies, invalid amount or unsupported period |
| 401 | Sign-in required |
| 403 | Access denied, including an IP outside the allowlist |
| 404 | Unknown route, currency or history pair |
| 405 | Method other than GET |
| 503 | No rate or usable conversion for the requested source or pair |

See the [API tests](../tests/Api/CurrencyApiTest.php) for complete response
examples, validation cases and access checks.
