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
                'you' => ['can_check' => $this->approvals->canCheck($user), 'can_approve' => $user->isSuperAdmin(), 'id' => $user->id],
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

    /** Super admin: the staff logins, and which of them may check money requests. */
    public function checkers(Request $request)
    {
        abort_unless($request->user()->isSuperAdmin(), 403, 'Only a super admin can choose who checks money requests.');

        $staff = User::query()->where('role', User::ROLE_STAFF)->orderBy('name')->get(['id', 'name', 'email', 'role', 'status', 'permission_overrides']);

        return response()->json(['data' => $staff->map(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'status' => $u->status, 'can_check' => $u->hasPermission('money.check'),
        ])->values()]);
    }

    /** Super admin: give or take away "Check money requests" for one staff login. */
    public function setChecker(Request $request, User $user)
    {
        $acting = $request->user();
        abort_unless($acting->isSuperAdmin(), 403, 'Only a super admin can choose who checks money requests.');
        abort_unless($user->role === User::ROLE_STAFF, 422, 'Only a FyndMyTrip staff login can check money requests.');
        $on = $request->validate(['can_check' => ['required', 'boolean']])['can_check'];

        $o = (array) ($user->permission_overrides ?? []);
        $grant = array_values(array_diff((array) ($o['grant'] ?? []), ['money.check']));
        $revoke = array_values(array_diff((array) ($o['revoke'] ?? []), ['money.check']));
        $on ? $grant[] = 'money.check' : $revoke[] = 'money.check';
        $user->forceFill(['permission_overrides' => ['grant' => $grant, 'revoke' => $revoke]])->save();
        SecurityEvents::record('admin_user_rights', ['label' => $user->email, 'target_user_id' => $user->id,
            ($on ? 'grant' : 'revoke') => ['money.check'], 'by' => $acting->email], $acting->id, $user->tenant_id);

        return response()->json(['data' => ['id' => $user->id, 'can_check' => $user->fresh()->hasPermission('money.check')]]);
    }
}
