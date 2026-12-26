<?php

namespace App\Services;

use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;

class Plex
{
    private array $trackMetadataCache = [];

    private function client(): PendingRequest
    {
        $url = config('services.plex.url');
        $token = config('services.plex.token');

        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) || ! is_string($token) || $token === '') {
            throw new RuntimeException('Configure PLEX_URL and PLEX_TOKEN in .env.');
        }

        return Http::baseUrl(rtrim($url, '/'))
            ->acceptJson()
            ->withHeaders(['X-Plex-Token' => $token])
            ->withoutRedirecting()
            ->connectTimeout(10)
            ->timeout(60);
    }

    private function container(string $path, array $query = []): array
    {
        $response = $this->client()->get($path, $query)->throw();

        return $this->decodeContainer($response);
    }

    private function decodeContainer(Response $response): array
    {
        if (! $response->successful()) {
            throw new RuntimeException('Plex returned an unexpected response status.');
        }

        try {
            $data = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            if ($exception->getCode() !== JSON_ERROR_UTF8) {
                throw new RuntimeException('Plex returned invalid JSON.', previous: $exception);
            }

            Log::warning('Plex returned invalid UTF-8 in its response; invalid characters were replaced.');
            try {
                $data = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            } catch (JsonException $exception) {
                throw new RuntimeException('Plex returned invalid JSON.', previous: $exception);
            }
        }

        $container = $data['MediaContainer'] ?? null;

        if (! is_array($container)) {
            throw new RuntimeException('Plex returned an unexpected response.');
        }

        return $container;
    }

    public function libraries(): array
    {
        $container = $this->container('/library/sections');

        return array_values(array_filter($container['Directory'] ?? [], fn($library) => ($library['type'] ?? null) === 'artist'));
    }

    public function playlists(): array
    {
        $container = $this->container('/playlists', ['playlistType' => 'audio']);

        return array_values(array_filter($container['Metadata'] ?? [], fn($playlist) => ($playlist['playlistType'] ?? null) === 'audio'));
    }

    public function playlist(string $id): array
    {
        $playlist = $this->container('/playlists/' . $id)['Metadata'][0] ?? null;
        if (
            ! is_array($playlist) || (string) ($playlist['ratingKey'] ?? '') !== $id
            || ($playlist['playlistType'] ?? null) !== 'audio'
            || ! is_string($playlist['guid'] ?? null) || $playlist['guid'] === ''
            || ! is_string($playlist['title'] ?? null)
        ) {
            throw new DomainException('The selected audio playlist is no longer available or has invalid identifiers.');
        }

        return $playlist;
    }

    public function playlistItems(string $id, bool $smart): array
    {
        $items = [];
        $offset = 0;
        do {
            $page = $this->container('/playlists/' . $id . '/items', [
                'X-Plex-Container-Start' => $offset,
                'X-Plex-Container-Size' => 200,
            ]);
            $metadata = $page['Metadata'] ?? ((string) ($page['size'] ?? '') === '0' ? [] : null);
            if (! is_array($metadata)) {
                throw new RuntimeException('Plex returned an unexpected playlist items response.');
            }
            foreach ($metadata as $item) {
                if (! is_array($item) || (! $smart && ! preg_match('/^[0-9]+$/', (string) ($item['playlistItemID'] ?? '')))) {
                    throw new RuntimeException('Plex did not provide valid playlist item identifiers.');
                }
                $items[] = $item;
            }
            $offset += count($metadata);
            if (isset($page['totalSize']) && (! is_numeric($page['totalSize']) || (int) $page['totalSize'] < $offset
                || ($metadata === [] && $offset < (int) $page['totalSize']))) {
                throw new RuntimeException('Plex returned an incomplete playlist items response.');
            }
        } while (isset($page['totalSize']) ? $offset < (int) $page['totalSize'] : count($metadata) === 200);

        if (! $smart && count(array_unique(array_column($items, 'playlistItemID'))) !== count($items)) {
            throw new RuntimeException('Plex returned duplicate playlist item identifiers.');
        }

        return $items;
    }

    public function playlistRevision(array $items): string
    {
        return hash('sha256', implode(',', array_column($items, 'playlistItemID')));
    }

    public function playlistDetails(string $id): array
    {
        $playlist = $this->playlist($id);
        $items = $this->playlistItems($id, ! empty($playlist['smart']));

        return [
            'playlist' => array_intersect_key($playlist, array_flip(['ratingKey', 'guid', 'title', 'playlistType', 'smart', 'leafCount'])),
            'items' => array_map(fn($item) => array_intersect_key($item, array_flip(['playlistItemID', 'ratingKey', 'title', 'grandparentTitle', 'parentTitle'])), $items),
            'revision' => $this->playlistRevision($items),
        ];
    }

    public function editPlaylist(string $id, string $guid, string $title): array
    {
        $playlist = $this->playlist($id);
        if ($playlist['guid'] !== $guid || $playlist['title'] !== $title) {
            throw new DomainException('The selected playlist changed. Reload it before making changes.');
        }

        return $playlist;
    }

    public function renamePlaylist(string $id, string $guid, string $title, string $newTitle): void
    {
        $this->editPlaylist($id, $guid, $title);
        $duplicate = $this->findPlaylist($newTitle);
        if ($duplicate !== null && ((string) $duplicate['ratingKey'] !== $id || $duplicate['guid'] !== $guid)) {
            throw new DomainException('An audio playlist with this name already exists. Choose another name.');
        }
        $this->confirmWrite($this->client()->put('/playlists/' . $id . '?' . http_build_query(['title' => $newTitle], '', '&', PHP_QUERY_RFC3986))->throw());
    }

    public function deletePlaylist(string $id, string $guid, string $title): void
    {
        $this->editPlaylist($id, $guid, $title);
        $this->confirmWrite($this->client()->delete('/playlists/' . $id)->throw());
    }

    public function editPlaylistItem(string $id, string $guid, string $title, string $itemId, string $revision, string $action, ?string $afterId = null): void
    {
        $playlist = $this->editPlaylist($id, $guid, $title);
        if (! empty($playlist['smart'])) {
            throw new DomainException('Tracks in smart playlists cannot be removed or reordered.');
        }
        $items = $this->playlistItems($id, false);
        if (! hash_equals($this->playlistRevision($items), $revision)) {
            throw new DomainException('The playlist tracks changed. Reload it before making changes.');
        }
        $ids = array_map('strval', array_column($items, 'playlistItemID'));
        $index = array_search($itemId, $ids, true);
        if ($index === false) {
            throw new DomainException('The selected track is no longer in this playlist.');
        }
        if ($action === 'remove') {
            $this->confirmWrite($this->client()->delete('/playlists/' . $id . '/items/' . $itemId)->throw());

            return;
        }

        if ($action === 'move' && ($afterId === $itemId || ($afterId !== null && ! in_array($afterId, $ids, true)))) {
            throw new DomainException('The target track is no longer in this playlist.');
        }
        if ($action === 'move' && ($ids[$index - 1] ?? null) === $afterId) {
            throw new DomainException('The track is already in that position.');
        }

        $after = match ($action) {
            'up' => $index > 0 ? ($ids[$index - 2] ?? null) : throw new DomainException('The track is already first.'),
            'down' => $ids[$index + 1] ?? throw new DomainException('The track is already last.'),
            'move' => $afterId,
            default => throw new DomainException('Invalid playlist action.'),
        };
        $path = '/playlists/' . $id . '/items/' . $itemId . '/move';
        if ($after !== null) {
            $path .= '?' . http_build_query(['after' => $after]);
        }
        $this->confirmWrite($this->client()->put($path)->throw());
    }

    public function addPlaylistTrack(string $id, string $guid, string $title, string $revision, string $trackId): void
    {
        $playlist = $this->editPlaylist($id, $guid, $title);
        if (! empty($playlist['smart'])) {
            throw new DomainException('Tracks in smart playlists cannot be edited.');
        }
        $items = $this->playlistItems($id, false);
        if (! hash_equals($this->playlistRevision($items), $revision)) {
            throw new DomainException('The playlist tracks changed. Reload it before making changes.');
        }
        foreach ($items as $item) {
            $existingId = (string) ($item['ratingKey'] ?? '');
            if (! preg_match('/^[0-9]+$/', $existingId)) {
                throw new RuntimeException('Plex did not provide a valid track identifier.');
            }
            if ($existingId === $trackId) {
                throw new DomainException('This track is already in the playlist.');
            }
        }

        $track = $this->container('/library/metadata/' . $trackId)['Metadata'][0] ?? null;
        if (! is_array($track)) {
            throw new RuntimeException('Plex returned an unexpected track response.');
        }
        if (
            (string) ($track['ratingKey'] ?? '') !== $trackId || ($track['type'] ?? null) !== 'track'
            || ! in_array((string) ($track['librarySectionID'] ?? ''), array_map('strval', array_column($this->libraries(), 'key')), true)
        ) {
            throw new DomainException('The selected track is no longer available in a music library.');
        }

        $uri = 'server://' . $this->machineIdentifier() . '/com.plexapp.plugins.library/library/metadata/' . $trackId;
        $path = '/playlists/' . $id . '/items?' . http_build_query(['uri' => $uri], '', '&', PHP_QUERY_RFC3986);
        $this->confirmWrite($this->client()->put($path)->throw());
    }

    public function playlistSuggestions(string $id, string $revision): array
    {
        $playlist = $this->playlist($id);
        if (! empty($playlist['smart'])) {
            throw new DomainException('Suggestions are not available for smart playlists.');
        }
        $items = $this->playlistItems($id, false);
        if (! hash_equals($this->playlistRevision($items), $revision)) {
            throw new DomainException('The playlist tracks changed. Reload it to get suggestions.');
        }

        $ids = [];
        foreach ($items as $item) {
            $trackId = (string) ($item['ratingKey'] ?? '');
            if (! preg_match('/^[0-9]+$/', $trackId)) {
                throw new RuntimeException('Plex did not provide a valid track identifier.');
            }
            $ids[$trackId] = $trackId;
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return [];
        }

        shuffle($ids);
        $count = min(10, count($ids));
        $libraries = [];
        for ($i = 0; $i < $count; $i++) {
            $seed = $ids[$i];
            $track = $this->trackMetadata($seed);
            $library = (string) ($track['librarySectionID'] ?? '');
            if (
                ! is_array($track) || ($track['type'] ?? null) !== 'track' || ! preg_match('/^[0-9]+$/', $library)
                || (isset($track['ratingKey']) && (string) $track['ratingKey'] !== $seed)
            ) {
                throw new RuntimeException('Plex returned an unexpected track response.');
            }
            $libraries[$library][$seed] = $track;
        }

        $sources = [];
        $candidateLibraries = [];
        foreach ($libraries as $library => $tracks) {
            $seeds = array_map('strval', array_keys($tracks));
            $matches = $this->matchingTracks((string) $library, $seeds, null, 20, 0.3, excluded: $ids);
            $source = array_values(array_diff($matches, $seeds));
            foreach ($source as $trackId) {
                $candidateLibraries[$trackId][(string) $library] = true;
            }
            $sources[] = $source;
        }

        $matches = [];
        while ($sources !== [] && count($matches) < 20) {
            foreach ($sources as $index => &$source) {
                if ($source !== []) {
                    $trackId = array_shift($source);
                    $matches[$trackId] = $trackId;
                }
                if ($source === []) {
                    unset($sources[$index]);
                }
                if (count($matches) === 20) {
                    break;
                }
            }
            unset($source);
        }

        $suggestions = [];
        foreach ($matches as $trackId) {
            $track = $this->container('/library/metadata/' . $trackId)['Metadata'][0] ?? null;
            if (
                ! is_array($track) || (string) ($track['ratingKey'] ?? '') !== $trackId || ($track['type'] ?? null) !== 'track'
                || ! isset($candidateLibraries[$trackId][(string) ($track['librarySectionID'] ?? '')])
            ) {
                throw new RuntimeException('Plex returned an unexpected track response.');
            }
            $suggestions[] = $this->trackSummary($track);
        }

        return $suggestions;
    }

    private function confirmWrite(Response $response): void
    {
        if (! $response->successful()) {
            throw new RuntimeException('Plex did not confirm the playlist change.');
        }
    }

    private function machineIdentifier(): string
    {
        $machineId = $this->container('/')['machineIdentifier'] ?? null;
        if (! is_string($machineId) || ! preg_match('/^[a-zA-Z0-9-]+$/', $machineId)) {
            throw new RuntimeException('Plex did not provide a valid server identifier.');
        }

        return $machineId;
    }

    private function trackSummary(array $track): array
    {
        return [
            'id' => (string) $track['ratingKey'],
            'title' => $track['title'] ?? 'Untitled',
            'artist' => $track['grandparentTitle'] ?? 'Unknown artist',
            'album' => $track['parentTitle'] ?? 'Unknown album',
        ];
    }

    public function findPlaylist(string $title): ?array
    {
        $matches = array_values(array_filter($this->playlists(), fn($playlist) => isset($playlist['title'])
            && mb_strtolower(trim($playlist['title'])) === mb_strtolower(trim($title))));

        if (count($matches) > 1) {
            throw new DomainException('Multiple audio playlists have this name. Resolve the duplicates in Plex before continuing.');
        }

        if ($matches !== [] && (! preg_match('/^[0-9]+$/', (string) ($matches[0]['ratingKey'] ?? ''))
            || ! is_string($matches[0]['guid'] ?? null) || $matches[0]['guid'] === '')) {
            throw new RuntimeException('Plex did not provide valid playlist identifiers.');
        }

        return $matches[0] ?? null;
    }

    public function filterChoices(string $library): array
    {
        $choices = [];
        foreach (['genre', 'mood'] as $filter) {
            $choices[$filter] = $this->filterChoicesFor($library, $filter);
        }

        return $choices;
    }

    private function filterChoicesFor(string $library, string $filter): array
    {
        $container = $this->container('/library/sections/' . $library . '/' . $filter, ['type' => 10]);
        $choices = $container['Directory'] ?? ((string) ($container['size'] ?? '') === '0' ? [] : null);
        if (! is_array($choices)) {
            throw new RuntimeException('Plex returned an unexpected filter response.');
        }

        return array_values(array_filter($choices, fn($choice) => is_array($choice) && isset($choice['key'], $choice['title']) && preg_match('/^[0-9]+$/', (string) $choice['key'])));
    }

    public function searchSeeds(string $library, string $search): array
    {
        $container = $this->container('/library/sections/' . $library . '/all', [
            'type' => 10,
            'title' => $search,
            'X-Plex-Container-Start' => 0,
            'X-Plex-Container-Size' => 20,
        ]);

        return array_map(fn($track) => [
            'id' => (string) $track['ratingKey'],
            'title' => $track['title'] ?? 'Untitled',
            'artist' => $track['grandparentTitle'] ?? 'Unknown artist',
            'album' => $track['parentTitle'] ?? 'Unknown album',
        ], $container['Metadata'] ?? []);
    }

    public function suggestSeeds(string $library, string $seed, float $sonicDistance): array
    {
        $metadata = $this->container('/library/metadata/' . $seed)['Metadata'] ?? null;
        if (! is_array($metadata)) {
            throw new RuntimeException('Plex returned an unexpected track response.');
        }

        $track = $metadata[0] ?? null;
        if (! is_array($track) || ($track['type'] ?? null) !== 'track' || (string) ($track['librarySectionID'] ?? '') !== $library) {
            throw new DomainException('The selected seed track is not in this music library.');
        }

        $container = $this->container('/library/metadata/' . $seed . '/nearest', [
            'limit' => 8,
            'maxDistance' => $sonicDistance,
        ]);
        $matches = $container['Metadata'] ?? null;
        if (! is_array($matches)) {
            throw new RuntimeException('Plex returned an unexpected sonic search response.');
        }

        $suggestions = [];
        foreach ($matches as $match) {
            if (! is_array($match)) {
                throw new RuntimeException('Plex returned an unexpected sonic search response.');
            }

            $id = (string) ($match['ratingKey'] ?? '');
            if (
                ! preg_match('/^[0-9]+$/', $id) || $id === $seed
                || ($match['type'] ?? null) !== 'track' || (string) ($match['librarySectionID'] ?? '') !== $library
                || isset($suggestions[$id])
            ) {
                continue;
            }

            $suggestions[$id] = $this->trackSummary($match);
        }

        return array_values($suggestions);
    }

    public function sampleAutomaticPlaylist(string $library, array $avoidGenres = [], int $maxGenres = 3): array
    {
        if ($maxGenres < 1 || $maxGenres > 10) {
            throw new DomainException('Maximum genres must be between 1 and 10.');
        }
        if (! in_array($library, array_map('strval', array_column($this->libraries(), 'key')), true)) {
            throw new DomainException('The selected music library is no longer available.');
        }

        $page = $this->container('/library/sections/' . $library . '/all', [
            'type' => 10,
            'sort' => 'lastViewedAt:desc',
            'X-Plex-Container-Start' => 0,
            'X-Plex-Container-Size' => 200,
        ]);
        $items = $page['Metadata'] ?? ((string) ($page['size'] ?? '') === '0' ? [] : null);
        if (! is_array($items)) {
            throw new RuntimeException('Plex returned an unexpected recent tracks response.');
        }
        $recent = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! preg_match('/^[0-9]+$/', (string) ($item['ratingKey'] ?? ''))) {
                throw new RuntimeException('Plex returned an unexpected recent tracks response.');
            }
            if (isset($item['lastViewedAt']) && ! is_numeric($item['lastViewedAt'])) {
                throw new RuntimeException('Plex returned an unexpected recent tracks response.');
            }
            if (isset($item['lastViewedAt']) && (int) $item['lastViewedAt'] > 0) {
                $recent[(string) $item['ratingKey']] = (string) $item['ratingKey'];
            }
        }
        $recent = array_values($recent);
        shuffle($recent);
        $recent = array_slice($recent, 0, 20);

        $choices = [];
        foreach ($this->filterChoicesFor($library, 'genre') as $choice) {
            if (is_string($choice['title']) && trim($choice['title']) !== '') {
                $choices[mb_strtolower($choice['title'])] = $choice['title'];
            }
        }
        $genres = [];
        foreach ($recent as $id) {
            $track = $this->trackMetadata($id);
            if (! is_array($track) || ($track['type'] ?? null) !== 'track'
                || (string) ($track['librarySectionID'] ?? '') !== $library
                || (isset($track['ratingKey']) && (string) $track['ratingKey'] !== $id)) {
                throw new RuntimeException('Plex returned an unexpected recent track response.');
            }
            if (isset($track['Genre']) && ! is_array($track['Genre'])) {
                throw new RuntimeException('Plex returned an unexpected track genre response.');
            }
            foreach ($track['Genre'] ?? [] as $tag) {
                if (! is_array($tag)) {
                    throw new RuntimeException('Plex returned an unexpected track genre response.');
                }
                $name = $tag['tag'] ?? null;
                if (is_string($name) && isset($choices[mb_strtolower($name)])) {
                    $genres[mb_strtolower($name)][] = $id;
                }
            }
        }
        if ($genres === []) {
            throw new DomainException('The sampled recently played tracks have no available genres. Play tagged music in this library and try again.');
        }

        $avoid = array_fill_keys(array_map('mb_strtolower', $avoidGenres), true);
        $fresh = array_values(array_filter(array_keys($genres), fn ($genre) => ! isset($avoid[$genre])));
        $recent = array_values(array_filter(array_keys($genres), fn ($genre) => isset($avoid[$genre])));
        shuffle($fresh);
        shuffle($recent);
        $minimum = min(3, $maxGenres, count($genres));
        $selected = count($fresh) >= $minimum
            ? array_slice($fresh, 0, $maxGenres)
            : array_merge($fresh, array_slice($recent, 0, $minimum - count($fresh)));
        sort($selected);
        $counts = array_map(fn ($ids) => count(array_unique($ids)), $genres);
        $titleGenres = $selected;
        usort($titleGenres, fn ($a, $b) => ($counts[$b] <=> $counts[$a]) ?: strcmp($a, $b));
        $seeds = [];
        foreach ($selected as $genre) {
            $seeds[$genres[$genre][0]] = $genres[$genre][0];
        }
        return [
            'seeds' => array_values($seeds),
            'genres' => array_map(fn ($genre) => $choices[$genre], $selected),
            'title_genres' => array_map(fn ($genre) => $choices[$genre], array_slice($titleGenres, 0, 2)),
        ];
    }

    public function automaticPlaylistTitle(array $genres, ?Carbon $createdAt = null): string
    {
        $createdAt ??= now();
        $period = match (true) {
            $createdAt->hour < 6 => 'Night',
            $createdAt->hour < 12 => 'Morning',
            $createdAt->hour < 17 => 'Afternoon',
            $createdAt->hour < 21 => 'Evening',
            default => 'Night',
        };
        $prefix = $createdAt->format('l').' '.$period.' [';
        $genreList = implode('/', array_map(fn ($genre) => mb_substr(trim($genre), 0, 32), array_slice($genres, 0, 2)));

        return $prefix.rtrim(mb_substr($genreList, 0, 149 - mb_strlen($prefix)), '/').']';
    }

    /** @return array{id: string, trackCount: int} */
    public function createPlaylist(string $title, string $library, array $seeds, ?int $rating, int $limit, float $sonicDistance = 0.5, ?array $existing = null, ?array $selectedGenres = null, bool $includeSeeds = true, ?callable $created = null): array
    {
        if ($includeSeeds && count($seeds) > $limit) {
            throw new DomainException('Maximum tracks must be at least the number of selected seeds.');
        }

        $libraries = array_column($this->libraries(), 'key');
        if (! in_array($library, array_map('strval', $libraries), true)) {
            throw new DomainException('The selected music library is no longer available.');
        }

        $trackIds = $this->matchingTracks($library, $seeds, $rating, $limit, $sonicDistance, genreFirst: ! $includeSeeds, selectedGenres: $selectedGenres, includeSeeds: $includeSeeds);
        if ($trackIds === []) {
            throw new DomainException($includeSeeds ? 'Select at least one seed track.' : 'No matching tracks were found for the sampled recent tracks.');
        }

        $machineId = $this->machineIdentifier();
        $current = $this->findPlaylist($title);
        if (($current['ratingKey'] ?? null) !== ($existing['ratingKey'] ?? null)
            || ($current['guid'] ?? null) !== ($existing['guid'] ?? null)
        ) {
            throw new DomainException('The matching playlist changed. Review its current contents in Plex and submit again.');
        }

        $root = 'server://' . $machineId . '/com.plexapp.plugins.library';
        $uri = $root . '/library/metadata/' . implode(',', $trackIds);
        $parameters = http_build_query(['type' => 'audio', 'title' => $title, 'smart' => 0, 'uri' => $uri], '', '&', PHP_QUERY_RFC3986);
        $response = $this->client()->post('/playlists?' . $parameters)->throw();
        if (! $response->successful()) {
            throw new RuntimeException('Plex did not confirm playlist creation.');
        }

        $metadata = $this->decodeContainer($response)['Metadata'][0] ?? null;
        $id = is_array($metadata) ? ($metadata['ratingKey'] ?? null) : null;
        if ((! is_string($id) && ! is_int($id)) || ! preg_match('/^[0-9]+$/', (string) $id)
            || ($existing !== null && (string) $id === (string) $existing['ratingKey'])) {
            throw new RuntimeException('Plex did not confirm the new playlist identifier.');
        }
        $id = (string) $id;

        if ($created !== null) {
            $playlist = $this->playlist($id);
            if ($playlist['title'] !== $title) {
                throw new RuntimeException('The new playlist could not be verified.');
            }
            $created($playlist);
        }

        if ($existing !== null) {
            try {
                $original = $this->container('/playlists/' . $existing['ratingKey'])['Metadata'][0] ?? [];
                if (
                    (string) ($original['ratingKey'] ?? '') !== (string) $existing['ratingKey']
                    || ($original['guid'] ?? null) !== $existing['guid']
                    || ($original['title'] ?? null) !== $existing['title']
                ) {
                    throw new RuntimeException('The original playlist changed during replacement.');
                }
                $deleted = $this->client()->delete('/playlists/' . $existing['ratingKey'])->throw();
                if (! $deleted->successful()) {
                    throw new RuntimeException('Plex did not confirm removal of the original playlist.');
                }
            } catch (ConnectionException | RequestException | RuntimeException $exception) {
                report($exception);

                throw new DomainException('The new playlist was created, but removal of the original could not be confirmed. Check Plex before retrying.');
            }
        }

        return ['id' => $id, 'trackCount' => count($trackIds)];
    }

    private function matchingTracks(string $library, array $seeds, ?int $rating, int $limit, float $sonicDistance, array $excluded = [], bool $genreFirst = false, ?array $selectedGenres = null, bool $includeSeeds = true): array
    {
        $excluded = array_values(array_unique(array_merge($seeds, $excluded)));
        $genres = [];
        foreach ($seeds as $seed) {
            $track = $this->trackMetadata($seed) ?? [];
            if (! is_array($track) || ($track['type'] ?? null) !== 'track' || (string) ($track['librarySectionID'] ?? '') !== $library) {
                throw new DomainException('A selected seed track is not in this music library.');
            }
            if (isset($track['Genre']) && ! is_array($track['Genre'])) {
                throw new RuntimeException('Plex returned an unexpected track genre response.');
            }
            foreach ($track['Genre'] ?? [] as $tag) {
                if (! is_array($tag)) {
                    throw new RuntimeException('Plex returned an unexpected track genre response.');
                }
                if (isset($tag['tag']) && is_string($tag['tag'])) {
                    $genres[mb_strtolower($tag['tag'])] = true;
                }
            }
        }

        if ($includeSeeds && count($seeds) === $limit) {
            return $seeds;
        }

        if ($selectedGenres !== null) {
            $genres = array_fill_keys($selectedGenres, true);
        }

        $sources = [];
        foreach ($seeds as $seed) {
            $nearest = $this->container('/library/metadata/' . $seed . '/nearest', ['limit' => 500, 'maxDistance' => $sonicDistance]);
            $nearestItems = $nearest['Metadata'] ?? ((string) ($nearest['size'] ?? '') === '0' ? [] : null);
            if (! is_array($nearestItems)) {
                throw new RuntimeException('Plex returned an unexpected sonic search response.');
            }
            $source = [];
            foreach ($nearestItems as $item) {
                if (! is_array($item)) {
                    throw new RuntimeException('Plex returned an unexpected sonic search response.');
                }
                $id = (string) ($item['ratingKey'] ?? '');
                if (preg_match('/^[0-9]+$/', $id) && ! in_array($id, $excluded, true) && (string) ($item['librarySectionID'] ?? '') === $library && ($item['type'] ?? null) === 'track') {
                    $source[$id] = $id;
                }
            }
            $sources[] = array_values($source);
        }

        $ratingQuery = $rating === null ? [] : ['track.userRating>>' => $rating - 1];
        if ($rating !== null) {
            $candidates = [];
            foreach ($sources as $source) {
                foreach ($source as $id) {
                    $candidates[$id] = true;
                }
            }
            $matches = array_fill_keys($this->libraryTracks($library, $ratingQuery, $excluded, null, $candidates), true);
            foreach ($sources as &$source) {
                $source = array_values(array_filter($source, fn($id) => isset($matches[$id])));
            }
            unset($source);
        }

        if ($genres !== []) {
            $keys = [];
            foreach ($this->filterChoicesFor($library, 'genre') as $choice) {
                if (is_string($choice['title']) && isset($genres[mb_strtolower($choice['title'])])) {
                    $keys[] = (string) $choice['key'];
                }
            }
            if ($keys !== []) {
                $genreTracks = $this->libraryTracks($library, $ratingQuery + ['track.genre' => implode(',', $keys)], $excluded, $limit);
                if ($genreFirst) {
                    array_unshift($sources, $genreTracks);
                } else {
                    $sources[] = $genreTracks;
                }
            }
        }

        $result = $includeSeeds ? array_combine($seeds, $seeds) : [];
        while ($sources !== [] && count($result) < $limit) {
            foreach ($sources as $index => &$source) {
                while ($source !== []) {
                    $id = array_shift($source);
                    if (! isset($result[$id])) {
                        $result[$id] = $id;
                        break;
                    }
                }
                if ($source === []) {
                    unset($sources[$index]);
                }
                if (count($result) === $limit) {
                    break;
                }
            }
            unset($source);
        }

        return array_values($result);
    }

    private function trackMetadata(string $id): mixed
    {
        if (! array_key_exists($id, $this->trackMetadataCache)) {
            $this->trackMetadataCache[$id] = $this->container('/library/metadata/' . $id)['Metadata'][0] ?? null;
        }

        return $this->trackMetadataCache[$id];
    }

    private function libraryTracks(string $library, array $filters, array $seeds, ?int $limit, ?array $candidates = null): array
    {
        $matches = [];
        $offset = 0;
        while ($candidates === null || $candidates !== []) {
            $page = $this->container('/library/sections/' . $library . '/all', ['type' => 10] + $filters + [
                'X-Plex-Container-Start' => $offset,
                'X-Plex-Container-Size' => 200,
            ]);
            $items = $page['Metadata'] ?? ((string) ($page['size'] ?? '') === '0' ? [] : null);
            if (! is_array($items)) {
                throw new RuntimeException('Plex returned an unexpected library tracks response.');
            }
            foreach ($items as $item) {
                if (! is_array($item)) {
                    throw new RuntimeException('Plex returned an unexpected library tracks response.');
                }
                $id = (string) ($item['ratingKey'] ?? '');
                if (preg_match('/^[0-9]+$/', $id) && ! in_array($id, $seeds, true) && ($candidates === null || isset($candidates[$id]))) {
                    $matches[$id] = $id;
                    if ($candidates !== null) {
                        unset($candidates[$id]);
                    }
                    if ($limit !== null && count($matches) >= $limit) {
                        break 2;
                    }
                }
            }
            $offset += count($items);
            if (isset($page['totalSize']) && (! is_numeric($page['totalSize']) || (int) $page['totalSize'] < $offset
                || ($items === [] && $offset < (int) $page['totalSize']))) {
                throw new RuntimeException('Plex returned an incomplete library tracks response.');
            }
            if (count($items) === 0 || (isset($page['totalSize']) ? $offset >= (int) $page['totalSize'] : count($items) < 200)) {
                break;
            }
        }

        return array_values($matches);
    }
}
