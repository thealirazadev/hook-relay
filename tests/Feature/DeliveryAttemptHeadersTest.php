<?php

use App\Jobs\DeliverEvent;
use App\Models\Delivery;
use App\Models\DeliveryAttempt;
use App\Models\User;
use Illuminate\Support\Facades\Http;

it('does not store credential-bearing headers from a destination response', function () {
    Http::fake(['*' => Http::response('ok', 200, [
        'Set-Cookie' => ['session=secret-session-token; HttpOnly', 'csrf=abc'],
        'Proxy-Authenticate' => 'Basic realm="internal"',
        'X-Trace' => 'abc',
    ])]);
    $delivery = Delivery::factory()->create(['max_attempts' => 8]);

    $job = new DeliverEvent($delivery);
    $job->withFakeQueueInteractions();
    $job->handle();

    $attempt = $delivery->attempts()->sole();
    expect($attempt->response_headers)->not->toHaveKey('set-cookie');
    expect($attempt->response_headers)->not->toHaveKey('proxy-authenticate');
    expect($attempt->response_headers)->toHaveKey('x-trace', 'abc');

    $this->actingAs(User::factory()->create())
        ->get('/deliveries/'.$delivery->id)
        ->assertOk()
        ->assertDontSee('secret-session-token');
});

it('filters denylisted headers whenever an attempt is saved', function () {
    $attempt = DeliveryAttempt::factory()->create([
        'response_headers' => ['Set-Cookie' => 'a=b', 'Authorization' => 'Bearer x', 'X-Request-Id' => 'r1'],
    ]);

    expect($attempt->fresh()->response_headers)->toBe(['x-request-id' => 'r1']);
});

it('keeps a null header map as null', function () {
    $attempt = DeliveryAttempt::factory()->connectionError()->create(['response_headers' => null]);

    expect($attempt->fresh()->response_headers)->toBeNull();
});
