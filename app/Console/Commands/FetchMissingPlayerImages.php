<?php

namespace App\Console\Commands;

use App\Models\Player;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class FetchMissingPlayerImages extends Command
{
    protected $signature = 'players:fetch-missing-images
                            {--limit=0 : Maximum number of players to process (0 = all)}
                            {--dry-run : List candidates without downloading or updating}
                            {--force : Re-download even when the local file already exists}';

    protected $description = 'Download API-Sports photos for players whose image is still default.png';

    public function handle(): int
    {
        $candidates = Player::query()
            ->where($this->missingImageFilter())
            ->orderBy('id')
            ->get();

        $withId    = $candidates->filter(fn (Player $player) => !empty($player->player_id));
        $withoutId = $candidates->count() - $withId->count();

        $limit = (int) $this->option('limit');
        if ($limit > 0) {
            $withId = $withId->take($limit);
        }

        if ($candidates->isEmpty()) {
            $this->info('No players are missing a photo.');

            return 0;
        }

        if ($this->option('dry-run')) {
            $rows = $candidates->map(fn (Player $player) => [
                'id'         => $player->id,
                'player_id'  => $player->player_id ?? '-',
                'image'      => $player->image ?? '(null)',
                'source_url' => $player->player_id
                    ? $this->sourceUrl((int) $player->player_id)
                    : '(no player_id)',
            ]);

            $this->table(['Player row', 'player_id', 'Current image', 'Source URL'], $rows->all());
            $this->comment(count($rows) . ' candidate(s) found; nothing was downloaded or changed.');

            return 0;
        }

        Storage::disk('public')->makeDirectory('uploads/players_images');

        $downloaded = 0;
        $failed     = 0;
        $skipped    = 0;

        $bar = $this->output->createProgressBar($withId->count());
        $bar->start();

        foreach ($withId as $player) {
            $externalId = (int) $player->player_id;
            $path       = 'uploads/players_images/' . $externalId . '.png';

            if (!$this->option('force') && Storage::disk('public')->exists($path)) {
                $skipped++;
                $bar->advance();

                continue;
            }

            try {
                $response = Http::timeout(20)->get($this->sourceUrl($externalId));
                $type     = strtolower((string) $response->header('Content-Type'));
                $body     = $response->body();

                if (!$response->successful() || !str_starts_with($type, 'image/') || strlen($body) < 100) {
                    $failed++;
                    Log::warning('players:fetch-missing-images — no usable photo', [
                        'player_row' => $player->id,
                        'player_id'  => $externalId,
                        'status'     => $response->status(),
                        'type'       => $type,
                    ]);
                } else {
                    Storage::disk('public')->put($path, $body, 'public');

                    Player::query()
                        ->where('id', $player->id)
                        ->where($this->missingImageFilter())
                        ->update(['image' => basename($path)]);

                    $downloaded++;
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('players:fetch-missing-images — request failed', [
                    'player_row' => $player->id,
                    'player_id'  => $externalId,
                    'error'      => $e->getMessage(),
                ]);
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->table(['Result', 'Count'], [
            ['Downloaded', $downloaded],
            ['Failed', $failed],
            ['Skipped (file already exists)', $skipped],
            ['Skipped (no player_id)', $withoutId],
        ]);

        return 0;
    }

    private function sourceUrl(int $externalId): string
    {
        return 'https://media.api-sports.io/football/players/' . $externalId . '.png';
    }

    private function missingImageFilter(): \Closure
    {
        return fn (Builder $query) => $query
            ->whereNull('image')
            ->orWhere('image', '')
            ->orWhere('image', 'default.png');
    }
}
