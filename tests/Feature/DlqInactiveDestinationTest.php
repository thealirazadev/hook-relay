<?php

use App\Jobs\DeliverEvent;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    Queue::fake();
    Http::fake();
});

it('refuses to requeue a dead delivery whose destination is inactive', function () {
    $destination = Destination::factory()->inactive()->create();
    $delivery = Delivery::factory()->dead()->create(['destination_id' => $destination->id]);

    $this->post('/dlq/'.$delivery->id.'/requeue')
        ->assertRedirect('/dlq')
        ->assertSessionHas('error', "This delivery's destination is inactive, so it cannot be requeued. Reactivate the destination first.");

    expect($delivery->fresh()->status)->toBe(Delivery::STATUS_DEAD);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('requeues the delivery once its destination is reactivated', function () {
    $destination = Destination::factory()->inactive()->create();
    $delivery = Delivery::factory()->dead()->create(['destination_id' => $destination->id]);

    $destination->update(['active' => true]);

    $this->post('/dlq/'.$delivery->id.'/requeue')
        ->assertRedirect('/dlq')
        ->assertSessionHas('status', 'Requeued 1 delivery.');

    expect($delivery->fresh()->status)->toBe(Delivery::STATUS_PENDING);
    Queue::assertPushed(DeliverEvent::class, 1);
});

it('skips inactive and deleted destinations when requeueing all and counts each', function () {
    $live = Destination::factory()->create();
    $paused = Destination::factory()->inactive()->create();
    $gone = Destination::factory()->create();
    Delivery::factory()->dead()->count(2)->create(['destination_id' => $live->id]);
    $held = Delivery::factory()->dead()->count(3)->create(['destination_id' => $paused->id]);
    Delivery::factory()->dead()->create(['destination_id' => $gone->id]);
    $gone->delete();

    $this->post('/dlq/requeue-all')
        ->assertRedirect('/dlq')
        ->assertSessionHas('status', 'Requeued 2 deliveries. Skipped 1 whose destination has been deleted. Skipped 3 whose destination is inactive.');

    $held->each(fn (Delivery $delivery) => expect($delivery->fresh()->status)->toBe(Delivery::STATUS_DEAD));
    Queue::assertPushed(DeliverEvent::class, 2);
});

it('marks dead deliveries to an inactive destination in the list and offers no requeue', function () {
    $destination = Destination::factory()->inactive()->create(['name' => 'Paused Endpoint']);
    $delivery = Delivery::factory()->dead()->create(['destination_id' => $destination->id]);
    $live = Delivery::factory()->dead()->create();

    $this->get('/dlq')
        ->assertOk()
        ->assertSee('Paused Endpoint')
        ->assertSee('(inactive)')
        ->assertSee('Destination inactive')
        ->assertDontSee('/dlq/'.$delivery->id.'/requeue')
        ->assertSee('/dlq/'.$live->id.'/requeue');
});
