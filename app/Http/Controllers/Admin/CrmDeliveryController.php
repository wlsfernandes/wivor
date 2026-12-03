<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\CrmDeliveryControl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Resume CRM sending after an automatic or manual pause. Nothing resumes by itself. */
class CrmDeliveryController extends Controller
{
    public function resume(Request $request, CrmDeliveryControl $deliveryControl): RedirectResponse
    {
        $deliveryControl->resume($request->user());

        return redirect()->route('admin.crm.dashboard')->with('success', 'CRM sending resumed.');
    }
}
