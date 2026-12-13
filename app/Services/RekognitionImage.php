<?php

namespace App\Services;

use App\Exceptions\ImageTooLargeForRecognitionException;
use App\Models\Photo;
use GdImage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Builds the Image parameter for Rekognition calls. Originals up to the S3-object limit are read by
 * Rekognition straight from S3; larger originals (uploads allow 40 MB) are sent as a downscaled JPEG.
 */
class RekognitionImage
{
    /** AWS limit for an image Rekognition reads from S3. */
    public const MAX_S3_OBJECT_BYTES = 15 * 1024 * 1024;

    /** AWS limit for an image sent as raw bytes. */
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    /** Large enough to keep race bib digits readable, small enough to encode well under MAX_IMAGE_BYTES. */
    public const MAX_LONGEST_SIDE = 4096;

    public const TEMPORARY_FILE_PREFIX = 'wivor-rekognition-';

    private const JPEG_QUALITIES = [90, 80, 70];

    private const SHRINK_FACTOR = 0.75;

    /** 4096 px shrinks to at most 1728 px; below that, bib digits stop being readable. */
    private const MAX_SHRINK_STEPS = 3;

    public function __construct(
        private readonly int $maxS3ObjectBytes = self::MAX_S3_OBJECT_BYTES,
        private readonly int $maxImageBytes = self::MAX_IMAGE_BYTES,
        private readonly int $maxLongestSide = self::MAX_LONGEST_SIDE,
    ) {}

    /** @return array{S3Object: array{Bucket: string, Name: string}}|array{Bytes: string} */
    public function forPhoto(Photo $photo, string $bucket): array
    {
        if ($photo->file_size === null || $photo->file_size <= $this->maxS3ObjectBytes) {
            return ['S3Object' => ['Bucket' => $bucket, 'Name' => $photo->original_key]];
        }

        return ['Bytes' => $this->downscaledJpeg($photo)];
    }

    private function downscaledJpeg(Photo $photo): string
    {
        $path = $this->downloadOriginal($photo);

        try {
            $image = @imagecreatefromjpeg($path);
            if (! $image instanceof GdImage) {
                throw new RuntimeException("Rekognition copy failed: original of photo {$photo->id} is not a readable JPEG.");
            }
            $image = (new JpegOrientation)->upright($image, $path);

            try {
                return $this->encodeWithinLimit($image, $photo);
            } finally {
                imagedestroy($image);
            }
        } finally {
            @unlink($path);
        }
    }

    private function downloadOriginal(Photo $photo): string
    {
        $path = tempnam(sys_get_temp_dir(), self::TEMPORARY_FILE_PREFIX);
        if ($path === false) {
            throw new RuntimeException("Rekognition copy failed: no temporary file for photo {$photo->id}.");
        }

        $input = Storage::disk(config('photo_uploads.disk'))->readStream($photo->original_key);
        $output = fopen($path, 'wb');
        if (! is_resource($input) || ! is_resource($output)) {
            @unlink($path);
            throw new RuntimeException("Rekognition copy failed: original of photo {$photo->id} could not be read ({$photo->original_key}).");
        }
        stream_copy_to_stream($input, $output);
        fclose($input);
        fclose($output);

        return $path;
    }

    /** Lowers JPEG quality first, then dimensions, until the image fits the byte limit. */
    private function encodeWithinLimit(GdImage $image, Photo $photo): string
    {
        $longestSide = min($this->maxLongestSide, max(imagesx($image), imagesy($image)));
        $smallestSize = PHP_INT_MAX;

        for ($shrinkStep = 0; $shrinkStep <= self::MAX_SHRINK_STEPS; $shrinkStep++) {
            foreach (self::JPEG_QUALITIES as $quality) {
                $jpeg = $this->encode($image, $longestSide, $quality);
                if (strlen($jpeg) <= $this->maxImageBytes) {
                    return $jpeg;
                }
                $smallestSize = min($smallestSize, strlen($jpeg));
            }
            $longestSide = max(1, (int) floor($longestSide * self::SHRINK_FACTOR));
        }

        throw new ImageTooLargeForRecognitionException(
            "Rekognition copy of photo {$photo->id} is still {$smallestSize} bytes, over the {$this->maxImageBytes}-byte limit."
        );
    }

    private function encode(GdImage $image, int $longestSide, int $quality): string
    {
        $scale = min(1, $longestSide / max(imagesx($image), imagesy($image)));
        $scaled = imagescale($image, max(1, (int) round(imagesx($image) * $scale)), max(1, (int) round(imagesy($image) * $scale)), IMG_BICUBIC_FIXED);
        if (! $scaled instanceof GdImage) {
            throw new RuntimeException('Rekognition copy failed: image resize failed.');
        }

        try {
            ob_start();
            $isEncoded = imagejpeg($scaled, null, $quality);
            $jpeg = (string) ob_get_clean();
        } finally {
            imagedestroy($scaled);
        }
        if (! $isEncoded) {
            throw new RuntimeException('Rekognition copy failed: JPEG encoding failed.');
        }

        return $jpeg;
    }
}
