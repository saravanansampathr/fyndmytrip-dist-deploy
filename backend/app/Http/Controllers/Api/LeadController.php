<?php

namespace App\Http\Controllers\Api;

use App\Domains\Marketing\Models\Lead;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/** CRM → Leads: website leads (holiday itinerary, visa checklist, visa apply), with CSV export. One lead's details and pipeline: Crm\\LeadPipelineController. */
class LeadController extends Controller
{
    public function index(Request $request)
    {
        $user = $this->staff($request);
        $rows = $this->query($request, $user)->with('assignee:id,name')->orderByDesc('id')
            ->paginate(max(1, min($request->integer('per_page', 25), 200)));
        $counts = Lead::query()->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id))
            ->selectRaw('source, count(*) as n')->groupBy('source')->pluck('n', 'source');

        return response()->json($rows->toArray() + ['counts' => $counts]);
    }

    public function export(Request $request)
    {
        $user = $this->staff($request);
        $rows = $this->query($request, $user)->with('assignee:id,name')->orderByDesc('id')->limit(20000)->get();
        $out = fopen('php://temp', 'r+');
        \App\Support\Security\CsvSafe::put($out, ['Date', 'Source', 'For', 'Name', 'Email', 'Phone', 'Offers consent', 'Account', 'Stage', 'Assigned to', 'Follow up']);
        foreach ($rows as $r) {
            \App\Support\Security\CsvSafe::put($out, [$r->created_at?->format('Y-m-d H:i'), $r->source, $r->subject, $r->name, $r->email, $r->phone, $r->marketing_consent ? 'yes' : 'no', $r->user_id ? 'yes' : 'no',
                $r->stage, $r->assignee?->name, $r->follow_up_at?->format('Y-m-d H:i')]);
        }
        rewind($out);
        $csv = stream_get_contents($out);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="leads-'.now()->format('Y-m-d').'.csv"']);
    }

    private function query(Request $request, User $user)
    {
        return Lead::query()
            ->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id))
            ->when($request->filled('source') && $request->query('source') !== 'all', fn ($q) => $q->where('source', $request->string('source')))
            ->when($request->query('consent') === 'yes', fn ($q) => $q->where('marketing_consent', true))
            // CRM pipeline (Jan 2027): stage, owner, follow-ups due.
            ->when($request->filled('stage') && $request->query('stage') !== 'all', fn ($q) => $q->where('stage', $request->string('stage')))
            ->when($request->query('assigned') === 'me', fn ($q) => $q->where('assigned_to', $user->id))
            ->when($request->query('assigned') === 'none', fn ($q) => $q->whereNull('assigned_to'))
            ->when($request->query('follow_up') === 'due', fn ($q) => $q->whereNotNull('follow_up_at')->where('follow_up_at', '<=', now()->endOfDay())->whereNotIn('stage', [Lead::STAGE_WON, Lead::STAGE_LOST]))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->string('to')))
            ->when($request->filled('q'), function ($q) use ($request) {
                $t = '%'.$request->string('q').'%';
                $q->where(fn ($s) => $s->where('name', 'like', $t)->orWhere('email', 'like', $t)->orWhere('phone', 'like', $t)->orWhere('subject', 'like', $t));
            });
    }

    private function staff(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && ($user->isPlatformStaff() || $user->role === User::ROLE_PARTNER_ADMIN), 403);

        return $user;
    }
}
