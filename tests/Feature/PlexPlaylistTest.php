<?php

namespace Tests\Feature;

use App\Services\AutomaticPlaylistHistory;
use App\Services\Plex;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PlexPlaylistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.plex.url' => 'http://plex.test:32400', 'services.plex.token' => 'test-token']);
        config(['services.mixie.password' => 'a-strong-test-password']);
        $this->withSession(['mixie_login' => hash('sha256', 'a-strong-test-password')]);
        Http::preventStrayRequests();
    }

    private function fakePlex(array $extra = []): void
    {
        Http::fake($extra + [
            '*/library/sections' => Http::response(['MediaContainer' => ['Directory' => [
                ['key' => '1', 'title' => 'Music', 'type' => 'artist'],
                ['key' => '2', 'title' => 'Movies', 'type' => 'movie'],
            ]]]),
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => [
                ['key' => '10', 'title' => 'Rock'], ['key' => '11', 'title' => 'Jazz'],
            ]]]),
            '*/library/sections/1/mood*' => Http::response(['MediaContainer' => ['Directory' => [
                ['key' => '20', 'title' => 'Happy'], ['key' => '21', 'title' => 'Calm'],
            ]]]),
            '*/library/metadata/42/nearest*' => Http::response(['MediaContainer' => ['Metadata' => [
                ['ratingKey' => '43', 'type' => 'track', 'librarySectionID' => 1],
            ]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [
                ['type' => 'track', 'librarySectionID' => 1],
            ]]]),
            'http://plex.test:32400/' => Http::response(['MediaContainer' => ['machineIdentifier' => 'server-123']]),
            '*/playlists?*' => fn (Request $request) => $request->method() === 'POST'
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '91']]]], 201)
                : Http::response(['MediaContainer' => ['Metadata' => []]]),
        ]);
    }

    private function postPlaylist(array $data): TestResponse
    {
        return $this->post('/playlists', $data + ['seeds' => ['42']]);
    }

    public function test_lists_audio_playlists_and_music_libraries_without_loading_tracks(): void
    {
        $this->fakePlex([
            '*/playlists?*' => Http::response(['MediaContainer' => ['Metadata' => [
                ['title' => 'My Mix', 'playlistType' => 'audio', 'smart' => true],
                ['title' => 'Videos', 'playlistType' => 'video'],
            ]]]),
        ]);

        $this->get('/')->assertOk()->assertSee('My Mix')->assertSee('Music')->assertDontSee('Videos')->assertDontSee('Movies');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/all'));
    }

    public function test_loads_filter_choices_and_searches_for_a_seed_only_when_requested(): void
    {
        $this->fakePlex([
            '*/library/sections/1/all*' => Http::response(['MediaContainer' => ['Metadata' => [
                ['ratingKey' => '42', 'title' => 'Song', 'grandparentTitle' => 'Artist'],
            ]]]),
        ]);

        $this->getJson('/filters?library=1')->assertOk()->assertJsonPath('genre.0.title', 'Rock')->assertJsonPath('mood.0.key', '20');
        $this->getJson('/seed-tracks?library=1&search=S')->assertUnprocessable();
        $this->getJson('/seed-tracks?library=1&search=Song')->assertOk()->assertJsonPath('0.id', '42');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/all')
            && $request->hasHeader('X-Plex-Token', 'test-token')
            && $request['title'] === 'Song' && $request['X-Plex-Container-Size'] == 20);
    }

    public function test_suggests_a_small_set_of_nearby_tracks_as_seeds(): void
    {
        $this->fakePlex([
            '*/library/metadata/42/nearest*' => Http::response(['MediaContainer' => ['Metadata' => [
                ['ratingKey' => '42', 'type' => 'track', 'librarySectionID' => 1],
                ['ratingKey' => '43', 'title' => 'Nearby Song', 'grandparentTitle' => 'Artist', 'parentTitle' => 'Album', 'type' => 'track', 'librarySectionID' => 1],
                ['ratingKey' => '44', 'title' => 'Other Library', 'type' => 'track', 'librarySectionID' => 2],
                ['ratingKey' => '45', 'title' => 'Not a track', 'type' => 'album', 'librarySectionID' => 1],
            ]]]),
        ]);

        $this->getJson('/seed-suggestions?library=1&seed=42&sonic_distance=0.35')
            ->assertOk()
            ->assertExactJson([['id' => '43', 'title' => 'Nearby Song', 'artist' => 'Artist', 'album' => 'Album']]);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/library/metadata/42/nearest')
            && $request['limit'] == 8 && (float) $request['maxDistance'] === 0.35);
    }

    public function test_suggestions_reject_a_seed_from_another_library(): void
    {
        $this->fakePlex([
            '*/library/metadata/44' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 2,
            ]]]]),
        ]);

        $this->getJson('/seed-suggestions?library=1&seed=44')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The selected seed track is not in this music library.');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/nearest'));
    }

    public function test_malformed_sonic_suggestions_are_reported_as_an_error(): void
    {
        $this->fakePlex([
            '*/library/metadata/42/nearest*' => Http::response(['MediaContainer' => ['Metadata' => ['invalid track data']]]),
        ]);

        $this->getJson('/seed-suggestions?library=1&seed=42')
            ->assertStatus(502)
            ->assertJsonPath('message', 'Could not load sonic suggestions from Plex. Check your connection and try again.');
    }

    public function test_multiple_seeds_interleave_sonic_and_genre_matches_without_mood(): void
    {
        $this->fakePlex([
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => [['tag' => 'Rock']], 'Mood' => [['tag' => 'Happy']],
            ]]]]),
            '*/library/metadata/44' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => [['tag' => 'Jazz']], 'Mood' => [['tag' => 'Happy'], ['tag' => 'Calm']],
            ]]]]),
            '*/library/metadata/42/nearest*' => Http::response(['MediaContainer' => ['Metadata' => [
                ['ratingKey' => '42', 'type' => 'track', 'librarySectionID' => 1],
                ['ratingKey' => '50', 'type' => 'track', 'librarySectionID' => 1],
                ['ratingKey' => '51', 'type' => 'track', 'librarySectionID' => 1],
            ]]]),
            '*/library/metadata/44/nearest*' => Http::response(['MediaContainer' => ['Metadata' => [
                ['ratingKey' => '50', 'type' => 'track', 'librarySectionID' => 1],
                ['ratingKey' => '52', 'type' => 'track', 'librarySectionID' => 1],
                ['ratingKey' => '53', 'type' => 'track', 'librarySectionID' => 2],
            ]]]),
            '*/library/sections/1/all*' => function (Request $request) {
                if (isset($request['track.genre'])) {
                    $ids = ['42', '60', '50', '61'];
                } else {
                    $ids = ['50', '52'];
                }

                return Http::response(['MediaContainer' => ['Metadata' => array_map(fn ($id) => ['ratingKey' => $id], $ids)]]);
            },
            '*/playlists/91' => Http::response(['MediaContainer' => ['Metadata' => [[
                'ratingKey' => '91', 'guid' => 'new-guid', 'title' => 'Mix', 'playlistType' => 'audio',
            ]]]]),
            '*/playlists/91/items*' => Http::response(['MediaContainer' => ['Metadata' => [[
                'playlistItemID' => '101', 'ratingKey' => '42', 'title' => 'Seed track',
            ]]]]),
        ]);

        $this->postPlaylist(['form_context' => 'create', 'title' => 'Mix', 'library' => '1', 'seeds' => ['42', '44'], 'rating' => '8', 'limit' => '5', 'sonic_distance' => '0.25'])
            ->assertRedirect('/?playlist=91')
            ->assertSessionHas('success', 'Playlist created in Plex. 5 tracks were submitted.');
        $this->get('/?playlist=91')->assertOk()
            ->assertViewHas('selectedPlaylist', fn ($playlist) => $playlist['ratingKey'] === '91' && $playlist['title'] === 'Mix')
            ->assertViewHas('playlistItems', fn ($items) => $items[0]['title'] === 'Seed track');

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/library/metadata/44/nearest') && (float) $request['maxDistance'] === 0.25);
        Http::assertSent(fn (Request $request) => isset($request['track.genre']) && $request['track.genre'] === '10,11' && $request['track.userRating>>'] == 7);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/mood') || isset($request['track.mood']));
        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'POST') {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['smart'] === '0' && $query['uri'] === 'server://server-123/com.plexapp.plugins.library/library/metadata/42,44,50,52,60';
        });
    }

    public function test_automatic_playlist_samples_recent_tracks_and_combines_selected_genres_and_sonic_matches(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 29)->setTime(8, 30));
        $this->fakePlex([
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => [
                ['key' => '10', 'title' => 'Rock'], ['key' => '11', 'title' => 'Jazz'],
                ['key' => '12', 'title' => 'Blues'], ['key' => '13', 'title' => 'Funk'],
            ]]]),
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => [
                    ['ratingKey' => '42', 'lastViewedAt' => 100],
                    ['ratingKey' => '44', 'lastViewedAt' => 90],
                    ['ratingKey' => '46', 'lastViewedAt' => 80],
                    ['ratingKey' => '48'],
                ]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60'], ['ratingKey' => '61']]]]),
            '*/library/metadata/42/nearest*' => Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '50', 'type' => 'track', 'librarySectionID' => 1]]]]),
            '*/library/metadata/44/nearest*' => Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '51', 'type' => 'track', 'librarySectionID' => 1]]]]),
            '*/library/metadata/46/nearest*' => Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '52', 'type' => 'track', 'librarySectionID' => 1]]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [['type' => 'track', 'librarySectionID' => 1, 'Genre' => [['tag' => 'Rock']]]]]]),
            '*/library/metadata/44' => Http::response(['MediaContainer' => ['Metadata' => [['type' => 'track', 'librarySectionID' => 1, 'Genre' => [['tag' => 'Jazz']]]]]]),
            '*/library/metadata/46' => Http::response(['MediaContainer' => ['Metadata' => [['type' => 'track', 'librarySectionID' => 1, 'Genre' => [['tag' => 'Blues'], ['tag' => 'Funk']]]]]]),
            '*/playlists/91' => Http::response(['MediaContainer' => ['Metadata' => [[
                'ratingKey' => '91', 'guid' => 'new-guid', 'title' => 'Automatic Mix', 'playlistType' => 'audio',
            ]]]]),
            '*/playlists/91/items*' => Http::response(['MediaContainer' => ['Metadata' => [[
                'playlistItemID' => '101', 'ratingKey' => '60', 'title' => 'Automatic track',
            ]]]]),
        ]);

        $this->post('/playlists', ['form_context' => 'automatic', 'title' => 'Auto', 'library' => '1', 'limit' => 4, 'max_genres' => 4, 'sonic_distance' => '0.35'])
            ->assertRedirect('/?playlist=91')
            ->assertSessionHas('success', fn ($message) => str_contains($message, '4 tracks were submitted.')
                && str_contains($message, 'Selected genres:') && str_contains($message, 'Rock') && str_contains($message, 'Funk'));
        $this->get('/?playlist=91')->assertOk()
            ->assertViewHas('selectedPlaylist', fn ($playlist) => $playlist['ratingKey'] === '91')
            ->assertViewHas('playlistItems', fn ($items) => $items[0]['title'] === 'Automatic track');
        Http::assertSent(fn (Request $request) => ($request['sort'] ?? null) === 'lastViewedAt:desc'
            && $request['X-Plex-Container-Size'] == 200);
        Http::assertSent(fn (Request $request) => ($request['track.genre'] ?? null) === '10,11,12,13');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/library/metadata/48'));
        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'POST') {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $ids = explode(',', basename($query['uri']));

            return $query['title'] === 'Tuesday Morning [Blues/Funk]'
                && count($ids) === 4 && count(array_unique($ids)) === 4
                && array_intersect($ids, ['42', '44', '46']) === []
                && in_array('60', $ids, true) && count(array_intersect($ids, ['50', '51', '52'])) === 3;
        });
    }

    public function test_automatic_playlist_title_uses_weekday_period_and_genres(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 29)->setTime(8, 30));
        $plex = app(Plex::class);
        $genres = ['Pop', 'Alternative', 'Grunge'];
        $expected = 'Tuesday Morning [Pop/Alternative]';

        $this->assertSame($expected, $plex->automaticPlaylistTitle($genres));
        $this->assertSame($expected, $plex->automaticPlaylistTitle($genres, now()));
    }

    public function test_automatic_playlist_title_remains_within_the_limit_and_keeps_its_closing_bracket(): void
    {
        $createdAt = now()->setDate(2026, 12, 30)->setTime(15, 0);
        $title = app(Plex::class)->automaticPlaylistTitle(array_fill(0, 4, str_repeat('é', 32)), $createdAt);

        $this->assertLessThanOrEqual(150, mb_strlen($title));
        $this->assertStringStartsWith('Wednesday Afternoon [', $title);
        $this->assertStringEndsWith(str_repeat('é', 32).'/'.str_repeat('é', 32).']', $title);
    }

    public function test_automatic_playlist_names_the_two_most_common_selected_genres(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 29)->setTime(8, 30));
        $this->fakePlex([
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => [
                ['key' => '10', 'title' => 'Rock'], ['key' => '11', 'title' => 'Jazz'],
                ['key' => '12', 'title' => 'Blues'], ['key' => '13', 'title' => 'Funk'],
            ]]]),
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => [
                    ['ratingKey' => '42', 'lastViewedAt' => 100],
                    ['ratingKey' => '44', 'lastViewedAt' => 90],
                    ['ratingKey' => '46', 'lastViewedAt' => 80],
                ]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60']]]]),
            '*/library/metadata/*/nearest*' => Http::response(['MediaContainer' => ['Metadata' => []]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => [['tag' => 'Rock'], ['tag' => 'Jazz'], ['tag' => 'Blues'], ['tag' => 'Blues'], ['tag' => 'Blues'], ['tag' => 'Blues']],
            ]]]]),
            '*/library/metadata/44' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1, 'Genre' => [['tag' => 'Rock'], ['tag' => 'Jazz']],
            ]]]]),
            '*/library/metadata/46' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1, 'Genre' => [['tag' => 'Rock'], ['tag' => 'Funk']],
            ]]]]),
        ]);

        $this->post('/playlists', ['form_context' => 'automatic', 'library' => '1', 'limit' => 1, 'max_genres' => 4])
            ->assertRedirect('/?playlist=91')
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Tuesday Morning [Rock/Jazz]'));
        Http::assertSent(fn (Request $request) => ($request['track.genre'] ?? null) === '10,11,12,13');
        $this->assertDatabaseCount('automatic_playlist_genres', 4);
    }

    public function test_automatic_playlist_respects_genre_limits_from_one_to_ten(): void
    {
        $genres = array_map(fn ($number) => 'Genre '.$number, range(1, 10));
        $this->fakePlex([
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => array_map(
                fn ($index, $name) => ['key' => (string) ($index + 10), 'title' => $name], array_keys($genres), $genres
            )]]),
            '*/library/sections/1/all*' => Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => array_map(fn ($name) => ['tag' => $name], $genres),
            ]]]]),
        ]);
        $plex = app(Plex::class);
        $this->assertCount(3, $plex->sampleAutomaticPlaylist('1')['genres']);
        foreach ([1, 2, 7, 10] as $limit) {
            $selection = $plex->sampleAutomaticPlaylist('1', [], $limit);
            $this->assertCount($limit, $selection['genres']);
            $this->assertCount(min(2, $limit), $selection['title_genres']);
        }
    }

    public function test_automatic_playlist_can_create_with_one_available_genre(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 29)->setTime(8, 30));
        $this->fakePlex([
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60']]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1, 'Genre' => [['tag' => 'Rock']],
            ]]]]),
        ]);

        $this->post('/playlists', ['form_context' => 'automatic', 'library' => '1', 'limit' => 1, 'max_genres' => 10])
            ->assertRedirect('/?playlist=91')
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Tuesday Morning [Rock]'));
        Http::assertSent(fn (Request $request) => ($request['track.genre'] ?? null) === '10');
        $this->assertDatabaseCount('automatic_playlist_genres', 1);
    }

    public function test_automatic_playlist_form_applies_a_one_genre_limit(): void
    {
        $genres = ['Rock', 'Jazz', 'Blues', 'Funk'];
        $this->fakePlex([
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => array_map(
                fn ($index, $name) => ['key' => (string) ($index + 10), 'title' => $name], array_keys($genres), $genres
            )]]),
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60']]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => array_map(fn ($name) => ['tag' => $name], $genres),
            ]]]]),
        ]);

        $this->post('/playlists', ['form_context' => 'automatic', 'library' => '1', 'limit' => 1, 'max_genres' => 1])
            ->assertRedirect('/?playlist=91')->assertSessionHas('success');
        $this->assertDatabaseCount('automatic_playlist_genres', 1);
        Http::assertSent(fn (Request $request) => isset($request['track.genre'])
            && count(explode(',', $request['track.genre'])) === 1);
    }

    public function test_automatic_playlist_rejects_invalid_max_genres_before_contacting_plex(): void
    {
        $this->fakePlex();
        foreach ([0, 11, '2.5'] as $limit) {
            $this->post('/playlists', ['form_context' => 'automatic', 'library' => '1', 'limit' => 1, 'max_genres' => $limit])
                ->assertSessionHasErrors('max_genres');
        }
        Http::assertNothingSent();
    }

    public function test_genre_history_avoids_the_last_three_distinct_genres(): void
    {
        $history = app(AutomaticPlaylistHistory::class);
        $history->record('Earlier', ['Rock', 'Jazz', 'Blues']);
        $history->record('Recent', ['jAzZ']);

        $this->assertSame(['jAzZ', 'Blues', 'Rock'], $history->recentGenres());
    }

    public function test_automatic_playlist_prefers_genres_not_used_by_the_last_creation(): void
    {
        app(AutomaticPlaylistHistory::class)->record('Previous', ['Blues', 'Jazz', 'ROCK']);
        $genres = ['Rock', 'Jazz', 'Blues', 'Funk', 'Soul', 'Pop'];
        $this->fakePlex([
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => array_map(
                fn ($index, $name) => ['key' => (string) ($index + 10), 'title' => $name], array_keys($genres), $genres
            )]]),
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60']]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => array_map(fn ($name) => ['tag' => $name], $genres),
            ]]]]),
        ]);

        $this->post('/playlists', ['form_context' => 'automatic', 'library' => '1', 'limit' => 1])
            ->assertRedirect('/?playlist=91')->assertSessionHas('success');
        Http::assertSent(fn (Request $request) => ($request['track.genre'] ?? null) === '13,14,15');
        $this->assertSame(['Soul', 'Pop', 'Funk'], DB::table('automatic_playlist_genres')
            ->orderByDesc('id')->limit(3)->pluck('genre')->all());
        $this->getJson('/automatic-playlist-genres')->assertOk()
            ->assertJsonPath('0.genre', 'Soul')->assertJsonPath('2.genre', 'Funk')
            ->assertJsonPath('3.playlist_title', 'Previous');
    }

    public function test_automatic_playlist_reuses_recent_genres_when_there_are_too_few_alternatives(): void
    {
        app(AutomaticPlaylistHistory::class)->record('Previous', ['Blues', 'Jazz', 'Rock']);
        $genres = ['Rock', 'Jazz', 'Blues', 'Funk'];
        $this->fakePlex([
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => array_map(
                fn ($index, $name) => ['key' => (string) ($index + 10), 'title' => $name], array_keys($genres), $genres
            )]]),
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60']]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => array_map(fn ($name) => ['tag' => $name], $genres),
            ]]]]),
        ]);

        $this->post('/playlists', ['form_context' => 'automatic', 'library' => '1', 'limit' => 1])
            ->assertRedirect('/?playlist=91')->assertSessionHas('success');
        $createdGenres = DB::table('automatic_playlist_genres')->orderByDesc('id')->limit(3)->pluck('genre')->all();
        $this->assertCount(3, $createdGenres);
        $this->assertContains('Funk', $createdGenres);
        $this->assertCount(2, array_intersect($createdGenres, ['Rock', 'Jazz', 'Blues']));
    }

    public function test_automatic_playlist_does_not_create_when_genre_history_cannot_be_loaded(): void
    {
        $history = Mockery::mock(AutomaticPlaylistHistory::class);
        $history->shouldReceive('recentGenres')->once()->andThrow(new QueryException('sqlite', 'select', [], new RuntimeException('History unavailable')));
        $this->app->instance(AutomaticPlaylistHistory::class, $history);
        $this->fakePlex();

        $this->from('/')->post('/playlists', ['form_context' => 'automatic', 'library' => '1', 'limit' => 1])
            ->assertRedirect('/')->assertSessionHasErrors(['plex' => 'Could not load automatic playlist genre history. Check the application logs before retrying.']);
        Http::assertNothingSent();
    }

    public function test_automatic_playlist_reports_a_history_save_failure_without_retrying_creation(): void
    {
        $history = Mockery::mock(AutomaticPlaylistHistory::class);
        $history->shouldReceive('recentGenres')->once()->andReturn([]);
        $history->shouldReceive('record')->once()->andThrow(new QueryException('sqlite', 'insert', [], new RuntimeException('History unavailable')));
        $this->app->instance(AutomaticPlaylistHistory::class, $history);
        $this->fakePlex([
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => [
                ['key' => '10', 'title' => 'Rock'], ['key' => '11', 'title' => 'Jazz'], ['key' => '12', 'title' => 'Blues'],
            ]]]),
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60']]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => [['tag' => 'Rock'], ['tag' => 'Jazz'], ['tag' => 'Blues']],
            ]]]]),
        ]);

        $this->post('/playlists', ['form_context' => 'automatic', 'library' => '1', 'limit' => 1])
            ->assertRedirect('/?playlist=91')
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Genre history could not be saved'));
        $writes = Http::recorded()->filter(fn ($pair) => $pair[0]->method() === 'POST');
        $this->assertCount(1, $writes);
    }

    public function test_scheduled_creation_confirms_plex_identity_before_tracking(): void
    {
        $this->fakePlex([
            '*/playlists/91' => Http::response(['MediaContainer' => ['Metadata' => [[
                'ratingKey' => '91', 'guid' => 'new-guid', 'title' => 'Scheduled', 'playlistType' => 'audio',
            ]]]]),
            '*/playlists?*' => fn (Request $request) => $request->method() === 'POST'
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '91']]]], 201)
                : Http::response(['MediaContainer' => ['Metadata' => []]]),
        ]);
        $tracked = null;
        app(Plex::class)->createPlaylist('Scheduled', '1', ['42'], null, 1, created: function ($playlist) use (&$tracked) {
            $tracked = $playlist;
        });
        $this->assertSame('new-guid', $tracked['guid']);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_ends_with($request->url(), '/playlists/91'));
    }

    public function test_scheduled_creation_does_not_track_a_changed_plex_identity(): void
    {
        $this->fakePlex([
            '*/playlists/91' => Http::response(['MediaContainer' => ['Metadata' => [[
                'ratingKey' => '91', 'guid' => 'new-guid', 'title' => 'Different', 'playlistType' => 'audio',
            ]]]]),
            '*/playlists?*' => fn (Request $request) => $request->method() === 'POST'
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '91']]]], 201)
                : Http::response(['MediaContainer' => ['Metadata' => []]]),
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The new playlist could not be verified.');
        app(Plex::class)->createPlaylist('Scheduled', '1', ['42'], null, 1, created: function () {
            $this->fail('An unverified playlist must not be tracked.');
        });
    }

    public function test_automatic_playlist_limits_selected_genres_and_supports_one_track(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 29)->setTime(8, 30));
        $genres = ['Rock', 'Jazz', 'Blues', 'Funk', 'Soul'];
        $this->fakePlex([
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => array_map(
                fn ($index, $name) => ['key' => (string) ($index + 10), 'title' => $name], array_keys($genres), $genres
            )]]),
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60']]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => array_map(fn ($name) => ['tag' => $name], $genres),
            ]]]]),
        ]);
        $this->post('/playlists', ['form_context' => 'automatic', 'title' => 'Auto', 'library' => '1', 'limit' => 1, 'max_genres' => 4])
            ->assertSessionHas('success', fn ($message) => str_contains($message, '1 track was submitted.'));
        Http::assertSent(fn (Request $request) => isset($request['track.genre'])
            && count(explode(',', $request['track.genre'])) === 4);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains(urldecode($request->url()), '/library/metadata/60'));
        $genreRequest = Http::recorded()->first(fn ($pair) => isset($pair[0]['track.genre']))[0];
        $selected = array_map(fn ($key) => $genres[(int) $key - 10], explode(',', $genreRequest['track.genre']));
        sort($selected, SORT_STRING | SORT_FLAG_CASE);
        $title = 'Tuesday Morning ['.implode('/', array_slice($selected, 0, 2)).']';
        Http::assertSent(function (Request $request) use ($title) {
            if ($request->method() !== 'POST') {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['title'] === $title;
        });
    }

    public function test_automatic_playlist_samples_no_more_than_twenty_recent_tracks(): void
    {
        $this->fakePlex([
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => [
                ['key' => '10', 'title' => 'Rock'], ['key' => '11', 'title' => 'Jazz'], ['key' => '12', 'title' => 'Blues'],
            ]]]),
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => array_map(
                    fn ($id) => ['ratingKey' => (string) $id, 'lastViewedAt' => 100], range(100, 129)
                )]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60']]]]),
            '*/library/metadata/*/nearest*' => Http::response(['MediaContainer' => ['Metadata' => []]]),
            '*/library/metadata/*' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => [['tag' => 'Rock'], ['tag' => 'Jazz'], ['tag' => 'Blues']],
            ]]]]),
        ]);
        $this->post('/playlists', ['form_context' => 'automatic', 'title' => 'Auto', 'library' => '1', 'limit' => 1])
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Rock')
                && str_contains($message, 'Jazz') && str_contains($message, 'Blues'));
        $metadataRequests = Http::recorded()->filter(fn ($pair) => preg_match('~/library/metadata/[0-9]+$~', $pair[0]->url()));
        $this->assertCount(20, $metadataRequests);
        Http::assertSent(fn (Request $request) => ($request['track.genre'] ?? null) === '10,11,12');
    }

    public function test_automatic_playlist_fails_without_any_recent_genres(): void
    {
        $this->fakePlex([
            '*/library/sections/1/all*' => Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [['type' => 'track', 'librarySectionID' => 1]]]]),
        ]);
        $this->post('/playlists', ['form_context' => 'automatic', 'title' => 'Auto', 'library' => '1', 'limit' => 1])
            ->assertSessionHasErrors('plex')->assertSessionMissing('success');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

    }

    public function test_automatic_playlist_reports_malformed_history(): void
    {
        $this->fakePlex(['*/library/sections/1/all*' => Http::response(['MediaContainer' => ['Metadata' => 'invalid']])]);
        $this->post('/playlists', ['form_context' => 'automatic', 'title' => 'Auto', 'library' => '1', 'limit' => 1])
            ->assertSessionHasErrors('plex')->assertSessionMissing('success');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_automatic_playlist_confirmation_preserves_the_sample_and_generated_name(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 26)->setTime(15, 0));
        $title = app(Plex::class)->automaticPlaylistTitle(['Blues', 'Jazz', 'Rock']);
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => $title, 'playlistType' => 'audio'];
        $this->fakePlex([
            '*/playlists?*' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '91']]]], 201),
            '*/playlists/90' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])
                : Http::response('', 204),
            '*/playlists/91' => Http::response(['MediaContainer' => ['Metadata' => [[
                'ratingKey' => '91', 'guid' => 'new-guid', 'title' => $title, 'playlistType' => 'audio',
            ]]]]),
            '*/playlists/91/items*' => Http::response(['MediaContainer' => ['Metadata' => []]]),
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => [
                ['key' => '10', 'title' => 'Rock'], ['key' => '11', 'title' => 'Jazz'], ['key' => '12', 'title' => 'Blues'],
            ]]]),
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60']]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => [['tag' => 'Rock'], ['tag' => 'Jazz'], ['tag' => 'Blues']],
            ]]]]),
        ]);
        $data = ['form_context' => 'automatic', 'library' => '1', 'limit' => 1, 'max_genres' => 4];
        $this->post('/playlists', $data)
            ->assertSessionHasErrors('title')->assertSessionHas('overwrite_candidate')
            ->assertSessionHasInput('title', $playlist['title']);
        $this->assertDatabaseCount('automatic_playlist_genres', 0);
        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'DELETE']));
        $key = session('overwrite_candidate.automatic_key');
        $this->get('/')->assertOk();
        $this->post('/playlists', $data + [
            'title' => $playlist['title'], 'automatic_key' => $key, 'overwrite_id' => '90', 'overwrite_guid' => 'old-guid',
        ])->assertRedirect('/?playlist=91')->assertSessionHas('success', fn ($message) => str_contains($message, 'Playlist replaced in Plex.')
            && str_contains($message, $playlist['title']));
        $this->assertDatabaseCount('automatic_playlist_genres', 3);
        $this->get('/?playlist=91')->assertOk()
            ->assertViewHas('selectedPlaylist', fn ($selected) => $selected['ratingKey'] === '91');
        $this->assertNull(old('form_context'));
        $historyRequests = Http::recorded()->filter(fn ($pair) => isset($pair[0]['sort']));
        $this->assertCount(1, $historyRequests);
        $writes = Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn (Request $request) => in_array($request->method(), ['POST', 'DELETE']))->values();
        $this->assertCount(2, $writes);
        $this->assertSame('POST', $writes[0]->method());
        $this->assertSame('DELETE', $writes[1]->method());
    }

    public function test_automatic_playlist_rejects_an_expired_confirmation(): void
    {
        $this->fakePlex();
        $this->post('/playlists', [
            'form_context' => 'automatic', 'title' => 'Mix', 'library' => '1', 'limit' => 1,
            'automatic_key' => str_repeat('a', 32), 'overwrite_id' => '90', 'overwrite_guid' => 'old-guid',
        ])->assertSessionHasErrors('plex')->assertSessionMissing('success');
        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'DELETE']));
    }

    public function test_automatic_playlist_confirmation_rejects_a_changed_genre_limit(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 26)->setTime(15, 0));
        $title = app(Plex::class)->automaticPlaylistTitle(['Blues', 'Jazz']);
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => $title, 'playlistType' => 'audio'];
        $this->fakePlex([
            '*/playlists?*' => Http::response(['MediaContainer' => ['Metadata' => [$playlist]]]),
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => [
                ['key' => '10', 'title' => 'Rock'], ['key' => '11', 'title' => 'Jazz'], ['key' => '12', 'title' => 'Blues'],
            ]]]),
            '*/library/sections/1/all*' => Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => [['tag' => 'Rock'], ['tag' => 'Jazz'], ['tag' => 'Blues']],
            ]]]]),
        ]);
        $data = ['form_context' => 'automatic', 'library' => '1', 'limit' => 1, 'max_genres' => 3];
        $this->post('/playlists', $data)->assertSessionHasErrors('title');
        $key = session('overwrite_candidate.automatic_key');
        $this->get('/')->assertOk();
        $this->post('/playlists', array_replace($data, [
            'max_genres' => 2, 'title' => $title, 'automatic_key' => $key, 'overwrite_id' => '90', 'overwrite_guid' => 'old-guid',
        ]))->assertSessionHasErrors(['plex' => 'The automatic playlist selection expired, or the library or maximum genres changed. Submit again to select new genres.']);
        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'DELETE']));
        $this->assertDatabaseCount('automatic_playlist_genres', 0);
    }

    public function test_automatic_playlist_can_use_an_edited_name_after_a_duplicate(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 26)->setTime(15, 0));
        $title = app(Plex::class)->automaticPlaylistTitle(['Blues', 'Jazz', 'Rock']);
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => $title, 'playlistType' => 'audio'];
        $this->fakePlex([
            '*/playlists?*' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '91']]]], 201),
            '*/library/sections/1/genre*' => Http::response(['MediaContainer' => ['Directory' => [
                ['key' => '10', 'title' => 'Rock'], ['key' => '11', 'title' => 'Jazz'], ['key' => '12', 'title' => 'Blues'],
            ]]]),
            '*/library/sections/1/all*' => fn (Request $request) => isset($request['sort'])
                ? Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '42', 'lastViewedAt' => 100]]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '60']]]]),
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1,
                'Genre' => [['tag' => 'Rock'], ['tag' => 'Jazz'], ['tag' => 'Blues']],
            ]]]]),
        ]);
        $data = ['form_context' => 'automatic', 'library' => '1', 'limit' => 1];
        $this->post('/playlists', $data)->assertSessionHasErrors('title');
        $key = session('overwrite_candidate.automatic_key');
        $this->get('/')->assertOk();
        $this->post('/playlists', $data + ['title' => 'My genre mix', 'automatic_key' => $key])
            ->assertRedirect('/?playlist=91')
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'My genre mix'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'POST') {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['title'] === 'My genre mix';
        });
    }

    public function test_metadata_matches_work_without_sonic_results_and_search_later_pages(): void
    {
        $this->fakePlex([
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1, 'Genre' => [['tag' => 'Rock']],
            ]]]]),
            '*/library/metadata/42/nearest*' => Http::response(['MediaContainer' => ['Metadata' => []]]),
            '*/library/sections/1/all*' => function (Request $request) {
                $items = $request['X-Plex-Container-Start'] == 0
                    ? array_fill(0, 200, ['ratingKey' => '42'])
                    : [['ratingKey' => '99']];

                return Http::response(['MediaContainer' => ['Metadata' => $items]]);
            },
        ]);

        $this->postPlaylist(['title' => 'Mix', 'library' => '1', 'limit' => 2])->assertSessionHas('success');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/library/sections/1/all')
            && $request['X-Plex-Container-Start'] == 200);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_contains(urldecode($request->url()), '/library/metadata/42,99'));
    }

    public function test_mood_alone_does_not_produce_playlist_matches(): void
    {
        $this->fakePlex([
            '*/library/metadata/42' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1, 'Mood' => [['tag' => 'Happy']],
            ]]]]),
            '*/library/metadata/42/nearest*' => Http::response(['MediaContainer' => ['Metadata' => []]]),
        ]);

        $this->postPlaylist(['title' => 'Mix', 'library' => '1', 'limit' => 50])
            ->assertSessionHas('success', 'Playlist created in Plex. 1 track was submitted. Fewer tracks were available than requested; try more seeds, a broader sonic distance, or a lower rating.');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/mood')
            || str_contains($request->url(), '/genre'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_contains(urldecode($request->url()), '/library/metadata/42'));
    }

    public function test_invalid_seeds_do_not_create_playlists(): void
    {
        $this->fakePlex([
            '*/library/metadata/42/nearest*' => Http::response(['MediaContainer' => ['Metadata' => []]]),
            '*/library/metadata/44' => Http::response(['MediaContainer' => ['Metadata' => [['type' => 'track', 'librarySectionID' => 2]]]]),
        ]);

        $data = ['title' => 'Mix', 'library' => '1', 'limit' => 50];
        $this->postPlaylist($data + ['seeds' => []])->assertSessionHasErrors('seeds');
        $this->postPlaylist($data + ['seeds' => ['42', '42']])->assertSessionHasErrors('seeds.0');
        $this->postPlaylist($data + ['seeds' => array_map('strval', range(1, 21))])->assertSessionHasErrors('seeds');
        $this->postPlaylist($data + ['seeds' => ['../42']])->assertSessionHasErrors('seeds.0');
        $this->postPlaylist($data + ['seeds' => ['42', '44']])->assertSessionHasErrors('plex');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/nearest'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_maximum_must_accommodate_all_seeds(): void
    {
        $this->fakePlex();

        $this->from('/')->postPlaylist(['title' => 'Mix', 'library' => '1', 'seeds' => ['42', '44'], 'limit' => 1])
            ->assertRedirect('/')
            ->assertSessionHasErrors(['limit' => 'Maximum tracks must be at least the number of selected seeds.'])
            ->assertSessionHasInput('seeds', ['42', '44']);
        Http::assertNothingSent();
    }

    public function test_seeds_fill_the_maximum_even_below_the_minimum_rating(): void
    {
        $this->fakePlex([
            '*/library/metadata/44' => Http::response(['MediaContainer' => ['Metadata' => [[
                'type' => 'track', 'librarySectionID' => 1, 'userRating' => 1,
            ]]]]),
        ]);

        $this->postPlaylist(['title' => 'Mix', 'library' => '1', 'seeds' => ['42', '44'], 'rating' => 10, 'limit' => 2])
            ->assertSessionHas('success', 'Playlist created in Plex. 2 tracks were submitted.');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains(urldecode($request->url()), '/library/metadata/42,44'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/nearest')
            || str_contains($request->url(), '/library/sections/1/all'));
    }

    public function test_rating_filter_checks_later_pages_for_sonic_matches(): void
    {
        $this->fakePlex([
            '*/library/sections/1/all*' => function (Request $request) {
                $items = $request['X-Plex-Container-Start'] == 0
                    ? array_map(fn ($id) => ['ratingKey' => (string) $id], range(100, 299))
                    : [['ratingKey' => '43']];

                return Http::response(['MediaContainer' => ['Metadata' => $items]]);
            },
        ]);

        $this->postPlaylist(['title' => 'Mix', 'library' => '1', 'rating' => 8, 'limit' => 2])
            ->assertSessionHas('success', 'Playlist created in Plex. 2 tracks were submitted.');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/library/sections/1/all')
            && $request['X-Plex-Container-Start'] == 200 && $request['track.userRating>>'] == 7);
    }

    public function test_form_restores_selected_seeds_after_an_error(): void
    {
        $this->fakePlex();
        $this->withSession(['_old_input' => ['seeds' => ['42', '44'], 'seed_labels' => ['First', 'Second']]])
            ->get('/')->assertOk()->assertSee('First')->assertSee('Second')
            ->assertDontSee('Genres (optional)');
    }

    public function test_existing_playlist_requires_confirmation(): void
    {
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => 'My Mix', 'playlistType' => 'audio'];
        $this->fakePlex(['*/playlists?*' => Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])]);

        $this->from('/')->postPlaylist(['title' => 'my mix', 'library' => '1', 'limit' => '50'])
            ->assertRedirect('/')->assertSessionHasErrors('title')->assertSessionHas('overwrite_candidate', [
                'ratingKey' => '90', 'guid' => 'old-guid', 'title' => 'My Mix',
            ]);
        $this->get('/')->assertOk()->assertSee('overwriteCandidate')->assertSee('My Mix');
        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'DELETE']));
    }

    public function test_confirmed_overwrite_creates_before_deleting_original(): void
    {
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => 'My Mix', 'playlistType' => 'audio'];
        $this->fakePlex([
            '*/playlists?*' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '91']]]], 201),
            '*/playlists/90' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])
                : Http::response('', 204),
        ]);

        $this->postPlaylist(['title' => 'My Mix', 'library' => '1', 'limit' => '50', 'overwrite_id' => '90', 'overwrite_guid' => 'old-guid'])
            ->assertRedirect('/?playlist=91')
            ->assertSessionHas('success', 'Playlist replaced in Plex. 2 tracks were submitted. Fewer tracks were available than requested; try more seeds, a broader sonic distance, or a lower rating.');

        $writes = Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn (Request $request) => in_array($request->method(), ['POST', 'DELETE']))->values();
        $this->assertCount(2, $writes);
        $this->assertSame('POST', $writes[0]->method());
        $this->assertSame('DELETE', $writes[1]->method());
        $this->assertStringEndsWith('/playlists/90', $writes[1]->url());
    }

    public function test_a_new_duplicate_before_creation_is_not_overwritten(): void
    {
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => 'My Mix', 'playlistType' => 'audio'];
        $lookups = 0;
        $this->fakePlex([
            '*/playlists?*' => function (Request $request) use (&$lookups, $playlist) {
                if ($request->method() !== 'GET') {
                    return Http::response(['MediaContainer' => []], 201);
                }

                return Http::response(['MediaContainer' => ['Metadata' => ++$lookups === 1 ? [] : [$playlist]]]);
            },
        ]);

        $this->postPlaylist(['title' => 'My Mix', 'library' => '1', 'limit' => '50'])
            ->assertSessionHasErrors('plex')->assertSessionMissing('success');
        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'DELETE']));
    }

    public function test_overwrite_refuses_ambiguous_or_changed_playlist(): void
    {
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => 'My Mix', 'playlistType' => 'audio'];
        $this->fakePlex(['*/playlists?*' => Http::response(['MediaContainer' => ['Metadata' => [
            $playlist, ['ratingKey' => '91', 'guid' => 'other-guid', 'title' => 'MY MIX', 'playlistType' => 'audio'],
        ]]])]);

        $this->postPlaylist(['title' => 'My Mix', 'library' => '1', 'limit' => '50', 'overwrite_id' => '90', 'overwrite_guid' => 'old-guid'])
            ->assertSessionHasErrors(['plex' => 'Multiple audio playlists have this name. Resolve the duplicates in Plex before continuing.']);
        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'DELETE']));
    }

    public function test_overwrite_requires_confirmation_for_the_current_playlist_identity(): void
    {
        $playlist = ['ratingKey' => '90', 'guid' => 'new-guid', 'title' => 'My Mix', 'playlistType' => 'audio'];
        $this->fakePlex(['*/playlists?*' => Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])]);

        $this->postPlaylist(['title' => 'My Mix', 'library' => '1', 'limit' => '50', 'overwrite_id' => '90', 'overwrite_guid' => 'old-guid'])
            ->assertSessionHasErrors('title')->assertSessionHas('overwrite_candidate', [
                'ratingKey' => '90', 'guid' => 'new-guid', 'title' => 'My Mix',
            ]);
        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'DELETE']));
    }

    public function test_failed_creation_never_deletes_the_original_playlist(): void
    {
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => 'My Mix', 'playlistType' => 'audio'];
        $this->fakePlex([
            '*/playlists?*' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])
                : Http::response('Plex error', 500),
        ]);

        $this->postPlaylist(['title' => 'My Mix', 'library' => '1', 'limit' => '50', 'overwrite_id' => '90', 'overwrite_guid' => 'old-guid'])
            ->assertSessionHasErrors('plex')->assertSessionMissing('success');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
    }

    public function test_unconfirmed_new_playlist_identity_does_not_remove_original(): void
    {
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => 'My Mix', 'playlistType' => 'audio'];
        $this->fakePlex([
            '*/playlists?*' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])
                : Http::response(['MediaContainer' => []], 201),
        ]);

        $this->postPlaylist(['title' => 'My Mix', 'library' => '1', 'limit' => '50', 'overwrite_id' => '90', 'overwrite_guid' => 'old-guid'])
            ->assertSessionHasErrors('plex')->assertSessionMissing('success');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
    }

    public function test_missing_created_playlist_identifier_reports_uncertain_creation_without_retrying(): void
    {
        $this->fakePlex([
            '*/playlists?*' => fn (Request $request) => $request->method() === 'POST'
                ? Http::response(['MediaContainer' => []], 201)
                : Http::response(['MediaContainer' => ['Metadata' => []]]),
        ]);

        $this->from('/')->postPlaylist(['title' => 'Mix', 'library' => '1', 'limit' => 2])
            ->assertRedirect('/')
            ->assertSessionHasErrors(['plex' => 'Could not confirm playlist creation. Check Plex before retrying, as it may have created the playlist.'])
            ->assertSessionMissing('success');
        $writes = Http::recorded()->filter(fn ($pair) => $pair[0]->method() === 'POST');
        $this->assertCount(1, $writes);
    }

    public function test_changed_original_identity_is_not_deleted(): void
    {
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => 'My Mix', 'playlistType' => 'audio'];
        $this->fakePlex([
            '*/playlists?*' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '91']]]], 201),
            '*/playlists/90' => Http::response(['MediaContainer' => ['Metadata' => [[
                'ratingKey' => '90', 'guid' => 'different-guid', 'title' => 'My Mix',
            ]]]]),
        ]);

        $this->postPlaylist(['title' => 'My Mix', 'library' => '1', 'limit' => '50', 'overwrite_id' => '90', 'overwrite_guid' => 'old-guid'])
            ->assertSessionHasErrors(['plex' => 'The new playlist was created, but removal of the original could not be confirmed. Check Plex before retrying.']);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
    }

    public function test_overwrite_warns_when_original_cannot_be_removed(): void
    {
        $playlist = ['ratingKey' => '90', 'guid' => 'old-guid', 'title' => 'My Mix', 'playlistType' => 'audio'];
        $this->fakePlex([
            '*/playlists?*' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])
                : Http::response(['MediaContainer' => ['Metadata' => [['ratingKey' => '91']]]], 201),
            '*/playlists/90' => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['MediaContainer' => ['Metadata' => [$playlist]]])
                : Http::response('Plex error', 500),
        ]);

        $this->postPlaylist(['title' => 'My Mix', 'library' => '1', 'limit' => '50', 'overwrite_id' => '90', 'overwrite_guid' => 'old-guid'])
            ->assertSessionHasErrors(['plex' => 'The new playlist was created, but removal of the original could not be confirmed. Check Plex before retrying.'])
            ->assertSessionMissing('success');
    }

    public function test_invalid_utf8_in_filter_choices_is_replaced(): void
    {
        $this->fakePlex([
            '*/library/sections/1/genre*' => Http::response('{"MediaContainer":{"Directory":[{"key":"10","title":"Bad '.chr(0xFF).' genre"}]}}'),
        ]);

        $this->getJson('/filters?library=1')->assertOk()->assertJsonPath('genre.0.title', "Bad \u{fffd} genre");
    }

    public function test_plex_failure_is_reported_without_claiming_success(): void
    {
        Http::fake(['*' => Http::response('Unauthorized', 401)]);

        $this->from('/')->postPlaylist(['title' => 'Mix', 'library' => '1', 'limit' => 50])
            ->assertRedirect('/')->assertSessionHasErrors(['plex' => 'Could not confirm playlist creation. Check Plex before retrying, as it may have created the playlist.'])->assertSessionMissing('success');
        $this->getJson('/filters?library=1')->assertStatus(502);
    }

    public function test_plex_requests_allow_slow_responses(): void
    {
        Http::fake(function (Request $request, array $options) {
            $this->assertSame(10, $options['connect_timeout']);
            $this->assertSame(60, $options['timeout']);

            return Http::response(['MediaContainer' => ['Directory' => []]]);
        });

        $this->getJson('/filters?library=1')->assertOk();
        Http::assertSentCount(2);
    }

    public function test_redirect_from_plex_does_not_count_as_playlist_creation(): void
    {
        $this->fakePlex(['*/playlists?*' => Http::response('', 302, ['Location' => 'http://example.test/'])]);

        $this->postPlaylist(['title' => 'Mix', 'library' => '1', 'limit' => 50])
            ->assertSessionHasErrors('plex')->assertSessionMissing('success');
    }
}
