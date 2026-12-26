<?php

namespace App\Http\Controllers;

use App\Services\AutomaticPlaylistHistory;
use App\Services\Plex;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

class PlaylistController extends Controller
{
    public function index(Request $request, Plex $plex)
    {
        if ($request->session()->has('overwrite_candidate.automatic_key')) {
            $request->session()->keep('automatic_playlist');
        }

        try {
            $libraries = $plex->libraries();
            $playlists = $plex->playlists();
            $libraries = array_map(fn ($library) => array_intersect_key($library, array_flip(['key', 'title'])), $libraries);
            $playlists = array_map(fn ($playlist) => array_intersect_key($playlist, array_flip(['ratingKey', 'title', 'playlistType', 'smart', 'leafCount'])), $playlists);
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            return view('playlists', ['libraries' => [], 'playlists' => [], 'selectedPlaylist' => null, 'playlistItems' => [], 'playlistRevision' => null, 'connectionError' => 'Could not connect to Plex. Check PLEX_URL and PLEX_TOKEN in your .env file.']);
        }

        $selectedPlaylist = null;
        $playlistItems = [];
        $playlistRevision = null;
        $playlistError = null;
        if ($request->has('playlist')) {
            $data = $request->validate(['playlist' => ['required', 'string', 'regex:/^[0-9]+$/']]);
            try {
                $details = $plex->playlistDetails($data['playlist']);
                $selectedPlaylist = $details['playlist'];
                $playlistItems = $details['items'];
                $playlistRevision = $details['revision'];
            } catch (DomainException $exception) {
                $selectedPlaylist = null;
                $playlistError = $exception->getMessage();
            } catch (ConnectionException|RequestException|RuntimeException $exception) {
                report($exception);
                $selectedPlaylist = null;
                $playlistError = 'Could not load the playlist from Plex. Check your connection and try again.';
            }
        }

        return view('playlists', compact('libraries', 'playlists', 'selectedPlaylist', 'playlistItems', 'playlistRevision', 'playlistError') + ['connectionError' => null]);
    }

