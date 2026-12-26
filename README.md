# Mixie

A small Laravel app to list Plex audio playlists and create playlists from music library filters.

## Requirements

- Docker and Docker Compose on Linux (the app uses host networking)
- A reachable Plex Media Server, at least one music library, and a [Plex authentication token](https://support.plex.tv/articles/204059436-finding-an-authentication-token-x-plex-token/) with access to it

## Setup

Run all application commands from this directory in the container:

```sh
cp .env.example .env
docker compose build
```

Edit `.env` and set `APP_URL` to the URL used to access Mixie, along with `PLEX_URL`, `PLEX_TOKEN`, and `MIXIE_PASSWORD` (a long, random password of at least 16 characters). Login is disabled until a password is set. Never share or commit these secrets. On Linux, set `APP_UID` and `APP_GID` to the output of `id -u` and `id -g` so container-created files remain writable.

The default Plex URL, `http://127.0.0.1:32400`, points to Plex on the Docker host. Mixie uses host networking because the host-networked Plex server accepts connections on loopback. For another server, use its reachable address. Use HTTPS when connecting to Plex over an untrusted network.

```sh
docker compose run --rm app composer install
docker compose run --rm app npm ci --ignore-scripts
docker compose run --rm app npm run build
docker compose run --rm app php artisan key:generate
```

```sh
docker compose up -d
```

Open the configured app URL, sign in, select a music library, and search for and select one or more seed tracks (up to 20). After a seed is selected, Mixie offers up to eight nearby sonic matches that can be added as more seeds. Mixie includes all selected seeds and combines up to 500 nearest sonic matches per seed with library tracks sharing any genre found on the seeds. It interleaves these sources and removes duplicates. Set an optional minimum rating for additional tracks and a maximum of 500 tracks, including seeds; the maximum must be at least the number of seeds. The maximum sonic distance defaults to 0.5 and can be adjusted; smaller values are more restrictive. Sonic matching requires Plex sonic analysis; genre matches can still be found without it. The resulting regular playlist does not update automatically and may contain fewer tracks than requested.

Use the navigation in the top bar to switch between playlist tasks. On small screens, open the navigation menu to access these sections and the account menu. After creating a playlist, Mixie opens it in View and edit. You can also search and select an audio playlist to view its scrollable track list, use the icons by its title to rename or delete it, or remove and reorder regular playlist tracks by dragging the handle or using its Up and Down arrow keys. Smart playlist tracks cannot be edited this way. Removing a track or deleting a playlist requires a second click to confirm. Update notifications appear at the bottom of the screen and can be dismissed. Use the account menu to sign out. Changes take effect in Plex immediately; if an operation is interrupted, check Plex before retrying.

Use Automatic playlist to create a playlist on demand without selecting seeds. Mixie randomly samples up to 20 tracks from the 200 most recently played tracks in the selected library, selects up to the configured maximum of their genres (1-10, default 3) that are available as Plex track filters, and combines genre matches with sonic matches to sampled tracks. The maximum applies to matching genres, not all genre tags on the resulting tracks; sonic matches can have other genres. Sampled seed tracks are excluded. Mixie tracks recently used genres across all libraries for manual and scheduled automatic playlists. It avoids the last three distinct genres when possible, but may reuse them to select up to three; it may select fewer than the maximum to avoid repeats or when few genres are available. Recent genre history appears on the Automatic playlist and Schedule pages. Names use the weekday, time of day and up to two selected genres most common among the sampled tracks, such as `Tuesday Morning [Pop/Alternative]`; ties are resolved alphabetically. Both manual and scheduled playlists use this format, while all selected genres remain in use for matching and history. If a name already exists, you can edit it or confirm replacement. Choose a maximum track count and sonic distance; the result may contain fewer tracks than requested. The selected genres are shown after creation. This creates a regular playlist once; it does not update automatically.

Use Schedule to configure one optional shared automatic playlist schedule. Choose a music library, maximum tracks, maximum matching genres, sonic distance, daily run hours, and the maximum number of scheduled playlists. Existing schedules default to three matching genres after migration. Unselected hours are excluded. Runs use the app time zone (`APP_TIMEZONE`, default `America/Argentina/Buenos_Aires`). The scheduler checks every minute, runs at most once per selected local date and hour, and does not catch up missed hours; repeated daylight-saving hours run once. If it starts late within a selected hour, it can still run for that hour. If the generated name already exists, scheduling pauses rather than replacing it.

Only playlists created and tracked by this scheduler count toward its limit. After creating and verifying a new playlist, Mixie deletes the oldest tracked playlist(s) as needed, checking each playlist's identity first. Manually created playlists are never automatically replaced. If a scheduled playlist is renamed, removed, or cannot be verified, or if any operation fails or is interrupted, scheduling pauses. Check Plex and `storage/logs` before resuming: a timed-out creation or deletion may have succeeded. On the Schedule page, stop tracking a playlist only after verifying it was removed or should no longer be managed. Resolve any untracked playlist created by an uncertain operation in Plex before resuming. Paused runs are not automatically retried.

Before using automatic playlists or the scheduler, run `docker compose run --rm app php artisan migrate --force`, then `docker compose up -d --build` to start the scheduler service alongside the app. Keep the database and `storage/framework` on the shared persistent application volume; both services need write access. Back up the database to preserve genre history, schedule settings, and playlist ownership records. Do not run multiple scheduler instances against separate storage volumes.

For regular playlists, use Generate suggestions below the editor to find up to 20 tracks, combining sonic and genre matches from up to 20 distinct tracks randomly sampled across the playlist. The suggestions list scrolls independently; suggestions exclude tracks already in the playlist and can be added individually. Generating suggestions can take time, particularly for playlists spanning multiple libraries. Smart playlists do not show suggestions.

The app binds to `127.0.0.1:8091` on the host by default. Change `APP_PORT` in `.env` if needed. If a reverse proxy cannot reach the loopback listener, configure a suitable `APP_BIND_ADDRESS` and protect access to it. The password grants full access to the configured Plex account through Mixie; protect it and consider an additional access-control layer. Use HTTPS with secure cookies for remote access. For local-only HTTP development set `APP_URL=http://localhost:8091` and `SESSION_SECURE_COOKIE=false`.

The Svelte interface is built into `public/build`; rebuild it with `docker compose run --rm app npm ci --ignore-scripts` and `docker compose run --rm app npm run build` after frontend updates. Run backend tests with `docker compose run --rm app php artisan test` and frontend tests with `docker compose run --rm app npm test`. Stop the app with `docker compose down`. Application logs are in `storage/logs`. After changing `.env`, clear any cached configuration with `docker compose run --rm app php artisan config:clear`.

The Plex integration uses the server's API. Seed genres must be present in track metadata and available as track filters in the selected library. Ratings are the connected user's Plex track ratings. Seed search filters track titles. Library access and the resulting playlist depend on the configured token's Plex permissions. Searching large libraries can take longer.

The app shows a progress indicator while a playlist is being created. Individual Plex requests allow up to 60 seconds (10 seconds to connect), but the complete operation can involve multiple requests. A reverse proxy may time out first. If the request times out or is interrupted, check Plex before retrying: the playlist may still have been created.

Playlist names are checked case-insensitively against the connected account's audio playlists. If a name exists, confirm replacement or choose another name. Mixie creates the replacement before removing the original; if it cannot safely remove the original, check Plex for duplicates. If multiple existing audio playlists already share a name, resolve them in Plex before creating a playlist with that name.
