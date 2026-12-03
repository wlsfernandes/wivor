<?php

namespace App\Services;

use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;

/** Delivery numbers for one campaign: recipients per status, and bounce and complaint rates over emails SES accepted. */
class CrmCampaignDeliveryReport
{
    /** @return array<string, int> */
    public function statusCounts(CrmCampaign $campaign): array
    {
        $countsByStatus = $campaign->recipients()
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total)
            ->all();

        return array_merge(array_fill_keys(CrmCampaignRecipient::STATUSES, 0), $countsByStatus);
    }

    /** @return array{sent: int, bounceRate: float, complaintRate: float} */
    public function rates(CrmCampaign $campaign): array
    {
        // Bounced and complained recipients were accepted by SES first, so they keep sent_at.
        $sentCount = $campaign->recipients()->whereNotNull('sent_at')->count();
        $statusCounts = $this->statusCounts($campaign);

        return [
            'sent' => $sentCount,
            'bounceRate' => $sentCount === 0 ? 0.0 : (float) ($statusCounts[CrmCampaignRecipient::STATUS_BOUNCED] / $sentCount),
            'complaintRate' => $sentCount === 0 ? 0.0 : (float) ($statusCounts[CrmCampaignRecipient::STATUS_COMPLAINED] / $sentCount),
        ];
    }
}
