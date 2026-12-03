<?php

namespace Tests\Feature;

use App\Exceptions\CrmCampaignStateException;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Services\CrmCampaignService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmCampaignLifecycleTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    public function test_sending_campaign_can_be_paused_and_resumed(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $service = app(CrmCampaignService::class);
        $administrator = $this->crmAdmin();

        $service->pause($campaign, $administrator);
        $this->assertSame(CrmCampaign::STATUS_PAUSED, $campaign->refresh()->status);

        $service->resume($campaign, $administrator);
        $this->assertSame(CrmCampaign::STATUS_SENDING, $campaign->refresh()->status);
    }

    public function test_only_sending_campaigns_can_be_paused(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SCHEDULED);

        $this->expectException(CrmCampaignStateException::class);
        $this->expectExceptionMessage('Only sending campaigns can be paused.');

        app(CrmCampaignService::class)->pause($campaign, $this->crmAdmin());
    }

    public function test_only_paused_campaigns_can_be_resumed(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);

        $this->expectExceptionMessage('Only paused campaigns can be resumed.');

        app(CrmCampaignService::class)->resume($campaign, $this->crmAdmin());
    }

    public function test_cancelling_while_sending_skips_pending_recipients_only(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $pending = $this->campaignRecipient($campaign, 'pending@example.com');
        $queued = $this->campaignRecipient($campaign, 'queued@example.com', ['status' => CrmCampaignRecipient::STATUS_QUEUED]);
        $sent = $this->campaignRecipient($campaign, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT]);

        app(CrmCampaignService::class)->cancel($campaign, $this->crmAdmin());

        $this->assertSame(CrmCampaign::STATUS_CANCELLED, $campaign->refresh()->status);
        $this->assertSame(CrmCampaignRecipient::STATUS_SKIPPED, $pending->refresh()->status);
        $this->assertSame(CrmCampaignRecipient::STATUS_QUEUED, $queued->refresh()->status);
        $this->assertSame(CrmCampaignRecipient::STATUS_SENT, $sent->refresh()->status);
    }

    public function test_completed_campaign_cannot_be_cancelled(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_COMPLETED);

        $this->expectExceptionMessage('This campaign can no longer be cancelled.');

        app(CrmCampaignService::class)->cancel($campaign, $this->crmAdmin());
    }
}
