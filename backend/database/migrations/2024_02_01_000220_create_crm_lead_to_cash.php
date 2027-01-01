<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CRM lead to cash (Jan 2027): a lead is worked through stages (new, contacted,
 * prospect, quoted, payment requested, won, lost), assigned to a staff member,
 * with notes and follow-ups (lead_activities). Staff send the customer a
 * payment request (payment_requests): a gateway link by email or WhatsApp.
 * Paying it confirms the booking that the request holds, which then runs the
 * normal booking process: invoice, ledger, booking accounts, money audit trail.
 *
 * Tax on a request: GST only on our service charge. Embassy / visa fees and
 * other amounts paid on the customer's behalf (pass_through_amount) carry no
 * GST and show on the invoice as reimbursements (pure agent).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_leads', function (Blueprint $table) {
            $table->string('stage', 20)->default('new')->index();
            $table->foreignId('assigned_to')->nullable()->index();
            $table->timestamp('follow_up_at')->nullable()->index();
            $table->string('module', 20)->nullable();
            $table->decimal('estimated_value', 12, 2)->nullable();
            $table->string('lost_reason', 191)->nullable();
            $table->foreignId('quote_id')->nullable();
            $table->foreignId('booking_id')->nullable();
            $table->timestamp('prospect_at')->nullable();
            $table->timestamp('won_at')->nullable();
            $table->timestamp('lost_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->json('details')->nullable();
        });

        Schema::create('lead_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->index();
            $table->foreignId('user_id')->nullable();
            $table->string('kind', 30);          // note, call, email, whatsapp, meeting, stage, assign, follow_up, quote, payment_request, payment, booking
            $table->text('body')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::create('payment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index();
            $table->foreignId('lead_id')->nullable()->index();
            $table->foreignId('quote_id')->nullable();
            $table->foreignId('booking_id')->nullable()->index();
            $table->foreignId('payment_transaction_id')->nullable();
            $table->string('code', 24)->unique();
            $table->string('token', 40)->unique();
            $table->string('module', 20);
            $table->string('title', 191);
            $table->text('description')->nullable();
            $table->string('customer_name', 191);
            $table->string('customer_email', 191)->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->date('travel_date')->nullable();
            $table->unsignedSmallInteger('travellers')->default(1);
            $table->string('currency', 3)->default('INR');
            $table->decimal('pass_through_amount', 12, 2)->default(0);   // embassy / visa fee etc.: no GST
            $table->string('pass_through_label', 120)->nullable();
            $table->decimal('supplier_cost', 12, 2)->default(0);         // other cost inside the service charge (ours to pay)
            $table->decimal('service_charge', 12, 2)->default(0);        // our charge before GST
            $table->decimal('gst_rate', 5, 2)->default(18);
            $table->decimal('gst_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2);
            $table->string('status', 20)->default('draft')->index();    // draft, sent, viewed, paid, expired, cancelled
            $table->json('sent_channels')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('viewed_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_requests');
        Schema::dropIfExists('lead_activities');
        Schema::table('marketing_leads', function (Blueprint $table) {
            $table->dropColumn(['stage', 'assigned_to', 'follow_up_at', 'module', 'estimated_value', 'lost_reason', 'quote_id', 'booking_id',
                'prospect_at', 'won_at', 'lost_at', 'last_activity_at', 'details']);
        });
    }
};
