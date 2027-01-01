<?php

namespace App\Domains\Crm\Models;

use App\Domains\Booking\Models\Booking;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A payment link staff send a customer by email or WhatsApp (CRM → Payment requests).
 *
 * Money: total = pass_through_amount + service_charge + gst_amount.
 *  - pass_through_amount: paid on the customer's behalf (embassy / visa fee). No GST; on the
 *    invoice as a reimbursement (pure agent).
 *  - service_charge: FyndMyTrip's own charge. GST (gst_rate) is worked out on this alone.
 *  - supplier_cost: what we pay a supplier out of the service charge (for the booking's cost
 *    and profit in Booking accounts). It is not a separate line for the customer.
 *
 * The request holds a booking (status held) from the moment it is made; paying the link
 * confirms that booking (PaymentRequestService::complete()).
 */
class PaymentRequest extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_VIEWED = 'viewed';

    public const STATUS_PAID = 'paid';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    /** Still waiting for the customer to pay. */
    public const OPEN = [self::STATUS_DRAFT, self::STATUS_SENT, self::STATUS_VIEWED];

    protected $fillable = [
        'tenant_id', 'lead_id', 'quote_id', 'booking_id', 'payment_transaction_id', 'code', 'token', 'module', 'title', 'description',
        'customer_name', 'customer_email', 'customer_phone', 'travel_date', 'travellers', 'currency',
        'pass_through_amount', 'pass_through_label', 'supplier_cost', 'service_charge', 'gst_rate', 'gst_amount', 'total_amount',
        'status', 'sent_channels', 'sent_at', 'viewed_at', 'paid_at', 'cancelled_at', 'expires_at', 'created_by',
    ];

    protected $hidden = ['token'];

    protected $casts = [
        'travel_date' => 'date:Y-m-d',
        'pass_through_amount' => 'decimal:2',
        'supplier_cost' => 'decimal:2',
        'service_charge' => 'decimal:2',
        'gst_rate' => 'decimal:2',
        'gst_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'sent_channels' => 'array',
        'sent_at' => 'datetime',
        'viewed_at' => 'datetime',
        'paid_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $r) {
            $r->token = $r->token ?: Str::random(40);
            if (! $r->code) {
                do {
                    $code = 'PR'.now()->format('ymd').strtoupper(Str::random(5));
                } while (self::query()->where('code', $code)->exists());
                $r->code = $code;
            }
        });
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class)->withoutGlobalScopes();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true) && ! $this->isPastExpiry();
    }

    public function isPastExpiry(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** The customer's payment page, on the account's own website when it has a checked domain. */
    public function payUrl(): string
    {
        $t = $this->tenant;
        $base = rtrim((string) ($t?->custom_domain && $t->dns_status === Tenant::DNS_VERIFIED ? 'https://'.$t->custom_domain : config('app.frontend_url')), '/');

        return $base.'/pay/'.$this->token;
    }
}
