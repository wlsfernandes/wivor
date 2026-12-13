<?php

namespace App\Exceptions;

use RuntimeException;

/** Raised when a photo cannot be reduced below Rekognition's image byte limit; retrying will not help. */
class ImageTooLargeForRecognitionException extends RuntimeException
{
}
