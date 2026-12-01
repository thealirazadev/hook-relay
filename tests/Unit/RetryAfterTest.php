<?php

use App\Support\RetryAfter;

beforeEach(function () {
    $this->parser = new RetryAfter;
    $this->now = new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC'));
});

it('parses a delta-seconds value', function () {
    expect($this->parser->seconds('120', $this->now))->toBe(120);
    expect($this->parser->seconds('0', $this->now))->toBe(0);
    expect($this->parser->seconds('  45 ', $this->now))->toBe(45);
});

it('parses an IMF-fixdate relative to now', function () {
    expect($this->parser->seconds('Thu, 01 Jan 2026 00:02:00 GMT', $this->now))->toBe(120);
});

it('returns zero for a date in the past', function () {
    expect($this->parser->seconds('Wed, 31 Dec 2025 23:00:00 GMT', $this->now))->toBe(0);
});

it('treats missing, empty and malformed values as absent', function (?string $header) {
    expect($this->parser->seconds($header, $this->now))->toBeNull();
})->with([
    'null' => [null],
    'empty' => [''],
    'whitespace' => ['   '],
    'negative' => ['-5'],
    'fraction' => ['1.5'],
    'word' => ['soon'],
    'rolled-over date' => ['Thu, 32 Jan 2026 00:02:00 GMT'],
    'non-GMT zone' => ['Thu, 01 Jan 2026 00:02:00 PST'],
]);

it('clamps an absurdly large delta instead of overflowing', function () {
    expect($this->parser->seconds(str_repeat('9', 40), $this->now))->toBe(999_999_999);
});
