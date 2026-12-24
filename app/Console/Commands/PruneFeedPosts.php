<?php

namespace App\Console\Commands;

use App\Models\FeedSource;
use App\Models\Post;
use Illuminate\Console\Command;

/**
 * Soft-deletes old posts of feed sources that have keep_days set. Posts people reacted to stay:
 * pinned ones and any with a comment or vote. Posts that have been in the trash for PURGE_AFTER_DAYS
 * are then removed for good. The feed_items rows remain either way, so nothing is posted again.
 */
class PruneFeedPosts extends Command
{
    protected $signature = 'posts:prune-feeds {--dry-run : Only count the posts}';

    protected $description = 'Delete old feed posts nobody commented or voted on';

    /** Days a deleted feed post can still be restored. */
    public const PURGE_AFTER_DAYS = 30;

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

            $purged = $this->purge($source);
            $this->info("{$source->name}: {$purged} trashed post(s)".($this->option('dry-run') ? ' would be removed for good' : ' removed for good'));
        }

        return self::SUCCESS;
    }

    private function purge(FeedSource $source): int
    {
        $query = Post::onlyTrashed()
            ->whereIn('id', $source->items()->whereNotNull('post_id')->select('post_id'))
            ->where('deleted_at', '<', now()->subDays(self::PURGE_AFTER_DAYS))
            ->where('is_pinned', false)
            // Members' comments would go with the post, deleted ones included.
            ->whereDoesntHave('comments', fn ($comments) => $comments->withTrashed())
            ->whereDoesntHave('votes');

        if ($this->option('dry-run')) {
            return $query->count();
        }

        $count = 0;

        // One by one, so that attachment files are removed too (see Post::booted).
        $query->chunkById(500, function ($posts) use (&$count) {
            $posts->each->forceDelete();
            $count += $posts->count();
        });

        return $count;
    }
}
