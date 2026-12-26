<script>
    import Builder from './Builder.svelte';
    import AutomaticBuilder from './AutomaticBuilder.svelte';
    import PlaylistEditor from './PlaylistEditor.svelte';
    import PlaylistSchedule from './PlaylistSchedule.svelte';
    import GenreHistory from './GenreHistory.svelte';
    import { untrack } from 'svelte';
    let { data } = $props();
    const initial = untrack(() => data);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    let playlists = $state(initial.playlists);
    let editor = $state(initial.selectedPlaylist ? { playlist: initial.selectedPlaylist, items: initial.items, revision: initial.revision } : null);
    let active = $state(initial.old.form_context === 'automatic' ? 'automatic' : (initial.old.form_context === 'create' || initial.old.seeds?.length ? 'create' : (initial.selectedPlaylist || initial.playlistError ? 'edit' : 'search')));
    let search = $state(''), busy = $state(false), loading = $state(false), locked = $state(false);
    let message = $state(initial.success ?? ''), error = $state(initial.playlistError ?? ''), selectRequest = 0;
    let userMenu, navigation, menuToggle;
    let menuOpen = $state(false);
    let filtered = $derived(playlists.filter(playlist => (playlist.title ?? 'Untitled').toLocaleLowerCase().includes(search.trim().toLocaleLowerCase())));

    function closeNavigation() {
        menuOpen = false;
        if (userMenu) userMenu.open = false;
    }

    function dismissUserMenu(event) {
        if (userMenu?.open && !userMenu.contains(event.target)) userMenu.open = false;
        if (menuOpen && !navigation?.contains(event.target) && !menuToggle?.contains(event.target)) closeNavigation();
    }

    function userMenuKey(event) {
        if (event.key === 'Escape' && userMenu?.open && userMenu.contains(event.target)) {
            userMenu.open = false;
            userMenu.querySelector('summary').focus();
        } else if (event.key === 'Escape' && menuOpen && (navigation?.contains(event.target) || menuToggle?.contains(event.target))) {
            closeNavigation();
            menuToggle?.focus();
        }
    }

    function selectTab(id) {
        active = id;
        if (menuOpen) {
            closeNavigation();
            menuToggle?.focus();
        }
    }

    function url(template, playlist, item = '') {
        return template.replace('__PLAYLIST__', encodeURIComponent(playlist)).replace('__ITEM__', encodeURIComponent(item));
    }

    async function request(target, options = {}) {
        const response = await fetch(target, { cache: 'no-store', ...options, headers: { Accept: 'application/json', ...options.headers } });
        if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
            throw new Error('Your session may have expired. Reload and sign in again.');
        }
        const body = await response.json();
        if (!response.ok) throw new Error(body.message || 'Plex request failed. Check Plex before retrying.');
        return body;
    }

    function setLocation(id) {
        const current = new URL(window.location.href);
        if (id) current.searchParams.set('playlist', id);
        else current.searchParams.delete('playlist');
        current.searchParams.delete('focus_item');
        window.history.replaceState(null, '', current);
    }

    async function selectPlaylist(id) {
        if (busy) return;
        const current = ++selectRequest;
        loading = true; error = ''; message = '';
        active = 'edit';
        try {
            const result = await request(url(data.routes.details, id));
            if (current !== selectRequest) return;
            editor = result; locked = false; setLocation(id);
        } catch (exception) {
            if (current !== selectRequest) return;
            editor = null; error = exception.message;
        } finally {
            if (current === selectRequest) loading = false;
        }
    }

    async function mutate(kind, item, fields) {
        if (busy || loading || locked || !editor) return false;
        busy = true; error = ''; message = '';
        const id = String(editor.playlist.ratingKey);
        const identity = { guid: editor.playlist.guid, title: editor.playlist.title, ...fields };
        if (kind === 'item' || kind === 'add') identity.revision = editor.revision;
        try {
            const result = await request(url(data.routes[kind], id, item), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify(identity),
            });
            if (kind === 'delete') {
                playlists = playlists.filter(playlist => String(playlist.ratingKey) !== id);
                editor = null; active = 'search'; setLocation(null);
                message = result.message;
                return true;
            }
            try {
                editor = await request(url(data.routes.details, id));
                playlists = playlists.map(playlist => String(playlist.ratingKey) === id ? { ...playlist, ...editor.playlist } : playlist);
                message = result.message;
                return true;
            } catch (exception) {
                locked = true;
                error = 'The change was submitted, but the updated playlist could not be loaded. Reload it before making another change.';
                return false;
            }
        } catch (exception) {
            locked = true;
            error = exception.message + ' Reload the playlist and check Plex before retrying.';
            return false;
        } finally {
            busy = false;
        }
    }

    function loadPlaylistSuggestions(id, revision, signal) {
        return request(url(data.routes.playlistSuggestions, id) + '?' + new URLSearchParams({ revision }), { signal });
    }

    function tabKey(event, index) {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const names = ['search', 'edit', 'create', 'automatic', 'schedule'];
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? names.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + names.length) % names.length;
        active = names[next];
        document.getElementById(names[next] + '-tab').focus();
    }
</script>

<svelte:document onpointerdown={dismissUserMenu} onkeydown={userMenuKey} />

