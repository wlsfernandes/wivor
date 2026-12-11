<?php

namespace Tests\Feature;

use App\Jobs\SendCrmCampaignEmail;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmContactConsent;
use App\Models\CrmDeliveryState;
use App\Models\CrmSuppression;
use App\Services\CrmCampaignSender;
use App\Services\CrmDeliveryControl;
use Aws\Exception\CredentialsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\Support\FakeSesTransport;
use Tests\TestCase;

class SendCrmCampaignEmailTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    private const CURL_COULDNT_CONNECT = 7;
    private const CURL_OPERATION_TIMEDOUT = 28;

    private FakeSesTransport $fakeSes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSes = $this->useFakeSesMailer();
    }

    public function test_sends_through_the_crm_mailer_with_unsubscribe_link_and_list_headers(): void
    {
        $recipient = $this->queuedRecipient();

        SendCrmCampaignEmail::dispatchSync($recipient->id);

        $this->assertCount(1, $this->fakeSes->sentEmails);
        $email = $this->fakeSes->sentEmails[0];
        $headers = $email->getHeaders();
        $this->assertSame('ana@example.com', $email->getTo()[0]->getAddress());
        $this->assertStringContainsString("/crm/unsubscribe/{$recipient->id}?signature=", $headers->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')->getBodyAsString());
        $this->assertSame('wivor-crm', $headers->get('X-SES-CONFIGURATION-SET')->getBodyAsString());
        $this->assertStringContainsString("/crm/unsubscribe/{$recipient->id}?signature=", $email->getHtmlBody());
        $this->assertSame(0, $this->defaultMailerMessageCount());
    }

    public function test_successful_send_stores_the_ses_message_id_and_time(): void
    {
        $this->travelTo(now()->startOfSecond());
        $recipient = $this->queuedRecipient();

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_SENT, $recipient->status);
        $this->assertSame('fake-ses-0001', $recipient->provider_message_id);
        $this->assertSame(now()->toDateTimeString(), $recipient->sent_at->toDateTimeString());
    }

    public function test_contact_suppressed_after_scheduling_is_skipped(): void
    {
        $recipient = $this->queuedRecipient();
        CrmSuppression::create(['email_normalized' => 'ana@example.com', 'reason' => CrmSuppression::REASON_UNSUBSCRIBE, 'category' => CrmContactConsent::CATEGORY_OPERATIONAL]);

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_SKIPPED, $recipient->refresh()->status);
        $this->assertSame([], $this->fakeSes->sentEmails);
    }

    public function test_paused_campaign_returns_the_recipient_to_pending(): void
    {
        $recipient = $this->queuedRecipient(CrmCampaign::STATUS_PAUSED);

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->refresh()->status);
        $this->assertSame(0, $recipient->attempt_count);
        $this->assertSame([], $this->fakeSes->sentEmails);
    }

    public function test_paused_crm_sending_returns_the_recipient_to_pending(): void
    {
        $recipient = $this->queuedRecipient();
        app(CrmDeliveryControl::class)->pause('Test pause.');

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->refresh()->status);
        $this->assertSame([], $this->fakeSes->sentEmails);
    }

    public function test_cancelled_campaign_skips_the_recipient(): void
    {
        $recipient = $this->queuedRecipient(CrmCampaign::STATUS_CANCELLED);

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_SKIPPED, $recipient->refresh()->status);
        $this->assertSame([], $this->fakeSes->sentEmails);
    }

    public function test_job_does_nothing_when_the_recipient_is_gone_or_no_longer_queued(): void
    {
        $sentRecipient = $this->queuedRecipient(attributes: ['status' => CrmCampaignRecipient::STATUS_SENT]);
        $deletedRecipient = $this->campaignRecipient($sentRecipient->campaign, 'gone@example.com', ['status' => CrmCampaignRecipient::STATUS_QUEUED]);
        $deletedRecipient->contact->delete();

        app(CrmCampaignSender::class)->send($sentRecipient->id);
        app(CrmCampaignSender::class)->send($deletedRecipient->id);

        $this->assertSame([], $this->fakeSes->sentEmails);
        $this->assertSame(CrmCampaignRecipient::STATUS_SENT, $sentRecipient->refresh()->status);
    }

    public function test_recipient_already_claimed_by_another_job_is_not_sent_again(): void
    {
        $recipient = $this->queuedRecipient(attributes: ['status' => CrmCampaignRecipient::STATUS_SENDING]);

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame([], $this->fakeSes->sentEmails);
        $this->assertSame(CrmCampaignRecipient::STATUS_SENDING, $recipient->refresh()->status);
    }

    public function test_stale_job_does_not_reopen_a_recipient_another_job_already_sent(): void
    {
        $recipient = $this->queuedRecipient();
        // Another job sends this recipient between this job's read and its pause check.
        $this->app->instance(CrmDeliveryControl::class, new class($recipient->id) extends CrmDeliveryControl {
            public function __construct(private readonly int $recipientId)
            {
            }

            public function isPaused(): bool
            {
                CrmCampaignRecipient::query()->whereKey($this->recipientId)->update(['status' => CrmCampaignRecipient::STATUS_SENT]);

                return true;
            }
        });

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_SENT, $recipient->refresh()->status);
        $this->assertSame([], $this->fakeSes->sentEmails);
    }

    public function test_throttling_schedules_a_retry_with_backoff(): void
    {
        $this->travelTo(now()->startOfSecond());
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure('Throttling', 'Maximum sending rate exceeded.'));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->status);
        $this->assertSame(1, $recipient->attempt_count);
        $this->assertTrue($recipient->next_attempt_at->between(now()->addMinutes(2), now()->addMinutes(3)));
        $this->assertSame('Throttling: temporary error, will retry.', $recipient->last_error);
    }

    public function test_third_temporary_failure_marks_the_recipient_failed(): void
    {
        $recipient = $this->queuedRecipient(attributes: ['attempt_count' => 2]);
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure('Throttling', 'Maximum sending rate exceeded.'));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_FAILED, $recipient->status);
        $this->assertSame(3, $recipient->attempt_count);
        $this->assertNull($recipient->next_attempt_at);
    }

    public function test_connection_refused_before_sending_is_retried(): void
    {
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::connectionFailure(self::CURL_COULDNT_CONNECT));

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->refresh()->status);
        $this->assertSame(1, $recipient->attempt_count);
    }

    public function test_rejected_message_fails_without_retry(): void
    {
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure('MessageRejected'));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_FAILED, $recipient->status);
        $this->assertSame(0, $recipient->attempt_count);
        $this->assertSame('MessageRejected: rejected by Amazon SES.', $recipient->last_error);
    }

    public function test_access_denied_pauses_crm_sending_without_counting_an_attempt(): void
    {
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure('AccessDenied'));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->status);
        $this->assertSame(0, $recipient->attempt_count);
        $this->assertTrue(CrmDeliveryState::current()->is_paused);
        $this->assertStringContainsString('AccessDenied', CrmDeliveryState::current()->pause_reason);
    }

    public function test_missing_aws_credentials_pause_crm_sending_without_counting_an_attempt(): void
    {
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(new CredentialsException('Error retrieving credentials from the instance profile metadata service.'));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->status);
        $this->assertSame(0, $recipient->attempt_count);
        $this->assertTrue(CrmDeliveryState::current()->is_paused);
        $this->assertStringContainsString('CredentialsException', CrmDeliveryState::current()->pause_reason);
    }

    public function test_unverified_identity_pauses_crm_sending_instead_of_failing_the_recipient(): void
    {
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure(
            'MessageRejected',
            'Email address is not verified. The following identities failed the check in region US-EAST-1: person@example.com'
        ));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->status);
        $this->assertSame(0, $recipient->attempt_count);
        $this->assertTrue(CrmDeliveryState::current()->is_paused);
        $this->assertStringNotContainsString('person@example.com', CrmDeliveryState::current()->pause_reason);
    }

    public function test_timeout_after_sending_fails_without_retry(): void
    {
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::connectionFailure(self::CURL_OPERATION_TIMEDOUT));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_FAILED, $recipient->status);
        $this->assertSame(CrmCampaignSender::AMBIGUOUS_RESULT_ERROR, $recipient->last_error);
    }

    public function test_failure_details_never_include_the_email_address(): void
    {
        $loggedLines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$loggedLines): void {
            $loggedLines[] = $logged->message.' '.json_encode($logged->context);
        });
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure(
            'MessageRejected',
            'Email address is not verified. The following identities failed the check in region US-EAST-1: ana@example.com'
        ));

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertStringNotContainsString('ana@example.com', (string) $recipient->refresh()->last_error);
        $this->assertNotEmpty($loggedLines);
        foreach ($loggedLines as $loggedLine) {
            $this->assertStringNotContainsString('ana@example.com', $loggedLine);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function queuedRecipient(string $campaignStatus = CrmCampaign::STATUS_SENDING, array $attributes = []): CrmCampaignRecipient
    {
        return $this->campaignRecipient(
            $this->campaignInStatus($campaignStatus),
            'ana@example.com',
            array_merge(['status' => CrmCampaignRecipient::STATUS_QUEUED], $attributes)
        );
    }
}
