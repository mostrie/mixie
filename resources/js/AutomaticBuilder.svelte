<script>
    import { onMount, tick, untrack } from 'svelte';
    let { data } = $props();
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const initial = untrack(() => data);
    const old = initial.old.form_context === 'automatic' ? initial.old : {};
    let title = $state(old.title ?? '');
    let library = $state(String(old.library ?? initial.libraries[0]?.key ?? ''));
    let limit = $state(old.limit ?? 50);
    let maxGenres = $state(old.max_genres ?? 3);
    let distance = $state(old.sonic_distance ?? '0.5');
    let submitting = $state(false), creationMessage = $state(''), statusElement = $state();

    async function create(event) {
        if (submitting) { event.preventDefault(); return; }
        submitting = true;
        creationMessage = 'Creating your playlist in Plex. This may take a while; please keep this page open. If the request is interrupted, check Plex before retrying.';
        await tick();
        statusElement?.focus();
    }

    onMount(() => {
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

<h2>Automatic playlist</h2>
{#if data.libraries.length}
    <p>Sample recently played tracks and select genres to find genre and sonic matches. Sonic matches may have other genre tags. The playlist name is generated from the selected genres. The playlist is created on demand and does not update automatically.</p>
    <form method="post" action={data.routes.store} onsubmit={create} inert={submitting}>
        <input type="hidden" name="_token" value={csrf}>
        <input type="hidden" name="form_context" value="automatic">
        {#if data.overwriteCandidate && initial.old.form_context === 'automatic'}
            <label class="field" for="automatic-title">Generated playlist name</label>
            <input id="automatic-title" name="title" required maxlength="150" bind:value={title}>
            <input type="hidden" name="automatic_key" value={data.overwriteCandidate.automatic_key}>
        {/if}
        <label class="field" for="automatic-library">Music library</label>
        <select id="automatic-library" name="library" required bind:value={library}>
            {#each data.libraries as item}<option value={String(item.key)}>{item.title}</option>{/each}
        </select>
        <label class="field" for="automatic-limit">Maximum tracks</label>
        <input id="automatic-limit" name="limit" type="number" min="1" max="500" required bind:value={limit}>
        <label class="field" for="automatic-max-genres">Maximum matching genres</label>
        <input id="automatic-max-genres" name="max_genres" type="number" min="1" max="10" required bind:value={maxGenres}>
        <label class="field" for="automatic-distance">Maximum sonic distance</label>
        <select id="automatic-distance" name="sonic_distance" bind:value={distance}>
            <option value="0.25">0.25 - closest</option><option value="0.35">0.35 - close</option>
            <option value="0.5">0.50 - broader (default)</option><option value="1.0">1.00 - widest</option>
        </select>
        {#if data.overwriteCandidate && initial.old.form_context === 'automatic'}
            <div class="notice"><label class="choice"><input type="checkbox" name="overwrite_id" value={data.overwriteCandidate.ratingKey}> Replace the existing playlist "{data.overwriteCandidate.title}" in Plex.</label><input type="hidden" name="overwrite_guid" value={data.overwriteCandidate.guid}></div>
        {/if}
        <button class="submit" type="submit" disabled={submitting}>{submitting ? 'Creating playlist...' : 'Create automatic playlist'}</button>
    </form>
    {#if creationMessage}<div class="notice creation-status" role="status" aria-live="polite" tabindex="-1" bind:this={statusElement}>{#if submitting}<span class="spinner" aria-hidden="true"></span>{/if}<span>{creationMessage}</span></div>{/if}
{:else if !data.connectionError}
    <p>No music libraries available for this Plex account.</p>
{/if}
