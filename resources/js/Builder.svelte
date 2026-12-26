<script>
    import { onMount, tick, untrack } from 'svelte';
    let { data } = $props();
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const initial = untrack(() => data);
    const old = initial.old;
    let title = $state(old.title ?? '');
    let library = $state(String(old.library ?? initial.libraries[0]?.key ?? ''));
    let rating = $state(String(old.rating ?? ''));
    let limit = $state(old.limit ?? 50);
    let distance = $state(old.sonic_distance ?? '0.5');
    let seeds = $state(Array.isArray(old.seeds) ? old.seeds.filter(id => typeof id === 'string' && /^\d+$/.test(id)).map((id, index) => ({
        id, label: old.seed_labels?.[index] ?? id,
    })) : []);
    let search = $state(''), results = $state([]), suggestions = $state([]), searchStatus = $state(''), suggestionStatus = $state('');
    let searchRequest = 0, suggestionRequest = 0, submitting = $state(false), creationMessage = $state(''), statusElement = $state();

    async function json(url) {
        const response = await fetch(url, { headers: { Accept: 'application/json' } });
        if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) throw new Error('Your session may have expired. Reload and sign in again.');
        const result = await response.json();
        if (!response.ok) throw new Error(result.message || 'Plex request failed. Try again.');
        return result;
    }

    async function searchSeeds() {
        const request = ++searchRequest;
        results = [];
        if (search.trim().length < 2) { searchStatus = 'Enter at least two characters to search.'; return; }
        searchStatus = 'Searching...';
        try {
            const tracks = await json(data.routes.seeds + '?' + new URLSearchParams({ library, search: search.trim() }));
            if (request !== searchRequest) return;
            results = tracks;
            searchStatus = tracks.length ? '' : 'No tracks found.';
        } catch (error) {
            if (request === searchRequest) searchStatus = error.message;
        }
    }

    async function loadSuggestions(seed = seeds.at(-1)?.id) {
        const request = ++suggestionRequest;
        suggestions = [];
        if (!seed) { suggestionStatus = ''; return; }
        suggestionStatus = 'Finding similar tracks...';
        try {
            const tracks = await json(data.routes.suggestions + '?' + new URLSearchParams({ library, seed, sonic_distance: distance }));
            if (request !== suggestionRequest) return;
            suggestions = tracks.filter(track => !seeds.some(item => item.id === track.id));
            suggestionStatus = suggestions.length ? 'Sonic suggestions' : 'No new sonic suggestions found.';
        } catch (error) {
            if (request === suggestionRequest) suggestionStatus = error.message;
        }
    }

    function addSeed(track) {
        if (seeds.some(item => item.id === track.id)) { searchStatus = 'That track is already selected.'; return; }
        if (seeds.length >= 20) { suggestionStatus = 'Select at most 20 seed tracks.'; return; }
        seeds = [...seeds, { id: track.id, label: `${track.title} — ${track.artist} · ${track.album}` }];
        results = [];
        searchStatus = '';
        loadSuggestions(track.id);
    }

    function removeSeed(id) {
        seeds = seeds.filter(item => item.id !== id);
        loadSuggestions();
    }

    function changeLibrary() {
        ++searchRequest; ++suggestionRequest;
        seeds = []; search = ''; results = []; suggestions = []; searchStatus = ''; suggestionStatus = '';
    }

    async function create(event) {
        if (submitting) { event.preventDefault(); return; }
        submitting = true;
        creationMessage = 'Creating your playlist in Plex. This may take a while; please keep this page open. If the request is interrupted, check Plex before retrying.';
        await tick();
        statusElement?.focus();
    }

    onMount(() => {
        if (seeds.length) loadSuggestions();
        const restore = event => {
            if (event.persisted && submitting) {
                submitting = false;
                creationMessage = 'Check Plex before retrying; the previous request may have created the playlist.';
            }
        };
        window.addEventListener('pageshow', restore);
        return () => window.removeEventListener('pageshow', restore);
    });
</script>

