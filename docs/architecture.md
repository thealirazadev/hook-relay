# Architecture - hook-relay

## App flow

```
Provider (Stripe / GitHub / Shopify / generic)
        │  POST /ingest/{ingest_key}  (raw body + provider signature header)
        ▼
Ingest pipeline
        ├─ resolve Source by ingest_key      → unknown key: 404, nothing stored
        ├─ enforce payload size limit        → too large: 413, nothing stored
        ├─ verify signature (provider class) → invalid: 401, nothing stored, logged
        ├─ derive dedupe key                 → provider event id (hashed if over-long), else sha256(body)
        ├─ duplicate? (source_id+dedupe_key) → 200 {duplicate: true}, nothing new
        └─ persist WebhookEvent + fan out to deliveries in one DB transaction
                │
                ▼
        create one Delivery per Destination routed to the Source (state: pending)
        dispatch DeliverEvent job per delivery after commit (database queue)
                │
                ▼
Queue worker (php artisan queue:work)
        ├─ state: delivering
        ├─ POST payload to destination URL
        │     headers: X-Relay-Event-Id, X-Relay-Delivery-Id, X-Relay-Source,
        │              X-Relay-Timestamp, X-Relay-Signature (HMAC over ts.body),
        │              original Content-Type; 10s timeout; redirects not followed
        ├─ record DeliveryAttempt (status, headers, body excerpt, duration | error)
        ├─ 2xx        → state: delivered (terminal)
        ├─ non-2xx / timeout / connection error
        │     ├─ attempts < max → state: failed, next_attempt_at set,
        │     │                    job retries after backoff + jitter
        │     └─ attempts = max → state: dead (terminal until manual requeue)
        ▼
Dashboard (Blade, session auth)
        ├─ sources / destinations CRUD + routing
        ├─ events index (filter: source, type, date, id search) + detail + replay
        ├─ deliveries index (filter: status, source, destination) + attempt history
        └─ DLQ view (state = dead) with single / bulk requeue → back to pending
```

## Request lifecycle

**Ingest** (`routes/ingest.php`, minimal middleware - no session, no CSRF):
1. Route `POST /ingest/{ingestKey}` matched; throttle per ingest key applies.
2. `IngestController` resolves the source, checks size, and delegates verification and
   metadata extraction to the source's provider class.
3. On acceptance it persists the event and creates its deliveries inside one DB transaction, so a
   fan-out failure rolls the event back and the provider's retry re-ingests it rather than
   short-circuiting on a stranded, delivery-less duplicate. Delivery jobs are dispatched only after
   that transaction commits, so a worker never sees a delivery whose rows are not yet persisted. It
   then returns the JSON envelope. All failures return the single JSON error envelope.

**Dashboard** (`routes/web.php`, full web middleware):
1. `auth` middleware guards everything except `GET|POST /login`.
2. Form Requests validate all input; controllers stay thin; Blade renders server-side.
3. Mutations are plain form POSTs with CSRF; feedback via session flash + redirect.

## Delivery state machine

States live on `deliveries.status`. Transitions are the only allowed ones:

| From | To | Trigger |
|---|---|---|
| - | `pending` | Event accepted, replay, or manual requeue |
| `pending` | `delivering` | Worker picks up the job |
| `delivering` | `delivered` | Destination returned 2xx (terminal) |
| `delivering` | `failed` | Non-2xx, timeout, or connection error with attempts remaining; `next_attempt_at` set |
| `failed` | `delivering` | Queue retries the job at `next_attempt_at` |
| `delivering` | `dead` | Attempt failed and the attempt cap is reached (terminal) |
| `dead` | `pending` | Manual requeue from the DLQ view (fresh job, fresh attempt budget) |

**Single-owner transitions.** The two transitions that can race are single conditional `UPDATE`s
on `deliveries`: a worker claims `pending`/`failed` -> `delivering` (incrementing `attempt_count` in
the same statement) and a requeue moves `dead` -> `pending`. Whoever loses the update does nothing,
so a double-submitted requeue dispatches one job and two jobs for the same delivery never send at
once. A `delivering` row can be reclaimed only after `DELIVERY_TIMEOUT_SECONDS` + 15s, the same value
used as the job's worker timeout, which is how a delivery stranded by a killed worker recovers
without letting a slow in-flight attempt be duplicated.

