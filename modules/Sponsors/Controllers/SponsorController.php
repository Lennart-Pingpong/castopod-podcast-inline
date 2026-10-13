<?php

declare(strict_types=1);

/**
 * castpod-patches: Sponsoren hinzufügen und entfernen (Abschnitt „Sponsoren“ in
 * cp-admin/podcasts/<id>/edit). Anmeldung (session) und CSRF prüfen Castopods globale
 * Filter, das Recht podcast#<id>.edit prüft dieser Controller (siehe modules/Config/Routes.php).
 */

namespace Modules\Sponsors\Controllers;

use App\Entities\Podcast;
use App\Models\PodcastModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Admin\Controllers\BaseController;
use Modules\Media\Entities\Image;
use Modules\Media\Models\MediaModel;
use Modules\Sponsors\Models\SponsorModel;
use Throwable;

class SponsorController extends BaseController
{
    public function attemptAdd(string $podcastId): ResponseInterface
    {
        if (! $this->darfBearbeiten((int) $podcastId)) {
            return $this->verboten();
        }

        $podcast = $this->podcast((int) $podcastId);

        $regeln = [
            'bild' => [
                'rules' => 'uploaded[bild]|max_size[bild,' . SponsorModel::MAX_KB . ']|is_image[bild]'
                    . '|mime_in[bild,image/jpeg,image/png,image/webp]|ext_in[bild,jpg,jpeg,png,webp]'
                    . '|max_dims[bild,6000,6000]',
                'errors' => [
                    'uploaded' => 'Bitte ein Bild auswählen.',
                    'max_size' => 'Das Bild ist größer als 5 MB.',
                    'is_image' => 'Die Datei ist kein Bild.',
                    'mime_in'  => 'Nur JPG, PNG oder WebP sind erlaubt.',
                    'ext_in'   => 'Nur JPG, PNG oder WebP sind erlaubt.',
                    'max_dims' => 'Das Bild ist zu groß (höchstens 6000 × 6000 Pixel).',
                ],
            ],
            'link' => [
                'rules'  => 'permit_empty|max_length[512]|valid_url_strict[https]',
                'errors' => [
                    'max_length'       => 'Der Link ist zu lang (höchstens 512 Zeichen).',
                    'valid_url_strict' => 'Der Link muss eine vollständige Adresse mit https:// sein.',
                ],
            ],
        ];

        if (! $this->validate($regeln)) {
            return $this->zurueck($podcast)
                ->withInput()
                ->with('sponsoren_fehler', array_values($this->validator->getErrors()));
        }

        $datei = $this->request->getFile('bild');
        $link = trim((string) $this->request->getPost('link'));
        [$breite, $hoehe] = getimagesize($datei->getTempName());

        $sponsorModel = new SponsorModel();
        $mediaModel = new MediaModel('image');
        $db = db_connect();
        $mediaId = false;

        // Sperre auf die Podcast-Zeile: zwei gleichzeitige Uploads dürfen nicht beide
        // „5 vorhanden“ lesen und dann 7 speichern.
        $db->transBegin();
        try {
            $db->query('SELECT id FROM ' . $db->prefixTable('podcasts') . ' WHERE id = ? FOR UPDATE', [$podcast->id]);

            $anzahl = $sponsorModel->where('podcast_id', $podcast->id)->countAllResults();
            if ($anzahl >= SponsorModel::MAX) {
                $db->transRollback();

                return $this->zurueck($podcast)
                    ->with('sponsoren_fehler', ['Es sind schon ' . SponsorModel::MAX . ' Sponsoren eingepflegt. Entferne erst einen.']);
            }

            $bild = new Image([
                'file_key' => SponsorModel::KEY_PREFIX . $podcast->handle . '/' . bin2hex(random_bytes(16))
                    . '.' . $datei->guessExtension(),
                // eine Anzeigefassung im Format des Originals: CI speichert verkleinerte
                // Bilder ohnehin im Ursprungsformat (Castopods „cover_*.webp“ sind JPEG)
                'sizes' => [
                    'klein' => SponsorModel::kleinMasse($breite, $hoehe),
                ],
                'uploaded_by' => user_id(),
                'updated_by'  => user_id(),
            ]);
            $bild->setFile($datei);
            $mediaId = $mediaModel->saveMedia($bild);

            $position = (int) ($sponsorModel->selectMax('position')->where('podcast_id', $podcast->id)->get()->getRow()->position ?? 0) + 1;

            if ($mediaId === false || ! $sponsorModel->insert([
                'podcast_id' => $podcast->id,
                'media_id'   => $mediaId,
                'link_url'   => $link === '' ? null : $link,
                'position'   => $position,
                'created_by' => user_id(),
                'created_at' => date('Y-m-d H:i:s'),
            ])) {
                throw new \RuntimeException('Sponsor konnte nicht gespeichert werden.');
            }

            $db->transCommit();
        } catch (Throwable $e) {
            $db->transRollback();
            // Bereits hochgeladene Objekte wieder entfernen, sonst bleiben sie im Speicher liegen.
            if (isset($bild) && $bild->file_key !== null) {
                $bild->deleteFile();
            }

            log_message('error', 'Sponsor hinzufügen fehlgeschlagen: ' . $e->getMessage());

            return $this->zurueck($podcast)
                ->with('sponsoren_fehler', ['Das Bild konnte nicht gespeichert werden.']);
        }

        // wie Castopod beim Löschen des Banners: Seitencache des Podcasts leeren
        (new PodcastModel())->clearCache([
            'id' => $podcast->id,
        ]);

        return $this->zurueck($podcast)
            ->with('sponsoren_ok', 'Sponsor hinzugefügt.');
    }

    public function attemptDelete(string $podcastId, string $sponsorId): ResponseInterface
    {
        if (! $this->darfBearbeiten((int) $podcastId)) {
            return $this->verboten();
        }

        $podcast = $this->podcast((int) $podcastId);

        // nur ein Sponsor DIESES Podcasts – das Recht wurde für $podcastId geprüft
        $sponsor = (new SponsorModel())
            ->where('id', (int) $sponsorId)
            ->where('podcast_id', $podcast->id)
            ->first();
        if ($sponsor === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        $mediaModel = new MediaModel('image');
        $bild = $mediaModel->find((int) $sponsor->media_id);

        // Schutz: nie ein Medium außerhalb der Sponsoren-Ablage löschen (Cover, Banner …)
        $praefix = SponsorModel::KEY_PREFIX . $podcast->handle . '/';
        if (! $bild instanceof Image || ! str_starts_with((string) $bild->file_key, $praefix)) {
            log_message('error', "Sponsor #{$sponsor->id}: Medium #{$sponsor->media_id} liegt nicht unter {$praefix}, nichts gelöscht.");

            return $this->zurueck($podcast)
                ->with('sponsoren_fehler', ['Der Sponsor konnte nicht entfernt werden.']);
        }

        $db = db_connect();
        $db->transBegin();
        // Zeile zuerst, dann Medium (Dateien im Speicher + cp_media-Zeile) über Castopods Weg
        if (! (new SponsorModel())->delete($sponsor->id) || ! $mediaModel->deleteMedia($bild)) {
            $db->transRollback();

            return $this->zurueck($podcast)
                ->with('sponsoren_fehler', ['Der Sponsor konnte nicht entfernt werden.']);
        }

        $db->transCommit();

        (new PodcastModel())->clearCache([
            'id' => $podcast->id,
        ]);

        return $this->zurueck($podcast)
            ->with('sponsoren_ok', 'Sponsor entfernt.');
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
        return redirect()->to(route_to('podcast-edit', $podcast->id) . '#sponsoren');
    }
}
