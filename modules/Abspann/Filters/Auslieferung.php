<?php

declare(strict_types=1);

/**
 * castpod-patches: Entscheidung 6 (Redaktion, 03.12.2026): „Erst ausliefern, wenn die Kopie fertig ist.“
 *
 * 04.12.2026, Abspann-Patch T3. Ohne Eingriff in Castopods Kern (FeedController, EpisodeAudioController):
 * - /audio/@<handle>/<slug>.<ext>: Folge zurückgehalten → 503 mit Retry-After, keine Weiterleitung auf
 *   die Datei ohne Abspann, kein Zählen in der Statistik.
 * - Feed: zurückgehaltene Folgen werden aus dem fertigen XML genommen (nach Castopods Feed-Cache, der
 *   also nie die gekürzte Fassung speichert).
 * Was „zurückgehalten“ heißt, steht in Schalter::zurueckgehalten(). Ohne Abspann am Podcast kostet das je
 * Abruf eine Abfrage, die nichts findet.
 */

namespace Modules\Abspann\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use DOMDocument;
use DOMXPath;
use Modules\Abspann\Schalter;
use Throwable;

class Auslieferung implements FilterInterface
{
    /** Sekunden, nach denen ein Player es noch einmal versuchen soll (ein Bau dauert 15–60 s) */
    private const NOCHMAL_S = 60;

    public function before(RequestInterface $request, $arguments = null)
    {
        $router = service('router');
        if (! str_ends_with((string) $router->controllerName(), 'EpisodeAudioController')) {
            return null;
        }

        $p = $router->params();
        if (count($p) < 2) {
            return null;
        }

        try {
            $l = (new Schalter())->zurueckgehalteneFolge((string) $p[0], (string) $p[1]);
        } catch (Throwable $e) {
            // Fehler im Riegel darf die Auslieferung nicht lahmlegen; geloggt, Castopod macht weiter
            log_message('error', 'Abspann-Riegel /audio/: ' . $e->getMessage());

            return null;
        }

        if ($l === null) {
            return null;
        }

        return service('response')->setStatusCode(503)
            ->setHeader('Retry-After', (string) self::NOCHMAL_S)
            ->setHeader('Cache-Control', 'no-store')
            ->setBody('Diese Folge wird gerade fertiggestellt. Bitte gleich noch einmal versuchen.');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $router = service('router');
        if (! str_ends_with((string) $router->controllerName(), 'FeedController') || $response->getStatusCode() !== 200) {
            return null;
        }

        try {
            $podcast = (new \App\Models\PodcastModel())->getPodcastByHandle((string) ($router->params()[0] ?? ''));
            if ($podcast === null) {
                return null;
            }

            $guids = array_map(static fn (object $l): string => (string) $l->guid, (new Schalter())->zurueckgehalteneFolgen((int) $podcast->id));
            if ($guids === []) {
                return null;
            }

            $dom = new DOMDocument();
            $dom->preserveWhiteSpace = true;
            if (! $dom->loadXML((string) $response->getBody(), LIBXML_PARSEHUGE | LIBXML_NONET)) {
                log_message('error', 'Abspann-Riegel Feed: XML nicht lesbar, Feed bleibt unverändert');

                return null;
            }

            $weg = 0;
            foreach ((new DOMXPath($dom))->query('/rss/channel/item') as $item) {
                foreach ($item->childNodes as $k) {
                    if ($k->nodeName === 'guid' && in_array(trim($k->textContent), $guids, true)) {
                        $item->parentNode->removeChild($item);
                        $weg++;

                        break;
                    }
                }
            }

            if ($weg > 0) {
                $response->setBody($dom->saveXML());
            }
        } catch (Throwable $e) {
            log_message('error', 'Abspann-Riegel Feed: ' . $e->getMessage());
        }

        return null;
    }
}
