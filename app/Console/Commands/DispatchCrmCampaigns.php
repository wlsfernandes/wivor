<?php

namespace App\Console\Commands;

use App\Services\CrmCampaignDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class DispatchCrmCampaigns extends Command
{
    protected $signature = 'crm:dispatch-campaigns';
    protected $description = 'Start due CRM campaigns and queue the next minute of emails within the sending limits.';

    public function handle(CrmCampaignDispatcher $dispatcher): int
    {
        $result = $dispatcher->dispatch();

        if (array_sum($result) > 0) {
            Log::info('CRM dispatcher run.', array_merge(['event' => 'crm.dispatch.run'], $result));
        }

        $this->info("Started {$result['started']}, claimed {$result['claimed']}, completed {$result['completed']}, released {$result['released']}, abandoned {$result['abandoned']}.");

        return self::SUCCESS;
    }
}
