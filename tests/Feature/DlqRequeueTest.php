<?php

use App\Jobs\DeliverEvent;
use App\Models\Delivery;
use App\Models\DeliveryAttempt;
use App\Models\Destination;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    Queue::fake();
});

it('lists only dead deliveries', function () {
    $dead = Delivery::factory()->dead()->create();
    $delivered = Delivery::factory()->delivered()->create();
    $pending = Delivery::factory()->create();

    $this->get('/dlq')
        ->assertOk()
        ->assertSee('/deliveries/'.$dead->id)
        ->assertDontSee('/deliveries/'.$delivered->id)
        ->assertDontSee('/deliveries/'.$pending->id);
});

it('shows an empty state when there are no dead deliveries', function () {
    $this->get('/dlq')->assertOk()->assertSee('No dead deliveries');
});

it('requeues a dead delivery to pending with a fresh job and preserved history', function () {
    $delivery = Delivery::factory()->dead()->create(['attempt_count' => 3]);
    DeliveryAttempt::factory()->count(3)->create(['delivery_id' => $delivery->id]);

    $this->post('/dlq/'.$delivery->id.'/requeue')
        ->assertRedirect('/dlq')
        ->assertSessionHas('status', 'Requeued 1 delivery.');

    $delivery->refresh();
    expect($delivery->status)->toBe(Delivery::STATUS_PENDING);
    expect($delivery->next_attempt_at)->toBeNull();
    expect($delivery->attempt_count)->toBe(3);
    expect($delivery->attempts()->count())->toBe(3);

    Queue::assertPushed(DeliverEvent::class, 1);
});

it('refuses to requeue a delivery that is not dead', function () {
    $delivery = Delivery::factory()->delivered()->create();

    $this->post('/dlq/'.$delivery->id.'/requeue')
        ->assertRedirect('/dlq')
        ->assertSessionHas('error');

    expect($delivery->fresh()->status)->toBe(Delivery::STATUS_DELIVERED);
    Queue::assertNothingPushed();
});

it('requeues every dead delivery in bulk', function () {
    Delivery::factory()->dead()->count(5)->create();
    Delivery::factory()->delivered()->create();

    $this->post('/dlq/requeue-all')
        ->assertRedirect('/dlq')
        ->assertSessionHas('status', 'Requeued 5 deliveries.');

    expect(Delivery::where('status', Delivery::STATUS_DEAD)->count())->toBe(0);
    expect(Delivery::where('status', Delivery::STATUS_PENDING)->count())->toBe(5);
    Queue::assertPushed(DeliverEvent::class, 5);
});

it('requeues every dead delivery across the chunk boundary', function () {
    $event = WebhookEvent::factory()->create();
    $destination = Destination::factory()->create();
    Delivery::factory()->dead()->count(150)->create([
        'webhook_event_id' => $event->id,
        'destination_id' => $destination->id,
    ]);

    $this->post('/dlq/requeue-all')
        ->assertRedirect('/dlq')
        ->assertSessionHas('status', 'Requeued 150 deliveries.');

    expect(Delivery::where('status', Delivery::STATUS_DEAD)->count())->toBe(0);
    expect(Delivery::where('status', Delivery::STATUS_PENDING)->count())->toBe(150);
    Queue::assertPushed(DeliverEvent::class, 150);
});

it('dispatches only one job when the same dead delivery is requeued twice', function () {
    $delivery = Delivery::factory()->dead()->create();
    $staleCopy = Delivery::find($delivery->id);

    expect($delivery->requeue())->toBeTrue();
    // A second request that loaded the row while it was still dead loses the race.
    expect($staleCopy->requeue())->toBeFalse();

    Queue::assertPushed(DeliverEvent::class, 1);
    expect($delivery->fresh()->status)->toBe(Delivery::STATUS_PENDING);
});

it('rejects a double-submitted requeue form without a second job', function () {
    $delivery = Delivery::factory()->dead()->create();

    $this->post('/dlq/'.$delivery->id.'/requeue')->assertSessionHas('status', 'Requeued 1 delivery.');
    $this->post('/dlq/'.$delivery->id.'/requeue')->assertSessionHas('error');

    Queue::assertPushed(DeliverEvent::class, 1);
});
