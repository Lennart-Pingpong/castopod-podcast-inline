<?php
/**
 * podcast-inline: Inhalt der Podcast-Startseite.
 *
 * Wird von podcast/activity.php (Route /@handle) UND podcast/episodes.php
 * (Route /@handle/episodes) eingebunden. Die Controller liefern je Route
 * unterschiedliche Daten (Aktivitäten: $posts; Folgen: nur das Jahr des
 * Standard-Filters). Deshalb holt diese Vorlage Folgen und Beiträge selbst.
 * Beide Routen haben eigene Seitencache-Namen (page_podcast#<id>_activity…,
 * …_episodes…); Castopod leert beide beim Veröffentlichen einer Folge und bei
 * jedem Beitrag (deleteMatching "page_podcast#<id>*").
 */

use App\Models\EpisodeModel;
use App\Models\PostModel;

// Alle veröffentlichten Folgen, neueste zuerst (auch bei Podcast-Typ "serial").
$folgen = (new EpisodeModel())->getPodcastEpisodes($podcast->id, $podcast->type);
usort($folgen, static fn ($a, $b): int => $b->published_at->getTimestamp() <=> $a->published_at->getTimestamp());
$neueste = $folgen[0] ?? null;

$beitraege = $posts ?? (new PostModel())->getActorPublishedPosts($podcast->actor_id);
?>
<?= view('podcast-inline/_kopf', [
    'podcast' => $podcast,
    'neueste' => $neueste,
]) ?>

<section id="episoden" class="pi-abschnitt" aria-labelledby="pi-episoden-titel">
    <h2 id="pi-episoden-titel" class="pi-h2">Episoden</h2>
    <?php if ($folgen === []): ?>
        <p class="pi-leer" data-pi="leer">Hier erscheint bald die erste Folge. Abonniere den Podcast, dann verpasst du sie nicht.</p>
    <?php else: ?>
        <div class="pi-raster" data-pi="raster">
            <?php foreach ($folgen as $folge): ?>
                <?= view('podcast-inline/_kachel', [
                    'episode' => $folge,
                    'podcast' => $podcast,
                ]) ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?= view('podcast-inline/_schreib_uns', [
    'podcast'   => $podcast,
    'beitraege' => $beitraege,
]) ?>

<?= view('podcast-inline/_abonnieren', [
    'podcast' => $podcast,
]) ?>
