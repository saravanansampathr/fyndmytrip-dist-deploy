<?php

namespace App\Http\Controllers\Api;

use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppTeam;
use App\Http\Controllers\Concerns\WhatsAppAccess;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/** Agent teams for the WhatsApp inbox (sales, visa desk, support...). Managers edit, agents read. */
class WhatsAppTeamController extends Controller
{
    use WhatsAppAccess;

    public function index(Request $request)
    {
        $user = $this->waAgent($request);
        $teams = WhatsAppTeam::query()->where('tenant_id', $this->waConversationTenantId($user))->with('members:id,name')->orderBy('name')->get();

        return response()->json(['data' => $teams->map(fn ($t) => $this->row($t))->values(), 'can_manage' => $user->isSuperAdmin() || $user->hasPermission('notification_gateway.configure')]);
    }

    public function store(Request $request)
    {
        $user = $this->waManager($request);
        $data = $this->validated($request, $user);
        $team = WhatsAppTeam::query()->create(['tenant_id' => $this->waConversationTenantId($user), 'name' => $data['name'], 'auto_assign' => $data['auto_assign'] ?? true]);
        $team->members()->sync($data['member_ids'] ?? []);

        return response()->json(['data' => $this->row($team->load('members:id,name'))], 201);
    }

    public function update(Request $request, int $team)
    {
        $user = $this->waManager($request);
        $t = WhatsAppTeam::query()->where('tenant_id', $this->waConversationTenantId($user))->findOrFail($team);
        $data = $this->validated($request, $user, true);
        $t->fill(array_intersect_key($data, array_flip(['name', 'auto_assign'])))->save();
        if (array_key_exists('member_ids', $data)) {
            $t->members()->sync($data['member_ids']);
        }

        return response()->json(['data' => $this->row($t->load('members:id,name'))]);
    }

    public function destroy(Request $request, int $team)
    {
        $user = $this->waManager($request);
        $t = WhatsAppTeam::query()->where('tenant_id', $this->waConversationTenantId($user))->findOrFail($team);
        WhatsAppConversation::query()->where('team_id', $t->id)->update(['team_id' => null]);
        $t->members()->detach();
        $t->delete();

        return response()->json(['ok' => true]);
    }

    protected function validated(Request $request, User $user, bool $partial = false): array
    {
        $data = $request->validate([
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:80'],
            'auto_assign' => ['sometimes', 'boolean'],
            'member_ids' => ['sometimes', 'array', 'max:100'],
            'member_ids.*' => ['integer'],
        ]);
        if (isset($data['name'])) {
            $data['name'] = strip_tags($data['name']);
        }
        if (! empty($data['member_ids'])) {
            $allowed = $this->inboxUsers($user)->pluck('id')->all();
            abort_if(array_diff($data['member_ids'], $allowed), 422, 'Some of those people cannot use this inbox.');
        }

        return $data;
    }

    /** People who can answer this business's chats. */
    protected function inboxUsers(User $user)
    {
        return User::query()->where('status', User::STATUS_ACTIVE)
            ->when($user->isPlatformStaff(), fn ($q) => $q->whereIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF]),
                fn ($q) => $q->where('tenant_id', $user->tenant_id)->whereIn('role', [User::ROLE_PARTNER_ADMIN, User::ROLE_STAFF_USER]))
            ->limit(500)->get()->filter(fn ($u) => $u->isPlatformStaff() || $u->hasPermission('whatsapp.inbox'))->values();
    }

    protected function row(WhatsAppTeam $t): array
    {
        return ['id' => $t->id, 'name' => $t->name, 'auto_assign' => $t->auto_assign, 'members' => $t->members->map(fn ($m) => ['id' => $m->id, 'name' => $m->name])->values()];
    }
}
