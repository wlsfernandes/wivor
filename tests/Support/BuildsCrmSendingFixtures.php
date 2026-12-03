<?php

namespace Tests\Support;

use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmContact;
use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/** Fixtures for CRM sending tests: campaigns in any status, recipients, an admin and the fake SES mailer. */
trait BuildsCrmSendingFixtures
{
    protected function useFakeSesMailer(): FakeSesTransport
    {
        $fakeSes = new FakeSesTransport();
        Mail::extend('fake-ses', fn (): FakeSesTransport => $fakeSes);
        config(['mail.mailers.crm_ses' => ['transport' => 'fake-ses'], 'crm.mailer' => 'crm_ses']);
        Mail::purge('crm_ses');

        return $fakeSes;
    }

    protected function crmEvent(string $title = 'River Run'): Event
    {
        return Event::create(['title' => $title, 'slug' => Event::generateUniqueSlug($title), 'content' => 'CRM fixture.']);
    }

    protected function campaignInStatus(string $status, string $category = CrmCampaign::CATEGORY_EVENT_NOTIFICATION): CrmCampaign
    {
        $campaign = CrmCampaign::create([
            'title' => 'Photos live',
            'category' => $category,
            'audience_type' => CrmCampaign::AUDIENCE_EVENTS,
            'subject' => 'Your photos are live',
            'body_html' => '<p>Hello {{first_name}}</p>',
        ]);
        $campaign->events()->attach($this->crmEvent());
        $campaign->forceFill(['status' => $status, 'scheduled_at' => now()->subMinute()])->save();

        return $campaign->refresh();
    }

    /** @param array<string, mixed> $attributes recipient column overrides */
    protected function campaignRecipient(CrmCampaign $campaign, string $email, array $attributes = []): CrmCampaignRecipient
    {
        $contact = CrmContact::create(['email_normalized' => CrmContact::normalizeEmail($email), 'email_original' => $email]);
        $contact->events()->attach($campaign->events()->first());

        return CrmCampaignRecipient::query()->forceCreate(array_merge([
            'crm_campaign_id' => $campaign->id,
            'crm_contact_id' => $contact->id,
            'event_id' => null,
            'status' => CrmCampaignRecipient::STATUS_PENDING,
        ], $attributes))->refresh();
    }

    protected function crmAdmin(): User
    {
        /** @var User $admin */
        $admin = User::factory()->createOne();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin']));

        return $admin;
    }

    /** Messages the default (transactional) mailer sent; tests run it on the array transport. */
    protected function defaultMailerMessageCount(): int
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->count();
    }
}
