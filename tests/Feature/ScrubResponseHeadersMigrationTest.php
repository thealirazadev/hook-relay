<?php

use App\Models\Delivery;
use App\Models\DeliveryAttempt;

it('removes stored credential headers from existing attempts and leaves the rest', function () {
    $delivery = Delivery::factory()->create();

    $leaky = DeliveryAttempt::factory()->for($delivery)->create([
        'response_headers' => ['set-cookie' => 'session=abc', 'Proxy-Authenticate' => 'Basic', 'x-trace' => '1'],
    ]);
    $clean = DeliveryAttempt::factory()->for($delivery)->create([
        'response_headers' => ['content-type' => 'text/plain'],
    ]);
    $empty = DeliveryAttempt::factory()->for($delivery)->create([
        'response_headers' => null,
    ]);

    $migration = require database_path('migrations/2026_12_01_000100_scrub_denylisted_response_headers.php');
    $migration->up();

    expect($leaky->fresh()->response_headers)->toBe(['x-trace' => '1']);
    expect($clean->fresh()->response_headers)->toBe(['content-type' => 'text/plain']);
    expect($empty->fresh()->response_headers)->toBeNull();
});
