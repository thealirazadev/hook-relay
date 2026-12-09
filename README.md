# hook-relay

[![CI](https://github.com/thealirazadev/hook-relay/actions/workflows/ci.yml/badge.svg)](https://github.com/thealirazadev/hook-relay/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

A self-hosted inbound webhook gateway built with Laravel. Point third-party webhooks (Stripe,
GitHub, Shopify, or any generic HMAC source) at a hook-relay ingest URL; it verifies the
signature, persists every event, and forwards each one to your configured destination URLs with
retries, dead-lettering, and a full per-attempt audit trail. A server-rendered dashboard lets you
browse, filter, inspect, and replay events and deliveries.

## Screenshots

Captured from the running dashboard seeded with `DemoSeeder` (synthetic Stripe/GitHub/Shopify
sources and `example.com` destinations); reproduce with the steps under
[Demo data and screenshots](#demo-data-and-screenshots).

![Events browse screen with source, event-type, date-range, and provider-id filters above a table of eight webhook events from Stripe, GitHub, and Shopify sources](docs/images/events-browse.png)

*Events browse: combinable filters over ingested events, with bulk replay.*

![Deliveries browse screen with status, source, and destination filters above a table of deliveries showing pending, delivered, failed, and dead status badges and attempt counts](docs/images/deliveries-browse.png)

*Deliveries browse: every fan-out delivery with its status and attempt count.*

![Delivery detail for a dead delivery to the Analytics Pipeline, showing an eight-row attempt history with HTTP 500/502/503 responses, a connection-refused error, and a request timeout](docs/images/delivery-detail.png)

*Delivery detail: the full per-attempt audit trail - HTTP statuses, errors, and durations.*

![Dead-letter queue listing two deliveries that exhausted all eight attempts, each with a requeue action and a requeue-all button](docs/images/dead-letter-queue.png)

*Dead-letter queue: deliveries that exhausted their attempts, with single and bulk requeue.*

## Stack

- PHP 8.2+ / Laravel 12.x
- SQLite (local dev) / MySQL 8.x (production)
- Database queue driver (no Redis dependency)
- Blade + one static CSS file for the dashboard (no Node toolchain)
- Pest (feature + unit tests) on PHPUnit
- Laravel Pint (PSR-12 formatting)

Documentation in `docs/`:

- [`architecture.md`](docs/architecture.md) - app flow, delivery state machine, data model
- [`api-contracts.md`](docs/api-contracts.md) - ingest endpoint, envelopes, provider schemes, outbound headers
- [`design.md`](docs/design.md) - dashboard visual and accessibility conventions
- [`testing.md`](docs/testing.md) - test strategy, commands, and what CI runs
- [`decisions.md`](docs/decisions.md) - design decisions and the reasons behind them

## Install

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan app:create-user you@example.com   # prompts for a password
```

The hook-relay settings (`INGEST_MAX_BODY_KB`, `DELIVERY_TIMEOUT_SECONDS`,
`DELIVERY_MAX_ATTEMPTS`, `RETENTION_DAYS`, `DELIVERY_ALLOW_PRIVATE_NETWORKS`,
`DELIVERY_USE_ENVIRONMENT_PROXY`, `GENERIC_REQUIRE_SIGNED_TIMESTAMP`,
`GENERIC_TIMESTAMP_TOLERANCE_SECONDS`) live in `.env`; see `.env.example` for defaults.

## Run

Three processes make up a full local instance:

```bash
php artisan serve          # dashboard + ingest endpoint
php artisan queue:work     # delivers events to destinations
php artisan schedule:work  # runs retention pruning (only needed to exercise pruning)
```

Log in at `/login`, create a source to get its ingest URL (`POST /ingest/{key}`), add a
destination, and route the destination to the source on the source's edit screen. Point a
provider webhook at the ingest URL, or send a signed request yourself.

## Private network destinations

Destination URLs are operator-controlled, so hook-relay refuses to deliver to private, loopback,
link-local (including cloud metadata endpoints such as `169.254.169.254`), carrier-grade NAT,
multicast and other non-public addresses. The check runs at delivery time against every address the
destination host resolves to, and the request is then pinned to exactly those addresses, so a DNS
answer that changes between the check and the connection cannot redirect it. A blocked attempt is
recorded with the reason and the delivery goes straight to the dead-letter queue, because retrying
would only be refused again; requeue it once the destination is fixed. A host that does not resolve
is retried with backoff like any connection failure. Saving a destination whose URL is, or
currently resolves to, such an address is rejected up front.

The destination host must be written in plain ASCII: enter an internationalised domain name in its
punycode form (`xn--bcher-kva.example`, not `bücher.example`). The HTTP client converts such names
before its own lookup, so they could not be pinned to the vetted addresses, and they are refused
both when saving and at delivery time.

To develop against a receiver on your own machine or network, set
`DELIVERY_ALLOW_PRIVATE_NETWORKS=true`. Leave it `false` in production.

Deliveries do not use a proxy from the worker's environment (`HTTP_PROXY`, `HTTPS_PROXY`,
`ALL_PROXY`). A proxy resolves and connects to the destination itself, so the check above would
judge only what the worker resolved, and a host that the proxy resolves to a private address would
get through. If deliveries must leave through an egress proxy, set
`DELIVERY_USE_ENVIRONMENT_PROXY=true`, and only with a proxy that refuses private, loopback and
link-local addresses on its own: with it on, that protection depends on the proxy.

## Generic sources and replay

A generic source signs the body only (`X-Signature: sha256=<hex hmac_sha256(secret, body)>`) and is
deduplicated on its optional `X-Event-Id`, which is not signed. Anyone who captures one request can
send it again under a new event id, and it is accepted as a new event. To close that, set
`GENERIC_REQUIRE_SIGNED_TIMESTAMP=true`: every generic sender must then send `X-Timestamp` (Unix
seconds) and sign `"{timestamp}.{body}"` instead, and a request whose timestamp is more than
`GENERIC_TIMESTAMP_TOLERANCE_SECONDS` (300 by default) from the relay's clock is refused with 401.
A replay is then limited to that window. The setting is off by default and applies to every generic
source, because a sender still signing the body alone would be refused; update the senders first.

## Verifying forwarded deliveries

Every request hook-relay forwards to a destination is signed so the consumer can prove it came from
the relay and was not tampered with in transit. Each destination has its own signing secret,
generated on creation and viewable (and rotatable) on its edit screen in the dashboard. Copy that
secret into the consumer that receives the destination's deliveries.

Each forwarded request carries:

- `X-Relay-Timestamp` - Unix epoch seconds when the relay signed the delivery.
- `X-Relay-Signature` - `sha256=<hex hmac_sha256(secret, "{timestamp}.{raw body}")>`.

To verify, recompute the HMAC over `"{timestamp}.{raw body}"` with your copy of the secret, compare
it to the header in constant time, and reject anything whose timestamp is outside your tolerance:

```php
function relayDeliveryIsValid(string $rawBody, string $timestamp, string $signature, string $secret, int $toleranceSeconds = 300): bool
{
    // Reject stale deliveries to limit the replay window.
    if (abs(time() - (int) $timestamp) > $toleranceSeconds) {
        return false;
    }

    $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);

    // Constant-time comparison; never use == on signatures.
    return hash_equals($expected, $signature);
}
```

```js
// Node.js
const crypto = require("crypto");

function relayDeliveryIsValid(rawBody, timestamp, signature, secret, toleranceSeconds = 300) {
  if (Math.abs(Math.floor(Date.now() / 1000) - Number(timestamp)) > toleranceSeconds) return false;
  const expected = "sha256=" + crypto.createHmac("sha256", secret).update(`${timestamp}.${rawBody}`).digest("hex");
  const a = Buffer.from(expected), b = Buffer.from(signature);
  return a.length === b.length && crypto.timingSafeEqual(a, b);
}
```

Verify against the **raw request body bytes**, exactly as received, before any JSON parsing or
re-serialization - re-encoding changes the bytes and breaks the signature. The signature covers the
timestamp too, so a forged timestamp fails verification.

### Rotating a signing secret

Open the destination's edit screen and use **Rotate signing secret**. The new secret is shown once;
copy it into the consumer immediately. Rotation takes effect on the next delivery (including
requeues and replays), and the previous secret stops verifying at once, so rotate during a
maintenance window or update the consumer to accept both secrets briefly if you cannot tolerate a
gap.

## Demo data and screenshots

`database/seeders/DemoSeeder.php` populates an obviously synthetic dataset (Stripe/GitHub/Shopify
sources, `example.com` destinations, events and deliveries in every state with full attempt trails)
for demos and the screenshots above.

```bash
php artisan migrate:fresh --force
php artisan db:seed --class=DemoSeeder --force   # login: demo@example.com / password
```

`scripts/capture-screenshots.mjs` drives Playwright over the seeded dashboard to regenerate the PNGs
in `docs/images/`. It needs Playwright (not a dependency of this repo) and a running server:

```bash
npm i -g playwright && npx playwright install chromium
php artisan serve &   # http://127.0.0.1:8000
NODE_PATH=$(npm root -g) node scripts/capture-screenshots.mjs
```

## Test

```bash
php artisan test              # full suite (Pest on PHPUnit)
./vendor/bin/pest             # equivalent
./vendor/bin/pint --test      # PSR-12 formatting check
```

## Production

`php artisan migrate --force`, run `php artisan queue:work` under a supervisor, and add a cron
entry for `php artisan schedule:run` every minute. Set `APP_DEBUG=false`, serve ingest URLs over
HTTPS, and run `php artisan queue:restart` on deploy so workers pick up new code. Back up `APP_KEY`:
it encrypts the stored source and destination signing secrets, so rotating or losing it makes them
unreadable.

## Benchmark

Measured with `benchmarks/delivery_throughput.php`, which delivers to a local `php -S` echo server
(200 OK) over loopback and does the real per-delivery work - the `delivering` → attempt-row →
`delivered` state writes plus a live Guzzle POST. No mocking.

Conditions: 12th Gen Intel Core i5-1235U (12 threads), 32 GB RAM, Ubuntu 24.04, PHP 8.2.29,
SQLite 3.37.2. One synchronous worker (`QUEUE_CONNECTION=sync`), 500 deliveries against a throwaway
SQLite database, 20-delivery warmup.

| Metric | Value |
|---|---|
| Throughput (single worker) | ~68 deliveries/s (median of 5 warm runs; 68-70 steady-state, ~43 on a cold first run) |
| Per-delivery wall time | ~15 ms (three committed SQLite writes + one HTTP POST) |
| HTTP round-trip per attempt | ~1 ms p50, ~2 ms p95 |

Retry backoff for attempt _n_ is `min(30 x 2^(n-1), 3600)` seconds, jittered by a uniform factor in
`[0.8, 1.2]`. Measured base delays and observed jitter bounds over 10,000 samples per attempt:

| Attempt | Base (s) | Observed min (s) | Observed max (s) |
|---|---|---|---|
| 1 | 30 | 24 | 36 |
| 2 | 60 | 48 | 72 |
| 3 | 120 | 96 | 144 |
| 4 | 240 | 192 | 288 |
| 5 | 480 | 384 | 576 |
| 6 | 960 | 768 | 1152 |
| 7 | 1920 | 1536 | 2304 |

Throughput here is bound by SQLite's synchronous per-transaction commit, not by the ~1 ms network
hop. Production runs on MySQL with multiple `php artisan queue:work` processes, which raises
aggregate throughput roughly linearly with worker count until database write contention dominates.

Run it yourself: `php benchmarks/delivery_throughput.php [count]`. It uses a throwaway database and
echo server, both cleaned up on exit, and never touches your dev data.

## Design decisions

The trade-offs that shaped hook-relay, and the alternatives they were weighed against. Fuller
rationale lives in [`docs/decisions.md`](docs/decisions.md) and `docs/architecture.md`.

- **At-least-once delivery, not exactly-once.** A delivery is retried until a `2xx` is observed or
  the attempt cap is hit. A crash between a successful POST and recording the result causes a
  re-send, never a lost event. Exactly-once across an untrusted network is not achievable without
  downstream cooperation, so instead every request carries a stable `X-Relay-Event-Id` (unchanged
  across retries, requeues, and replays) and consumers dedupe on it.

- **Database queue, not Redis.** The queue is the heart of the product, and the `database` driver
  keeps the whole deployment a single PHP + database box. The trade-off is lower throughput and
  DB-polling overhead versus Redis; it is acceptable because a self-hosted relay handles hundreds
  of events per minute, not thousands per second, and dropping the Redis dependency makes
  self-hosting materially easier. Queue and failed-job state share the database backup story.

- **Dedupe by provider event id, with a payload-hash fallback.** The idempotency key is a unique
  `(source_id, dedupe_key)` index. `dedupe_key` is the provider's own event id (Stripe `id`,
  `X-GitHub-Delivery`, `X-Shopify-Webhook-Id`, generic `X-Event-Id`) when present, otherwise
  `sha256:<hex of the raw body>`. This dedupes provider-side retries precisely when an id exists
  and still catches byte-identical re-sends when it does not, without trusting the client to supply
  a key.

- **Duplicate ingest returns `200`, not `409`.** Providers treat any non-2xx as a failure and will
  retry the webhook, often forever. A duplicate is a success from the sender's perspective - the
  event is already safely stored - so it returns `200` with `{"duplicate": true}` rather than a
  conflict status that would trigger an unwanted retry storm.

- **Replay uses current routing, not a snapshot.** Replaying an event reuses the existing event row
  (same ULID, so downstream dedupe still holds) and fans out fresh deliveries to the destinations
  routed to the source *right now*. There is intentionally no unique key on
  `(webhook_event_id, destination_id)`: a replay is meant to create additional deliveries, letting
  operators re-drive traffic to destinations that were added, fixed, or re-enabled after the
  original ingest.

## License

License: MIT
