<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partner finance gaps from the TripJack comparison (Dec 31 2026, release gaps-1):
 *
 *  - commission_gst_claims: one row per GST-registered partner per month. The
 *    partner's commission for the month is listed with the GST on it; the partner
 *    uploads its own GST invoice; FyndMyTrip finance checks it and pays the GST
 *    into the partner's wallet (money approvals apply). Off until switched on
 *    (Partner finance settings → GST on commission), after the CA confirms.
 *  - tds_certificates: the TDS certificate (Form 16A, or Form 131 under the
 *    Income-tax Act 2025) per partner per quarter, uploaded by finance, downloaded
 *    by the partner from its TDS centre.
 *  - offline_payment_requests: the fuller deposit form (bank, branch, which of our
 *    accounts, cheque number and date, card last 4, booking it pays for).
 *  - tenants.account_manager_user_id: the FyndMyTrip staff member who looks after
 *    the partner, shown on the partner's dashboard.
 *  - wallets.low_balance_alert_below / low_balance_alerted_at: the partner's own
 *    low balance level; one email a day while the wallet stays under it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_gst_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index();
            $table->string('period', 7); // YYYY-MM
            $table->unsignedInteger('booking_count')->default(0);
            $table->decimal('commission_amount', 12, 2)->default(0);
            $table->decimal('adjustment_amount', 12, 2)->default(0);
            $table->decimal('taxable_value', 12, 2)->default(0);
            $table->decimal('gst_rate', 5, 2)->default(18);
            $table->decimal('igst_amount', 12, 2)->default(0);
            $table->decimal('cgst_amount', 12, 2)->default(0);
            $table->decimal('sgst_amount', 12, 2)->default(0);
            $table->decimal('gst_amount', 12, 2)->default(0);
            $table->string('partner_gstin', 15)->nullable();
            $table->string('our_gstin', 15)->nullable();
            $table->string('status', 20)->default('open'); // open | submitted | approved | rejected
            $table->string('invoice_number', 30)->nullable();
            $table->date('invoice_date')->nullable();
            $table->string('invoice_path')->nullable();
            $table->string('invoice_filename')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by_user_id')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->foreignId('wallet_ledger_entry_id')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'period']);
            $table->index(['status', 'period']);
        });

        Schema::create('tds_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index();
            $table->string('financial_year', 7); // 2026-27
            $table->string('quarter', 2); // Q1..Q4
            $table->string('form', 10)->default('16A');
            $table->string('certificate_number', 40)->nullable();
            $table->decimal('tds_amount', 12, 2)->nullable();
            $table->string('file_path');
            $table->string('original_filename');
            $table->foreignId('uploaded_by_user_id')->nullable();
            $table->timestamp('downloaded_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'financial_year', 'quarter']);
        });

        Schema::table('offline_payment_requests', function (Blueprint $table) {
            $table->string('bank_name', 80)->nullable()->after('transaction_ref_number');
            $table->string('branch', 80)->nullable()->after('bank_name');
            $table->string('our_bank_account', 80)->nullable()->after('branch');
            $table->string('cheque_number', 20)->nullable()->after('our_bank_account');
            $table->date('cheque_date')->nullable()->after('cheque_number');
            $table->string('card_last4', 4)->nullable()->after('cheque_date');
            $table->string('booking_reference', 40)->nullable()->after('card_last4');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->foreignId('account_manager_user_id')->nullable()->after('pan');
        });

        Schema::table('wallets', function (Blueprint $table) {
            $table->decimal('low_balance_alert_below', 12, 2)->nullable()->after('credit_status');
            $table->timestamp('low_balance_alerted_at')->nullable()->after('low_balance_alert_below');
        });
    }

    public function down(): void
    {
        Schema::table('wallets', function (Blueprint $table) {
            $table->dropColumn(['low_balance_alert_below', 'low_balance_alerted_at']);
        });
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('account_manager_user_id');
        });
        Schema::table('offline_payment_requests', function (Blueprint $table) {
            $table->dropColumn(['bank_name', 'branch', 'our_bank_account', 'cheque_number', 'cheque_date', 'card_last4', 'booking_reference']);
        });
        Schema::dropIfExists('tds_certificates');
        Schema::dropIfExists('commission_gst_claims');
    }
};
