<?php

use App\Jobs\DeliverEvent;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Http;

function excerptDelivery(string $url = 'https://dest.test/hook'): Delivery
{
    return Delivery::factory()->for(WebhookEvent::factory(), 'event')->create([
        'destination_id' => Destination::factory()->create(['url' => $url])->id,
        'status' => Delivery::STATUS_PENDING,
        'max_attempts' => 8,
    ]);
}

function sendExcerptAttempt(Delivery $delivery): void
{
    $job = new DeliverEvent($delivery);
    $job->withFakeQueueInteractions();
    $job->job->attempts = 1;
    $job->handle();
}

it('keeps only the excerpt of a large response body as it streams in', function () {
    $written = [];

    Http::fake(function ($request, array $options) use (&$written) {
        // Stand in for curl: hand the body to the write callback in chunks.
        $write = $options['curl'][CURLOPT_WRITEFUNCTION] ?? null;
        expect($write)->toBeCallable();

        foreach (['{"a":"'.str_repeat('x', 3000), str_repeat('y', 1024 * 1024), '"}'] as $chunk) {
            $written[] = $write(null, $chunk) === strlen($chunk);
        }

        return Http::response('', 200);
    });
    $delivery = excerptDelivery();

    sendExcerptAttempt($delivery);

    // Every chunk is acknowledged in full, so the transfer is never aborted.
    expect($written)->toBe([true, true, true]);
    expect($delivery->attempts()->sole()->response_body_excerpt)->toBe('{"a":"'.str_repeat('x', 2042));
});

it('cuts a streamed excerpt on a character boundary', function () {
    Http::fake(function ($request, array $options) {
        $write = $options['curl'][CURLOPT_WRITEFUNCTION];
        // 2047 ASCII bytes, then a three-byte character straddling the 2048-byte cut.
        $write(null, str_repeat('a', 2047).'€');
        $write(null, str_repeat('b', 100));

        return Http::response('', 200);
    });
    $delivery = excerptDelivery();

    sendExcerptAttempt($delivery);

    expect($delivery->attempts()->sole()->response_body_excerpt)->toBe(str_repeat('a', 2047));
});

it('keeps the vetted address pin alongside the write callback', function () {
    $this->hosts->answer('dest.test', ['93.184.215.14']);

    Http::fake(function ($request, array $options) {
        expect($options['curl'][CURLOPT_RESOLVE])->toBe(['dest.test:443:93.184.215.14']);
        expect($options['curl'])->toHaveKey(CURLOPT_WRITEFUNCTION);

        return Http::response('ok', 200);
    });

    sendExcerptAttempt(excerptDelivery());
});
