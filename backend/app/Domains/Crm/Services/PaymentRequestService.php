<?php

namespace App\Domains\Crm\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Crm\Models\PaymentRequest;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Payments\Exceptions\PaymentNotVerifiedException;
use App\Domains\Payments\Models\PaymentMethodRoute;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\CardFeeService;
use App\Domains\Payments\Services\PaymentGatewayService;
use App\Domains\Settings\Services\TaxService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use App\Support\TenantMailBranding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Payment requests (CRM): staff ask a customer to pay by a gateway link sent by
 * email or WhatsApp; the paid link becomes a confirmed booking.
 *
 *  create()   works out GST on our service charge only, holds a booking for the
 *             amount (status held, so it is on Bookings with its code from the start)
 *             and opens a pending payment on it.
 *  send()     email / WhatsApp / SMS through Admin settings → Messages ("Payment request").
 *             Without a WhatsApp provider it gives staff a WhatsApp link to send from their own phone.
 *  checkout() opens the gateway (Razorpay / Cashfree / others, the same as website bookings).
 *  complete() checks the payment with the gateway and confirms the booking. From there the
 *             normal booking process runs: invoice (visa and holiday at confirm, other services
 *             when ticketed), ledger and booking accounts, money audit trail, commission, emails.
 *             Called by the customer's page and, if the customer closed it after paying, by the
 *             crm:payment-requests command from the gateway's webhook.
 *  cancel() / expire()  release the held booking quietly (the customer is not told about a
 *             booking they never made).
 */
class PaymentRequestService
{
    public function __construct(
        protected PaymentGatewayService $payments,
        protected BookingStatusService $status,
        protected LeadPipelineService $pipeline,
    ) {}

    /** GST on the service charge only; pass-through amounts carry none. */
    public static function price(float $passThrough, float $supplierCost, float $serviceCharge, float $rate): array
    {
        $gst = round(max(0, $serviceCharge) * $rate / 100, 2);

        return [
            'pass_through_amount' => round($passThrough, 2), 'supplier_cost' => round($supplierCost, 2), 'service_charge' => round($serviceCharge, 2),
            'gst_rate' => $rate, 'gst_amount' => $gst, 'total_amount' => round($passThrough + $supplierCost + $serviceCharge + $gst, 2),
        ];
    }

    public function gstRate(string $module): float
    {
        return $module === Booking::MODULE_VISA ? \App\Domains\Visa\Services\VisaServiceFee::gstPercent() : app(TaxService::class)->gstRate($module);
    }

    /**
     * Visa prices from the visa catalogue for a country, per traveller: the embassy fee
     * (pass-through) and our service charge. Used to fill the request form for a visa lead.
     */
    public function visaPrice(string $country, int $travellers = 1): ?array
    {
        $p = \App\Domains\Visa\Models\VisaProduct::query()->where('destination_country', strtoupper($country))
            ->where('status', \App\Domains\Visa\Models\VisaProduct::STATUS_ACTIVE)->whereNotNull('government_fee')->orderBy('sell_price')->first();
        if (! $p) {
            return null;
        }
        $n = max(1, $travellers);
        $fee = (float) ($p->service_fee ?? \App\Domains\Visa\Services\VisaServiceFee::forCountry($p->destination_country));

        return [
            'visa_product_id' => $p->id, 'title' => trim(($p->destination_country_name ?? $p->destination_country).' '.($p->visa_type ?? 'visa')),
            'pass_through_label' => 'Embassy visa fee', 'pass_through_amount' => round((float) $p->government_fee * $n, 2),
            'service_charge' => round($fee * $n, 2), 'supplier_cost' => round(max(0, (float) ($p->net_price ?? $p->government_fee) - (float) $p->government_fee) * $n, 2),
            'travellers' => $n,
        ];
    }

