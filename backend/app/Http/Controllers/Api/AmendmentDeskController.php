<?php

namespace App\Http\Controllers\Api;

use App\Domains\Amendments\Models\Amendment;
use App\Domains\Amendments\Services\AmendmentService;
use App\Domains\Amendments\Services\AmendmentSettings;
use App\Domains\Amendments\Support\AmendmentTypes;
use App\Domains\Amendments\Support\AmendmentView;
use App\Domains\Approvals\Services\MoneyApprovalService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Settings\Services\SettingsService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The staff amendment desk (admin → Amendments). FyndMyTrip staff with the
 * booking.manage or booking.refund right; completing one that moves money
 * needs booking.refund and goes through money approvals.
 *
 *   GET  /admin/amendments                 queue (status, type, assigned, supplier, q, overdue, from, to, format=csv)
 *   GET  /admin/amendments/summary         counts for the tiles
 *   GET  /admin/amendments/staff           who can be assigned
 *   GET  /admin/amendments/{id}            one, with the full thread
 *   GET  /admin/bookings/{booking}/amendment-options
 *   POST /admin/bookings/{booking}/amendments            raise on the customer's behalf
 *   POST /admin/amendments/{id}/assign     {user_id|null}
 *   POST /admin/amendments/{id}/send       {channel?: api|email|manual, message?}
 *   POST /admin/amendments/{id}/quote      supplier's answer {supplier_charges, supplier_refund, our_fee?, customer_pays?, customer_refund?, note?, supplier_ref?, send?}
 *   POST /admin/amendments/{id}/send-quote
 *   POST /admin/amendments/{id}/decide     {accept, note?}   customer's answer taken by phone / email
 *   POST /admin/amendments/{id}/processing {supplier_ref?}
 *   POST /admin/amendments/{id}/poll
 *   POST /admin/amendments/{id}/complete   {refund_to, charge_method, charge_reference, customer_refund?, customer_pays?, new_date?, new_pnr?, new_ticket_numbers?, new_supplier_ref?, customer_agreed?, note?}
 *   POST /admin/amendments/{id}/reject     {reason}
 *   POST /admin/amendments/{id}/notes      {body, to_customer?}
 *   GET|PUT /admin/amendment-settings      super admin
 */
class AmendmentDeskController extends Controller
{
    public function __construct(protected AmendmentService $service, protected AmendmentSettings $settings) {}

    public function index(Request $request)
    {
        $me = $this->desk($request);
        $q = Amendment::query()->with(['booking', 'requestedBy:id,name,role', 'assignedTo:id,name']);
        $status = $request->query('status', 'open');
        match ($status) {
            'open' => $q->whereIn('status', Amendment::OPEN),
            'closed' => $q->whereIn('status', Amendment::CLOSED),
            'all' => null,
            default => $q->where('status', $status),
        };
        if ($type = $request->query('type')) {
            $q->where('type', $type);
        }
        if ($assigned = $request->query('assigned')) {
            $assigned === 'me' ? $q->where('assigned_to_user_id', $me->id) : ($assigned === 'none' ? $q->whereNull('assigned_to_user_id') : $q->where('assigned_to_user_id', (int) $assigned));
        }
        if ($supplier = $request->query('supplier')) {
            $q->where('supplier_code', $supplier);
        }
        if ($source = $request->query('source')) {
            $q->where('source', $source);
        }
        if ($request->boolean('overdue')) {
            $q->whereIn('status', Amendment::OPEN)->where('created_at', '<=', now()->subHours((int) $this->settings->get('escalate_after_hours', 6)));
        }
        if ($from = $request->query('from')) {
            $q->whereDate('created_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $q->whereDate('created_at', '<=', $to);
        }
        if ($term = trim((string) $request->query('q', ''))) {
            $q->where(fn ($w) => $w->where('reference', 'like', "%{$term}%")->orWhere('supplier_ref', 'like', "%{$term}%")
                ->orWhereHas('booking', fn ($b) => $b->withoutGlobalScopes()->where('booking_code', 'like', "%{$term}%")->orWhere('supplier_booking_ref', 'like', "%{$term}%")));
        }
        $q->orderByRaw('escalated_at is null')->orderBy('id', $status === 'open' ? 'asc' : 'desc');

        if ($request->query('format') === 'csv') {
            return $this->csv($q->limit(5000)->get());
        }
        $rows = $q->paginate(min(100, max(10, (int) $request->query('per_page', 25))));

        return response()->json(['data' => collect($rows->items())->map(fn ($a) => AmendmentView::staff($a))->all(),
            'meta' => ['total' => $rows->total(), 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                'types' => collect(AmendmentTypes::all())->map(fn ($t, $k) => ['type' => $k, 'label' => $t['label']])->values(),
                'statuses' => collect(Amendment::STATUS_LABELS)->map(fn ($l, $k) => ['status' => $k, 'label' => $l])->values()]]);
    }

    public function summary(Request $request)
    {
        $me = $this->desk($request);
        $open = Amendment::query()->whereIn('status', Amendment::OPEN);

        return response()->json(['data' => [
            'open' => (clone $open)->count(),
            'mine' => (clone $open)->where('assigned_to_user_id', $me->id)->count(),
            'unassigned' => (clone $open)->whereNull('assigned_to_user_id')->count(),
            'with_supplier' => (clone $open)->where('status', Amendment::STATUS_WITH_SUPPLIER)->count(),
            'supplier_replied' => (clone $open)->where('status', Amendment::STATUS_QUOTE_READY)->count(),
            'waiting_for_customer' => (clone $open)->where('status', Amendment::STATUS_AWAITING_CUSTOMER)->count(),
            'to_finish' => (clone $open)->whereIn('status', [Amendment::STATUS_ACCEPTED, Amendment::STATUS_PROCESSING])->count(),
            'escalated' => (clone $open)->whereNotNull('escalated_at')->count(),
            'done_today' => Amendment::query()->where('status', Amendment::STATUS_COMPLETED)->whereDate('completed_at', today())->count(),
        ]]);
    }

    public function staff(Request $request)
    {
        $this->desk($request);
        $rows = User::query()->whereIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF])->where('status', User::STATUS_ACTIVE)->orderBy('name')->get()
            ->filter(fn ($u) => AmendmentService::isDeskStaff($u))->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values();

