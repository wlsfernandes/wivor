<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The unsubscribe choice from the page form, or an RFC 8058 one-click POST from a mail client. */
class CrmUnsubscribeRequest extends FormRequest
{
    public const SCOPE_CAMPAIGN_CATEGORY = 'category';
    public const SCOPE_ALL = 'all';

    private const ONE_CLICK_VALUE = 'One-Click';

    /** The signed URL is the authorization: only the emailed link carries a valid signature. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scope' => ['nullable', Rule::in([self::SCOPE_CAMPAIGN_CATEGORY, self::SCOPE_ALL])],
            'List-Unsubscribe' => ['nullable', Rule::in([self::ONE_CLICK_VALUE])],
        ];
    }

    /** One-click and "Stop emails like this" both stop the campaign's category only. */
    public function wantsAllEmailsStopped(): bool
    {
        return $this->validated('scope') === self::SCOPE_ALL;
    }
}
