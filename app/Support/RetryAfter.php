<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Parses an HTTP `Retry-After` response header (RFC 9110 section 10.2.3).
 *
 * The header is either a non-negative integer number of seconds or an
 * IMF-fixdate (`Wed, 21 Oct 2015 07:28:00 GMT`). Anything else is treated as
 * absent rather than guessed at, so a malformed header never stalls a retry.
 */
class RetryAfter
{
    /** IMF-fixdate, the only date form senders are required to generate. */
    private const HTTP_DATE = 'D, d M Y H:i:s \\G\\M\\T';

    /**
     * Seconds to wait before retrying, or null when the header is missing or
     * unparseable. A date in the past yields 0.
     */
    public function seconds(?string $header, DateTimeInterface $now): ?int
    {
        if ($header === null) {
            return null;
        }

        $header = trim($header);

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            // Clamp absurd values before the int cast can overflow.
            return strlen($header) > 9 ? 999_999_999 : (int) $header;
        }

        $date = DateTimeImmutable::createFromFormat('!'.self::HTTP_DATE, $header, new DateTimeZone('UTC'));

        // Round-trip check rejects dates PHP would silently roll over (e.g. "32 Jan").
        if ($date === false || $date->format(self::HTTP_DATE) !== $header) {
            return null;
        }

        return max(0, $date->getTimestamp() - $now->getTimestamp());
    }
}
