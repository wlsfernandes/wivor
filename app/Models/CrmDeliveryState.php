<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The single row that switches all CRM sending on or off.
 *
 * @property int $id
 * @property bool $is_paused
 * @property string|null $pause_reason
 * @property \Illuminate\Support\Carbon|null $paused_at
 * @property int|null $resumed_by
 * @property \Illuminate\Support\Carbon|null $resumed_at
 */
class CrmDeliveryState extends Model
{
    public const SINGLETON_ID = 1;

    protected $table = 'crm_delivery_state';

    /** @var array<string, string> */
    protected $casts = [
        'is_paused' => 'boolean',
        'paused_at' => 'datetime',
        'resumed_at' => 'datetime',
    ];

    public static function current(): self
    {
        return self::query()->findOrFail(self::SINGLETON_ID);
    }

    public function resumedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resumed_by');
    }
}
