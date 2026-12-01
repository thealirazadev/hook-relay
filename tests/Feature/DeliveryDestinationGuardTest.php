<?php

use App\Jobs\DeliverEvent;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Http;

function guardedDelivery(string $url): Delivery
{
    $destination = Destination::factory()->create(['url' => $url]);

    return Delivery::factory()->for(WebhookEvent::factory(), 'event')->create([
        'destination_id' => $destination->id,
        'status' => Delivery::STATUS_PENDING,
        'max_attempts' => 8,
    ]);
}

function attemptOnce(Delivery $delivery): void
{
    $job = new DeliverEvent($delivery);
    $job->withFakeQueueInteractions();
    $job->job->attempts = 1;
    $job->handle();
}

it('records a blocked attempt and sends nothing when the host resolves to a private address', function () {
    Http::fake();
    $this->hosts->answer('rebind.example.com', ['169.254.169.254']);
    $delivery = guardedDelivery('https://rebind.example.com/hook');

    attemptOnce($delivery);

    Http::assertNothingSent();
    $delivery->refresh();
    expect($delivery->status)->toBe(Delivery::STATUS_FAILED);

    $attempt = $delivery->attempts()->sole();
    expect($attempt->response_status)->toBeNull();
    expect($attempt->error)->toContain('169.254.169.254')->toContain('blocked');
});

it('blocks a stored private ip literal destination at delivery time', function () {
    Http::fake();
    $delivery = guardedDelivery('http://127.0.0.1:6379/');

    attemptOnce($delivery);

    Http::assertNothingSent();
    expect($delivery->attempts()->sole()->error)->toContain('127.0.0.1');
});

it('re-checks the resolved address on every attempt', function () {
    Http::fake(['*' => Http::response('nope', 500)]);
    $this->hosts->answer('flip.example.com', ['93.184.215.14']);
    $delivery = guardedDelivery('https://flip.example.com/hook');

    attemptOnce($delivery);
    Http::assertSentCount(1);

    // DNS now points the same name at the internal network.
    $this->hosts->answer('flip.example.com', ['10.0.0.7']);
    attemptOnce($delivery->fresh());

    Http::assertSentCount(1);
    expect($delivery->attempts()->where('attempt_number', 1)->value('error'))->toBeNull();
    expect($delivery->attempts()->where('attempt_number', 2)->value('error'))->toContain('10.0.0.7');
});

it('delivers to a private destination when private networks are allowed', function () {
    config(['hook_relay.allow_private_networks' => true]);
    Http::fake(['*' => Http::response('ok', 200)]);
    $delivery = guardedDelivery('http://127.0.0.1:9000/hook');

    attemptOnce($delivery);

    Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:9000/hook');
    expect($delivery->fresh()->status)->toBe(Delivery::STATUS_DELIVERED);
});

it('rejects a private destination url when saving the form', function (string $url) {
    $this->actingAs(User::factory()->create());

    $this->from('/destinations/create')->post('/destinations', ['name' => 'Internal', 'url' => $url])
        ->assertRedirect('/destinations/create')
        ->assertSessionHasErrors('url');

    expect(Destination::count())->toBe(0);
})->with([
    'http://127.0.0.1:8080/hook',
    'http://169.254.169.254/latest/meta-data/',
    'http://[::1]/hook',
]);

it('rejects updating a destination to a host that resolves privately', function () {
    $this->actingAs(User::factory()->create());
    $this->hosts->answer('db.internal.example.com', ['192.168.10.4']);
    $destination = Destination::factory()->create(['url' => 'https://hooks.example.com/in']);

    $this->from('/destinations/'.$destination->id.'/edit')
        ->put('/destinations/'.$destination->id, ['name' => 'Moved', 'url' => 'https://db.internal.example.com/hook'])
        ->assertSessionHasErrors('url');

    expect($destination->fresh()->url)->toBe('https://hooks.example.com/in');
});

it('accepts a destination url whose host does not resolve yet', function () {
    $this->actingAs(User::factory()->create());
    $this->hosts->answer('not-live-yet.example.com', []);

    $this->post('/destinations', ['name' => 'Soon', 'url' => 'https://not-live-yet.example.com/hook'])
        ->assertSessionHasNoErrors();

    expect(Destination::where('name', 'Soon')->exists())->toBeTrue();
});

it('accepts a private destination url when private networks are allowed', function () {
    config(['hook_relay.allow_private_networks' => true]);
    $this->actingAs(User::factory()->create());

    $this->post('/destinations', ['name' => 'Local', 'url' => 'http://127.0.0.1:8080/hook'])
        ->assertSessionHasNoErrors();

    expect(Destination::where('name', 'Local')->exists())->toBeTrue();
});
