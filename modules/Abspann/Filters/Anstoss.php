<?php

declare(strict_types=1);

/**
 * castpod-patches: stößt nach Castopods eigenen Folgen-Aktionen im Admin den Abspann-Bau an.
 *
 * 04.12.2026, Abspann-Patch T3. Damit eine Folge mit Haken nie lange ohne Abspann dasteht, wartet der
 * Bau nicht auf den Cron: Nach Anlegen, Bearbeiten (auch „Audio ersetzen“), Veröffentlichen und Löschen
 * einer Folge läuft `abspann:bauen` im Hintergrund an. Vor dem Anstoß wird die Vorbelegung des Podcasts
 * festgeschrieben, damit eine gerade angelegte Folge ihren Haken hat. Castopods Controller bleiben
 * unberührt; der Filter liest nur Route und Antwort.
 */

namespace Modules\Abspann\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Abspann\Schalter;
use Throwable;

class Anstoss implements FilterInterface
{
    /** Castopods EpisodeController-Methoden, nach denen sich am Audio oder an der Sichtbarkeit etwas ändert */
    private const AKTIONEN = ['attemptCreate', 'attemptEdit', 'attemptPublish', 'attemptPublishEdit', 'attemptPublishDateEdit', 'attemptDelete'];

    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $router = service('router');
        if (strtoupper($request->getMethod()) !== 'POST') {
            return null;
        }

        // Kritik T3 F3: Castopods Wartung „Audiodateien umbenennen“ (BaseMedia::rename) berührt jede Kopie. Ohne
        // Prüflauf gälten sie als „verändert“, bis der Cron kommt. Der Lauf bestätigt sie per SHA-256.
        if (str_ends_with((string) $router->controllerName(), 'Admin\Controllers\SettingsController') && $router->methodName() === 'runHousekeeping') {
            if ($request->getPost('rename_episodes_files') === 'yes' && db_connect()->table('episode_abspann')->countAllResults() > 0) {
                Schalter::anstossen([]);
            }

            return null;
        }

        if (! str_ends_with((string) $router->controllerName(), 'Admin\Controllers\EpisodeController')
            || ! in_array($router->methodName(), self::AKTIONEN, true)) {
            return null;
        }

        try {
            $p = $router->params();
            $podcastId = (int) ($p[0] ?? 0);
            $db = db_connect();
            $mitAbspann = $db->table('podcast_abspann')->where('podcast_id', $podcastId)->where('media_id IS NOT NULL')->countAllResults() > 0;
            $hatZeilen = $db->table('episode_abspann')->where('podcast_id', $podcastId)->countAllResults() > 0;
            if (! $mitAbspann && ! $hatZeilen) {
                return null;
            }

            (new Schalter($db))->vorbelegungAnwenden($podcastId);
            Schalter::anstossen(['--podcast', (string) $podcastId]);
        } catch (Throwable $e) {
            log_message('error', 'Abspann-Anstoß nach ' . $router->methodName() . ': ' . $e->getMessage());
        }

        return null;
    }
}
