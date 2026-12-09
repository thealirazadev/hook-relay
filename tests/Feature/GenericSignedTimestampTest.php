<?php

use App\Models\Source;
use App\Models\WebhookEvent;

/*
 * The generic provider dedupes on X-Event-Id, which the sender does not sign, so a captured
 * request can be replayed under a new id. With GENERIC_REQUIRE_SIGNED_TIMESTAMP on, the
 * sender signs "{X-Timestamp}.{body}" and requests outside the tolerance window are refused.
 */

beforeEach(function () {
    config(['hook_relay.generic_require_signed_timestamp' => true, 'hook_relay.generic_timestamp_tolerance_seconds' => 300]);
    $this->source = Source::factory()->provider('generic')->create(['signing_secret' => 'gen']);
    $this->body = '{"order":42}';
});

function signedGenericHeaders(string $body, int $timestamp, string $eventId): array
{
    return [
        'X-Timestamp' => (string) $timestamp,
        'X-Signature' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, 'gen'),
        'X-Event-Id' => $eventId,
    ];
}

it('accepts a freshly signed generic webhook', function () {
    postIngest($this->source->ingest_key, $this->body, signedGenericHeaders($this->body, time(), 'gen-1'))
        ->assertOk()->assertJson(['data' => ['duplicate' => false]]);

    expect(WebhookEvent::sole()->provider_event_id)->toBe('gen-1');
});

it('refuses a captured request replayed under a new event id once the window has passed', function () {
    $captured = signedGenericHeaders($this->body, time() - 600, 'gen-1');

    postIngest($this->source->ingest_key, $this->body, ['X-Event-Id' => 'gen-2'] + $captured)
        ->assertStatus(401);

    expect(WebhookEvent::count())->toBe(0);
});

it('refuses a body-only signature while signed timestamps are required', function () {
    postIngest($this->source->ingest_key, $this->body, [
        'X-Signature' => genericSignature($this->body, 'gen'),
        'X-Event-Id' => 'gen-1',
    ])->assertStatus(401);

    expect(WebhookEvent::count())->toBe(0);
});

it('keeps accepting body-only signatures while the setting is off', function () {
    config(['hook_relay.generic_require_signed_timestamp' => false]);

    postIngest($this->source->ingest_key, $this->body, [
        'X-Signature' => genericSignature($this->body, 'gen'),
        'X-Event-Id' => 'gen-1',
    ])->assertOk();
});

it('leaves other providers alone', function () {
    $github = Source::factory()->provider('github')->create(['signing_secret' => 'gh']);

    postIngest($github->ingest_key, $this->body, [
        'X-Hub-Signature-256' => githubSignature($this->body, 'gh'),
        'X-GitHub-Delivery' => 'del-1',
    ])->assertOk();
});
