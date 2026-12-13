<?php

namespace App\Services;

use GdImage;

/** Applies a JPEG's EXIF orientation, because GD decodes pixels as stored and drops the tag when re-encoding. */
class JpegOrientation
{
    private const ROTATE_180 = 3;

    private const ROTATE_90_CLOCKWISE = 6;

    private const ROTATE_90_COUNTERCLOCKWISE = 8;

    /** Returns the image turned upright; frees the original when a rotated copy replaces it. */
    public function upright(GdImage $image, string $path): GdImage
    {
        $exif = function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $orientation = is_array($exif) ? ($exif['Orientation'] ?? 1) : 1;
        $rotated = match ($orientation) {
            self::ROTATE_180 => imagerotate($image, 180, 0),
            self::ROTATE_90_CLOCKWISE => imagerotate($image, -90, 0),
            self::ROTATE_90_COUNTERCLOCKWISE => imagerotate($image, 90, 0),
            default => $image,
        };
        if ($rotated !== $image) {
            imagedestroy($image);
        }

        return $rotated;
    }
}
