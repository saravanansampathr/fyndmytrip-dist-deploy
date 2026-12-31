<?php

namespace App\Domains\PartnerFinance\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\GstService;
use App\Domains\Commission\Models\CommissionCredit;
use App\Domains\Pricing\Services\OwnMarkupService;
use App\Domains\Settings\Models\InvoiceDocument;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Settings\Services\TaxService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Release gaps-5 (Dec 31 2026): three things no other B2B travel portal in India
 * gives its partners or its own finance team.
 *
 *  - earnings(): net-net margin per booking. What the customer paid, what the
 *    booking cost the partner, its own markup, commission after TDS, the TDS it
 *    can claim back in its tax return, and the GST it can claim on commission.
 *  - gstMatch(): our GST invoices and credit notes to the partner for a month, set
 *    against the partner's GSTR-2B download, so it sees which input credit it can
 *    take now and which is still missing.
 *  - creditSuggestions(): for finance, a suggested credit limit per partner from
 *    the last 90 days of spend and how on time its credit bills were paid. Only a
 *    suggestion: limits still change on Credit management, through money approvals.
 */
class PartnerInsightsService
{
    public const COUNTED = [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED, Booking::STATUS_CANCELLED, Booking::STATUS_REFUNDED];

    public function __construct(
        protected OwnMarkupService $ownMarkup,
        protected SettingsService $settings,
        protected TaxService $tax,
        protected CreditBillService $bills,
    ) {}

    /* ------------------------------------------------------------------ */

    public function earnings(Tenant $tenant, Carbon $from, Carbon $to, ?User $only = null): array
    {
        $bookings = Booking::withoutTenantScope()->where('tenant_id', $tenant->id)
            ->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', '!=', Booking::CHANNEL_DIRECT))
            ->whereIn('status', self::COUNTED)
            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->when($only, fn ($q) => $q->where('created_by_user_id', $only->id))
            ->orderByDesc('created_at')->limit(2000)->get();
        $credits = CommissionCredit::query()->whereIn('booking_id', $bookings->pluck('id'))->get()->keyBy('booking_id');
        $gstOn = (bool) $this->settings->value('finance', 'commission_gst_claim.enabled', false);
        $gstRate = (float) $this->settings->value('finance', 'commission_gst_claim.rate', 18);

        $rows = [];
        $totals = ['bookings' => 0, 'customer_paid' => 0.0, 'your_cost' => 0.0, 'markup' => 0.0, 'commission_net' => 0.0, 'tds' => 0.0, 'gst_on_commission' => 0.0, 'net_earning' => 0.0];
        $byMonth = [];
        $byModule = [];
        foreach ($bookings as $b) {
            $cancelled = in_array($b->status, [Booking::STATUS_CANCELLED, Booking::STATUS_REFUNDED], true);
            $c = $credits->get($b->id);
            $gross = (float) ($c?->gross_amount ?? $c?->amount ?? 0);
            $net = (float) ($c?->amount ?? 0) - (float) ($c?->reversed_amount ?? 0);
            $tds = (float) ($c?->tds_amount ?? 0);
            if ($c && $c->reversed_at && (float) $c->reversed_amount >= (float) $c->amount) {
                $tds = 0.0; // the whole commission was taken back, and its TDS with it
                $gross = 0.0;
            }
            $markup = $cancelled ? 0.0 : (float) $this->ownMarkup->forBooking($b)['amount'] - (float) $this->ownMarkup->discountFor($b);
            $customerPaid = $cancelled ? 0.0 : (float) $this->ownMarkup->customerTotal($b);
            $cost = $cancelled ? 0.0 : (float) $b->total_amount;
            $gst = $gstOn ? round($gross * $gstRate / 100, 2) : 0.0;
            $earning = round($markup + $net, 2);
            $row = [
                'id' => $b->id, 'booking' => $b->booking_code ?: $b->booking_reference, 'date' => $b->created_at?->toDateString(), 'module' => $b->module,
                'status' => $b->status, 'customer_paid' => round($customerPaid, 2), 'your_cost' => round($cost, 2), 'markup' => round($markup, 2),
                'commission_net' => round($net, 2), 'tds' => round($tds, 2), 'gst_on_commission' => $gst, 'net_earning' => $earning,
                'margin_percent' => $customerPaid > 0 ? round($earning / $customerPaid * 100, 2) : null,
            ];
            $rows[] = $row;
            foreach (['customer_paid', 'your_cost', 'markup', 'commission_net', 'tds', 'gst_on_commission', 'net_earning'] as $k) {
                $totals[$k] += $row[$k];
            }
            $totals['bookings']++;
            $m = substr((string) $row['date'], 0, 7);
            $byMonth[$m] = ($byMonth[$m] ?? 0) + $earning;
            $byModule[$b->module] = ($byModule[$b->module] ?? 0) + $earning;
        }
        $totals = array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $totals);
        $totals['margin_percent'] = $totals['customer_paid'] > 0 ? round($totals['net_earning'] / $totals['customer_paid'] * 100, 2) : null;
        krsort($byMonth);
        arsort($byModule);

