<?php

namespace Tests\Feature;

use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventFunnelPageViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_viewing_a_published_event_records_a_page_view_when_consenting(): void
    {
        $event = $this->publishedEvent();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->get(route('events.show', $event))
            ->assertOk();

        $this->assertDatabaseHas('event_page_views', ['event_id' => $event->id]);
    }

    public function test_viewing_a_published_event_records_nothing_without_consent(): void
    {
        $event = $this->publishedEvent();

        $this->get(route('events.show', $event))->assertOk();

        $this->assertDatabaseCount('event_page_views', 0);
    }

    public function test_viewing_the_gallery_also_records_a_page_view(): void
    {
        $event = $this->publishedEvent();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->get(route('events.photos.index', $event))
            ->assertOk();

        $this->assertDatabaseHas('event_page_views', ['event_id' => $event->id]);
    }

    public function test_the_same_visitor_viewing_twice_is_recorded_as_two_rows_not_deduplicated_at_write_time(): void
    {
        $event = $this->publishedEvent();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'same-visitor')
            ->get(route('events.show', $event));
        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'same-visitor')
            ->get(route('events.show', $event));

        // One row per occurrence, not deduplicated at write time — Task 8's dashboard
        // query is what collapses repeat visits into a single distinct-visitor count.
        $this->assertDatabaseCount('event_page_views', 2);
    }

    private function publishedEvent(): Event
    {
        return Event::create([
            'title' => 'Funnel Page View Event '.uniqid(),
            'slug' => 'funnel-page-view-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
        ]);
    }
}
