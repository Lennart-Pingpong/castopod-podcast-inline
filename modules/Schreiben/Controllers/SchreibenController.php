<?php

declare(strict_types=1);

/**
 * castpod-patches: Beitrag bzw. Kommentar im Namen des Podcasts, dessen Seite man ansieht.
 *
 * Castopod schreibt immer als Sitzungswert interact_as_actor_id (Admin-Menü „Interagieren als“).
 * Wer auf bamtalk steht und auf der servuski-Seite schreibt, schreibt sonst als bamtalk.
 * Diese Routen nehmen den Podcast aus der URL, prüfen das Recht (Modules\Schreiben\Recht),
 * stellen die Sitzung NUR für diesen einen Aufruf auf den Podcast und rufen Castopods eigene
 * Methode auf (PostController::attemptCreate bzw. Admin\EpisodeController::attemptCommentCreate).
 * Danach steht die Sitzung wieder auf dem vorherigen Wert.
 *
 * Warum direkter Aufruf statt 307-Weiterleitung: CSRF ist mit regenerate=true eingestellt
 * (app/Config/Security.php). Unser POST verbraucht das Token schon, ein weitergeleiteter POST
 * mit demselben Token würde abgewiesen. CSRF prüft Castopods globaler Filter für diese Routen.
 * Castopods Routenfilter (permission:…) laufen beim direkten Aufruf nicht – Recht prüft deshalb
 * dieser Controller mit denselben Rechten (siehe Recht).
 */

namespace Modules\Schreiben\Controllers;

use App\Controllers\PostController;
use App\Entities\Episode;
use App\Entities\Podcast;
use App\Models\EpisodeModel;
use App\Models\PodcastModel;
use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Admin\Controllers\EpisodeController as AdminEpisodeController;
use Modules\Schreiben\Recht;

class SchreibenController extends Controller
{
    /**
     * @var list<string>
     */
    protected $helpers = ['auth'];

    public function beitrag(string $handle): ResponseInterface
    {
        $podcast = $this->podcast($handle);
        if (! Recht::darfBeitrag($podcast->id)) {
            return $this->verboten();
        }

        return $this->alsPodcast($podcast, function () use ($podcast): ResponseInterface {
            $castopod = new PostController();
            $castopod->initController($this->request, $this->response, $this->logger);

            return $castopod->_remap('attemptCreate', $podcast->handle);
        });
    }

    public function kommentar(string $handle, string $slug): ResponseInterface
    {
        $podcast = $this->podcast($handle);
        $episode = (new EpisodeModel())->getEpisodeBySlug($podcast->handle, $slug);
        if (! $episode instanceof Episode || $episode->podcast_id !== $podcast->id) {
            throw PageNotFoundException::forPageNotFound();
        }
        if (! Recht::darfKommentar($podcast->id)) {
            return $this->verboten();
        }

        return $this->alsPodcast($podcast, function () use ($podcast, $episode): ResponseInterface {
            $castopod = new AdminEpisodeController();
            $castopod->initController($this->request, $this->response, $this->logger);

            return $castopod->_remap('attemptCommentCreate', (string) $podcast->id, (string) $episode->id);
        });
    }

    private function podcast(string $handle): Podcast
    {
        $podcast = (new PodcastModel())->getPodcastByHandle($handle);
        if (! $podcast instanceof Podcast) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $podcast;
    }

    /**
     * Sitzung für die Dauer von $schreiben auf den Podcast stellen (wie set_interact_as_actor
     * im InteractController), danach den vorherigen Zustand wiederherstellen.
     *
     * @param callable(): ResponseInterface $schreiben
     */
    private function alsPodcast(Podcast $podcast, callable $schreiben): ResponseInterface
    {
        $sitzung = session();
        $hatte = $sitzung->has('interact_as_actor_id');
        $vorher = $sitzung->get('interact_as_actor_id');
        $sitzung->set('interact_as_actor_id', $podcast->actor_id);

        try {
            return $schreiben();
        } finally {
            if ($hatte) {
                $sitzung->set('interact_as_actor_id', $vorher);
            } else {
                $sitzung->remove('interact_as_actor_id');
            }
        }
    }

    private function verboten(): ResponseInterface
    {
        return $this->response->setStatusCode(403)->setBody('Du darfst nicht im Namen dieses Podcasts schreiben.');
    }
}
