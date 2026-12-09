<?php

use App\Support\Providers\GenericProvider;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->provider = new GenericProvider;
    $this->secret = 'generic_secret';
    $this->body = '{"hello":"world"}';
});

it('accepts a valid signature', function () {
    $request = makeRequest($this->body, ['X-Signature' => genericSignature($this->body, $this->secret)]);

    expect($this->provider->verify($request, $this->secret))->toBeTrue();
});

it('rejects a tampered body', function () {
    $signature = genericSignature($this->body, $this->secret);
    $request = makeRequest('{"hello":"there"}', ['X-Signature' => $signature]);

    expect($this->provider->verify($request, $this->secret))->toBeFalse();
});

it('rejects a wrong secret', function () {
    $request = makeRequest($this->body, ['X-Signature' => genericSignature($this->body, 'other')]);

    expect($this->provider->verify($request, $this->secret))->toBeFalse();
});

it('rejects a missing or malformed header', function () {
    expect($this->provider->verify(makeRequest($this->body), $this->secret))->toBeFalse();
    expect($this->provider->verify(makeRequest($this->body, ['X-Signature' => 'plain']), $this->secret))->toBeFalse();
});

it('extracts the optional event id header and has no event type', function () {
    $request = makeRequest($this->body, ['X-Event-Id' => 'gen-1']);

    expect($this->provider->eventId($request))->toBe('gen-1');
    expect($this->provider->eventType($request))->toBeNull();
});

it('returns a null event id when the optional header is absent', function () {
    expect((new GenericProvider)->eventId(makeRequest($this->body)))->toBeNull();
});

function timestampedGenericSignature(string $body, string $secret, int $timestamp): string
{
    return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
}

function signedTimestampRequest(string $body, string $secret, int $signedAt, ?int $sentAt = null): Request
{
    return makeRequest($body, [
        'X-Timestamp' => (string) ($sentAt ?? $signedAt),
        'X-Signature' => timestampedGenericSignature($body, $secret, $signedAt),
    ]);
}

it('accepts a signed timestamp inside the tolerance window when required', function (int $offset) {
    $provider = new GenericProvider(requireSignedTimestamp: true, toleranceSeconds: 300);

    expect($provider->verify(signedTimestampRequest($this->body, $this->secret, time() + $offset), $this->secret))->toBeTrue();
})->with([
    'now' => 0,
    'four minutes old' => -240,
    'slightly ahead' => 60,
]);

it('rejects a signed timestamp outside the tolerance window', function (int $offset) {
    $provider = new GenericProvider(requireSignedTimestamp: true, toleranceSeconds: 300);

    expect($provider->verify(signedTimestampRequest($this->body, $this->secret, time() + $offset), $this->secret))->toBeFalse();
})->with([
    'a captured request replayed later' => -301,
    'far in the future' => 301,
]);

it('honours a custom tolerance window', function () {
    $provider = new GenericProvider(requireSignedTimestamp: true, toleranceSeconds: 30);

    expect($provider->verify(signedTimestampRequest($this->body, $this->secret, time() - 25), $this->secret))->toBeTrue();
    expect($provider->verify(signedTimestampRequest($this->body, $this->secret, time() - 35), $this->secret))->toBeFalse();
});

it('rejects a timestamp changed after signing', function () {
    $provider = new GenericProvider(requireSignedTimestamp: true, toleranceSeconds: 300);
    $old = time() - 3600;

    // A replayed old request with its timestamp header bumped to now keeps the old signature.
    expect($provider->verify(signedTimestampRequest($this->body, $this->secret, $old, time()), $this->secret))->toBeFalse();
});

it('rejects a body-only signature, a missing timestamp, or a malformed one when required', function () {
    $provider = new GenericProvider(requireSignedTimestamp: true, toleranceSeconds: 300);
    $now = time();

    $bodyOnly = makeRequest($this->body, ['X-Timestamp' => (string) $now, 'X-Signature' => genericSignature($this->body, $this->secret)]);
    $missing = makeRequest($this->body, ['X-Signature' => timestampedGenericSignature($this->body, $this->secret, $now)]);
    $malformed = makeRequest($this->body, ['X-Timestamp' => $now.'.5', 'X-Signature' => timestampedGenericSignature($this->body, $this->secret, $now)]);
    $negative = makeRequest($this->body, ['X-Timestamp' => '-'.$now, 'X-Signature' => timestampedGenericSignature($this->body, $this->secret, -$now)]);

    expect($provider->verify($bodyOnly, $this->secret))->toBeFalse()
        ->and($provider->verify($missing, $this->secret))->toBeFalse()
        ->and($provider->verify($malformed, $this->secret))->toBeFalse()
        ->and($provider->verify($negative, $this->secret))->toBeFalse();
});

it('rejects a tampered body under a signed timestamp', function () {
    $provider = new GenericProvider(requireSignedTimestamp: true, toleranceSeconds: 300);
    $now = time();
    $request = makeRequest('{"hello":"there"}', [
        'X-Timestamp' => (string) $now,
        'X-Signature' => timestampedGenericSignature($this->body, $this->secret, $now),
    ]);

    expect($provider->verify($request, $this->secret))->toBeFalse();
});

it('ignores a timestamp header and keeps body-only signatures when not required', function () {
    $request = makeRequest($this->body, [
        'X-Timestamp' => (string) (time() - 86400),
        'X-Signature' => genericSignature($this->body, $this->secret),
    ]);

    expect((new GenericProvider)->verify($request, $this->secret))->toBeTrue();
});
