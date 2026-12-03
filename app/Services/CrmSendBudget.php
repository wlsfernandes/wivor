<?php

namespace App\Services;

use App\Models\CrmCampaignRecipient;

/**
 * How many CRM emails may be claimed now, across all campaigns: one minute of sending at the
 * configured rate, never past the rolling 24-hour limit. Recipients already queued or being sent count against
 * both, so jobs never pile up while a worker is down.
 */
class CrmSendBudget
{
    private const SECONDS_PER_MINUTE = 60;

    public function available(): int
    {
        $queuedCount = $this->queuedCount();
        $perMinute = (int) floor(self::SECONDS_PER_MINUTE * $this->ratePerSecond());

        return max(0, min(
            $perMinute - $queuedCount,
            $this->dailyLimit() - $this->sentInLastDay() - $queuedCount
        ));
    }

    public function sentInLastDay(): int
    {
        return CrmCampaignRecipient::query()->where('sent_at', '>=', now()->subDay())->count();
    }

    /** Recipients claimed by the dispatcher or by a send job: queued plus sending. */
    public function queuedCount(): int
    {
        return CrmCampaignRecipient::query()
            ->whereIn('status', [CrmCampaignRecipient::STATUS_QUEUED, CrmCampaignRecipient::STATUS_SENDING])
            ->count();
    }

    public function ratePerSecond(): float
    {
        return max(0.0, (float) config('crm.send_rate_per_second'));
    }

    public function dailyLimit(): int
    {
        return (int) config('crm.daily_limit');
    }
}
