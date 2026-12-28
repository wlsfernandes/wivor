<?php

namespace App\Models;

use App\Services\PhotoPricingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Order extends Model
{
    public const PAYMENT_PENDING = 'pending';
    public const PAYMENT_PAID = 'paid';
    public const PAYMENT_REFUNDED = 'refunded';
    public const PAYMENT_DISPUTED = 'disputed';
    public const PAYMENT_CANCELLED = 'cancelled_expired';

    public const FULFILLMENT_PENDING = 'pending';
    public const FULFILLMENT_READY = 'ready';
    public const FULFILLMENT_FAILED = 'failed';
    public const FULFILLMENT_REVOKED = 'revoked';
    public const FULFILLMENT_EXPIRED = 'expired';

    /** The old 3+ bundle percentage; kept only for orders placed before package prices. */
    public const DISCOUNT_PACKET = 'packet';
    public const DISCOUNT_PROMO = 'promo';
    public const DISCOUNT_TIER = 'tier';

    protected $fillable = [
        'order_number', 'access_token', 'event_id', 'visitor_id', 'customer_email',
        'currency', 'photo_count', 'unit_price_cents', 'list_unit_price_cents', 'discount_source', 'discount_percentage', 'price_tier_min_photos', 'subtotal_cents',
        'commission_percentage', 'stripe_fee_cents', 'total_cents', 'payment_status', 'fulfillment_status',
        'stripe_checkout_session_id', 'stripe_payment_intent_id', 'stripe_charge_id',
        'paid_at', 'refunded_at', 'disputed_at', 'fulfilled_at', 'cancelled_at', 'download_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'photo_count' => 'integer',
            'unit_price_cents' => 'integer',
            'list_unit_price_cents' => 'integer',
            'discount_percentage' => 'decimal:2',
            'price_tier_min_photos' => 'integer',
            'subtotal_cents' => 'integer',
            'commission_percentage' => 'decimal:2',
            'stripe_fee_cents' => 'integer',
            'total_cents' => 'integer',
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
            'disputed_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'download_expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $order): void {
            $order->order_number ??= self::generateOrderNumber();
            $order->access_token ??= Str::random(64);
        });
    }

    public function getRouteKeyName(): string
    {
        return 'order_number';
    }

    public function event(): BelongsTo { return $this->belongsTo(Event::class); }
    public function items(): HasMany { return $this->hasMany(OrderItem::class); }

    /** Generate a unique, non-sequential public order number. */
    public static function generateOrderNumber(): string
    {
        do {
            $candidate = 'WVR-'.Str::upper(Str::random(8));
        } while (self::where('order_number', $candidate)->exists());

        return $candidate;
    }

    /** Return the paid date, falling back to when the order was placed. */
    public function getSaleDateLabelAttribute(): string
    {
        return ($this->paid_at ?? $this->created_at)->format('M j, Y');
    }

    /** Return a display-ready payment status. */
    public function getPaymentStatusLabelAttribute(): string
    {
        return ucfirst(str_replace('_', ' ', $this->payment_status));
    }

    /** Return the pre-commission sale amount formatted as US dollars, across every photographer in the order. */
    public function getGrossAmountLabelAttribute(): string
    {
        return '$'.number_format($this->subtotal_cents / 100, 2);
    }

    /** Return the customer discount applied to this order as a short display label. */
    public function getDiscountLabelAttribute(): string
    {
        return match ($this->discount_source) {
            self::DISCOUNT_TIER => 'Package '.$this->price_tier_min_photos.'+',
            self::DISCOUNT_PACKET => 'Bundle '.PhotoPricingService::percentageLabel($this->discount_percentage),
            self::DISCOUNT_PROMO => 'Promo '.PhotoPricingService::percentageLabel($this->discount_percentage),
            default => 'None',
        };
    }
}