**At-least-once semantics.** A delivery is retried until a 2xx is observed or the cap is hit; a
crash between a successful POST and recording the result causes a re-send, never a lost event.
Downstream consumers must dedupe on `X-Relay-Event-Id` (stable across retries and replays).

**Backoff schedule.** Retry delay for attempt n (n ≥ 1 failed attempts so far) is
`min(30 * 2^(n-1), 3600)` seconds, then multiplied by a uniform random factor in `[0.8, 1.2]`
(jitter, so synchronized failures do not retry in lockstep). With the default cap of 8 attempts:
~30s, 1m, 2m, 4m, 8m, 16m, 32m after the first try - roughly one hour of cover, then `dead`.
Implemented with the framework's job retry mechanics: `tries` = `DELIVERY_MAX_ATTEMPTS`, a failed
attempt calls `release()` with the delay from `App\Support\Backoff`, the attempt that spends the
budget marks the delivery `dead`, and `failed()` does the same for a job the queue gives up on. A manual requeue dispatches
a brand-new job with a fresh budget; `deliveries.attempt_count` keeps the lifetime total and
attempt rows are never deleted, so the audit trail survives requeues.

## Folder / file tree

```
app/
├── Console/Commands/
│   └── CreateOperatorCommand.php          # app:create-user {email} (prompts for password)
├── Http/
│   ├── Controllers/
│   │   ├── IngestController.php           # POST /ingest/{ingestKey}
│   │   ├── Auth/LoginController.php       # show, login, logout
│   │   ├── DashboardController.php        # home: counts + recent activity
│   │   ├── SourceController.php           # CRUD + destination routing checkboxes
│   │   ├── DestinationController.php      # CRUD
│   │   ├── EventController.php            # index, show, replay, bulkReplay
│   │   ├── DeliveryController.php         # index, show
│   │   └── DlqController.php              # index, requeue, requeueAll
│   ├── Requests/
│   │   ├── LoginRequest.php
│   │   ├── StoreSourceRequest.php
│   │   ├── UpdateSourceRequest.php
│   │   ├── StoreDestinationRequest.php
│   │   ├── UpdateDestinationRequest.php
│   │   └── BulkReplayRequest.php          # event ids, max 100 per request
│   └── Middleware/                        # framework defaults; no custom middleware
├── Jobs/
│   └── DeliverEvent.php                   # one job per delivery; retries via tries/backoff
├── Models/
│   ├── User.php
│   ├── Source.php
│   ├── Destination.php
│   ├── WebhookEvent.php                   # named to avoid clashing with the Event facade
│   ├── Delivery.php
│   └── DeliveryAttempt.php
└── Support/
    ├── Providers/
    │   ├── Provider.php                   # interface: verify, eventId, eventType
    │   ├── StripeProvider.php             # Stripe-Signature t/v1, 300s tolerance
    │   ├── GithubProvider.php             # X-Hub-Signature-256
    │   ├── ShopifyProvider.php            # X-Shopify-Hmac-Sha256 (base64)
    │   ├── GenericProvider.php            # X-Signature: sha256=<hex>
    │   └── ProviderResolver.php           # provider enum -> instance
    ├── Backoff.php                        # delay-with-jitter calculation
    ├── DeliverySigner.php                 # HMAC over ts.body for outbound signature headers
    └── HeaderFilter.php                   # strips denylisted headers before storage

config/
└── hook_relay.php                         # size limit, timeout, attempts, retention (env-backed)

database/
├── migrations/
│   ├── 0001_01_01_000000_create_users_table.php
│   ├── 0001_01_01_000001_create_cache_table.php
│   ├── 0001_01_01_000002_create_jobs_table.php        # database queue + failed_jobs
│   ├── 2026_07_01_000100_create_sources_table.php
│   ├── 2026_07_01_000200_create_webhook_events_table.php
│   ├── 2026_07_01_000300_create_destinations_table.php
│   ├── 2026_07_01_000400_create_source_destination_table.php
│   ├── 2026_07_01_000500_create_deliveries_and_attempts_tables.php
│   └── 2026_07_27_000100_add_signing_secret_to_destinations_table.php  # outbound signing
├── factories/                             # User, Source, Destination, WebhookEvent,
│   └── ...                                # Delivery, DeliveryAttempt
└── seeders/{DatabaseSeeder,DemoSeeder}.php      # DemoSeeder: synthetic data for screenshots

public/css/app.css                         # the only stylesheet; no Node build

resources/views/
├── layouts/app.blade.php                  # nav, flash messages, footer
├── auth/login.blade.php
├── dashboard.blade.php
├── sources/{index,create,edit}.blade.php
├── destinations/{index,create,edit}.blade.php
├── events/{index,show}.blade.php
├── deliveries/{index,show}.blade.php
└── dlq/index.blade.php

routes/
├── web.php                                # login + dashboard (auth middleware)
└── ingest.php                             # POST /ingest/{ingestKey}; registered in
                                           # bootstrap/app.php without session/CSRF middleware

tests/
├── Feature/
│   ├── AccessibilityTest.php              # skip link, aria-current, status badge labels
│   ├── AuthTest.php                       # login, logout, throttling, app:create-user
│   ├── SourceCrudTest.php
│   ├── SourceRoutingTest.php              # destination checkboxes on the source edit screen
│   ├── DestinationCrudTest.php            # includes signing secret generation and rotation
│   ├── IngestTest.php                     # per-provider accept/reject, dedupe, 404/405/413
│   ├── IngestThrottleTest.php             # per-key 429 envelope, keys isolated
│   ├── DeliveryFanoutTest.php             # one pending delivery per active routed destination
│   ├── DeliveryJobTest.php                # Http::fake success/failure/retry/dead
│   ├── DeliverySigningTest.php            # outbound X-Relay-Signature, rotation
│   ├── DeliveryIndexTest.php              # delivery filters
│   ├── DeliveryDetailTest.php             # attempt history
│   ├── EventBrowsingTest.php              # event filters, detail, escaping
│   ├── ReplayTest.php
│   ├── BulkReplayTest.php
│   ├── DlqRequeueTest.php
│   ├── DashboardTest.php
│   ├── ErrorPageTest.php
│   └── PruneTest.php
└── Unit/
    ├── StripeProviderTest.php
    ├── GithubProviderTest.php
    ├── ShopifyProviderTest.php
    ├── GenericProviderTest.php
    ├── ProviderResolverTest.php
    ├── DeliverySignerTest.php
    ├── BackoffTest.php
    └── HeaderFilterTest.php
```