    /**
     * @param  array{module: string, title: string, description?: ?string, customer_name: string, customer_email?: ?string, customer_phone?: ?string,
     *               travel_date?: ?string, travellers?: int, traveller_names?: array<int,string>, pass_through_amount?: float, pass_through_label?: ?string,
     *               supplier_cost?: float, service_charge: float, expires_in_days?: int, quote_id?: ?int, tenant_id?: ?int}  $d
     */
    public function create(User $by, array $d, ?Lead $lead = null): PaymentRequest
    {
        if (! in_array($d['module'], Tenant::ALL_MODULES, true)) {
            throw ValidationException::withMessages(['module' => 'Pick the service this payment is for.']);
        }
        if (empty($d['customer_email']) && empty($d['customer_phone'])) {
            throw ValidationException::withMessages(['customer_email' => 'Add the customer\'s email or mobile number, so the link can reach them.']);
        }
        $rate = $this->gstRate($d['module']);
        $money = self::price((float) ($d['pass_through_amount'] ?? 0), (float) ($d['supplier_cost'] ?? 0), (float) $d['service_charge'], $rate);
        if ($money['total_amount'] <= 0) {
            throw ValidationException::withMessages(['service_charge' => 'The amount to pay must be more than zero.']);
        }
        $tenant = $this->tenantFor($by, $lead, $d['tenant_id'] ?? null);
        $names = array_values(array_filter(array_map(fn ($n) => trim((string) $n), (array) ($d['traveller_names'] ?? []))));
        $travellers = max(1, (int) ($d['travellers'] ?? count($names) ?: 1));
        $customer = $lead?->user_id ? User::query()->where('id', $lead->user_id)->where('role', User::ROLE_CUSTOMER)->where('tenant_id', $tenant->id)->first() : null;

        return DB::transaction(function () use ($by, $d, $lead, $money, $tenant, $names, $travellers, $customer) {
            $pr = new PaymentRequest([
                'tenant_id' => $tenant->id, 'lead_id' => $lead?->id, 'quote_id' => $d['quote_id'] ?? null, 'module' => $d['module'],
                'title' => mb_substr($d['title'], 0, 191), 'description' => $d['description'] ?? null,
                'customer_name' => mb_substr($d['customer_name'], 0, 191), 'customer_email' => $d['customer_email'] ?? null, 'customer_phone' => $d['customer_phone'] ?? null,
                'travel_date' => $d['travel_date'] ?? null, 'travellers' => $travellers, 'currency' => 'INR',
                'pass_through_label' => $money['pass_through_amount'] > 0 ? mb_substr((string) (($d['pass_through_label'] ?? '') ?: ($d['module'] === Booking::MODULE_VISA ? 'Embassy visa fee' : 'Amount paid on your behalf')), 0, 120) : null,
                'status' => PaymentRequest::STATUS_DRAFT, 'expires_at' => now()->addDays(max(1, min(30, (int) ($d['expires_in_days'] ?? 3))))->endOfDay(),
                'created_by' => $by->id,
            ] + $money);
            $pr->save();

            $booking = Booking::withoutTenantScope()->create([
                'tenant_id' => $tenant->id,
                'agent_tenant_id' => in_array($tenant->type, [Tenant::TYPE_AGENT, Tenant::TYPE_SUB_AGENT], true) ? $tenant->id : null,
                'channel' => Booking::channelForTenant($tenant), 'created_by_user_id' => $customer?->id ?? $by->id, 'module' => $d['module'],
                'is_international' => $d['module'] === Booking::MODULE_VISA, 'supplier_code' => 'OFFLINE', 'status' => Booking::STATUS_CART,
                'gross_amount' => $money['total_amount'], 'supplier_net_amount' => round($money['pass_through_amount'] + $money['supplier_cost'], 2),
                // Our charge with its GST: the only taxable part (TaxService::invoiceFor taxes the markup alone).
                'markup_amount' => round($money['service_charge'] + $money['gst_amount'], 2), 'commission_amount' => 0,
                'currency' => 'INR', 'total_amount' => $money['total_amount'], 'passenger_count' => $travellers,
                'travel_date_start' => $d['travel_date'] ?? now()->toDateString(),
                'contact_email' => $d['customer_email'] ?? null, 'contact_phone' => $d['customer_phone'] ?? null,
                'metadata' => [
                    'payment_request_id' => $pr->id, 'payment_request_code' => $pr->code, 'lead_id' => $lead?->id, 'crm' => true,
                    'title' => $pr->title, 'notes' => $pr->description, 'supplier_name' => $pr->pass_through_label ?: 'FyndMyTrip',
                    'pass_through_amount' => $money['pass_through_amount'], 'pass_through_label' => $pr->pass_through_label,
                    'service_charge' => $money['service_charge'], 'service_gst_rate' => $money['gst_rate'], 'service_gst_amount' => $money['gst_amount'],
                    'guest_name' => $pr->customer_name, 'entered_by' => $by->id, 'fraud_checked_at' => 'crm',
                    // The link itself is the reminder: the general "pay for your held booking" email is not sent.
                    'payment_reminder_sent_at' => 'payment_request',
                ],
            ]);
            foreach ($names ?: [$pr->customer_name] as $i => $name) {
                if ($i >= $travellers) {
                    break;
                }
                $parts = preg_split('/\s+/', $name, 2);
                $booking->passengers()->create(['name' => $name, 'first_name' => $parts[0], 'last_name' => $parts[1] ?? '', 'passenger_type' => 'adult']);
            }
            $booking = $this->status->transition($booking, Booking::STATUS_HELD, $by, "Payment request {$pr->code}");
            $txn = $this->payments->initiate($booking, number_format($money['total_amount'], 2, '.', ''));
            $pr->forceFill(['booking_id' => $booking->id, 'payment_transaction_id' => $txn->id])->save();

            if ($lead) {
                $this->pipeline->log($lead, $by, 'payment_request', "Payment request {$pr->code} made for ".self::inr($money['total_amount'])." (booking {$booking->booking_code})", ['payment_request_id' => $pr->id, 'booking_id' => $booking->id]);
                $this->pipeline->advance($lead, $by, Lead::STAGE_PAYMENT_REQUESTED);
            }

            return $pr->fresh();
        });
    }

