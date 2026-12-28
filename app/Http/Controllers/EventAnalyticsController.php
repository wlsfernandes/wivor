<?php

namespace App\Http\Controllers;

use App\Models\CartAddition;
use App\Models\Event;
use App\Models\EventPageView;
use App\Models\FaceSearchAttempt;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Shows, per event, the funnel from "accessed" through "purchased" for its viewer's events. */
class EventAnalyticsController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Event::class);

        $user = $request->user();
        $isAdmin = $user->hasRole('admin');
        $query = $isAdmin ? Event::query() : $user->photographer->events();

        $events = $query->latest('date_of_event')->paginate(20)->withQueryString();
        $eventIds = $events->getCollection()->pluck('id');

        $accessed = $this->distinctVisitorCounts(EventPageView::query(), $eventIds);
        $searched = $this->distinctVisitorCounts(FaceSearchAttempt::query(), $eventIds);
        $matched = $this->distinctVisitorCounts(FaceSearchAttempt::query()->where('outcome', 'matches'), $eventIds);
        $addedToCart = $this->distinctVisitorCounts(CartAddition::query(), $eventIds);
        $purchased = $this->distinctVisitorCounts(
            Order::query()->where('payment_status', Order::PAYMENT_PAID)->whereNotNull('visitor_id'),
            $eventIds,
        );

        $rows = $events->getCollection()->map(function (Event $event) use ($accessed, $searched, $matched, $addedToCart, $purchased) {
            $accessedCount = $accessed->get($event->id, 0);
            $searchedCount = $searched->get($event->id, 0);
            $matchedCount = $matched->get($event->id, 0);
            $cartCount = $addedToCart->get($event->id, 0);
            $purchasedCount = $purchased->get($event->id, 0);

            $purchasedPercentOfAccessed = $this->percent($purchasedCount, $accessedCount);
            $purchasedPercentOfCart = $this->percent($purchasedCount, $cartCount);
            $purchasedPercentLabel = collect([
                $purchasedPercentOfAccessed !== null ? "{$purchasedPercentOfAccessed}% of accessed" : null,
                $purchasedPercentOfCart !== null ? "{$purchasedPercentOfCart}% of cart" : null,
            ])->filter()->implode(', ');

            return [
                'event' => $event,
                'accessed' => $accessedCount,
                'used_face_search' => $searchedCount,
                'used_face_search_percent' => $this->percent($searchedCount, $accessedCount),
                'found_matches' => $matchedCount,
                'found_matches_percent' => $this->percent($matchedCount, $searchedCount),
                'added_to_cart' => $cartCount,
                'added_to_cart_percent' => $this->percent($cartCount, $accessedCount),
                'purchased' => $purchasedCount,
                'purchased_percent_label' => $purchasedPercentLabel ?: null,
            ];
        });

        return view('events.analytics', [
            'rows' => $rows,
            'events' => $events,
            'layout' => $isAdmin ? 'layouts.master' : 'portal.layouts.app-sidebar',
        ]);
    }

    /** @return Collection<int, int> distinct visitor count keyed by event_id */
    private function distinctVisitorCounts(Builder $query, Collection $eventIds): Collection
    {
        return $query
            ->whereIn('event_id', $eventIds)
            ->selectRaw('event_id, COUNT(DISTINCT visitor_id) as visitor_count')
            ->groupBy('event_id')
            ->pluck('visitor_count', 'event_id');
    }

    private function percent(int $numerator, int $denominator): ?int
    {
        return $denominator > 0 ? (int) round($numerator * 100 / $denominator) : null;
    }
}
