<?php
/**
 * podcast-inline: Sponsoren unter dem Cover (Startseite) bzw. dem Folgenbild (Einzelfolge).
 *
 * Gepflegt in cp-admin/podcasts/<id>/edit (Modul modules/Sponsors). Ohne Sponsoren
 * gibt die Vorlage nichts aus – kein leerer Block im DOM.
 * Raster: 1 → eins zentriert · 2–4 → 2 pro Reihe · 5–6 → 3 pro Reihe.
 * Bilder werden in gleich hohe Zellen eingepasst (object-fit: contain), nie beschnitten.
 *
 * Erwartet: $podcast.
 *
 * @var \App\Entities\Podcast $podcast
 */

use Modules\Sponsors\Models\SponsorModel;

$sponsoren = (new SponsorModel())->getForPodcast($podcast->id);
$anzahl = count($sponsoren);
if ($anzahl === 0) {
    return;
}

$spalten = $anzahl === 1 ? 1 : ($anzahl <= 4 ? 2 : 3);
?>
<div class="pi-sponsoren pi-sp-<?= $spalten ?>" data-pi="sponsoren" data-pi-spalten="<?= $spalten ?>">
<?php foreach ($sponsoren as $sponsor):
    $bild = $sponsor->image;
    $masse = $bild->sizes['klein'] ?? ['width' => '', 'height' => ''];
    $host = $sponsor->link_url === null ? null : parse_url($sponsor->link_url, PHP_URL_HOST);
    $alt = $host ? 'Sponsor: ' . preg_replace('/^www\./', '', $host) : 'Sponsor';
    $img = '<img src="' . esc($bild->klein_url, 'attr') . '" alt="' . esc($alt, 'attr') . '" width="' . $masse['width'] . '" height="' . $masse['height'] . '" loading="lazy" decoding="async" />';
    ?>
    <div class="pi-sp-zelle" data-pi="sponsor">
    <?php if ($sponsor->link_url !== null): ?>
        <a class="pi-sp-flaeche" href="<?= esc($sponsor->link_url, 'attr') ?>" target="_blank" rel="noopener"><?= $img ?></a>
    <?php else: ?>
        <span class="pi-sp-flaeche"><?= $img ?></span>
    <?php endif; ?>
    </div>
<?php endforeach; ?>
</div>
