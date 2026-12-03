<?php

namespace App\Mail;

use App\Services\CrmRenderedEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/** Sends one already-rendered CRM campaign email with its plain-text alternative. */
class CrmCampaignMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<string, string> $extraHeaders list-unsubscribe and SES headers added for real sends */
    public function __construct(public CrmRenderedEmail $email, public array $extraHeaders = [])
    {
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->extraHeaders);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(
                config('crm.from_address') ?: config('mail.from.address'),
                config('crm.from_name') ?: config('mail.from.name')
            ),
            subject: $this->email->subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->email->html,
            text: 'emails.crm.campaign-text',
            with: ['textBody' => $this->email->text],
        );
    }
}
