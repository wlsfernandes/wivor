<?php

namespace App\Services;

use App\Models\CrmContact;
use App\Models\CrmSuppression;

/**
 * Record a WiVor-wide suppression for an address. Repeated unsubscribes and duplicate SES
 * notifications return the existing row instead of adding another.
 */
class CrmSuppressionRecorder
{
    public function record(string $email, string $reason, string $category): CrmSuppression
    {
        $emailNormalized = CrmContact::normalizeEmail($email);

        return CrmSuppression::query()->firstOrCreate(
            ['email_normalized' => $emailNormalized, 'category' => $category, 'scope_event_id' => null],
            ['reason' => $reason, 'crm_contact_id' => CrmContact::query()->where('email_normalized', $emailNormalized)->value('id')]
        );
    }
}
