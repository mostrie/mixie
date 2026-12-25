# Project instructions

Follow the repository-wide instructions in `AGENTS.md`, including the Plex data-safety, deployment, testing, and authentication requirements.

- Run PHP, Composer, Artisan, tests, and other project commands inside the Docker Compose `app` container: `docker compose run --rm app <command>` or `docker compose exec -T app <command>` when running.
- Never commit or expose `.env`, Plex tokens, passwords, or session data.
- Do not mutate real Plex data for testing without explicit user approval; use the existing mocked Plex tests.
