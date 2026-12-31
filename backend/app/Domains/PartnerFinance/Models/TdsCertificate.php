<?php

namespace App\Domains\PartnerFinance\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The TDS certificate for commission paid to one partner in one quarter
 * (Form 16A, or Form 131 under the Income-tax Act 2025), uploaded by
 * FyndMyTrip finance from TRACES and downloaded by the partner.
 */
class TdsCertificate extends Model
{
    public const QUARTERS = ['Q1', 'Q2', 'Q3', 'Q4'];

    public const FORMS = ['16A', '131'];

    protected $fillable = [
        'tenant_id', 'financial_year', 'quarter', 'form', 'certificate_number', 'tds_amount',
        'file_path', 'original_filename', 'uploaded_by_user_id', 'downloaded_at',
    ];

    protected $casts = ['tds_amount' => 'decimal:2', 'downloaded_at' => 'datetime'];
}
