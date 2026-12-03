<?php

namespace Tests\Feature;

use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmDeliveryState;
use App\Models\User;
use App\Services\CrmCampaignDeliveryReport;
use App\Services\CrmDeliveryControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmDeliveryAdminTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    public function test_non_admin_cannot_resume_sending_or_change_a_campaign(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $user = User::factory()->createOne();

        $this->actingAs($user)->post(route('admin.crm.delivery.resume'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.crm.campaigns.pause', $campaign))->assertForbidden();
        $this->actingAs($user)->post(route('admin.crm.campaigns.resume', $campaign))->assertForbidden();
        $this->actingAs($user)->post(route('admin.crm.campaigns.cancel', $campaign))->assertForbidden();
        $this->assertSame(CrmCampaign::STATUS_SENDING, $campaign->refresh()->status);
    }

    public function test_dashboard_shows_the_pause_banner_and_usage(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($campaign, 'ana@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()->subHour()]);
        app(CrmDeliveryControl::class)->pause('Amazon SES error AccessDenied while sending campaign #1.');

        $this->actingAs($this->crmAdmin())->get(route('admin.crm.dashboard'))
            ->assertOk()
            ->assertSee('CRM sending is paused')
            ->assertSee('Amazon SES error AccessDenied while sending campaign #1.')
            ->assertSee('Resume sending')
            ->assertSee('1 of 2,000 sent in the last 24 hours · 1 per second');
    }

    public function test_admin_resumes_sending_and_is_recorded(): void
    {
        app(CrmDeliveryControl::class)->pause('Problem.');
        $admin = $this->crmAdmin();

        $this->actingAs($admin)->post(route('admin.crm.delivery.resume'))
            ->assertRedirect(route('admin.crm.dashboard'))
            ->assertSessionHas('success', 'CRM sending resumed.');

        $state = CrmDeliveryState::current();
        $this->assertFalse($state->is_paused);
        $this->assertSame($admin->id, $state->resumed_by);
    }

    public function test_admin_pauses_and_resumes_a_sending_campaign(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $admin = $this->crmAdmin();

        $this->actingAs($admin)->post(route('admin.crm.campaigns.pause', $campaign))->assertRedirect(route('admin.crm.campaigns.show', $campaign));
        $this->assertSame(CrmCampaign::STATUS_PAUSED, $campaign->refresh()->status);

        $this->actingAs($admin)->post(route('admin.crm.campaigns.resume', $campaign))->assertRedirect(route('admin.crm.campaigns.show', $campaign));
        $this->assertSame(CrmCampaign::STATUS_SENDING, $campaign->refresh()->status);
    }

    public function test_pausing_a_campaign_that_is_not_sending_shows_an_error(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_COMPLETED);

        $this->actingAs($this->crmAdmin())->post(route('admin.crm.campaigns.pause', $campaign))
            ->assertSessionHasErrors(['campaign' => 'Only sending campaigns can be paused.']);
    }

    public function test_campaign_page_shows_delivery_counts_rates_and_buttons(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($campaign, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()]);
        $this->campaignRecipient($campaign, 'bounced@example.com', ['status' => CrmCampaignRecipient::STATUS_BOUNCED, 'sent_at' => now()]);
        $this->campaignRecipient($campaign, 'pending@example.com');

        $this->actingAs($this->crmAdmin())->get(route('admin.crm.campaigns.show', $campaign))
            ->assertOk()
            ->assertSee('Bounce rate 50.00%')
            ->assertSee('Complaint rate 0.00%')
            ->assertSee('Sent means accepted by Amazon SES. It does not prove the email reached the inbox.')
            ->assertSee('Pause sending')
            ->assertSee('Cancel campaign')
            ->assertDontSee('the delivery engine arrives in the next phase');
    }

    public function test_report_counts_every_status_and_rates_over_accepted_emails(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($campaign, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()]);
        $this->campaignRecipient($campaign, 'complained@example.com', ['status' => CrmCampaignRecipient::STATUS_COMPLAINED, 'sent_at' => now()]);
        $this->campaignRecipient($campaign, 'failed@example.com', ['status' => CrmCampaignRecipient::STATUS_FAILED]);

        $report = app(CrmCampaignDeliveryReport::class);

        $this->assertSame(1, $report->statusCounts($campaign)[CrmCampaignRecipient::STATUS_FAILED]);
        $this->assertSame(0, $report->statusCounts($campaign)[CrmCampaignRecipient::STATUS_QUEUED]);
        $this->assertSame(['sent' => 2, 'bounceRate' => 0.0, 'complaintRate' => 0.5], $report->rates($campaign));
    }

    public function test_rates_are_zero_before_anything_is_sent(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);

        $this->assertSame(['sent' => 0, 'bounceRate' => 0.0, 'complaintRate' => 0.0], app(CrmCampaignDeliveryReport::class)->rates($campaign));
    }
}
