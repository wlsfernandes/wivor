<?php

namespace App\Services;

use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmSuppression;
use Illuminate\Support\Facades\Log;

/**
 * Apply one SES event from the CRM configuration set. Permanent bounces and complaints block the
 * address for every category; the recipient is marked; the campaign's rates may pause sending.
 */
class CrmSesNotificationHandler
{
    private const EVENT_BOUNCE = 'Bounce';
    private const EVENT_COMPLAINT = 'Complaint';
    private const PERMANENT_BOUNCE = 'Permanent';

    public function __construct(
        private readonly CrmSuppressionRecorder $suppressionRecorder,
        private readonly CrmDeliveryControl $deliveryControl,
        private readonly CrmCampaignDeliveryReport $deliveryReport,
    ) {
    }

    /** @param array<string, mixed> $sesEvent the decoded SES event JSON from the SNS Message field */
    public function handle(array $sesEvent): void
    {
        // Configuration-set event publishing uses eventType; identity notifications use notificationType.
        $eventType = $sesEvent['eventType'] ?? $sesEvent['notificationType'] ?? null;
        $recipient = $this->recipientFor($sesEvent['mail']['messageId'] ?? null);

        match ($eventType) {
            self::EVENT_BOUNCE => $this->handleBounce($sesEvent['bounce'] ?? [], $recipient),
            self::EVENT_COMPLAINT => $this->handleComplaint($sesEvent['complaint'] ?? [], $recipient),
            default => Log::info('SES notification ignored.', ['event' => 'crm.ses.ignored', 'ses_event_type' => $eventType]),
        };
    }

    /** @param array<string, mixed> $bounce */
    private function handleBounce(array $bounce, ?CrmCampaignRecipient $recipient): void
    {
        $bounceType = $bounce['bounceType'] ?? null;

        if ($bounceType !== self::PERMANENT_BOUNCE) {
            Log::info('SES temporary bounce.', ['event' => 'crm.ses.temporary_bounce', 'bounce_type' => $bounceType, 'crm_campaign_recipient_id' => $recipient?->id]);

            return;
        }

        $this->suppress($bounce['bouncedRecipients'] ?? [], CrmSuppression::REASON_BOUNCE);
        $this->markRecipient($recipient, CrmCampaignRecipient::STATUS_BOUNCED);
    }

    /** @param array<string, mixed> $complaint */
    private function handleComplaint(array $complaint, ?CrmCampaignRecipient $recipient): void
    {
        $this->suppress($complaint['complainedRecipients'] ?? [], CrmSuppression::REASON_COMPLAINT);
        $this->markRecipient($recipient, CrmCampaignRecipient::STATUS_COMPLAINED);
    }

    /** @param list<array{emailAddress?: string}> $affectedRecipients */
    private function suppress(array $affectedRecipients, string $reason): void
    {
        foreach ($affectedRecipients as $affectedRecipient) {
            if (filled($affectedRecipient['emailAddress'] ?? null)) {
                $this->suppressionRecorder->record($affectedRecipient['emailAddress'], $reason, CrmSuppression::CATEGORY_ALL);
            }
        }
    }

    /** Only a sent recipient changes, so a repeated notification changes nothing twice. */
    private function markRecipient(?CrmCampaignRecipient $recipient, string $status): void
    {
        if ($recipient === null) {
            return;
        }

        $changedRows = CrmCampaignRecipient::query()
            ->whereKey($recipient->id)
            ->where('status', CrmCampaignRecipient::STATUS_SENT)
            ->update(['status' => $status, 'updated_at' => now()]);

        if ($changedRows === 0) {
            return;
        }

        Log::info('CRM recipient marked from SES notification.', [
            'event' => 'crm.ses.recipient_marked',
            'crm_campaign_id' => $recipient->crm_campaign_id,
            'crm_campaign_recipient_id' => $recipient->id,
            'status' => $status,
        ]);

        $this->pauseIfRatesTooHigh($recipient->campaign);
    }

    private function pauseIfRatesTooHigh(CrmCampaign $campaign): void
    {
        $rates = $this->deliveryReport->rates($campaign);

        if ($rates['sent'] < (int) config('crm.pause_minimum_sent')) {
            return;
        }

        if ($rates['bounceRate'] > (float) config('crm.pause_bounce_rate')) {
            $this->deliveryControl->pause($this->rateReason($campaign, 'bounce rate', $rates['bounceRate'], (float) config('crm.pause_bounce_rate')));

            return;
        }

        if ($rates['complaintRate'] > (float) config('crm.pause_complaint_rate')) {
            $this->deliveryControl->pause($this->rateReason($campaign, 'complaint rate', $rates['complaintRate'], (float) config('crm.pause_complaint_rate')));
        }
    }

    private function rateReason(CrmCampaign $campaign, string $rateName, float $rate, float $limit): string
    {
        return sprintf('Campaign #%d "%s" %s is %.2f%%, above the %.2f%% limit.', $campaign->id, $campaign->title, $rateName, $rate * 100, $limit * 100);
    }

    private function recipientFor(?string $messageId): ?CrmCampaignRecipient
    {
        return $messageId === null
            ? null
            : CrmCampaignRecipient::query()->with('campaign')->where('provider_message_id', $messageId)->first();
    }
}
