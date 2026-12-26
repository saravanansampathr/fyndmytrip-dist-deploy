<?php

namespace App\Http\Controllers\Api;

use App\Domains\WhatsApp\Services\Automations;
use App\Http\Controllers\Concerns\WhatsAppAccess;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/** Inbox → Automations: everyone in the inbox sees them, managers switch them. */
class WhatsAppAutomationController extends Controller
{
    use WhatsAppAccess;

    public function index(Request $request, Automations $automations)
    {
        $user = $this->waAgent($request);
        $tenantId = $this->waConversationTenantId($user);

        return response()->json([
            'bot_on' => $automations->botOn($tenantId),
            'can_change' => $user->isSuperAdmin() || $user->hasPermission('notification_gateway.configure'),
            'data' => $automations->list($tenantId),
        ]);
    }

    public function update(Request $request, Automations $automations)
    {
        $user = $this->waManager($request);
        $data = $request->validate([
            'event' => ['required_without:bot', 'string', 'max:64', 'regex:/^[a-z_]+$/'],
            'bot' => ['required_without:event', 'boolean'],
            'on' => ['required_with:event', 'boolean'],
        ]);
        $tenantId = $this->waConversationTenantId($user);
        if (array_key_exists('bot', $data)) {
            $automations->setBot($tenantId, (bool) $data['bot'], $user->id);
        } else {
            $automations->setEvent($tenantId, $data['event'], (bool) $data['on'], $user->id);
        }

        return $this->index($request, $automations);
    }
}
