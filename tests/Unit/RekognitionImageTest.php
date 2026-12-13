<?php

namespace Tests\Unit;

use App\Exceptions\ImageTooLargeForRecognitionException;
use App\Models\Photo;
use App\Services\RekognitionImage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\JpegFixtures;
use Tests\TestCase;

class RekognitionImageTest extends TestCase
{
    use JpegFixtures;

    private const BUCKET = 'wivor-test-bucket';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media');
        config(['photo_uploads.disk' => 'media']);
    }

    public function test_a_photo_within_the_storage_limit_is_sent_as_its_s3_object(): void
    {
        $photo = $this->photo(fileSize: 1000);

        $image = (new RekognitionImage(maxS3ObjectBytes: 1000))->forPhoto($photo, self::BUCKET);

        $this->assertSame(['S3Object' => ['Bucket' => self::BUCKET, 'Name' => $photo->original_key]], $image);
    }

    public function test_a_photo_without_a_recorded_size_is_sent_as_its_s3_object(): void
    {
        $photo = $this->photo(fileSize: null);

        $image = (new RekognitionImage(maxS3ObjectBytes: 1000))->forPhoto($photo, self::BUCKET);

        $this->assertSame(['S3Object' => ['Bucket' => self::BUCKET, 'Name' => $photo->original_key]], $image);
    }

    public function test_a_photo_over_the_storage_limit_is_sent_as_a_downscaled_jpeg(): void
    {
        $photo = $this->storedPhoto($this->jpegBytes(width: 400, height: 200));

        $image = (new RekognitionImage(maxS3ObjectBytes: 1000, maxLongestSide: 100))->forPhoto($photo, self::BUCKET);

        $this->assertSame(['Bytes'], array_keys($image));
        [$width, $height, $type] = getimagesizefromstring($image['Bytes']);
        $this->assertSame(IMAGETYPE_JPEG, $type);
        $this->assertSame([100, 50], [$width, $height]);
    }

    public function test_a_rotated_large_photo_is_sent_upright(): void
    {
        $photo = $this->storedPhoto($this->jpegBytes(width: 400, height: 200, orientation: 6));

        $image = (new RekognitionImage(maxS3ObjectBytes: 1000, maxLongestSide: 100))->forPhoto($photo, self::BUCKET);

        [$width, $height] = getimagesizefromstring($image['Bytes']);
        $this->assertSame([50, 100], [$width, $height]);
    }

    public function test_a_large_photo_is_made_smaller_until_it_fits_the_byte_limit(): void
    {
        $photo = $this->storedPhoto($this->jpegBytes(width: 3000, height: 1500));
        $maxImageBytes = 1_000_000;

        $image = (new RekognitionImage(maxS3ObjectBytes: 1000, maxImageBytes: $maxImageBytes, maxLongestSide: 3000))
            ->forPhoto($photo, self::BUCKET);

        $this->assertLessThanOrEqual($maxImageBytes, strlen($image['Bytes']));
        $this->assertLessThan(3000, getimagesizefromstring($image['Bytes'])[0]);
    }

    public function test_a_photo_that_cannot_be_made_small_enough_is_refused_with_its_id(): void
    {
        $photo = $this->storedPhoto($this->jpegBytes(width: 400, height: 200));

        $this->expectException(ImageTooLargeForRecognitionException::class);
        $this->expectExceptionMessage("photo {$photo->id}");

        (new RekognitionImage(maxS3ObjectBytes: 1000, maxImageBytes: 100, maxLongestSide: 100))->forPhoto($photo, self::BUCKET);
    }

    public function test_a_missing_original_is_reported_with_the_photo_id(): void
    {
        $photo = $this->photo(fileSize: 5000);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("photo {$photo->id}");

        (new RekognitionImage(maxS3ObjectBytes: 1000))->forPhoto($photo, self::BUCKET);
    }

    public function test_no_temporary_file_is_left_behind_on_success_or_failure(): void
    {
        $before = $this->rekognitionTemporaryFiles();
        $photo = $this->storedPhoto($this->jpegBytes(width: 400, height: 200));

        (new RekognitionImage(maxS3ObjectBytes: 1000, maxLongestSide: 100))->forPhoto($photo, self::BUCKET);
        try {
            (new RekognitionImage(maxS3ObjectBytes: 1000, maxImageBytes: 100, maxLongestSide: 100))->forPhoto($photo, self::BUCKET);
        } catch (ImageTooLargeForRecognitionException) {
            // Expected: this call checks clean-up after a failure.
        }

        $this->assertSame($before, $this->rekognitionTemporaryFiles());
    }

    private function photo(?int $fileSize): Photo
    {
        $photo = new Photo(['original_key' => 'events/race/photos/one/original.jpg', 'file_size' => $fileSize]);
        $photo->id = 10822;

        return $photo;
    }

    private function storedPhoto(string $jpeg): Photo
    {
        $photo = $this->photo(fileSize: strlen($jpeg));
        Storage::disk('media')->put($photo->original_key, $jpeg);

        return $photo;
    }

    /** @return list<string> */
    private function rekognitionTemporaryFiles(): array
    {
        return glob(sys_get_temp_dir().'/'.RekognitionImage::TEMPORARY_FILE_PREFIX.'*') ?: [];
    }
}
