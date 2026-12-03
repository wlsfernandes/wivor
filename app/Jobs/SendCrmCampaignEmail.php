<?php

namespace App\Jobs;

use App\Services\CrmCampaignSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Sends one CRM campaign email; queued by the dispatcher with a delay that spreads sends over the minute. */
class SendCrmCampaignEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'crm';

    /** Retries go through the recipient status and the dispatcher's rate budget, never Laravel job retries. */
    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $crmCampaignRecipientId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(CrmCampaignSender $sender): void
    {
        $sender->send($this->crmCampaignRecipientId);
    }
}
