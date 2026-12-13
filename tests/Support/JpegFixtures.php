<?php

namespace Tests\Support;

/** Writes small JPEG files for image tests, optionally with an EXIF orientation tag. */
trait JpegFixtures
{
    private const EXIF_ORIENTATION_TAG = 0x0112;

    private const EXIF_TYPE_SHORT = 3;

    /** @var list<string> */
    private array $jpegFixturePaths = [];

    protected function tearDown(): void
    {
        foreach ($this->jpegFixturePaths as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    private function jpegFile(int $width, int $height, ?int $orientation = null, int $quality = 90): string
    {
        $path = tempnam(sys_get_temp_dir(), 'wivor-test-jpeg-');
        $this->jpegFixturePaths[] = $path;
        file_put_contents($path, $this->jpegBytes($width, $height, $orientation, $quality));

        return $path;
    }

    /** Noise instead of a flat colour, so JPEG size grows with pixel count like a real photo. */
    private function jpegBytes(int $width, int $height, ?int $orientation = null, int $quality = 90): string
    {
        $image = imagecreatetruecolor($width, $height);
        mt_srand(1);
        for ($y = 0; $y < $height; $y += 4) {
            for ($x = 0; $x < $width; $x += 4) {
                imagefilledrectangle($image, $x, $y, $x + 3, $y + 3, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagejpeg($image, null, $quality);
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);

        if ($orientation === null) {
            return $jpeg;
        }

        // Minimal little-endian TIFF block with one IFD entry: the orientation tag.
        $tiff = "II\x2A\x00".pack('V', 8).pack('v', 1)
            .pack('vvVv', self::EXIF_ORIENTATION_TAG, self::EXIF_TYPE_SHORT, 1, $orientation)."\x00\x00"
            .pack('V', 0);
        $payload = "Exif\x00\x00".$tiff;
        $app1Segment = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

        return substr($jpeg, 0, 2).$app1Segment.substr($jpeg, 2);
    }
}