## Tech stack with rationale

- **Laravel 12.x (PHP 8.2+)** - Routing, validation, Eloquent, queued jobs with retry/backoff
  built in, scheduler for pruning, first-class testing (`Http::fake`, `Queue::fake`). Exact
  versions are pinned at install time and `composer.lock` is committed. Originally built on 11.x;
  moved to 12.x because the security fixes for the framework advisories this app was exposed to
  ship only on the 12.x line. The 11 → 12 upgrade required no application code changes.
- **Database queue driver** - The queue is the heart of the product, and the `database` driver
  keeps the whole deployment a single PHP + database box. Trade-off: lower throughput and
  DB-polling overhead versus Redis; acceptable because a self-hosted relay handles hundreds of
  events per minute, not thousands per second, and losing the Redis dependency makes self-hosting
  materially easier. Jobs and failed jobs live in `jobs`/`failed_jobs`, so queue state shares the
  database backup story.
- **SQLite (dev) / MySQL 8.x (prod)** - SQLite gives zero-setup local dev and in-memory tests;
  MySQL is the deployed target for concurrent worker + web writes. Trade-off: two engines mean
  avoiding driver-specific SQL (no raw `DATE()`/`strftime()`), which the codebase enforces by
  doing date bucketing and JSON handling in PHP.
- **Blade + one static CSS file** - Server-rendered pages, plain form POSTs, no Node toolchain,
  no build step. Boring is a feature for an ops dashboard; see `docs/design.md`.
