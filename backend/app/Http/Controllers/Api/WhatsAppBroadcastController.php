<?php

namespace App\Http\Controllers\Api;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\WhatsApp\Models\WhatsAppBroadcast;
use App\Domains\WhatsApp\Services\Broadcasts;
use App\Domains\WhatsApp\Services\MetaCloudClient;
use App\Http\Controllers\Concerns\WhatsAppAccess;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Broadcasts tab: offers to people who agreed to get them on WhatsApp.
 * A manager makes a draft (seeing how many people it reaches), then starts it.
 * Each message is charged by Meta, so starting asks for a confirmation.
 */
class WhatsAppBroadcastController extends Controller
{
    use WhatsAppAccess;

    public function __construct(protected Broadcasts $broadcasts)
    {
    }

    public function index(Request $request)
    {
        $user = $this->waManager($request);
        $list = WhatsAppBroadcast::query()->where('tenant_id', $this->waConversationTenantId($user))->orderByDesc('id')->limit(50)->get();

        return response()->json([
            'data' => $list->map(fn ($b) => $this->row($b))->values(),
            'templates' => $this->broadcasts->templates(),
        ]);
    }

    /** How many people a set of filters reaches, before saving anything. */
    public function count(Request $request)
    {
        $user = $this->waManager($request);
        $audience = $this->audience($request);

        return response()->json(['count' => $this->broadcasts->audienceQuery($this->waConversationTenantId($user), $audience)->count()]);
    }

    public function store(Request $request)
    {
        $user = $this->waManager($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'template_key' => ['required', 'string', 'max:60'],
            'values' => ['nullable', 'array', 'max:10'],
            'values.*' => ['nullable', 'string', 'max:300'],
            'repeat' => ['nullable', Rule::in(WhatsAppBroadcast::REPEATS)],
            'send_at' => ['nullable', 'date', 'after:now'],
        ]);
        $gateway = $this->gateway($user);
        abort_unless($gateway, 422, 'Connect a WhatsApp number first.');
        try {
            $b = $this->broadcasts->create($user, $this->waConversationTenantId($user), $gateway, $data + ['audience' => $this->audience($request)]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->row($b)], 201);
    }

    /** Uploads a flyer picture for an offer broadcast; the answer is the address to send. */
    public function flyer(Request $request)
    {
        $user = $this->waManager($request);
        $request->validate(['file' => ['required', 'file', 'max:5120', \App\Support\Security\UploadGuard::rule(['image/jpeg', 'image/png'])]]);
        try {
            return response()->json(['url' => $this->broadcasts->storeFlyer($request->file('file'), $this->waConversationTenantId($user))], 201);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** A PDF brochure for an offer with a file to download. */
    public function brochure(Request $request)
    {
        $user = $this->waManager($request);
        $request->validate(['file' => ['required', 'file', 'max:10240', \App\Support\Security\UploadGuard::rule(['application/pdf'])]]);
        try {
            return response()->json(['url' => $this->broadcasts->storeBrochure($request->file('file'), $this->waConversationTenantId($user))], 201);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Vouchers (coupons) in the CRM that are valid now, to put in an offer. */
    public function vouchers(Request $request)
    {
        $user = $this->waManager($request);
        $rows = \App\Domains\Coupons\Models\Coupon::query()->withoutGlobalScopes()
            ->where('tenant_id', $this->waConversationTenantId($user))
            ->where('status', \App\Domains\Coupons\Models\Coupon::STATUS_ACTIVE)
            ->where('valid_from', '<=', now())->where('valid_to', '>=', now())
            ->orderBy('valid_to')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn ($c) => [
            'code' => $c->code,
            'label' => $c->code.' · '.($c->discount_type === 'percentage' ? rtrim(rtrim((string) $c->value, '0'), '.').'% off' : 'INR '.number_format((float) $c->value).' off').' · until '.$c->valid_to?->format('d M Y'),
        ])->values()]);
    }

    public function start(Request $request, int $broadcast)
    {
        $user = $this->waManager($request);
        $data = $request->validate([
            'confirm' => ['accepted'], // "Send this offer to N people? Meta charges for each message."
            'scheduled_at' => ['nullable', 'date', 'after:now'],
        ]);
        $b = WhatsAppBroadcast::query()->where('tenant_id', $this->waConversationTenantId($user))->findOrFail($broadcast);
        try {
            $b = $this->broadcasts->start($b, $user, isset($data['scheduled_at']) ? \Carbon\Carbon::parse($data['scheduled_at']) : null);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->row($b)]);
    }

    public function cancel(Request $request, int $broadcast)
    {
        $user = $this->waManager($request);
        $b = WhatsAppBroadcast::query()->where('tenant_id', $this->waConversationTenantId($user))->findOrFail($broadcast);

        return response()->json(['data' => $this->row($this->broadcasts->cancel($b))]);
    }

    protected function audience(Request $request): array
    {
        return $request->validate([
            'audience' => ['nullable', 'array'],
            'audience.contact_type' => ['nullable', Rule::in(['any', 'customer', 'agent'])],
            'audience.active_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'audience.booked' => ['nullable', Rule::in(['any', 'yes', 'no'])],
        ])['audience'] ?? [];
    }

    protected function gateway($user): ?NotificationGatewayConfig
    {
        return NotificationGatewayConfig::query()->where('channel', 'whatsapp')->where('provider', MetaCloudClient::PROVIDER)
            ->where('is_active', true)->where('tenant_id', $this->waTenantId($user))->first();
    }

    protected function row(WhatsAppBroadcast $b): array
    {
        return [
            'id' => $b->id, 'name' => $b->name, 'template_key' => $b->template_key, 'audience' => $b->audience, 'values' => $b->values,
            'repeat' => $b->repeat ?? 'none', 'repeat_of_id' => $b->repeat_of_id,
            'status' => $b->status, 'total' => $b->total, 'sent' => $b->sent, 'failed' => $b->failed,
            'scheduled_at' => $b->scheduled_at?->toIso8601String(), 'finished_at' => $b->finished_at?->toIso8601String(),
            'created_at' => $b->created_at?->toIso8601String(),
        ];
    }
}
