<?php

namespace Tests\Unit;

use App\Models\CartAddition;
use App\Models\Event;
use App\Models\EventPageView;
use App\Models\FaceSearchAttempt;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventFunnelModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_page_view_can_be_created_without_updated_at(): void
    {
        $event = $this->event();

        $view = EventPageView::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1']);

        $this->assertNotNull($view->created_at);
        $this->assertArrayNotHasKey('updated_at', $view->getAttributes());
        $this->assertDatabaseCount('event_page_views', 1);
    }

    public function test_face_search_attempt_stores_the_outcome(): void
    {
        $event = $this->event();

        FaceSearchAttempt::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1', 'outcome' => 'matches']);

        $this->assertDatabaseHas('face_search_attempts', [
            'event_id' => $event->id,
            'visitor_id' => 'visitor-1',
            'outcome' => 'matches',
        ]);
    }

    public function test_cart_addition_can_be_created(): void
    {
        $event = $this->event();

        CartAddition::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1']);

        $this->assertDatabaseCount('cart_additions', 1);
    }

    public function test_deleting_an_event_cascades_to_its_funnel_rows(): void
    {
        $event = $this->event();
        EventPageView::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1']);
        FaceSearchAttempt::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1', 'outcome' => 'no_face']);
        CartAddition::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1']);

        $event->forceDelete();

        $this->assertDatabaseCount('event_page_views', 0);
        $this->assertDatabaseCount('face_search_attempts', 0);
        $this->assertDatabaseCount('cart_additions', 0);
    }

    public function test_order_accepts_a_mass_assigned_visitor_id(): void
    {
        $event = $this->event();

        $order = Order::create([
            'event_id' => $event->id,
            'currency' => 'usd',
            'photo_count' => 1,
            'unit_price_cents' => 1000,
            'subtotal_cents' => 1000,
            'commission_percentage' => 20,
            'total_cents' => 1000,
            'payment_status' => Order::PAYMENT_PENDING,
            'fulfillment_status' => Order::FULFILLMENT_PENDING,
            'visitor_id' => 'visitor-1',
        ]);

        $this->assertSame('visitor-1', $order->fresh()->visitor_id);
    }

    private function event(): Event
    {
        return Event::create([
            'title' => 'Funnel Models Event '.uniqid(),
            'slug' => 'funnel-models-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
        ]);
    }
}