- **Laravel HTTP client (bundled Guzzle)** - Outbound delivery POSTs with timeouts and
  `Http::fake` testability; no new dependency.
- **Pest on PHPUnit** - Concise feature/unit tests, same engine as `artisan test`.
- **Laravel Pint** - Zero-config PSR-12 formatting.

No other runtime dependencies. Signature verification is `hash_hmac` + `hash_equals` from the
standard library; no provider SDKs.

## Data model

Tables named here are the contract; implementations must not rename them.

### users
Operator accounts (created via `app:create-user`; no registration).
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| name | string | |
| email | string, unique | |
| password | string (hashed) | |
| timestamps | | |

### sources
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| name | string | display name, e.g. "Stripe production" |
| provider | string enum | `stripe` \| `github` \| `shopify` \| `generic` |
| ingest_key | string(64), unique | random 32-char URL-safe token; forms the ingest URL |
| signing_secret | text | encrypted cast; the provider's webhook signing secret |
| active | boolean, default true | inactive sources reject ingest with 404 |
| timestamps + deleted_at | | soft delete keeps history browsable |

Relationships: `hasMany(WebhookEvent)`, `belongsToMany(Destination)`.

### destinations
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| name | string | |
| url | string(2048) | validated http/https |
| signing_secret | text | encrypted cast; generated on create; signs forwarded deliveries; rotatable |
| active | boolean, default true | inactive destinations get no new deliveries |
| timestamps + deleted_at | | soft delete keeps attempt history intact |

Relationships: `belongsToMany(Source)`, `hasMany(Delivery)`.

Each destination has its own generated signing secret. Every forwarded
delivery carries `X-Relay-Timestamp` and `X-Relay-Signature`
(`sha256=<hex hmac_sha256(secret, "{timestamp}.{body}")>`) so consumers can verify origin and
integrity. See `docs/api-contracts.md` for the header contract and the README for the verification
recipe.

### source_destination
| Field | Type | Notes |
|---|---|---|
| source_id | bigint FK → sources.id | composite unique with destination_id |
| destination_id | bigint FK → destinations.id | |

### webhook_events
| Field | Type | Notes |
|---|---|---|
| id | ulid PK | sortable, safe to expose; sent as `X-Relay-Event-Id` |
| source_id | bigint FK → sources.id | indexed |
| provider_event_id | string, nullable | Stripe `id` / `X-GitHub-Delivery` / `X-Shopify-Webhook-Id` / `X-Event-Id`; capped to the column width |
| dedupe_key | string(191) | provider event id, hashed to `sha256:<hex>` when longer than the column; else `sha256:<hex of body>` |
| event_type | string, nullable | Stripe `type` / `X-GitHub-Event` / `X-Shopify-Topic`; null for generic |
| headers | json | request headers minus denylist (authorization, cookie, proxy headers) |
| payload | longText (LONGBLOB on MySQL) | raw request body, byte for byte, whatever its encoding; capped by `INGEST_MAX_BODY_KB` |
| content_type | string, nullable | echoed on forwarded requests |
| received_at | datetime | |
| created_at | datetime | no updated_at; events are immutable |

Indexes: unique `(source_id, dedupe_key)` - the idempotency guarantee; `(source_id, received_at)`
and `event_type` for dashboard filters.

### deliveries
| Field | Type | Notes |
|---|---|---|
| id | ulid PK | sent as `X-Relay-Delivery-Id` |
| webhook_event_id | ulid FK → webhook_events.id | indexed, cascade on delete |
| destination_id | bigint FK → destinations.id | indexed |
| status | string enum | `pending` \| `delivering` \| `delivered` \| `failed` \| `dead` |
| attempt_count | unsigned int, default 0 | lifetime total, survives requeue |
| max_attempts | unsigned int | snapshot of config at dispatch time |
| next_attempt_at | datetime, nullable | set when `failed`; shown in dashboard |
| last_attempted_at | datetime, nullable | |
| timestamps | | |

Indexes: `status` (DLQ view), `(destination_id, status)`.
No unique key on `(webhook_event_id, destination_id)`: replays intentionally create additional
deliveries for the same pair.

