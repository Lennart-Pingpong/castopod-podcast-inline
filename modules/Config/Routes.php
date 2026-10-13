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
