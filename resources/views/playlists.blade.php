<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Mixie - Plex playlist builder</title>
    @vite('resources/js/app.js')
</head>
<body>
<div id="app"></div>
<noscript>JavaScript is required to use Mixie.</noscript>
<script>
window.mixieBootstrap = @js([
    'page' => 'playlists',
    'libraries' => $libraries,
    'playlists' => $playlists,
    'selectedPlaylist' => $selectedPlaylist,
    'items' => $playlistItems,
    'revision' => $playlistRevision,
    'playlistError' => $playlistError ?? null,
    'connectionError' => $connectionError,
    'success' => session('success'),
    'errors' => $errors->all(),
    'old' => [
        'form_context' => old('form_context'),
        'title' => old('title'),
        'library' => old('library'),
        'rating' => old('rating'),
        'limit' => old('limit'),
        'max_genres' => old('max_genres'),
        'sonic_distance' => old('sonic_distance'),
        'seeds' => old('seeds', []),
        'seed_labels' => old('seed_labels', []),
    ],
    'overwriteCandidate' => session('overwrite_candidate'),
    'routes' => [
        'logout' => route('logout'),
        'store' => route('playlists.store'),
        'genreHistory' => route('automatic-playlist-genres'),
        'schedule' => route('playlist-schedule.show'),
        'scheduleResume' => route('playlist-schedule.resume'),
        'scheduleForget' => route('playlist-schedule.forget', ['record' => '__RECORD__']),
        'seeds' => route('seeds'),
        'suggestions' => route('seed-suggestions'),
        'details' => route('playlists.details', ['playlist' => '__PLAYLIST__']),
        'playlistSuggestions' => route('playlists.suggestions', ['playlist' => '__PLAYLIST__']),
        'add' => route('playlists.add', ['playlist' => '__PLAYLIST__']),
        'rename' => route('playlists.rename', ['playlist' => '__PLAYLIST__']),
        'delete' => route('playlists.delete', ['playlist' => '__PLAYLIST__']),
        'item' => route('playlists.item', ['playlist' => '__PLAYLIST__', 'item' => '__ITEM__']),
    ],
]);
</script>
</body>
</html>
