<?php

namespace Tests\Unit;

use App\Services\JpegOrientation;
use Tests\Support\JpegFixtures;
use Tests\TestCase;

class JpegOrientationTest extends TestCase
{
    use JpegFixtures;

    public function test_a_photo_taken_rotated_is_turned_upright(): void
    {
        $path = $this->jpegFile(width: 40, height: 20, orientation: 6);

        $upright = (new JpegOrientation)->upright(imagecreatefromjpeg($path), $path);

        $this->assertSame(20, imagesx($upright));
        $this->assertSame(40, imagesy($upright));
    }

    public function test_a_photo_without_orientation_data_is_left_as_it_is(): void
    {
        $path = $this->jpegFile(width: 40, height: 20);
        $image = imagecreatefromjpeg($path);

        $upright = (new JpegOrientation)->upright($image, $path);

        $this->assertSame($image, $upright);
    }
}
