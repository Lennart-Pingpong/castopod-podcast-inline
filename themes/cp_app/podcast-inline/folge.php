<?php
/**
 * podcast-inline: die Einzelfolge (Plan „Einzelfolge", Vorbild Podigee).
 *
 * Eingebunden von episode/comments.php, activity.php, chapters.php, transcript.php –
 * alle vier Routen zeigen dieselbe Seite. Kapitel und Transkript holt diese Vorlage
 * selbst (der Controller lädt sie nur auf ihren eigenen Routen).
 * Gesperrte Premium-Folgen erreichen diese Vorlage nicht: Castopods
 * PodcastUnlockFilter leitet vorher auf das Freischalt-Formular um. Deshalb wie im
 * Original: Play-Knopf immer, Premium-Hinweis über podcast/_partials/premium_banner.
 *
 * @var \App\Entities\Podcast $podcast
 * @var \App\Entities\Episode $episode
 * @var string $fokus  '' | 'beitraege' | 'kapitel' | 'transkript' (intern auch 'shownotes')
 */

use App\Models\EpisodeModel;

$fokus ??= '';

$datum = (new IntlDateFormatter('de_DE', IntlDateFormatter::NONE, IntlDateFormatter::NONE, null, null, 'd. MMMM yyyy'))
    ->format($episode->published_at->getTimestamp());
$sekunden = (int) round($episode->audio->duration);
$minuten = intdiv($sekunden + 30, 60);
$dauer = $minuten >= 60
    ? sprintf('%d Std. %d Min.', intdiv($minuten, 60), $minuten % 60)
    : sprintf('%d Min.', max(1, $minuten));
$nummer = $episode->number !== null
    ? ($episode->season_number !== null ? sprintf('Staffel %d · Folge %d', $episode->season_number, $episode->number) : sprintf('Folge %d', $episode->number))
    : null;

// Kapitel und Transkript wie EpisodeController::chapters()/transcript(), aber auf jeder Route.
// Fällt der Speicher aus, fehlt nur der Abschnitt – nicht die ganze Folgenseite.
$lies = static function (?string $schluessel): ?array {
    if ($schluessel === null || $schluessel === '') {
        return null;
    }
    try {
        $inhalt = service('file_manager')->getFileContents($schluessel);
    } catch (Throwable $e) {
        log_message('error', 'podcast-inline: {key} nicht lesbar: {msg}', ['key' => $schluessel, 'msg' => $e->getMessage()]);

        return null;
    }
    $daten = is_string($inhalt) ? json_decode($inhalt, true) : null;

    return is_array($daten) ? $daten : null;
};
// Kapitel, die `spark kapitel:aus-shownotes` aus den Shownotes erzeugt hat, stehen schon als
// klickbare Zeitstempel in den Shownotes – kein zweiter Block. Eigener Block nur für hochgeladene.
$kapitelAuto = false;
if ($episode->chapters_id !== null) {
    try {
        $kapitelAuto = \Modules\Kapitel\Abgleich::istAutomatisch((int) $episode->chapters_id);
    } catch (Throwable $e) {
        log_message('error', 'podcast-inline: Kapitel-Herkunft nicht lesbar: {msg}', ['msg' => $e->getMessage()]);
    }
}
if ($kapitelAuto && $fokus === 'kapitel') {
    $fokus = 'shownotes'; // /chapters springt dann zu den Shownotes
}
$kapitel = [];
foreach (($kapitelAuto ? [] : ($lies($episode->chapters?->file_key)['chapters'] ?? [])) as $k) {
    if ((isset($k['toc']) && $k['toc'] !== true) || ! isset($k['startTime'])) {
        continue;
    }
    $kapitel[] = $k;
}
$transkript = $episode->transcript;
$untertitel = $transkript !== null ? ($lies($transkript->json_key) ?? []) : [];

