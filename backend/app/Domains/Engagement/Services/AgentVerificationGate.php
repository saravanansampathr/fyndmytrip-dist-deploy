<?php

namespace App\Domains\Engagement\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;

/**
 * An agent account created instantly at sign-up can look around, search
 * and see partner fares, but cannot book (and so cannot spend wallet or
 * credit) until staff have verified its PAN and ID proof, unless the
 * platform allows booking before verification. Covers the agent's own
 * sub-agents and staff too: the check is on the agency, not the person.
 */
class AgentVerificationGate
{
    public const BLOCKED = ['awaiting_documents', 'pending', 'rejected'];

    public static function check(Booking $booking): void
    {
        if (! $booking->created_by_user_id) {
            return;
        }
        $user = User::query()->find($booking->created_by_user_id);
        if (! $user || ! in_array($user->role, [User::ROLE_AGENT, User::ROLE_SUB_AGENT, User::ROLE_STAFF_USER], true)) {
            return;
        }
        // The agency: the user's own tenant, or the agent tenant above a sub-agent.
        $t = $user->tenant;
        for ($i = 0; $t && $i < 4 && ! data_get($t->config, 'signup.kyc'); $i++) {
            $t = $t->type === Tenant::TYPE_MASTER || $t->type === Tenant::TYPE_WHITE_LABEL ? null : $t->parent;
        }
        if (! $t || ! in_array(data_get($t->config, 'signup.kyc'), self::BLOCKED, true)) {
            return;
        }
        if (app(SettingsService::class)->value('engagement', 'agent_signup.book_before_verification', false)) {
            return;
        }
        abort(403, 'Your business verification is not complete yet. Upload your PAN and ID proof under Business verification; you can book as soon as we have checked them.');
    }
}