    public function filters(Request $request, Plex $plex)
    {
        $data = $request->validate([
            'library' => ['required', 'string', 'regex:/^[0-9]+$/'],
        ]);

        try {
            return response()->json($plex->filterChoices($data['library']));
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'Could not load filters from Plex. Check your connection and try again.'], 502);
        }
    }

    public function details(Plex $plex, string $playlist)
    {
        try {
            return response()->json($plex->playlistDetails($playlist));
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'Could not load the playlist from Plex. Check your connection and try again.'], 502);
        }
    }

    public function playlistSuggestions(Request $request, Plex $plex, string $playlist)
    {
        $data = $request->validate(['revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/']]);

        try {
            return response()->json($plex->playlistSuggestions($playlist, $data['revision']));
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'Could not load playlist suggestions from Plex. Check your connection and try again.'], 502);
        }
    }

    public function seeds(Request $request, Plex $plex)
    {
        $data = $request->validate([
            'library' => ['required', 'string', 'regex:/^[0-9]+$/'],
            'search' => ['required', 'string', 'min:2', 'max:200'],
        ]);

        try {
            return response()->json($plex->searchSeeds($data['library'], $data['search']));
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'Could not search Plex tracks. Check your connection and try again.'], 502);
        }
    }

    public function suggestions(Request $request, Plex $plex)
    {
        $data = $request->validate([
            'library' => ['required', 'string', 'regex:/^[0-9]+$/'],
            'seed' => ['required', 'string', 'regex:/^[0-9]+$/'],
            'sonic_distance' => ['nullable', 'in:0.25,0.35,0.5,1.0'],
        ]);

        try {
            return response()->json($plex->suggestSeeds($data['library'], $data['seed'], (float) ($data['sonic_distance'] ?? 0.5)));
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'Could not load sonic suggestions from Plex. Check your connection and try again.'], 502);
        }
    }

    public function store(Request $request, Plex $plex, AutomaticPlaylistHistory $history)
    {
        $data = $request->validate([
            'form_context' => ['nullable', 'in:create,automatic'],
            'title' => ['required_unless:form_context,automatic', 'required_with:automatic_key', 'nullable', 'string', 'max:150'],
            'library' => ['required', 'string', 'regex:/^[0-9]+$/'],
            'rating' => ['nullable', 'integer', 'min:1', 'max:10'],
            'limit' => ['required', 'integer', 'min:1', 'max:500'],
            'max_genres' => ['sometimes', 'required', 'integer', 'min:1', 'max:10'],
            'seeds' => ['required_unless:form_context,automatic', 'array', 'min:1', 'max:20'],
            'seeds.*' => ['required', 'string', 'regex:/^[0-9]+$/', 'distinct'],
            'seed_labels' => ['nullable', 'array', 'max:20'],
            'seed_labels.*' => ['nullable', 'string', 'max:500'],
            'sonic_distance' => ['nullable', 'in:0.25,0.35,0.5,1.0'],
            'overwrite_id' => ['nullable', 'string', 'regex:/^[0-9]+$/'],
            'overwrite_guid' => ['nullable', 'string', 'max:200'],
            'automatic_key' => ['nullable', 'string', 'size:32', 'alpha_num'],
        ]);

        $automatic = ($data['form_context'] ?? null) === 'automatic';
        $maxGenres = (int) ($data['max_genres'] ?? 3);
        if (! $automatic && count($data['seeds']) > (int) $data['limit']) {
            return back()->withInput()->withErrors(['limit' => 'Maximum tracks must be at least the number of selected seeds.']);
        }

        try {
            if ($automatic) {
                if (isset($data['automatic_key'])) {
                    $saved = $request->session()->get('automatic_playlist');
                    if (! is_array($saved) || ($saved['key'] ?? null) !== $data['automatic_key']
                        || ($saved['library'] ?? null) !== $data['library']
                        || ($saved['max_genres'] ?? null) !== $maxGenres) {
                        throw new DomainException('The automatic playlist selection expired, or the library or maximum genres changed. Submit again to select new genres.');
                    }
                    $selection = $saved['selection'];
                    $title = $data['title'];
                } else {
                    if (isset($data['overwrite_id'])) {
                        throw new DomainException('The automatic playlist selection expired. Submit again to select new genres.');
                    }
                    $selection = $plex->sampleAutomaticPlaylist($data['library'], $history->recentGenres(), $maxGenres);
                    $title = $plex->automaticPlaylistTitle($selection['title_genres']);
                }
            } else {
                $title = $data['title'];
            }

            $existing = $plex->findPlaylist($title);
            if ($existing !== null && (! isset($data['overwrite_id'])
                || $data['overwrite_id'] !== (string) $existing['ratingKey']
                || ($data['overwrite_guid'] ?? null) !== $existing['guid'])) {
                $candidate = [
                    'ratingKey' => $existing['ratingKey'],
                    'guid' => $existing['guid'],
                    'title' => $existing['title'],
                ];
                if ($automatic) {
                    $candidate['automatic_key'] = Str::random(32);
                    $request->session()->flash('automatic_playlist', [
                        'key' => $candidate['automatic_key'], 'library' => $data['library'],
                        'max_genres' => $maxGenres, 'selection' => $selection,
                    ]);
                    $request->merge(['title' => $title]);
                }

                return back()->withInput()->with('overwrite_candidate', $candidate)
                    ->withErrors(['title' => 'An audio playlist with this name already exists. Confirm replacement below or choose another name.']);
            }
            if ($existing === null && isset($data['overwrite_id'])) {
                throw new DomainException('The playlist selected for replacement no longer matches this name. Review the name and submit again.');
            }

            if ($automatic) {
                $result = $plex->createPlaylist($title, $data['library'], $selection['seeds'], null, (int) $data['limit'], (float) ($data['sonic_distance'] ?? 0.5), $existing, array_map('mb_strtolower', $selection['genres']), false);
            } else {
                $result = $plex->createPlaylist($data['title'], $data['library'], $data['seeds'], isset($data['rating']) ? (int) $data['rating'] : null, (int) $data['limit'], (float) ($data['sonic_distance'] ?? 0.5), $existing);
            }
        } catch (QueryException $exception) {
            report($exception);

            return back()->withInput()->withErrors(['plex' => 'Could not load automatic playlist genre history. Check the application logs before retrying.']);
        } catch (DomainException $exception) {
            return back()->withInput()->withErrors(['plex' => $exception->getMessage()]);
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            report($exception);

            return back()->withInput()->withErrors(['plex' => 'Could not confirm playlist creation. Check Plex before retrying, as it may have created the playlist.']);
        }

        $trackCount = $result['trackCount'];
        $message = $existing === null ? 'Playlist created in Plex.' : 'Playlist replaced in Plex.';
        $message .= " {$trackCount} ".($trackCount === 1 ? 'track was' : 'tracks were').' submitted.';
        if ($automatic) {
            $message .= ' Playlist: '.$title.'. Selected genres: '.implode(', ', $selection['genres']).'.';
        }
        if ($trackCount < (int) $data['limit']) {
            $message .= $automatic
                ? ' Fewer tracks were available than requested; try again or choose a broader sonic distance.'
                : ' Fewer tracks were available than requested; try more seeds, a broader sonic distance, or a lower rating.';
        }
        if ($automatic) {
            try {
                $history->record($title, $selection['genres']);
            } catch (QueryException $exception) {
                report($exception);
                $message .= ' Genre history could not be saved; check the application logs.';
            }
        }

        return redirect()->route('home', ['playlist' => $result['id']])->with('success', $message);
    }
}