### delivery_attempts
| Field | Type | Notes |
|---|---|---|
| id | ulid PK | |
| delivery_id | ulid FK → deliveries.id | indexed, cascade on delete |
| attempt_number | unsigned int | monotonic per delivery (lifetime, across requeues) |
| response_status | smallint, nullable | null when the request never completed |
| response_headers | json, nullable | |
| response_body_excerpt | text, nullable | first 2048 bytes, UTF-8-safe truncation, invalid bytes replaced |
| error | string, nullable | connection/timeout error message when status is null |
| duration_ms | unsigned int | wall time of the attempt |
| created_at | datetime | immutable rows; no updated_at |

Framework tables: `sessions`, `cache`, `jobs`, `job_batches`, `failed_jobs` (database drivers for
session, cache, and queue).

## Where state lives

- **Database (single source of truth)** - sources, destinations, routing, events, deliveries,
  attempts, queued jobs, sessions, cache. One backup covers everything.
- **Session** - operator auth state, database-backed. The ingest route is stateless.
- **Queue state** - `jobs` table rows plus each job's retry bookkeeping; delivery status columns
  are the authoritative view, written by the job at every transition.
- **Secrets/config** - `.env` only, except two secret classes stored in the database and encrypted
  at rest with `APP_KEY` via Eloquent's `encrypted` cast: each source's inbound provider signing
  secret, and each destination's outbound delivery signing secret.
- **Nothing client-side** beyond the session cookie; no JS state, no local storage.

## Retention pruning

`WebhookEvent` uses the `Prunable` trait: prunable when `received_at` is older than
`RETENTION_DAYS` and no delivery of the event is `pending`, `delivering`, or `failed`.
`model:prune` runs daily via the scheduler; deliveries and attempts go with their event via FK
cascade. Trade-off: pruning loses old audit history - acceptable for a self-hosted tool where the
retention window is operator-configured; set `RETENTION_DAYS` higher if compliance needs it.

## External dependencies and required env vars

External runtime services: none. hook-relay receives HTTP and sends HTTP to operator-configured
destinations; it never calls provider APIs. Production needs MySQL, a queue worker process
(`php artisan queue:work`), and a cron entry for `php artisan schedule:run`.

Required environment variables (see `.env.example`):

| Variable | Purpose |
|---|---|
| `APP_KEY` | Encryption key; also encrypts stored signing secrets. Must be generated. |
| `APP_URL` | Base host; ingest URLs shown in the dashboard are built from it. |
| `APP_DEBUG` | Must be false outside local. |
| `DB_CONNECTION` / `DB_*` | `sqlite` for dev, `mysql` + credentials for prod. |
| `SESSION_DRIVER` | `database`. |
| `QUEUE_CONNECTION` | `database`. |
| `CACHE_STORE` | `database` (also backs rate-limit counters). |
| `INGEST_MAX_BODY_KB` | Max accepted payload size in KB (default 512); larger bodies get 413. |
| `DELIVERY_TIMEOUT_SECONDS` | Per-attempt outbound HTTP timeout (default 10). |
| `DELIVERY_MAX_ATTEMPTS` | Attempt cap before `dead` (default 8). |
| `RETENTION_DAYS` | Event retention window for pruning (default 30). |
| `DELIVERY_ALLOW_PRIVATE_NETWORKS` | Allow private, loopback and link-local destinations (default false; local development only). |
| `DELIVERY_USE_ENVIRONMENT_PROXY` | Let deliveries use `HTTP_PROXY` / `HTTPS_PROXY` / `ALL_PROXY` from the worker environment (default false; the proxy then has to block private addresses itself). |
| `GENERIC_REQUIRE_SIGNED_TIMESTAMP` | Generic sources must send `X-Timestamp` and sign `"{timestamp}.{body}"` (default false). |
| `GENERIC_TIMESTAMP_TOLERANCE_SECONDS` | Accepted clock skew for that timestamp (default 300). |

The hook-relay values are read once in `config/hook_relay.php`; code reads config, never `env()`
directly.
