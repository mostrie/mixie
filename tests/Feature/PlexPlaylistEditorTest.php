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
}