<h2>Create a playlist</h2>
{#if data.libraries.length}
    <form method="post" action={data.routes.store} onsubmit={create} inert={submitting}>
        <input type="hidden" name="_token" value={csrf}>
        <input type="hidden" name="form_context" value="create">
        <label class="field" for="title">Playlist name</label>
        <input id="title" name="title" required maxlength="150" bind:value={title}>
        <label class="field" for="library">Music library</label>
        <select id="library" name="library" required bind:value={library} onchange={changeLibrary}>
            {#each data.libraries as item}<option value={String(item.key)}>{item.title}</option>{/each}
        </select>
        <div class="track-settings">
            <div><label class="field" for="rating">Minimum track rating</label>
                <select id="rating" name="rating" bind:value={rating}>
                    <option value="">Any rating</option>
                    {#each Array.from({ length: 10 }, (_, i) => i + 1) as value}<option value={String(value)}>{value / 2} stars</option>{/each}
                </select>
            </div>
            <div><label class="field" for="limit">Maximum tracks</label><input id="limit" name="limit" type="number" min="1" max="500" required bind:value={limit}></div>
        </div>
        <label class="field" for="sonic-distance">Maximum sonic distance</label>
        <select id="sonic-distance" name="sonic_distance" bind:value={distance} onchange={event => { distance = event.currentTarget.value; loadSuggestions(); }}>
            <option value="0.25">0.25 - closest</option><option value="0.35">0.35 - close</option>
            <option value="0.5">0.50 - broader (default)</option><option value="1.0">1.00 - widest</option>
        </select>
        <label class="field" for="seed-search">Seed tracks (select at least one)</label>
        <div class="search"><input id="seed-search" type="search" placeholder="Search track titles" minlength="2" bind:value={search} onkeydown={event => { if (event.key === 'Enter') { event.preventDefault(); searchSeeds(); } }}><button type="button" class="secondary" onclick={searchSeeds}>Search</button></div>
        <div class="seed-results" aria-live="polite">
            {searchStatus}
            {#each results as track (track.id)}<button type="button" class="secondary" onclick={() => addSeed(track)}>{track.title} — {track.artist} · {track.album}</button>{/each}
        </div>
        <div aria-live="polite">
            {#if !seeds.length}No seed tracks selected.{/if}
            {#each seeds as seed (seed.id)}
                <div class="choice"><input type="hidden" name="seeds[]" value={seed.id}><input type="hidden" name="seed_labels[]" value={seed.label}><span>{seed.label}</span><button type="button" class="secondary" aria-label={'Remove ' + seed.label} onclick={() => removeSeed(seed.id)}>Remove</button></div>
            {/each}
        </div>
        <div class="seed-suggestions" aria-live="polite">
            {suggestionStatus}
            {#each suggestions as track (track.id)}<button type="button" class="secondary" onclick={() => addSeed(track)}>+ {track.title} — {track.artist} · {track.album}</button>{/each}
        </div>
        <p>Mixie includes all selected seeds and combines sonic matches with tracks sharing any seed genre. The minimum rating applies only to additional tracks; the maximum must accommodate all seeds. Lower distances are more similar; sonic matches require Plex sonic analysis. The resulting regular playlist does not update automatically.</p>
        {#if data.overwriteCandidate && initial.old.form_context !== 'automatic'}
            <div class="notice"><label class="choice"><input type="checkbox" name="overwrite_id" value={data.overwriteCandidate.ratingKey}> Replace the existing playlist "{data.overwriteCandidate.title}" in Plex.</label><input type="hidden" name="overwrite_guid" value={data.overwriteCandidate.guid}></div>
        {/if}
        <button class="submit" type="submit" disabled={!seeds.length || submitting}>{submitting ? 'Creating playlist...' : 'Create playlist'}</button>
    </form>
    {#if creationMessage}<div class="notice creation-status" role="status" aria-live="polite" tabindex="-1" bind:this={statusElement}>{#if submitting}<span class="spinner" aria-hidden="true"></span>{/if}<span>{creationMessage}</span></div>{/if}
{:else if !data.connectionError}
    <p>No music libraries available for this Plex account.</p>
{/if}
