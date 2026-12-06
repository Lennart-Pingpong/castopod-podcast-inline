<?php

declare(strict_types=1);

/**
 * castpod-patches: Abspann je Podcast hochladen, ersetzen, entfernen; Haken für neue Folgen
 * vorbelegen (Abschnitt „Abspann“ in cp-admin/podcasts/<id>/edit).
 *
 * Anmeldung (session) und CSRF prüfen Castopods globale Filter, das Recht podcast#<id>.edit
 * prüft dieser Controller selbst (echte 403, siehe modules/Config/Routes.php).
 *
 * 03.12.2026, Abspann-Patch T1. Seit T3 (04.12.2026): Hochladen/Ersetzen stößt den Bau an (neue Fassung →
 * neue Kopien), Entfernen schaltet alle Folgen sofort auf das Original zurück (Kopien löscht danach der Bau),
 * und die Vorbelegung merkt sich, seit wann sie gilt (bestehende Folgen bekommen den Haken nie automatisch).
 */

namespace Modules\Abspann\Controllers;

use App\Entities\Podcast;
use App\Models\PodcastModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use JamesHeinrich\GetID3\GetID3;
use Modules\Abspann\Models\PodcastAbspannModel;
use Modules\Abspann\Schalter;
use Modules\Admin\Controllers\BaseController;
use Modules\Media\Entities\Audio;
use Modules\Media\Models\MediaModel;
use Throwable;

class AbspannController extends BaseController
{
    /** Hochladen, und wenn schon ein Abspann da ist: Ersetzen. */
    public function attemptSpeichern(string $podcastId): ResponseInterface
    {
        if (! $this->darfBearbeiten((int) $podcastId)) {
            return $this->verboten();
        }

        $podcast = $this->podcast((int) $podcastId);

        if (! $this->validate([
            'abspann' => [
                'rules'  => 'uploaded[abspann]|max_size[abspann,' . PodcastAbspannModel::MAX_KB . ']',
                'errors' => [
                    'uploaded' => 'Bitte eine Audiodatei auswählen.',
                    'max_size' => 'Die Datei ist größer als ' . (PodcastAbspannModel::MAX_KB / 1024) . ' MB.',
                ],
            ],
        ])) {
            return $this->zurueck($podcast)->with('abspann_fehler', array_values($this->validator->getErrors()));
        }

        $datei = $this->request->getFile('abspann');
        $fehler = $this->pruefeAudio($datei->getTempName(), strtolower($datei->getClientExtension()), (string) $datei->getMimeType());
        if ($fehler !== null) {
            return $this->zurueck($podcast)->with('abspann_fehler', [$fehler]);
        }

        $endung = strtolower($datei->getClientExtension());
        // vor dem Speichern: Castopods S3-FileManager löscht die Upload-Datei nach dem Hochladen
        $sha256 = hash_file('sha256', $datei->getTempName());
        $dateiname = mb_substr($datei->getClientName(), 0, 255);

        $abspannModel = new PodcastAbspannModel();
        $mediaModel = new MediaModel('audio');
        $db = db_connect();
        $altId = null;
        $audio = null;

        $db->transBegin();
        try {
            // Sperre auf die Podcast-Zeile: zwei gleichzeitige Uploads dürfen nicht beide dieselbe
            // alte Datei als „zu löschen“ lesen und eine der neuen verwaisen lassen.
            $db->query('SELECT id FROM ' . $db->prefixTable('podcasts') . ' WHERE id = ? FOR UPDATE', [$podcast->id]);
            $zeile = $abspannModel->fuerPodcast($podcast->id);
            $altId = $zeile?->media_id !== null ? (int) $zeile->media_id : null;

            $audio = new Audio([
                'file_key'    => PodcastAbspannModel::praefix($podcast->handle) . bin2hex(random_bytes(16)) . '.' . $endung,
                'uploaded_by' => user_id(),
                'updated_by'  => user_id(),
            ]);
            $audio->setFile($datei);
            $neuId = $mediaModel->saveMedia($audio);
            if ($neuId === false) {
                throw new \RuntimeException('Medium konnte nicht gespeichert werden.');
            }

            $daten = [
                'media_id'       => $neuId,
                'dateiname'      => $dateiname,
                // neue Fassungs-Kennung: T2/T3 bauen jede Kopie neu, deren abspann_sha256 abweicht
                'abspann_sha256' => $sha256,
                'abspann_am'     => date('Y-m-d H:i:s'),
                'updated_by'     => user_id(),
                'updated_at'     => date('Y-m-d H:i:s'),
            ];
            $ok = $zeile === null
                ? $abspannModel->insert(['podcast_id' => $podcast->id] + $daten) !== false
                : $abspannModel->update($podcast->id, $daten);
            if (! $ok) {
                throw new \RuntimeException('Abspann-Zeile konnte nicht gespeichert werden.');
            }

            $db->transCommit();
        } catch (Throwable $e) {
            $db->transRollback();
            // schon hochgeladenes Objekt wieder entfernen, sonst bleibt es unsichtbar im Speicher liegen.
            // saveMedia lädt VOR dem Einfügen der Zeile hoch, darum auch bei $neuId === false. Der
            // Schlüssel ist eben erst zufällig erzeugt, kann also nichts anderes treffen.
            if ($audio instanceof Audio && $audio->file_key !== null) {
                $audio->deleteFile();
            }

            log_message('error', "Abspann speichern (Podcast #{$podcast->id}) fehlgeschlagen: " . $e->getMessage());

            return $this->zurueck($podcast)->with('abspann_fehler', ['Der Abspann konnte nicht gespeichert werden.']);
        }

        $meldung = $altId === null ? 'Abspann hochgeladen.' : 'Abspann ersetzt.';
        // neue Fassung: Kopien der Folgen mit Haken neu bauen (T3); umgeschaltet wird erst nach fertigem Bau
        Schalter::anstossen(['--podcast', (string) $podcast->id]);
        if ($altId !== null && ! $this->altesMediumLoeschen($podcast, $altId)) {
            return $this->zurueck($podcast)
                ->with('abspann_ok', $meldung)
                ->with('abspann_fehler', ['Die alte Abspann-Datei konnte nicht gelöscht werden (siehe Log).']);
        }

        return $this->zurueck($podcast)->with('abspann_ok', $meldung);
    }

