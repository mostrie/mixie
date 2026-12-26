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
        return DB::table('automatic_playlist_genres')->orderByDesc('id')->limit(3)
            ->pluck('genre')->all();
    }

    public function record(string $title, array $genres): void
    {
        $createdAt = now();
        DB::table('automatic_playlist_genres')->insert(array_map(fn ($genre) => [
            'genre' => $genre, 'playlist_title' => $title, 'created_at' => $createdAt,
        ], $genres));
    }
}