// Weitere Folgen: die Nachbarn in der Zeitfolge, abwechselnd neuer/älter, dann neueste zuerst.
$alle = (new EpisodeModel())->getPodcastEpisodes($podcast->id, $podcast->type);
usort($alle, static fn ($a, $b): int => $b->published_at->getTimestamp() <=> $a->published_at->getTimestamp());
$hier = array_search($episode->id, array_map(static fn ($e): int => $e->id, $alle), true);
$weitere = [];
if ($hier !== false) {
    for ($abstand = 1; count($weitere) < 3 && $abstand < count($alle); $abstand++) {
        foreach ([$hier - $abstand, $hier + $abstand] as $i) {
            if (isset($alle[$i]) && count($weitere) < 3) {
                $weitere[$i] = $alle[$i];
            }
        }
    }
    ksort($weitere);
}

$mailSichtbar = ! $podcast->is_owner_email_removed_from_feed && trim((string) $podcast->owner_email) !== '';
$fediAdresse = '@' . $podcast->actor->username . '@' . $podcast->actor->domain;
$kommentare = $episode->comments;
$beitraege = $episode->posts;
$zeit = static fn (float|int $s): string => format_duration((int) $s);
?>
<div class="pi-folge" data-pi="folge" data-pi-fokus="<?= esc($fokus, 'attr') ?>">
<section class="pi-folge-kopf" aria-labelledby="pi-folge-titel">
    <div class="pi-folge-bildspalte">
        <div class="pi-folge-bild" data-pi="folgenbild">
            <img src="<?= $episode->cover->large_url ?>" alt="<?= esc($episode->title) ?>" width="360" height="360" />
            <?php if ($episode->is_premium): ?>
                <?= icon('exchange-dollar-fill', [
                    'class' => 'pi-kachel-premium',
                ]) ?>
            <?php endif; ?>
            <?= explicit_badge($episode->parental_advisory === 'explicit', 'pi-folge-explicit rounded bg-black/75 text-accent-contrast') ?>
        </div>
        <?= view('podcast-inline/_sponsoren', [
            'podcast' => $podcast,
        ]) ?>
    </div>
    <div class="pi-folge-text">
        <a class="pi-folge-podcast" data-pi="podcast-link" href="<?= $podcast->link ?>"><?= esc($podcast->title) ?></a>
        <h1 id="pi-folge-titel" class="pi-h1 pi-folge-h1" data-pi="titel"><?= esc($episode->title) ?></h1>
        <p class="pi-folge-meta" data-pi="meta">
            <time data-pi="datum" datetime="<?= $episode->published_at->format(DateTime::ATOM) ?>"><?= esc($datum) ?></time>
            <span aria-hidden="true">·</span>
            <time data-pi="dauer" datetime="PT<?= $sekunden ?>S"><?= $dauer ?></time>
            <?php if ($nummer !== null): ?>
                <span aria-hidden="true">·</span>
                <span data-pi="nummer"><?= $nummer ?></span>
            <?php endif; ?>
        </p>
        <div class="pi-knoepfe">
            <span class="pi-play pi-play--gross" data-pi="folge-play">
                <play-episode-button
                    id="<?= $episode->id ?>"
                    imageSrc="<?= $episode->cover->thumbnail_url ?>"
                    title="<?= esc($episode->title) ?>"
                    podcast="<?= esc($podcast->title) ?>"
                    src="<?= $episode->audio_web_url ?>"
                    mediaType="<?= $episode->audio->file_mimetype ?>"
                    playLabel="<?= lang('Common.play_episode_button.play') ?>"
                    playingLabel="<?= lang('Common.play_episode_button.playing') ?>"></play-episode-button>
                <span class="pi-play-text">Abspielen</span>
            </span>
            <a class="pi-knopf" data-pi="zu-abonnieren" href="<?= $podcast->link ?>#abonnieren">Abonnieren</a>
            <button type="button" class="pi-knopf" data-pi="teilen" data-url="<?= esc($episode->link, 'attr') ?>">Teilen</button>
            <span class="pi-teilen-status" data-pi="teilen-status" role="status" aria-live="polite"></span>
        </div>
        <label class="pi-teilen-feld" data-pi="teilen-feld" hidden>
            <span>Link zum Kopieren:</span>
            <input type="text" readonly value="<?= esc($episode->link, 'attr') ?>" />
        </label>
        <?php if ($episode->persons !== [] || $episode->location): ?>
            <div class="pi-folge-extras">
                <?php if ($episode->persons !== []): ?>
                    <button type="button" class="pi-folge-personen" data-toggle="persons-list" data-toggle-class="hidden">
                        <?= lang('Episode.persons', [
                            'personsCount' => count($episode->persons),
                        ]) ?>
                    </button>
                <?php endif; ?>
                <?php if ($episode->location): ?>
                    <?= location_link($episode->location, 'pi-folge-ort') ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<section id="shownotes" class="pi-abschnitt pi-abschnitt--nah" aria-labelledby="pi-shownotes-titel">
    <h2 id="pi-shownotes-titel" class="pi-h2">Shownotes</h2>
    <div class="pi-lesetext pi-shownotes" data-pi="shownotes" data-dauer="<?= $sekunden ?>"><?= $episode->getDescriptionHtml('-+Website+-') ?></div>
