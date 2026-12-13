<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** What the photographer's browser saw when its direct PUT to storage failed for the last time. */
class ReportUploadFailureRequest extends FormRequest
{
    public const MAX_ATTEMPTS = 3;

    private const MAX_HTTP_STATUS = 599;
    private const MAX_S3_ERROR_CODE_LENGTH = 64;

    /** The controller authorizes through PhotographerUploadAccess, like every other upload endpoint. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // 0 means the browser got no response: a network failure or a file it could not read.
            'http_status' => ['required', 'integer', 'between:0,'.self::MAX_HTTP_STATUS],
            's3_error_code' => ['nullable', 'string', 'max:'.self::MAX_S3_ERROR_CODE_LENGTH, 'regex:/^[A-Za-z]+$/'],
            'bytes_sent' => ['required', 'integer', 'min:0', 'max:'.config('photo_uploads.max_file_bytes')],
            'attempts' => ['required', 'integer', 'between:1,'.self::MAX_ATTEMPTS],
        ];
    }
}
