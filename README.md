# podcast-inline – a modern public theme for Castopod

**A redesigned public podcast page for [Castopod](https://castopod.org) 1.15.5:** the show description up front in large, readable type, a big cover, all episodes as large tiles, a clean episode page — plus a small **sponsors** module you manage from the podcast settings, chapters generated from the show notes, and writing as the podcast you are looking at.

> **Deutsch, kurz:** podcast-inline ersetzt die öffentlichen Podcast-Seiten von Castopod 1.15.5 durch ein neues Layout: Beschreibung groß oben mit Cover, alle Folgen als große Kacheln (drei pro Reihe), eine neue Folgenseite mit klickbaren Zeitstempeln, ein Sponsoren-Bereich (bis zu sechs Logos), den man in den Podcast-Einstellungen pflegt, Kapitel aus den Shownotes (Zeilen, die mit `00:12:34` beginnen, werden per spark-Kommando zu echten Kapiteln für Podcast-Apps) und Schreiben im Namen des Podcasts, dessen Seite man gerade ansieht. Die Texte auf den Seiten sind deutsch. Installation: neun Verzeichnisse in den Castopod-Container einhängen (siehe unten). Läuft seit Oktober 2026 auf [podcast.pingpong-workshops.de](https://podcast.pingpong-workshops.de/@bamtalk).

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

**Writing as the podcast you are looking at**
- Logged in, the post editor on a podcast's home page and the comment editor on its episode pages write **as that podcast** — not as whatever podcast is selected under Castopod's *Interact as*. The editor shows only to users who may interact as that podcast (Castopod roles *admin* and *editor*). Visitors see Castopod's remote interaction as before.

**Typography:** headings in *Bricolage Grotesque*, body text in *Figtree* (both SIL OFL, shipped locally, no external requests).

## Requirements

- **Castopod 1.15.5** (Docker image `castopod/castopod:1.15.5`). Pin the image tag — this theme replaces whole template directories, and a newer Castopod may change the originals underneath.
- The page texts are **German**.

## Installation (Docker)

1. Clone this repository next to your Castopod `docker-compose.yml`, checked out on a release tag:
   ```bash
   git clone https://github.com/Lennart-Pingpong/castopod-podcast-inline.git
   cd castopod-podcast-inline && git checkout <release-tag> && cd ..
   ```
2. Add the nine mounts to the Castopod service (see [`docker-compose.example.yml`](docker-compose.example.yml)): the three theme directories plus `modules/Config`, `Database`, `Sponsors`, `Commands`, `Kapitel` and `Schreiben`. Mount **whole directories**, not single files, and mount themes and modules **together** — the templates use the modules (without them every podcast page fails).
3. `docker compose up -d castopod`. On start, Castopod's bootstrap runs the database migrations (it creates the tables `cp_podcast_sponsors` and `cp_kapitel_herkunft`) and clears the cache. **Back up your database first** (with `--routines`, Castopod relies on three stored procedures).
4. If you use a page cache (Redis), clear it once more: `docker exec -u www-data castopod php /app/spark cache:clear`.

**Rollback:** remove all nine mounts and restart (never only the modules — the templates need them). The original Castopod comes back; the extra tables do no harm. Generated chapters stay attached to their episodes as ordinary Castopod chapters.

## Updating Castopod

`themes/` contains complete copies of Castopod's `cp_app` and `cp_admin` theme directories with our changes on top. Before moving to a newer Castopod, compare the new image's originals with 1.15.5 and carry over any upstream changes. Releases of this repository state which Castopod version they were built and tested against.

## License

**AGPL-3.0** — see [LICENSE](LICENSE). The templates are derived from [Castopod](https://code.castopod.org/adaures/castopod) by Ad Aures (AGPL-3.0). If you run a modified version as a service, the AGPL requires you to offer its source to your users. Fonts: SIL Open Font License 1.1, see [`fonts-lizenzen/`](fonts-lizenzen/).

## About

Built by [PingPong Workshops](https://pingpong-workshops.de) for our own podcasts and shared in the hope it is useful. Issues and suggestions welcome; ideas that belong in Castopod itself go to the [Castopod project](https://code.castopod.org/adaures/castopod).
