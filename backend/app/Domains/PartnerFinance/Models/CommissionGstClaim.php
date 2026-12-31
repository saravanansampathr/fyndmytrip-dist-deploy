<?php

namespace App\Domains\PartnerFinance\Models;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * GST on one month's commission for one GST-registered partner ("Claim GST").
 * open -> (partner uploads its GST invoice) submitted -> approved (GST paid to
 * the partner's wallet) or rejected (partner can upload again).
 * See CommissionGstClaimService.
 */
class CommissionGstClaim extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id', 'period', 'booking_count', 'commission_amount', 'adjustment_amount', 'taxable_value', 'gst_rate',
        'igst_amount', 'cgst_amount', 'sgst_amount', 'gst_amount', 'partner_gstin', 'our_gstin', 'status',
        'invoice_number', 'invoice_date', 'invoice_path', 'invoice_filename', 'submitted_at', 'submitted_by_user_id',
        'reviewed_by_user_id', 'reviewed_at', 'rejection_reason', 'wallet_ledger_entry_id', 'paid_at',
    ];

    protected $casts = [
        'commission_amount' => 'decimal:2', 'adjustment_amount' => 'decimal:2', 'taxable_value' => 'decimal:2',
        'gst_rate' => 'decimal:2', 'igst_amount' => 'decimal:2', 'cgst_amount' => 'decimal:2', 'sgst_amount' => 'decimal:2',
        'gst_amount' => 'decimal:2', 'invoice_date' => 'date', 'submitted_at' => 'datetime', 'reviewed_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /** The partner may (re)upload its invoice while the claim is open or was turned down. */
    public function acceptsInvoice(): bool
    {
        return in_array($this->status, [self::STATUS_OPEN, self::STATUS_REJECTED], true);
    }
}
