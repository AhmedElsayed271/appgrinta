<?php

namespace App\Console\Commands;

use App\Models\Post;
use App\Services\PostNotificationService;
use Illuminate\Console\Command;

class PublishScheduledPosts extends Command
{
    protected $signature = 'posts:publish-scheduled';

    protected $description = 'Send the push notification for scheduled posts once their publish time is due';

    /**
     * How long an immediately-published post (published_at = null) may keep
     * retrying its notification after the first inline attempt failed.
     */
    private const IMMEDIATE_RETRY_MINUTES = 30;

    /**
     * Hard cap on immediate retries: a failure that only affects one language
     * would otherwise re-send the language that already succeeded on every
     * run, turning a fix for lost pushes into a new source of duplicates.
     */
    private const IMMEDIATE_MAX_ATTEMPTS = 5;

    public function __construct()
    {
        parent::__construct();
    }

    public function handle(PostNotificationService $notifier): int
    {
        $scheduled = Post::query()
            ->dueForNotification()
            ->orderBy('published_at')
            ->get();

        // Immediately-published posts (published_at = null) notify inline when
        // they are saved, and `scopeDueForNotification()` ignores them, so a
        // failed first attempt had no retry path at all. Re-check the last
        // few minutes only, so old posts are never re-pushed.
        $immediate = Post::query()
            ->whereNull('published_at')
            ->whereNull('notified_at')
            ->where('created_at', '>=', now()->subMinutes(self::IMMEDIATE_RETRY_MINUTES))
            ->orderBy('id')
            ->get();

        $due = $scheduled->concat($immediate);

        if ($due->isEmpty()) {
            return self::SUCCESS;
        }

        foreach ($due as $post) {
            $cacheKey     = 'post_notify_attempts:' . $post->id;
            $isImmediate  = $post->published_at === null;
            $attempts     = $isImmediate ? (int) cache()->get($cacheKey, 0) : 0;

            if ($isImmediate && $attempts >= self::IMMEDIATE_MAX_ATTEMPTS) {
                // Give up instead of retrying forever: the retry would re-send
                // the language that already succeeded while the other one keeps
                // failing, which is exactly the duplicate storm we are fixing.
                $post->forceFill(['notified_at' => now()])->save();
                cache()->forget($cacheKey);
                $this->warn("Gave up on post #{$post->id} after {$attempts} failed attempts.");

                continue;
            }

            $sent = $notifier->send($post);
            if ($sent) {
                $post->forceFill(['notified_at' => now()])->save();
                cache()->forget($cacheKey);
                $this->info("Sent notification for post #{$post->id}.");
            } else {
                if ($isImmediate) {
                    cache()->put($cacheKey, $attempts + 1, now()->addHours(2));
                }
                $this->warn("Failed to send notification for post #{$post->id}; will retry on next run.");
            }
        }

        return self::SUCCESS;
    }
}
