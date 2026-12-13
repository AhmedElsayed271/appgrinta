<?php

namespace App\Services;

use App\Models\Post;
use App\Traits\Notify;
use Illuminate\Support\Facades\Log;

class PostNotificationService
{
    use Notify;

    /**
     * Send the push notification for a post to all clients (en + ar).
     *
     * @return bool true when the send attempt completed without exception
     */
    public function send(Post $post): bool
    {
        try {
            $tokens_en = array_filter(array_unique(array_merge(
                \App\Models\Client::where('locale', 'en')->whereNotNull('fb_token')->pluck('fb_token')->toArray(),
                \App\Models\Guest::tokensForPostLocale('en')
            )));

            $tokens_ar = array_filter(array_unique(array_merge(
                \App\Models\Client::where('locale', 'ar')->whereNotNull('fb_token')->pluck('fb_token')->toArray(),
                \App\Models\Guest::tokensForPostLocale('ar')
            )));

            $imageUrl = $post->image
                ? asset('storage/uploads/post_images/' . $post->image)
                : '';

            $notify = [
                'type' => 'post',
                'id' => (string)$post->id,
            ];

            // English
            if (!empty($tokens_en)) {
                $titleEn = $post->translate('en')?->name ?? $post->translate('ar')?->name ?? 'New Post';
                $bodyEn = $this->excerpt($post->translate('en')?->description);

                $this->topicNotifyByFirebaseTokens($tokens_en, [
                    'title' => $this->cleanText($titleEn),
                    'body' => $bodyEn,
                    'image' => $imageUrl,
                    'notify' => $notify,
                ]);
            }

            // Arabic
            if (!empty($tokens_ar)) {
                $titleAr = $post->translate('ar')?->name ?? $post->translate('en')?->name ?? 'منشور جديد';
                $bodyAr = $this->excerpt($post->translate('ar')?->description);

                $this->topicNotifyByFirebaseTokens($tokens_ar, [
                    'title' => $this->cleanText($titleAr),
                    'body' => $bodyAr,
                    'image' => $imageUrl,
                    'notify' => $notify,
                ]);
            }

            return true;
        } catch (\Throwable $e) {
            // Don't fail the post creation if notification fails
            Log::error('Auto post notification failed', [
                'post_id' => $post->id,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Build a short push body from the post description.
     *
     * `substr()` counted bytes, so cutting Arabic text (2 bytes per letter)
     * at 100 bytes almost always split a character in half. The resulting
     * invalid UTF-8 made json_encode() throw inside the FCM client, the error
     * was swallowed per chunk and the Arabic push was never delivered while
     * `notified_at` was still written. mb_substr() is character-based, and
     * cleanText() removes any invalid bytes that may already be stored.
     */
    private function excerpt(?string $description, int $limit = 100): string
    {
        $text = $this->cleanText($description);

        if ($text === '') {
            return '';
        }

        return mb_substr($text, 0, $limit, 'UTF-8') . '...';
    }

    /**
     * Strip tags and make sure the value is valid UTF-8 (FCM payloads are
     * json_encoded, which fails hard on malformed multi-byte sequences).
     */
    private function cleanText(?string $text): string
    {
        $text = trim(strip_tags((string) $text));

        if ($text === '') {
            return '';
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        return trim($text);
    }
}
