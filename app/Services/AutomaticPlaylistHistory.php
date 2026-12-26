<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AutomaticPlaylistHistory
{
    public function recent(): array
    {
        return DB::table('automatic_playlist_genres')->orderByDesc('id')->limit(20)
            ->get(['id', 'genre', 'playlist_title', 'created_at'])->toArray();
    }

    public function recentGenres(): array
    {
        $genres = [];
        foreach (DB::table('automatic_playlist_genres')->orderByDesc('id')->select('genre')->cursor() as $row) {
            $key = mb_strtolower($row->genre);
            if (! isset($genres[$key])) {
                $genres[$key] = $row->genre;
            }
            if (count($genres) === 3) {
                break;
            }
        }

        return array_values($genres);
    }

    public function record(string $title, array $genres): void
    {
        $createdAt = now();
        DB::table('automatic_playlist_genres')->insert(array_map(fn ($genre) => [
            'genre' => $genre, 'playlist_title' => $title, 'created_at' => $createdAt,
        ], $genres));
    }
}
