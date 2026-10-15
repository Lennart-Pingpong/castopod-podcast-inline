<?php
/**
 * podcast-inline: eine Folgen-Kachel.
 * Eigenständig, damit Etappe 2 (Einzelfolge, "Weitere Folgen") sie wiederverwenden kann.
 *
 * Erwartet: $episode (veröffentlicht), $podcast.
 * Play nutzt Castopods <play-episode-button> (startet den Player unten wie bisher).
 *
 * @var \App\Entities\Episode $episode
 * @var \App\Entities\Podcast $podcast
 */

$datum = (new IntlDateFormatter('de_DE', IntlDateFormatter::NONE, IntlDateFormatter::NONE, null, null, 'd. MMM yyyy'))
    ->format($episode->published_at->getTimestamp());
$sekunden = (int) round($episode->audio->duration);
$minuten = intdiv($sekunden + 30, 60);
$dauer = $minuten >= 60
    ? sprintf('%d Std. %d Min.', intdiv($minuten, 60), $minuten % 60)
    : sprintf('%d Min.', max(1, $minuten));
$gesperrt = $episode->is_premium && ! is_unlocked($podcast->handle);
?>
<article class="pi-kachel" data-pi="kachel" data-episode-id="<?= $episode->id ?>">
    <a class="pi-kachel-bild" href="<?= $episode->link ?>" tabindex="-1" aria-hidden="true">
        <img src="<?= $episode->cover->medium_url ?>"
            srcset="<?= $episode->cover->medium_url ?> 320w, <?= $episode->cover->large_url ?> 1024w"
            sizes="(min-width: 1024px) 380px, (min-width: 640px) 50vw, 100vw"
            alt="" width="320" height="320" loading="lazy" />
        <?php if ($episode->is_premium): ?>
            <?= icon('exchange-dollar-fill', [
                'class' => 'pi-kachel-premium',
            ]) ?>
        <?php endif; ?>
    </a>
    <div class="pi-kachel-text">
        <p class="pi-kachel-meta">
            <time datetime="<?= $episode->published_at->format(DateTime::ATOM) ?>"><?= esc($datum) ?></time>
            <span aria-hidden="true">·</span>
            <time datetime="PT<?= $sekunden ?>S"><?= $dauer ?></time>
        </p>
        <h3 class="pi-kachel-titel"><a href="<?= $episode->link ?>" data-pi="kachel-titel"><?= esc($episode->title) ?></a></h3>
        <?php
        // Auszug: Castopods $episode->description klebt Absätze/Zeilen zusammen („…der Folge00:02:53 …“,
        // strip_tags ohne Trenner). Vor Block-Tags und <br> ein Leerzeichen, dann wie Castopod verdichten.
        $auszug = trim((string) preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags((string) preg_replace(
            '~<(?:br|/?(?:p|li|ul|ol|div|h[1-6]|blockquote|tr))\b[^>]*>~i',
            ' $0',
            (string) $episode->description_html,
        )), ENT_QUOTES | ENT_HTML5)));
        ?>
        <p class="pi-kachel-auszug" data-pi="auszug"><?= esc($auszug) ?></p>
        <div class="pi-kachel-knoepfe">
            <?php if ($gesperrt): ?>
                <a class="pi-knopf pi-knopf--klein pi-knopf--primaer" href="<?= $episode->link ?>"><?= icon('lock-fill') ?> <?= lang('PremiumPodcasts.unlock_episode') ?></a>
            <?php else: ?>
                <span class="pi-play" data-pi="play">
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
            <?php endif; ?>
            <a class="pi-knopf pi-knopf--klein" data-pi="details" href="<?= $episode->link ?>">Details</a>
        </div>
    </div>
</article>
