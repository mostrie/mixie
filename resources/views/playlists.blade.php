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
        .tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 20px; }
        .tabs [aria-selected="true"] { background: #e5a944; color: #19130a; }
        .panel { background: #1a1c25; border: 1px solid #30323e; border-radius: 14px; padding: 22px; }
        [hidden] { display: none !important; }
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
        .playlist a { color: #f1b85d; }
        .playlist-track { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        .playlist-track.drop-before { border-top: 3px solid #f1b85d; }
        .playlist-track.drop-after { border-bottom: 3px solid #f1b85d; }
        .drag-handle { cursor: grab; touch-action: none; user-select: none; padding: 10px; color: #f1b85d; background: #343643; }
        .drag-handle:active { cursor: grabbing; }
        .playlist-track.dragging { opacity: .6; }
        .playlist-track form, .editor-actions { display: flex; flex-wrap: wrap; gap: 6px; }
        .danger { background: #7e3434; color: #fff; }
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
        @media (max-width: 700px) { main { padding: 28px 16px; } }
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
    <nav class="tabs" role="tablist" aria-label="Playlist sections">
        <button type="button" class="secondary" role="tab" id="search-tab" aria-controls="search-panel" aria-selected="true">Search playlists</button>
        <button type="button" class="secondary" role="tab" id="edit-tab" aria-controls="edit-panel" aria-selected="false">View and edit</button>
        <button type="button" class="secondary" role="tab" id="create-tab" aria-controls="create-panel" aria-selected="false">Create playlist</button>
    </nav>
    <div>
        <section class="panel" id="search-panel" role="tabpanel" aria-labelledby="search-tab">
            <h2>Search and select playlists</h2>
            <p>Audio playlists for the connected Plex account.</p>
            <label class="field" for="playlist-search">Search playlist names</label>
            <input id="playlist-search" type="search" placeholder="Search playlists">
            <p id="playlist-search-status" role="status" aria-live="polite"></p>
            @forelse ($playlists as $playlist)
                <div class="playlist playlist-result" data-title="{{ $playlist['title'] ?? 'Untitled' }}">
                    @if (isset($playlist['ratingKey']) && preg_match('/^[0-9]+$/', (string) $playlist['ratingKey']))
                        <strong><a href="{{ route('home', ['playlist' => $playlist['ratingKey']]) }}">{{ $playlist['title'] ?? 'Untitled' }}</a></strong>
                    @else
                        <strong>{{ $playlist['title'] ?? 'Untitled' }}</strong>
                    @endif
                    <small>{{ !empty($playlist['smart']) ? 'Smart' : 'Regular' }}@if (isset($playlist['leafCount'])) · {{ $playlist['leafCount'] }} tracks @endif</small>
                </div>
            @empty
                @unless ($connectionError)<p>No audio playlists found.</p>@endunless
            @endforelse
        </section>
        <section class="panel" id="edit-panel" role="tabpanel" aria-labelledby="edit-tab">
            <h2>View and edit playlist</h2>
            @if ($playlistError ?? null)
                <p class="notice" role="alert">{{ $playlistError }}</p>
            @elseif ($selectedPlaylist)
                <p>{{ $selectedPlaylist['title'] }} · {{ !empty($selectedPlaylist['smart']) ? 'Smart' : 'Regular' }}</p>
                <form method="post" action="{{ route('playlists.rename', ['playlist' => $selectedPlaylist['ratingKey']]) }}" class="editor-form">
                    @csrf
                    <input type="hidden" name="guid" value="{{ $selectedPlaylist['guid'] }}">
                    <input type="hidden" name="title" value="{{ $selectedPlaylist['title'] }}">
                    <label class="field" for="new-title">Playlist name</label>
                    <div class="search"><input id="new-title" name="new_title" required maxlength="150" value="{{ old('new_title', $selectedPlaylist['title']) }}"><button type="submit">Rename</button></div>
                </form>
                <h3>Tracks</h3>
                @if (!empty($selectedPlaylist['smart'])) <p>Smart playlist tracks cannot be removed or reordered here.</p> @endif
                <p id="drag-help" hidden>Drag a handle to reorder, or focus it and use the Up and Down arrow keys.</p>
                <div id="playlist-tracks">
                @forelse ($playlistItems as $item)
                    <div class="playlist playlist-track" @if (empty($selectedPlaylist['smart'])) data-item-id="{{ $item['playlistItemID'] }}" @endif>
                        @if (empty($selectedPlaylist['smart'])) <button type="button" class="drag-handle" aria-label="Reorder {{ $item['title'] ?? 'track' }}" aria-describedby="drag-help" aria-keyshortcuts="ArrowUp ArrowDown" hidden>⠿</button> @endif
                        <span>{{ $item['title'] ?? 'Untitled' }}<small>{{ $item['grandparentTitle'] ?? 'Unknown artist' }} · {{ $item['parentTitle'] ?? 'Unknown album' }}</small></span>
                        @if (empty($selectedPlaylist['smart']))
                            <form method="post" action="{{ route('playlists.item', ['playlist' => $selectedPlaylist['ratingKey'], 'item' => $item['playlistItemID']]) }}" class="editor-form">
                                @csrf
                                <input type="hidden" name="guid" value="{{ $selectedPlaylist['guid'] }}">
                                <input type="hidden" name="title" value="{{ $selectedPlaylist['title'] }}">
                                <input type="hidden" name="revision" value="{{ $playlistRevision }}">
                                <input type="hidden" name="confirm_remove" value="1" disabled>
                                <noscript><label class="choice"><input type="checkbox" name="confirm_remove" value="1" required> Confirm track removal.</label></noscript>
                                <button class="danger" name="action" value="remove" type="submit" aria-label="Remove {{ $item['title'] ?? 'track' }}">Remove</button>
                                <button class="secondary cancel-confirmation" type="button" hidden>Cancel</button>
                            </form>
                        @endif
                    </div>
                @empty
                    <p>No tracks in this playlist.</p>
                @endforelse
                </div>
                @if (empty($selectedPlaylist['smart']))
                    <form id="drag-form" method="post" class="editor-form" hidden>
                        @csrf
                        <input type="hidden" name="guid" value="{{ $selectedPlaylist['guid'] }}">
                        <input type="hidden" name="title" value="{{ $selectedPlaylist['title'] }}">
                        <input type="hidden" name="revision" value="{{ $playlistRevision }}">
                        <input type="hidden" name="action" value="move">
                        <input type="hidden" name="after" value="">
                    </form>
                @endif
                <h3>Delete playlist</h3>
                <form id="delete-form" method="post" action="{{ route('playlists.delete', ['playlist' => $selectedPlaylist['ratingKey']]) }}" class="editor-form">
                    @csrf
                    <input type="hidden" name="guid" value="{{ $selectedPlaylist['guid'] }}">
                    <input type="hidden" name="title" value="{{ $selectedPlaylist['title'] }}">
                    <input type="hidden" name="confirm_delete" value="1" disabled>
                    <noscript><label class="choice"><input type="checkbox" name="confirm_delete" value="1" required> Permanently delete this playlist from Plex.</label></noscript>
                    <button class="danger" type="submit">Delete playlist</button>
                    <button class="secondary cancel-confirmation" type="button" hidden>Cancel</button>
                </form>
                <p id="edit-status" role="status" aria-live="polite"></p>
            @else
                <p>Select a playlist in the search tab to view and edit it.</p>
            @endif
        </section>
        <section class="panel" id="create-panel" role="tabpanel" aria-labelledby="create-tab">
            <h2>Create a playlist</h2>
            @if (count($libraries))
                <form id="playlist-form" method="post" action="{{ route('playlists.store') }}">
                    @csrf
                    <input type="hidden" name="form_context" value="create">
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
<script>
(() => {
    const tabs = Array.from(document.querySelectorAll('[role="tab"]'));
    function selectTab(tab) {
        for (const candidate of tabs) {
            const selected = candidate === tab;
            candidate.setAttribute('aria-selected', String(selected));
            candidate.tabIndex = selected ? 0 : -1;
            document.getElementById(candidate.getAttribute('aria-controls')).hidden = !selected;
        }
    }
    for (const tab of tabs) {
        tab.addEventListener('click', () => selectTab(tab));
        tab.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const index = tabs.indexOf(tab);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1
                : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
            selectTab(tabs[next]); tabs[next].focus();
        });
    }
    @php($initialTab = old('form_context') === 'create' || old('seeds') !== null ? 'create-tab' : (request()->has('playlist') ? 'edit-tab' : ($errors->any() ? 'create-tab' : 'search-tab')))
    selectTab(document.getElementById(@json($initialTab)));
    const search = document.getElementById('playlist-search');
    const results = Array.from(document.querySelectorAll('.playlist-result'));
    search.addEventListener('input', () => {
        const query = search.value.trim().toLocaleLowerCase();
        let visible = 0;
        for (const result of results) {
            result.hidden = !result.dataset.title.toLocaleLowerCase().includes(query);
            if (!result.hidden) visible++;
        }
        document.getElementById('playlist-search-status').textContent = query ? visible + (visible === 1 ? ' playlist found.' : ' playlists found.') : '';
    });
    let editing = false, dragging = false;
    const trackList = document.getElementById('playlist-tracks');
    const handles = trackList ? Array.from(trackList.querySelectorAll('.drag-handle')) : [];
    if (handles.length > 1) {
        document.getElementById('drag-help').hidden = false;
        if (!('PointerEvent' in window)) document.getElementById('drag-help').textContent = 'Focus a handle and use the Up and Down arrow keys to reorder.';
        function submitMove(row, after) {
            if (editing) return;
            const form = document.getElementById('drag-form');
            form.setAttribute('action', row.querySelector('form').getAttribute('action'));
            form.elements.namedItem('after').value = after;
            form.requestSubmit();
        }
        for (const handle of handles) {
            handle.hidden = false;
            handle.addEventListener('keydown', event => {
                if (!['ArrowUp', 'ArrowDown'].includes(event.key)) return;
                event.preventDefault();
                if (editing || dragging) return;
                const row = handle.closest('.playlist-track');
                const neighbor = event.key === 'ArrowUp' ? row.previousElementSibling : row.nextElementSibling;
                if (!neighbor) {
                    document.getElementById('edit-status').textContent = event.key === 'ArrowUp' ? 'This track is already first.' : 'This track is already last.';
                    return;
                }
                const preceding = event.key === 'ArrowUp' ? neighbor.previousElementSibling : neighbor;
                submitMove(row, preceding?.dataset.itemId || '');
            });
            if ('PointerEvent' in window) handle.addEventListener('pointerdown', event => {
                if (editing || dragging || !event.isPrimary || (event.pointerType === 'mouse' && event.button !== 0)) return;
                event.preventDefault();
                dragging = true;
                const row = handle.closest('.playlist-track');
                const originalAfter = row.previousElementSibling?.dataset.itemId || '';
                let after = originalAfter;
                let marker = null;
                let pointerX = event.clientX, pointerY = event.clientY, frame = null;
                row.classList.add('dragging');

                function position() {
                    if (marker) marker.classList.remove('drop-before', 'drop-after');
                    marker = document.elementFromPoint(pointerX, pointerY)?.closest('.playlist-track');
                    if (!marker || marker.parentElement !== trackList || marker === row) {
                        marker = null;
                        after = originalAfter;
                        return;
                    }
                    const before = pointerY < marker.getBoundingClientRect().top + marker.offsetHeight / 2;
                    let preceding = before ? marker.previousElementSibling : marker;
                    if (preceding === row) preceding = row.previousElementSibling;
                    after = preceding?.dataset.itemId || '';
                    marker.classList.add(before ? 'drop-before' : 'drop-after');
                }

                function scroll() {
                    const edge = 60;
                    const delta = pointerY < edge ? -12 : pointerY > window.innerHeight - edge ? 12 : 0;
                    if (delta) { window.scrollBy(0, delta); position(); }
                    frame = requestAnimationFrame(scroll);
                }

                function cleanup() {
                    dragging = false;
                    row.classList.remove('dragging');
                    if (marker) marker.classList.remove('drop-before', 'drop-after');
                    cancelAnimationFrame(frame);
                    document.removeEventListener('pointermove', move);
                    document.removeEventListener('pointerup', drop);
                    document.removeEventListener('pointercancel', cancel);
                    document.removeEventListener('pointerout', leave);
                    window.removeEventListener('blur', cancel);
                }

                function move(moveEvent) {
                    if (moveEvent.pointerId !== event.pointerId) return;
                    pointerX = moveEvent.clientX; pointerY = moveEvent.clientY;
                    position();
                }

                function cancel() { cleanup(); }

                function leave(leaveEvent) {
                    if (leaveEvent.pointerId === event.pointerId && leaveEvent.pointerType === 'mouse' && !leaveEvent.relatedTarget) cleanup();
                }

                function drop(dropEvent) {
                    if (dropEvent.pointerId !== event.pointerId) return;
                    pointerX = dropEvent.clientX; pointerY = dropEvent.clientY;
                    position();
                    cleanup();
                    if (after === originalAfter || editing) return;
                    submitMove(row, after);
                }

                document.addEventListener('pointermove', move);
                document.addEventListener('pointerup', drop);
                document.addEventListener('pointercancel', cancel);
                document.addEventListener('pointerout', leave);
                window.addEventListener('blur', cancel);
                frame = requestAnimationFrame(scroll);
            });
        }
        const focusItem = @json(request()->query('focus_item'));
        if (@json($initialTab === 'edit-tab') && typeof focusItem === 'string') {
            handles.find(handle => handle.closest('.playlist-track').dataset.itemId === focusItem)?.focus();
        }
    }
    const resetConfirmations = [];
    for (const form of document.querySelectorAll('.editor-form')) {
        const cancel = form.querySelector('.cancel-confirmation');
        const confirmation = form.querySelector('button[value="remove"]') || (form.id === 'delete-form' ? form.querySelector('button[type="submit"]') : null);
        function resetConfirmation() {
            if (!confirmation) return;
            delete form.dataset.confirming;
            confirmation.textContent = confirmation.dataset.originalText;
            if (confirmation.dataset.originalLabel) confirmation.setAttribute('aria-label', confirmation.dataset.originalLabel);
            if (form.id === 'delete-form') form.elements.namedItem('confirm_delete').disabled = true;
            else form.elements.namedItem('confirm_remove').disabled = true;
            cancel.hidden = true;
        }
        if (confirmation) {
            confirmation.dataset.originalText = confirmation.textContent;
            confirmation.dataset.originalLabel = confirmation.getAttribute('aria-label') || '';
            resetConfirmations.push(resetConfirmation);
            cancel.addEventListener('click', () => {
                resetConfirmation();
                document.getElementById('edit-status').textContent = 'Action cancelled.';
                confirmation.focus();
            });
        }
        form.addEventListener('submit', event => {
            if (editing) { event.preventDefault(); return; }
            if (confirmation && event.submitter === confirmation && !form.dataset.confirming) {
                event.preventDefault();
                form.dataset.confirming = 'true';
                confirmation.textContent = form.id === 'delete-form' ? 'Confirm delete' : 'Confirm remove';
                if (confirmation.dataset.originalLabel) confirmation.setAttribute('aria-label', 'Confirm '+confirmation.dataset.originalLabel);
                if (form.id === 'delete-form') form.elements.namedItem('confirm_delete').disabled = false;
                else form.elements.namedItem('confirm_remove').disabled = false;
                cancel.hidden = false;
                document.getElementById('edit-status').textContent = form.id === 'delete-form'
                    ? 'Click Confirm delete to permanently delete this playlist.'
                    : 'Click Confirm remove to remove this track.';
                return;
            }
            editing = true;
            document.getElementById('edit-status').textContent = 'Updating Plex. If interrupted, check Plex before retrying.';
        });
    }
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        for (const reset of resetConfirmations) reset();
        if (editing) {
            editing = false;
            document.getElementById('edit-status').textContent = 'Check Plex before retrying; the previous change may have succeeded.';
        }
    });
})();
</script>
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
