<?php

use App\Models\Delivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Insert an attempt row directly, bypassing the model's header filter, to
 * reproduce what earlier versions stored.
 *
 * @param  array<string, string>|null  $headers
 */
function legacyAttempt(Delivery $delivery, ?array $headers): string
{
    $id = (string) Str::ulid();

    DB::table('delivery_attempts')->insert([
        'id' => $id,
        'delivery_id' => $delivery->id,
        'attempt_number' => 1,
        'response_status' => 200,
        'response_headers' => $headers === null ? null : json_encode($headers),
        'duration_ms' => 1,
        'created_at' => now(),
    ]);

    return $id;
}

function storedHeaders(string $id): ?array
{
    $raw = DB::table('delivery_attempts')->where('id', $id)->value('response_headers');

    return $raw === null ? null : json_decode($raw, true);
}

it('removes stored credential headers from existing attempts and leaves the rest', function () {
    $delivery = Delivery::factory()->create();

    $leaky = legacyAttempt($delivery, ['set-cookie' => 'session=abc', 'Proxy-Authenticate' => 'Basic', 'x-trace' => '1']);
    $clean = legacyAttempt($delivery, ['content-type' => 'text/plain']);
    $empty = legacyAttempt($delivery, null);

    $migration = require database_path('migrations/2026_12_01_000100_scrub_denylisted_response_headers.php');
    $migration->up();

    expect(storedHeaders($leaky))->toBe(['x-trace' => '1']);
    expect(storedHeaders($clean))->toBe(['content-type' => 'text/plain']);
    expect(storedHeaders($empty))->toBeNull();
});
