<?php

use App\Http\Controllers\LoginController;
use App\Http\Controllers\PlaylistController;
use App\Http\Controllers\PlaylistEditorController;
use App\Http\Controllers\PlaylistScheduleController;
use App\Http\Middleware\RequireMixieLogin;
use App\Services\AutomaticPlaylistHistory;
use Illuminate\Support\Facades\Route;

Route::get('/login', [LoginController::class, 'show'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:5,1');
Route::middleware(RequireMixieLogin::class)->group(function () {
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
    Route::get('/', [PlaylistController::class, 'index'])->name('home');
    Route::get('/filters', [PlaylistController::class, 'filters'])->name('filters');
    Route::get('/seed-tracks', [PlaylistController::class, 'seeds'])->name('seeds');
    Route::get('/seed-suggestions', [PlaylistController::class, 'suggestions'])->name('seed-suggestions');
    Route::post('/playlists', [PlaylistController::class, 'store'])->name('playlists.store');
    Route::get('/automatic-playlist-genres', fn (AutomaticPlaylistHistory $history) => response()->json($history->recent()))->name('automatic-playlist-genres');
    Route::get('/playlist-schedule', [PlaylistScheduleController::class, 'show'])->name('playlist-schedule.show');
    Route::post('/playlist-schedule', [PlaylistScheduleController::class, 'save'])->name('playlist-schedule.save');
    Route::post('/playlist-schedule/resume', [PlaylistScheduleController::class, 'resume'])->name('playlist-schedule.resume');
    Route::post('/playlist-schedule/{record}/forget', [PlaylistScheduleController::class, 'forget'])->whereNumber('record')->name('playlist-schedule.forget');
    Route::get('/playlists/{playlist}/details', [PlaylistController::class, 'details'])->whereNumber('playlist')->name('playlists.details');
    Route::get('/playlists/{playlist}/suggestions', [PlaylistController::class, 'playlistSuggestions'])->whereNumber('playlist')->name('playlists.suggestions');
    Route::post('/playlists/{playlist}/tracks', [PlaylistEditorController::class, 'add'])->whereNumber('playlist')->name('playlists.add');
    Route::post('/playlists/{playlist}/rename', [PlaylistEditorController::class, 'rename'])->whereNumber('playlist')->name('playlists.rename');
    Route::post('/playlists/{playlist}/delete', [PlaylistEditorController::class, 'delete'])->whereNumber('playlist')->name('playlists.delete');
    Route::post('/playlists/{playlist}/items/{item}', [PlaylistEditorController::class, 'item'])->whereNumber('playlist')->whereNumber('item')->name('playlists.item');
});
