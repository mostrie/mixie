import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount, tick, unmount } from 'svelte';
import App from './App.svelte';

const playlist = { ratingKey: '90', guid: 'guid', title: 'My Mix', playlistType: 'audio', smart: false };
const first = { playlistItemID: 101, title: 'First' };
const second = { playlistItemID: 102, title: 'Second' };
const details = (items = [first, second], revision = 'old-revision') => ({ playlist, items, revision });
const response = body => ({ ok: true, redirected: false, headers: { get: () => 'application/json' }, json: async () => body });
const routes = {
    logout: '/logout', store: '/playlists', genreHistory: '/automatic-playlist-genres', seeds: '/seed-tracks', suggestions: '/seed-suggestions',
    details: '/playlists/__PLAYLIST__/details', rename: '/playlists/__PLAYLIST__/rename',
    delete: '/playlists/__PLAYLIST__/delete', item: '/playlists/__PLAYLIST__/items/__ITEM__',
    playlistSuggestions: '/playlists/__PLAYLIST__/suggestions', add: '/playlists/__PLAYLIST__/tracks',
    schedule: '/playlist-schedule', scheduleResume: '/playlist-schedule/resume',
    scheduleForget: '/playlist-schedule/__RECORD__/forget',
};
let app;

function render(overrides = {}, suggestionFetch = vi.fn().mockResolvedValue(response([]))) {
    const fetch = globalThis.fetch;
    vi.stubGlobal('fetch', (target, options) => String(target).includes('/suggestions?revision=')
        ? suggestionFetch(target, options) : fetch(target, options));
    const data = {
        libraries: [{ key: '1', title: 'Music' }], playlists: [playlist], selectedPlaylist: playlist,
        items: [first, second], revision: 'old-revision', playlistError: null, connectionError: null,
        success: null, errors: [], old: { seeds: [], seed_labels: [] }, overwriteCandidate: null, routes,
        ...overrides,
    };
    app = mount(App, { target: document.body, props: { data } });
}

async function openRename() {
    document.querySelector('[aria-label="Edit playlist name"]').click();
    await tick();
}

beforeEach(() => {
    document.head.innerHTML = '<meta name="csrf-token" content="test-csrf">';
    document.body.innerHTML = '';
    window.history.replaceState(null, '', '/');
});

