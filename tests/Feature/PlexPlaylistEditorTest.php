<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlexPlaylistEditorTest extends TestCase
{
    private array $playlist = [
        'ratingKey' => '90', 'guid' => 'playlist-guid', 'title' => 'My Mix',
        'playlistType' => 'audio', 'smart' => false,
    ];

    private array $items = [
        ['playlistItemID' => 101, 'ratingKey' => '42', 'title' => 'First', 'grandparentTitle' => 'Artist'],
        ['playlistItemID' => 102, 'ratingKey' => '42', 'title' => 'Second', 'grandparentTitle' => 'Artist'],
        ['playlistItemID' => 103, 'ratingKey' => '43', 'title' => 'Third', 'grandparentTitle' => 'Artist'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.plex.url' => 'http://plex.test:32400', 'services.plex.token' => 'test-token']);
        config(['services.mixie.password' => 'a-strong-test-password']);
        $this->withSession(['mixie_login' => hash('sha256', 'a-strong-test-password')]);
        Http::preventStrayRequests();
    }

    private function fakePlex(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() !== 'GET') {
                return Http::response('', 204);
            }

            return match ($path) {
                '/library/sections' => Http::response(['MediaContainer' => ['Directory' => []]]),
                '/playlists' => Http::response(['MediaContainer' => ['Metadata' => [$this->playlist]]]),
                '/playlists/90' => Http::response(['MediaContainer' => ['Metadata' => [$this->playlist]]]),
                '/playlists/90/items' => Http::response(['MediaContainer' => ['Metadata' => $this->items, 'size' => count($this->items)]]),
                default => throw new \RuntimeException('Unexpected mocked Plex request.'),
            };
        });
    }

    private function identity(): array
    {
        return ['guid' => 'playlist-guid', 'title' => 'My Mix'];
    }

    private function revision(): string
    {
        return hash('sha256', '101,102,103');
    }

    public function test_selecting_a_playlist_shows_its_tracks_and_editor(): void
    {
        $this->fakePlex();

        $this->get('/?playlist=90')->assertOk()
            ->assertViewHas('selectedPlaylist', fn ($playlist) => $playlist['title'] === 'My Mix')
            ->assertViewHas('playlistItems', fn ($items) => count($items) === 3 && $items[1]['title'] === 'Second');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/playlists/90/items'));
    }

    public function test_creation_errors_reopen_the_creation_tab_when_a_playlist_was_selected(): void
    {
        $this->fakePlex();

        $this->withSession(['_old_input' => ['form_context' => 'create', 'seeds' => ['42']]])
            ->get('/?playlist=90')->assertOk()
            ->assertSee('form_context')->assertSee('create');
    }

    public function test_renaming_verifies_identity_and_uses_plex_title_parameter(): void
    {
        $this->fakePlex();

        $this->post('/playlists/90/rename', $this->identity() + ['new_title' => 'New & Mix'])
            ->assertRedirect('/?playlist=90')->assertSessionHas('success', 'Playlist renamed in Plex.');

        Http::assertSent(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return $request->method() === 'PUT' && parse_url($request->url(), PHP_URL_PATH) === '/playlists/90'
                && ($query['title'] ?? null) === 'New & Mix';
        });
    }

    public function test_deletion_requires_confirmation_and_unchanged_identity(): void
    {
        $this->fakePlex();

        $this->from('/?playlist=90')->post('/playlists/90/delete', $this->identity())
            ->assertSessionHasErrors('confirm_delete');
        $this->post('/playlists/90/delete', ['guid' => 'different', 'title' => 'My Mix', 'confirm_delete' => '1'])
            ->assertSessionHasErrors('playlist');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');

        $this->post('/playlists/90/delete', $this->identity() + ['confirm_delete' => '1'])
            ->assertRedirect('/')->assertSessionHas('success', 'Playlist deleted from Plex.');
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && parse_url($request->url(), PHP_URL_PATH) === '/playlists/90');
    }

    public function test_duplicate_playlist_name_cannot_be_used_for_renaming(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/playlists/90') {
                return Http::response(['MediaContainer' => ['Metadata' => [$this->playlist]]]);
            }

            return Http::response(['MediaContainer' => ['Metadata' => [[
                'ratingKey' => '91', 'guid' => 'other-guid', 'title' => 'Other Mix', 'playlistType' => 'audio',
            ]]]]);
        });

        $this->post('/playlists/90/rename', $this->identity() + ['new_title' => 'other mix'])
            ->assertSessionHasErrors(['playlist' => 'An audio playlist with this name already exists. Choose another name.'])
            ->assertSessionHasInput('new_title', 'other mix');
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_moves_and_removes_use_playlist_item_identifiers(): void
    {
        $this->fakePlex();
        $data = $this->identity() + ['revision' => $this->revision()];

        $this->post('/playlists/90/items/102', $data + ['action' => 'up'])->assertSessionHas('success');
        $this->post('/playlists/90/items/101', $data + ['action' => 'down'])->assertSessionHas('success');
        $this->post('/playlists/90/items/102', $data + ['action' => 'remove', 'confirm_remove' => '1'])->assertSessionHas('success');

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && parse_url($request->url(), PHP_URL_PATH) === '/playlists/90/items/102/move'
            && parse_url($request->url(), PHP_URL_QUERY) === null);
        Http::assertSent(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return $request->method() === 'PUT' && parse_url($request->url(), PHP_URL_PATH) === '/playlists/90/items/101/move'
                && ($query['after'] ?? null) === '102';
        });
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && parse_url($request->url(), PHP_URL_PATH) === '/playlists/90/items/102');
    }

    public function test_changed_track_order_is_not_modified(): void
    {
        $this->fakePlex();

        $this->post('/playlists/90/items/102', $this->identity() + ['revision' => str_repeat('0', 64), 'action' => 'remove', 'confirm_remove' => '1'])
            ->assertSessionHasErrors(['playlist' => 'The playlist tracks changed. Reload it before making changes.']);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_dragging_moves_a_track_after_another_or_to_the_start(): void
    {
        $this->fakePlex();
        $data = $this->identity() + ['revision' => $this->revision(), 'action' => 'move'];

        $this->post('/playlists/90/items/103', $data + ['after' => '101'])
            ->assertRedirect('/?playlist=90&focus_item=103')->assertSessionHas('success');
        $this->post('/playlists/90/items/103', $data + ['after' => ''])->assertSessionHas('success');

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->url() === 'http://plex.test:32400/playlists/90/items/103/move?after=101');
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->url() === 'http://plex.test:32400/playlists/90/items/103/move');
    }

    public function test_removing_a_track_requires_confirmation(): void
    {
        $this->fakePlex();

        $this->from('/?playlist=90')->post('/playlists/90/items/102', $this->identity() + [
            'revision' => $this->revision(), 'action' => 'remove',
        ])->assertSessionHasErrors('confirm_remove');
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_dragging_rejects_missing_invalid_and_stale_targets(): void
    {
        $this->fakePlex();
        $data = $this->identity() + ['revision' => $this->revision(), 'action' => 'move'];

        $this->from('/?playlist=90')->post('/playlists/90/items/103', $data)->assertSessionHasErrors('after');
        $this->post('/playlists/90/items/103', $data + ['after' => '103'])->assertSessionHasErrors('playlist');
        $this->post('/playlists/90/items/103', $data + ['after' => '999'])->assertSessionHasErrors('playlist');
        $this->post('/playlists/90/items/103', $data + ['after' => '102'])->assertSessionHasErrors('playlist');
        $this->post('/playlists/90/items/103', $this->identity() + [
            'revision' => str_repeat('0', 64), 'action' => 'move', 'after' => '101',
        ])->assertSessionHasErrors('playlist');
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_smart_playlist_tracks_are_read_only(): void
    {
        $this->playlist['smart'] = true;
        $this->fakePlex();

        $this->get('/?playlist=90')->assertOk()
            ->assertViewHas('selectedPlaylist', fn ($playlist) => $playlist['smart'] === true);
        $this->post('/playlists/90/items/102', $this->identity() + ['revision' => $this->revision(), 'action' => 'remove', 'confirm_remove' => '1'])
            ->assertSessionHasErrors('playlist');
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_playlist_items_are_paginated_before_editing(): void
    {
        $items = array_map(fn ($id) => ['playlistItemID' => $id, 'title' => 'Track '.$id], range(1, 201));
        Http::fake(function (Request $request) use ($items) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/playlists/90/items') {
                $offset = (int) $request['X-Plex-Container-Start'];

                return Http::response(['MediaContainer' => ['Metadata' => array_slice($items, $offset, 200), 'totalSize' => 201]]);
            }

            return Http::response(['MediaContainer' => ['Metadata' => [$this->playlist]]]);
        });
        $revision = hash('sha256', implode(',', range(1, 201)));

        $this->post('/playlists/90/items/201', $this->identity() + ['revision' => $revision, 'action' => 'up'])
            ->assertSessionHas('success');
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && parse_url($request->url(), PHP_URL_PATH) === '/playlists/90/items'
            && $request['X-Plex-Container-Start'] == 200);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/playlists/90/items/201/move?after=199'));
    }

    public function test_malformed_items_response_is_reported_instead_of_showing_an_empty_playlist(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ($path) {
                '/library/sections' => Http::response(['MediaContainer' => ['Directory' => []]]),
                '/playlists/90/items' => Http::response(['MediaContainer' => []]),
                default => Http::response(['MediaContainer' => ['Metadata' => [$this->playlist]]]),
            };
        });

        $this->get('/?playlist=90')->assertOk()->assertSee('Could not load the playlist from Plex.')
            ->assertDontSee('No tracks in this playlist.');
    }

    public function test_json_editor_loads_and_updates_without_redirects(): void
    {
        $this->playlist['unneeded'] = 'private metadata';
        $this->items[0]['unneeded'] = 'private metadata';
        $this->fakePlex();

        $this->getJson('/playlists/90/details')->assertOk()
            ->assertJsonPath('playlist.title', 'My Mix')
            ->assertJsonPath('items.1.playlistItemID', 102)
            ->assertJsonPath('revision', $this->revision())
            ->assertJsonMissingPath('playlist.unneeded')
            ->assertJsonMissingPath('items.0.unneeded');
        $this->postJson('/playlists/90/items/103', $this->identity() + [
            'revision' => $this->revision(), 'action' => 'move', 'after' => '101',
        ])->assertOk()->assertJsonPath('message', 'Playlist updated in Plex.');
        $this->postJson('/playlists/90/items/103', $this->identity() + [
            'revision' => str_repeat('0', 64), 'action' => 'move', 'after' => '101',
        ])->assertStatus(409)->assertJsonPath('message', 'The playlist tracks changed. Reload it before making changes.');
    }

    public function test_playlist_suggestions_reuse_sonic_and_genre_matches_across_libraries(): void
    {
        Http::fake(function (Request $request) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $tracks = [
            '42' => ['ratingKey' => '42', 'type' => 'track', 'librarySectionID' => 1, 'Genre' => [['tag' => 'Rock']]],
            '43' => ['ratingKey' => '43', 'type' => 'track', 'librarySectionID' => 2],
            '50' => ['ratingKey' => '50', 'type' => 'track', 'librarySectionID' => 1, 'title' => 'Sonic one'],
            '51' => ['ratingKey' => '51', 'type' => 'track', 'librarySectionID' => 2, 'title' => 'Sonic two'],
            '60' => ['ratingKey' => '60', 'type' => 'track', 'librarySectionID' => 1, 'title' => 'Genre'],
        ];
        $container = match ($path) {
            '/playlists/90' => ['Metadata' => [$this->playlist]],
            '/playlists/90/items' => ['Metadata' => $this->items],
            '/library/metadata/42/nearest' => ['Metadata' => [$tracks['42'], $tracks['50']]],
            '/library/metadata/43/nearest' => ['Metadata' => [$tracks['51']]],
            '/library/sections/1/genre' => ['Directory' => [['key' => '10', 'title' => 'Rock']]],
            '/library/sections/1/all' => ['Metadata' => [$tracks['42'], $tracks['50'], $tracks['60']]],
            default => preg_match('#^/library/metadata/(\d+)$#', $path, $match)
                ? ['Metadata' => [$tracks[$match[1]]]] : throw new \RuntimeException('Unexpected mocked Plex request.'),
        };

        return Http::response(['MediaContainer' => $container]);
        });

        $this->getJson('/playlists/90/suggestions?revision='.$this->revision())->assertOk()->assertExactJson([
        ['id' => '50', 'title' => 'Sonic one', 'artist' => 'Unknown artist', 'album' => 'Unknown album'],
        ['id' => '51', 'title' => 'Sonic two', 'artist' => 'Unknown artist', 'album' => 'Unknown album'],
        ['id' => '60', 'title' => 'Genre', 'artist' => 'Unknown artist', 'album' => 'Unknown album'],
        ]);
        Http::assertSent(fn (Request $request) => parse_url($request->url(), PHP_URL_PATH) === '/library/sections/1/all'
        && $request['track.genre'] === '10');
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_playlist_suggestions_reuse_cached_seed_metadata(): void
    {
        $revision = hash('sha256', '101');
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $container = match ($path) {
                '/playlists/90' => ['Metadata' => [$this->playlist]],
                '/playlists/90/items' => ['Metadata' => [['playlistItemID' => 101, 'ratingKey' => '42']]],
                '/library/metadata/42' => ['Metadata' => [[
                    'ratingKey' => '42', 'type' => 'track', 'librarySectionID' => 1,
                ]]],
                '/library/metadata/42/nearest' => ['Metadata' => []],
                default => throw new \RuntimeException('Unexpected mocked Plex request.'),
            };

            return Http::response(['MediaContainer' => $container]);
        });

        $this->getJson('/playlists/90/suggestions?revision='.$revision)->assertOk()->assertExactJson([]);

        $seedMetadataRequests = Http::recorded()
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $request) => parse_url($request->url(), PHP_URL_PATH) === '/library/metadata/42');
        $this->assertCount(1, $seedMetadataRequests);
    }

    public function test_playlist_suggestions_sample_at_most_twenty_distinct_tracks(): void
    {
        $this->items = array_map(fn ($id) => ['playlistItemID' => $id, 'ratingKey' => (string) $id], range(1, 21));
        Http::fake(function (Request $request) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $container = match (true) {
            $path === '/playlists/90' => ['Metadata' => [$this->playlist]],
            $path === '/playlists/90/items' => ['Metadata' => $this->items],
            (bool) preg_match('#^/library/metadata/\d+/nearest$#', $path) => ['Metadata' => []],
            (bool) preg_match('#^/library/metadata/\d+$#', $path) => ['Metadata' => [['type' => 'track', 'librarySectionID' => 1]]],
            default => throw new \RuntimeException('Unexpected mocked Plex request.'),
        };

        return Http::response(['MediaContainer' => $container]);
        });

        $revision = hash('sha256', implode(',', range(1, 21)));
        $this->getJson('/playlists/90/suggestions?revision='.$revision)->assertOk()->assertExactJson([]);
        Http::assertSentCount(42);
        $nearestPaths = Http::recorded()
            ->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_PATH))
            ->filter(fn (string $path) => preg_match('#^/library/metadata/\d+/nearest$#', $path) === 1)
            ->values();
        $this->assertCount(20, $nearestPaths);
        $this->assertCount(20, array_unique($nearestPaths->all()));
    }

    public function test_genre_matches_are_included_even_with_twenty_sonic_seeds(): void
    {
        $this->items = array_map(fn ($id) => ['playlistItemID' => $id, 'ratingKey' => (string) $id], range(1, 20));
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/playlists/90') {
                $container = ['Metadata' => [$this->playlist]];
            } elseif ($path === '/playlists/90/items') {
                $container = ['Metadata' => $this->items];
            } elseif ($path === '/library/sections/1/genre') {
                $container = ['Directory' => [['key' => '10', 'title' => 'Rock']]];
            } elseif ($path === '/library/sections/1/all') {
                $container = ['Metadata' => [['ratingKey' => '999']]];
            } elseif (preg_match('#^/library/metadata/(\d+)/nearest$#', $path, $match)) {
                $container = ['Metadata' => [['ratingKey' => (string) ((int) $match[1] + 100), 'type' => 'track', 'librarySectionID' => 1]]];
            } elseif (preg_match('#^/library/metadata/(\d+)$#', $path, $match)) {
                $container = ['Metadata' => [[
                    'ratingKey' => $match[1], 'type' => 'track', 'librarySectionID' => 1,
                    'Genre' => [['tag' => 'Rock']], 'title' => 'Track '.$match[1],
                ]]];
            } else {
                throw new \RuntimeException('Unexpected mocked Plex request.');
            }

            return Http::response(['MediaContainer' => $container]);
        });

        $revision = hash('sha256', implode(',', range(1, 20)));
        $this->getJson('/playlists/90/suggestions?revision='.$revision)->assertOk()
            ->assertJsonCount(20)->assertJsonFragment(['id' => '999']);
    }

    public function test_suggestions_and_adding_reject_smart_playlists_and_stale_revisions(): void
    {
        $this->fakePlex();
        $this->getJson('/playlists/90/suggestions?revision='.str_repeat('0', 64))->assertStatus(409);
        $this->postJson('/playlists/90/tracks', $this->identity() + ['revision' => str_repeat('0', 64), 'track' => '50'])->assertStatus(409);
        $this->postJson('/playlists/90/tracks', $this->identity() + ['revision' => $this->revision(), 'track' => '42'])->assertStatus(409);

        $this->playlist['smart'] = true;
        $this->getJson('/playlists/90/suggestions?revision='.$this->revision())->assertStatus(409);
        $this->postJson('/playlists/90/tracks', $this->identity() + ['revision' => $this->revision(), 'track' => '50'])->assertStatus(409);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_malformed_sonic_suggestion_response_is_reported(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $container = match (true) {
                $path === '/playlists/90' => ['Metadata' => [$this->playlist]],
                $path === '/playlists/90/items' => ['Metadata' => $this->items],
                (bool) preg_match('#^/library/metadata/\d+$#', $path) => ['Metadata' => [['type' => 'track', 'librarySectionID' => 1]]],
                (bool) preg_match('#^/library/metadata/\d+/nearest$#', $path) => ['Metadata' => ['invalid']],
                default => throw new \RuntimeException('Unexpected mocked Plex request.'),
            };

            return Http::response(['MediaContainer' => $container]);
        });

        $this->getJson('/playlists/90/suggestions?revision='.$this->revision())->assertStatus(502)
            ->assertJsonPath('message', 'Could not load playlist suggestions from Plex. Check your connection and try again.');
    }

    public function test_adding_a_suggestion_uses_a_verified_plex_track_uri(): void
    {
        Http::fake(function (Request $request) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($request->method() === 'PUT') {
            return Http::response('', 204);
        }

        $container = match ($path) {
            '/playlists/90' => ['Metadata' => [$this->playlist]],
            '/playlists/90/items' => ['Metadata' => $this->items],
            '/library/metadata/50' => ['Metadata' => [['ratingKey' => '50', 'type' => 'track', 'librarySectionID' => 1]]],
            '/library/sections' => ['Directory' => [['key' => '1', 'type' => 'artist']]],
            '/' => ['machineIdentifier' => 'server-123'],
            default => throw new \RuntimeException('Unexpected mocked Plex request.'),
        };

        return Http::response(['MediaContainer' => $container]);
        });

        $this->postJson('/playlists/90/tracks', $this->identity() + ['revision' => $this->revision(), 'track' => '50'])
        ->assertOk()->assertJsonPath('message', 'Track added to the playlist in Plex.');
        Http::assertSent(function (Request $request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

        return $request->method() === 'PUT' && parse_url($request->url(), PHP_URL_PATH) === '/playlists/90/items'
            && ($query['uri'] ?? null) === 'server://server-123/com.plexapp.plugins.library/library/metadata/50';
        });
    }
}
