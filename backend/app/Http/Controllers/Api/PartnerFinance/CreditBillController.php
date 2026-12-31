<?php

namespace App\Http\Controllers\Api\PartnerFinance;

use App\Domains\PartnerFinance\Services\CreditBillService;
use App\Domains\Wallet\Models\Wallet;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Credit bills with ageing, page /credit-bills (gaps-1).
 *
 *   GET /credit-bills                     the signed-in partner's own wallet
 *   GET /credit-bills?user_id=12          finance (any partner) or a partner admin (a login in its own account)
 *   GET /credit-bills?settled=1           settled bills too
 *   GET /credit-bills?format=csv          as CSV
 *   GET /credit-bills/overview            finance: every wallet using credit, with ageing totals
 */
class CreditBillController extends Controller
{
    use Concerns;

    public function __construct(protected CreditBillService $bills) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $data = $request->validate(['user_id' => ['nullable', 'integer'], 'settled' => ['nullable', 'boolean'], 'format' => ['nullable', 'in:json,csv']]);
        $owner = $this->owner($user, $data['user_id'] ?? null);
        $wallet = Wallet::withoutTenantScope()->firstOrCreate(['tenant_id' => $owner->tenant_id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $owner->id]);
        $out = $this->bills->forWallet($wallet, (bool) ($data['settled'] ?? false));

        if (($data['format'] ?? null) === 'csv') {
            return $this->csvResponse('credit-bills.csv', collect($out['bills'])->map(fn ($b) => [
                'bill_number' => $b['bill_number'], 'date' => $b['date'], 'booking' => $b['booking'], 'description' => $b['description'],
                'amount' => $b['amount'], 'outstanding' => $b['outstanding'], 'due_date' => $b['due_date'], 'days' => $b['days'],
                'ageing' => $b['bucket'], 'overdue' => $b['overdue'], 'settled_on' => $b['settled_on'],
            ]));
        }

        return response()->json(['data' => $out['bills'], 'ageing' => $out['ageing'], 'summary' => $out['summary'] + [
            'owner' => ['id' => $owner->id, 'name' => $owner->name, 'email' => $owner->email, 'account' => $owner->tenant?->name],
        ]]);
    }

    public function overview(Request $request)
    {
        $this->finance($request->user());
        $wallets = Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_USER)
            ->where(fn ($q) => $q->where('credit_limit', '>', 0)->orWhere('balance', '<', 0))->orderBy('balance')->limit(300)->get();
        $owners = User::query()->whereIn('id', $wallets->pluck('owner_id'))->with('tenant:id,name')->get()->keyBy('id');
        $rows = $wallets->map(function (Wallet $w) use ($owners) {
            $o = $this->bills->forWallet($w);
            $u = $owners->get($w->owner_id);

            return ['user_id' => $w->owner_id, 'name' => $u?->name, 'account' => $u?->tenant?->name, 'credit_limit' => $o['summary']['credit_limit'],
                'credit_used' => $o['summary']['credit_used'], 'overdue' => $o['summary']['overdue'], 'open_bills' => $o['summary']['open_bills'],
                'interest_open' => $o['summary']['interest_open']['amount']] + ['ageing' => $o['ageing']];
        })->values();

        if ($request->query('format') === 'csv') {
            return $this->csvResponse('credit-ageing.csv', $rows->map(fn ($r) => collect($r)->except('ageing')->all() + collect($r['ageing'])->mapWithKeys(fn ($v, $k) => ['days_'.$k => $v])->all()));
        }

        return response()->json(['data' => $rows, 'meta' => ['buckets' => CreditBillService::BUCKETS]]);
    }

    protected function owner(User $user, ?int $userId): User
    {
        if ($userId === null || $userId === $user->id) {
            abort_if($user->role === User::ROLE_CUSTOMER, 403);

            return $user;
        }
        $target = User::query()->findOrFail($userId);
        if ($this->isFinance($user)) {
            return $target;
        }
        $this->partner($user);
        abort_unless(in_array($user->role, [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT, User::ROLE_SUB_AGENT], true)
            && (int) $target->tenant_id === (int) $user->tenant_id, 403, 'You can only see logins in your own account.');

        return $target;
    }
}
