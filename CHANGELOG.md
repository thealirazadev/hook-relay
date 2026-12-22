# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project aims to follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html)
once tagged releases begin.

## [Unreleased]

Initial development of hook-relay, a self-hosted inbound webhook gateway. No versioned
release has been tagged yet; everything below is currently on `main`.

### Added

- Verified ingest endpoint with per-provider HMAC signature verification for Stripe,
  GitHub, Shopify, and a generic HMAC source, including Stripe timestamp tolerance and
  constant-time comparison.
- Idempotent event storage: duplicate deliveries of the same event are de-duplicated and
  return success without creating a second event row.
- At-least-once outbound delivery via a queued job with exponential backoff and jitter,
  dead-lettering after the attempt cap, and stable idempotency headers across retries.
- Per-attempt audit trail capturing response status, headers, body excerpt (capped at
  2048 bytes), duration, and connection errors.
- Sources and destinations CRUD with encrypted signing secrets, soft deletes, and
  per-source routing.
- Outbound delivery signing: each destination has its own generated signing secret, and
  every forwarded delivery carries `X-Relay-Timestamp` and an `X-Relay-Signature`
  (HMAC-SHA256 over `"{timestamp}.{body}"`) so consumers can verify origin and integrity;
  the secret is viewable and rotatable from the dashboard.
- Server-rendered dashboard: status overview, events and deliveries browse with
  combinable filters, event and delivery detail, and a dead-letter queue with single and
  bulk requeue.
- Single and bulk event replay (capped at 100) that reuses the original event id.
- Retention pruning of terminal events, and a per-key ingest rate limit.
- Operator authentication with a console command to create users, throttled login, and no
  public registration.
- Opt-in replay protection for generic sources: with `GENERIC_REQUIRE_SIGNED_TIMESTAMP=true`
  a generic sender signs `"{X-Timestamp}.{body}"`, and requests outside
  `GENERIC_TIMESTAMP_TOLERANCE_SECONDS` (300 by default) are refused with 401. Off by
  default, so senders that sign the body alone keep working.

### Fixed

- A source name containing a control character (a line break posted to the form) made every
  delivery from that source throw before sending, with no attempt recorded. Delivery now replaces
  control characters in `X-Relay-Source` with a space, and the source forms refuse them.
- The dashboard, event and delivery screens show the name of a deleted (soft-deleted) source or
  destination again instead of a dash, as the DLQ page already did.
- CI now runs the suite on MySQL 8, the production database, as well as SQLite.
- A delivery attempt that threw (a database error while recording it, say) was retried at once,
  so a short outage used up all attempts within seconds. Such retries now follow the same
  exponential backoff as a failed response.
- The queue `retry_after` defaults now stay above `DELIVERY_TIMEOUT_SECONDS` plus 15 s, so raising
  the delivery timeout past 75 s no longer hands a running attempt to a second worker.
- On MySQL, a webhook whose body or headers were not valid UTF-8 failed to store and the ingest
  answered 500, so the provider retried an event that could never be saved. Header-derived
  values are now scrubbed, and a new migration stores the payload as `LONGBLOB`, byte for byte.

### Security

- Deliveries no longer use a proxy from the worker environment (`HTTP_PROXY`,
  `HTTPS_PROXY`, `ALL_PROXY`). The proxy resolved the destination itself, which bypassed the
  private-address check and the pin to the vetted addresses. A deployment that must deliver
  through an egress proxy sets `DELIVERY_USE_ENVIRONMENT_PROXY=true`, and that proxy then has
  to refuse private addresses on its own.
