<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class DlqController extends Controller
{
    public function index(): View
    {
        $deliveries = Delivery::where('status', Delivery::STATUS_DEAD)
            ->with([
                'destination' => fn ($query) => $query->withTrashed(),
                'event.source' => fn ($query) => $query->withTrashed(),
            ])
            ->latest('updated_at')
            ->paginate(25);

        return view('dlq.index', ['deliveries' => $deliveries]);
    }

    public function requeue(Delivery $delivery): RedirectResponse
    {
        // A deleted destination takes no new deliveries; reviving a dead one
        // would post the payload to a URL the operator has already removed.
        if (! $delivery->destination()->exists()) {
            return redirect('/dlq')->with('error', 'This delivery\'s destination has been deleted, so it cannot be requeued.');
        }

        // An inactive destination gets no new deliveries either (fan-out and
        // replay skip it), so a requeue waits until it is reactivated.
        if (! $delivery->destination()->where('active', true)->exists()) {
            return redirect('/dlq')->with('error', 'This delivery\'s destination is inactive, so it cannot be requeued. Reactivate the destination first.');
        }

        if (! $delivery->requeue()) {
            return redirect('/dlq')->with('error', 'Only dead deliveries can be requeued.');
        }

        return redirect('/dlq')->with('status', 'Requeued 1 delivery.');
    }

    public function requeueAll(): RedirectResponse
    {
        $count = 0;

        Delivery::where('status', Delivery::STATUS_DEAD)
            ->whereHas('destination', fn (Builder $query) => $query->where('active', true))
            ->chunkById(100, function ($deliveries) use (&$count) {
                foreach ($deliveries as $delivery) {
                    if ($delivery->requeue()) {
                        $count++;
                    }
                }
            });

        $skipped = Delivery::where('status', Delivery::STATUS_DEAD)
            ->whereDoesntHave('destination')
            ->count();

        $skippedInactive = Delivery::where('status', Delivery::STATUS_DEAD)
            ->whereHas('destination', fn (Builder $query) => $query->where('active', false))
            ->count();

        $message = "Requeued {$count} deliveries.";

        if ($skipped > 0) {
            $message .= " Skipped {$skipped} whose destination has been deleted.";
        }

        if ($skippedInactive > 0) {
            $message .= " Skipped {$skippedInactive} whose destination is inactive.";
        }

        return redirect('/dlq')->with('status', $message);
    }
}
