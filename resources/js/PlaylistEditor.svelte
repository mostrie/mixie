<script>
    import { tick, untrack } from 'svelte';
    let {
        editor,
        busy = false,
        locked = false,
        active = false,
        mutate,
        reload,
        loadPlaylistSuggestions
    } = $props();
    let newTitle = $state('');
    $effect(() => { newTitle = editor.playlist.title; });
    let editingTitle = $state(false), titleInput = $state(), editTitleButton = $state();
    let confirmation = $state(''), dragging = $state(''), marker = $state(''), markerBefore = $state(false);
    let list = $state();
    let smart = $derived(editor.playlist.smart === true || editor.playlist.smart === 1 || editor.playlist.smart === '1');
    let ids = $derived(editor.items.map(item => String(item.playlistItemID)));
    let suggestions = $state([]), suggestionStatus = $state(''), suggestionError = $state(''), searchingSuggestions = $state(false);
    let suggestionController;

    async function editTitle() {
        newTitle = editor.playlist.title;
        editingTitle = true;
        await tick();
        titleInput?.focus();
    }

    async function finishTitleEdit() {
        editingTitle = false;
        newTitle = editor.playlist.title;
        await tick();
        if (active) editTitleButton?.focus();
    }

    async function rename(event) {
        event.preventDefault();
        confirmation = '';
        if (await mutate('rename', null, { new_title: newTitle })) await finishTitleEdit();
    }

    $effect(() => {
        void editor.revision;
        void active; void smart; void busy; void locked;
        const existing = new Set(editor.items.map(item => String(item.ratingKey)));
        suggestions = untrack(() => suggestions.filter(track => !existing.has(track.id)));
        searchingSuggestions = false;
        suggestionStatus = '';
        return () => { suggestionController?.abort(); suggestionController = undefined; };
    });

    async function generateSuggestions() {
        if (!active || smart || busy || locked || searchingSuggestions) return;
        const controller = suggestionController = new AbortController();
        searchingSuggestions = true;
        suggestions = []; suggestionError = '';
        suggestionStatus = 'Finding suggested tracks...';
        try {
            const tracks = await loadPlaylistSuggestions(String(editor.playlist.ratingKey), editor.revision, controller.signal);
            if (controller.signal.aborted) return;
            if (!Array.isArray(tracks)) throw new Error('Plex returned an unexpected suggestions response.');
            suggestions = tracks;
            suggestionStatus = tracks.length ? '' : 'No suggested tracks found.';
        } catch (exception) {
            if (controller.signal.aborted) return;
            suggestionStatus = '';
            suggestionError = exception.message;
        } finally {
            if (!controller.signal.aborted) {
                searchingSuggestions = false;
                suggestionController = undefined;
            }
        }
    }

    async function addSuggestion(track) {
        if (await mutate('add', null, { track: track.id })) {
            suggestions = suggestions.filter(item => item.id !== track.id);
        }
    }

    async function move(id, after) {
        if (busy || locked) return;
        confirmation = '';
        const ok = await mutate('item', id, { action: 'move', after });
        if (ok) {
            await tick();
            list?.querySelectorAll('.drag-handle').forEach(button => {
                if (button.dataset.id === id) button.focus({ preventScroll: true });
            });
        }
    }

    function keyboard(event, id) {
        if (!['ArrowUp', 'ArrowDown'].includes(event.key)) return;
        event.preventDefault();
        if (busy || locked || dragging) return;
        const index = ids.indexOf(id);
        if (event.key === 'ArrowUp' && index > 0) move(id, ids[index - 2] ?? '');
        if (event.key === 'ArrowDown' && index < ids.length - 1) move(id, ids[index + 1]);
    }

    function confirmAction(key, kind, id, fields) {
        if (confirmation !== key) { confirmation = key; return; }
        confirmation = '';
        mutate(kind, id, fields);
    }

    function startDrag(event, id) {
        if (busy || locked || dragging || !event.isPrimary || (event.pointerType === 'mouse' && event.button !== 0)) return;
        event.preventDefault();
        dragging = id;
        const index = ids.indexOf(id);
        const originalAfter = ids[index - 1] ?? '';
        let after = originalAfter;
        let x = event.clientX, y = event.clientY, frame;
        function position() {
            const row = document.elementFromPoint(x, y)?.closest('.playlist-track');
            if (!row || row.parentElement !== list || row.dataset.id === id) { marker = ''; after = originalAfter; return; }
            const target = ids.indexOf(row.dataset.id);
            marker = row.dataset.id;
            markerBefore = y < row.getBoundingClientRect().top + row.offsetHeight / 2;
            let beforeIndex = markerBefore ? target - 1 : target;
            if (ids[beforeIndex] === id) beforeIndex--;
            after = ids[beforeIndex] ?? '';
        }
        function scroll() {
            const bounds = list.getBoundingClientRect();
            const withinList = x >= bounds.left && x <= bounds.right && y >= bounds.top && y <= bounds.bottom;
            const listDelta = withinList ? (y < bounds.top + 50 ? -12 : y > bounds.bottom - 50 ? 12 : 0) : 0;
            const canScrollList = listDelta < 0 ? list.scrollTop > 0 : listDelta > 0 && list.scrollTop + list.clientHeight < list.scrollHeight;
            if (canScrollList) {
                list.scrollTop += listDelta;
                position();
            } else {
                const delta = y < 60 ? -12 : y > window.innerHeight - 60 ? 12 : 0;
                if (delta) { window.scrollBy(0, delta); position(); }
            }
            frame = requestAnimationFrame(scroll);
        }
        function cleanup() {
            dragging = ''; marker = '';
            cancelAnimationFrame(frame);
            document.removeEventListener('pointermove', motion);
            document.removeEventListener('pointerup', drop);
            document.removeEventListener('pointercancel', cleanup);
            document.removeEventListener('pointerout', leave);
            window.removeEventListener('blur', cleanup);
        }
        function motion(e) { if (e.pointerId === event.pointerId) { x = e.clientX; y = e.clientY; position(); } }
        function leave(e) { if (e.pointerId === event.pointerId && e.pointerType === 'mouse' && !e.relatedTarget) cleanup(); }
        function drop(e) {
            if (e.pointerId !== event.pointerId) return;
            x = e.clientX; y = e.clientY; position(); cleanup();
            if (after !== originalAfter) move(id, after);
        }
        document.addEventListener('pointermove', motion);
        document.addEventListener('pointerup', drop);
        document.addEventListener('pointercancel', cleanup);
        document.addEventListener('pointerout', leave);
        window.addEventListener('blur', cleanup);
        frame = requestAnimationFrame(scroll);
    }
