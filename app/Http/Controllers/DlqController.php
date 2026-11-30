<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class DlqController extends Controller
{
    public function index(): View
    {
        $deliveries = Delivery::where('status', Delivery::STATUS_DEAD)
            ->with(['destination' => fn ($query) => $query->withTrashed(), 'event.source'])
            ->latest('updated_at')
            ->paginate(25);

        return view('dlq.index', ['deliveries' => $deliveries]);
    }

    public function requeue(Delivery $delivery): RedirectResponse
    {
        if ($delivery->status !== Delivery::STATUS_DEAD) {
            return redirect('/dlq')->with('error', 'Only dead deliveries can be requeued.');
        }

        // A deleted destination takes no new deliveries; reviving a dead one
        // would post the payload to a URL the operator has already removed.
        if (! $delivery->destination()->exists()) {
            return redirect('/dlq')->with('error', 'This delivery\'s destination has been deleted, so it cannot be requeued.');
        }

        $delivery->requeue();

        return redirect('/dlq')->with('status', 'Requeued 1 delivery.');
    }

    public function requeueAll(): RedirectResponse
    {
        $count = 0;

        Delivery::where('status', Delivery::STATUS_DEAD)
            ->whereHas('destination')
            ->chunkById(100, function ($deliveries) use (&$count) {
                foreach ($deliveries as $delivery) {
                    $delivery->requeue();
                    $count++;
                }
            });

        $skipped = Delivery::where('status', Delivery::STATUS_DEAD)
            ->whereDoesntHave('destination')
            ->count();

        $message = "Requeued {$count} deliveries.";

        if ($skipped > 0) {
            $message .= " Skipped {$skipped} whose destination has been deleted.";
        }

        return redirect('/dlq')->with('status', $message);
    }
}
