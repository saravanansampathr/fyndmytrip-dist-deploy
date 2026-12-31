<?php

namespace App\Http\Controllers\Api;

use App\Domains\Approvals\Models\MoneyApproval;
use App\Domains\Approvals\Services\MoneyApprovalService;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Security\SecurityEvents;
use Illuminate\Http\Request;

/**
 * Admin → Money approvals. Lists the money actions that staff asked for and
 * lets a checker (money.check) check them and a super admin approve them.
 * The rules for who may do what live in MoneyApprovalService.
 */
class MoneyApprovalController extends Controller
{
    public function __construct(protected MoneyApprovalService $approvals) {}

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->isPlatformStaff(), 403);

        $data = $request->validate([
            'status' => ['nullable', 'in:open,pending_check,pending_final,approved,rejected,failed,all'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $status = $data['status'] ?? 'open';
        $canSeeAll = $user->isSuperAdmin() || $this->approvals->canCheck($user);

        $page = MoneyApproval::query()
            ->with(['requestedBy:id,name,email', 'checkedBy:id,name,email', 'approvedBy:id,name,email', 'rejectedBy:id,name,email'])
            // Staff without the right see only what they asked for.
            ->when(! $canSeeAll, fn ($q) => $q->where('requested_by_user_id', $user->id))
            ->when($status === 'open', fn ($q) => $q->whereIn('status', MoneyApproval::OPEN))
            ->when(! in_array($status, ['open', 'all'], true), fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($a) => $this->approvals->view($a))->values(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                'enabled' => $this->approvals->enabled(),
                'you' => ['can_check' => $this->approvals->canCheck($user), 'can_approve' => $user->isSuperAdmin(), 'id' => $user->id,
                    'amount_limit' => $this->approvals->limitFor($user, 'refund'), 'points_limit' => $this->approvals->limitFor($user, 'loyalty_points'),
                    'daily_amount_limit' => $this->approvals->dailyLimitFor($user, 'refund'), 'used_today' => $this->approvals->usedToday($user, 'refund')],
            ],
        ]);
    }

    public function check(Request $request, MoneyApproval $moneyApproval)
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->answer($this->approvals->check($moneyApproval, $request->user(), $data['note'] ?? null), 'Checked. It now waits for a super admin.');
    }

    public function approve(Request $request, MoneyApproval $moneyApproval)
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->answer($this->approvals->approve($moneyApproval, $request->user(), $data['note'] ?? null), 'Approved and done.');
    }

    public function reject(Request $request, MoneyApproval $moneyApproval)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->answer($this->approvals->reject($moneyApproval, $request->user(), $data['reason']), 'Turned down. Nothing was changed.');
    }

    protected function answer(MoneyApproval $a, string $message)
    {
        return response()->json(['message' => $message, 'data' => $this->approvals->view($a->fresh())]);
    }

    /** Super admin: the staff logins, who may check money requests, and each one's own limit. */
    public function checkers(Request $request)
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only a super admin can choose who checks money requests.');

        $staff = User::query()->where('role', User::ROLE_STAFF)->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'status', 'permission_overrides', 'money_limits']);

        return response()->json(['data' => $staff->map(fn (User $u) => $this->checkerRow($u))->values()]);
    }

    /**
     * Super admin: give or take away "Check money requests" for one staff
     * login, and set its own limits (rupees for money, points for loyalty
     * points; empty = no limit, so everything goes to a super admin).
     */
    public function setChecker(Request $request, User $user)
    {
        $acting = $request->user();
        abort_unless($acting->isSuperAdmin(), 403, 'Only a super admin can choose who checks money requests.');
        abort_unless($user->role === User::ROLE_STAFF, 422, 'Only a FyndMyTrip staff login can check money requests or have a money limit.');
        $data = $request->validate([
            'can_check' => ['sometimes', 'boolean'],
            'amount_limit' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000000'],
            'points_limit' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'daily_amount_limit' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000000'],
            'daily_points_limit' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000000'],
        ]);
        $before = $this->checkerRow($user);

        if (array_key_exists('can_check', $data)) {
            $o = (array) ($user->permission_overrides ?? []);
            $grant = array_values(array_diff((array) ($o['grant'] ?? []), ['money.check']));
            $revoke = array_values(array_diff((array) ($o['revoke'] ?? []), ['money.check']));
            $data['can_check'] ? $grant[] = 'money.check' : $revoke[] = 'money.check';
            $user->permission_overrides = ['grant' => $grant, 'revoke' => $revoke];
        }
        $keys = ['amount_limit' => 'amount', 'points_limit' => 'points', 'daily_amount_limit' => 'daily_amount', 'daily_points_limit' => 'daily_points'];
        if (array_intersect_key($data, $keys)) {
            $limits = (array) ($user->money_limits ?? []);
            foreach ($keys as $in => $key) {
                if (array_key_exists($in, $data)) {
                    $limits[$key] = $data[$in] === null ? null : (float) $data[$in];
                }
            }
            $user->money_limits = array_filter($limits, fn ($v) => $v !== null) ?: null;
        }
        $user->save();

        $after = $this->checkerRow($user->fresh());
        SecurityEvents::record('money_limit_changed', ['label' => $user->email, 'target_user_id' => $user->id,
            'before' => array_intersect_key($before, array_flip(['can_check', 'amount_limit', 'points_limit', 'daily_amount_limit', 'daily_points_limit'])),
            'after' => array_intersect_key($after, array_flip(['can_check', 'amount_limit', 'points_limit', 'daily_amount_limit', 'daily_points_limit'])),
            'by' => $acting->email], $acting->id, $user->tenant_id);

        return response()->json(['data' => $after]);
    }

    protected function checkerRow(User $u): array
    {
        return [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'status' => $u->status,
            'can_check' => $u->hasPermission('money.check'),
            'amount_limit' => $this->approvals->limitFor($u, 'refund'),
            'points_limit' => $this->approvals->limitFor($u, 'loyalty_points'),
            'daily_amount_limit' => $this->approvals->dailyLimitFor($u, 'refund'),
            'daily_points_limit' => $this->approvals->dailyLimitFor($u, 'loyalty_points'),
        ];
    }
}