        return ['data' => $rows, 'totals' => $totals, 'by_month' => array_map(fn ($v) => round($v, 2), $byMonth),
            'by_module' => array_map(fn ($v) => round($v, 2), $byModule), 'gst_claim_on' => $gstOn];
    }

    /* ------------------------------------------------------------------ */

    /**
     * Our invoices and credit notes to the partner in a month, with the GST split, and,
     * when the partner gives its GSTR-2B (JSON from the GST portal, or CSV), how each matches.
     *
     * @param  array<int, array{number: string, igst: float, cgst: float, sgst: float}>|null  $twoB
     */
    public function gstMatch(Tenant $tenant, string $month, ?array $twoB = null): array
    {
        $from = Carbon::parse($month.'-01')->startOfMonth();
        $to = $from->copy()->endOfMonth();
        $ourGstin = GstService::gstin(Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('business_registration_no'));
        $theirGstin = GstService::gstin($tenant->business_registration_no);
        $interState = $ourGstin && $theirGstin ? substr($ourGstin, 0, 2) !== substr($theirGstin, 0, 2) : ($theirGstin ? substr($theirGstin, 0, 2) !== $this->tax->homeState() : false);

        $docs = InvoiceDocument::query()->join('bookings', 'bookings.id', '=', 'invoice_documents.booking_id')
            ->where('bookings.tenant_id', $tenant->id)
            ->whereBetween('invoice_documents.issued_at', [$from, $to])
            ->orderBy('invoice_documents.issued_at')
            ->get(['invoice_documents.*', 'bookings.booking_code', 'bookings.booking_reference']);

        $ours = [];
        foreach ($docs as $d) {
            $sign = $d->type === InvoiceDocument::TYPE_CREDIT_NOTE ? -1 : 1;
            $tax = round((float) $d->tax_amount, 2);
            $rate = (float) ($d->details['gst_rate'] ?? 18);
            $ours[] = [
                'number' => $d->number, 'type' => $d->type, 'date' => Carbon::parse($d->issued_at)->toDateString(),
                'booking' => $d->booking_code ?: $d->booking_reference,
                'taxable_value' => $rate > 0 ? round($sign * $tax * 100 / $rate, 2) : 0.0,
                'igst' => $interState ? $sign * $tax : 0.0,
                'cgst' => $interState ? 0.0 : $sign * round($tax / 2, 2),
                'sgst' => $interState ? 0.0 : $sign * round($tax - round($tax / 2, 2), 2),
                'total_tax' => $sign * $tax,
            ];
        }

        $result = ['data' => $ours, 'meta' => ['month' => $from->format('Y-m'), 'our_gstin' => $ourGstin, 'your_gstin' => $theirGstin, 'inter_state' => $interState,
            'note' => $theirGstin ? null : 'Your account has no GSTIN, so our invoices carry no GSTIN of yours and will not show in your GSTR-2B. Add it on your profile.']];
        if ($twoB === null) {
            return $result;
        }

        $theirs = [];
        foreach ($twoB as $t) {
            $theirs[self::key($t['number'])] = $t;
        }
        $summary = ['matched' => 0, 'amount_differs' => 0, 'missing_in_2b' => 0, 'tax_matched' => 0.0, 'tax_missing' => 0.0];
        foreach ($result['data'] as &$row) {
            $t = $theirs[self::key($row['number'])] ?? null;
            if (! $t) {
                $row['match'] = 'missing_in_2b';
                $summary['missing_in_2b']++;
                $summary['tax_missing'] += abs($row['total_tax']);

                continue;
            }
            $theirTax = round(abs($t['igst']) + abs($t['cgst']) + abs($t['sgst']), 2);
            $row['in_2b'] = ['igst' => $t['igst'], 'cgst' => $t['cgst'], 'sgst' => $t['sgst'], 'total_tax' => $theirTax];
            if (abs($theirTax - abs($row['total_tax'])) <= 1.0) {
                $row['match'] = 'matched';
                $summary['matched']++;
                $summary['tax_matched'] += abs($row['total_tax']);
            } else {
                $row['match'] = 'amount_differs';
                $summary['amount_differs']++;
            }
            unset($theirs[self::key($row['number'])]);
        }
        unset($row);
        $result['extra_in_2b'] = array_values($theirs);
        $result['summary'] = array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $summary);

        return $result;
    }

    protected static function key(string $number): string
    {
        return strtoupper(preg_replace('/[\s]+/', '', $number));
    }

    /**
     * Reads a GSTR-2B download: the GST portal's JSON (data.docdata.b2b[].inv[] and cdnr[].nt[]),
     * or a CSV with invoice number and IGST / CGST / SGST columns. Keeps only our GSTIN's rows
     * when the file says who the supplier is.
     *
     * @return array<int, array{number: string, igst: float, cgst: float, sgst: float}>
     */
    public function readTwoB(string $content, ?string $ourGstin): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $json = json_decode($content, true);
        $out = [];
        if (is_array($json)) {
            $doc = $json['data']['docdata'] ?? $json['docdata'] ?? $json;
            foreach (['b2b' => 'inv', 'b2ba' => 'inv', 'cdnr' => 'nt', 'cdnra' => 'nt'] as $section => $list) {
                foreach ((array) ($doc[$section] ?? []) as $supplier) {
                    if ($ourGstin && isset($supplier['ctin']) && strtoupper($supplier['ctin']) !== $ourGstin) {
                        continue;
                    }
                    foreach ((array) ($supplier[$list] ?? []) as $inv) {
                        $num = (string) ($inv['inum'] ?? $inv['ntnum'] ?? '');
                        if ($num === '') {
                            continue;
                        }
                        $items = isset($inv['items']) && is_array($inv['items']) ? $inv['items'] : [$inv];
                        $sum = fn ($k) => round(array_sum(array_map(fn ($i) => (float) ($i[$k] ?? 0), $items)), 2);
                        $out[] = ['number' => $num, 'igst' => $sum('igst'), 'cgst' => $sum('cgst'), 'sgst' => $sum('sgst')];
                    }
                }
            }

            return $out;
        }

        $lines = preg_split('/\r\n|\n|\r/', trim($content));
        $header = null;
        $col = [];
        foreach ($lines as $line) {
            $cells = str_getcsv($line);
            if ($header === null) {
                $lower = array_map(fn ($c) => strtolower(trim((string) $c)), $cells);
                $find = function (array $needles) use ($lower) {
                    foreach ($lower as $i => $c) {
                        foreach ($needles as $n) {
                            if (str_contains($c, $n)) {
                                return $i;
                            }
                        }
                    }

                    return null;
                };
                $num = $find(['invoice number', 'invoice no', 'note number', 'note no', 'inum', 'document number']);
                if ($num === null) {
                    continue; // title rows above the header
                }
                $header = $lower;
                $col = ['number' => $num, 'gstin' => $find(['gstin of supplier', 'supplier gstin', 'ctin']), 'igst' => $find(['integrated tax', 'igst']),
                    'cgst' => $find(['central tax', 'cgst']), 'sgst' => $find(['state/ut tax', 'state tax', 'sgst', 'utgst'])];

                continue;
            }
            $number = trim((string) ($cells[$col['number']] ?? ''));
            if ($number === '') {
                continue;
            }
            if ($ourGstin && $col['gstin'] !== null && strtoupper(trim((string) ($cells[$col['gstin']] ?? ''))) !== $ourGstin) {
                continue;
            }
            $money = fn ($k) => $col[$k] === null ? 0.0 : round((float) str_replace([',', '₹', ' '], '', (string) ($cells[$col[$k]] ?? '0')), 2);
            $out[] = ['number' => $number, 'igst' => $money('igst'), 'cgst' => $money('cgst'), 'sgst' => $money('sgst')];
        }
        abort_if($header === null, 422, 'That file has no invoice number column. Download GSTR-2B from the GST portal as JSON, or save the Excel as CSV.');

        return $out;
    }

    /* ------------------------------------------------------------------ */

    public function creditSuggestions(?string $search = null): array
    {
        $since = now()->subDays(90);
        $users = User::query()->whereIn('role', [User::ROLE_AGENT, User::ROLE_SUB_AGENT, User::ROLE_PARTNER_ADMIN])
            ->when($search, fn ($q) => $q->where(fn ($s) => $s->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%')))
            ->limit(300)->get(['id', 'name', 'email', 'tenant_id', 'role'])->keyBy('id');
        $wallets = Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_USER)->whereIn('owner_id', $users->keys())->get();
        $wallets->each(fn (Wallet $w) => $w->setRelation('owner', $users->get($w->owner_id)));
        $tenants = Tenant::query()->whereIn('id', $wallets->pluck('owner.tenant_id')->filter())->get(['id', 'name', 'created_at'])->keyBy('id');

        $rows = [];
        foreach ($wallets as $w) {
            $spent = (float) WalletLedgerEntry::query()->where('wallet_id', $w->id)->where('entry_type', WalletLedgerEntry::DEBIT)
                ->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->where('created_at', '>=', $since)->sum('amount');
            $count = (int) WalletLedgerEntry::query()->where('wallet_id', $w->id)->where('entry_type', WalletLedgerEntry::DEBIT)
                ->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->where('created_at', '>=', $since)->count();
            $tenant = $tenants->get($w->owner?->tenant_id);
            $ageDays = $tenant?->created_at ? (int) $tenant->created_at->diffInDays(now()) : 0;
            $bills = $this->bills->forWallet($w, true);
            $paid = array_filter($bills['bills'], fn ($b) => $b['settled_on'] !== null);
            $onTime = array_filter($paid, fn ($b) => $b['settled_on'] <= $b['due_date']);
            $maxLate = 0;
            foreach ($paid as $b) {
                $maxLate = max($maxLate, (int) Carbon::parse($b['due_date'])->diffInDays(Carbon::parse($b['settled_on']), false));
            }
            $overdue = (float) $bills['summary']['overdue'];
            $current = (float) $w->credit_limit;
            $monthly = round($spent / 3, 2);
            $onTimeShare = count($paid) ? count($onTime) / count($paid) : null;

            [$suggested, $reason] = $this->suggest($w, $monthly, $count, $ageDays, $onTimeShare, $maxLate, $overdue, $current);
            if ($suggested === null && $current <= 0 && $count === 0) {
                continue; // no credit and no bookings: nothing to say
            }
            $rows[] = [
                'wallet_id' => $w->id, 'user_id' => $w->owner?->id, 'name' => $w->owner?->name, 'email' => $w->owner?->email, 'account' => $tenant?->name,
                'current_limit' => round($current, 2), 'credit_terms' => $w->credit_terms, 'spend_90_days' => round($spent, 2), 'bookings_90_days' => $count,
                'average_month' => $monthly, 'bills_paid' => count($paid), 'paid_on_time_percent' => $onTimeShare === null ? null : round($onTimeShare * 100),
                'most_days_late' => max(0, $maxLate), 'overdue_now' => round($overdue, 2), 'account_age_days' => $ageDays,
                'suggested_limit' => $suggested, 'change' => $suggested === null ? null : round($suggested - $current, 2), 'reason' => $reason,
            ];
        }
        usort($rows, fn ($a, $b) => abs((float) ($b['change'] ?? 0)) <=> abs((float) ($a['change'] ?? 0)));

        return $rows;
    }

    /** @return array{0: ?float, 1: string} */
    protected function suggest(Wallet $w, float $monthly, int $count, int $ageDays, ?float $onTime, int $maxLate, float $overdue, float $current): array
    {
        if ($overdue > 0) {
            return [$current, 'Has overdue credit now. Keep the limit until it is paid; no increase.'];
        }
        if ($ageDays < 30 || $count < 3) {
            return [null, 'Not enough history yet (under 30 days or fewer than 3 bookings in 90 days).'];
        }
        // How many days of spend the terms let it carry before paying.
        $cover = match ($w->credit_terms) {
            Wallet::CREDIT_TERMS_WEEKLY => 0.35,
            Wallet::CREDIT_TERMS_BIWEEKLY => 0.6,
            Wallet::CREDIT_TERMS_MONTHLY => 1.1,
            default => 0.5,
        };
        [$factor, $why] = match (true) {
            $onTime === null => [0.6, 'No credit bills paid yet, so a careful start'],
            $onTime >= 0.95 && $maxLate <= 2 => [1.0, 'Pays its credit bills on time'],
            $onTime >= 0.8 && $maxLate <= 10 => [0.7, 'Mostly on time, a few late payments'],
            default => [0.4, 'Often pays late (up to '.$maxLate.' days)'],
        };
        $raw = $monthly * $cover * $factor;
        $suggested = max(0, round($raw / 5000) * 5000);
        // Never more than double the current limit in one step, and say when it should come down.
        if ($current > 0 && $suggested > $current * 2) {
            $suggested = $current * 2;
        }

        return [(float) $suggested, $why.'; about ₹'.number_format($monthly, 0).' booked a month; '.str_replace('_', ' ', (string) $w->credit_terms).' terms.'];
    }
}
