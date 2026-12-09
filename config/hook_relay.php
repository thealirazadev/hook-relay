<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Ingest
    |--------------------------------------------------------------------------
    |
    | Maximum accepted webhook payload size, in kilobytes. Requests with a body
    | larger than this are rejected with a 413 and nothing is persisted.
    |
    */

    'max_body_kb' => (int) env('INGEST_MAX_BODY_KB', 512),

    /*
    |--------------------------------------------------------------------------
    | Generic provider: signed timestamps
    |--------------------------------------------------------------------------
    |
    | The generic provider signs only the body, and dedupes on X-Event-Id, which
    | is not signed, so a captured request can be replayed under a new id. When
    | this is on, every generic source must also send `X-Timestamp` (Unix
    | seconds) and sign "{timestamp}.{body}" instead of the body alone; requests
    | whose timestamp is more than the tolerance away from now are refused with
    | 401. Off by default, because senders that sign only the body would then
    | be refused. It applies to every generic source at once.
    |
    */

    'generic_require_signed_timestamp' => (bool) env('GENERIC_REQUIRE_SIGNED_TIMESTAMP', false),

    'generic_timestamp_tolerance_seconds' => (int) env('GENERIC_TIMESTAMP_TOLERANCE_SECONDS', 300),

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    |
    | Per-attempt outbound HTTP timeout in seconds, and the number of attempts a
    | delivery gets before it is parked as dead. The attempt cap is snapshotted
    | onto each delivery at dispatch time so config changes never strand jobs.
    |
    */

    'delivery_timeout_seconds' => (int) env('DELIVERY_TIMEOUT_SECONDS', 10),

    'delivery_max_attempts' => (int) env('DELIVERY_MAX_ATTEMPTS', 8),

    /*
    |--------------------------------------------------------------------------
    | Private network destinations
    |--------------------------------------------------------------------------
    |
    | Deliveries to private, loopback, link-local (including cloud metadata
    | endpoints) and other non-public addresses are blocked, checked against the
    | addresses the destination host resolves to at delivery time. Set this to
    | true only for local development against a receiver on your own machine or
    | network.
    |
    */

    'allow_private_networks' => (bool) env('DELIVERY_ALLOW_PRIVATE_NETWORKS', false),

    /*
    |--------------------------------------------------------------------------
    | Proxies from the worker environment
    |--------------------------------------------------------------------------
    |
    | Deliveries ignore HTTP_PROXY, HTTPS_PROXY, ALL_PROXY and NO_PROXY in the
    | worker's environment. A proxy resolves and connects to the destination
    | itself, so the address check above would only judge what the worker
    | resolved, not where the proxy actually connects: a host that resolves
    | publicly for the worker but privately for the proxy would get through.
    | Set this to true only when every delivery must leave through an egress
    | proxy, and that proxy refuses private, loopback and link-local addresses
    | on its own; the private-address protection then depends on it.
    |
    */

    'use_environment_proxy' => (bool) env('DELIVERY_USE_ENVIRONMENT_PROXY', false),

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | Days to keep events (and their deliveries and attempts) before pruning.
    | Events with a non-terminal delivery are never pruned regardless of age.
    |
    */

    'retention_days' => (int) env('RETENTION_DAYS', 30),

];
