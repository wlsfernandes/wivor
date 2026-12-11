<?php

namespace Tests\Feature;

use App\Http\Middleware\PreventRequestForgery;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmContactConsent;
use App\Models\CrmSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmUnsubscribeTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    public function test_opening_the_link_shows_the_choice_and_records_nothing(): void
    {
        $recipient = $this->sentRecipient();

        $this->get($this->unsubscribeUrl($recipient))
            ->assertOk()
            ->assertSee('Stop emails from WiVor?')
            ->assertSee('Stop emails like this')
            ->assertSee('Stop all WiVor emails');

        $this->assertDatabaseCount('crm_suppressions', 0);
    }

    public function test_stop_emails_like_this_records_the_campaign_category(): void
    {
        $recipient = $this->sentRecipient();

        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'category'])->assertOk()->assertSee('You are unsubscribed');

        $suppression = CrmSuppression::sole();
        $this->assertSame('ana@example.com', $suppression->email_normalized);
        $this->assertSame(CrmSuppression::REASON_UNSUBSCRIBE, $suppression->reason);
        $this->assertSame(CrmContactConsent::CATEGORY_OPERATIONAL, $suppression->category);
        $this->assertNull($suppression->scope_event_id);
    }

    public function test_marketing_campaign_unsubscribe_records_the_marketing_category(): void
    {
        $recipient = $this->sentRecipient(CrmCampaign::CATEGORY_NEWSLETTER);

        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'category'])->assertOk();

        $this->assertSame(CrmContactConsent::CATEGORY_MARKETING, CrmSuppression::sole()->category);
    }

    public function test_stop_all_records_every_category(): void
    {
        $recipient = $this->sentRecipient();

        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'all'])->assertOk();

        $this->assertSame(CrmSuppression::CATEGORY_ALL, CrmSuppression::sole()->category);
    }

    public function test_one_click_post_records_the_campaign_category_without_a_csrf_token(): void
    {
        $recipient = $this->sentRecipient();

        $this->post($this->unsubscribeUrl($recipient), ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertSame(CrmContactConsent::CATEGORY_OPERATIONAL, CrmSuppression::sole()->category);
        $this->assertContains(PreventRequestForgery::class, Route::getRoutes()->getByName('crm.unsubscribe.store')->excludedMiddleware());
    }

    public function test_invalid_signature_is_forbidden(): void
    {
        $recipient = $this->sentRecipient();
        $otherRecipient = $this->campaignRecipient($recipient->campaign, 'bo@example.com');
        $tamperedUrl = str_replace("/crm/unsubscribe/{$recipient->id}", "/crm/unsubscribe/{$otherRecipient->id}", $this->unsubscribeUrl($recipient));

        $this->get($tamperedUrl)->assertForbidden();
        $this->post(route('crm.unsubscribe.store', $recipient), ['scope' => 'all'])->assertForbidden();
        $this->assertDatabaseCount('crm_suppressions', 0);
    }

    public function test_repeated_unsubscribe_creates_one_suppression(): void
    {
        $recipient = $this->sentRecipient();

        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'category'])->assertOk();
        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'category'])->assertOk();

        $this->assertDatabaseCount('crm_suppressions', 1);
    }

    public function test_unknown_choice_is_rejected(): void
    {
        $recipient = $this->sentRecipient();

        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'everything-forever'])->assertSessionHasErrors('scope');

        $this->assertDatabaseCount('crm_suppressions', 0);
    }

    public function test_one_click_unsubscribes_of_many_recipients_from_one_mail_provider_ip_all_succeed(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $mailProviderIp = '203.0.113.25';
        $recipientCount = 40;

        for ($recipientNumber = 1; $recipientNumber <= $recipientCount; $recipientNumber++) {
            $recipient = $this->campaignRecipient($campaign, "person{$recipientNumber}@example.com", ['status' => CrmCampaignRecipient::STATUS_SENT]);

            $this->withServerVariables(['REMOTE_ADDR' => $mailProviderIp])
                ->post($this->unsubscribeUrl($recipient), ['List-Unsubscribe' => 'One-Click'])
                ->assertOk();
        }

        $this->assertDatabaseCount('crm_suppressions', $recipientCount);
    }

    public function test_one_unsubscribe_link_is_throttled_after_ten_requests_per_minute(): void
    {
        $recipient = $this->sentRecipient();
        $unsubscribeUrl = $this->unsubscribeUrl($recipient);

        for ($requestNumber = 1; $requestNumber <= 10; $requestNumber++) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$requestNumber}"])->get($unsubscribeUrl)->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])->get($unsubscribeUrl)->assertTooManyRequests();
    }

    public function test_forged_requests_do_not_use_up_the_real_link_budget(): void
    {
        $recipient = $this->sentRecipient();

        // The forger is throttled on their own budget, so later attempts get 429 instead of 403; neither unsubscribes.
        for ($requestNumber = 1; $requestNumber <= 15; $requestNumber++) {
            $forgedStatus = $this->post(route('crm.unsubscribe.store', $recipient).'?signature=forged', ['scope' => 'all'])->status();
            $this->assertContains($forgedStatus, [403, 429]);
        }
        $this->assertDatabaseCount('crm_suppressions', 0);

        $this->post($this->unsubscribeUrl($recipient), ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $this->assertDatabaseCount('crm_suppressions', 1);
    }

    private function sentRecipient(string $category = CrmCampaign::CATEGORY_EVENT_NOTIFICATION): CrmCampaignRecipient
    {
        return $this->campaignRecipient(
            $this->campaignInStatus(CrmCampaign::STATUS_SENDING, $category),
            'ana@example.com',
            ['status' => CrmCampaignRecipient::STATUS_SENT]
        );
    }

    private function unsubscribeUrl(CrmCampaignRecipient $recipient): string
    {
        return URL::signedRoute('crm.unsubscribe', ['recipient' => $recipient->id]);
    }
}
