<?php

namespace App\Domains\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/** One in-app notification for one person (the bell in the portal header). See InAppNotifier. */
class UserNotification extends Model
{
    protected $fillable = ['user_id', 'tenant_id', 'type', 'title', 'body', 'link', 'subject_type', 'subject_id', 'read_at'];

    protected $casts = ['read_at' => 'datetime'];
}
