<?php

namespace Tests\Feature;

use App\Services\AutomaticPlaylistHistory;
use App\Services\PlaylistScheduler;
use App\Services\Plex;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PlaylistScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mixie.password' => 'a-strong-test-password', 'app.timezone' => 'UTC']);
        $this->travelTo(now()->setDate(2026, 12, 26)->setTime(15, 0));
    }

    private function settings(array $overrides = []): array
    {
        return array_replace([
            'enabled' => true, 'library' => '1', 'track_limit' => 23, 'sonic_distance' => '0.35',
            'hours' => [15], 'max_playlists' => 1, 'max_genres' => 6,
        ], $overrides);
    }

    private function authenticate(): void
    {
        $this->withSession(['mixie_login' => hash('sha256', 'a-strong-test-password')]);
    }

    public function test_schedule_routes_require_login_and_validate_settings(): void
    {
        $this->get('/playlist-schedule')->assertRedirect(route('login'));
        $this->post('/playlist-schedule', [])->assertRedirect(route('login'));
        $this->post('/playlist-schedule/resume', [])->assertRedirect(route('login'));
        $this->authenticate();
        $this->postJson('/playlist-schedule', $this->settings(['hours' => [24], 'track_limit' => 501, 'max_genres' => 11]))
            ->assertUnprocessable()->assertJsonValidationErrors(['hours.0', 'track_limit', 'max_genres']);
        $this->postJson('/playlist-schedule', $this->settings(['max_genres' => 0]))
            ->assertUnprocessable()->assertJsonValidationErrors(['max_genres']);
        $settings = $this->settings();
        unset($settings['max_genres']);
        $this->postJson('/playlist-schedule', $settings)->assertOk()->assertJsonPath('schedule.max_genres', 3);
        $this->postJson('/playlist-schedule', $this->settings())->assertOk()
            ->assertJsonPath('schedule.hours.0', 15)->assertJsonPath('schedule.max_genres', 6);
        $this->postJson('/playlist-schedule', $settings)->assertOk()->assertJsonPath('schedule.max_genres', 6);
        $this->getJson('/playlist-schedule')->assertOk()->assertJsonPath('timezone', 'UTC')->assertJsonPath('schedule.max_genres', 6);
    }

    public function test_schedule_runs_once_and_replaces_only_the_tracked_oldest_after_creation(): void
    {
        $this->authenticate();
        $this->postJson('/playlist-schedule', $this->settings())->assertOk();
        DB::table('scheduled_playlists')->insert([
            'plex_id' => '90', 'guid' => 'old-guid', 'title' => 'Old', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(AutomaticPlaylistHistory::class)->record('Manual playlist', ['Soul', 'Funk', 'Blues']);
        $plex = Mockery::mock(Plex::class);
        $plex->shouldReceive('sampleAutomaticPlaylist')->once()->with('1', ['Blues', 'Funk', 'Soul'], 6)->ordered()
            ->andReturn(['seeds' => ['42'], 'genres' => ['Rock', 'Jazz', 'Pop'], 'title_genres' => ['Rock', 'Jazz']]);
        $plex->shouldReceive('automaticPlaylistTitle')->once()->withArgs(
            fn ($genres, $createdAt) => $genres === ['Rock', 'Jazz'] && $createdAt->format('Y-m-d H:i') === '2026-12-26 15:00'
        )->ordered()
            ->andReturn('Saturday Afternoon [Rock/Jazz]');
        $plex->shouldReceive('createPlaylist')->once()->ordered()->andReturnUsing(
            function ($title, $library, $seeds, $rating, $limit, $distance, $existing, $genres, $includeSeeds, $created) {
                $this->assertSame('Saturday Afternoon [Rock/Jazz]', $title);
                $this->assertSame(['1', ['42'], null, 23, 0.35, null, ['rock', 'jazz', 'pop'], false],
                    [$library, $seeds, $rating, $limit, $distance, $existing, $genres, $includeSeeds]);
                $created(['ratingKey' => '91', 'guid' => 'new-guid', 'title' => $title]);

                return ['id' => '91', 'trackCount' => 23];
            }
        );
        $plex->shouldReceive('deletePlaylist')->once()->ordered()->with('90', 'old-guid', 'Old')
            ->andReturnUsing(function () {
                $this->assertDatabaseHas('scheduled_playlists', ['plex_id' => '91']);
            });
        $scheduler = app(PlaylistScheduler::class);
        $scheduler->run($plex);
        $scheduler->run($plex);
        $this->assertDatabaseMissing('scheduled_playlists', ['plex_id' => '90']);
        $this->assertDatabaseHas('playlist_schedules', ['id' => 1, 'pending' => false, 'last_slot' => '2026-12-26 15']);
        $this->assertDatabaseHas('automatic_playlist_genres', ['genre' => 'Pop', 'playlist_title' => 'Saturday Afternoon [Rock/Jazz]']);
    }

    public function test_unselected_hours_and_disabled_schedule_never_run(): void
    {
        $this->authenticate();
        $this->postJson('/playlist-schedule', $this->settings(['hours' => [14]]))->assertOk();
        $plex = Mockery::mock(Plex::class);
        app(PlaylistScheduler::class)->run($plex);
        $this->postJson('/playlist-schedule', $this->settings(['enabled' => false]))->assertOk();
        app(PlaylistScheduler::class)->run($plex);
        $this->assertDatabaseHas('playlist_schedules', ['id' => 1, 'last_slot' => null]);
    }

    public function test_failed_generation_pauses_until_explicit_review_without_retrying(): void
    {
        $this->authenticate();
        $this->postJson('/playlist-schedule', $this->settings())->assertOk();
        $plex = Mockery::mock(Plex::class);
        $plex->shouldReceive('sampleAutomaticPlaylist')->once()->andThrow(new RuntimeException('Plex failure'));
        app(PlaylistScheduler::class)->run($plex);
        app(PlaylistScheduler::class)->run($plex);
        $this->assertDatabaseHas('playlist_schedules', ['id' => 1, 'pending' => true]);
        $this->postJson('/playlist-schedule', $this->settings())->assertStatus(409);
        $this->postJson('/playlist-schedule/resume', [])->assertUnprocessable();
        $this->postJson('/playlist-schedule/resume', ['confirmed' => true])->assertOk()->assertJsonPath('schedule.pending', false);
        app(PlaylistScheduler::class)->run($plex);
    }

    public function test_duplicate_generated_name_pauses_without_deleting_or_retrying(): void
    {
        $this->authenticate();
        $this->postJson('/playlist-schedule', $this->settings())->assertOk();
        $plex = Mockery::mock(Plex::class);
        $plex->shouldReceive('sampleAutomaticPlaylist')->once()->andReturn(['seeds' => ['42'], 'genres' => ['Pop', 'Jazz', 'Rock'], 'title_genres' => ['Pop', 'Jazz']]);
        $plex->shouldReceive('automaticPlaylistTitle')->once()->andReturn('Saturday Afternoon [Pop/Jazz]');
        $plex->shouldReceive('createPlaylist')->once()->andThrow(new DomainException('The matching playlist changed.'));
        $plex->shouldNotReceive('deletePlaylist');

        $scheduler = app(PlaylistScheduler::class);
        $scheduler->run($plex);
        $scheduler->run($plex);
        $this->assertDatabaseHas('playlist_schedules', ['id' => 1, 'pending' => true]);
        $this->assertDatabaseCount('scheduled_playlists', 0);
    }

    public function test_failed_removal_keeps_both_records_and_pauses_without_retrying(): void
    {
        $this->authenticate();
        $this->postJson('/playlist-schedule', $this->settings())->assertOk();
        DB::table('scheduled_playlists')->insert([
            'plex_id' => '90', 'guid' => 'old-guid', 'title' => 'Old', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $plex = Mockery::mock(Plex::class);
        $plex->shouldReceive('sampleAutomaticPlaylist')->once()->andReturn(['seeds' => ['42'], 'genres' => ['Rock'], 'title_genres' => ['Rock']]);
        $plex->shouldReceive('automaticPlaylistTitle')->once()->andReturn('Saturday Afternoon [Rock]');
        $plex->shouldReceive('createPlaylist')->once()->andReturnUsing(
            function ($title, $library, $seeds, $rating, $limit, $distance, $existing, $genres, $includeSeeds, $created) {
                $created(['ratingKey' => '91', 'guid' => 'new-guid', 'title' => $title]);

                return ['id' => '91', 'trackCount' => 1];
            }
        );
        $plex->shouldReceive('deletePlaylist')->once()->with('90', 'old-guid', 'Old')->andThrow(new RuntimeException('Timeout'));
        app(PlaylistScheduler::class)->run($plex);
        app(PlaylistScheduler::class)->run($plex);
        $this->assertDatabaseHas('scheduled_playlists', ['plex_id' => '90']);
        $this->assertDatabaseHas('scheduled_playlists', ['plex_id' => '91']);
        $this->assertDatabaseHas('playlist_schedules', ['id' => 1, 'pending' => true]);
    }

    public function test_failed_genre_history_keeps_the_created_playlist_tracked_and_pauses(): void
    {
        $this->authenticate();
        $this->postJson('/playlist-schedule', $this->settings())->assertOk();
        $history = Mockery::mock(AutomaticPlaylistHistory::class);
        $history->shouldReceive('recentGenres')->once()->andReturn([]);
        $history->shouldReceive('record')->once()->andThrow(new RuntimeException('History unavailable'));
        $this->app->instance(AutomaticPlaylistHistory::class, $history);
        $plex = Mockery::mock(Plex::class);
        $plex->shouldReceive('sampleAutomaticPlaylist')->once()->andReturn(['seeds' => ['42'], 'genres' => ['Rock', 'Jazz', 'Blues'], 'title_genres' => ['Rock', 'Jazz']]);
        $plex->shouldReceive('automaticPlaylistTitle')->once()->andReturn('Rock Mix');
        $plex->shouldReceive('createPlaylist')->once()->andReturnUsing(
            function ($title, $library, $seeds, $rating, $limit, $distance, $existing, $genres, $includeSeeds, $created) {
                $created(['ratingKey' => '91', 'guid' => 'new-guid', 'title' => $title]);

                return ['id' => '91', 'trackCount' => 1];
            }
        );

        app(PlaylistScheduler::class)->run($plex);
        $this->assertDatabaseHas('scheduled_playlists', ['plex_id' => '91', 'title' => 'Rock Mix']);
        $this->assertDatabaseHas('playlist_schedules', ['id' => 1, 'pending' => true]);
    }

    public function test_running_operation_cannot_be_resumed_or_reconfigured(): void
    {
        $this->authenticate();
        $this->postJson('/playlist-schedule', $this->settings())->assertOk();
        DB::table('playlist_schedules')->where('id', 1)->update(['pending' => true]);
        app(PlaylistScheduler::class)->withLock(function () {
            $this->postJson('/playlist-schedule/resume', ['confirmed' => true])->assertStatus(409);
            $this->postJson('/playlist-schedule', $this->settings())->assertStatus(409);
        });
        $this->assertDatabaseHas('playlist_schedules', ['id' => 1, 'pending' => true]);
    }

    public function test_tracking_can_only_be_forgotten_after_confirmation_while_paused(): void
    {
        $this->authenticate();
        $this->postJson('/playlist-schedule', $this->settings())->assertOk();
        $id = DB::table('scheduled_playlists')->insertGetId([
            'plex_id' => '90', 'guid' => 'guid', 'title' => 'Old', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->postJson("/playlist-schedule/$id/forget", ['confirmed' => true])->assertStatus(409);
        DB::table('playlist_schedules')->where('id', 1)->update(['pending' => true]);
        $this->postJson("/playlist-schedule/$id/forget", [])->assertUnprocessable();
        $this->postJson("/playlist-schedule/$id/forget", ['confirmed' => true])->assertOk();
        $this->assertDatabaseMissing('scheduled_playlists', ['id' => $id]);
    }
}
