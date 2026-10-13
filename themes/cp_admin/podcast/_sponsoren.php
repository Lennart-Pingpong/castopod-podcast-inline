<?php declare(strict_types=1);

/**
 * castpod-patches: Abschnitt „Sponsoren“ in cp-admin/podcasts/<id>/edit.
 *
 * Steht AUSSERHALB von #podcast-edit-form (verschachtelte Formulare sind ungültig):
 * jedes − und das + sind eigene kleine POST-Formulare mit CSRF.
 * Daten holt die Vorlage selbst, weil Castopods Controller nicht überschreibbar ist.
 *
 * @var \App\Entities\Podcast $podcast
 */

use Modules\Sponsors\Models\SponsorModel;

$sponsoren = (new SponsorModel())->getForPodcast($podcast->id);
$voll = count($sponsoren) >= SponsorModel::MAX;
$fehler = session('sponsoren_fehler');
$cssDatei = FCPATH . 'podcast-inline/sponsoren-admin.css';
?>
<link rel="stylesheet" href="/podcast-inline/sponsoren-admin.css?v=<?= is_file($cssDatei) ? filemtime($cssDatei) : 0 ?>">
<div id="sponsoren" class="w-full max-w-xl mt-6 pi-sp-admin" data-sp="admin" data-sp-anzahl="<?= count($sponsoren) ?>">
<Forms.Section
    title="Sponsoren"
    subtitle="Bilder unter dem Podcast-Cover auf der Startseite und unter dem Folgenbild jeder Folge. Höchstens <?= SponsorModel::MAX ?>, Reihenfolge wie hinzugefügt." >

<?php if (session()->has('sponsoren_ok')): ?>
    <Alert variant="success" data-sp="ok"><?= esc(session('sponsoren_ok')) ?></Alert>
<?php endif; ?>
<?php if (is_array($fehler) && $fehler !== []): ?>
    <Alert variant="danger" data-sp="fehler">
        <ul>
        <?php foreach ($fehler as $meldung): ?>
            <li><?= esc($meldung) ?></li>
        <?php endforeach; ?>
        </ul>
    </Alert>
<?php endif; ?>

<?php if ($sponsoren === []): ?>
    <p class="text-sm text-skin-muted" data-sp="leer">Noch keine Sponsoren eingepflegt.</p>
<?php else: ?>
    <ul class="pi-sp-liste" data-sp="liste">
    <?php foreach ($sponsoren as $sponsor): ?>
        <li class="pi-sp-eintrag" data-sp="eintrag" data-sp-id="<?= $sponsor->id ?>">
            <span class="pi-sp-vorschau"><img src="<?= esc($sponsor->image->klein_url, 'attr') ?>" alt="Sponsor <?= $sponsor->position ?>" data-sp="vorschau" loading="lazy" /></span>
            <span class="pi-sp-link text-sm">
                <?php if ($sponsor->link_url !== null): ?>
                    <a href="<?= esc($sponsor->link_url, 'attr') ?>" target="_blank" rel="noopener" class="underline hover:no-underline"><?= esc($sponsor->link_url) ?></a>
                <?php else: ?>
                    <span class="text-skin-muted">ohne Link</span>
                <?php endif; ?>
            </span>
            <form action="<?= route_to('podcast-sponsor-delete', $podcast->id, $sponsor->id) ?>" method="POST"
                onsubmit="return confirm('Diesen Sponsor wirklich entfernen? Das Bild wird gelöscht.');">
                <?= csrf_field() ?>
                <button type="submit" class="pi-sp-minus" data-sp="minus" title="Sponsor entfernen" aria-label="Sponsor entfernen">−</button>
            </form>
        </li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>

<?php if ($voll): ?>
    <div class="pi-sp-plus-zeile">
        <button type="button" class="pi-sp-plus" data-sp="plus" disabled aria-describedby="pi-sp-voll">+</button>
        <p id="pi-sp-voll" class="text-sm text-skin-muted" data-sp="voll-hinweis">Es sind schon <?= SponsorModel::MAX ?> Sponsoren eingepflegt. Entferne einen, um ein neues Bild einzustellen.</p>
    </div>
<?php else: ?>
    <details class="pi-sp-neu" data-sp="neu"<?= is_array($fehler) && $fehler !== [] ? ' open' : '' ?>>
        <summary class="pi-sp-plus-zeile"><span class="pi-sp-plus" data-sp="plus" aria-hidden="true">+</span> <span class="font-semibold">Sponsor hinzufügen</span></summary>
        <form action="<?= route_to('podcast-sponsor-add', $podcast->id) ?>" method="POST" enctype="multipart/form-data" class="flex flex-col gap-4 mt-4" data-sp="form-neu">
            <?= csrf_field() ?>
            <Forms.Field
                name="bild"
                label="Bild"
                helper="JPG, PNG oder WebP, höchstens 5 MB. Wird eingepasst, nicht beschnitten."
                type="file"
                accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                required="true" />
            <Forms.Field
                name="link"
                type="url"
                label="Link (optional)"
                helper="https-Adresse; öffnet sich beim Klick auf das Bild in einem neuen Tab."
                placeholder="https://"
                value="<?= esc((string) old('link'), 'attr') ?>" />
            <Button variant="primary" type="submit" class="self-start" data-sp="speichern">Speichern</Button>
        </form>
    </details>
<?php endif; ?>

</Forms.Section>
</div>
