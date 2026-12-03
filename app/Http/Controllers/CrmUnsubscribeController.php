<?php

namespace App\Http\Controllers;

use App\Http\Requests\CrmUnsubscribeRequest;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmSuppression;
use App\Services\CrmSuppressionRecorder;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Public unsubscribe from a CRM email. GET only shows the choice, because email security
 * scanners open links; the suppression is recorded on POST.
 */
class CrmUnsubscribeController extends Controller
{
    public function __construct(private readonly CrmSuppressionRecorder $suppressionRecorder)
    {
    }

    public function show(CrmCampaignRecipient $recipient): View
    {
        return view('crm.unsubscribe', ['stoppedCategory' => null]);
    }

    public function store(CrmUnsubscribeRequest $request, CrmCampaignRecipient $recipient): View
    {
        $category = $request->wantsAllEmailsStopped()
            ? CrmSuppression::CATEGORY_ALL
            : $recipient->campaign->consentCategory();

        $this->suppressionRecorder->record($recipient->contact->email_normalized, CrmSuppression::REASON_UNSUBSCRIBE, $category);

        Log::info('CRM unsubscribe recorded.', [
            'event' => 'crm.unsubscribe.recorded',
            'crm_campaign_id' => $recipient->crm_campaign_id,
            'crm_campaign_recipient_id' => $recipient->id,
            'category' => $category,
        ]);

        return view('crm.unsubscribe', ['stoppedCategory' => $category]);
    }
}
