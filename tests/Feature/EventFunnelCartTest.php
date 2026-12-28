<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\Photo;
use App\Models\Photographer;
use App\Models\UploadBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventFunnelCartTest extends TestCase
{
    use RefreshDatabase;

    public function test_adding_a_photo_to_the_cart_records_a_cart_addition_when_consenting(): void
    {
        [$event, $photo] = $this->publishedPhoto();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->post(route('cart.items.store'), ['photo' => $photo->uuid])
            ->assertRedirect();

        $this->assertDatabaseHas('cart_additions', ['event_id' => $event->id]);
    }

    public function test_adding_a_photo_to_the_cart_records_nothing_without_consent(): void
    {
        [, $photo] = $this->publishedPhoto();

        $this->post(route('cart.items.store'), ['photo' => $photo->uuid])->assertRedirect();

        $this->assertDatabaseCount('cart_additions', 0);
    }

    public function test_a_rejected_add_to_cart_records_nothing(): void
    {
        [$event, $photo] = $this->publishedPhoto();
        $event->update(['sales_close_at' => now()->subMinute(), 'price_cents' => 1000]);

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->post(route('cart.items.store'), ['photo' => $photo->uuid])
            ->assertSessionHasErrors('photo');

        $this->assertDatabaseCount('cart_additions', 0);
    }

    /** @return array{Event, Photo} */
    private function publishedPhoto(): array
    {
        $event = Event::create([
            'title' => 'Funnel Cart Event '.uniqid(),
            'slug' => 'funnel-cart-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
            'price_cents' => 1000,
            'sales_close_at' => now()->addMonth(),
        ]);

        $user = User::factory()->create();
        $photographer = Photographer::create(['user_id' => $user->id, 'first_name' => 'Cart', 'last_name' => 'Tester']);
        $photographer->forceFill(['status' => Photographer::STATUS_APPROVED, 'stripe_account_id' => 'acct_'.uniqid(), 'stripe_onboarding_status' => Photographer::STRIPE_COMPLETE])->save();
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