</section>

<?php if ($kapitel !== []): ?>
    <section id="kapitel" class="pi-abschnitt pi-abschnitt--nah" aria-labelledby="pi-kapitel-titel">
        <h2 id="pi-kapitel-titel" class="pi-h2">Kapitel</h2>
        <ol class="pi-kapitel" data-pi="kapitel">
            <?php foreach ($kapitel as $k): ?>
                <li>
                    <button type="button" class="pi-zeit" data-pi-zeit="<?= (float) $k['startTime'] ?>"><?= $zeit($k['startTime']) ?></button>
                    <span class="pi-kapitel-titel"><?= esc($k['title'] ?? '') ?></span>
                    <?php if (! empty($k['url'])): ?>
                        <a class="pi-kapitel-link" href="<?= esc($k['url'], 'attr') ?>" target="_blank" rel="noopener noreferrer">Link</a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
    </section>
<?php endif; ?>

<?php if ($transkript !== null): ?>
    <section id="transkript" class="pi-abschnitt pi-abschnitt--nah" aria-labelledby="pi-transkript-titel">
        <h2 id="pi-transkript-titel" class="pi-h2">Transkript</h2>
        <details class="pi-transkript" data-pi="transkript"<?= $fokus === 'transkript' ? ' open' : '' ?>>
            <summary class="pi-knopf">Transkript anzeigen</summary>
            <div class="pi-transkript-text pi-schmal">
                <?php
                // wie episode/transcript.php: aufeinanderfolgende Einträge desselben Sprechers zusammenfassen
                $bloecke = [];
                foreach ($untertitel as $u) {
                    $sprecher = $u['speaker'] ?? '';
                    $letzter = array_key_last($bloecke);
                    if ($sprecher !== '' && $letzter !== null && $bloecke[$letzter]['sprecher'] === $sprecher) {
                        $bloecke[$letzter]['text'] .= ' ' . ($u['text'] ?? '');
                        continue;
                    }
                    $bloecke[] = ['start' => $u['startTime'] ?? null, 'sprecher' => $sprecher, 'text' => $u['text'] ?? ''];
                }
                ?>
                <?php foreach ($bloecke as $b): ?>
                    <p>
                        <?php if ($b['start'] !== null): ?>
                            <button type="button" class="pi-zeit" data-pi-zeit="<?= (float) $b['start'] ?>"><?= $zeit($b['start']) ?></button>
                        <?php endif; ?>
                        <?php if ($b['sprecher'] !== ''): ?>
                            <strong><?= esc($b['sprecher']) ?></strong>
                        <?php endif; ?>
                        <?= esc($b['text']) ?>
                    </p>
                <?php endforeach; ?>
                <p><a class="pi-knopf pi-knopf--klein" href="<?= $transkript->file_url ?>" target="_blank" download="" rel="noopener noreferrer"><?= lang('Episode.download_transcript', [
                    'extension' => '.' . $transkript->file_extension,
                ]) ?></a></p>
            </div>
        </details>
    </section>
<?php endif; ?>