    public function attemptEntfernen(string $podcastId): ResponseInterface
    {
        if (! $this->darfBearbeiten((int) $podcastId)) {
            return $this->verboten();
        }

        $podcast = $this->podcast((int) $podcastId);
        $abspannModel = new PodcastAbspannModel();
        $db = db_connect();

        $db->transBegin();
        $db->query('SELECT id FROM ' . $db->prefixTable('podcasts') . ' WHERE id = ? FOR UPDATE', [$podcast->id]);
        $zeile = $abspannModel->fuerPodcast($podcast->id);
        if ($zeile === null || $zeile->media_id === null) {
            $db->transRollback();

            return $this->zurueck($podcast)->with('abspann_fehler', ['Es ist kein Abspann hinterlegt.']);
        }

        $altId = (int) $zeile->media_id;
        // Fassung leeren: „kein Abspann“ ist auch eine Fassung, T3 erkennt daran den Wegfall
        if (! $abspannModel->update($podcast->id, [
            'media_id'       => null,
            'dateiname'      => null,
            'abspann_sha256' => null,
            'abspann_am'     => date('Y-m-d H:i:s'),
            'updated_by'     => user_id(),
            'updated_at'     => date('Y-m-d H:i:s'),
        ])) {
            $db->transRollback();

            return $this->zurueck($podcast)->with('abspann_fehler', ['Der Abspann konnte nicht entfernt werden.']);
        }

        $db->transCommit();

        // T3: alle Folgen sofort zurück auf das Original (ohne Abspann gibt es keine gültige Kopie mehr);
        // die Kopien löscht danach der Bau im Hintergrund – erst nachdem audio_id nicht mehr darauf zeigt
        try {
            (new Schalter($db))->podcastSchalten($podcast->id);
        } catch (Throwable $e) {
            log_message('error', "Abspann Podcast #{$podcast->id}: Zurückschalten nach Entfernen gescheitert: " . $e->getMessage());
        }

        Schalter::anstossen(['--podcast', (string) $podcast->id]);

        if (! $this->altesMediumLoeschen($podcast, $altId)) {
            return $this->zurueck($podcast)
                ->with('abspann_fehler', ['Der Abspann ist entfernt, aber die Datei konnte nicht gelöscht werden (siehe Log).']);
        }

        return $this->zurueck($podcast)->with('abspann_ok', 'Abspann entfernt.');
    }

