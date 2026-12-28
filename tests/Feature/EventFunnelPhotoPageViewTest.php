<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\Photo;
use App\Models\Photographer;
use App\Models\UploadBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EventFunnelPhotoPageViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_landing_directly_on_a_single_photo_page_records_a_page_view_for_its_event_when_consenting(): void
    {
        [, $event, $photo] = $this->photoFixture();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->get(route('events.photos.show', ['event' => $event->slug, 'photo' => $photo]))
            ->assertOk();

        $this->assertDatabaseHas('event_page_views', ['event_id' => $event->id]);
    }

    public function test_landing_on_a_single_photo_page_records_nothing_without_consent(): void
    {
        [, $event, $photo] = $this->photoFixture();

        $this->get(route('events.photos.show', ['event' => $event->slug, 'photo' => $photo]))->assertOk();

        $this->assertDatabaseCount('event_page_views', 0);
    }

    private function photoFixture(): array
    {
        Storage::fake('photo-funnel');
        config(['photo_uploads.disk' => 'photo-funnel']);

        $user = User::factory()->create(['email_verified_at' => now()]);
        $photographer = Photographer::create([
            'user_id' => $user->id,
            'first_name' => 'Alex',
            'last_name' => 'Rivera',
        ]);
        $photographer->forceFill(['status' => Photographer::STATUS_APPROVED])->save();

        $event = Event::create([
            'title' => 'Funnel Photo Page Event '.uniqid(),
            'slug' => 'funnel-photo-page-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now()->subDay(),
            'date_of_event' => now(),
        ]);
        $assignment = EventAssignment::create([
            'event_id' => $event->id,
            'photographer_id' => $photographer->id,
            'status' => 'approved',
            'upload_deadline_at' => now()->addDays(3),
        ]);
        $batch = UploadBatch::create([
            'event_id' => $event->id,
            'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id,
            'selected_count' => 1,
            'status' => 'completed',
        ]);
        $photo = Photo::create([
            'event_id' => $event->id,
            'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id,
            'original_filename' => 'finish.jpg',
            'original_key' => 'photos/original-'.uniqid().'.jpg',
            'preview_key' => 'photos/preview-'.uniqid().'.jpg',
            'detected_mime' => 'image/jpeg',
            'width' => 2400,
            'height' => 1600,
            'checksum' => hash('sha256', uniqid('', true)),
            'status' => Photo::STATUS_PUBLISHED,
            'uploaded_at' => now()->subDay(),
            'published_at' => now()->subHours(12),
        ]);
        Storage::disk('photo-funnel')->put($photo->preview_key, 'jpeg preview');

        return [$user, $event, $photo];
    }
}
