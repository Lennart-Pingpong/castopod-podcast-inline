<?php
/*
 * podcast-inline: /@handle/about leitet auf die Startseite /@handle um
 * (Lennart 11.10.: „Über-Seite → Auf Startseite umleiten"; Beschreibung,
 * Abonnieren und Fußzeile stehen dort inline).
 *
 * Controller bleiben unangetastet, deshalb kommt die Umleitung aus der Vorlage:
 * CodeIgniter 4.6 fängt eine RedirectException (ResponsableInterface) in
 * CodeIgniter::run() ab, verwirft gepufferte Ausgabe und sendet die Weiterleitung
 * als echte HTTP-Antwort. Weil die Ausnahme VOR dem Speichern des Seitencaches
 * fliegt (View::render speichert erst nach dem include), landet nie eine leere
 * Seite unter page_podcast#<id>_about… im Cache – live mit Redis wie dev ohne.
 * 302 statt 301: Browser merken sich 301 dauerhaft; falls die Über-Seite je
 * zurückkommt, sollen alte Besucher sie wieder sehen.
 * Castopods Original (1.15.5) liegt unter upstream/1.15.5/.
 */

throw new \CodeIgniter\HTTP\Exceptions\RedirectException(service('response')->redirect($podcast->link, 'auto', 302));