</script>

<div class="editor-heading">
    <div class="editor-title">
        <h2>{editor.playlist.title}</h2>
        {#if !editingTitle}
            <button type="button" class="secondary edit-title" aria-label="Edit playlist name" title="Edit playlist name" disabled={busy || locked} bind:this={editTitleButton} onclick={editTitle}><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4 20 4-.8L19 8l-3-3L5 16l-1 4ZM14.5 6.5l3 3"/></svg></button>
        {/if}
        <p>{smart ? 'Smart' : 'Regular'} playlist</p>
    </div>
    <div class="editor-actions">
        <button class="danger delete-playlist" type="button" disabled={busy || locked} aria-label={confirmation === 'delete' ? 'Confirm delete playlist' : 'Delete playlist'} title={confirmation === 'delete' ? 'Confirm delete playlist' : 'Delete playlist'} onclick={() => confirmAction('delete', 'delete', null, { confirm_delete: '1' })}>
            {#if confirmation === 'delete'}Confirm delete{:else}<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3m3 0-1 13H7L6 7m4 4v5m4-5v5"/></svg>{/if}
        </button>
        {#if confirmation === 'delete'}<button class="secondary" type="button" onclick={() => confirmation = ''} disabled={busy}>Cancel</button>{/if}
    </div>
</div>
{#if editingTitle}
    <form onsubmit={rename}>
        <label class="field" for="new-title">Playlist name</label>
        <div class="search"><input id="new-title" required maxlength="150" bind:value={newTitle} bind:this={titleInput} disabled={busy || locked}><button type="submit" disabled={busy || locked}>Rename</button><button type="button" class="secondary" disabled={busy} onclick={finishTitleEdit}>Cancel</button></div>
    </form>
{/if}
<div class="tracks-heading">
    <h3>Tracks</h3>
    {#if smart}<p>Smart playlist tracks cannot be removed or reordered here.</p>
    {:else if ids.length > 1}<p id="drag-help">Drag a handle to reorder, or focus it and use the Up and Down arrow keys.</p>{/if}
</div>
<!-- svelte-ignore a11y_no_noninteractive_tabindex (The scrollable region needs keyboard access.) -->
<div class="track-list" role="region" aria-label="Playlist tracks" tabindex="0" bind:this={list}>
    {#each editor.items as item}
        <div class="playlist playlist-track {dragging === String(item.playlistItemID) ? 'dragging' : ''} {marker === String(item.playlistItemID) ? (markerBefore ? 'drop-before' : 'drop-after') : ''}" data-id={String(item.playlistItemID ?? '')}>
            {#if !smart && ids.length > 1}
                <button type="button" class="drag-handle" data-id={String(item.playlistItemID)} aria-label={'Reorder ' + (item.title ?? 'track')} aria-describedby="drag-help" aria-keyshortcuts="ArrowUp ArrowDown" disabled={busy || locked} onkeydown={event => keyboard(event, String(item.playlistItemID))} onpointerdown={event => startDrag(event, String(item.playlistItemID))}>⠿</button>
            {/if}
            <span>{item.title ?? 'Untitled'}<small>{item.grandparentTitle ?? 'Unknown artist'} · {item.parentTitle ?? 'Unknown album'}</small></span>
            {#if !smart}
                <div class="editor-actions">
                    <button class="danger" type="button" disabled={busy || locked} aria-label={(confirmation === String(item.playlistItemID) ? 'Confirm remove ' : 'Remove ') + (item.title ?? 'track')} onclick={() => confirmAction(String(item.playlistItemID), 'item', String(item.playlistItemID), { action: 'remove', confirm_remove: '1' })}>{confirmation === String(item.playlistItemID) ? 'Confirm remove' : 'Remove'}</button>
                    {#if confirmation === String(item.playlistItemID)}<button class="secondary" type="button" onclick={() => confirmation = ''} disabled={busy}>Cancel</button>{/if}
                </div>
            {/if}
        </div>
    {:else}<p>No tracks in this playlist.</p>{/each}
</div>
{#if locked}<button class="secondary" type="button" onclick={reload} disabled={busy}>Reload playlist</button>{/if}
{#if !smart}
    <section aria-labelledby="suggested-tracks-heading">
        <div class="suggestions-heading">
            <h3 id="suggested-tracks-heading">Suggested tracks</h3>
            <p>Based on sonic and genre matches for up to 20 tracks from this playlist.</p>
            <button type="button" class="secondary" disabled={busy || locked || searchingSuggestions} onclick={generateSuggestions}><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 3 1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8L12 3ZM19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8L19 15Z"/></svg>Generate suggestions</button>
        </div>
        <p role="status" aria-live="polite">{suggestionStatus}</p>
        {#if suggestionError}<p class="notice" role="alert">{suggestionError}</p>{/if}
        {#if suggestions.length}
            <!-- svelte-ignore a11y_no_noninteractive_tabindex (The scrollable region needs keyboard access.) -->
            <div class="suggestion-list" role="region" aria-label="Suggested tracks" tabindex="0">
                {#each suggestions as track (track.id)}
                    <div class="playlist playlist-track">
                        <span>{track.title}<small>{track.artist} · {track.album}</small></span>
                        <button type="button" disabled={busy || locked} aria-label={'Add ' + track.title} onclick={() => addSuggestion(track)}>Add</button>
                    </div>
                {/each}
            </div>
        {/if}
    </section>
{/if}
