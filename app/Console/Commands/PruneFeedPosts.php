<?php

namespace App\Console\Commands;

use App\Models\FeedSource;
use App\Models\Post;
use Illuminate\Console\Command;

/**
 * Soft-deletes old posts of feed sources that have keep_days set. Posts people reacted to stay:
 * pinned ones and any with a comment or vote. The feed_items rows remain, so nothing is posted again.
 */
class PruneFeedPosts extends Command
{
    protected $signature = 'posts:prune-feeds {--dry-run : Only count the posts}';

    protected $description = 'Delete old feed posts nobody commented or voted on';

    public function handle(): int
    {
        foreach (FeedSource::whereNotNull('keep_days')->where('keep_days', '>', 0)->get() as $source) {
            $query = Post::query()
                ->whereIn('id', $source->items()->whereNotNull('post_id')->select('post_id'))
                ->where('created_at', '<', now()->subDays($source->keep_days))
                ->where('is_pinned', false)
                ->whereDoesntHave('comments')
                ->whereDoesntHave('votes');

            $count = 0;

            if ($this->option('dry-run')) {
                $count = $query->count();
            } else {
                $query->select('id')->chunkById(500, function ($posts) use (&$count) {
                    $count += Post::whereKey($posts->modelKeys())->delete();
                });
            }

            $this->info("{$source->name}: {$count} old post(s)".($this->option('dry-run') ? ' would be deleted' : ' deleted'));
        }

        return self::SUCCESS;
    }
}
