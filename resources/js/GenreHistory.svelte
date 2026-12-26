<script>
    import { onMount } from 'svelte';
    let { url } = $props();
    let genres = $state([]), loading = $state(true), error = $state('');

    onMount(() => {
        const controller = new AbortController();
        async function load() {
            try {
                const response = await fetch(url, { cache: 'no-store', headers: { Accept: 'application/json' }, signal: controller.signal });
                if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                    throw new Error('Your session may have expired. Reload and sign in again.');
                }
                if (!response.ok) throw new Error('Could not load automatic playlist genre history.');
                const result = await response.json();
                if (!Array.isArray(result)) throw new Error('Invalid automatic playlist genre history.');
                genres = result;
            } catch (exception) {
                if (!controller.signal.aborted) error = exception.message;
            } finally {
                if (!controller.signal.aborted) loading = false;
            }
        }
        load();
        return () => controller.abort();
    });
</script>

<section class="genre-history" aria-label="Recent automatic playlist genres">
    <h3>Recent automatic playlist genres</h3>
    <p>Shared across libraries. Mixie avoids the last three genres when enough alternatives are available. Times use the app time zone.</p>
    {#if loading}<p role="status">Loading genre history...</p>
    {:else if error}<p class="notice" role="alert">{error}</p>
    {:else if genres.length === 0}<p>No automatic playlist genres recorded yet.</p>
    {:else}
        <!-- svelte-ignore a11y_no_noninteractive_tabindex (The scrollable region needs keyboard access.) -->
        <div class="genre-history-scroll" role="region" aria-label="Recent genre history" tabindex="0">
            <table>
                <thead><tr><th scope="col">Genre</th><th scope="col">Playlist</th><th scope="col">Created</th></tr></thead>
                <tbody>
                    {#each genres as entry (entry.id)}
                        <tr><td>{entry.genre}</td><td>{entry.playlist_title}</td><td>{entry.created_at}</td></tr>
                    {/each}
                </tbody>
            </table>
        </div>
    {/if}
</section>
