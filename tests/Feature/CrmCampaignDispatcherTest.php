<?php

namespace Tests\Feature;

use App\Jobs\SendCrmCampaignEmail;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Services\CrmCampaignDispatcher;
use App\Services\CrmCampaignSender;
use App\Services\CrmDeliveryControl;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmCampaignDispatcherTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(now()->startOfMinute());
        config(['crm.send_rate_per_second' => 1, 'crm.daily_limit' => 2000]);
    }

    public function test_due_campaign_starts_sending_and_future_campaign_waits(): void
    {
        $due = $this->campaignInStatus(CrmCampaign::STATUS_SCHEDULED);
        $this->campaignRecipient($due, 'due@example.com');
        $future = $this->campaignInStatus(CrmCampaign::STATUS_SCHEDULED);
        $future->forceFill(['scheduled_at' => now()->addMinute()])->save();

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaign::STATUS_SENDING, $due->refresh()->status);
        $this->assertSame(CrmCampaign::STATUS_SCHEDULED, $future->refresh()->status);
    }

    public function test_claims_one_minute_of_sending_at_the_configured_rate(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->pendingRecipients($campaign, 70);

        $result = app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(60, $result['claimed']);
        $this->assertSame(60, $campaign->recipients()->where('status', CrmCampaignRecipient::STATUS_QUEUED)->count());
        Queue::assertPushed(SendCrmCampaignEmail::class, 60);
    }

    public function test_jobs_are_spread_over_the_minute_on_the_crm_queue(): void
    {
        config(['crm.send_rate_per_second' => 2]);
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->pendingRecipients($campaign, 5);

        app(CrmCampaignDispatcher::class)->dispatch();

        $delays = [];
        Queue::assertPushed(SendCrmCampaignEmail::class, function (SendCrmCampaignEmail $job) use (&$delays): bool {
            $delays[] = $job->delay;

            return $job->queue === SendCrmCampaignEmail::QUEUE;
        });
        $this->assertSame([0, 0, 1, 1, 2], $delays);
    }

    public function test_rolling_daily_limit_caps_the_claim(): void
    {
        config(['crm.daily_limit' => 10]);
        $earlierCampaign = $this->campaignInStatus(CrmCampaign::STATUS_COMPLETED);
        foreach (range(1, 7) as $number) {
            $this->campaignRecipient($earlierCampaign, "earlier{$number}@example.com", ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()->subHours(23)]);
        }
        $this->campaignRecipient($earlierCampaign, 'old@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()->subHours(25)]);
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->pendingRecipients($campaign, 5);

        $result = app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(3, $result['claimed']);
    }

    public function test_recipients_already_queued_use_up_this_minutes_budget(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        foreach (range(1, 50) as $number) {
            $this->campaignRecipient($campaign, "waiting{$number}@example.com", ['status' => CrmCampaignRecipient::STATUS_QUEUED]);
        }
        $this->pendingRecipients($campaign, 30);

        $result = app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(10, $result['claimed']);
    }

    public function test_paused_crm_sending_claims_and_starts_nothing(): void
    {
        $scheduled = $this->campaignInStatus(CrmCampaign::STATUS_SCHEDULED);
        $sending = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->pendingRecipients($sending, 3);
        app(CrmDeliveryControl::class)->pause('Test pause.');

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaign::STATUS_SCHEDULED, $scheduled->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_paused_campaign_is_not_claimed(): void
    {
        $paused = $this->campaignInStatus(CrmCampaign::STATUS_PAUSED);
        $this->pendingRecipients($paused, 3);

        app(CrmCampaignDispatcher::class)->dispatch();

        Queue::assertNothingPushed();
        $this->assertSame(CrmCampaign::STATUS_PAUSED, $paused->refresh()->status);
    }

    public function test_retry_is_claimed_only_once_it_is_due(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $notDue = $this->campaignRecipient($campaign, 'later@example.com', ['next_attempt_at' => now()->addMinute()]);
        $due = $this->campaignRecipient($campaign, 'now@example.com', ['next_attempt_at' => now()->subSecond()]);

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $notDue->refresh()->status);
        $this->assertSame(CrmCampaignRecipient::STATUS_QUEUED, $due->refresh()->status);
    }

    public function test_stale_queued_recipient_returns_to_pending_without_counting_an_attempt(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_PAUSED);
        $stale = $this->campaignRecipient($campaign, 'stale@example.com', ['status' => CrmCampaignRecipient::STATUS_QUEUED, 'updated_at' => now()->subMinutes(31)]);
        $recent = $this->campaignRecipient($campaign, 'recent@example.com', ['status' => CrmCampaignRecipient::STATUS_QUEUED, 'updated_at' => now()->subMinutes(10)]);

        $result = app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(1, $result['released']);
        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $stale->refresh()->status);
        $this->assertSame(0, $stale->attempt_count);
        $this->assertSame(CrmCampaignRecipient::STATUS_QUEUED, $recent->refresh()->status);
    }

    public function test_stale_sending_recipient_fails_with_an_unknown_result_and_is_never_resent(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $stale = $this->campaignRecipient($campaign, 'stale@example.com', ['status' => CrmCampaignRecipient::STATUS_SENDING, 'updated_at' => now()->subMinutes(11)]);
        $recent = $this->campaignRecipient($campaign, 'recent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENDING, 'updated_at' => now()->subMinutes(5)]);

        $result = app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(1, $result['abandoned']);
        $this->assertSame(CrmCampaignRecipient::STATUS_FAILED, $stale->refresh()->status);
        $this->assertSame(CrmCampaignSender::AMBIGUOUS_RESULT_ERROR, $stale->last_error);
        $this->assertNull($stale->next_attempt_at);
        $this->assertSame(CrmCampaignRecipient::STATUS_SENDING, $recent->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_stale_queued_recipient_of_a_cancelled_campaign_is_skipped(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_CANCELLED);
        $stale = $this->campaignRecipient($campaign, 'stale@example.com', ['status' => CrmCampaignRecipient::STATUS_QUEUED, 'updated_at' => now()->subMinutes(31)]);

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaignRecipient::STATUS_SKIPPED, $stale->refresh()->status);
    }

    public function test_campaign_with_a_sending_recipient_is_not_completed(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($campaign, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT]);
        $this->campaignRecipient($campaign, 'inflight@example.com', ['status' => CrmCampaignRecipient::STATUS_SENDING]);

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaign::STATUS_SENDING, $campaign->refresh()->status);
    }

    public function test_sending_recipients_use_up_the_per_minute_budget(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->pendingRecipients($campaign, 10);
        for ($index = 0; $index < 55; $index++) {
            $this->campaignRecipient($campaign, "inflight{$index}@example.com", ['status' => CrmCampaignRecipient::STATUS_SENDING]);
        }

        $result = app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(5, $result['claimed']);
    }

    public function test_campaign_completes_when_every_recipient_has_a_final_status(): void
    {
        $finished = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($finished, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT]);
        $this->campaignRecipient($finished, 'skipped@example.com', ['status' => CrmCampaignRecipient::STATUS_SKIPPED]);
        $stillSending = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($stillSending, 'retry@example.com', ['next_attempt_at' => now()->addHour()]);

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaign::STATUS_COMPLETED, $finished->refresh()->status);
        $this->assertSame(CrmCampaign::STATUS_SENDING, $stillSending->refresh()->status);
    }

    public function test_campaign_completes_even_when_the_daily_limit_is_used_up(): void
    {
        config(['crm.daily_limit' => 1]);
        $finished = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($finished, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()]);

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaign::STATUS_COMPLETED, $finished->refresh()->status);
    }

    public function test_command_runs_the_dispatcher(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SCHEDULED);
        $this->pendingRecipients($campaign, 1);

        $this->artisan('crm:dispatch-campaigns')->assertSuccessful();

        $this->assertSame(CrmCampaign::STATUS_SENDING, $campaign->refresh()->status);
        Queue::assertPushed(SendCrmCampaignEmail::class, 1);
    }

    public function test_dispatcher_is_scheduled_every_minute_with_a_short_overlap_lock(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains($event->command, 'crm:dispatch-campaigns'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
        $this->assertTrue($event->onOneServer);
    }

    private function pendingRecipients(CrmCampaign $campaign, int $count): void
    {
        foreach (range(1, $count) as $number) {
            $this->campaignRecipient($campaign, "person{$campaign->id}-{$number}@example.com");
        }
    }
}
