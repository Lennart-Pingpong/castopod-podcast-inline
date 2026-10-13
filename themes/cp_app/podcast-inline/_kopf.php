<?php
/**
 * podcast-inline: Kopfbereich der Startseite.
 * Links Name + Beschreibung + drei Knöpfe, rechts das große Cover, darunter der Sponsoren-Platz.
 *
 * @var \App\Entities\Podcast $podcast
 * @var \App\Entities\Episode|null $neueste
 */
?>
<section class="pi-kopf" aria-labelledby="pi-podcast-titel">
    <div class="pi-kopf-text">
        <h1 id="pi-podcast-titel" class="pi-h1"><?= esc($podcast->title) ?></h1>
        <div class="pi-beschreibung pi-lesetext"><?= $podcast->description_html ?></div>
        <div class="pi-knoepfe">
            <?php if ($neueste !== null): ?>
                <a class="pi-knopf pi-knopf--primaer" data-pi="neueste" href="<?= $neueste->link ?>?abspielen=1">
                    <span aria-hidden="true">▶</span> Neueste Episode
                </a>
            <?php endif; ?>
            <a class="pi-knopf" data-pi="zu-abonnieren" href="#abonnieren">Abonnieren</a>
            <a class="pi-knopf" data-pi="zu-schreib-uns" href="#schreib-uns">Schreib uns</a>
        </div>
    </div>
    <div class="pi-kopf-bild">
        <img class="pi-cover" data-pi="cover"
            src="<?= $podcast->cover->large_url ?>"
            alt="<?= esc($podcast->title) ?>"
            width="420" height="420" />
        <?= view('podcast-inline/_sponsoren', [
            'podcast' => $podcast,
        ]) ?>
    </div>
</section>
