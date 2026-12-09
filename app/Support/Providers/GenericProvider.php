<?php

namespace App\Support\Providers;

use Illuminate\Http\Request;

/**
 * `X-Signature: sha256=<hex hmac_sha256(secret, body)>`, with an optional `X-Event-Id`.
 *
 * The event id is not signed, so a captured request can be replayed under a new id and
 * pass deduplication. With $requireSignedTimestamp (GENERIC_REQUIRE_SIGNED_TIMESTAMP) the
 * sender must also send `X-Timestamp` in Unix seconds and sign "{timestamp}.{body}", and
 * a timestamp more than $toleranceSeconds from now is refused, which bounds a replay to
 * that window.
 */
class GenericProvider implements Provider
{
    public function __construct(
        private readonly bool $requireSignedTimestamp = false,
        private readonly int $toleranceSeconds = 300,
    ) {}

    public function verify(Request $request, string $secret): bool
    {
        $header = $request->header('X-Signature');

        if (! is_string($header) || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        $signed = $request->getContent();

        if ($this->requireSignedTimestamp) {
            $timestamp = $request->header('X-Timestamp');

            // Digits only: no sign, fraction or exponent, so the value checked against
            // the window is exactly the text that was signed.
            if (! is_string($timestamp) || ! ctype_digit($timestamp) || strlen($timestamp) > 12) {
                return false;
            }

            if (abs(time() - (int) $timestamp) > $this->toleranceSeconds) {
                return false;
            }

            $signed = $timestamp.'.'.$signed;
        }

        $expected = 'sha256='.hash_hmac('sha256', $signed, $secret);

        return hash_equals($expected, $header);
    }

    public function eventId(Request $request): ?string
    {
        return $request->header('X-Event-Id') ?: null;
    }

    public function eventType(Request $request): ?string
    {
        return null;
    }
}
