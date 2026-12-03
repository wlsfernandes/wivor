<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CrmContact;
use App\Models\CrmDeliveryState;
use App\Models\CrmEventContact;
use App\Models\CrmImport;
use App\Services\CrmSendBudget;
use Illuminate\View\View;

/**
 * Show administrators an overview of the CRM contact directory and the state of sending.
 */
class CrmDashboardController extends Controller
{
    public function index(CrmSendBudget $budget): View
    {
        return view('admin.crm.dashboard', [
            'summary' => [
                'contacts' => CrmContact::count(),
                'linkedEvents' => CrmEventContact::query()->distinct()->count('event_id'),
                'imports' => CrmImport::count(),
            ],
            'delivery' => [
                'state' => CrmDeliveryState::current(),
                'sentInLastDay' => $budget->sentInLastDay(),
                'dailyLimit' => $budget->dailyLimit(),
                // 1.0 → "1", 0.5 → "0.5"
                'rateLabel' => rtrim(rtrim(number_format($budget->ratePerSecond(), 2, '.', ''), '0'), '.'),
            ],
        ]);
    }
}
