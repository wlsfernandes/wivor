<?php

namespace App\Services;

use App\Models\CartAddition;
use App\Models\Event;
use App\Models\EventPageView;
use App\Models\FaceSearchAttempt;

/** Records funnel occurrences (page view, face search, cart add) for a consenting visitor; a no-op without one. */
class FunnelTrackingService
{
    public function recordPageView(Event $event, ?string $visitorId): void
    {
        if ($visitorId === null) {
            return;
        }

        EventPageView::create(['event_id' => $event->id, 'visitor_id' => $visitorId]);
    }

    public function recordFaceSearch(Event $event, ?string $visitorId, string $outcome): void
    {
        if ($visitorId === null) {
            return;
        }

        FaceSearchAttempt::create(['event_id' => $event->id, 'visitor_id' => $visitorId, 'outcome' => $outcome]);
    }

    public function recordCartAddition(Event $event, ?string $visitorId): void
    {
        if ($visitorId === null) {
            return;
        }

        CartAddition::create(['event_id' => $event->id, 'visitor_id' => $visitorId]);
    }
}
