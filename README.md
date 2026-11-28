# maimai Queue List

A PHP/Apache web app for the **maimai-gw-queue** arcade. It includes the existing arcade queue and Love Letter game, plus a monthly maimai tournament with player registration, screenshot score reading, qualification leaderboards, groups, and knockout brackets.

## Run locally with Docker

Install Docker Engine with the Compose plugin, then run:

```sh
git clone https://github.com/rayhan354/maimai-gw-queue.git
cd maimai-gw-queue
git checkout feature/monthly-tournament-docker
cp .env.example .env
docker compose up --build
```

Open the tournament at [http://localhost:8080/?view=tournament](http://localhost:8080/?view=tournament). The rest of the queue app is available at [http://localhost:8080/](http://localhost:8080/). Change `WEB_PORT` in `.env` if port 8080 is already in use.

The container uses PHP 8.3 and Apache. The named `tournament-data` volume persists the encrypted tournament JSON, catalog cache, and private screenshots. The separate `arcade-data` volume persists the existing queue state, app configuration, Love Letter sessions, and encryption key. Both survive container rebuilds. Stop the app with `docker compose down`. **Do not use `docker compose down -v` unless you intend to delete the app’s data and encryption key.** Back up both volumes together before moving or restoring the app.

Tournament management uses the app’s existing administrator login at `/?view=admin`. Keep the app’s administrator password private and change any default password before exposing the service beyond your own computer or a trusted network. Organizer controls appear on the tournament page when the administrator is signed in.

## Tournament rules and organizer workflow

Create one monthly tournament and enter the two songs for the pre-deadline self-qualification stage. The default close is 23:59:59 on the second Friday of that month in `TOURNAMENT_TIMEZONE` (default `Asia/Jakarta`). An organizer can extend the deadline to a later local date and time. Registration closes with qualification submissions.

Players register a display name and their maimai username. Usernames are unique without regard to case. Each player receives a private player key, saved in that browser; use **Copy player key** and store it safely if the player may need to submit from another device. The public leaderboard shows the best accepted two-score qualification total for each participant.

After the deadline, freeze qualification. With 1–32 registered players, the top 16 who have accepted qualification scores advance to a seeded knockout bracket. With 33 or more registrations, at least 32 accepted qualification scores are required; the top 32 are placed into eight groups of four. After all 32 qualified players submit scores for the two D-Day songs, the top eight totals overall advance regardless of group. Those eight are shuffled into quarter-final pairings rather than matched by qualification seed.

The D-Day song draw is separate from the earlier qualification songs. On the event day, draw eight distinct songs whose internal chart level falls within the configured inclusive range. The public page shows only the eight jackets until the organizer reveals two songs selected at random from that set. The revealed songs show their jacket, title, displayed level, chart difficulty, and release version. The same two D-Day songs are used for the 33+ preliminary and knockout match score submissions.

In knockout matches, each player submits a screenshot showing both D-Day scores. The larger total wins and advances. Equal totals wait for an organizer decision. The two semifinal losers receive a third-place match; it is available when the bracket has four or more qualified players. With fewer than four players there cannot be two semifinal losers, so a third-place pairing is not created.

## OCR and privacy

Local Tesseract OCR is the default. The image is processed inside the container using English and Japanese language data. A clear read with an exact case-insensitive username match, exactly two scores, and confidence of at least 75% is accepted immediately. Uncertain reads appear in the administrator review queue, where the organizer can correct scores and accept or reject them. OCR accuracy depends on the screenshot layout and image clarity; verify the leaderboard during the first test event.

The Docker template is configured for DeepSeek vision OCR. Set `TOURNAMENT_OCR_PROVIDER=deepseek`, `TOURNAMENT_OCR_MODEL=deepseek-flash`, and your `DEEPSEEK_API_KEY` in the untracked `.env` file. This sends the screenshot to DeepSeek’s vision-capable chat API and requests structured JSON for the username and two scores; uncertain reads still go to the administrator review queue. To use the separate text-only DeepSeek OCR tool, additional parsing and confidence handling would be needed, so this integration uses DeepSeek Flash vision instead. Keep API credentials out of Git and do not send screenshots containing information you do not want processed by DeepSeek.

To use another compatible OpenAI-style vision endpoint, set `TOURNAMENT_OCR_PROVIDER=openai` and configure `OPENAI_API_KEY`, `OPENAI_API_BASE`, and optionally `TOURNAMENT_OCR_MODEL` in `.env`.

Tournament records are stored separately from the queue and encrypted using the app’s existing encryption helper. Uploaded screenshots are kept in the private Docker data volume and served to signed-in administrators only for review; screenshot files are not encrypted by the app. Protect the Docker host and volume backups accordingly. Player keys are stored as hashes on the server and cannot be recovered by an administrator from the database.

## Run regression tests

With PHP 8.3 or later installed, run:

```sh
php -l tournament-server.php
php -l tournament-view.php
php -l index.php
php tests/tournament_test.php
node --check tournament.js
```

The tests cover the second-Friday deadline, case-insensitive registration and OCR matching, catalog filtering, the 16- and 32-player qualification cuts, group sizes, top-eight preliminary advancement, tie handling, knockout progression, and third place. The PHP tests do not require a live catalog or an OCR API key.

## Song data source

Song metadata and jacket artwork are read from the public maimai data feed used by [arcade-songs](https://arcade-songs.zetaraku.dev/maimai/). The app refreshes its local catalog cache every six hours and uses the feed’s displayed chart level, internal level, version, and jacket image name. If the catalog endpoint is temporarily unavailable, the last successfully cached copy is used when one exists.

## Existing features

The app also includes the arcade player terminal, a live display, an operator panel, optional location checking, and the Love Letter minigame.
