<?php declare(strict_types=1);

/**
 * castpod-patches: Abschnitt „Abspann“ in cp-admin/podcasts/<id>/edit.
 *
 * 03.12.2026, Abspann-Patch T1. Steht wie die Sponsoren AUSSERHALB von #podcast-edit-form
 * (verschachtelte Formulare sind ungültig): Hochladen/Ersetzen, Entfernen und die Vorbelegung
 * sind eigene kleine POST-Formulare mit CSRF. Daten holt die Vorlage selbst.
 *
 * @var \App\Entities\Podcast $podcast
 */

use Modules\Abspann\Models\PodcastAbspannModel;

$abspannModel = new PodcastAbspannModel();
$zeile = $abspannModel->fuerPodcast($podcast->id);
$medium = $abspannModel->medium($zeile);
$vorbelegen = $zeile !== null && (int) $zeile->vorbelegen === 1;
$fehler = session('abspann_fehler');
// abspann_am ist wie alle Castopod-Zeiten in UTC gespeichert (App-Zeitzone UTC); angezeigt wird
// deutsche Zeit, die Redaktion sitzt dort (03.12.2026: Bildschirm zeigte 16:59 statt 17:59).
?>
<div id="abspann" class="w-full max-w-xl mt-6" data-ab="admin"
    data-ab-media="<?= $medium !== null ? $medium->id : '' ?>"
    data-ab-fassung="<?= esc((string) ($zeile->abspann_sha256 ?? ''), 'attr') ?>"
    data-ab-vorbelegen="<?= $vorbelegen ? '1' : '0' ?>">
<Forms.Section
    title="Abspann"
    subtitle="Wird an Folgen mit gesetztem Haken hinten angehängt. Das hochgeladene Original jeder Folge bleibt unverändert." >

<?php if (session()->has('abspann_ok')): ?>
    <Alert variant="success" data-ab="ok"><?= esc(session('abspann_ok')) ?></Alert>
<?php endif; ?>
<?php if (is_array($fehler) && $fehler !== []): ?>
    <Alert variant="danger" data-ab="fehler">
        <ul>
        <?php foreach ($fehler as $meldung): ?>
            <li><?= esc($meldung) ?></li>
        <?php endforeach; ?>
        </ul>
    </Alert>
<?php endif; ?>

<?php if ($medium === null): ?>
    <p class="text-sm text-skin-muted" data-ab="leer">Noch kein Abspann hinterlegt.</p>
<?php else: ?>
    <div class="flex flex-col gap-2" data-ab="vorhanden">
        <p class="text-sm">
            <span class="font-semibold" data-ab="dateiname"><?= esc((string) ($zeile->dateiname ?? $medium->file_name)) ?></span>
            <span class="text-skin-muted">· <?= number_format((float) $medium->duration, 1, ',', '') ?> s
                · <?= number_format($medium->file_size / 1048576, 1, ',', '') ?> MB
                · hochgeladen <?= esc((new DateTimeImmutable((string) $zeile->abspann_am, new DateTimeZone('UTC')))
                    ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y, H:i')) ?> Uhr</span>
        </p>
        <audio controls preload="metadata" src="<?= esc($medium->file_url, 'attr') ?>" class="w-full" data-ab="player"></audio>
        <form action="<?= route_to('podcast-abspann-entfernen', $podcast->id) ?>" method="POST" class="self-start"
            onsubmit="return confirm('Abspann wirklich entfernen? Die Datei wird gelöscht.');" data-ab="form-entfernen">
            <?= csrf_field() ?>
            <Button variant="danger" type="submit" size="small" data-ab="entfernen">Abspann entfernen</Button>
        </form>
    </div>
<?php endif; ?>

<form action="<?= route_to('podcast-abspann-speichern', $podcast->id) ?>" method="POST" enctype="multipart/form-data"
    class="flex flex-col gap-4 mt-4" data-ab="form-speichern"
    <?= $medium !== null ? "onsubmit=\"return confirm('Den bisherigen Abspann ersetzen? Die alte Datei wird gelöscht.');\"" : '' ?>>
    <?= csrf_field() ?>
    <Forms.Field
        name="abspann"
        label="<?= $medium === null ? 'Abspann hochladen' : 'Abspann ersetzen' ?>"
        helper="WAV, MP3 oder M4A, höchstens <?= PodcastAbspannModel::MAX_SEKUNDEN ?> Sekunden und <?= PodcastAbspannModel::MAX_KB / 1024 ?> MB."
        type="file"
        accept=".wav,.mp3,.m4a,audio/wav,audio/x-wav,audio/mpeg,audio/mp4,audio/x-m4a"
        required="true" />
    <Button variant="primary" type="submit" class="self-start" data-ab="speichern"><?= $medium === null ? 'Hochladen' : 'Ersetzen' ?></Button>
</form>

<form action="<?= route_to('podcast-abspann-vorbelegung', $podcast->id) ?>" method="POST" class="flex flex-col gap-2 mt-6" data-ab="form-vorbelegung">
    <?= csrf_field() ?>
    <Forms.Toggler name="vorbelegen" value="yes" checked="<?= $vorbelegen ? 'true' : 'false' ?>"
        hint="Bei neu angelegten Folgen ist der Haken „Abspann anhängen“ dann schon gesetzt.">
        Haken bei neuen Folgen vorbelegen</Forms.Toggler>
    <Button variant="secondary" type="submit" size="small" class="self-start" data-ab="vorbelegung-speichern">Einstellung speichern</Button>
</form>

</Forms.Section>
</div>
