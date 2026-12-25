<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mixie - Plex playlist builder</title>
    <style>
        :root { color-scheme: dark; font-family: system-ui, sans-serif; background: #101117; color: #eeeef2; }
        * { box-sizing: border-box; }
        body { margin: 0; }
        main { max-width: 1000px; margin: auto; padding: 48px 24px; }
        header { margin-bottom: 32px; }
        h1 { font-size: 2.4rem; margin: 0 0 8px; letter-spacing: -.04em; }
        h2 { margin: 0; font-size: 1.15rem; }
        p, .muted, small { color: #a7a9b5; }
        .badge { color: #f1b85d; text-transform: uppercase; letter-spacing: .16em; font-weight: 700; font-size: .75rem; }
        .layout { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 20px; align-items: start; }
        .panel { background: #1a1c25; border: 1px solid #30323e; border-radius: 14px; padding: 22px; }
        input, select, button { font: inherit; border-radius: 8px; padding: 10px 12px; }
        input, select { background: #101117; color: #fff; border: 1px solid #454754; width: 100%; }
        button { border: 0; background: #e5a944; color: #19130a; font-weight: 700; cursor: pointer; }
        button:disabled { opacity: .5; cursor: not-allowed; }
        .secondary { background: #343643; color: #fff; }
        label.field { display: block; font-size: .9rem; margin: 18px 0 8px; }
        .track-settings { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .submit { width: 100%; margin-top: 20px; }
        .notice { padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; background: #403322; }
        .success { background: #183b2c; }
        .playlist { padding: 14px 0; border-top: 1px solid #30323e; overflow-wrap: anywhere; }
        .playlist small { display: block; margin-top: 4px; }
        .search { display: flex; gap: 8px; }
        .choice { display: flex; align-items: center; gap: 10px; padding: 8px 10px; }
        .choice input { width: auto; accent-color: #e5a944; }
        #seed-selection .choice span { overflow-wrap: anywhere; }
        #seed-suggestions button { display: block; width: 100%; text-align: left; margin-top: 6px; overflow-wrap: anywhere; }
        .creation-status { display: flex; align-items: flex-start; gap: 12px; margin-top: 16px; }
        .creation-status[hidden] { display: none; }
        .spinner { flex: 0 0 20px; width: 20px; height: 20px; border: 3px solid #6f6045; border-top-color: #f1b85d; border-radius: 50%; animation: spin .8s linear infinite; }
        .spinner[hidden] { display: none; }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .spinner { animation: none; } }
        #seed-results button { display: block; width: 100%; text-align: left; margin-top: 6px; overflow-wrap: anywhere; }
        @media (max-width: 700px) { .layout { grid-template-columns: 1fr; } main { padding: 28px 16px; } }
        @media (max-width: 400px) { .track-settings { grid-template-columns: 1fr; gap: 0; } }
    </style>
</head>
<body>
<main>
    <header>
        <div class="badge">Your music, your mix</div>
        <h1>Mixie</h1>
        <p>Build playlists from the music you love.</p>
        <form method="post" action="{{ route('logout') }}">@csrf<button class="secondary" type="submit">Sign out</button></form>
    </header>
    @if (session('success')) <div class="notice success" role="status">{{ session('success') }}</div> @endif
    @if ($connectionError) <div class="notice" role="alert">{{ $connectionError }}</div> @endif
    @if ($errors->any())
        <div class="notice" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <div class="layout">
        <section class="panel" aria-labelledby="playlist-heading">
            <h2 id="playlist-heading">Your Plex playlists</h2>
            <p>Audio playlists for the connected Plex account.</p>
            @forelse ($playlists as $playlist)
                <div class="playlist">
                    <strong>{{ $playlist['title'] ?? 'Untitled' }}</strong>
                    <small>{{ !empty($playlist['smart']) ? 'Smart' : 'Regular' }}@if (isset($playlist['leafCount'])) · {{ $playlist['leafCount'] }} tracks @endif</small>
                </div>
            @empty
                @unless ($connectionError)<p>No audio playlists found.</p>@endunless
            @endforelse
        </section>
        <section class="panel" aria-labelledby="builder-heading">
            <h2 id="builder-heading">Create a playlist</h2>
            @if (count($libraries))
                <form id="playlist-form" method="post" action="{{ route('playlists.store') }}">
                    @csrf
                    <label class="field" for="title">Playlist name</label>
                    <input id="title" name="title" required maxlength="150" value="{{ old('title') }}">
                    <label class="field" for="library">Music library</label>
                    <select id="library" name="library" required>
                        @foreach ($libraries as $library)<option value="{{ $library['key'] }}" @selected((string) old('library', $libraries[0]['key']) === (string) $library['key'])>{{ $library['title'] }}</option>@endforeach
                    </select>
                    <div class="track-settings">
                        <div>
                            <label class="field" for="rating">Minimum track rating</label>
                            <select id="rating" name="rating">
                                <option value="">Any rating</option>
                                @for ($rating = 1; $rating <= 10; $rating++)<option value="{{ $rating }}" @selected((string) old('rating') === (string) $rating)>{{ $rating / 2 }} stars</option>@endfor
                            </select>
                        </div>
                        <div>
                            <label class="field" for="limit">Maximum tracks</label>
                            <input id="limit" name="limit" type="number" min="1" max="500" required value="{{ old('limit', 50) }}">
                        </div>
                    </div>
                    <label class="field" for="sonic-distance">Maximum sonic distance</label>
                    <select id="sonic-distance" name="sonic_distance">
                        @foreach (['0.25' => '0.25 - closest', '0.35' => '0.35 - close', '0.5' => '0.50 - broader (default)', '1.0' => '1.00 - widest'] as $distance => $label)
                            <option value="{{ $distance }}" @selected((string) old('sonic_distance', '0.5') === (string) $distance)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <label class="field" for="seed-search">Seed tracks (select at least one)</label>
                    <div class="search"><input id="seed-search" type="search" placeholder="Search track titles" minlength="2"><button type="button" id="search-button" class="secondary">Search</button></div>
                    <div id="seed-results" aria-live="polite"></div>
                    <div id="seed-selection" aria-live="polite"></div>
                    <div id="seed-suggestions" aria-live="polite"></div>
                    <p class="muted">Mixie includes all selected seeds and combines sonic matches with tracks sharing any seed genre. The minimum rating applies only to additional tracks; the maximum must accommodate all seeds. Lower distances are more similar; sonic matches require Plex sonic analysis. The resulting regular playlist does not update automatically.</p>
                    @if (session('overwrite_candidate'))
                        <div class="notice">
                            <label class="choice">
                                <input type="checkbox" name="overwrite_id" value="{{ session('overwrite_candidate')['ratingKey'] }}">
                                Replace the existing playlist "{{ session('overwrite_candidate')['title'] }}" in Plex.
                            </label>
                            <input type="hidden" name="overwrite_guid" value="{{ session('overwrite_candidate')['guid'] }}">
                        </div>
                    @endif
                    <button class="submit" id="create" type="submit" disabled>Create playlist</button>
                </form>
                <div id="creation-status" class="notice creation-status" role="status" aria-live="polite" tabindex="-1" hidden>
                    <span id="creation-spinner" class="spinner" aria-hidden="true"></span>
                    <span id="creation-message"></span>
                </div>
                <noscript><p class="notice">JavaScript is required to choose seed tracks.</p></noscript>
            @else
                @unless ($connectionError)<p>No music libraries available for this Plex account.</p>@endunless
            @endif
        </section>
    </div>
</main>
@if (count($libraries))
<script>
(() => {
    const library = document.getElementById('library');
    const results = document.getElementById('seed-results');
    const suggestions = document.getElementById('seed-suggestions');
    const search = document.getElementById('seed-search');
    const sonicDistance = document.getElementById('sonic-distance');
    const create = document.getElementById('create');
    const form = document.getElementById('playlist-form');
    const creationStatus = document.getElementById('creation-status');
    const creationSpinner = document.getElementById('creation-spinner');
    const creationMessage = document.getElementById('creation-message');
    let searchRequest = 0, suggestionRequest = 0, submitting = false;
    const oldSeeds = @json(old('seeds', []));
    const oldLabels = @json(old('seed_labels', []));
    let seeds = Array.isArray(oldSeeds) ? oldSeeds.map((id, index) => ({id, label: Array.isArray(oldLabels) && typeof oldLabels[index] === 'string' ? oldLabels[index] : id})).filter(item => typeof item.id === 'string' && /^\d+$/.test(item.id)) : [];

    function renderSeeds() {
        const selection = document.getElementById('seed-selection');
        selection.replaceChildren();
        if (!seeds.length) selection.textContent = 'No seed tracks selected.';
        for (const selected of seeds) {
            const row = document.createElement('div');
            row.className = 'choice';
            const id = document.createElement('input');
            id.type = 'hidden'; id.name = 'seeds[]'; id.value = selected.id;
            const label = document.createElement('input');
            label.type = 'hidden'; label.name = 'seed_labels[]'; label.value = selected.label;
            const text = document.createElement('span'); text.textContent = selected.label;
            const remove = document.createElement('button');
            remove.type = 'button'; remove.className = 'secondary'; remove.textContent = 'Remove';
            remove.setAttribute('aria-label', 'Remove ' + selected.label);
            remove.addEventListener('click', () => {
                seeds = seeds.filter(item => item.id !== selected.id);
                renderSeeds();
                loadSuggestions();
            });
            row.append(id, label, text, remove); selection.append(row);
        }
        create.disabled = seeds.length === 0;
    }

    async function loadSuggestions(seedId = seeds.length ? seeds[seeds.length - 1].id : null) {
        const request = ++suggestionRequest;
        suggestions.replaceChildren();
        if (!seedId) return;
        suggestions.textContent = 'Finding similar tracks...';
        try {
            const query = new URLSearchParams({library: library.value, seed: seedId, sonic_distance: sonicDistance.value});
            const response = await fetch('{{ route('seed-suggestions') }}?' + query, {headers: {'Accept': 'application/json'}});
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Could not load sonic suggestions. Try again.');
            if (request !== suggestionRequest) return;
            const available = data.filter(track => !seeds.some(item => item.id === track.id));
            suggestions.replaceChildren();
            if (!available.length) {
                suggestions.textContent = 'No new sonic suggestions found.';
                return;
            }
            const heading = document.createElement('p');
            heading.className = 'muted';
            heading.textContent = 'Sonic suggestions';
            suggestions.append(heading);
            for (const track of available) {
                const button = document.createElement('button');
                button.type = 'button'; button.className = 'secondary';
                button.textContent = '+ ' + track.title + ' — ' + track.artist + ' · ' + track.album;
                button.addEventListener('click', () => {
                    if (seeds.some(item => item.id === track.id)) return;
                    if (seeds.length >= 20) {
                        suggestions.textContent = 'Select at most 20 seed tracks.';
                        return;
                    }
                    seeds.push({id: track.id, label: button.textContent.slice(2)});
                    renderSeeds();
                    loadSuggestions(track.id);
                });
                suggestions.append(button);
            }
        } catch (error) {
            if (request === suggestionRequest) suggestions.textContent = error.message;
        }
    }

    async function searchSeeds() {
        const request = ++searchRequest;
        results.replaceChildren();
        if (search.value.trim().length < 2) {
            results.textContent = 'Enter at least two characters to search.';
            return;
        }
        results.textContent = 'Searching...';
        try {
            const response = await fetch('{{ route('seeds') }}?' + new URLSearchParams({library: library.value, search: search.value.trim()}), {headers: {'Accept': 'application/json'}});
            if (!response.ok) throw new Error('Could not search Plex tracks. Try again.');
            const tracks = await response.json();
            if (request !== searchRequest) return;
            results.replaceChildren();
            if (!tracks.length) results.textContent = 'No tracks found.';
            for (const track of tracks) {
                const button = document.createElement('button');
                button.type = 'button'; button.className = 'secondary';
                button.textContent = track.title + ' — ' + track.artist + ' · ' + track.album;
                button.addEventListener('click', () => {
                    if (seeds.some(item => item.id === track.id)) {
                        results.textContent = 'That track is already selected.';
                        return;
                    }
                    if (seeds.length >= 20) {
                        results.textContent = 'Select at most 20 seed tracks.';
                        return;
                    }
                    seeds.push({id: track.id, label: button.textContent});
                    results.replaceChildren();
                    renderSeeds();
                    loadSuggestions(track.id);
                });
                results.append(button);
            }
        } catch (error) {
            if (request === searchRequest) results.textContent = error.message;
        }
    }

    document.getElementById('search-button').addEventListener('click', searchSeeds);
    form.addEventListener('submit', event => {
        if (submitting) {
            event.preventDefault();
            return;
        }
        submitting = true;
        create.disabled = true;
        create.textContent = 'Creating playlist...';
        form.inert = true;
        form.setAttribute('aria-busy', 'true');
        creationSpinner.hidden = false;
        creationMessage.textContent = 'Creating your playlist in Plex. This may take a while; please keep this page open. If the request is interrupted, check Plex before retrying.';
        creationStatus.hidden = false;
        creationStatus.focus();
    });
    window.addEventListener('pageshow', event => {
        if (!event.persisted || !submitting) return;
        submitting = false;
        form.inert = false;
        form.removeAttribute('aria-busy');
        create.disabled = seeds.length === 0;
        create.textContent = 'Create playlist';
        creationSpinner.hidden = true;
        creationMessage.textContent = 'Check Plex before retrying; the previous request may have created the playlist.';
        creationStatus.hidden = false;
    });
    search.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); searchSeeds(); } });
    library.addEventListener('change', () => {
        ++searchRequest; ++suggestionRequest; seeds = []; search.value = ''; results.replaceChildren(); suggestions.replaceChildren();
        renderSeeds();
    });
    sonicDistance.addEventListener('change', () => loadSuggestions());
    renderSeeds();
    if (seeds.length) loadSuggestions();
})();
</script>
@endif
</body>
</html>
