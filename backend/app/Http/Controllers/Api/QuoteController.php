<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Quotes\Models\Quote;
use App\Domains\Quotes\Models\QuoteItem;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Quotations for agents, partners and staff (B2B "share fare"):
 *   GET    /quotes                      list: search, status, date range, 25/50/100 a page, totals
 *   POST   /quotes                      create with items (flight/hotel/bus/package offers or custom lines)
 *   GET    /quotes/{id}  PUT  DELETE    view / edit / delete (delete: drafts only)
 *   POST   /quotes/{id}/duplicate
 *   POST   /quotes/{id}/send            email / SMS / WhatsApp through the notification engine, or a wa.me link
 *   GET    /quotes/{id}/pdf             branded PDF (the client never sees net cost or markup)
 * Public, no sign-in (token link):
 *   GET    /public/quotes/{token}           the client's view (marks it viewed)
 *   POST   /public/quotes/{token}/respond   accept (with chosen options) or decline; the agent is emailed
 */
class QuoteController extends Controller
{
    use ListsRecords;

    public const MODULES = ['flight', 'hotel', 'bus', 'cab', 'holiday', 'visa', 'insurance', 'cruise', 'activity', 'transfer', 'other'];

    public function __construct(protected TenantService $tenants)
    {
    }

    public function index(Request $request)
    {
        $user = $this->quoter($request);
        $q = $this->scoped($user)
            ->when($request->filled('status'), function ($q) use ($request) {
                $s = $request->string('status')->toString();
                $s === 'expired'
                    ? $q->whereNotIn('status', ['accepted', 'declined'])->whereDate('valid_until', '<', now()->toDateString())
                    : $q->where('status', $s)->when(! in_array($s, ['accepted', 'declined'], true),
                        fn ($w) => $w->where(fn ($v) => $v->whereNull('valid_until')->orWhereDate('valid_until', '>=', now()->toDateString())));
            })
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($this->listSearchTerm($request) !== '', function ($q) use ($request) {
                $t = '%'.$this->listSearchTerm($request).'%';
                $q->where(fn ($w) => $w->where('code', 'like', $t)->orWhere('title', 'like', $t)->orWhere('customer_name', 'like', $t)->orWhere('customer_email', 'like', $t)->orWhere('customer_phone', 'like', $t));
            })
            ->when($this->listDateWindow($request), fn ($q, $w) => $q->whereBetween('created_at', $w));

        $stats = (clone $q)->reorder()->selectRaw("COUNT(*) n, SUM(sell_total) sell, SUM(markup_total) markup, SUM(CASE WHEN status='accepted' THEN 1 ELSE 0 END) won, SUM(CASE WHEN status='accepted' THEN markup_total ELSE 0 END) won_markup")->first();
        $per = $this->listPerPage($request);
        $page = $q->withCount('items')->with('user:id,name')->orderByDesc('id')->paginate($per);
        $page->getCollection()->transform(fn (Quote $x) => $this->row($x));
        $out = $page->toArray();
        $out['stats'] = [
            'count' => (int) $stats->n, 'sell_total' => number_format((float) $stats->sell, 2, '.', ''), 'markup_total' => number_format((float) $stats->markup, 2, '.', ''),
            'accepted' => (int) $stats->won, 'won_markup' => number_format((float) $stats->won_markup, 2, '.', ''),
            'conversion_pct' => $stats->n ? round($stats->won * 100 / $stats->n, 1) : 0,
        ];

        return response()->json($out);
    }

