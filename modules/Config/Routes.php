<?php

declare(strict_types=1);

/**
 * castpod-patches: Routen für eigene Module.
 *
 * CodeIgniter sucht Config/Routes.php nur in den Wurzeln der registrierten
 * Namespaces. Registriert ist "Modules" → /app/modules/, nicht aber
 * "Modules\Sponsors". Darum liegt diese Datei unter /app/modules/Config/
 * (im Image gibt es den Ordner nicht) und nicht im Sponsoren-Ordner.
 *
 * Unter dem Admin-Gateway greifen automatisch der session-Filter (nicht angemeldet →
 * Login) und global csrf. Das Recht podcast#<id>.edit (Rollen admin, editor) prüft der
 * Controller selbst: Castopods PermissionFilter wirft eine RuntimeException, die CI 4.6
 * als HTTP 500 ausliefert und als CRITICAL loggt – wir antworten echt mit 403.
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->group(
    config('Admin')->gateway . '/podcasts/(:num)/sponsors',
    [
        'namespace' => 'Modules\Sponsors\Controllers',
    ],
    static function ($routes): void {
        $routes->post('add', 'SponsorController::attemptAdd/$1', [
            'as' => 'podcast-sponsor-add',
        ]);
        $routes->post('(:num)/delete', 'SponsorController::attemptDelete/$1/$2', [
            'as' => 'podcast-sponsor-delete',
        ]);
    },
);

/*
 * 03.12.2026, Abspann-Patch T1: Abspann je Podcast (Modules\Abspann). Wie bei den Sponsoren:
 * session + csrf greifen global, das Recht podcast#<id>.edit prüft der Controller (echte 403).
 * „speichern“ lädt hoch oder ersetzt einen vorhandenen Abspann.
 */
$routes->group(
    config('Admin')->gateway . '/podcasts/(:num)/abspann',
    [
        'namespace' => 'Modules\Abspann\Controllers',
    ],
    static function ($routes): void {
        $routes->post('speichern', 'AbspannController::attemptSpeichern/$1', [
            'as' => 'podcast-abspann-speichern',
        ]);
        $routes->post('entfernen', 'AbspannController::attemptEntfernen/$1', [
            'as' => 'podcast-abspann-entfernen',
        ]);
        $routes->post('vorbelegung', 'AbspannController::attemptVorbelegung/$1', [
            'as' => 'podcast-abspann-vorbelegung',
        ]);
    },
);

/*
 * 04.12.2026, Abspann-Patch T3: Haken je Folge. Recht podcast#<id>.episodes.manage-publications prüft
 * der Controller (echte 403), session + csrf greifen global.
 */
$routes->post(
    config('Admin')->gateway . '/podcasts/(:num)/episodes/(:num)/abspann',
    'FolgeController::attemptHaken/$1/$2',
    ['namespace' => 'Modules\Abspann\Controllers', 'as' => 'episode-abspann-haken'],
);

/*
 * Etappe 4: Schreiben im Namen des Podcasts, dessen Seite man ansieht (Modules\Schreiben).
 * Öffentliche Podcast-URLs, nur POST. CSRF prüft Castopods globaler Filter, Anmeldung und
 * Recht der Controller (403). Der Podcast kommt aus der URL, nie aus einem Formularfeld.
 */
$routes->group(
    '@(:podcastHandle)',
    [
        'namespace' => 'Modules\Schreiben\Controllers',
    ],
    static function ($routes): void {
        $routes->post('pi-beitrag', 'SchreibenController::beitrag/$1', [
            'as' => 'pi-beitrag',
        ]);
        $routes->post('episodes/(:slug)/pi-kommentar', 'SchreibenController::kommentar/$1/$2', [
            'as' => 'pi-kommentar',
        ]);
    },
);
