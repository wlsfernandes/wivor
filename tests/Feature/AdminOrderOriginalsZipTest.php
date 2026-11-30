<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\MediaActivityLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Photo;
use App\Models\Photographer;
use App\Models\Role;
use App\Models\UploadBatch;
use App\Models\User;
use App\Services\PhotoStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use ZipArchive;

class AdminOrderOriginalsZipTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private Photographer $photographer;

    private EventAssignment $assignment;

    private UploadBatch $batch;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('photo_uploads.disk'));
        $this->app->instance(PhotoStorage::class, new class extends PhotoStorage
        {
            public function deliveryUrl(string $key): string
            {
                return "https://signed.example.test/{$key}";
            }
        });
        $this->event = Event::create([
            'title' => 'City Run', 'slug' => 'city-run', 'content' => 'A city road race.',
            'status' => Event::STATUS_PUBLISHED, 'published' => true, 'price_cents' => 1000,
            'timezone' => 'America/New_York', 'country_code' => 'US',
        ]);
        $this->photographer = Photographer::create(['user_id' => User::factory()->create()->id, 'first_name' => 'Pat', 'last_name' => 'Lee']);
        $this->assignment = EventAssignment::create(['event_id' => $this->event->id, 'photographer_id' => $this->photographer->id, 'status' => 'approved']);
        $this->batch = UploadBatch::create(['event_id' => $this->event->id, 'photographer_id' => $this->photographer->id, 'assignment_id' => $this->assignment->id, 'selected_count' => 3]);
    }

    public function test_admin_downloads_one_zip_with_every_available_original_of_an_order(): void
    {
        $finish = $this->photo('finish.jpg', 'originals/finish.jpg', 'finish-bytes');
        $start = $this->photo('start.jpg', 'originals/start.jpg', 'start-bytes');
        $order = $this->order([$finish, $start]);
        $admin = $this->admin();

        $response = $this->actingAs($admin)->get(route('payments.originals', $order));

        $response->assertOk()->assertDownload("{$order->order_number}-originals.zip");
        $entries = $this->zipEntries($response->baseResponse);
        $this->assertSame([
            "{$finish->reference_number}-finish.jpg" => 'finish-bytes',
            "{$start->reference_number}-start.jpg" => 'start-bytes',
        ], $entries);
        foreach ([$finish, $start] as $photo) {
            $this->assertDatabaseHas(MediaActivityLog::class, [
                'event_id' => $this->event->id, 'photo_id' => $photo->id, 'actor_id' => $admin->id, 'action' => 'admin_original_downloaded',
            ]);
        }
    }

    public function test_zip_leaves_out_removed_photos(): void
    {
        $kept = $this->photo('kept.jpg', 'originals/kept.jpg', 'kept-bytes');
        $removed = $this->photo('gone.jpg', 'originals/gone.jpg', null, Photo::STATUS_REMOVED);
        $order = $this->order([$kept, $removed]);

        $response = $this->actingAs($this->admin())->get(route('payments.originals', $order));

        $this->assertSame(["{$kept->reference_number}-kept.jpg" => 'kept-bytes'], $this->zipEntries($response->baseResponse));
    }

    public function test_order_without_any_available_original_returns_not_found(): void
    {
        $order = $this->order([$this->photo('gone.jpg', 'originals/gone.jpg', null, Photo::STATUS_REMOVED)]);

        $this->actingAs($this->admin())->get(route('payments.originals', $order))->assertNotFound();
    }

    public function test_payments_page_links_each_order_with_originals_to_its_zip(): void
    {
        $order = $this->order([$this->photo('finish.jpg', 'originals/finish.jpg', 'finish-bytes')]);
        $emptyOrder = $this->order([$this->photo('gone.jpg', 'originals/gone.jpg', null, Photo::STATUS_REMOVED)]);

        $this->actingAs($this->admin())
            ->get(route('payments.index'))
            ->assertOk()
            ->assertSee(route('payments.originals', $order), false)
            ->assertSee('Download all originals of order '.$order->order_number)
            ->assertDontSee(route('payments.originals', $emptyOrder), false);
    }

    public function test_guest_cannot_download_order_originals(): void
    {
        $order = $this->order([$this->photo('finish.jpg', 'originals/finish.jpg', 'finish-bytes')]);

        $this->get(route('payments.originals', $order))->assertRedirect(route('login'));
    }

    public function test_non_admin_cannot_download_order_originals(): void
    {
        $order = $this->order([$this->photo('finish.jpg', 'originals/finish.jpg', 'finish-bytes')]);

        $this->actingAs(User::factory()->create())->get(route('payments.originals', $order))->assertForbidden();
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin']));

        return $admin;
    }

    private function photo(string $filename, string $originalKey, ?string $contents, string $status = Photo::STATUS_PUBLISHED): Photo
    {
        if ($contents !== null) {
            Storage::disk(config('photo_uploads.disk'))->put($originalKey, $contents);
        }

        return Photo::create([
            'event_id' => $this->event->id, 'photographer_id' => $this->photographer->id, 'assignment_id' => $this->assignment->id,
            'upload_batch_id' => $this->batch->id, 'original_filename' => $filename, 'original_key' => $originalKey,
            'preview_key' => "preview-{$filename}", 'thumbnail_key' => "thumb-{$filename}", 'status' => $status,
        ]);
    }

    /** @param list<Photo> $photos */
    private function order(array $photos): Order
    {
        $order = Order::create([
            'event_id' => $this->event->id, 'customer_email' => 'buyer@example.com', 'currency' => 'usd',
            'photo_count' => count($photos), 'unit_price_cents' => 1000, 'subtotal_cents' => 1000 * count($photos),
            'commission_percentage' => 20, 'total_cents' => 1000 * count($photos), 'payment_status' => Order::PAYMENT_PAID,
            'fulfillment_status' => Order::FULFILLMENT_READY,
        ]);
        foreach ($photos as $photo) {
            OrderItem::create([
                'order_id' => $order->id, 'photo_id' => $photo->id, 'photographer_id' => $this->photographer->id,
                'photo_uuid' => $photo->uuid, 'original_key' => $photo->original_key, 'unit_price_cents' => 1000,
            ]);
        }

        return $order;
    }

    /** @return array<string, string> */
    private function zipEntries(BinaryFileResponse $response): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->getFile()->getPathname()));
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $entries[$name] = $zip->getFromName($name);
        }
        $zip->close();

        return $entries;
    }
}