afterEach(async () => {
    if (app) await unmount(app);
    app = null;
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('Svelte playlist interface', () => {
    it('opens a selected newly created playlist in the editor with its success message', async () => {
        render({ success: 'Playlist created in Plex. 2 tracks were submitted.' });
        await tick();

        expect(document.querySelector('#edit-tab').getAttribute('aria-selected')).toBe('true');
        expect(document.querySelector('#edit-panel').hidden).toBe(false);
        expect(document.querySelector('#edit-panel h2').textContent).toBe('My Mix');
        expect(document.querySelector('[aria-label="Edit playlist name"]')).not.toBeNull();
        expect(document.querySelector('.toast').textContent).toContain('Playlist created in Plex.');
    });

    it('saves selected schedule hours with the configured settings', async () => {
        const fetch = vi.fn(target => Promise.resolve(response(String(target).includes('automatic-playlist-genres')
            ? [] : { schedule: null, tracked: [], timezone: 'UTC' })));
        vi.stubGlobal('fetch', fetch);
        render();
        document.querySelector('#schedule-tab').click();
        await vi.waitFor(() => expect(document.querySelector('#schedule-library')).not.toBeNull());
        const maxGenres = document.querySelector('#schedule-max-genres');
        expect(maxGenres.value).toBe('3');
        maxGenres.value = '7';
        maxGenres.dispatchEvent(new Event('input', { bubbles: true }));
        await tick();
        const runHours = document.querySelectorAll('.schedule-hours')[0].querySelectorAll('input');
        runHours[15].click();
        document.querySelector('#schedule-panel form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await vi.waitFor(() => expect(fetch.mock.calls.some(([, options]) => options?.method === 'POST')).toBe(true));
        const body = JSON.parse(fetch.mock.calls.find(([, options]) => options?.method === 'POST')[1].body);
        expect(body).toMatchObject({ library: '1', hours: [15], track_limit: 50, max_genres: 7, max_playlists: 10 });
    });

    it('restores a saved schedule genre limit', async () => {
        const fetch = vi.fn(target => Promise.resolve(response(String(target).includes('automatic-playlist-genres')
            ? [] : { schedule: { library: '1', max_genres: 8, hours: [15] }, tracked: [], timezone: 'UTC' })));
        vi.stubGlobal('fetch', fetch);
        render();
        document.querySelector('#schedule-tab').click();
        await vi.waitFor(() => expect(document.querySelector('#schedule-max-genres')?.value).toBe('8'));
    });

    it('shows shared recent genre history in automatic and schedule sections', async () => {
        const history = [{ id: 1, genre: 'Jazz', playlist_title: 'Recent Mix', created_at: '2026-12-26 15:00:00' }];
        const fetch = vi.fn(target => Promise.resolve(response(String(target).includes('automatic-playlist-genres')
            ? history : { schedule: null, tracked: [], timezone: 'UTC' })));
        vi.stubGlobal('fetch', fetch);
        render();
        document.querySelector('#automatic-tab').click();
        await vi.waitFor(() => expect(document.querySelector('#automatic-panel tbody')?.textContent).toContain('Jazz'));
        expect(document.querySelector('#automatic-panel tbody').textContent).toContain('Recent Mix');

        document.querySelector('#schedule-tab').click();
        await vi.waitFor(() => expect(document.querySelector('#schedule-panel tbody')?.textContent).toContain('Jazz'));
        expect(fetch.mock.calls.filter(([url]) => url === '/automatic-playlist-genres')).toHaveLength(2);
    });

    it('reports an error when genre history cannot be loaded', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ...response({}), ok: false }));
        render();
        document.querySelector('#automatic-tab').click();
        await vi.waitFor(() => expect(document.querySelector('#automatic-panel [role="alert"]')?.textContent)
            .toContain('Could not load automatic playlist genre history.'));
    });

    it('explains that automatic playlist names are generated from the selected genres', async () => {
        render();
        await tick();
        expect(document.querySelector('#automatic-panel').textContent).toContain('name is generated from the selected genres');
        expect(document.querySelector('#automatic-title')).toBeNull();
    });

    it('restores the automatic creation form and its overwrite confirmation after an error', async () => {
        render({
            old: { form_context: 'automatic', title: 'Recent mix', library: '1', limit: 25, max_genres: 7, sonic_distance: '0.35' },
            overwriteCandidate: { ratingKey: '90', guid: 'guid', title: 'Recent mix', automatic_key: 'confirmation-key' },
        });
        await tick();

        expect(document.querySelector('#automatic-panel').hidden).toBe(false);
        expect(document.querySelector('#automatic-title').value).toBe('Recent mix');
        expect(document.querySelector('#automatic-limit').value).toBe('25');
        expect(document.querySelector('#automatic-max-genres').value).toBe('7');
        expect(document.querySelector('#automatic-distance').value).toBe('0.35');
        expect(document.querySelector('#automatic-panel [name="overwrite_id"]').value).toBe('90');
        expect(document.querySelector('#automatic-panel [name="automatic_key"]').value).toBe('confirmation-key');
        expect(document.querySelector('#create-panel [name="overwrite_id"]')).toBeNull();
        document.querySelector('#automatic-tab').dispatchEvent(new KeyboardEvent('keydown', { key: 'Home', bubbles: true }));
        await tick();
        expect(document.activeElement.id).toBe('search-tab');
    });

    it('opens the compact navigation and closes it after selecting a section or pressing Escape', async () => {
        render();
        await tick();

        const toggle = document.querySelector('.menu-toggle');
        const navigation = document.querySelector('#navigation');
        toggle.click();
        await tick();
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect(navigation.classList.contains('open')).toBe(true);

        document.querySelector('#create-tab').click();
        await tick();
        expect(document.querySelector('#create-tab').getAttribute('aria-selected')).toBe('true');
        expect(document.querySelector('#create-panel').hidden).toBe(false);
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(toggle);

        toggle.click();
        await tick();
        document.querySelector('#create-tab').focus();
        document.querySelector('#create-tab').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await tick();
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(toggle);
    });

    it('dismisses the account menu on outside interaction or Escape', async () => {
        render();
        await tick();

        const menu = document.querySelector('.user-menu');
        const summary = menu.querySelector('summary');
        menu.open = true;
        menu.querySelector('form').dispatchEvent(new MouseEvent('pointerdown', { bubbles: true }));
        expect(menu.open).toBe(true);

        document.querySelector('#edit-tab').dispatchEvent(new MouseEvent('pointerdown', { bubbles: true }));
        expect(menu.open).toBe(false);

        menu.open = true;
        menu.querySelector('button').focus();
        menu.querySelector('button').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        expect(menu.open).toBe(false);
        expect(document.activeElement).toBe(summary);
    });

    it('reorders without navigation and uses the refreshed revision for the next move', async () => {
        const fetch = vi.fn()
            .mockResolvedValueOnce(response({ message: 'Playlist updated in Plex.' }))
            .mockResolvedValueOnce(response(details([second, first], 'new-revision')))
            .mockResolvedValueOnce(response({ message: 'Playlist updated in Plex.' }))
            .mockResolvedValueOnce(response(details([first, second], 'third-revision')));
        vi.stubGlobal('fetch', fetch);
        render();
        await tick();

        document.querySelector('[data-id="101"].drag-handle').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
        await vi.waitFor(() => expect(document.querySelector('.playlist-track').dataset.id).toBe('102'));
        expect(fetch.mock.calls[0][0]).toBe('/playlists/90/items/101');
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toMatchObject({ action: 'move', after: '102', revision: 'old-revision' });
        expect(window.location.pathname).toBe('/');

        document.querySelector('[data-id="101"].drag-handle').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true }));
        await vi.waitFor(() => expect(document.querySelector('.playlist-track').dataset.id).toBe('101'));
        expect(JSON.parse(fetch.mock.calls[2][1].body)).toMatchObject({ action: 'move', after: '', revision: 'new-revision' });
    });

    it('reorders tracks using pointer drag and drop', async () => {
        const fetch = vi.fn()
            .mockResolvedValueOnce(response({ message: 'Playlist updated in Plex.' }))
            .mockResolvedValueOnce(response(details([second, first], 'new-revision')));
        vi.stubGlobal('fetch', fetch);
        vi.stubGlobal('requestAnimationFrame', () => 1);
        vi.stubGlobal('cancelAnimationFrame', () => {});
        render();
        await tick();

        const target = document.querySelector('.playlist-track[data-id="102"]');
        const elementFromPoint = vi.fn(() => target);
        Object.defineProperty(document, 'elementFromPoint', { configurable: true, value: elementFromPoint });
        const pointer = type => Object.assign(new MouseEvent(type, { bubbles: true, clientY: 10 }), {
            pointerId: 1, pointerType: 'mouse', isPrimary: true,
        });
        document.querySelector('[data-id="101"].drag-handle').dispatchEvent(pointer('pointerdown'));
        document.dispatchEvent(pointer('pointermove'));
        document.dispatchEvent(pointer('pointerup'));
        delete document.elementFromPoint;

        await vi.waitFor(() => expect(document.querySelector('.playlist-track').dataset.id).toBe('102'));
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toMatchObject({ action: 'move', after: '102', revision: 'old-revision' });
        expect(window.location.pathname).toBe('/');
    });

    it('scrolls the track list when dragging near its edge', async () => {
        let frame;
        vi.stubGlobal('requestAnimationFrame', callback => { frame = callback; return 1; });
        vi.stubGlobal('cancelAnimationFrame', () => {});
        render();
        await tick();

        const list = document.querySelector('.track-list');
        list.getBoundingClientRect = () => ({ left: 0, right: 400, top: 100, bottom: 300 });
        Object.defineProperties(list, { clientHeight: { value: 200 }, scrollHeight: { value: 800 } });
        Object.defineProperty(document, 'elementFromPoint', { configurable: true, value: () => document.querySelector('.playlist-track[data-id="102"]') });
        const pointer = type => Object.assign(new MouseEvent(type, { bubbles: true, clientX: 100, clientY: 290 }), {
            pointerId: 1, pointerType: 'mouse', isPrimary: true,
        });
        document.querySelector('[data-id="101"].drag-handle').dispatchEvent(pointer('pointerdown'));
        frame();
        expect(list.scrollTop).toBe(12);
        document.dispatchEvent(pointer('pointercancel'));
        delete document.elementFromPoint;
    });

    it('keeps smart playlist tracks read-only', async () => {
        const suggestions = vi.fn();
        render({ selectedPlaylist: { ...playlist, smart: '1' } }, suggestions);
        await tick();
        expect(document.body.textContent).toContain('Smart playlist tracks cannot be removed or reordered here.');
        expect(document.querySelector('.drag-handle')).toBeNull();
        expect(document.querySelector('[aria-label="Remove First"]')).toBeNull();
        expect(document.querySelector('#suggested-tracks-heading')).toBeNull();
        expect(suggestions).not.toHaveBeenCalled();
    });

    it('generates suggestions only on request and adds tracks using the current revision', async () => {
        const suggestions = vi.fn()
            .mockResolvedValueOnce(response([
                { id: '44', title: 'Suggested', artist: 'Artist', album: 'Album' },
                { id: '45', title: 'Another', artist: 'Artist', album: 'Album' },
            ]))
            .mockResolvedValue(response([]));
        const fetch = vi.fn()
            .mockResolvedValueOnce(response({ message: 'Track added to the playlist in Plex.' }))
            .mockResolvedValueOnce(response(details([first, second, { playlistItemID: 103, title: 'Suggested' }], 'new-revision')));
        vi.stubGlobal('fetch', fetch);
        render({}, suggestions);
        await tick();

        expect(suggestions).not.toHaveBeenCalled();
        document.querySelector('#search-tab').click();
        document.querySelector('#edit-tab').click();
        await tick();
        expect(suggestions).not.toHaveBeenCalled();
        [...document.querySelectorAll('button')].find(button => button.textContent === 'Generate suggestions').click();
        await vi.waitFor(() => expect(document.querySelector('[aria-label="Add Suggested"]')).not.toBeNull());
        const suggestionList = document.querySelector('.suggestion-list[role="region"]');
        expect(suggestionList.getAttribute('tabindex')).toBe('0');
        expect(suggestionList.querySelector('[aria-label="Add Suggested"]')).not.toBeNull();
        expect(new URL(suggestions.mock.calls[0][0], 'http://localhost').searchParams.get('revision')).toBe('old-revision');
        document.querySelector('[aria-label="Add Suggested"]').click();
        await vi.waitFor(() => expect(document.querySelectorAll('.playlist-track[data-id]')).toHaveLength(3));
        expect(fetch.mock.calls[0][0]).toBe('/playlists/90/tracks');
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toMatchObject({ guid: 'guid', title: 'My Mix', revision: 'old-revision', track: '44' });
        expect(suggestions).toHaveBeenCalledTimes(1);
        expect(document.querySelector('[aria-label="Add Another"]')).not.toBeNull();
        expect(document.querySelector('[aria-label="Add Suggested"]')).toBeNull();
        [...document.querySelectorAll('button')].find(button => button.textContent === 'Generate suggestions').click();
        await vi.waitFor(() => expect(suggestions).toHaveBeenCalledTimes(2));
        expect(new URL(suggestions.mock.calls[1][0], 'http://localhost').searchParams.get('revision')).toBe('new-revision');
    });

    it('reports suggestion errors and allows retrying', async () => {
        const suggestions = vi.fn().mockRejectedValueOnce(new Error('Suggestions unavailable'))
            .mockResolvedValueOnce(response([{ id: '44', title: 'Suggested', artist: 'Artist', album: 'Album' }]));
        render({}, suggestions);
        await tick();

        [...document.querySelectorAll('button')].find(button => button.textContent === 'Generate suggestions').click();
        await vi.waitFor(() => expect(document.body.textContent).toContain('Suggestions unavailable'));
        [...document.querySelectorAll('button')].find(button => button.textContent === 'Generate suggestions').click();
        await vi.waitFor(() => expect(document.querySelector('[aria-label="Add Suggested"]')).not.toBeNull());
    });

    it('ignores suggestions from an earlier playlist revision', async () => {
        let finishOld;
        const suggestions = vi.fn()
            .mockImplementationOnce(() => new Promise(resolve => { finishOld = resolve; }))
            .mockResolvedValueOnce(response([{ id: '45', title: 'Current', artist: 'Artist', album: 'Album' }]));
        const fetch = vi.fn()
            .mockResolvedValueOnce(response({ message: 'Playlist updated in Plex.' }))
            .mockResolvedValueOnce(response(details([second, first], 'new-revision')));
        vi.stubGlobal('fetch', fetch);
        render({}, suggestions);
        await tick();
        const generate = [...document.querySelectorAll('button')].find(button => button.textContent === 'Generate suggestions');
        generate.click();
        await vi.waitFor(() => expect(generate.disabled).toBe(true));

        document.querySelector('[data-id="101"].drag-handle').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
        await vi.waitFor(() => expect(document.querySelector('.playlist-track').dataset.id).toBe('102'));
        expect(suggestions).toHaveBeenCalledTimes(1);
        expect(generate.disabled).toBe(false);
        generate.click();
        await vi.waitFor(() => expect(document.querySelector('[aria-label="Add Current"]')).not.toBeNull());
        finishOld(response([{ id: '44', title: 'Stale', artist: 'Artist', album: 'Album' }]));
        await tick();
        expect(document.querySelector('[aria-label="Add Stale"]')).toBeNull();
        expect(document.querySelector('[aria-label="Add Current"]')).not.toBeNull();
    });

    it('locks editing after an uncertain write until the playlist is reloaded', async () => {
        const fetch = vi.fn().mockRejectedValueOnce(new Error('Network interrupted')).mockResolvedValueOnce(response(details()));
        vi.stubGlobal('fetch', fetch);
        render();
        await tick();

        document.querySelector('[data-id="101"].drag-handle').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
        await vi.waitFor(() => expect(document.body.textContent).toContain('Network interrupted'));
        expect(document.querySelector('[data-id="101"].drag-handle').disabled).toBe(true);
        expect(fetch).toHaveBeenCalledTimes(1);
        [...document.querySelectorAll('button')].find(button => button.textContent === 'Reload playlist').click();
        await vi.waitFor(() => expect(document.querySelector('[data-id="101"].drag-handle').disabled).toBe(false));
    });

    it('shows update progress and the result in a dismissible overlay across tabs', async () => {
        let finishUpdate;
        const fetch = vi.fn()
            .mockImplementationOnce(() => new Promise(resolve => { finishUpdate = resolve; }))
            .mockResolvedValueOnce(response(details()));
        vi.stubGlobal('fetch', fetch);
        render();
        await tick();

        await openRename();
        document.querySelector('#new-title').form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await tick();
        const toast = document.querySelector('.toast');
        expect(toast.hidden).toBe(false);
        expect(toast.querySelector('[role="status"]').textContent).toContain('Updating Plex');
        expect(toast.querySelector('[aria-label="Dismiss notification"]')).toBeNull();

        document.querySelector('#search-tab').click();
        finishUpdate(response({ message: 'Playlist renamed in Plex.' }));
        await vi.waitFor(() => expect(toast.textContent).toContain('Playlist renamed in Plex.'));
        expect(toast.hidden).toBe(false);
        toast.querySelector('[aria-label="Dismiss notification"]').click();
        await tick();
        expect(toast.hidden).toBe(true);
    });

    it('shows uncertain update errors and a reload action in the overlay', async () => {
        const fetch = vi.fn().mockRejectedValueOnce(new Error('Network interrupted')).mockResolvedValueOnce(response(details()));
        vi.stubGlobal('fetch', fetch);
        render();
        await tick();

        await openRename();
        document.querySelector('#new-title').form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        const toast = document.querySelector('.toast');
        await vi.waitFor(() => expect(toast.querySelector('[role="alert"]').textContent).toContain('Network interrupted'));
        expect(toast.hidden).toBe(false);
        [...toast.querySelectorAll('button')].find(button => button.textContent === 'Reload playlist').click();
        await vi.waitFor(() => expect(document.querySelector('[aria-label="Edit playlist name"]').disabled).toBe(false));
        expect(toast.hidden).toBe(true);
    });

    it('requires two clicks to delete and updates the list without navigation', async () => {
        const fetch = vi.fn().mockResolvedValue(response({ message: 'Playlist deleted from Plex.' }));
        vi.stubGlobal('fetch', fetch);
        render();
        await tick();

        const button = document.querySelector('[aria-label="Delete playlist"]');
        expect(button.closest('.editor-heading')).not.toBeNull();
        button.click();
        await tick();
        expect(button.textContent).toBe('Confirm delete');
        expect(fetch).not.toHaveBeenCalled();
        button.click();
        await vi.waitFor(() => expect(document.querySelector('#search-tab').getAttribute('aria-selected')).toBe('true'));
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toMatchObject({ confirm_delete: '1', guid: 'guid' });
        expect(document.querySelector('.playlist-link')).toBeNull();
    });

    it('selects and renames a playlist without leaving the page', async () => {
        const renamed = { ...playlist, title: 'Renamed' };
        const fetch = vi.fn()
            .mockResolvedValueOnce(response(details()))
            .mockResolvedValueOnce(response({ message: 'Playlist renamed in Plex.' }))
            .mockResolvedValueOnce(response({ ...details(), playlist: renamed }));
        vi.stubGlobal('fetch', fetch);
        render({ selectedPlaylist: null, items: [], revision: null });
        await tick();

        document.querySelector('.playlist-link').click();
        await vi.waitFor(() => expect(document.querySelector('[aria-label="Edit playlist name"]')).not.toBeNull());
        expect(document.querySelector('.editor-title h2').textContent).toBe('My Mix');
        expect(document.querySelector('#new-title')).toBeNull();
        await openRename();
        const input = document.querySelector('#new-title');
        expect(document.activeElement).toBe(input);
        input.value = 'Renamed';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        document.querySelector('#new-title').form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await vi.waitFor(() => expect(document.body.textContent).toContain('Playlist renamed in Plex.'));
        expect(JSON.parse(fetch.mock.calls[1][1].body)).toMatchObject({ guid: 'guid', title: 'My Mix', new_title: 'Renamed' });
        expect(document.querySelector('.playlist-link').textContent).toBe('Renamed');
        await vi.waitFor(() => expect(document.querySelector('#new-title')).toBeNull());
        expect(document.querySelector('.editor-title h2').textContent).toBe('Renamed');
        await vi.waitFor(() => expect(document.activeElement).toBe(document.querySelector('[aria-label="Edit playlist name"]')));
        expect(window.location.pathname).toBe('/');
    });

    it('discards an unsaved playlist name when editing is cancelled', async () => {
        const fetch = vi.fn();
        vi.stubGlobal('fetch', fetch);
        render();
        await tick();
        await openRename();
        const input = document.querySelector('#new-title');
        input.value = 'Unsaved';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        [...input.form.querySelectorAll('button')].find(button => button.textContent === 'Cancel').click();
        await tick();
        expect(document.querySelector('.editor-title h2').textContent).toBe('My Mix');
        await vi.waitFor(() => expect(document.activeElement).toBe(document.querySelector('[aria-label="Edit playlist name"]')));
        await openRename();
        expect(document.querySelector('#new-title').value).toBe('My Mix');
        expect(fetch).not.toHaveBeenCalled();
    });

    it('clears a pending delete confirmation when the playlist is renamed', async () => {
        const fetch = vi.fn()
            .mockResolvedValueOnce(response({ message: 'Playlist renamed in Plex.' }))
            .mockResolvedValueOnce(response(details()));
        vi.stubGlobal('fetch', fetch);
        render();
        await tick();

        const deleteButton = document.querySelector('[aria-label="Delete playlist"]');
        deleteButton.click();
        await tick();
        await openRename();
        document.querySelector('#new-title').form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await vi.waitFor(() => expect(document.body.textContent).toContain('Playlist renamed in Plex.'));
        expect(deleteButton.getAttribute('aria-label')).toBe('Delete playlist');
        deleteButton.click();
        await tick();
        expect(deleteButton.textContent).toBe('Confirm delete');
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it('confirms track removal before submitting it in place', async () => {
        const fetch = vi.fn()
            .mockResolvedValueOnce(response({ message: 'Playlist updated in Plex.' }))
            .mockResolvedValueOnce(response(details([second], 'new-revision')));
        vi.stubGlobal('fetch', fetch);
        render();
        await tick();

        const button = document.querySelector('[aria-label="Remove First"]');
        button.click();
        await tick();
        expect(button.textContent).toBe('Confirm remove');
        expect(fetch).not.toHaveBeenCalled();
        button.click();
        await vi.waitFor(() => expect(document.querySelectorAll('.playlist-track')).toHaveLength(1));
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toMatchObject({ action: 'remove', confirm_remove: '1', revision: 'old-revision' });
        expect(document.querySelector('.playlist-track').dataset.id).toBe('102');
    });

    it('uses the newly selected sonic distance for suggestions', async () => {
        const fetch = vi.fn().mockResolvedValue(response([]));
        vi.stubGlobal('fetch', fetch);
        render({ old: { form_context: 'create', seeds: ['42'], seed_labels: ['Song'] } });
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
        const select = document.querySelector('#sonic-distance');
        select.value = '0.25';
        select.dispatchEvent(new Event('change', { bubbles: true }));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
        expect(new URL(fetch.mock.calls[1][0], 'http://localhost').searchParams.get('sonic_distance')).toBe('0.25');
    });
});
