<?php

namespace Tests\Feature;

use App\Models\CartAddition;
use App\Models\Event;
use App\Models\EventPageView;
use App\Models\FaceSearchAttempt;
use App\Models\Order;
use App\Models\Photographer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_every_event_with_its_funnel_counts_and_percentages(): void
    {
        $event = $this->event('Admin Visible Event');
        $this->seedFunnel($event, accessed: 4, searched: 2, matched: 1, addedToCart: 2, purchased: 1);

        $response = $this->actingAs($this->admin())->get(route('events.analytics'));

        $response->assertOk()->assertSee('Admin Visible Event');
        $this->assertRowHasCellValue($response, 'Admin Visible Event', 1, '4'); // accessed
        $this->assertRowHasCellValue($response, 'Admin Visible Event', 2, '2'); // used face search, of 4 accessed
        $this->assertRowHasCellValue($response, 'Admin Visible Event', 3, '1'); // found matches, of 2 searches
        $this->assertRowHasCellValue($response, 'Admin Visible Event', 4, '2'); // added to cart, of 4 accessed
        $this->assertRowHasCellValue($response, 'Admin Visible Event', 5, '1'); // purchased, of 4 accessed
        $response->assertSee('50% of accessed') // searched 2 of 4, and cart 2 of 4
            ->assertSee('50% of searches') // matched 1 of 2
            ->assertSee('25% of accessed') // purchased 1 of 4
            ->assertSee('50% of cart'); // purchased 1 of 2 added-to-cart
    }

    public function test_photographer_sees_only_their_own_events(): void
    {
        [$owner, $ownerPhotographer] = $this->photographerUser();
        $ownEvent = $this->event('My Event');
        $ownEvent->photographers()->attach($ownerPhotographer);
        $otherEvent = $this->event('Someone Elses Event');

        $this->actingAs($owner)
            ->get(route('events.analytics'))
            ->assertOk()
            ->assertSee('My Event')
            ->assertDontSee('Someone Elses Event');
    }

    public function test_a_non_photographer_non_admin_user_is_forbidden(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('events.analytics'))->assertForbidden();
    }

    public function test_the_same_visitor_viewing_twice_counts_once_in_accessed(): void
    {
        $event = $this->event('Dedup Event');
        EventPageView::create(['event_id' => $event->id, 'visitor_id' => 'same-visitor']);
        EventPageView::create(['event_id' => $event->id, 'visitor_id' => 'same-visitor']);

        $response = $this->actingAs($this->admin())->get(route('events.analytics'));

        $response->assertOk()->assertSee('Dedup Event');
        $this->assertRowHasCellValue($response, 'Dedup Event', 1, '1');
    }

    public function test_an_order_without_a_visitor_id_does_not_count_toward_purchased(): void
    {
        $event = $this->event('No Consent Purchase Event');
        Order::create([
            'event_id' => $event->id,
            'visitor_id' => null,
            'currency' => 'usd',
            'photo_count' => 1,
            'unit_price_cents' => 1000,
            'subtotal_cents' => 1000,
            'commission_percentage' => 20,
            'total_cents' => 1000,
            'payment_status' => Order::PAYMENT_PAID,
            'fulfillment_status' => Order::FULFILLMENT_PENDING,
        ]);

        $response = $this->actingAs($this->admin())->get(route('events.analytics'));

        $response->assertOk()->assertSee('No Consent Purchase Event');
        $this->assertRowHasCellValue($response, 'No Consent Purchase Event', 5, '0');
    }

    public function test_an_event_with_zero_views_shows_no_percentages(): void
    {
        $this->event('Untouched Event');

        $response = $this->actingAs($this->admin())->get(route('events.analytics'));

        $response->assertOk()->assertSee('Untouched Event')->assertDontSee('% of accessed');
        $this->assertRowHasCellValue($response, 'Untouched Event', 1, '0');
    }

    /**
     * Assert that the funnel row whose event title is $eventTitle has $expectedValue in its
     * $columnIndex-th <td> (1 = Accessed, 2 = Used face search, 3 = Found matches,
     * 4 = Added to cart, 5 = Purchased), tolerating the whitespace Blade renders around it.
     */
    private function assertRowHasCellValue($response, string $eventTitle, int $columnIndex, string $expectedValue): void
    {
        // Matches past the Event-title cell's own closing </td>, skips (columnIndex - 1)
        // further <td>...</td> cells, then requires $expectedValue in the next one.
        $pattern = '/'.preg_quote($eventTitle, '/').'.*?<\/td>(?:\s*<td[^>]*>.*?<\/td>){'.($columnIndex - 1).'}\s*<td[^>]*>\s*'.preg_quote($expectedValue, '/').'\s*</s';

        $this->assertMatchesRegularExpression($pattern, $response->getContent());
    }

    private function seedFunnel(Event $event, int $accessed, int $searched, int $matched, int $addedToCart, int $purchased): void
    {
        foreach (range(1, $accessed) as $i) {
            EventPageView::create(['event_id' => $event->id, 'visitor_id' => "visitor-accessed-$i"]);
        }
        foreach (range(1, $searched) as $i) {
            FaceSearchAttempt::create([
                'event_id' => $event->id,
                'visitor_id' => "visitor-accessed-$i",
                'outcome' => $i <= $matched ? 'matches' : 'no_matches',
            ]);
        }
        foreach (range(1, $addedToCart) as $i) {
            CartAddition::create(['event_id' => $event->id, 'visitor_id' => "visitor-accessed-$i"]);
        }
        foreach (range(1, $purchased) as $i) {
            Order::create([
                'event_id' => $event->id,
                'visitor_id' => "visitor-accessed-$i",
                'currency' => 'usd',
                'photo_count' => 1,
                'unit_price_cents' => 1000,
                'subtotal_cents' => 1000,
                'commission_percentage' => 20,
                'total_cents' => 1000,
                'payment_status' => Order::PAYMENT_PAID,
                'fulfillment_status' => Order::FULFILLMENT_PENDING,
            ]);
        }
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title,
            'slug' => \Illuminate\Support\Str::slug($title).'-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin']));

        return $admin;
    }

    /** @return array{User, Photographer} */
    private function photographerUser(): array
    {
        $role = Role::firstOrCreate(['name' => 'photographer']);
        $user = User::factory()->create();
        $user->roles()->attach($role);
        $photographer = Photographer::create([
            'user_id' => $user->id,
            'first_name' => 'Event',
            'last_name' => 'Photographer',
        ]);
        $photographer->forceFill(['status' => Photographer::STATUS_APPROVED])->save();

        return [$user, $photographer];
    }
}