        return response()->json(['data' => $rows]);
    }

    public function show(Request $request, int $id)
    {
        $this->desk($request);

        return response()->json(['data' => AmendmentView::staff($this->find($id), true)]);
    }

    public function options(Request $request, int $booking)
    {
        $this->desk($request);
        $b = Booking::withoutTenantScope()->findOrFail($booking);

        return response()->json(['data' => AmendmentView::options($b, true, true) + [
            'booking' => ['id' => $b->id, 'booking_code' => $b->booking_code, 'status' => $b->status, 'module' => $b->module, 'supplier_code' => $b->supplier_code],
            'requests' => Amendment::query()->with('booking')->where('booking_id', $b->id)->latest('id')->get()->map(fn ($a) => AmendmentView::staff($a))->all(),
        ]]);
    }

    public function store(Request $request, int $booking)
    {
        $me = $this->desk($request);
        $data = $request->validate(AmendmentController::rules());
        $a = $this->service->request(Booking::withoutTenantScope()->findOrFail($booking), $me, $data, Amendment::SOURCE_STAFF);

        return response()->json(['message' => "Amendment {$a->reference} raised.", 'data' => AmendmentView::staff($a, true)], 201);
    }

    public function assign(Request $request, int $id)
    {
        $me = $this->desk($request);
        $data = $request->validate(['user_id' => ['nullable', 'integer']]);
        $to = ! empty($data['user_id']) ? User::query()->findOrFail($data['user_id']) : null;

        return $this->done('Assignment saved.', $this->service->assign($this->find($id), $to, $me));
    }

    public function send(Request $request, int $id)
    {
        $me = $this->desk($request);
        $data = $request->validate(['channel' => ['nullable', 'in:api,email,manual'], 'message' => ['nullable', 'string', 'max:2000']]);
        $a = $this->service->sendToSupplier($this->find($id), $me, $data['channel'] ?? null, $data['message'] ?? null);

        return $this->done(match ($a->supplier_channel) {
            Amendment::CHANNEL_API => 'The supplier\'s system gave its charges.', Amendment::CHANNEL_EMAIL => 'Emailed to the supplier.',
            default => 'Marked to raise with the supplier by hand.',
        }, $a);
    }

    public function quote(Request $request, int $id)
    {
        $me = $this->desk($request);
        $data = $request->validate([
            'supplier_charges' => ['nullable', 'numeric', 'min:0', 'max:10000000'], 'supplier_refund' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'our_fee' => ['nullable', 'numeric', 'min:0', 'max:1000000'], 'customer_pays' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'customer_refund' => ['nullable', 'numeric', 'min:0', 'max:10000000'], 'note' => ['nullable', 'string', 'max:1000'],
            'supplier_ref' => ['nullable', 'string', 'max:100'], 'send' => ['nullable', 'boolean'],
        ]);
        $data['send'] = (bool) ($data['send'] ?? false);
        $a = $this->service->recordQuote($this->find($id), $me, $data);

        return $this->done($a->status === Amendment::STATUS_AWAITING_CUSTOMER ? 'Saved and sent to the customer.' : 'Supplier\'s answer saved.', $a);
    }

    public function sendQuote(Request $request, int $id)
    {
        $me = $this->desk($request);

        return $this->done('Quote sent to the customer.', $this->service->sendQuote($this->find($id), $me));
    }

    public function decide(Request $request, int $id)
    {
        $me = $this->desk($request);
        $data = $request->validate(['accept' => ['required', 'boolean'], 'note' => ['required', 'string', 'max:500']]);

        return $this->done('Customer\'s answer recorded.', $this->service->decide($this->find($id), $me, (bool) $data['accept'], 'Taken by staff: '.$data['note']));
    }

    public function processing(Request $request, int $id)
    {
        $me = $this->desk($request);
        $data = $request->validate(['supplier_ref' => ['nullable', 'string', 'max:100']]);

        return $this->done('Marked as being done by the supplier.', $this->service->markProcessing($this->find($id), $me, $data['supplier_ref'] ?? null));
    }

    public function poll(Request $request, int $id)
    {
        $this->desk($request);
        $a = $this->find($id);
        $changed = $this->service->poll($a);

        return $this->done($changed ? 'Updated from the supplier.' : 'No change at the supplier yet.', $a->fresh());
    }

    public function complete(Request $request, int $id)
    {
        $me = $this->desk($request);
        $data = $request->validate([
            'refund_to' => ['nullable', 'in:wallet,source'], 'charge_method' => ['nullable', 'in:wallet,collected,waived'],
            'charge_reference' => ['nullable', 'string', 'max:100'], 'customer_refund' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'customer_pays' => ['nullable', 'numeric', 'min:0', 'max:10000000'], 'new_date' => ['nullable', 'date'], 'new_pnr' => ['nullable', 'string', 'max:20'],
            'new_ticket_numbers' => ['nullable', 'array', 'max:20'], 'new_ticket_numbers.*' => ['string', 'max:30'], 'new_supplier_ref' => ['nullable', 'string', 'max:100'],
            'customer_agreed' => ['nullable', 'boolean'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $a = $this->find($id);
        abort_unless($a->isOpen(), 409, 'This amendment is already closed.');
        foreach (['customer_refund', 'customer_pays'] as $k) {
            if (isset($data[$k])) {
                $a->{$k} = (string) $data[$k];
            }
        }
        $refund = (float) ($a->customer_refund ?? 0);
        $pays = (float) ($a->customer_pays ?? 0);
        $moves = $refund > 0 || $pays > 0;
        abort_if($moves && ! $me->isSuperAdmin() && ! $me->hasPermission('booking.refund'), 403, 'Completing an amendment that moves money needs the booking.refund right.');
        abort_if(($data['charge_method'] ?? null) === 'waived' && ! $me->isSuperAdmin() && ! $me->hasPermission('booking.refund'), 403, 'Waiving a charge needs the booking.refund right.');
        $opts = collect($data)->except(['customer_refund', 'customer_pays'])->all();
        $b = Booking::withoutTenantScope()->findOrFail($a->booking_id);

        if ($moves && ($pending = app(MoneyApprovalService::class)->intercept($me, 'amendment_settle', 'amendment', $a->id, $b->tenant_id, (string) max($refund, $pays),
            "Amendment {$a->reference}: refund {$refund}, charge {$pays} on booking ".($b->booking_code ?? '#'.$b->id),
            ['customer_refund' => $a->customer_refund, 'customer_pays' => $a->customer_pays, 'opts' => $opts], $data['note'] ?? null))) {
            return $pending;
        }
        $a->save();
        try {
            $a = $this->service->complete($a, $me, $opts);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->done('Completed. The money is settled and the customer has been told.', $a);
    }

    public function reject(Request $request, int $id)
    {
        $me = $this->desk($request);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->done('Closed as not possible. The customer has been told.', $this->service->reject($this->find($id), $me, $data['reason']));
    }

    public function note(Request $request, int $id)
    {
        $me = $this->desk($request);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000'], 'to_customer' => ['nullable', 'boolean']]);
        $a = $this->find($id);
        $this->service->addNote($a, $me, $data['body'], (bool) ($data['to_customer'] ?? false));

        return $this->done('Note added.', $a->fresh());
    }

    public function settings(Request $request)
    {
        $me = $this->desk($request);

        return response()->json(['data' => $this->settings->all(), 'meta' => ['can_edit' => $me->isSuperAdmin(),
            'types' => collect(AmendmentTypes::all())->map(fn ($t, $k) => ['type' => $k, 'label' => $t['label']])->values()]]);
    }

    public function saveSettings(Request $request)
    {
        $me = $request->user();
        abort_unless($me->isSuperAdmin(), 403, 'Only a super admin can change amendment settings.');
        $types = implode(',', array_keys(AmendmentTypes::all()));
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'], 'auto_send_api' => ['sometimes', 'boolean'], 'auto_quote_customer' => ['sometimes', 'boolean'],
            'holds_self_release' => ['sometimes', 'boolean'], 'holds_requests' => ['sometimes', 'boolean'], 'auto_assign' => ['sometimes', 'boolean'],
            'gst_rate' => ['sometimes', 'numeric', 'min:0', 'max:28'], 'chase_every_hours' => ['sometimes', 'integer', 'min:1', 'max:48'],
            'escalate_after_hours' => ['sometimes', 'integer', 'min:1', 'max:168'], 'quote_valid_hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'escalate_emails' => ['sometimes', 'array', 'max:10'], 'escalate_emails.*' => ['email:rfc'],
            'supplier_emails' => ['sometimes', 'array', 'max:50'], 'supplier_emails.*' => ['nullable', 'email:rfc'],
            'fees' => ['sometimes', 'array'], 'fees.b2c' => ['sometimes', 'array'], 'fees.b2b' => ['sometimes', 'array'],
            'fees.b2c.*' => ['numeric', 'min:0', 'max:100000'], 'fees.b2b.*' => ['numeric', 'min:0', 'max:100000'],
        ]);
        foreach (['b2c', 'b2b'] as $aud) {
            foreach (array_keys($data['fees'][$aud] ?? []) as $t) {
                abort_unless(in_array($t, explode(',', $types), true), 422, "Unknown change type: {$t}.");
            }
        }
        if (isset($data['supplier_emails'])) {
            $data['supplier_emails'] = collect($data['supplier_emails'])->filter()->mapWithKeys(fn ($v, $k) => [strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', (string) $k)) => strtolower((string) $v)])->all();
        }
        app(SettingsService::class)->put('amendments', $data, $me->id);
        \App\Support\Security\SecurityEvents::record('amendment_settings_changed', ['keys' => implode(',', array_keys($data)), 'by' => $me->email], $me->id, $me->tenant_id);

        return response()->json(['message' => 'Amendment settings saved.', 'data' => $this->settings->all()]);
    }

    protected function desk(Request $request): User
    {
        $u = $request->user();
        abort_unless(AmendmentService::isDeskStaff($u), 403, 'The amendment desk is for FyndMyTrip staff with the booking.manage or booking.refund right.');

        return $u;
    }

    protected function find(int $id): Amendment
    {
        return Amendment::query()->with(['booking', 'requestedBy:id,name,role', 'assignedTo:id,name'])->findOrFail($id);
    }

    protected function done(string $message, Amendment $a)
    {
        return response()->json(['message' => $message, 'data' => AmendmentView::staff($a->fresh(['booking', 'requestedBy', 'assignedTo']), true)]);
    }

    protected function csv($rows)
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Reference', 'Booking', 'Type', 'Status', 'Source', 'Supplier', 'Supplier ref', 'Assigned to', 'Asked', 'Supplier charges', 'Supplier refund', 'Our fee', 'GST', 'Customer pays', 'Customer refund', 'Completed']);
        foreach ($rows as $a) {
            fputcsv($out, [$a->reference, $a->booking?->booking_code, AmendmentTypes::label($a->type), Amendment::STATUS_LABELS[$a->status] ?? $a->status, $a->source,
                $a->supplier_code, $a->supplier_ref, $a->assignedTo?->name, $a->created_at?->format('Y-m-d H:i'), $a->supplier_charges, $a->supplier_refund,
                $a->our_fee, $a->our_fee_gst, $a->customer_pays, $a->customer_refund, $a->completed_at?->format('Y-m-d H:i')]);
        }
        rewind($out);

        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="amendments-'.now()->format('Ymd').'.csv"']);
    }
}
