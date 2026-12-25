# Agent instructions

## Project

Mixie is a Laravel application that creates Plex audio playlists from selected seed tracks. The current builder combines sonic matches with tracks sharing seed genres or moods, interleaves and deduplicates results, excludes seeds, and creates regular playlists. Read `README.md` and the relevant code before changing this behavior.

- Plex API and playlist selection: `app/Services/Plex.php`.
- Validation, overwrite confirmation, and errors: `app/Http/Controllers/PlaylistController.php`.
- UI and its JavaScript: `resources/views/playlists.blade.php`.
- Routes and authentication: `routes/web.php`, `app/Http/Controllers/LoginController.php`, and `app/Http/Middleware/RequireMixieLogin.php`.
- Regression tests: `tests/Feature/PlexPlaylistTest.php` and `tests/Feature/LoginTest.php`.

## Running and testing

Run PHP, Composer, Artisan, tests, and other project commands inside the Docker Compose `app` container, not on the host. Use `docker compose run --rm app <command>` for one-off commands, or `docker compose exec -T app <command>` when the service is running.

```sh
docker compose run --rm app php artisan test --filter=PlexPlaylistTest
docker compose run --rm app php artisan test
docker compose run --rm app vendor/bin/pint --test
```

Use the smallest relevant test set first; run the full suite when changes cross features. Add focused regression tests for changed behavior. Plex feature tests use `Http::fake()` and `Http::preventStrayRequests()`; keep automated tests independent of real Plex data.

## Plex and data safety

- Never commit, print, or expose `.env`, Plex tokens, passwords, session data, or sensitive request headers. Read configuration through Laravel's `config()` and keep secrets out of URLs and logs.
- Do not create, replace, delete, or otherwise mutate real Plex data for testing without explicit user approval. Prefer mocked requests and read-only checks.
- Preserve the existing case-insensitive duplicate-name check and explicit overwrite confirmation. Replacement creates and verifies the new playlist before removing the confirmed original; ambiguous or changed targets must not be deleted.
- Plex metadata can contain invalid UTF-8. Preserve the logged replacement fallback and surface other malformed responses or connection failures rather than silently treating them as empty results.
- Plex calls can be slow and a playlist operation can span multiple requests. Do not automatically retry playlist-creation writes: on timeout, creation may have succeeded. Keep the UI's progress, duplicate-submission protection, and uncertainty messaging consistent with the server.

## Deployment and UI

The Compose app uses Linux host networking, binds to `127.0.0.1:8091` by default, and reaches the local Plex server on loopback. Preserve this topology and existing HTTPS settings unless the user requests a change. Do not expose the app publicly or weaken its password, session, CSRF, or login rate-limit protections.

Preserve the existing seed-selection workflow, form state on validation errors, accessible status feedback, and explicit error reporting when changing the Blade UI. Keep directly related documentation in `README.md` current.
