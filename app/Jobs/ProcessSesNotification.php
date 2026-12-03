<?php

namespace App\Jobs;

use App\Services\CrmSesNotificationHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Applies one SES bounce or complaint; queued so the endpoint answers SNS quickly. Safe to repeat. */
class ProcessSesNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'crm';

    public int $tries = 3;

    /** @param array<string, mixed> $sesEvent signature already verified by the endpoint */
    public function __construct(public array $sesEvent)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(CrmSesNotificationHandler $handler): void
    {
        $handler->handle($this->sesEvent);
    }
}
