<?php

use App\Jobs\DeliverEvent;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Http;

/*
 * A proxy taken from the worker's environment (HTTP_PROXY, HTTPS_PROXY, ALL_PROXY) would
 * resolve and connect to the destination itself, so the address pin set after vetting
 * would never apply and the private-address check could be bypassed. Deliveries tell
 * curl to use no proxy at all unless DELIVERY_USE_ENVIRONMENT_PROXY opts in.
 */

function proxyDelivery(string $url): Delivery
{
    return Delivery::factory()->for(WebhookEvent::factory(), 'event')->create([
        'destination_id' => Destination::factory()->create(['url' => $url])->id,
        'status' => Delivery::STATUS_PENDING,
        'max_attempts' => 8,
    ]);
}

/** @return array<int, mixed> the curl options of the one attempt sent */
function curlOptionsOfAttempt(Delivery $delivery): array
{
    $sent = null;

    Http::fake(function ($request, array $options) use (&$sent) {
        $sent = $options['curl'] ?? [];

        return Http::response('ok', 200);
    });

    $job = new DeliverEvent($delivery);
    $job->withFakeQueueInteractions();
    $job->job->attempts = 1;
    $job->handle();

    expect($sent)->toBeArray();

    return $sent;
}

it('ignores environment proxies and keeps the vetted address pin by default', function () {
    $this->hosts->answer('dest.test', ['93.184.215.14']);

    $curl = curlOptionsOfAttempt(proxyDelivery('https://dest.test/hook'));

    expect($curl[CURLOPT_PROXY])->toBe('')
        ->and($curl[CURLOPT_NOPROXY])->toBe('*')
        ->and($curl[CURLOPT_RESOLVE])->toBe(['dest.test:443:93.184.215.14']);
});

it('ignores environment proxies for an IP literal destination', function () {
    $curl = curlOptionsOfAttempt(proxyDelivery('https://93.184.215.14/hook'));

    expect($curl[CURLOPT_PROXY])->toBe('')
        ->and($curl[CURLOPT_NOPROXY])->toBe('*');
});

it('ignores environment proxies when private networks are allowed', function () {
    config(['hook_relay.allow_private_networks' => true]);

    $curl = curlOptionsOfAttempt(proxyDelivery('http://127.0.0.1:9000/hook'));

    expect($curl[CURLOPT_PROXY])->toBe('')
        ->and($curl[CURLOPT_NOPROXY])->toBe('*');
});

it('leaves proxy settings to the environment when explicitly opted in', function () {
    config(['hook_relay.use_environment_proxy' => true]);
    $this->hosts->answer('dest.test', ['93.184.215.14']);

    $curl = curlOptionsOfAttempt(proxyDelivery('https://dest.test/hook'));

    expect($curl)->not->toHaveKey(CURLOPT_PROXY)
        ->and($curl)->not->toHaveKey(CURLOPT_NOPROXY)
        ->and($curl[CURLOPT_RESOLVE])->toBe(['dest.test:443:93.184.215.14']);
});

it('still refuses a private destination when environment proxies are opted in', function () {
    config(['hook_relay.use_environment_proxy' => true]);
    Http::fake();
    $this->hosts->answer('rebind.example.com', ['10.0.0.5']);
    $delivery = proxyDelivery('https://rebind.example.com/hook');

    $job = new DeliverEvent($delivery);
    $job->withFakeQueueInteractions();
    $job->job->attempts = 1;
    $job->handle();

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe(Delivery::STATUS_DEAD);
});
