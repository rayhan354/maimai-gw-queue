# maimai Queue List

A PHP/Apache web app for the maimai-gw-queue arcade, with an arcade queue, Love Letter game, and monthly maimai tournament.

The tournament includes registration, one-song-per-screenshot OCR submissions, qualification leaderboards, and organizer-reviewed results.

## Run locally

Copy `.env.example` to `.env`, then run `docker compose up --build` and open `http://localhost:8080/`. Set `WEB_PORT` in `.env` to change the port.