    public function store(Request $request)
    {
        $user = $this->quoter($request);
        $d = $this->validated($request);
        $quote = DB::transaction(function () use ($d, $user) {
            $quote = Quote::create(collect($d)->except('items')->all() + ['tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'status' => 'draft']);
            $this->syncItems($quote, $d['items']);

            return $quote;
        });

        return response()->json(['data' => $this->full($quote->fresh()), 'message' => 'Quote saved.'], 201);
    }

    public function show(Request $request, int $id)
    {
        return response()->json(['data' => $this->full($this->find($request, $id))]);
    }

    public function update(Request $request, int $id)
    {
        $quote = $this->find($request, $id);
        abort_if(in_array($quote->status, ['accepted', 'declined'], true), 422, 'The client has already answered this quote. Duplicate it to change it.');
        $d = $this->validated($request);
        DB::transaction(function () use ($quote, $d) {
            $quote->fill(collect($d)->except('items')->all())->save();
            $this->syncItems($quote, $d['items']);
        });

        return response()->json(['data' => $this->full($quote->fresh()), 'message' => 'Quote updated.']);
    }

    public function destroy(Request $request, int $id)
    {
        $quote = $this->find($request, $id);
        abort_unless($quote->status === 'draft', 422, 'Only drafts can be deleted. Sent quotes stay for your records.');
        $quote->delete();

        return response()->json(['message' => 'Quote deleted.']);
    }

    public function duplicate(Request $request, int $id)
    {
        $user = $this->quoter($request);
        $src = $this->find($request, $id);
        $copy = DB::transaction(function () use ($src, $user) {
            $copy = Quote::create($src->only(['title', 'customer_name', 'customer_email', 'customer_phone', 'currency', 'notes'])
                + ['tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'status' => 'draft', 'valid_until' => now()->addDays(3)->toDateString()]);
            foreach ($src->items as $it) {
                $copy->items()->create($it->only(['sort', 'module', 'option_label', 'title', 'subtitle', 'details', 'travel_date', 'pax', 'net_amount', 'markup_type', 'markup_value', 'markup_amount', 'sell_amount', 'source']));
            }
            $copy->recalc();
            $copy->save();

            return $copy;
        });

        return response()->json(['data' => $this->full($copy), 'message' => 'Copy made as a new draft.'], 201);
    }

    public function send(Request $request, int $id, NotificationService $notify)
    {
        $quote = $this->find($request, $id);
        $d = $request->validate(['channels' => ['required', 'array', 'min:1'], 'channels.*' => ['in:email,sms,whatsapp,link']]);
        abort_if($quote->items()->count() === 0, 422, 'Add at least one item before sharing.');
        $vars = $this->vars($quote);
        $sent = [];
        foreach (array_unique($d['channels']) as $ch) {
            if ($ch === 'link') {
                continue;
            }
            $to = $ch === 'email' ? $quote->customer_email : $quote->customer_phone;
            abort_if(! $to, 422, $ch === 'email' ? 'Add the client\'s email first.' : 'Add the client\'s mobile number first.');
            $log = $notify->send('quote_shared', $ch, $to, $vars, $quote->tenant);
            $sent[$ch] = $log?->status ?? 'not_connected';
        }
        if ($quote->status === 'draft') {
            $quote->status = 'sent';
        }
        $quote->sent_at = now();
        $quote->save();
        $phone = preg_replace('/\D+/', '', (string) $quote->customer_phone);
        if ($phone && strlen($phone) === 10) {
            $phone = '91'.$phone;
        }
        $text = "Hello {$vars['customer_name']}, here is your travel quote {$vars['quote_code']} for {$vars['trip']}: {$vars['amount']}. View and accept: {$vars['quote_url']}";

        return response()->json([
            'data' => $this->full($quote->fresh()),
            'sent' => $sent,
            'share_url' => $quote->shareUrl(),
            'whatsapp_url' => 'https://wa.me/'.($phone ?: '').'?text='.rawurlencode($text),
            'message' => $sent ? 'Quote shared.' : 'Link ready to share.',
        ]);
    }

    public function pdf(Request $request, int $id)
    {
        $quote = $this->find($request, $id);

        return $this->renderPdf($quote)->download($quote->code.'.pdf');
    }

    /* ----- public link ----- */

    public function publicShow(string $token)
    {
        $quote = Quote::query()->where('token', $token)->firstOrFail();
        if (! auth('sanctum')->check() || (int) auth('sanctum')->id() !== (int) $quote->user_id) {
            $quote->increment('view_count');
            if (! $quote->viewed_at) {
                $quote->viewed_at = now();
            }
            if ($quote->status === 'sent') {
                $quote->status = 'viewed';
            }
            $quote->save();
        }

        return response()->json(['data' => $this->clientView($quote)]);
    }

    public function publicPdf(string $token)
    {
        $quote = Quote::query()->where('token', $token)->firstOrFail();

        return $this->renderPdf($quote)->download($quote->code.'.pdf');
    }

    public function respond(Request $request, string $token, NotificationService $notify)
    {
        $quote = Quote::query()->where('token', $token)->firstOrFail();
        abort_if($quote->isExpired(), 422, 'This quote has expired. Please ask for a fresh one.');
        abort_if(in_array($quote->status, ['accepted', 'declined'], true), 422, 'You have already answered this quote.');
        $d = $request->validate([
            'decision' => ['required', 'in:accept,decline'],
            'item_ids' => ['nullable', 'array'],
            'item_ids.*' => ['integer'],
            'name' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);
        $ids = $quote->items()->pluck('id')->all();
        $chosen = $d['decision'] === 'accept' ? array_values(array_intersect($ids, $d['item_ids'] ?? $ids)) : [];
        abort_if($d['decision'] === 'accept' && ! $chosen, 422, 'Choose at least one option to accept.');

        $quote->fill([
            'status' => $d['decision'] === 'accept' ? 'accepted' : 'declined',
            'responded_at' => now(),
            'accepted_item_ids' => $chosen ?: null,
            'customer_message' => $d['message'] ?? null,
            'customer_name' => $quote->customer_name ?: ($d['name'] ?? null),
            'customer_phone' => $quote->customer_phone ?: ($d['phone'] ?? null),
        ])->save();

        $agent = $quote->user;
        if ($agent?->email) {
            $items = $quote->items()->whereIn('id', $chosen)->get();
            $notify->send('quote_response', 'email', $agent->email, $this->vars($quote) + [
                'decision' => $quote->status,
                'chosen' => $items->pluck('title')->implode(', ') ?: '–',
                'amount' => $quote->currency.' '.number_format((float) ($items->sum('sell_amount') ?: $quote->sell_total), 2),
                'customer_phone' => $quote->customer_phone ?: ($d['phone'] ?? '–'),
                'customer_message' => $d['message'] ?? '–',
                'manage_url' => rtrim((string) config('app.frontend_url'), '/').'/quotes/'.$quote->id,
            ], $quote->tenant);
        }

        return response()->json(['data' => $this->clientView($quote->fresh()), 'message' => $d['decision'] === 'accept'
            ? 'Thank you. Your travel expert will confirm availability and send the booking and payment details.'
            : 'Thanks for letting us know.']);
    }

    /* ----- helpers ----- */

    protected function quoter(Request $request): User
    {
        $u = $request->user();
        abort_if(in_array($u->role, [User::ROLE_CUSTOMER, User::ROLE_API_USER], true), 403, 'Quotations are for travel agents, partners and staff.');

        return $u;
    }

    protected function scoped(User $user)
    {
        $q = Quote::query();
        if ($user->isPlatformStaff()) {
            return $q;
        }
        if (in_array($user->role, [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT], true)) {
            return $q->whereIn('tenant_id', $this->tenants->getDescendantIdsRobust(Tenant::query()->findOrFail($user->tenant_id)));
        }

        return $q->where('tenant_id', $user->tenant_id);
    }

    protected function find(Request $request, int $id): Quote
    {
        return $this->scoped($this->quoter($request))->findOrFail($id);
    }

    protected function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:191'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_email' => ['nullable', 'email', 'max:191'],
            'customer_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+ ()-]{7,30}$/'],
            'currency' => ['nullable', 'string', 'size:3'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:today'],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.module' => ['required', 'in:'.implode(',', self::MODULES)],
            'items.*.option_label' => ['nullable', 'string', 'max:40'],
            'items.*.title' => ['required', 'string', 'max:191'],
            'items.*.subtitle' => ['nullable', 'string', 'max:255'],
            'items.*.details' => ['nullable', 'array'],
            'items.*.travel_date' => ['nullable', 'date'],
            'items.*.pax' => ['nullable', 'integer', 'min:1', 'max:99'],
            'items.*.net_amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'items.*.markup_type' => ['nullable', 'in:fixed,percent'],
            'items.*.markup_value' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'items.*.source' => ['nullable', 'array'],
        ]);
    }

    protected function syncItems(Quote $quote, array $items): void
    {
        $quote->items()->delete();
        foreach (array_values($items) as $i => $it) {
            $type = $it['markup_type'] ?? 'fixed';
            abort_if($type === 'percent' && (float) ($it['markup_value'] ?? 0) > 100, 422, 'A percentage markup can be at most 100%.');
            [$markup, $sell] = QuoteItem::price((float) $it['net_amount'], $type, (float) ($it['markup_value'] ?? 0));
            $details = $it['details'] ?? null;
            $quote->items()->create([
                'sort' => $i, 'module' => $it['module'], 'option_label' => $it['option_label'] ?? null, 'title' => $it['title'],
                'subtitle' => $it['subtitle'] ?? null, 'details' => $details ? array_slice($details, 0, 40) : null,
                'travel_date' => $it['travel_date'] ?? null, 'pax' => $it['pax'] ?? 1,
                'net_amount' => number_format((float) $it['net_amount'], 2, '.', ''), 'markup_type' => $type, 'markup_value' => $it['markup_value'] ?? 0,
                'markup_amount' => $markup, 'sell_amount' => $sell, 'source' => $it['source'] ?? null,
            ]);
        }
        $quote->recalc();
        $quote->save();
    }

    protected function row(Quote $q): array
    {
        return [
            'id' => $q->id, 'code' => $q->code, 'title' => $q->title, 'customer_name' => $q->customer_name, 'customer_phone' => $q->customer_phone,
            'customer_email' => $q->customer_email, 'status' => $q->effectiveStatus(), 'items_count' => $q->items_count ?? $q->items()->count(),
            'net_total' => (string) $q->net_total, 'markup_total' => (string) $q->markup_total, 'sell_total' => (string) $q->sell_total, 'currency' => $q->currency,
            'valid_until' => $q->valid_until?->toDateString(), 'view_count' => $q->view_count, 'viewed_at' => $q->viewed_at, 'responded_at' => $q->responded_at,
            'created_at' => $q->created_at, 'created_by' => $q->user?->name,
        ];
    }

    protected function full(Quote $q): array
    {
        $q->load('items');

        return $this->row($q) + [
            'notes' => $q->notes, 'customer_message' => $q->customer_message, 'accepted_item_ids' => $q->accepted_item_ids ?: [],
            'share_url' => $q->shareUrl(), 'sent_at' => $q->sent_at,
            'items' => $q->items->map(fn (QuoteItem $i) => $i->only(['id', 'module', 'option_label', 'title', 'subtitle', 'details', 'pax', 'net_amount', 'markup_type', 'markup_value', 'markup_amount', 'sell_amount', 'source'])
                + ['travel_date' => $i->travel_date?->toDateString()])->values(),
        ];
    }

    /** What the client sees: selling prices only, the agency's brand. */
    protected function clientView(Quote $q): array
    {
        $t = $q->tenant;
        $agent = $q->user;

        return [
            'code' => $q->code, 'title' => $q->title, 'customer_name' => $q->customer_name, 'currency' => $q->currency, 'notes' => $q->notes,
            'valid_until' => $q->valid_until?->toDateString(), 'status' => $q->effectiveStatus(), 'sell_total' => (string) $q->sell_total,
            'accepted_item_ids' => $q->accepted_item_ids ?: [], 'created_at' => $q->created_at,
            'agency' => [
                'name' => $t?->name, 'logo_url' => $t?->logo_url, 'email' => $t?->support_email ?: $agent?->email,
                'phone' => $t?->support_phone ?: $agent?->phone, 'agent_name' => $agent?->name,
            ],
            'items' => $q->items()->get()->map(fn (QuoteItem $i) => [
                'id' => $i->id, 'module' => $i->module, 'option_label' => $i->option_label, 'title' => $i->title, 'subtitle' => $i->subtitle,
                'details' => $this->publicDetails($i->details ?? []), 'travel_date' => $i->travel_date?->toDateString(), 'pax' => $i->pax, 'price' => (string) $i->sell_amount,
            ])->values(),
        ];
    }

    /** Never leak supplier codes or net prices that may sit in an offer snapshot. */
    protected function publicDetails(array $d): array
    {
        $drop = ['supplier_code', 'external_id', 'net_amount', 'net', 'markup', 'markup_amount', 'commission', 'raw', 'price_comparison', 'compared_suppliers'];

        return collect($d)->except($drop)->map(fn ($v) => is_array($v) ? $this->publicDetails($v) : $v)->all();
    }

    protected function vars(Quote $q): array
    {
        $t = $q->tenant;

        return [
            'customer_name' => $q->customer_name ?: 'there',
            'trip' => $q->title,
            'quote_code' => $q->code,
            'amount' => $q->currency.' '.number_format((float) $q->sell_total, 2),
            'valid_until' => $q->valid_until ? $q->valid_until->format('d M Y') : 'on request',
            'quote_url' => $q->shareUrl(),
            'brand_name' => $t?->name ?: 'FyndMyTrip',
        ];
    }

    protected function renderPdf(Quote $quote)
    {
        $t = $quote->tenant;

        return Pdf::loadView('pdf.quote', [
            'quote' => $quote->load('items'),
            'view' => $this->clientView($quote),
            'brandName' => \App\Support\TenantMailBranding::brandName($t),
            'logo' => \App\Support\PdfBranding::resolveLogo($t),
            'tenant' => $t,
            'generatedAt' => now()->format('d M Y, h:i A'),
        ])->setPaper('a4');
    }
}
