# podcast-inline – a modern public theme for Castopod

**A redesigned public podcast page for [Castopod](https://castopod.org) 1.15.6:** the show description up front in large, readable type, a big cover, all episodes as large tiles, a clean episode page — plus a small **sponsors** module you manage from the podcast settings, chapters generated from the show notes, an **outro per podcast** that you switch on or off per episode, and writing as the podcast you are looking at.

> **Deutsch, kurz:** podcast-inline ersetzt die öffentlichen Podcast-Seiten von Castopod 1.15.6 durch ein neues Layout: Beschreibung groß oben mit Cover, alle Folgen als große Kacheln (drei pro Reihe), eine neue Folgenseite mit klickbaren Zeitstempeln, ein Sponsoren-Bereich (bis zu sechs Logos), den man in den Podcast-Einstellungen pflegt, Kapitel aus den Shownotes (Zeilen, die mit `00:12:34` beginnen, werden per spark-Kommando zu echten Kapiteln für Podcast-Apps), einen Abspann je Podcast, den man je Folge per Haken anhängt (das Original bleibt unverändert, siehe unten „Abspann“) und Schreiben im Namen des Podcasts, dessen Seite man gerade ansieht. Die Texte auf den Seiten sind deutsch. Installation: zehn Verzeichnisse in den Castopod-Container einhängen (siehe unten). Läuft seit Oktober 2026 auf [podcast.pingpong-workshops.de](https://podcast.pingpong-workshops.de/@bamtalk).

Live example: <https://podcast.pingpong-workshops.de/@bamtalk>

![Podcast home page: banner, title and description in large type, big cover](docs/screenshots/home-desktop.jpg)

| Episodes as large tiles | On the phone |
|---|---|
| ![Episode grid, three per row, with Play and Details](docs/screenshots/episode-grid.jpg) | ![Home page on a phone: cover above title and description](docs/screenshots/home-phone.jpg) |

*Screenshots: our podcast BAM:TALK, used with permission of the hosts.*

## What it does

**Podcast home page** (`/@handle` and `/@handle/episodes`)
- Banner on top; the round avatar over the banner is gone.
- Header section: podcast title and the full description in large type, a large cover next to it, sponsor logos under the cover.
- Three buttons: **Newest episode** (opens it and starts playback; falls back to a highlighted play button where the browser blocks autoplay), **Subscribe**, **Write to us**.
- **Episodes** as a grid of large tiles — three per row on desktop, two on tablet, one on phone — newest first. Each tile: cover, date · duration, title, excerpt, *Play* (Castopod's own player) and *Details*.
- **Write to us**: a mail button to the owner address (only if the address is not hidden from the feed), followed by Castopod's activity stream with its original action bar (reply, share, favourite — via the Fediverse).
- **Subscribe**: one button per podcast app you have marked visible under *Broadcast → Podcast apps*, plus the RSS feed with a copy button.
![Subscribe section: podcast apps and RSS feed with copy button](docs/screenshots/subscribe.png)

- Castopod's sidebar becomes the footer (social links, pages, copyright, “Powered by Castopod”).
- `/@handle/about` redirects to the home page (the description now lives there).

**Episode page** (`/@handle/episodes/<slug>`, also `/activity`, `/chapters`, `/transcript`)
- Banner, large episode image with sponsors below, title, date · duration · number, *Play*, *Subscribe*, *Share* (copies the link).
- Show notes in large type; timestamps like `00:12:34` in the notes become clickable and seek the player.
- Chapters and transcript inline (if present), comments with Castopod's original partials, three more episodes.

![Episode page header: episode image, title, date and duration, Play, Subscribe and Share](docs/screenshots/episode-page.jpg)

**Sponsors module**
- New section *Sponsors* at the bottom of the podcast settings: **+** adds a logo (JPG, PNG or WebP, max. 5 MB) with an optional https link, **−** removes it. Up to six per podcast; requires the podcast's *edit* permission.
- Layout adapts: 1 logo centred, 2–4 two per row, 5–6 three per row (two per row on phones). Logos are fitted, never cropped.
- Images are stored through Castopod's own media handling (local or S3) under `sponsors/<handle>/`; removing a sponsor deletes exactly its two files.

**Chapters from the show notes**
- Write the chapters straight into the episode description, one per line, each line starting with the time in `HH:MM:SS` (or `H:MM:SS`), then the title — e.g. `00:12:34 Interview with Anna`. Text above or below the list (dates, times like “7:30 pm”, links) is ignored.
- `php spark kapitel:aus-shownotes` turns these lines into real Castopod chapters (JSON chapters 1.2.0, `podcast:chapters` in the feed) through Castopod's own media handling. Chapters uploaded in the admin are never touched; if the timestamps change, the chapters follow, if they are removed, the generated chapters go. `--trocken` (dry run) lists what would happen, `--podcast=<handle>` and `--folge=<id>` narrow it down.
- Optional: run it periodically from the host's cron, e.g. every 15 minutes: `*/15 * * * * flock -n /tmp/castopod-kapitel.lock docker exec -u www-data castopod php /app/spark kapitel:aus-shownotes >> /var/log/castopod-kapitel.log 2>&1`. Exit codes: 0 ok, 1 error, 2 another run holds the lock, 3 warning.
- On the episode page, generated chapters appear as clickable timestamps in the show notes (no duplicate chapter list); uploaded chapters keep their own list.

**Outro per podcast, switched per episode**
- In the podcast settings, upload an outro (WAV, MP3 or M4A). Each episode gets a checkbox *Append outro*. Ticked, a copy of the episode with the outro at the end is built in the background and the episode switches to it — feed (`length`, duration), player, Apple Podcasts, Spotify and statistics all follow, with no change to Castopod's core. Unticked, the episode switches back to the original. **The original file is never modified or deleted.**
- The outro is matched to the episode's loudness (EBU R128, true peak limited to −1 dBTP) and appended without re-encoding the episode. MP3 episodes only; for other formats the checkbox explains why it is not available.
- If an episode's audio already ends with the current outro (cross-correlation over the last three minutes), no copy is built, so it never plays twice.
- Per podcast you choose whether new episodes start with the box ticked.
- Old copies are **never deleted automatically**. `php spark abspann:aufraeumen` lists them (episode, role, date, size); `--loeschen` deletes. `php spark abspann:bauen --folge <id> --neu` rebuilds one copy.
- Builds start right away from the admin. Run `abspann:bauen` from the host's cron as a safety net for builds that got lost (container restart, storage briefly unavailable, episodes created via API or import), e.g. `*/10 * * * * flock -n /tmp/castopod-abspann.lock docker exec -u www-data castopod php /app/spark abspann:bauen >> /var/log/castopod-abspann.log 2>&1`. Exit codes: 0 ok, 1 error, 3 warning.
- Needs `ffmpeg` in the container (the official image has it). Works with local and S3 storage.

**When do Apple and Spotify get the version with the outro?**
- *New episode, box ticked before publishing* (the normal case): on first publication the episode is held back until the copy is ready — it is missing from the feed and its audio URL answers `503 Retry-After` for those few seconds. Apps only ever see the version with the outro. The episode page and the Fediverse post may already be visible during that time.
- *Episode already published, box ticked (or audio replaced) afterwards:* the episode stays in the feed and plays the original until the copy is ready, then switches. The audio URL stays the same; only file size and duration in the feed change. Apps that stream from your server get the new file. Apple Podcasts is likely to re-fetch; **Spotify ingests a copy of each episode and may keep the old version.** If it matters, tick the box before you publish.

> **Deutsch, kurz – Abspann:** In den Podcast-Einstellungen einen Abspann hochladen, an jeder Folge per Haken anhängen oder nicht. Mit Haken entsteht eine Kopie mit Abspann, und die Folge schaltet auf sie um. Ohne Haken läuft wieder das Original, das nie verändert oder gelöscht wird. Bei einer **neuen** Folge mit Haken wird beim ersten Veröffentlichen gewartet, bis die Kopie fertig ist (ein paar Sekunden). Apple und Spotify bekommen deshalb von Anfang an die Fassung mit Abspann. Wird der Haken erst bei einer **schon veröffentlichten** Folge gesetzt, bleibt die Adresse gleich und nur die Datei dahinter wechselt. Apple lädt in der Regel neu, Spotify behält möglicherweise seine alte Kopie. Darum den Haken am besten vor dem Veröffentlichen setzen. Liegt der Abspann schon im Audio, wird keine Kopie gebaut. Alte Kopien werden nur auf ausdrücklichen Befehl gelöscht.

**Writing as the podcast you are looking at**
- Logged in, the post editor on a podcast's home page and the comment editor on its episode pages write **as that podcast** — not as whatever podcast is selected under Castopod's *Interact as*. The editor shows only to users who may interact as that podcast (Castopod roles *admin* and *editor*). Visitors see Castopod's remote interaction as before.

**Typography:** headings in *Bricolage Grotesque*, body text in *Figtree* (both SIL OFL, shipped locally, no external requests).

## Requirements

- **Castopod 1.15.6** (Docker image `castopod/castopod:1.15.6`; built on 1.15.5, which works as well). Pin the image tag — this theme replaces whole template directories, and a newer Castopod may change the originals underneath.
- The page texts are **German**.

## Installation (Docker)

1. Clone this repository next to your Castopod `docker-compose.yml`, checked out on a release tag:
   ```bash
   git clone https://github.com/Lennart-Pingpong/castopod-podcast-inline.git
   cd castopod-podcast-inline && git checkout <release-tag> && cd ..
   ```
2. Add the ten mounts to the Castopod service (see [`docker-compose.example.yml`](docker-compose.example.yml)): the three theme directories plus `modules/Config`, `Database`, `Sponsors`, `Commands`, `Kapitel`, `Schreiben` and `Abspann`. Mount **whole directories**, not single files, and mount themes and modules **together** — the templates use the modules (without them every podcast page fails).
3. `docker compose up -d castopod`. On start, Castopod's bootstrap runs the database migrations (it creates the tables `cp_podcast_sponsors`, `cp_kapitel_herkunft` and four `abspann` tables) and clears the cache. **Back up your database first** (with `--routines`, Castopod relies on three stored procedures).
4. If you use a page cache (Redis), clear it once more: `docker exec -u www-data castopod php /app/spark cache:clear`.

**Rollback:** remove all ten mounts and restart (never only the modules — the templates need them). The original Castopod comes back; the extra tables do no harm. Generated chapters stay attached to their episodes as ordinary Castopod chapters. Episodes switched to an outro copy keep playing that copy; switch them back (untick) before rolling back if you want the originals.

## Updating Castopod

`themes/` contains complete copies of Castopod's `cp_app` and `cp_admin` theme directories with our changes on top. Before moving to a newer Castopod, compare the new image's originals with the current version and carry over any upstream changes. Releases of this repository state which Castopod version they were built and tested against.

## License

**AGPL-3.0** — see [LICENSE](LICENSE). The templates are derived from [Castopod](https://code.castopod.org/adaures/castopod) by Ad Aures (AGPL-3.0). If you run a modified version as a service, the AGPL requires you to offer its source to your users. Fonts: SIL Open Font License 1.1, see [`fonts-lizenzen/`](fonts-lizenzen/).

## About

Built by [PingPong Workshops](https://pingpong-workshops.de) for our own podcasts and shared in the hope it is useful. Issues and suggestions welcome; ideas that belong in Castopod itself go to the [Castopod project](https://code.castopod.org/adaures/castopod).
