<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One contact in a campaign's recipient snapshot, with the event used to personalize the message.
 *
 * @property int $id
 * @property int $crm_campaign_id
 * @property int $crm_contact_id
 * @property int|null $event_id
 * @property string $status
 * @property int $attempt_count
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $next_attempt_at
 * @property string|null $provider_message_id
 * @property string|null $last_error
 */
class CrmCampaignRecipient extends Model
{
    /** Waiting for the dispatcher to claim it. */
    public const STATUS_PENDING = 'pending';
    /** Claimed by the dispatcher; a send job is on the queue. */
    public const STATUS_QUEUED = 'queued';
    /** Accepted by Amazon SES; not proof of inbox delivery. */
    /** Claimed by a send job; the SES call may be in flight. */
    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';
    /** Permanent error, retries used up, or an unknown result. */
    public const STATUS_FAILED = 'failed';
    /** Not sent because of suppression, revoked consent or campaign cancellation. */
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_BOUNCED = 'bounced';
    public const STATUS_COMPLAINED = 'complained';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_QUEUED,
        self::STATUS_SENDING,
        self::STATUS_SENT,
        self::STATUS_FAILED,
        self::STATUS_SKIPPED,
        self::STATUS_BOUNCED,
        self::STATUS_COMPLAINED,
    ];

    /** @var array<string, string> */
    protected $casts = [
        'sent_at' => 'datetime',
        'next_attempt_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(CrmCampaign::class, 'crm_campaign_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class, 'crm_contact_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
