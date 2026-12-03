<?php

namespace Tests\Feature;

use App\Models\CrmCampaign;
use App\Models\CrmContactConsent;
use App\Models\CrmSuppression;
use App\Services\CrmAudienceBuilder;
use App\Services\CrmSuppressionRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmSuppressionAndEligibilityTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    public function test_recording_the_same_suppression_twice_keeps_one_row(): void
    {
        $recorder = app(CrmSuppressionRecorder::class);

        $recorder->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmContactConsent::CATEGORY_OPERATIONAL);
        $recorder->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmContactConsent::CATEGORY_OPERATIONAL);

        $this->assertDatabaseCount('crm_suppressions', 1);
    }

    public function test_suppression_is_stored_normalized_and_linked_to_the_contact(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $recipient = $this->campaignRecipient($campaign, 'ana@example.com');

        $suppression = app(CrmSuppressionRecorder::class)->record('  Ana@Example.COM ', CrmSuppression::REASON_BOUNCE, CrmSuppression::CATEGORY_ALL);

        $this->assertSame('ana@example.com', $suppression->email_normalized);
        $this->assertSame($recipient->crm_contact_id, $suppression->crm_contact_id);
        $this->assertNull($suppression->scope_event_id);
    }

    public function test_different_categories_are_separate_suppressions(): void
    {
        $recorder = app(CrmSuppressionRecorder::class);

        $recorder->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmContactConsent::CATEGORY_OPERATIONAL);
        $recorder->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmSuppression::CATEGORY_ALL);

        $this->assertDatabaseCount('crm_suppressions', 2);
    }

    public function test_contact_suppressed_after_scheduling_is_no_longer_eligible(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $ana = $this->campaignRecipient($campaign, 'ana@example.com');
        $bo = $this->campaignRecipient($campaign, 'bo@example.com');
        $audienceBuilder = app(CrmAudienceBuilder::class);
        $this->assertTrue($audienceBuilder->isEligible($campaign, $ana->crm_contact_id));

        app(CrmSuppressionRecorder::class)->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmContactConsent::CATEGORY_OPERATIONAL);

        $this->assertFalse($audienceBuilder->isEligible($campaign, $ana->crm_contact_id));
        $this->assertTrue($audienceBuilder->isEligible($campaign, $bo->crm_contact_id));
    }

    public function test_marketing_unsubscribe_does_not_block_event_notifications(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $ana = $this->campaignRecipient($campaign, 'ana@example.com');

        app(CrmSuppressionRecorder::class)->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmContactConsent::CATEGORY_MARKETING);

        $this->assertTrue(app(CrmAudienceBuilder::class)->isEligible($campaign, $ana->crm_contact_id));
    }
}
