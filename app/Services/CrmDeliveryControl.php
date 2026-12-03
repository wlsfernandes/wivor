<?php

namespace App\Services;

use App\Models\CrmDeliveryState;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pause and resume all CRM sending. Nothing resumes by itself; an administrator must resume.
 */
class CrmDeliveryControl
{
    private const PAUSE_REASON_MAX_LENGTH = 500;

    public function isPaused(): bool
    {
        return CrmDeliveryState::current()->is_paused;
    }

    /** Pause sending; keeps the first reason when sending is already paused. Returns whether this call paused it. */
    public function pause(string $reason): bool
    {
        $reason = Str::limit($reason, self::PAUSE_REASON_MAX_LENGTH - 3);

        $pausedRows = CrmDeliveryState::query()
            ->whereKey(CrmDeliveryState::SINGLETON_ID)
            ->where('is_paused', false)
            ->update(['is_paused' => true, 'pause_reason' => $reason, 'paused_at' => now(), 'updated_at' => now()]);

        if ($pausedRows === 0) {
            return false;
        }

        Log::warning('CRM sending paused.', ['event' => 'crm.delivery.paused', 'reason' => $reason]);

        return true;
    }

    public function resume(User $administrator): void
    {
        CrmDeliveryState::query()
            ->whereKey(CrmDeliveryState::SINGLETON_ID)
            ->update(['is_paused' => false, 'resumed_by' => $administrator->id, 'resumed_at' => now(), 'updated_at' => now()]);

        Log::info('CRM sending resumed.', ['event' => 'crm.delivery.resumed', 'user_id' => $administrator->id]);
    }
}
