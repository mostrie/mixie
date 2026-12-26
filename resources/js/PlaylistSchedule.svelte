<script>
    import { onMount } from 'svelte';
    import GenreHistory from './GenreHistory.svelte';
    let { data } = $props();
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const hoursOfDay = Array.from({ length: 24 }, (_, hour) => hour);
    let schedule = $state(null), tracked = $state([]), timezone = $state(''), loading = $state(true);
    let enabled = $state(false), library = $state(''), limit = $state(50), maxGenres = $state(3), distance = $state('0.5');
    let hours = $state([]), max = $state(10);
    let pending = $state(false), status = $state(''), error = $state(''), busy = $state(false);
    let confirmed = $state(false), forgetConfirmed = $state({});

    function update(result) {
        schedule = result.schedule;
        tracked = result.tracked;
        timezone = result.timezone;
        enabled = schedule?.enabled ?? false;
        library = String(schedule?.library ?? data.libraries[0]?.key ?? '');
        limit = schedule?.track_limit ?? 50;
        maxGenres = schedule?.max_genres ?? 3;
        distance = schedule?.sonic_distance ?? '0.5';
        hours = schedule?.hours ?? [];
        max = schedule?.max_playlists ?? 10;
        pending = schedule?.pending ?? false;
        status = schedule?.status ?? '';
        confirmed = false;
        forgetConfirmed = {};
    }

    async function request(url, body) {
        const response = await fetch(url, {
            cache: 'no-store',
            ...(body ? { method: 'POST', body: JSON.stringify(body) } : {}),
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
        });
        if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
            throw new Error('Your session may have expired. Reload and sign in again.');
        }
        const result = await response.json();
        if (!response.ok) throw new Error(result.errors ? Object.values(result.errors).flat().join(' ') : (result.message || 'Scheduler request failed.'));
        return result;
    }

    onMount(async () => {
        try { update(await request(data.routes.schedule)); }
        catch (exception) { error = exception.message; }
        finally { loading = false; }
    });

    async function submit(url, body) {
        if (busy) return;
        busy = true; error = '';
        try { update(await request(url, body)); }
        catch (exception) { error = exception.message; }
        finally { busy = false; }
    }
</script>

<h2>Automatic playlist schedule</h2>
{#if loading}<p role="status">Loading schedule...</p>
{:else}
    {#if error}<div class="notice" role="alert">{error}</div>{/if}
    {#if status}<p role="status">{status}</p>{/if}
    {#if pending}
        <div class="notice">
            <p>Generation is in progress or stopped after an error. Check Plex and the application logs before resuming: a playlist may have been created or deleted even if Mixie could not confirm it.</p>
            <label class="choice"><input type="checkbox" bind:checked={confirmed}> I checked Plex and resolved any uncertain changes.</label>
            <button type="button" disabled={!confirmed || busy} onclick={() => submit(data.routes.scheduleResume, { confirmed: true })}>Resume scheduling</button>
        </div>
    {/if}
    <p>Times use {timezone}. Selected hours run once daily; all other hours are excluded. Only tracked scheduled playlists are replaced, oldest first.</p>
    <form onsubmit={event => { event.preventDefault(); submit(data.routes.schedule, { enabled, library, track_limit: Number(limit), max_genres: Number(maxGenres), sonic_distance: distance, hours, max_playlists: Number(max) }); }}>
        <fieldset disabled={busy || pending}>
            <label class="choice"><input type="checkbox" bind:checked={enabled}> Enable schedule</label>
            <label class="field" for="schedule-library">Music library</label>
            <select id="schedule-library" required bind:value={library}>
                <option value="" disabled>Select a library</option>
                {#each data.libraries as item}<option value={String(item.key)}>{item.title}</option>{/each}
            </select>
            <label class="field" for="schedule-limit">Maximum tracks</label>
            <input id="schedule-limit" type="number" min="1" max="500" required bind:value={limit}>
            <label class="field" for="schedule-max-genres">Maximum matching genres</label>
            <input id="schedule-max-genres" type="number" min="1" max="10" required bind:value={maxGenres}>
            <p>Sonic matches may have other genre tags.</p>
            <label class="field" for="schedule-distance">Maximum sonic distance</label>
            <select id="schedule-distance" bind:value={distance}>
                <option value="0.25">0.25 - closest</option><option value="0.35">0.35 - close</option>
                <option value="0.5">0.50 - broader</option><option value="1.0">1.00 - widest</option>
            </select>
            <label class="field" for="schedule-max">Maximum scheduled playlists</label>
            <input id="schedule-max" type="number" min="1" max="500" required bind:value={max}>
            <fieldset class="schedule-hours"><legend>Run at these hours</legend>
                {#each hoursOfDay as hour}<label class="choice"><input type="checkbox" value={hour} bind:group={hours}> {String(hour).padStart(2, '0')}:00</label>{/each}
            </fieldset>
            <button class="submit" type="submit">Save schedule</button>
        </fieldset>
    </form>
    <h3>Tracked scheduled playlists ({tracked.length})</h3>
    {#each tracked as item (item.id)}
        <div class="playlist">
            <strong>{item.title}</strong><small>Plex ID: {item.plex_id}</small>
            {#if pending}
                <label class="choice"><input type="checkbox" bind:checked={forgetConfirmed[item.id]}> I verified this playlist was removed or should no longer be managed.</label>
                <button type="button" disabled={!forgetConfirmed[item.id] || busy} onclick={() => submit(data.routes.scheduleForget.replace('__RECORD__', item.id), { confirmed: true })}>Stop tracking</button>
            {/if}
        </div>
    {/each}
    <GenreHistory url={data.routes.genreHistory} />
{/if}
