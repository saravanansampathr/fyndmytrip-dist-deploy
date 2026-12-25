<?php

namespace App\Domains\WhatsApp\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A group of agents who answer chats together (sales, visa desk, support...). */
class WhatsAppTeam extends Model
{
    protected $table = 'whatsapp_teams';

    protected $fillable = ['tenant_id', 'name', 'auto_assign', 'last_assigned_user_id'];

    protected $casts = ['auto_assign' => 'boolean'];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'whatsapp_team_members', 'team_id', 'user_id')->withTimestamps();
    }
}
