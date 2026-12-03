<?php

namespace Tests\Feature;

use App\Jobs\ProcessSesNotification;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmDeliveryState;
use App\Models\CrmSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\Support\SignsSnsMessages;
use Tests\TestCase;

class CrmSesNotificationTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;
    use SignsSnsMessages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trustTestSnsCertificate();
        Http::fake();
    }

    public function test_message_with_an_invalid_signature_is_forbidden(): void
    {
        $message = $this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com'));
        $message['Message'] = json_encode($this->bounceEvent('msg-1', 'someone-else@example.com'));

        $this->postSnsMessage($message)->assertForbidden();

        $this->assertDatabaseCount('crm_suppressions', 0);
    }

    public function test_message_from_another_topic_is_forbidden(): void
    {
        $message = $this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com'), ['TopicArn' => 'arn:aws:sns:us-east-1:123456789012:someone-else']);

        $this->postSnsMessage($message)->assertForbidden();

        $this->assertDatabaseCount('crm_suppressions', 0);
    }

    public function test_body_that_is_not_an_sns_message_is_rejected(): void
    {
        $this->call('POST', route('crm.ses.notifications'), [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'not json')->assertBadRequest();
    }

    public function test_subscription_confirmation_visits_the_subscribe_url_once(): void
    {
        $subscribeUrl = 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=abc';

        $this->postSnsMessage($this->signedSnsMessage([
            'Type' => 'SubscriptionConfirmation', 'Message' => 'Confirm', 'Token' => 'abc', 'SubscribeURL' => $subscribeUrl,
        ]))->assertNoContent();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === $subscribeUrl);
    }

    public function test_subscription_confirmation_outside_sns_is_not_visited(): void
    {
        $this->postSnsMessage($this->signedSnsMessage([
            'Type' => 'SubscriptionConfirmation', 'Message' => 'Confirm', 'Token' => 'abc', 'SubscribeURL' => 'https://attacker.example.com/confirm',
        ]))->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_permanent_bounce_suppresses_every_category_and_marks_the_recipient(): void
    {
        $recipient = $this->sentRecipient($this->campaignInStatus(CrmCampaign::STATUS_SENDING), 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->bounceEvent('msg-1', 'Ana@Example.com')))->assertNoContent();

        $suppression = CrmSuppression::sole();
        $this->assertSame('ana@example.com', $suppression->email_normalized);
        $this->assertSame(CrmSuppression::REASON_BOUNCE, $suppression->reason);
        $this->assertSame(CrmSuppression::CATEGORY_ALL, $suppression->category);
        $this->assertSame(CrmCampaignRecipient::STATUS_BOUNCED, $recipient->refresh()->status);
    }

    public function test_queued_payload_keeps_only_what_the_handler_reads(): void
    {
        Queue::fake();
        $event = $this->bounceEvent('msg-1', 'ana@example.com');
        $event['mail'] += [
            'destination' => ['ana@example.com'],
            'commonHeaders' => ['to' => ['ana@example.com'], 'subject' => 'Your photos are live'],
            'headers' => [['name' => 'List-Unsubscribe', 'value' => '<https://wivor.test/unsubscribe/1?signature=abc>']],
        ];
        $event['bounce']['feedbackId'] = 'feedback-1';
        $event['bounce']['bouncedRecipients'][0]['diagnosticCode'] = 'smtp; 550 mailbox full';

        $this->postSnsMessage($this->sesNotification($event))->assertNoContent();

        Queue::assertPushed(ProcessSesNotification::class, function (ProcessSesNotification $job): bool {
            $this->assertSame([
                'eventType' => 'Bounce',
                'mail' => ['messageId' => 'msg-1'],
                'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => 'ana@example.com']]],
            ], $job->sesEvent);

            return true;
        });
    }

    public function test_transient_bounce_changes_nothing(): void
    {
        $recipient = $this->sentRecipient($this->campaignInStatus(CrmCampaign::STATUS_SENDING), 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com', 'Transient')))->assertNoContent();

        $this->assertDatabaseCount('crm_suppressions', 0);
        $this->assertSame(CrmCampaignRecipient::STATUS_SENT, $recipient->refresh()->status);
    }

    public function test_complaint_suppresses_every_category_and_marks_the_recipient(): void
    {
        $recipient = $this->sentRecipient($this->campaignInStatus(CrmCampaign::STATUS_SENDING), 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->complaintEvent('msg-1', 'ana@example.com')))->assertNoContent();

        $suppression = CrmSuppression::sole();
        $this->assertSame(CrmSuppression::REASON_COMPLAINT, $suppression->reason);
        $this->assertSame(CrmSuppression::CATEGORY_ALL, $suppression->category);
        $this->assertSame(CrmCampaignRecipient::STATUS_COMPLAINED, $recipient->refresh()->status);
    }

    public function test_duplicate_notification_is_harmless(): void
    {
        $recipient = $this->sentRecipient($this->campaignInStatus(CrmCampaign::STATUS_SENDING), 'ana@example.com', 'msg-1');
        $notification = $this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com'));

        $this->postSnsMessage($notification)->assertNoContent();
        $this->postSnsMessage($notification)->assertNoContent();

        $this->assertDatabaseCount('crm_suppressions', 1);
        $this->assertSame(CrmCampaignRecipient::STATUS_BOUNCED, $recipient->refresh()->status);
    }

    public function test_bounce_for_an_unknown_message_still_suppresses_the_address(): void
    {
        $this->postSnsMessage($this->sesNotification($this->bounceEvent('unknown-message', 'ghost@example.com')))->assertNoContent();

        $this->assertSame('ghost@example.com', CrmSuppression::sole()->email_normalized);
    }

    public function test_bounce_rate_above_the_limit_pauses_sending(): void
    {
        config(['crm.pause_minimum_sent' => 4]);
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        foreach (range(1, 3) as $number) {
            $this->sentRecipient($campaign, "ok{$number}@example.com", "ok-{$number}");
        }
        $this->sentRecipient($campaign, 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com')))->assertNoContent();

        $state = CrmDeliveryState::current();
        $this->assertTrue($state->is_paused);
        $this->assertStringContainsString('bounce rate', $state->pause_reason);
        $this->assertStringContainsString("#{$campaign->id}", $state->pause_reason);
    }

    public function test_complaint_rate_above_the_limit_pauses_sending(): void
    {
        config(['crm.pause_minimum_sent' => 4]);
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        foreach (range(1, 3) as $number) {
            $this->sentRecipient($campaign, "ok{$number}@example.com", "ok-{$number}");
        }
        $this->sentRecipient($campaign, 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->complaintEvent('msg-1', 'ana@example.com')))->assertNoContent();

        $this->assertStringContainsString('complaint rate', CrmDeliveryState::current()->pause_reason);
    }

    public function test_rates_are_not_checked_below_the_minimum_sent(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->sentRecipient($campaign, 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com')))->assertNoContent();

        $this->assertFalse(CrmDeliveryState::current()->is_paused);
    }

    private function sentRecipient(CrmCampaign $campaign, string $email, string $messageId): CrmCampaignRecipient
    {
        return $this->campaignRecipient($campaign, $email, [
            'status' => CrmCampaignRecipient::STATUS_SENT,
            'sent_at' => now(),
            'provider_message_id' => $messageId,
        ]);
    }

    /** @return array<string, mixed> */
    private function bounceEvent(string $messageId, string $email, string $bounceType = 'Permanent'): array
    {
        return [
            'eventType' => 'Bounce',
            'mail' => ['messageId' => $messageId],
            'bounce' => ['bounceType' => $bounceType, 'bouncedRecipients' => [['emailAddress' => $email]]],
        ];
    }

    /** @return array<string, mixed> */
    private function complaintEvent(string $messageId, string $email): array
    {
        return [
            'eventType' => 'Complaint',
            'mail' => ['messageId' => $messageId],
            'complaint' => ['complainedRecipients' => [['emailAddress' => $email]]],
        ];
    }
}
