<?php

namespace Tests\Unit;

use App\Models\CartAddition;
use App\Models\Event;
use App\Models\EventPageView;
use App\Models\FaceSearchAttempt;
use App\Services\FunnelTrackingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FunnelTrackingServiceTest extends TestCase
{
    use RefreshDatabase;

    private FunnelTrackingService $funnel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->funnel = new FunnelTrackingService();
    }

    public function test_records_a_page_view_when_a_visitor_id_is_given(): void
    {
        $event = $this->event();

        $this->funnel->recordPageView($event, 'visitor-1');

        $this->assertDatabaseHas('event_page_views', ['event_id' => $event->id, 'visitor_id' => 'visitor-1']);
    }

    public function test_does_not_record_a_page_view_without_a_visitor_id(): void
    {
        $event = $this->event();

        $this->funnel->recordPageView($event, null);

        $this->assertSame(0, EventPageView::count());
    }

    public function test_records_a_face_search_with_its_outcome(): void
    {
        $event = $this->event();

        $this->funnel->recordFaceSearch($event, 'visitor-1', 'matches');

        $this->assertDatabaseHas('face_search_attempts', [
            'event_id' => $event->id,
            'visitor_id' => 'visitor-1',
            'outcome' => 'matches',
        ]);
    }

    public function test_does_not_record_a_face_search_without_a_visitor_id(): void
    {
        $event = $this->event();

        $this->funnel->recordFaceSearch($event, null, 'no_face');

        $this->assertSame(0, FaceSearchAttempt::count());
    }

    public function test_records_a_cart_addition_when_a_visitor_id_is_given(): void
    {
        $event = $this->event();

        $this->funnel->recordCartAddition($event, 'visitor-1');

        $this->assertDatabaseHas('cart_additions', ['event_id' => $event->id, 'visitor_id' => 'visitor-1']);
    }

    public function test_does_not_record_a_cart_addition_without_a_visitor_id(): void
    {
        $event = $this->event();

        $this->funnel->recordCartAddition($event, null);

        $this->assertSame(0, CartAddition::count());
    }

    private function event(): Event
    {
        return Event::create([
            'title' => 'Funnel Tracking Event '.uniqid(),
            'slug' => 'funnel-tracking-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
        ]);
    }
}
