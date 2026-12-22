<?php

use App\Jobs\DeliverEvent;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Source;
use App\Models\WebhookEvent;
use App\Support\DeliverySigner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function claimDelivery(array $deliveryOverrides = [], array $eventOverrides = []): Delivery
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

function runClaimJob(Delivery $delivery, int $attempts = 1): DeliverEvent
{
    $job = new DeliverEvent($delivery);
    $job->withFakeQueueInteractions();
    $job->job->attempts = $attempts;
    $job->handle();

    return $job;
}

it('skips sending while another job holds the delivery mid-request', function () {
    Http::fake();
    $delivery = claimDelivery([
        'status' => Delivery::STATUS_DELIVERING,
        'attempt_count' => 1,
        'last_attempted_at' => now()->subSeconds(5),
    ]);

    $job = runClaimJob($delivery);

    Http::assertNothingSent();
    $delivery->refresh();
    expect($delivery->status)->toBe(Delivery::STATUS_DELIVERING);
    expect($delivery->attempt_count)->toBe(1);
    expect($delivery->attempts()->count())->toBe(0);
    $job->assertNotReleased();
});

it('reclaims a delivery whose previous worker died mid-request', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    $delivery = claimDelivery([
        'status' => Delivery::STATUS_DELIVERING,
        'attempt_count' => 1,
        'last_attempted_at' => now()->subSeconds(DeliverEvent::staleClaimSeconds() + 1),
    ]);

    runClaimJob($delivery, attempts: 2);

    $delivery->refresh();
    expect($delivery->status)->toBe(Delivery::STATUS_DELIVERED);
    expect($delivery->attempt_count)->toBe(2);
    expect($delivery->attempts()->first()->attempt_number)->toBe(2);
});

it('lets only one of two concurrent jobs claim the same delivery', function () {
    $delivery = claimDelivery();
    $first = Delivery::find($delivery->id);
    $second = Delivery::find($delivery->id);

    expect($first->claimForAttempt(DeliverEvent::staleClaimSeconds()))->toBeTrue();
    expect($second->claimForAttempt(DeliverEvent::staleClaimSeconds()))->toBeFalse();
    expect($delivery->fresh()->attempt_count)->toBe(1);
});

it('derives the job timeout from the delivery timeout', function () {
    config(['hook_relay.delivery_timeout_seconds' => 90]);

    $job = new DeliverEvent(claimDelivery());

    expect($job->timeout)->toBe(105);
    expect(DeliverEvent::staleClaimSeconds())->toBe(105);
});

it('gives up its claim when an attempt throws, so the retried job can send', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    $delivery = claimDelivery();

    $signer = Mockery::mock(DeliverySigner::class);
    $signer->shouldReceive('sign')->once()->andThrow(new RuntimeException('signing failed'));
    $signer->shouldReceive('sign')->andReturn('sha256=test');
    app()->instance(DeliverySigner::class, $signer);

    expect(fn () => runClaimJob($delivery))->toThrow(RuntimeException::class, 'signing failed');

    $delivery->refresh();
    expect($delivery->status)->toBe(Delivery::STATUS_FAILED);
    expect($delivery->attempt_count)->toBe(1);
    Http::assertNothingSent();

    // The queue hands the job out again after its backoff; it must not be skipped as in flight.
    runClaimJob($delivery, attempts: 2);

    Http::assertSentCount(1);
    $delivery->refresh();
    expect($delivery->status)->toBe(Delivery::STATUS_DELIVERED);
    expect($delivery->attempt_count)->toBe(2);
});

it('backs off before retrying an attempt that threw', function () {
    Carbon::setTestNow('2026-12-22 12:00:00');
    config(['queue.default' => 'database']);
    $delivery = claimDelivery();

    $signer = Mockery::mock(DeliverySigner::class);
    $signer->shouldReceive('sign')->andThrow(new RuntimeException('database went away'));
    app()->instance(DeliverySigner::class, $signer);

    DeliverEvent::dispatch($delivery);
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);

    // The worker released the job with the first backoff step rather than at
    // once, and the delivery says when it will be tried again.
    $job = DB::table('jobs')->sole();
    expect($job->attempts)->toBe(1);
    expect($job->available_at)->toBe(now()->addSeconds(30)->getTimestamp());

    $delivery->refresh();
    expect($delivery->status)->toBe(Delivery::STATUS_FAILED);
    expect($delivery->next_attempt_at->getTimestamp())->toBe(now()->addSeconds(30)->getTimestamp());

    Carbon::setTestNow();
});

it('uses the response backoff schedule for errored attempts', function () {
    $job = new DeliverEvent(claimDelivery(['max_attempts' => 8]));

    expect($job->backoff())->toBe([30, 60, 120, 240, 480, 960, 1920]);
});

it('keeps every queue from handing a running attempt to a second worker', function (string $connection) {
    expect(config("queue.connections.{$connection}.retry_after"))
        ->toBeGreaterThan(DeliverEvent::staleClaimSeconds());
})->with(['database', 'redis', 'beanstalkd']);

it('raises the default retry_after along with a long delivery timeout', function () {
    $saved = [$_SERVER['DELIVERY_TIMEOUT_SECONDS'] ?? null, $_ENV['DELIVERY_TIMEOUT_SECONDS'] ?? null];
    $_SERVER['DELIVERY_TIMEOUT_SECONDS'] = $_ENV['DELIVERY_TIMEOUT_SECONDS'] = '120';

    try {
        // Evaluate the config file as it would be read on boot with that setting.
        $queue = require config_path('queue.php');
    } finally {
        $restore = function (array &$bag, ?string $value): void {
            if ($value === null) {
                unset($bag['DELIVERY_TIMEOUT_SECONDS']);
            } else {
                $bag['DELIVERY_TIMEOUT_SECONDS'] = $value;
            }
        };
        $restore($_SERVER, $saved[0]);
        $restore($_ENV, $saved[1]);
    }

    // 120 s per request plus 15 s of headroom is the job's own timeout.
    foreach (['database', 'redis', 'beanstalkd'] as $connection) {
        expect($queue['connections'][$connection]['retry_after'])->toBe(150);
    }
});
