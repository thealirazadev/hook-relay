<?php

use App\Models\Delivery;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

it('shows delivery status counts', function () {
    Delivery::factory()->count(2)->create(['status' => Delivery::STATUS_PENDING]);
    Delivery::factory()->delivered()->count(3)->create();
    Delivery::factory()->dead()->create();

    $this->get('/')
        ->assertOk()
        ->assertSee('Dashboard')
        ->assertSee('dead-letter queue');
});

it('renders a friendly empty state on a fresh install', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('No events yet');
});

it('lists recent events', function () {
    $event = WebhookEvent::factory()->create(['event_type' => 'charge.succeeded']);

    $this->get('/')
        ->assertOk()
        ->assertSee('charge.succeeded')
        ->assertSee(substr($event->id, 0, 12));
});

it('counts every delivery status in a single query, zero-filling empty ones', function () {
    Delivery::factory()->count(2)->create(['status' => Delivery::STATUS_PENDING]);
    Delivery::factory()->delivered()->count(3)->create();
    Delivery::factory()->dead()->create();

    $deliveryQueries = 0;
    DB::listen(function ($query) use (&$deliveryQueries) {
        // Identifier quotes differ by driver (" on SQLite, ` on MySQL).
        if (str_contains(str_replace(['"', '`'], '', $query->sql), 'from deliveries ')) {
            $deliveryQueries++;
        }
    });

    $this->get('/')
        ->assertOk()
        ->assertViewHas('counts', fn ($counts) => $counts->all() === [
            Delivery::STATUS_PENDING => 2,
            Delivery::STATUS_DELIVERING => 0,
            Delivery::STATUS_DELIVERED => 3,
            Delivery::STATUS_FAILED => 0,
            Delivery::STATUS_DEAD => 1,
        ])
        ->assertViewHas('deadCount', 1);

    expect($deliveryQueries)->toBe(1);
});
