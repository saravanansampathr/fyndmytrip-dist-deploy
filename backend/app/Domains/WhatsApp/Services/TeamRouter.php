<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppTeam;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Hands a chat that needs a person to a team member, in turn
 * (round robin), when the chat has no agent yet. The chat goes to its own
 * team if it has one, otherwise to the business's first team that assigns
 * automatically. With no teams, chats wait in the inbox for anyone to take.
 */
class TeamRouter
{
    public function assign(WhatsAppConversation $conv): ?int
    {
        if ($conv->assigned_to_user_id) {
            return $conv->assigned_to_user_id;
        }
        $team = $conv->team_id
            ? WhatsAppTeam::query()->find($conv->team_id)
            : WhatsAppTeam::query()->where('tenant_id', $conv->tenant_id)->where('auto_assign', true)->orderBy('id')->first();
        if (! $team || ! $team->auto_assign) {
            return null;
        }

        return DB::transaction(function () use ($team, $conv) {
            $team = WhatsAppTeam::query()->lockForUpdate()->find($team->id);
            $members = $team->members()->where('users.status', User::STATUS_ACTIVE)->orderBy('users.id')->pluck('users.id')->all();
            if (! $members) {
                return null;
            }
            $next = $members[0];
            foreach ($members as $id) {
                if ($id > (int) $team->last_assigned_user_id) {
                    $next = $id;
                    break;
                }
            }
            $team->forceFill(['last_assigned_user_id' => $next])->save();
            $conv->forceFill(['assigned_to_user_id' => $next, 'team_id' => $team->id])->save();

            return $next;
        });
    }
}
