<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who may do what in the WhatsApp inbox (wa.fyndmytrip.com):
 *  - agent:   chats, replies, tickets (platform staff, or the "WhatsApp inbox" right);
 *  - manager: teams, broadcasts and connecting the number (super admin, or
 *             "Notification gateways" setup right, e.g. a partner's admin).
 * Platform staff work on the platform's own number (tenant null); everyone
 * else only on their own company's number.
 */
trait WhatsAppAccess
{
    protected function waAgent(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && ($user->isPlatformStaff() || $user->hasPermission('whatsapp.inbox')), 403, 'Missing required permission: whatsapp.inbox');
        $this->waAddonOn($user);

        return $user;
    }

    protected function waManager(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && ($user->isSuperAdmin() || $user->hasPermission('notification_gateway.configure')), 403, 'Missing required permission: notification_gateway.configure');
        $this->waAddonOn($user);

        return $user;
    }

    /** WhatsApp is a paid add-on for tenants: their logins get in only once it is switched on for them. */
    protected function waAddonOn(User $user): void
    {
        if ($user->isPlatformStaff() || ($user->tenant_id !== null && app(\App\Domains\WhatsApp\Services\WhatsAppAddon::class)->isOnForTenantId($user->tenant_id))) {
            return;
        }
        abort(response()->json([
            'message' => 'WhatsApp is an extra service for your account. Ask us to switch it on, then you can link your own WhatsApp number here.',
            'addon_required' => true,
        ], 403));
    }

    /** The business whose number this login works on: null (the platform's own) for platform staff. */
    protected function waTenantId(User $user): ?int
    {
        return $user->isPlatformStaff() ? null : ($user->tenant_id ?? -1);
    }

    /** Conversations and broadcasts store the platform's chats under the master tenant. */
    protected function waConversationTenantId(User $user): ?int
    {
        return $user->isPlatformStaff()
            ? \App\Domains\Tenancy\Models\Tenant::query()->where('type', \App\Domains\Tenancy\Models\Tenant::TYPE_MASTER)->value('id')
            : ($user->tenant_id ?? -1);
    }
}