<main>
    <header class="topbar">
        <div class="brand" aria-label="Mixie">
            <span class="brand-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18V5l10-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="16" cy="16" r="3"/></svg>
            </span>
            <h1>Mixie</h1>
        </div>
        <button class="menu-toggle" type="button" bind:this={menuToggle} aria-label={menuOpen ? 'Close navigation' : 'Open navigation'} aria-expanded={menuOpen} aria-controls="navigation" onclick={() => menuOpen ? closeNavigation() : menuOpen = true}>
            {#if menuOpen}
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M5 5l14 14M19 5L5 19"/></svg>
            {:else}
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
            {/if}
        </button>
        <div class="navigation {menuOpen ? 'open' : ''}" id="navigation" bind:this={navigation}>
            <div class="tabs" role="tablist" aria-label="Playlist sections">
                {#each [{id: 'search', label: 'Search playlists'}, {id: 'edit', label: 'View and edit'}, {id: 'create', label: 'Create playlist'}, {id: 'automatic', label: 'Automatic playlist'}, {id: 'schedule', label: 'Schedule'}] as tab, index}
                    <button type="button" role="tab" id={tab.id + '-tab'} aria-controls={tab.id + '-panel'} aria-selected={active === tab.id} tabindex={active === tab.id ? 0 : -1} onclick={() => selectTab(tab.id)} onkeydown={event => tabKey(event, index)}>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            {#if tab.id === 'search'}<circle cx="11" cy="11" r="7"/><path d="m16 16 4 4"/>
                            {:else if tab.id === 'edit'}<path d="M4 6h10M4 12h8M4 18h6M16 17l4-4 2 2-4 4-3 1z"/>
                            {:else}<path d="M12 5v14M5 12h14"/>{/if}
                        </svg>
                        {tab.label}
                    </button>
                {/each}
            </div>
            <details class="user-menu" bind:this={userMenu}>
                <summary aria-label="User menu">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>
                    Account
                    <svg class="chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg>
                </summary>
                <form method="post" action={data.routes.logout}>
                    <input type="hidden" name="_token" value={csrf}>
                    <button type="submit"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 17v3H4V4h6v3M14 8l4 4-4 4M8 12h10"/></svg>Sign out</button>
                </form>
            </details>
        </div>
    </header>
    {#if data.connectionError}<div class="notice" role="alert">{data.connectionError}</div>{/if}
    {#if data.errors.length}<div class="notice" role="alert"><ul>{#each data.errors as item}<li>{item}</li>{/each}</ul></div>{/if}
    <div class="panel" id="search-panel" role="tabpanel" aria-labelledby="search-tab" tabindex="0" hidden={active !== 'search'}>
        <h2>Search and select playlists</h2><p>Audio playlists for the connected Plex account.</p>
        <label class="field" for="playlist-search">Search playlist names</label><input id="playlist-search" type="search" placeholder="Search playlists" bind:value={search}>
        <p role="status" aria-live="polite">{search.trim() ? `${filtered.length} ${filtered.length === 1 ? 'playlist' : 'playlists'} found.` : ''}</p>
        {#each filtered as playlist}
            <div class="playlist">
                {#if /^\d+$/.test(String(playlist.ratingKey ?? ''))}<strong><button class="playlist-link" type="button" disabled={busy} onclick={() => selectPlaylist(String(playlist.ratingKey))}>{playlist.title ?? 'Untitled'}</button></strong>
                {:else}<strong>{playlist.title ?? 'Untitled'}</strong>{/if}
                <small>{playlist.smart === true || playlist.smart === 1 || playlist.smart === '1' ? 'Smart' : 'Regular'}{#if playlist.leafCount != null} · {playlist.leafCount} tracks{/if}</small>
            </div>
        {:else}{#if !data.connectionError}<p>No audio playlists found.</p>{/if}{/each}
    </div>
    <div class="panel" id="edit-panel" role="tabpanel" aria-labelledby="edit-tab" tabindex="0" hidden={active !== 'edit'}>
        {#if loading}<p role="status">Loading playlist...</p>
        {:else if editor}
            {#key editor.playlist.guid}<PlaylistEditor {editor} {busy} {locked} {mutate} {loadPlaylistSuggestions} active={active === 'edit'} reload={() => selectPlaylist(String(editor.playlist.ratingKey))} />{/key}
        {:else}<h2>View and edit playlist</h2>{#if !error}<p>Select a playlist in the search tab to view and edit it.</p>{/if}{/if}
    </div>
    <div class="panel" id="create-panel" role="tabpanel" aria-labelledby="create-tab" tabindex="0" hidden={active !== 'create'}><Builder {data} /></div>
    <div class="panel" id="automatic-panel" role="tabpanel" aria-labelledby="automatic-tab" tabindex="0" hidden={active !== 'automatic'}><AutomaticBuilder {data} />{#if active === 'automatic'}<GenreHistory url={data.routes.genreHistory} />{/if}</div>
    <div class="panel" id="schedule-panel" role="tabpanel" aria-labelledby="schedule-tab" tabindex="0" hidden={active !== 'schedule'}>{#if active === 'schedule'}<PlaylistSchedule {data} />{/if}</div>
</main>

<div class="toast {(!busy && !error) ? 'success' : ''}" hidden={!busy && !message && !error}>
    <div class="toast-content">
        <div role="status" aria-live="polite" aria-atomic="true">{busy ? 'Updating Plex. If interrupted, check Plex before retrying.' : message}</div>
        <div role="alert" aria-atomic="true">{error}</div>
    </div>
    {#if locked && editor}<button class="secondary" type="button" onclick={() => selectPlaylist(String(editor.playlist.ratingKey))} disabled={loading}>Reload playlist</button>{/if}
    {#if !busy}<button class="secondary" type="button" aria-label="Dismiss notification" onclick={() => { message = ''; error = ''; }}>Dismiss</button>{/if}
</div>
