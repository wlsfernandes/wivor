<?php

namespace Tests\Feature;

use App\Mail\CrmCampaignMail;
use App\Models\Event;
use App\Models\Order;
use App\Services\CrmRenderedEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmMailerTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    public function test_crm_ses_mailer_leaves_retries_to_the_send_job(): void
    {
        $this->assertSame('crm_ses', config('crm.mailer'));
        $this->assertSame('ses', config('mail.mailers.crm_ses.transport'));
        $this->assertSame(0, config('mail.mailers.crm_ses.retries'));
    }

    public function test_campaign_mail_carries_extra_headers_and_returns_the_ses_message_id(): void
    {
        $fakeSes = $this->useFakeSesMailer();
        $mail = new CrmCampaignMail(new CrmRenderedEmail('Subject', '<p>Hi</p>', 'Hi'), ['List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']);

        $sentMessage = Mail::mailer('crm_ses')->to('ana@example.com')->send($mail);

        $this->assertSame('fake-ses-0001', $sentMessage->getOriginalMessage()->getHeaders()->get('X-SES-Message-ID')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $fakeSes->sentEmails[0]->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
    }

    public function test_receipt_email_keeps_the_default_mailer_when_crm_uses_ses(): void
    {
        $fakeSes = $this->useFakeSesMailer();

        $this->actingAs($this->crmAdmin())->post(route('payments.resend-receipt', $this->paidOrder()));

        $this->assertSame([], $fakeSes->sentEmails);
        $this->assertSame(1, $this->defaultMailerMessageCount());
    }

    private function paidOrder(): Order
    {
        $event = Event::create([
            'title' => 'City Run', 'slug' => 'city-run', 'content' => 'A city road race.', 'status' => Event::STATUS_PUBLISHED,
            'published' => true, 'price_cents' => 1000, 'timezone' => 'America/New_York', 'country_code' => 'US',
        ]);

        return Order::create([
            'event_id' => $event->id, 'customer_email' => 'buyer@example.com', 'currency' => 'usd',
            'photo_count' => 1, 'unit_price_cents' => 1000, 'subtotal_cents' => 1000, 'commission_percentage' => 20,
            'total_cents' => 1000, 'payment_status' => Order::PAYMENT_PAID, 'fulfillment_status' => Order::FULFILLMENT_READY,
        ]);
    }
}
