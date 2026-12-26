<?php

namespace App\Http\Controllers;

use App\Services\PlaylistScheduler;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlaylistScheduleController extends Controller
{
    public function show()
    {
        $schedule = DB::table('playlist_schedules')->where('id', 1)->first();
        if ($schedule) {
            $schedule->hours = json_decode($schedule->hours, true, flags: JSON_THROW_ON_ERROR);
            $schedule->enabled = (bool) $schedule->enabled;
            $schedule->pending = (bool) $schedule->pending;
        }

        return response()->json([
            'schedule' => $schedule,
            'timezone' => config('app.timezone'),
            'tracked' => DB::table('scheduled_playlists')->orderBy('id')->get(['id', 'plex_id', 'title']),
        ]);
    }

    public function save(Request $request, PlaylistScheduler $scheduler)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'library' => ['required', 'string', 'regex:/^[0-9]+$/'],
            'track_limit' => ['required', 'integer', 'min:1', 'max:500'],
            'max_genres' => ['sometimes', 'required', 'integer', 'min:1', 'max:10'],
            'sonic_distance' => ['required', Rule::in(['0.25', '0.35', '0.5', '1.0'])],
            'hours' => ['required', 'array', 'min:1', 'max:24'],
            'hours.*' => ['required', 'integer', 'between:0,23', 'distinct'],
            'max_playlists' => ['required', 'integer', 'min:1', 'max:500'],
        ]);

        try {
            $scheduler->withLock(function () use ($data) {
                $current = DB::table('playlist_schedules')->where('id', 1)->first();
                if ($current?->pending) {
                    throw new DomainException('Resolve the paused scheduler before changing its settings.');
                }
                DB::table('playlist_schedules')->updateOrInsert(['id' => 1], [
                    'enabled' => $data['enabled'], 'library' => $data['library'],
                    'track_limit' => $data['track_limit'], 'sonic_distance' => $data['sonic_distance'],
                    'max_genres' => $data['max_genres'] ?? $current?->max_genres ?? 3,
                    'hours' => json_encode(array_map('intval', $data['hours']), JSON_THROW_ON_ERROR),
                    'max_playlists' => $data['max_playlists'], 'status' => 'Schedule saved.', 'updated_at' => now(),
                    'created_at' => $current?->created_at ?? now(),
                ]);
            });
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return $this->show();
    }

    public function resume(Request $request, PlaylistScheduler $scheduler)
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        try {
            $scheduler->withLock(function () {
                DB::table('playlist_schedules')->where('id', 1)->where('pending', true)->update([
                    'pending' => false, 'status' => 'Scheduling resumed after manual review.', 'updated_at' => now(),
                ]);
            });
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return $this->show();
    }

    public function forget(Request $request, PlaylistScheduler $scheduler, string $record)
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        try {
            $scheduler->withLock(function () use ($record) {
                if (! DB::table('playlist_schedules')->where('id', 1)->where('pending', true)->exists()) {
                    throw new DomainException('Tracking can only be changed while the scheduler is paused.');
                }
                if (! DB::table('scheduled_playlists')->where('id', $record)->delete()) {
                    throw new DomainException('The tracked playlist no longer exists.');
                }
            });
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return $this->show();
    }
}