    /**
     * Sends the link on the chosen channels. Returns per channel: sent, failed, no_provider
     * (no WhatsApp/SMS provider connected) or no_contact, and for WhatsApp a wa.me link
     * staff can use from their own phone when no provider is connected.
     *
     * @param  string[]  $channels
     * @return array<string, array{status: string, link?: string}>
     */
    public function send(PaymentRequest $pr, User $by, array $channels): array
    {
        if (! $pr->isOpen()) {
            throw ValidationException::withMessages(['status' => 'This request is '.$pr->status.'. Make a new one to ask again.']);
        }
        $notify = app(NotificationService::class);
        $tenant = $pr->tenant;
        $vars = $this->vars($pr);
        $out = [];
        foreach (array_unique(array_intersect($channels, ['email', 'whatsapp', 'sms'])) as $ch) {
            $to = $ch === 'email' ? $pr->customer_email : $pr->customer_phone;
            if (! $to) {
                $out[$ch] = ['status' => 'no_contact'];

                continue;
            }
            $log = null;
            try {
                $log = $notify->send('payment_request', $ch, $to, $vars, $tenant, $pr->booking_id);
            } catch (Throwable $e) {
                Log::warning("Payment request {$pr->code} {$ch} failed: ".$e->getMessage());
            }
            $out[$ch] = ['status' => $log ? ($log->status === 'sent' ? 'sent' : 'failed') : 'no_provider'];
            if ($ch === 'whatsapp' && $out[$ch]['status'] !== 'sent') {
                $out[$ch]['link'] = $this->whatsAppLink($pr, $vars);
            }
        }
        $sent = array_keys(array_filter($out, fn ($r) => $r['status'] === 'sent'));
        $pr->forceFill([
            'sent_channels' => array_values(array_unique(array_merge($pr->sent_channels ?? [], $sent))),
            'sent_at' => $sent ? now() : $pr->sent_at,
            'status' => $sent && $pr->status === PaymentRequest::STATUS_DRAFT ? PaymentRequest::STATUS_SENT : $pr->status,
        ])->save();
        if ($pr->lead) {
            $this->pipeline->log($pr->lead, $by, 'payment_request', "Payment link {$pr->code} ".($sent ? 'sent by '.implode(' and ', $sent) : 'not sent: '.collect($out)->map(fn ($r, $k) => "{$k} {$r['status']}")->implode(', ')), ['payment_request_id' => $pr->id, 'result' => $out]);
        }

        return $out;
    }

