<?php

namespace Tests\Feature;

use App\Jobs\IndexPhotoFaces;
use App\Jobs\ProcessPhoto;
use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\MediaActivityLog;
use App\Models\Photo;
use App\Models\Photographer;
use App\Models\Role;
use App\Models\UploadBatch;
use App\Models\User;
use App\Services\FaceRecognitionService;
use App\Services\PhotoStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PhotographerUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_approved_assigned_photographer_can_open_uploader(): void
    {
        [$user, $photographer, $event] = $this->approvedAssignment();

        $this->actingAs($user)->get(route('photographer.uploads.show', $event))->assertOk()->assertSee('Photo requirements');

        EventAssignment::where('event_id', $event->id)->where('photographer_id', $photographer->id)->update(['status' => 'pending']);
        $this->actingAs($user)->get(route('photographer.uploads.show', $event))->assertForbidden();
    }

    public function test_uploader_shows_the_configured_sales_window_instead_of_a_fixed_number_of_days(): void
    {
        config(['photo_uploads.sales_window_days' => 180]);
        [$user, , $event] = $this->approvedAssignment();

        $response = $this->actingAs($user)->get(route('photographer.uploads.show', $event));

        $response->assertOk()
            ->assertSee('Unsold media is normally removed 180 days after gallery publication.')
            ->assertSee('180 days after the first gallery publication.', false)
            ->assertDontSee('60 days after');
    }

    public function test_expired_uploader_keeps_upload_controls_visible_but_disabled(): void
    {
        [$user, , $event, $assignment] = $this->approvedAssignment();
        $assignment->update(['upload_deadline_at' => now()->subMinute()]);

        $response = $this->actingAs($user)->get(route('photographer.uploads.show', $event));

        $response->assertOk()->assertSee('Add Photos');
        $this->assertMatchesRegularExpression('/id="drop-zone"[^>]*disabled/', $response->getContent());
        $this->actingAs($user)->get(route('events.index'))->assertOk()->assertSee('Upload photos');
    }

    public function test_publish_controls_are_disabled_when_no_photos_are_ready(): void
    {
        [$user, , $event] = $this->approvedAssignment();

        $response = $this->actingAs($user)->get(route('photographer.uploads.show', $event));

        $this->assertMatchesRegularExpression('/id="select-all-ready"[^>]*disabled/', $response->getContent());
        $this->assertMatchesRegularExpression('/id="publish-ready-button"[^>]*disabled/', $response->getContent());
    }

    public function test_uploader_tells_the_photographer_which_photos_were_not_uploaded(): void
    {
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $this->reservedPhoto($photographer, $event, $assignment);
        $this->reservedPhoto($photographer, $event, $assignment)->update(['status' => Photo::STATUS_UPLOADING]);

        $this->actingAs($user)->get(route('photographer.uploads.show', $event))
            ->assertOk()
            ->assertSee('2 photos were not uploaded.')
            ->assertSee('Not uploaded')
            ->assertSee('This photo was not uploaded. Remove it and upload the file again.')
            ->assertDontSee('>Queued</span>', false);
    }

    public function test_uploader_shows_no_not_uploaded_notice_when_every_photo_reached_storage(): void
    {
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $this->reservedPhoto($photographer, $event, $assignment)->update(['status' => Photo::STATUS_PROCESSING]);

        $this->actingAs($user)->get(route('photographer.uploads.show', $event))
            ->assertOk()
            ->assertDontSee('were not uploaded')
            ->assertDontSee('This photo was not uploaded.');
    }

    public function test_batch_creation_reserves_exact_private_object_keys_and_records_confirmation(): void
    {
        [$user, $photographer, $event] = $this->approvedAssignment();

        $response = $this->actingAs($user)->postJson(route('photographer.uploads.batches.store', $event), [
            'rights_confirmed' => true,
            'files' => [['name' => '../finish-line.jpg', 'size' => 1_000_000, 'type' => 'image/jpeg']],
        ]);

        $response->assertCreated()->assertJsonCount(1, 'photos');
        $photo = Photo::firstOrFail();
        $this->assertSame('finish-line.jpg', $photo->original_filename);
        $this->assertSame("events/{$event->uuid}/photographers/{$photographer->uuid}/photos/{$photo->uuid}/original.jpg", $photo->original_key);
        $this->assertNotNull(EventAssignment::firstOrFail()->rights_confirmed_at);
    }

    public function test_successful_upload_completion_queues_the_existing_photo_processing_flow(): void
    {
        Queue::fake();
        Storage::fake('media');
        config(['photo_uploads.disk' => 'media']);
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $batch = UploadBatch::create([
            'event_id' => $event->id,
            'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id,
            'selected_count' => 1,
        ]);
        $photo = Photo::create([
            'event_id' => $event->id,
            'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id,
            'original_filename' => 'finish.jpg',
            'original_key' => 'events/test/finish/original.jpg',
        ]);
        Storage::disk('media')->put($photo->original_key, 'uploaded jpeg bytes');

        $this->actingAs($user)
            ->postJson(route('photographer.uploads.complete', [$event, $photo]))
            ->assertAccepted()
            ->assertJson(['status' => Photo::STATUS_PROCESSING]);

        $this->assertSame(Photo::STATUS_PROCESSING, $photo->fresh()->status);
        $this->assertNotNull($photo->fresh()->uploaded_at);
        Queue::assertPushed(ProcessPhoto::class, fn ($job) => $job->photoId === $photo->id);
    }

    public function test_uploader_issues_a_fresh_upload_url_for_a_photo_still_waiting_for_upload(): void
    {
        $this->app->instance(PhotoStorage::class, new class extends PhotoStorage
        {
            public function uploadUrl(string $key): array
            {
                return ['url' => "https://uploads.test/{$key}", 'headers' => ['Content-Type' => 'image/jpeg']];
            }
        });
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $photo = $this->reservedPhoto($photographer, $event, $assignment);

        $this->actingAs($user)
            ->postJson(route('photographer.uploads.retry-url', [$event, $photo]))
            ->assertOk()
            ->assertJson(['id' => $photo->uuid, 'url' => "https://uploads.test/{$photo->original_key}"]);
    }

    public function test_uploader_refuses_a_fresh_upload_url_once_the_photo_is_processing(): void
    {
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $photo = $this->reservedPhoto($photographer, $event, $assignment);
        $photo->update(['status' => Photo::STATUS_PROCESSING]);

        $this->actingAs($user)
            ->postJson(route('photographer.uploads.retry-url', [$event, $photo]))
            ->assertStatus(409);
    }

    public function test_failed_direct_upload_is_recorded_and_the_photo_stays_waiting_for_upload(): void
    {
        Log::spy();
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $photo = $this->reservedPhoto($photographer, $event, $assignment);

        $this->actingAs($user)
            ->postJson(route('photographer.uploads.upload-failed', [$event, $photo]), $this->failureReport())
            ->assertNoContent();

        $this->assertSame(Photo::STATUS_QUEUED, $photo->fresh()->status);
        $activity = MediaActivityLog::where('photo_id', $photo->id)->where('action', 'upload_failed')->sole();
        $this->assertSame($user->id, $activity->actor_id);
        $this->assertSame(['http_status' => 403, 's3_error_code' => 'AccessDenied', 'bytes_sent' => 0, 'attempts' => 3], $activity->details);
        Log::shouldHaveReceived('warning')->with('Direct photo upload failed.', Mockery::on(
            fn (array $context) => $context['photo_id'] === $photo->id && $context['http_status'] === 403
        ))->once();
    }

    public function test_failed_upload_can_be_reported_after_the_upload_deadline(): void
    {
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $photo = $this->reservedPhoto($photographer, $event, $assignment);
        $assignment->update(['upload_deadline_at' => now()->subMinute()]);

        $this->actingAs($user)
            ->postJson(route('photographer.uploads.upload-failed', [$event, $photo]), $this->failureReport())
            ->assertNoContent();
    }

    public function test_failed_upload_report_for_another_photographers_photo_is_not_found(): void
    {
        [$user, , $event] = $this->approvedAssignment();
        [, $otherPhotographer, , $otherAssignment] = $this->approvedAssignment();
        $otherAssignment->update(['event_id' => $event->id]);
        $otherPhoto = $this->reservedPhoto($otherPhotographer, $event, $otherAssignment);

        $this->actingAs($user)
            ->postJson(route('photographer.uploads.upload-failed', [$event, $otherPhoto]), $this->failureReport())
            ->assertNotFound();

        $this->assertSame(0, MediaActivityLog::count());
    }

    public function test_failed_upload_report_is_refused_once_the_photo_is_processing(): void
    {
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $photo = $this->reservedPhoto($photographer, $event, $assignment);
        $photo->update(['status' => Photo::STATUS_PROCESSING]);

        $this->actingAs($user)
            ->postJson(route('photographer.uploads.upload-failed', [$event, $photo]), $this->failureReport())
            ->assertStatus(409);
    }

    public function test_failed_upload_report_is_refused_without_an_approved_assignment(): void
    {
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $photo = $this->reservedPhoto($photographer, $event, $assignment);
        $assignment->update(['status' => 'pending']);

        $this->actingAs($user)
            ->postJson(route('photographer.uploads.upload-failed', [$event, $photo]), $this->failureReport())
            ->assertForbidden();
    }

    public function test_failed_upload_report_rejects_invalid_details(): void
    {
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $photo = $this->reservedPhoto($photographer, $event, $assignment);

        $this->actingAs($user)
            ->postJson(route('photographer.uploads.upload-failed', [$event, $photo]), [
                'http_status' => 600, 's3_error_code' => '<b>x</b>', 'bytes_sent' => -1, 'attempts' => 4,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['http_status', 's3_error_code', 'bytes_sent', 'attempts']);

        $this->assertSame(0, MediaActivityLog::count());
    }

    public function test_failed_upload_reports_are_rate_limited_per_photographer(): void
    {
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $photo = $this->reservedPhoto($photographer, $event, $assignment);
        $url = route('photographer.uploads.upload-failed', [$event, $photo]);

        for ($request = 1; $request <= 600; $request++) {
            $this->actingAs($user)->postJson($url, $this->failureReport())->assertNoContent();
        }

        $this->actingAs($user)->postJson($url, $this->failureReport())->assertTooManyRequests();
    }

    public function test_ready_photos_can_be_published_incrementally(): void
    {
        Queue::fake();
        config(['face_recognition.enabled' => true]);
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $photographer->forceFill([
            'stripe_account_id' => 'acct_ready',
            'stripe_onboarding_status' => Photographer::STRIPE_READY,
        ])->save();
        $batch = UploadBatch::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id,
            'selected_count' => 1, 'status' => 'in_progress',
        ]);
        $photo = Photo::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id, 'original_filename' => 'race.jpg',
            'original_key' => 'private/original.jpg', 'preview_key' => 'private/preview.jpg',
            'thumbnail_key' => 'private/thumb.jpg', 'status' => Photo::STATUS_READY,
        ]);

        $this->actingAs($user)->post(route('photographer.uploads.publish', $event), ['photo_ids' => [$photo->uuid]])->assertRedirect();

        $this->assertSame(Photo::STATUS_PUBLISHED, $photo->fresh()->status);
        $this->assertNotNull($event->fresh()->gallery_published_at);
        $this->assertNotNull($event->fresh()->sales_close_at);
        Queue::assertPushed(IndexPhotoFaces::class, fn ($job) => $job->photoId === $photo->id);
    }

    public function test_publishing_succeeds_without_face_indexing_when_feature_is_disabled(): void
    {
        Queue::fake();
        config(['face_recognition.enabled' => false]);
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $batch = UploadBatch::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id,
            'selected_count' => 1, 'status' => 'in_progress',
        ]);
        $photo = Photo::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id, 'original_filename' => 'race.jpg',
            'original_key' => 'private/original.jpg', 'preview_key' => 'private/preview.jpg',
            'thumbnail_key' => 'private/thumb.jpg', 'status' => Photo::STATUS_READY,
        ]);

        $this->actingAs($user)
            ->post(route('photographer.uploads.publish', $event), ['photo_ids' => [$photo->uuid]])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertSame(Photo::STATUS_PUBLISHED, $photo->fresh()->status);
        $this->assertNotNull($event->fresh()->gallery_published_at);
        Queue::assertNotPushed(IndexPhotoFaces::class);
    }

    public function test_ready_photos_can_be_published_before_payout_setup_is_ready(): void
    {
        Queue::fake();
        config(['face_recognition.enabled' => true]);
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $batch = UploadBatch::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id,
            'selected_count' => 1, 'status' => 'in_progress',
        ]);
        $photo = Photo::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id, 'original_filename' => 'race.jpg',
            'original_key' => 'private/original.jpg', 'preview_key' => 'private/preview.jpg',
            'thumbnail_key' => 'private/thumb.jpg', 'status' => Photo::STATUS_READY,
        ]);

        $this->actingAs($user)
            ->post(route('photographer.uploads.publish', $event), ['photo_ids' => [$photo->uuid]])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertSame(Photo::STATUS_PUBLISHED, $photo->fresh()->status);
        $this->assertNotNull($event->fresh()->gallery_published_at);
        Queue::assertPushed(IndexPhotoFaces::class, fn ($job) => $job->photoId === $photo->id);
    }

    public function test_face_indexing_failure_does_not_fail_photo_publication(): void
    {
        config(['face_recognition.enabled' => true]);
        [$user, $photographer, $event, $assignment] = $this->approvedAssignment();
        $batch = UploadBatch::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id,
            'selected_count' => 1, 'status' => 'in_progress',
        ]);
        $photo = Photo::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id, 'original_filename' => 'race.jpg',
            'original_key' => 'private/original.jpg', 'preview_key' => 'private/preview.jpg',
            'thumbnail_key' => 'private/thumb.jpg', 'status' => Photo::STATUS_READY,
        ]);
        $service = $this->createMock(FaceRecognitionService::class);
        $service->method('indexPhoto')->willThrowException(new RuntimeException('AWS unavailable.'));
        $this->app->instance(FaceRecognitionService::class, $service);

        $this->actingAs($user)
            ->post(route('photographer.uploads.publish', $event), ['photo_ids' => [$photo->uuid]])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertSame(Photo::STATUS_PUBLISHED, $photo->fresh()->status);
    }

    private function approvedAssignment(): array
    {
        $role = Role::firstOrCreate(['name' => 'photographer']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);
        $photographer = Photographer::create([
            'user_id' => $user->id, 'first_name' => 'Alex', 'last_name' => 'Rivera',
        ]);
        $photographer->forceFill(['status' => Photographer::STATUS_APPROVED])->save();
        $event = Event::create([
            'title' => 'City Run', 'slug' => 'city-run-'.uniqid(), 'content' => '',
            'status' => Event::STATUS_PUBLISHED, 'published' => true,
            'date_of_event' => now()->toDateString(), 'ends_at' => now()->addHour(),
            'timezone' => 'America/New_York',
        ]);
        $assignment = EventAssignment::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id,
            'status' => 'approved', 'upload_deadline_at' => now()->addDays(3),
        ]);

        return [$user, $photographer, $event, $assignment];
    }

    private function failureReport(): array
    {
        return ['http_status' => 403, 's3_error_code' => 'AccessDenied', 'bytes_sent' => 0, 'attempts' => 3];
    }

    private function reservedPhoto(Photographer $photographer, Event $event, EventAssignment $assignment): Photo
    {
        $batch = UploadBatch::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id, 'selected_count' => 1,
        ]);

        return Photo::create([
            'event_id' => $event->id, 'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id, 'upload_batch_id' => $batch->id,
            'original_filename' => 'finish.jpg', 'original_key' => 'events/test/finish/original.jpg',
        ]);
    }
}
