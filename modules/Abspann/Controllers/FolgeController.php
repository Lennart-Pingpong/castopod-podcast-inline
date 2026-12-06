<?php

declare(strict_types=1);

/**
 * castpod-patches: Haken „Abspann anhängen“ je Folge (Abschnitt auf der Folgenseite im Admin).
 *
 * 04.12.2026, Abspann-Patch T3. Recht: dasselbe wie Castopods Veröffentlichen einer Folge
 * (podcast#<id>.episodes.manage-publications, Rollen admin und editor; author und guest nicht) –
 * der Haken ändert, was Hörer bekommen. Anmeldung und CSRF prüfen Castopods globale Filter, das Recht
 * prüft dieser Controller selbst und antwortet mit einer echten 403 (Castopods PermissionFilter wirft
 * eine Exception, die CI als 500 ausliefert, siehe modules/Config/Routes.php).
 */

namespace Modules\Abspann\Controllers;

use App\Models\EpisodeModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Abspann\Schalter;
use Modules\Admin\Controllers\BaseController;
use Throwable;

class FolgeController extends BaseController
{
    public function attemptHaken(string $podcastId, string $episodeId): ResponseInterface
    {
        $pid = (int) $podcastId;
        if (! auth()->loggedIn() || ! auth()->user()->can("podcast#{$pid}.episodes.manage-publications")) {
            return $this->response->setStatusCode(403)->setBody(lang('Auth.notEnoughPrivilege'));
        }

        $episode = (new EpisodeModel())->where(['id' => (int) $episodeId, 'podcast_id' => $pid])->first();
        if ($episode === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        $an = $this->request->getPost('abspann') === 'yes';
        $ziel = $this->request->getPost('zurueck') === 'edit'
            ? route_to('episode-edit', $pid, $episode->id) : route_to('episode-view', $pid, $episode->id);

        try {
            $r = (new Schalter())->hakenSetzen((int) $episode->id, $pid, $an, user_id());
        } catch (Throwable $e) {
            log_message('error', "Abspann-Haken Folge #{$episode->id}: " . $e->getMessage());

            return redirect()->to($ziel . '#abspann')->with('abspann_fehler', 'Der Haken konnte nicht gespeichert werden.');
        }

        if ($r['bauen']) {
            Schalter::anstossen(['--folge', (string) $episode->id]);
        }

        $text = $an
            ? ($r['bauen'] ? 'Haken gesetzt. Die Kopie mit Abspann wird gebaut.' : 'Haken gesetzt.')
            : 'Haken entfernt. Hörer bekommen die Folge ohne Abspann.';

        return redirect()->to($ziel . '#abspann')->with('abspann_ok', $text);
    }
}
