<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\Photo;
use App\Models\Photographer;
use App\Models\UploadBatch;
use App\Models\User;
use App\Services\FaceRecognitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class EventFunnelFaceSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['face_recognition.enabled' => true]);
    }

    public function test_a_successful_match_is_recorded_with_outcome_matches(): void
    {
        $event = $this->sellableEvent();
        $photo = $this->publishedPhoto($event);
        $this->mockResult($event, true, [['photo_uuid' => $photo->uuid, 'similarity' => 98.0]]);

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')->postFaceSearch($event);

        $this->assertDatabaseHas('face_search_attempts', ['event_id' => $event->id, 'outcome' => 'matches']);
    }

    public function test_no_face_detected_is_recorded_with_outcome_no_face(): void
    {
        $event = $this->sellableEvent();
        $this->mockResult($event, false, []);

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')->postFaceSearch($event);

        $this->assertDatabaseHas('face_search_attempts', ['event_id' => $event->id, 'outcome' => 'no_face']);
    }

    public function test_nothing_is_recorded_without_consent(): void
    {
        $event = $this->sellableEvent();
        $this->mockResult($event, true, []);

        $this->postFaceSearch($event);

        $this->assertDatabaseCount('face_search_attempts', 0);
    }

    private function mockResult(Event $event, bool $faceDetected, array $matches): void
    {
        $service = $this->createMock(FaceRecognitionService::class);
        $service->method('searchEventByImage')->willReturn([
            'collection_id' => 'wivor-event-'.$event->uuid,
            'face_detected' => $faceDetected,
            'matches' => $matches,
        ]);
        $this->app->instance(FaceRecognitionService::class, $service);
    }

    private function postFaceSearch(Event $event)
    {
        return $this->post(route('events.face-search', $event), [
            'selfie' => UploadedFile::fake()->image('selfie.png', 20, 20),
            'face_search_consent' => '1',
        ]);
    }

    private function sellableEvent(): Event
    {
        return Event::create([
            'title' => 'Funnel Face Search Event '.uniqid(),
            'slug' => 'funnel-face-search-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
            'price_cents' => 1000,
            'sales_close_at' => now()->addDay(),
        ]);
    }

    private function publishedPhoto(Event $event): Photo
    {
        $user = User::factory()->create();
        $photographer = Photographer::create(['user_id' => $user->id, 'first_name' => 'Face', 'last_name' => 'Search']);
        $assignment = EventAssignment::create(['event_id' => $event->id, 'photographer_id' => $photographer->id, 'status' => 'approved']);
        $batch = UploadBatch::create(['event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id, 'selected_count' => 1]);

        return Photo::create([
            'event_id' => $event->id,
            'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id,
            'original_filename' => 'face-result.jpg',
            'original_key' => 'events/test/face-result/original-'.uniqid().'.jpg',
            'preview_key' => 'events/test/face-result/preview-'.uniqid().'.jpg',
            'thumbnail_key' => 'events/test/face-result/thumbnail-'.uniqid().'.jpg',
            'status' => Photo::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);
    }
}
