<?php

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PlaylistScheduler
{
    public function withLock(callable $callback): mixed
    {
        $handle = fopen(storage_path('framework/schedule-playlist-generator.lock'), 'c');
        if ($handle === false) {
            throw new RuntimeException('Could not open the scheduler lock.');
        }
        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw new DomainException('A scheduled playlist operation is still running. Try again later.');
            }

            try {
                return $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    public function run(Plex $plex): void
    {
        try {
            $this->withLock(fn () => $this->runLocked($plex));
        } catch (DomainException $exception) {
            // Another invocation is already running.
        }
    }

    private function runLocked(Plex $plex): void
    {
        $now = now();
        $slot = $now->format('Y-m-d H');
        $schedule = DB::table('playlist_schedules')->where('id', 1)->first();
        if (! $schedule || ! $schedule->enabled || $schedule->pending
            || ! in_array($now->hour, json_decode($schedule->hours, true, flags: JSON_THROW_ON_ERROR), true)) {
            return;
        }

        $claimed = DB::table('playlist_schedules')->where('id', 1)->where('enabled', true)
            ->where('pending', false)
            ->where(fn ($query) => $query->whereNull('last_slot')->orWhere('last_slot', '!=', $slot))
            ->update(['pending' => true, 'last_slot' => $slot, 'status' => 'Generation in progress.', 'updated_at' => now()]);
        if (! $claimed) {
            return;
        }

        try {
            $selection = $plex->sampleAutomaticPlaylist($schedule->library);
            $period = match (true) {
                $now->hour < 6 => 'Night',
                $now->hour < 12 => 'Morning',
                $now->hour < 17 => 'Afternoon',
                $now->hour < 21 => 'Evening',
                default => 'Night',
            };
            $suffix = ' - '.$period.' '.$now->format('Y-m-d Hi').' '.Str::lower(Str::random(6));
            $title = mb_substr($plex->automaticPlaylistTitle($selection['genres']), 0, 150 - mb_strlen($suffix)).$suffix;

            $plex->createPlaylist(
                $title, $schedule->library, $selection['seeds'], null, $schedule->track_limit,
                (float) $schedule->sonic_distance, selectedGenres: array_map('mb_strtolower', $selection['genres']),
                includeSeeds: false,
                created: function (array $playlist) {
                    DB::table('scheduled_playlists')->insert([
                        'plex_id' => (string) $playlist['ratingKey'], 'guid' => $playlist['guid'],
                        'title' => $playlist['title'], 'created_at' => now(), 'updated_at' => now(),
                    ]);
                },
            );

            while (DB::table('scheduled_playlists')->count() > $schedule->max_playlists) {
                $oldest = DB::table('scheduled_playlists')->orderBy('id')->first();
                if (! $oldest) {
                    throw new RuntimeException('Could not identify the oldest scheduled playlist.');
                }
                $plex->deletePlaylist($oldest->plex_id, $oldest->guid, $oldest->title);
                DB::table('scheduled_playlists')->where('id', $oldest->id)->delete();
            }

            DB::table('playlist_schedules')->where('id', 1)->update([
                'pending' => false, 'status' => 'Last scheduled playlist created successfully.', 'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            DB::table('playlist_schedules')->where('id', 1)->update([
                'status' => 'Scheduling paused after an error. Check Plex and the application logs before resuming.',
                'updated_at' => now(),
            ]);
            report($exception);
        }
    }
}
