<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\Order;
use App\Models\Photo;
use App\Models\Photographer;
use App\Models\UploadBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\StripeClient;
use Tests\TestCase;

class EventFunnelPurchaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_stores_the_resolved_visitor_id_on_the_order(): void
    {
        $this->fakeStripe();
        [$event, $photo] = $this->publishedPhoto();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'visitor-checkout-1')
            ->post(route('cart.items.store'), ['photo' => $photo->uuid]);
        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'visitor-checkout-1')
            ->get(route('cart.show'));

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'visitor-checkout-1')
            ->post(route('checkout.store'), ['checkout_token' => (string) session('wivor_checkout_token')]);

        $this->assertSame('visitor-checkout-1', Order::firstOrFail()->visitor_id);
    }

    public function test_checkout_without_consent_leaves_the_order_visitor_id_null(): void
    {
        $this->fakeStripe();
        [, $photo] = $this->publishedPhoto();

        $this->post(route('cart.items.store'), ['photo' => $photo->uuid]);
        $this->get(route('cart.show'));
        $this->post(route('checkout.store'), ['checkout_token' => (string) session('wivor_checkout_token')]);

        $this->assertNull(Order::firstOrFail()->visitor_id);
    }

    private function fakeStripe(): StripeClient
    {
        $stripe = new class extends StripeClient
        {
            public $checkout;

            public function __construct()
            {
                $this->checkout = new class
                {
                    public $sessions;

                    public function __construct()
                    {
                        $this->sessions = new class
                        {
                            public function create(array $params, array $options = []): object
                            {
                                return (object) [
                                    'id' => 'cs_test_funnel',
                                    'url' => 'https://checkout.stripe.com/test-session',
                                ];
                            }
                        };
                    }
                };
            }
        };

        $this->app->instance(StripeClient::class, $stripe);

        return $stripe;
    }

    /** @return array{Event, Photo} */
    private function publishedPhoto(): array
    {
        $event = Event::create([
            'title' => 'Funnel Purchase Event '.uniqid(),
            'slug' => 'funnel-purchase-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
            'price_cents' => 1000,
            'sales_close_at' => now()->addMonth(),
        ]);

        $user = User::factory()->create();
        $photographer = Photographer::create(['user_id' => $user->id, 'first_name' => 'Purchase', 'last_name' => 'Tester']);
        $photographer->forceFill(['status' => Photographer::STATUS_APPROVED])->save();
        $assignment = EventAssignment::create(['event_id' => $event->id, 'photographer_id' => $photographer->id, 'status' => 'approved', 'upload_deadline_at' => now()->addDays(3)]);
        $batch = UploadBatch::create(['event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id, 'selected_count' => 1, 'status' => 'completed']);

        $photo = Photo::create([
            'event_id' => $event->id,
            'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id,
            'original_filename' => 'finish.jpg',
            'original_key' => 'photos/original-'.uniqid().'.jpg',
            'status' => Photo::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        return [$event, $photo];
    }
}
