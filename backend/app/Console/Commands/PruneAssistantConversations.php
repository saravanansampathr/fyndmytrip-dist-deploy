<?php

namespace App\Console\Commands;

use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\Assistant\Models\AssistantMessage;
use App\Domains\Assistant\Services\AssistantSettings;
use Illuminate\Console\Command;

/**
 * Deletes travel-assistant conversations older than "keep_days" (Admin:
 * assistant settings, default 180). Hand-offs live on as their lead or
 * support ticket, which keep their own copy of the last messages.
 */
class PruneAssistantConversations extends Command
{
    protected $signature = 'assistant:prune';

    protected $description = 'Delete old travel-assistant conversations';

    public function handle(AssistantSettings $settings): int
    {
        $days = max(7, (int) ($settings->all()['keep_days'] ?? 180));
        $cut = now()->subDays($days);
        $n = 0;
        AssistantConversation::query()->where(fn ($q) => $q->where('last_message_at', '<', $cut)->orWhere(fn ($q) => $q->whereNull('last_message_at')->where('created_at', '<', $cut)))
            ->select('id')->chunkById(500, function ($rows) use (&$n) {
                $ids = $rows->pluck('id');
                AssistantMessage::query()->whereIn('conversation_id', $ids)->delete();
                $n += AssistantConversation::query()->whereIn('id', $ids)->delete();
            });
        $this->info("Deleted {$n} conversations older than {$days} days.");

        return self::SUCCESS;
    }
}