    public function attemptVorbelegung(string $podcastId): ResponseInterface
    {
        if (! $this->darfBearbeiten((int) $podcastId)) {
            return $this->verboten();
        }

        $podcast = $this->podcast((int) $podcastId);
        $wert = $this->request->getPost('vorbelegen') === 'yes' ? 1 : 0;
        $abspannModel = new PodcastAbspannModel();
        $db = db_connect();

        $db->transBegin();
        $db->query('SELECT id FROM ' . $db->prefixTable('podcasts') . ' WHERE id = ? FOR UPDATE', [$podcast->id]);
        $vorher = $abspannModel->fuerPodcast($podcast->id);
        $daten = [
            'vorbelegen' => $wert,
            'updated_by' => user_id(),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        // T3, Entscheidung 4: Stichzeitpunkt. Nur Folgen, die ab jetzt angelegt werden, bekommen den Haken –
        // Servus KI 1–12/17/18 tragen den Abspann schon im Audio, eine Doppelung wäre hörbar.
        if ($wert === 1 && ($vorher === null || (int) $vorher->vorbelegen !== 1 || $vorher->vorbelegen_seit === null)) {
            $daten['vorbelegen_seit'] = date('Y-m-d H:i:s');
        } elseif ($wert === 0) {
            // Folgen aus der Zeit „an“ behalten ihren Haken: erst festschreiben, dann ausschalten
            (new Schalter($db))->vorbelegungAnwenden($podcast->id);
            $daten['vorbelegen_seit'] = null;
        }

        $ok = $vorher === null
            ? $abspannModel->insert(['podcast_id' => $podcast->id] + $daten) !== false
            : $abspannModel->update($podcast->id, $daten);
        if (! $ok) {
            $db->transRollback();

            return $this->zurueck($podcast)->with('abspann_fehler', ['Die Einstellung konnte nicht gespeichert werden.']);
        }

        $db->transCommit();

        return $this->zurueck($podcast)->with(
            'abspann_ok',
            $wert === 1 ? 'Neue Folgen bekommen den Haken vorbelegt.' : 'Neue Folgen starten ohne Haken.'
        );
    }

    /** null = in Ordnung, sonst die Meldung für die Oberfläche */
    private function pruefeAudio(string $pfad, string $endung, string $mime): ?string
    {
        $format = PodcastAbspannModel::FORMATE[$endung] ?? null;
        if ($format === null || ! in_array($mime, $format['mime'], true)) {
            return 'Nur WAV, MP3 oder M4A sind erlaubt.';
        }

        $info = (new GetID3())->analyze($pfad);
        $dauer = (float) ($info['playtime_seconds'] ?? 0);
        if (isset($info['error']) || ($info['fileformat'] ?? null) !== $format['getid3'] || $dauer <= 0) {
            return 'Die Datei lässt sich nicht als ' . strtoupper($endung) . '-Audio lesen.';
        }

        if ($dauer > PodcastAbspannModel::MAX_SEKUNDEN) {
            return 'Der Abspann ist ' . (int) round($dauer) . ' Sekunden lang, höchstens '
                . PodcastAbspannModel::MAX_SEKUNDEN . ' sind erlaubt.';
        }

        return null;
    }

    /**
     * Löscht die frühere Abspann-Datei (cp_media-Zeile + Objekt). Schutz: nur ein Audio-Medium
     * unter podcasts/<handle>/abspann/, auf das keine Folge und keine Abspann-Kopie zeigt –
     * nie das Audio einer Folge, nie Cover oder Banner.
     */
    private function altesMediumLoeschen(Podcast $podcast, int $mediaId): bool
    {
        $mediaModel = new MediaModel('audio');
        $alt = $mediaModel->find($mediaId);
        $praefix = PodcastAbspannModel::praefix($podcast->handle);

        if (! $alt instanceof Audio || $alt->type !== 'audio' || ! str_starts_with((string) $alt->file_key, $praefix)) {
            log_message('error', "Abspann Podcast #{$podcast->id}: Medium #{$mediaId} liegt nicht unter {$praefix}, nichts gelöscht.");

            return false;
        }

        $db = db_connect();
        $inFolge = $db->table('episodes')->where('audio_id', $mediaId)->countAllResults();
        $inKopie = $db->table('episode_abspann')
            ->groupStart()->where('original_media_id', $mediaId)->orWhere('kopie_media_id', $mediaId)->groupEnd()
            ->countAllResults();
        $inAbspann = $db->table('podcast_abspann')->where('media_id', $mediaId)->countAllResults();
        if ($inFolge + $inKopie + $inAbspann > 0) {
            log_message('error', "Abspann Podcast #{$podcast->id}: Medium #{$mediaId} ist noch in Gebrauch, nichts gelöscht.");

            return false;
        }

        // erst die Zeile, dann das Objekt: scheitert das Objekt, bleibt höchstens eine Datei ohne
        // Zeile liegen (im Log benannt), nie eine Zeile, deren Datei fehlt
        if (! $mediaModel->delete($mediaId)) {
            log_message('error', "Abspann Podcast #{$podcast->id}: cp_media #{$mediaId} nicht gelöscht.");

            return false;
        }

        if (! $alt->deleteFile()) {
            log_message('error', "Abspann Podcast #{$podcast->id}: Objekt {$alt->file_key} nicht gelöscht, liegt verwaist im Speicher.");

            return false;
        }

        return true;
    }

    /** dieselbe Abfrage wie Castopods PermissionFilter für 'permission:podcast#.edit' */
    private function darfBearbeiten(int $podcastId): bool
    {
        return auth()->loggedIn() && auth()->user()->can("podcast#{$podcastId}.edit");
    }

    private function verboten(): ResponseInterface
    {
        return $this->response->setStatusCode(403)
            ->setBody(lang('Auth.notEnoughPrivilege'));
    }

    private function podcast(int $podcastId): Podcast
    {
        $podcast = (new PodcastModel())->getPodcastById($podcastId);
        if (! $podcast instanceof Podcast) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $podcast;
    }

    private function zurueck(Podcast $podcast): RedirectResponse
    {
        return redirect()->to(route_to('podcast-edit', $podcast->id) . '#abspann');
    }
}
