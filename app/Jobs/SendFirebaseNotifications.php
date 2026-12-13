<?php

namespace App\Jobs;

use App\Services\FirebaseService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendFirebaseNotifications implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300; // 5 minutes
    public int $tries   = 3;

    public function __construct(
        protected array $tokens,
        protected array $data,
        protected array $notificationIds = []
    ) {}

    public function handle(): void
    {
        $firebaseService = new FirebaseService();

        // Process in chunks of 500 to avoid memory issues
        $chunks        = array_chunk($this->tokens, 500);
        $hardFailures  = 0;
        $sentAny       = false;
        $firstFailure  = null;

        foreach ($chunks as $chunk) {
            try {
                $result = $firebaseService->sendNotification($chunk, $this->data, $this->notificationIds);
            } catch (\Throwable $e) {
                $hardFailures += count($chunk);
                $firstFailure ??= $e;
                Log::error('FCM chunk send failed', [
                    'message' => $e->getMessage(),
                    'tokens'  => count($chunk),
                ]);

                continue;
            }

            if (($result['sent'] ?? 0) > 0) {
                $sentAny = true;
            }

            // Only real delivery failures (network / serialization) are worth
            // retrying. Dead tokens are cleaned up and counted as "invalid",
            // so a batch made only of uninstalled devices does not look like
            // a failure and is not retried forever.
            $hardFailures += (int) ($result['failed'] ?? 0);

            if (($result['failed'] ?? 0) > 0) {
                $firstFailure ??= new \RuntimeException(
                    'FCM delivered ' . ($result['sent'] ?? 0) . ' of ' . ($result['attempted'] ?? 0) . ' notifications'
                );
            }
        }

        if ($hardFailures > 0 && ! $sentAny) {
            throw $firstFailure ?? new \RuntimeException('FCM: no notification could be delivered');
        }
    }
}
