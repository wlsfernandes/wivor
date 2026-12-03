<?php

namespace App\Services;

use App\Mail\CrmCampaignMail;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Send one claimed recipient through the CRM mailer and record the outcome.
 * Retries go back to `pending` with a backoff, so they pass through the dispatcher's rate budget again.
 */
class CrmCampaignSender
{
    public const MAX_ATTEMPTS = 3;

    public const AMBIGUOUS_RESULT_ERROR = 'Unknown result — the email may have been delivered.';

    private const RETRY_JITTER_MAX_SECONDS = 60;

    private const LAST_ERROR_MAX_LENGTH = 500;

    private const SES_MESSAGE_ID_HEADER = 'X-SES-Message-ID';

    public function __construct(
        private readonly CrmAudienceBuilder $audienceBuilder,
        private readonly CrmCampaignRenderer $renderer,
        private readonly CrmDeliveryControl $deliveryControl,
        private readonly CrmSendFailureClassifier $failureClassifier,
    ) {
    }

    public function send(int $recipientId): void
    {
        $recipient = CrmCampaignRecipient::query()->with(['campaign', 'contact', 'event'])->find($recipientId);

        if ($recipient === null || $recipient->status !== CrmCampaignRecipient::STATUS_QUEUED) {
            return;
        }

        if ($recipient->campaign->status === CrmCampaign::STATUS_CANCELLED) {
            $this->moveRecipient($recipient, CrmCampaignRecipient::STATUS_QUEUED, CrmCampaignRecipient::STATUS_SKIPPED);

            return;
        }

        if ($recipient->campaign->status !== CrmCampaign::STATUS_SENDING || $this->deliveryControl->isPaused()) {
            $this->moveRecipient($recipient, CrmCampaignRecipient::STATUS_QUEUED, CrmCampaignRecipient::STATUS_PENDING);

            return;
        }

        if (! $this->audienceBuilder->isEligible($recipient->campaign, $recipient->crm_contact_id)) {
            $this->moveRecipient($recipient, CrmCampaignRecipient::STATUS_QUEUED, CrmCampaignRecipient::STATUS_SKIPPED);

            return;
        }

        if (! $this->claimForSending($recipient)) {
            return;
        }

        $this->deliver($recipient);
    }

    /** Atomic, so two jobs for one recipient can never both reach SES. */
    private function claimForSending(CrmCampaignRecipient $recipient): bool
    {
        $claimedRows = CrmCampaignRecipient::query()
            ->whereKey($recipient->id)
            ->where('status', CrmCampaignRecipient::STATUS_QUEUED)
            ->update(['status' => CrmCampaignRecipient::STATUS_SENDING, 'updated_at' => now()]);

        return $claimedRows === 1;
    }

    private function deliver(CrmCampaignRecipient $recipient): void
    {
        try {
            $unsubscribeUrl = URL::signedRoute('crm.unsubscribe', ['recipient' => $recipient->id]);
            $email = $this->renderer->render($recipient->campaign, CrmRecipientValues::forContact($recipient->contact, $recipient->event), $unsubscribeUrl);
            $sentMessage = Mail::mailer(config('crm.mailer'))
                ->to($recipient->contact->email_original)
                ->send(new CrmCampaignMail($email, $this->listHeaders($unsubscribeUrl)));
        } catch (Throwable $failure) {
            $this->handleFailure($recipient, $failure);

            return;
        }

        $recipient->forceFill([
            'status' => CrmCampaignRecipient::STATUS_SENT,
            'sent_at' => now(),
            'provider_message_id' => $sentMessage?->getOriginalMessage()->getHeaders()->get(self::SES_MESSAGE_ID_HEADER)?->getBodyAsString(),
            'next_attempt_at' => null,
            'last_error' => null,
        ])->save();
    }

    /** @return array<string, string> */
    private function listHeaders(string $unsubscribeUrl): array
    {
        return [
            'List-Unsubscribe' => "<{$unsubscribeUrl}>",
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            'X-SES-CONFIGURATION-SET' => (string) config('crm.ses.configuration_set'),
        ];
    }

    private function handleFailure(CrmCampaignRecipient $recipient, Throwable $failure): void
    {
        $failureKind = $this->failureClassifier->classify($failure);
        $awsErrorCode = $this->failureClassifier->awsErrorCode($failure);
        $errorLabel = $awsErrorCode ?? class_basename($failure);

        match ($failureKind) {
            CrmSendFailure::Retry => $this->scheduleRetry($recipient, $errorLabel),
            CrmSendFailure::PauseSending => $this->pauseSending($recipient, $errorLabel),
            CrmSendFailure::Reject => $this->markFailed($recipient, "{$errorLabel}: rejected by Amazon SES."),
            CrmSendFailure::Ambiguous => $this->markFailed($recipient, self::AMBIGUOUS_RESULT_ERROR),
            CrmSendFailure::Unexpected => $this->markFailed($recipient, "{$errorLabel}: unexpected error."),
        };

        // Never log the exception message: SES and Symfony put the recipient address in it.
        $context = [
            'event' => 'crm.campaign.send_failed',
            'crm_campaign_id' => $recipient->crm_campaign_id,
            'crm_campaign_recipient_id' => $recipient->id,
            'failure_kind' => $failureKind->value,
            'aws_error_code' => $awsErrorCode,
            'exception_class' => $failure::class,
        ];

        $failureKind === CrmSendFailure::Unexpected
            ? Log::error('CRM campaign email failed unexpectedly.', $context)
            : Log::warning('CRM campaign email failed.', $context);
    }

    private function scheduleRetry(CrmCampaignRecipient $recipient, string $errorLabel): void
    {
        $attemptCount = $recipient->attempt_count + 1;

        if ($attemptCount >= self::MAX_ATTEMPTS) {
            $recipient->attempt_count = $attemptCount;
            $this->markFailed($recipient, "{$errorLabel}: temporary error, gave up after ".self::MAX_ATTEMPTS.' attempts.');

            return;
        }

        $recipient->forceFill([
            'status' => CrmCampaignRecipient::STATUS_PENDING,
            'attempt_count' => $attemptCount,
            'next_attempt_at' => now()->addMinutes(2 ** $attemptCount)->addSeconds(random_int(0, self::RETRY_JITTER_MAX_SECONDS)),
            'last_error' => "{$errorLabel}: temporary error, will retry.",
        ])->save();
    }

    /** The problem affects every email, so stop all CRM sending; this recipient goes back unharmed. */
    private function pauseSending(CrmCampaignRecipient $recipient, string $errorLabel): void
    {
        $this->deliveryControl->pause("Amazon SES error {$errorLabel} while sending campaign #{$recipient->crm_campaign_id}.");
        $this->moveRecipient($recipient, CrmCampaignRecipient::STATUS_SENDING, CrmCampaignRecipient::STATUS_PENDING);
    }

    private function markFailed(CrmCampaignRecipient $recipient, string $lastError): void
    {
        $recipient->forceFill([
            'status' => CrmCampaignRecipient::STATUS_FAILED,
            'next_attempt_at' => null,
            'last_error' => Str::limit($lastError, self::LAST_ERROR_MAX_LENGTH - 3),
        ])->save();
    }

    /** Conditional, so a stale job never overwrites a status another job has already moved on (for example `sent`). */
    private function moveRecipient(CrmCampaignRecipient $recipient, string $fromStatus, string $toStatus): void
    {
        CrmCampaignRecipient::query()
            ->whereKey($recipient->id)
            ->where('status', $fromStatus)
            ->update(['status' => $toStatus, 'updated_at' => now()]);
    }
}
