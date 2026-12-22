<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\WebhookEvent;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        // One grouped query instead of a COUNT per status; statuses with no
        // deliveries are filled in as zero so the view always gets every key.
        $grouped = Delivery::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $counts = collect(Delivery::STATUSES)
            ->mapWithKeys(fn (string $status) => [$status => (int) ($grouped[$status] ?? 0)]);

        $recentEvents = WebhookEvent::with(['source' => fn ($query) => $query->withTrashed()])
            ->latest('received_at')
            ->limit(10)
            ->get();

        return view('dashboard', [
            'counts' => $counts,
            'deadCount' => $counts[Delivery::STATUS_DEAD],
            'recentEvents' => $recentEvents,
        ]);
    }
}