    /** A wa.me link with the message filled in, for staff to send from their own WhatsApp. */
    public function whatsAppLink(PaymentRequest $pr, ?array $vars = null): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $pr->customer_phone);
        if (strlen($digits) < 10) {
            return null;
        }
        $vars ??= $this->vars($pr);
        $template = app(NotificationService::class)->templateFor('payment_request', 'whatsapp', $pr->tenant);
        $text = $template ? NotificationService::render($template['body'], $vars) : "{$vars['customer_name']}, please pay {$vars['amount']} for {$vars['title']}: {$vars['pay_url']}";

        return 'https://wa.me/'.(strlen($digits) === 10 ? '91'.$digits : $digits).'?text='.rawurlencode($text);
    }

    public function vars(PaymentRequest $pr): array
    {
        $brand = TenantMailBranding::resolve($pr->tenant);
        $tz = config('app.display_timezone', 'Asia/Kolkata');
        $payUrl = $pr->payUrl();

        return [
            'customer_name' => $pr->customer_name, 'title' => $pr->title, 'request_code' => $pr->code,
            'booking_code' => (string) ($pr->booking?->booking_code ?? ''), 'amount' => self::inr((float) $pr->total_amount),
            'breakdown' => $this->breakdownText($pr), 'pay_url' => $payUrl,
            // The WhatsApp template's Pay now button is approved as https://<site>/{{1}}; the
            // catalogue takes the site from manage_url and sends the rest of pay_url (pay/<token>).
            'manage_url' => self::siteOf($payUrl).'/my-trips',
            'expires' => $pr->expires_at?->timezone($tz)->format('d M Y') ?? '', 'brand_name' => $brand['brand_name'] ?? 'FyndMyTrip',
        ];
    }

    /** https://host of a link (the tenant's website). */
    public static function siteOf(string $url): string
    {
        $p = parse_url($url);

        return isset($p['host']) ? ($p['scheme'] ?? 'https').'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '') : rtrim((string) config('app.frontend_url'), '/');
    }

    public function breakdownText(PaymentRequest $pr): string
    {
        $lines = [];
        foreach ($this->lines($pr) as $l) {
            $lines[] = $l['label'].': '.self::inr($l['amount']);
        }

        return implode("\n", $lines);
    }

    /** Price lines the customer sees (pay page, email). */
    public function lines(PaymentRequest $pr): array
    {
        $rows = [];
        if ((float) $pr->pass_through_amount > 0) {
            $rows[] = ['label' => $pr->pass_through_label.' (paid on your behalf, no GST)', 'amount' => (float) $pr->pass_through_amount, 'kind' => 'pass_through'];
        }
        $fee = (float) $pr->service_charge + (float) $pr->supplier_cost;
        if ($fee > 0) {
            $rows[] = ['label' => 'Service charge', 'amount' => round($fee, 2), 'kind' => 'service'];
        }
        if ((float) $pr->gst_amount > 0) {
            $rows[] = ['label' => 'GST '.rtrim(rtrim(number_format((float) $pr->gst_rate, 2), '0'), '.').'% on the service charge', 'amount' => (float) $pr->gst_amount, 'kind' => 'gst'];
        }

        return $rows;
    }

    public function markViewed(PaymentRequest $pr): void
    {
        if (! $pr->viewed_at) {
            $pr->forceFill(['viewed_at' => now(), 'status' => in_array($pr->status, [PaymentRequest::STATUS_DRAFT, PaymentRequest::STATUS_SENT], true) ? PaymentRequest::STATUS_VIEWED : $pr->status])->save();
            if ($pr->lead) {
                $this->pipeline->log($pr->lead, null, 'payment_request', "The customer opened payment link {$pr->code}", ['payment_request_id' => $pr->id]);
            }
        }
    }

    /** Opens the gateway for the customer's chosen method. */
    public function checkout(PaymentRequest $pr, string $method, ?string $returnUrl): array
    {
        [$booking, $txn] = $this->payable($pr);
        $result = $this->payments->checkout($booking, $txn, $method, null, [
            'reference' => $booking->booking_code ?? $pr->code,
            'brand_name' => TenantMailBranding::resolve($booking->tenant)['brand_name'] ?? 'FyndMyTrip',
            'description' => mb_substr($pr->title, 0, 120).' ('.$pr->code.')',
            'email' => $pr->customer_email, 'name' => $pr->customer_name, 'phone' => $pr->customer_phone,
            'return_url' => $returnUrl ?: rtrim((string) config('app.frontend_url'), '/').'/payment-return.html',
        ]);

        return $result + ['transaction_id' => $txn->id];
    }

    /**
     * Checks the payment with the gateway and confirms the booking. Safe to call more
     * than once (page and webhook): the second call finds the request paid and returns it.
     */
    public function complete(PaymentRequest $pr, ?string $method = null): PaymentRequest
    {
        $lock = DB::transaction(fn () => PaymentRequest::query()->lockForUpdate()->find($pr->id));
        if ($lock->status === PaymentRequest::STATUS_PAID) {
            return $lock;
        }
        [$booking, $txn] = $this->payable($lock, allowExpired: true);
        $method = in_array($method, PaymentMethodRoute::METHODS, true) ? $method : ($txn->method ?: PaymentMethodRoute::METHOD_UPI);

        DB::transaction(function () use ($booking, $txn, $method) {
            $payable = $booking->recalculateTotal();
            $this->payments->settle($txn, $booking->tenant, $method);
            $booking->total_amount = app(CardFeeService::class)->totalWithFee($booking, (string) $payable);
            $booking->save();
        });

        $creator = $lock->creator;
        $booking = $this->status->transition($booking->fresh(), Booking::STATUS_CONFIRMED, null, "Paid by payment link {$lock->code}");
        try {
            app(\App\Domains\Commission\Services\CommissionService::class)->applyCommission($booking);
        } catch (Throwable $e) {
            Log::warning("Commission for payment request {$lock->code} failed: ".$e->getMessage());
        }
        $lock->forceFill(['status' => PaymentRequest::STATUS_PAID, 'paid_at' => now()])->save();

        if ($lead = $lock->lead) {
            $lead->forceFill(['booking_id' => $booking->id])->save();
            $this->pipeline->log($lead, null, 'payment', 'Paid '.self::inr((float) $lock->total_amount)." by {$method} (payment link {$lock->code}). Booking {$booking->booking_code} confirmed.", ['payment_request_id' => $lock->id, 'booking_id' => $booking->id, 'transaction_id' => $txn->id]);
            $this->pipeline->advance($lead, null, Lead::STAGE_WON);
        }
        if (class_exists(\App\Domains\Notifications\Services\InAppNotifier::class)) {
            $who = collect([$creator, $lock->lead?->assignee])->filter();
            app(\App\Domains\Notifications\Services\InAppNotifier::class)->notify($who, 'payment_request_paid', "Paid: {$lock->customer_name}",
                self::inr((float) $lock->total_amount)." for {$lock->title}. Booking {$booking->booking_code}.", '/payment-requests', 'payment_request', $lock->id);
        }

        return $lock->fresh();
    }

    public function cancel(PaymentRequest $pr, User $by, ?string $reason = null): PaymentRequest
    {
        if (! in_array($pr->status, PaymentRequest::OPEN, true) && $pr->status !== PaymentRequest::STATUS_EXPIRED) {
            throw ValidationException::withMessages(['status' => 'Only an unpaid request can be cancelled.']);
        }
        $this->release($pr, $by, 'Payment request cancelled'.($reason ? ': '.$reason : ''));
        $pr->forceFill(['status' => PaymentRequest::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
        if ($pr->lead) {
            $this->pipeline->log($pr->lead, $by, 'payment_request', "Payment request {$pr->code} cancelled".($reason ? ": {$reason}" : ''), ['payment_request_id' => $pr->id]);
        }

        return $pr->fresh();
    }

    /** Open requests past their date: expired, and their held booking released. Returns how many. */
    public function expireDue(): int
    {
        $n = 0;
        PaymentRequest::query()->whereIn('status', PaymentRequest::OPEN)->where('expires_at', '<', now())->orderBy('id')
            ->chunkById(100, function ($rows) use (&$n) {
                foreach ($rows as $pr) {
                    if ($this->paymentArrived($pr)) {
                        continue; // paid at the last minute: complete() takes it
                    }
                    try {
                        $this->release($pr, null, "Payment request {$pr->code} expired");
                        $pr->forceFill(['status' => PaymentRequest::STATUS_EXPIRED])->save();
                        if ($pr->lead) {
                            $this->pipeline->log($pr->lead, null, 'payment_request', "Payment link {$pr->code} expired unpaid", ['payment_request_id' => $pr->id]);
                        }
                        $n++;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        return $n;
    }

    /**
     * Requests whose gateway reported the money (webhook or the gateway's return page)
     * but whose customer never came back to the page: confirmed here. Returns how many.
     */
    public function completeArrived(): int
    {
        $n = 0;
        $ids = PaymentTransaction::withoutTenantScope()->where('status', PaymentTransaction::STATUS_INITIATED)->whereNotNull('gateway_payment_id')->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }
        foreach (PaymentRequest::query()->whereIn('payment_transaction_id', $ids)->whereIn('status', [...PaymentRequest::OPEN, PaymentRequest::STATUS_EXPIRED])->get() as $pr) {
            try {
                $this->complete($pr);
                $n++;
            } catch (PaymentNotVerifiedException $e) {
                Log::info("Payment request {$pr->code}: not confirmed yet ({$e->getMessage()})");
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    public function paymentArrived(PaymentRequest $pr): bool
    {
        return PaymentTransaction::withoutTenantScope()->whereKey($pr->payment_transaction_id)
            ->where(fn ($q) => $q->whereNotNull('gateway_payment_id')->orWhere('status', PaymentTransaction::STATUS_SUCCESS))->exists();
    }

    /** @return array{0: Booking, 1: PaymentTransaction} */
    protected function payable(PaymentRequest $pr, bool $allowExpired = false): array
    {
        if ($pr->status === PaymentRequest::STATUS_PAID) {
            throw new PaymentNotVerifiedException('This payment has already been made. Thank you.');
        }
        if (! $allowExpired && ! $pr->isOpen()) {
            throw new PaymentNotVerifiedException($pr->status === PaymentRequest::STATUS_CANCELLED ? 'This payment link was cancelled. Please ask us for a new one.' : 'This payment link has expired. Please ask us for a new one.');
        }
        $booking = Booking::withoutTenantScope()->with('tenant')->find($pr->booking_id);
        if (! $booking || $booking->status !== Booking::STATUS_HELD) {
            throw new PaymentNotVerifiedException('This payment link can no longer be paid. Please ask us for a new one.');
        }
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)->where('status', PaymentTransaction::STATUS_INITIATED)->latest('id')->first()
            ?? $this->payments->initiate($booking, (string) $booking->recalculateTotal());
        if ((int) $pr->payment_transaction_id !== (int) $txn->id) {
            $pr->forceFill(['payment_transaction_id' => $txn->id])->save();
        }

        return [$booking, $txn];
    }

    /** Cancels the held booking without telling the customer (they never made a booking). */
    protected function release(PaymentRequest $pr, ?User $by, string $reason): void
    {
        $booking = Booking::withoutTenantScope()->find($pr->booking_id);
        if (! $booking || $booking->status !== Booking::STATUS_HELD) {
            return;
        }
        if ($this->paymentArrived($pr)) {
            throw ValidationException::withMessages(['status' => 'The customer has already paid on the gateway. Refresh in a minute: the booking is being confirmed.']);
        }
        $booking->forceFill(['metadata' => array_merge($booking->metadata ?? [], ['silent' => true])])->saveQuietly();
        $this->status->transition($booking, Booking::STATUS_CANCELLED, $by, $reason);
        PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)->where('status', PaymentTransaction::STATUS_INITIATED)
            ->update(['status' => PaymentTransaction::STATUS_FAILED]);
    }

    protected function tenantFor(User $by, ?Lead $lead, $tenantId): Tenant
    {
        $id = $lead?->tenant_id ?? ($by->isPlatformStaff() ? $tenantId : null) ?? $by->tenant_id;
        $tenant = Tenant::query()->find($id) ?? Tenant::query()->where('type', Tenant::TYPE_MASTER)->firstOrFail();
        abort_unless($by->isPlatformStaff() || (int) $tenant->id === (int) $by->tenant_id, 403, 'You can only ask for payments for your own account.');

        return $tenant;
    }

    public static function inr(float $n): string
    {
        return '₹'.number_format($n, 2);
    }
}
