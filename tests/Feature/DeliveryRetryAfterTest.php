<?php

use App\Jobs\DeliverEvent;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Source;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Http;

function retryAfterDelivery(array $deliveryOverrides = [], array $eventOverrides = []): Delivery
{
    $source = Source::factory()->create(['name' => 'Acme']);
    $event = WebhookEvent::factory()->for($source)->create(array_merge([
        'payload' => '{"hello":"world"}',
        'content_type' => 'application/json',
    ], $eventOverrides));
    $destination = Destination::factory()->create(['url' => 'https://dest.test/hook']);

    return Delivery::factory()->for($event, 'event')->create(array_merge([
        'destination_id' => $destination->id,
        'status' => Delivery::STATUS_PENDING,
        'max_attempts' => 8,
    ], $deliveryOverrides));
}

function runRetryAfterJob(Delivery $delivery, int $attempts = 1): DeliverEvent
{
    $job = new DeliverEvent($delivery);
    $job->withFakeQueueInteractions();
    $job->job->attempts = $attempts;
    $job->handle();

    return $job;
}

it('waits at least as long as a 429 Retry-After asks before the next attempt', function () {
    $this->travelTo('2026-03-01 12:00:00');
    Http::fake(['*' => Http::response('slow down', 429, ['Retry-After' => '900'])]);
    $delivery = retryAfterDelivery(['max_attempts' => 8]);

    $job = runRetryAfterJob($delivery, attempts: 1);

    $delivery->refresh();
    expect($delivery->status)->toBe(Delivery::STATUS_FAILED);
    expect($delivery->next_attempt_at->toDateTimeString())->toBe('2026-03-01 12:15:00');
    $job->assertReleased(delay: 900);
});

it('honours an HTTP-date Retry-After on a 503', function () {
    $this->travelTo('2026-03-01 12:00:00');
    Http::fake(['*' => Http::response('maintenance', 503, ['Retry-After' => 'Sun, 01 Mar 2026 12:10:00 GMT'])]);
    $delivery = retryAfterDelivery(['max_attempts' => 8]);

    $job = runRetryAfterJob($delivery, attempts: 1);

    $job->assertReleased(delay: 600);
});

it('caps a destination Retry-After at the one-hour backoff ceiling', function () {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => '86400'])]);
    $delivery = retryAfterDelivery(['max_attempts' => 8]);

    $job = runRetryAfterJob($delivery, attempts: 1);

    $job->assertReleased(delay: 3600);
});

it('ignores Retry-After on statuses that do not define it', function () {
    Http::fake(['*' => Http::response('boom', 500, ['Retry-After' => '900'])]);
    $delivery = retryAfterDelivery(['max_attempts' => 8]);

    $job = runRetryAfterJob($delivery, attempts: 1);

    $delivery->refresh();
    // First-attempt backoff is 30s with +/-20% jitter, nowhere near 900s.
    expect($delivery->next_attempt_at->lessThanOrEqualTo(now()->addSeconds(36)))->toBeTrue();
    $job->assertReleased();
});

it('still parks a delivery as dead on the last attempt even with Retry-After', function () {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => '60'])]);
    $delivery = retryAfterDelivery(['max_attempts' => 2]);

    $job = runRetryAfterJob($delivery, attempts: 2);

    expect($delivery->fresh()->status)->toBe(Delivery::STATUS_DEAD);
    $job->assertNotReleased();
});
