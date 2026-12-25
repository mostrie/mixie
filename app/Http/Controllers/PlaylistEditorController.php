<?php

namespace App\Http\Controllers;

use App\Services\Plex;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use RuntimeException;

class PlaylistEditorController extends Controller
{
    public function add(Request $request, Plex $plex, string $playlist)
    {
        $data = $request->validate($this->identityRules() + [
            'revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'track' => ['required', 'string', 'regex:/^[0-9]+$/'],
        ]);

        try {
            $plex->addPlaylistTrack($playlist, $data['guid'], $data['title'], $data['revision'], $data['track']);
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'Could not confirm the playlist change. Check Plex before retrying.'], 502);
        }

        return response()->json(['message' => 'Track added to the playlist in Plex.']);
    }

    public function rename(Request $request, Plex $plex, string $playlist)
    {
        $data = $request->validate($this->identityRules() + ['new_title' => ['required', 'string', 'max:150']]);

        try {
            $plex->renamePlaylist($playlist, $data['guid'], $data['title'], $data['new_title']);
        } catch (DomainException $exception) {
            return $request->expectsJson() ? response()->json(['message' => $exception->getMessage()], 409)
                : $this->error($playlist, $exception->getMessage())->withInput($request->only('new_title'));
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            $message = 'Could not confirm the playlist change. Check Plex before retrying.';

            return $request->expectsJson() ? response()->json(['message' => $message], 502)
                : $this->error($playlist, $message)->withInput($request->only('new_title'));
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Playlist renamed in Plex.']);
        }

        return redirect()->route('home', ['playlist' => $playlist])->with('success', 'Playlist renamed in Plex.');
    }

    public function delete(Request $request, Plex $plex, string $playlist)
    {
        $data = $request->validate($this->identityRules() + ['confirm_delete' => ['accepted']]);

        try {
            $plex->deletePlaylist($playlist, $data['guid'], $data['title']);
        } catch (DomainException $exception) {
            return $request->expectsJson() ? response()->json(['message' => $exception->getMessage()], 409) : $this->error($playlist, $exception->getMessage());
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            $message = 'Could not confirm the playlist deletion. Check Plex before retrying.';

            return $request->expectsJson() ? response()->json(['message' => $message], 502) : $this->error($playlist, $message);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Playlist deleted from Plex.']);
        }

        return redirect()->route('home')->with('success', 'Playlist deleted from Plex.');
    }

    public function item(Request $request, Plex $plex, string $playlist, string $item)
    {
        $data = $request->validate($this->identityRules() + [
            'revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'action' => ['required', 'in:remove,up,down,move'],
            'after' => ['present_if:action,move', 'nullable', 'string', 'regex:/^[0-9]+$/'],
            'confirm_remove' => ['exclude_unless:action,remove', 'accepted'],
        ]);

        try {
            $plex->editPlaylistItem($playlist, $data['guid'], $data['title'], $item, $data['revision'], $data['action'], $data['after'] ?? null);
        } catch (DomainException $exception) {
            return $request->expectsJson() ? response()->json(['message' => $exception->getMessage()], 409) : $this->error($playlist, $exception->getMessage());
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            $message = 'Could not confirm the playlist change. Check Plex before retrying.';

            return $request->expectsJson() ? response()->json(['message' => $message], 502) : $this->error($playlist, $message);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Playlist updated in Plex.']);
        }

        $parameters = ['playlist' => $playlist];
        if ($data['action'] !== 'remove') {
            $parameters['focus_item'] = $item;
        }

        return redirect()->route('home', $parameters)->with('success', 'Playlist updated in Plex.');
    }

    private function identityRules(): array
    {
        return [
            'guid' => ['required', 'string', 'max:1000'],
            'title' => ['required', 'string', 'max:1000'],
        ];
    }

    private function error(string $playlist, string $message)
    {
        return redirect()->route('home', ['playlist' => $playlist])->withErrors(['playlist' => $message]);
    }
}
