<?php

namespace App\Http\Controllers\Api;

use App\Domains\Notifications\Models\UserNotification;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * The bell in the portal header (gaps-2). Every login sees only its own lines.
 *   GET  /notifications?unread=1&before_id=…   newest first, 30 at a time
 *   GET  /notifications/count                  unread count (the badge)
 *   POST /notifications/{id}/read              mark one read
 *   POST /notifications/read-all               mark all read
 */
class NotificationBellController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate(['unread' => ['nullable', 'boolean'], 'before_id' => ['nullable', 'integer']]);
        $rows = UserNotification::query()->where('user_id', $request->user()->id)
            ->when(! empty($data['unread']), fn ($q) => $q->whereNull('read_at'))
            ->when(! empty($data['before_id']), fn ($q) => $q->where('id', '<', $data['before_id']))
            ->orderByDesc('id')->limit(30)->get();

        return response()->json(['data' => $rows->map(fn (UserNotification $n) => [
            'id' => $n->id, 'type' => $n->type, 'title' => $n->title, 'body' => $n->body, 'link' => $this->safeLink($n->link),
            'read' => $n->read_at !== null, 'created_at' => $n->created_at?->toIso8601String(),
        ]), 'meta' => ['unread' => $this->unread($request)]]);
    }

    public function count(Request $request)
    {
        return response()->json(['data' => ['unread' => $this->unread($request)]]);
    }

    public function read(Request $request, int $notification)
    {
        UserNotification::query()->where('user_id', $request->user()->id)->whereKey($notification)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['unread' => $this->unread($request)]]);
    }

    public function readAll(Request $request)
    {
        UserNotification::query()->where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['unread' => 0]]);
    }

    protected function unread(Request $request): int
    {
        return UserNotification::query()->where('user_id', $request->user()->id)->whereNull('read_at')->count();
    }

    /** Only paths inside the portal are links (never another site). */
    protected function safeLink(?string $link): ?string
    {
        return $link && preg_match('#^/[A-Za-z0-9/_\-?=&.]*$#', $link) && ! str_starts_with($link, '//') ? $link : null;
    }
}
