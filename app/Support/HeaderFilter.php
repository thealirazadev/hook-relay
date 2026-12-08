<?php

namespace App\Support;

class HeaderFilter
{
    /** Headers never persisted with an event; matched case-insensitively. */
    private const DENYLIST = [
        'authorization',
        'cookie',
        'set-cookie',
        'proxy-authorization',
        'proxy-authenticate',
    ];

    /**
     * Reduce a request's header bag to a stored map, dropping denylisted headers.
     *
     * Header bytes are not required to be UTF-8 (a legacy server may send
     * Latin-1), but the map is stored as JSON, which cannot encode them. Invalid
     * sequences are replaced so one odd header cannot make the whole row fail
     * to save.
     *
     * @param  array<string, array<int, string|null>|string>  $headers
     * @return array<string, string>
     */
    public function filter(array $headers): array
    {
        $filtered = [];

        foreach ($headers as $name => $values) {
            $lower = mb_scrub(strtolower((string) $name), 'UTF-8');

            if (in_array($lower, self::DENYLIST, true)) {
                continue;
            }

            $value = is_array($values)
                ? implode(', ', array_map(fn ($v) => (string) $v, $values))
                : (string) $values;

            $filtered[$lower] = mb_scrub($value, 'UTF-8');
        }

        return $filtered;
    }
}
