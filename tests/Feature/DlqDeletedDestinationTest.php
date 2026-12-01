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

it('refuses to requeue a dead delivery whose destination was deleted', function () {
    $delivery = Delivery::factory()->dead()->create();
    $delivery->destination->delete();

    $this->post('/dlq/'.$delivery->id.'/requeue')
        ->assertRedirect('/dlq')
        ->assertSessionHas('error', "This delivery's destination has been deleted, so it cannot be requeued.");

    expect($delivery->fresh()->status)->toBe(Delivery::STATUS_DEAD);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('skips dead deliveries whose destination was deleted when requeueing all', function () {
    $live = Destination::factory()->create();
    $gone = Destination::factory()->create();
    Delivery::factory()->dead()->count(2)->create(['destination_id' => $live->id]);
    $orphans = Delivery::factory()->dead()->count(3)->create(['destination_id' => $gone->id]);
    $gone->delete();

    $this->post('/dlq/requeue-all')
        ->assertRedirect('/dlq')
        ->assertSessionHas('status', 'Requeued 2 deliveries. Skipped 3 whose destination has been deleted.');

    expect(Delivery::where('destination_id', $live->id)->where('status', Delivery::STATUS_PENDING)->count())->toBe(2);
    $orphans->each(fn (Delivery $delivery) => expect($delivery->fresh()->status)->toBe(Delivery::STATUS_DEAD));
    Queue::assertPushed(DeliverEvent::class, 2);
});

it('keeps the plain message when requeue all skips nothing', function () {
    Delivery::factory()->dead()->count(2)->create();

    $this->post('/dlq/requeue-all')->assertSessionHas('status', 'Requeued 2 deliveries.');
});

it('marks dead deliveries to a deleted destination in the list and offers no requeue', function () {
    $destination = Destination::factory()->create(['name' => 'Retired Endpoint']);
    $delivery = Delivery::factory()->dead()->create(['destination_id' => $destination->id]);
    $live = Delivery::factory()->dead()->create();
    $destination->delete();

    $this->get('/dlq')
        ->assertOk()
        ->assertSee('Retired Endpoint')
        ->assertSee('(deleted)')
        ->assertSee('Destination deleted')
        ->assertDontSee('/dlq/'.$delivery->id.'/requeue')
        ->assertSee('/dlq/'.$live->id.'/requeue');
});
