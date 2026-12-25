<?php

namespace App\Http\Controllers\Api;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\WhatsApp\Services\MetaCloudClient;
use App\Domains\WhatsApp\Services\TemplateManager;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Throwable;

/**
 * WhatsApp templates page of the inbox: the list, Meta's decision on each,
 * and (for whoever may set up the WhatsApp number) sending them to Meta.
 */
class WhatsAppTemplateController extends Controller
{
    public function __construct(protected TemplateManager $manager)
    {
    }

    public function index(Request $request)
    {
        $user = $this->user($request, false);
        $gateways = $this->gateways($user);
        $gateway = $request->query('gateway_config_id') ? $gateways->firstWhere('id', (int) $request->query('gateway_config_id')) : $gateways->first();

        return response()->json([
            'numbers' => $gateways->map(fn ($g) => ['id' => $g->id, 'tenant_id' => $g->tenant_id, 'phone_number_id' => MetaCloudClient::creds($g)['phone_number_id'], 'verified' => $g->verified_at !== null])->values(),
            'gateway_config_id' => $gateway?->id,
            'can_submit' => $this->canManage($user),
            'templates' => $this->manager->overview($gateway),
        ]);
    }

    public function submit(Request $request)
    {
        $user = $this->user($request, true);
        $data = $request->validate([
            'gateway_config_id' => ['required', 'integer'],
            'keys' => ['nullable', 'array', 'max:50'],
            'keys.*' => ['string', 'max:60'],
            'confirm' => ['accepted'], // the page asks "Send N templates to Meta for approval?"
        ]);
        $gateway = $this->gateways($user)->firstWhere('id', $data['gateway_config_id']);
        abort_unless($gateway, 404);

        try {
            $results = $this->manager->submit($gateway, $data['keys'] ?? null, $user->id);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['results' => $results, 'templates' => $this->manager->overview($gateway)]);
    }

    public function sync(Request $request)
    {
        $user = $this->user($request, false);
        $data = $request->validate(['gateway_config_id' => ['required', 'integer']]);
        $gateway = $this->gateways($user)->firstWhere('id', $data['gateway_config_id']);
        abort_unless($gateway, 404);
        try {
            $changed = $this->manager->sync($gateway);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['changed' => $changed, 'templates' => $this->manager->overview($gateway)]);
    }

    protected function user(Request $request, bool $manage): User
    {
        $user = $request->user();
        $ok = $manage ? $this->canManage($user) : ($user && ($user->isPlatformStaff() || $user->hasPermission('whatsapp.inbox') || $user->hasPermission('notification_gateway.configure')));
        abort_unless($ok, 403, 'Missing required permission: '.($manage ? 'notification_gateway.configure' : 'whatsapp.inbox'));

        return $user;
    }

    protected function canManage(?User $user): bool
    {
        return (bool) $user && ($user->isSuperAdmin() || $user->hasPermission('notification_gateway.configure'));
    }

    /** Meta numbers this login may see: platform's and partners' for staff, its own tenant's otherwise. */
    protected function gateways(User $user)
    {
        return NotificationGatewayConfig::query()->where('channel', 'whatsapp')->where('provider', MetaCloudClient::PROVIDER)
            ->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id ?? -1))
            ->orderByRaw('tenant_id is not null')->orderBy('id')->get();
    }
}
