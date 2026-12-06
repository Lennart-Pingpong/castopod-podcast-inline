<?php declare(strict_types=1);

/**
 * castpod-patches: Abschnitt „Abspann“ auf der Folgenseite (Ansicht und Bearbeiten).
 *
 * 04.12.2026, Abspann-Patch T3. Haken je Folge + Zustand in Worten. Steht außerhalb von
 * #episode-edit-form (verschachtelte Formulare sind ungültig), eigenes POST-Formular mit CSRF.
 * Den Haken bedienen darf, wer veröffentlichen darf (podcast#<id>.episodes.manage-publications).
 *
 * @var \App\Entities\Podcast $podcast
 * @var \App\Entities\Episode $episode
 * @var string $zurueck 'view' oder 'edit'
 */

use Modules\Abspann\Bau\KopieBauer;
use Modules\Abspann\Schalter;

// Forms.Toggler braucht form_checkbox(); die Folgen-Ansicht lädt den Helfer sonst nicht (04.12.2026, 500 gemessen)
helper('form');
$l = (new Schalter())->lage((int) $episode->id);
if ($l === null) {
    return;
}

$haken = Schalter::gewuenscht($l);
$darf = auth()->loggedIn() && auth()->user()->can("podcast#{$podcast->id}.episodes.manage-publications");
$db = db_connect();
$dauer = static function (?int $id) use ($db): ?string {
    $m = $id === null ? null : $db->table('media')->select('file_metadata')->where('id', $id)->get()->getRow();
    $s = $m === null ? null : (json_decode((string) $m->file_metadata, true)['playtime_seconds'] ?? null);

    return $s === null ? null : sprintf('%d:%02d', intdiv((int) round($s), 60), (int) round($s) % 60);
};
$wirdGebaut = $l->status === 'baut'
    && $db->query('SELECT IS_USED_LOCK(?) AS l', [KopieBauer::sperrName((int) $episode->id)])->getRow()->l !== null;

// Zustand in einem Wort (für Prüfstand und Farbe) und in Sätzen
if ($l->abspann_media_id === null) {
    $zustand = 'kein_abspann';
    $text = 'Für diesen Podcast ist kein Abspann hinterlegt.';
} elseif (! Schalter::istMp3($l) && ! Schalter::laeuftMitAbspann($l)) {
    // Art aus dem Inhalt (MIME): Castopod behält beim Ersetzen den alten Schlüssel (Kritik T3 F6)
    $zustand = 'nur_mp3';
    $text = sprintf(KopieBauer::NUR_MP3, Schalter::format($l->audio_mime));
} elseif (! $haken) {
    $zustand = 'aus';
    $text = 'Aus. Hörer bekommen die Folge ohne Abspann.';
} elseif (Schalter::laeuftMitAbspann($l)) {
    $zustand = 'fertig';
    $text = 'Fertig, läuft mit Abspann.';
} elseif ($l->status === 'fehler') {
    $zustand = 'fehler';
    $text = 'Fehler: ' . $l->fehler;
} elseif ($wirdGebaut) {
    $zustand = 'baut';
    $text = 'Die Kopie mit Abspann wird gerade gebaut.';
} else {
    $zustand = 'wartet';
    $text = 'Die Kopie mit Abspann wartet auf den Bau (startet von selbst).';
}

$hinweise = [];
if ($zustand === 'fertig' && $l->fassung !== null && $l->abspann_sha256 !== $l->fassung) {
    $hinweise[] = 'Ein neuer Abspann wird eingebaut. Bis dahin läuft die Kopie mit dem bisherigen Abspann.';
}

if ($zustand === 'fertig') {
    $hinweise[] = 'Länge mit Abspann ' . ($dauer((int) $l->kopie_media_id) ?? '?') . ', Original ' . ($dauer($l->original_media_id === null ? null : (int) $l->original_media_id) ?? '?') . '.';
}

$zurueckgehalten = Schalter::zurueckgehalten($l);
if ($zurueckgehalten && $l->published_at !== null && (string) $l->published_at <= gmdate('Y-m-d H:i:s')) {
    $hinweise[] = 'Hörer bekommen diese Folge noch nicht (Feed und Abspielen sind gesperrt), bis die Kopie fertig ist.';
} elseif ($zurueckgehalten) {
    $hinweise[] = 'Veröffentlichen geht trotzdem: Ausgeliefert wird die Folge erst, wenn die Kopie mit Abspann fertig ist.';
} elseif ($haken && in_array($zustand, ['wartet', 'baut', 'fehler'], true)) {
    $hinweise[] = 'Bis die Kopie fertig ist, hören Hörer die Folge ohne Abspann.';
}

if ($zustand === 'aus' && Schalter::kopiePasst($l) && $l->fassung !== null && $l->abspann_sha256 === $l->fassung) {
    $hinweise[] = 'Eine fertige Kopie liegt bereit; der Haken schaltet sofort um.';
}

$farbe = match ($zustand) {
    'fertig'                  => 'text-accent-base',
    'fehler', 'nur_mp3'       => 'text-red-700',
    default                   => 'text-skin-muted',
};
?>
<div id="abspann" class="w-full max-w-xl my-6" data-abf="folge" data-abf-zustand="<?= $zustand ?>"
    data-abf-haken="<?= $haken ? '1' : '0' ?>" data-abf-zurueck="<?= $zurueckgehalten ? '1' : '0' ?>"
    data-abf-audio="<?= (int) $l->audio_id ?>">
<Forms.Section title="Abspann" subtitle="Hängt den Abspann des Podcasts an diese Folge an. Das hochgeladene Original bleibt unverändert.">

<?php if (session()->has('abspann_ok')): ?>
    <Alert variant="success" data-abf="ok"><?= esc(session('abspann_ok')) ?></Alert>
<?php endif; ?>
<?php if (session()->has('abspann_fehler')): ?>
    <Alert variant="danger" data-abf="fehler"><?= esc(session('abspann_fehler')) ?></Alert>
<?php endif; ?>

<p class="text-sm font-semibold <?= $farbe ?>" data-abf="status"><?= esc($text) ?></p>
<?php foreach ($hinweise as $h): ?>
    <p class="text-sm text-skin-muted" data-abf="hinweis"><?= esc($h) ?></p>
<?php endforeach; ?>
<?php if ($zustand === 'kein_abspann'): ?>
    <a class="text-sm underline" href="<?= route_to('podcast-edit', $podcast->id) ?>#abspann">Abspann in den Podcast-Einstellungen hinterlegen</a>
<?php endif; ?>

<?php if ($darf): ?>
<form action="<?= route_to('episode-abspann-haken', $podcast->id, $episode->id) ?>" method="POST" class="flex flex-col gap-2 mt-4" data-abf="form">
    <?= csrf_field() ?>
    <input type="hidden" name="zurueck" value="<?= esc($zurueck ?? 'view', 'attr') ?>">
    <Forms.Toggler name="abspann" value="yes" checked="<?= $haken ? 'true' : 'false' ?>"
        hint="Nur MP3. Der Haken lässt sich jederzeit wieder entfernen.">
        Abspann anhängen</Forms.Toggler>
    <Button variant="secondary" type="submit" size="small" class="self-start" data-abf="speichern">Speichern</Button>
</form>
<?php endif; ?>

</Forms.Section>
</div>