<section id="schreib-uns" class="pi-abschnitt" aria-labelledby="pi-schreib-uns-titel">
    <h2 id="pi-schreib-uns-titel" class="pi-h2">Schreib uns</h2>
    <div class="pi-lesetext pi-schmal">
        <p>Wie hat dir die Folge gefallen? Fragen, Lob, Themenwünsche – wir freuen uns über deine Nachricht.</p>
    </div>
    <?php if ($mailSichtbar): ?>
        <p class="pi-knoepfe">
            <a class="pi-knopf pi-knopf--primaer" data-pi="mail" href="mailto:<?= esc($podcast->owner_email, 'attr') ?>?subject=<?= rawurlencode($episode->title) ?>">Schreib uns eine Mail</a>
        </p>
    <?php endif; ?>

    <h3 class="pi-h3">Kommentare</h3>
    <p class="pi-hinweis">Du bist im Fediverse (z.&nbsp;B. Mastodon)? Folge <strong><?= esc($fediAdresse) ?></strong> und antworte auf unseren Beitrag zur Folge – deine Antwort erscheint hier.</p>

    <?php if (\Modules\Schreiben\Recht::darfKommentar($podcast->id)): ?>
        <?php // aus episode/comments.php (Castopod 1.15.5); Etappe 4: schreibt immer als DIESER Podcast?>
        <?= view('_message_block') ?>
        <form action="<?= route_to('pi-kommentar', esc($podcast->handle), esc($episode->slug)) ?>" method="POST" data-pi="kommentar-editor" class="flex p-4 mb-4 shadow bg-elevated gap-x-2 rounded-conditional-2xl pi-schmal">
            <?= csrf_field() ?>
            <img src="<?= $podcast->actor->avatar_image_url ?>" alt="<?= esc($podcast->actor->display_name) ?>" data-pi="schreibt-als" class="w-10 h-10 rounded-full aspect-square" loading="lazy" />
            <div class="flex flex-col flex-1 min-w-0 gap-y-2">
                <Forms.Textarea
                    name="message"
                    required="true"
                    placeholder="<?= lang('Comment.form.episode_message_placeholder') ?>"
                    rows="2" />
                <?php // @icon("send-plane-2-fill")?>
                <Button class="self-end" variant="primary" size="small" type="submit" iconRight="send-plane-2-fill"><?= lang('Comment.form.submit') ?></Button>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($kommentare === []): ?>
        <p class="pi-leer" data-pi="kommentare-leer">Noch keine Kommentare.</p>
    <?php else: ?>
        <div class="pi-kommentare pi-schmal" data-pi="kommentare">
            <?php foreach ($kommentare as $comment): ?>
                <?= view('episode/_partials/comment', [
                    'comment' => $comment,
                    'podcast' => $podcast,
                ]) ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($beitraege !== []): ?>
        <h3 id="beitraege" class="pi-h3">Beiträge zur Folge</h3>
        <div class="pi-beitraege pi-schmal" data-pi="beitraege">
            <?php foreach ($beitraege as $key => $post): ?>
                <?= view('post/_partials/card', [
                    'index'   => $key,
                    'post'    => $post,
                    'podcast' => $podcast,
                ]) ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php if ($episode->persons !== []): ?>
    <?= view('_persons_modal', [
        'title' => lang('Episode.persons_list', [
            'episodeTitle' => esc($episode->title),
        ]),
        'persons' => $episode->persons,
    ]) ?>
<?php endif; ?>

<section id="weitere-folgen" class="pi-abschnitt" aria-label="Weitere Folgen">
    <?php // Ohne andere Folgen (z. B. Turmgespräche mit einer Folge) keine leere Überschrift, nur der Link?>
    <?php if ($weitere !== []): ?>
        <h2 class="pi-h2">Weitere Folgen</h2>
        <div class="pi-raster" data-pi="weitere">
            <?php foreach ($weitere as $folge): ?>
                <?php // saveData false: sonst bliebe $episode = letzte Kachel in den View-Daten hängen?>
                <?= view('podcast-inline/_kachel', [
                    'episode' => $folge,
                    'podcast' => $podcast,
                ], [
                    'saveData' => false,
                ]) ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <p class="pi-knoepfe pi-alle">
        <a class="pi-knopf" data-pi="alle-episoden" href="<?= $podcast->link ?>#episoden">Alle Episoden</a>
    </p>
</section>
</div>
