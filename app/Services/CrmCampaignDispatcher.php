<?php

namespace App\Services;

use App\Jobs\SendCrmCampaignEmail;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One dispatcher run. Only the dispatcher claims recipients, and the scheduler runs one at a time,
 * so send jobs never compete for the budget.
 */
class CrmCampaignDispatcher
{
    /** A recipient queued this long has lost its job (for example, the worker died). */
    public const STALE_QUEUED_MINUTES = 30;

    public function __construct(
        private readonly CrmDeliveryControl $deliveryControl,
        private readonly CrmSendBudget $budget,
    ) {
    }

    /** @return array{released: int, started: int, claimed: int, completed: int} */
    public function dispatch(): array
    {
        if ($this->deliveryControl->isPaused()) {
            return ['released' => 0, 'started' => 0, 'claimed' => 0, 'completed' => 0];
        }

        $releasedCount = $this->releaseStaleRecipients();
        $startedCount = $this->startDueCampaigns();
        $claimedIds = $this->claimRecipients($this->budget->available());
        $this->queueSendJobs($claimedIds);

        return [
            'released' => $releasedCount,
            'started' => $startedCount,
            'claimed' => count($claimedIds),
            'completed' => $this->completeFinishedCampaigns(),
        ];
    }

    /** Return lost recipients to pending without counting an attempt; their old job, if it ever runs, does nothing. */
    private function releaseStaleRecipients(): int
    {
        return CrmCampaignRecipient::query()
            ->where('status', CrmCampaignRecipient::STATUS_QUEUED)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_QUEUED_MINUTES))
            ->update(['status' => CrmCampaignRecipient::STATUS_PENDING, 'updated_at' => now()]);
    }

    private function startDueCampaigns(): int
    {
        return CrmCampaign::query()
            ->where('status', CrmCampaign::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->update(['status' => CrmCampaign::STATUS_SENDING, 'updated_at' => now()]);
    }

    /** @return list<int> claimed recipient ids, oldest campaign first */
    private function claimRecipients(int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        return DB::transaction(function () use ($limit): array {
            $recipientIds = CrmCampaignRecipient::query()
                ->join('crm_campaigns', 'crm_campaigns.id', '=', 'crm_campaign_recipients.crm_campaign_id')
                ->where('crm_campaigns.status', CrmCampaign::STATUS_SENDING)
                ->where('crm_campaign_recipients.status', CrmCampaignRecipient::STATUS_PENDING)
                ->where(fn (Builder $due) => $due
                    ->whereNull('crm_campaign_recipients.next_attempt_at')
                    ->orWhere('crm_campaign_recipients.next_attempt_at', '<=', now()))
                ->orderBy('crm_campaigns.scheduled_at')
                ->orderBy('crm_campaigns.id')
                ->orderBy('crm_campaign_recipients.id')
                ->limit($limit)
                ->lockForUpdate()
                ->pluck('crm_campaign_recipients.id')
                ->all();

            if ($recipientIds !== []) {
                CrmCampaignRecipient::query()
                    ->whereKey($recipientIds)
                    ->update(['status' => CrmCampaignRecipient::STATUS_QUEUED, 'updated_at' => now()]);
            }

            return $recipientIds;
        });
    }

    /** @param list<int> $recipientIds */
    private function queueSendJobs(array $recipientIds): void
    {
        $ratePerSecond = $this->budget->ratePerSecond();

        foreach (array_values($recipientIds) as $position => $recipientId) {
            SendCrmCampaignEmail::dispatch($recipientId)->delay((int) floor($position / $ratePerSecond));
        }
    }

    private function completeFinishedCampaigns(): int
    {
        return CrmCampaign::query()
            ->where('status', CrmCampaign::STATUS_SENDING)
            ->whereDoesntHave('recipients', fn (Builder $unfinished) => $unfinished
                ->whereIn('status', [CrmCampaignRecipient::STATUS_PENDING, CrmCampaignRecipient::STATUS_QUEUED]))
            ->update(['status' => CrmCampaign::STATUS_COMPLETED, 'updated_at' => now()]);
    }
}
