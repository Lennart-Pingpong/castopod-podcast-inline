<?php

declare(strict_types=1);

/**
 * castpod-patches: Filter der eigenen Module, ohne Castopods app/Config/Filters.php anzufassen.
 *
 * 04.12.2026, Abspann-Patch T3. CodeIgniter 4.6.5 bindet jede Config/Filters.php eines Namespace ein
 * (Filters::discoverFilters, $filters = Castopods Filter-Konfiguration). Der empfohlene Weg, ein
 * Registrar mit Filters(), trägt hier nicht: Castopods Config\Filters überschreibt $this->filters im
 * Konstruktor NACH dem Registrar (gemessen: app/Config/Filters.php Zeile 118). discoverFilters ist seit
 * CI 4.4.2 als veraltet markiert – fällt es bei einem Castopod-Update weg, wird der Abspann-Riegel still
 * unwirksam. Darum prüft werkzeuge/pruefe-abspann-t3.sh, dass Feed und /audio/ tatsächlich zurückhalten.
 *
 * abspann-auslieferung: Entscheidung 6 („erst ausliefern, wenn die Kopie fertig ist“)
 *   before audio/*   → 503 für eine Folge, deren Kopie noch fehlt
 *   after  @*\/feed* → solche Folgen aus dem Feed nehmen
 * abspann-anstoss: nach Anlegen/Ersetzen/Veröffentlichen/Löschen einer Folge den Bau anstoßen, ebenso nach Castopods
 *   Wartung „Audiodateien umbenennen“ (Kritik T3 F3)
 *
 * @var \Config\Filters $filters
 */

$filters->aliases['abspann-auslieferung'] = \Modules\Abspann\Filters\Auslieferung::class;
$filters->aliases['abspann-anstoss'] = \Modules\Abspann\Filters\Anstoss::class;
$filters->filters['abspann-auslieferung'] = [
    'before' => ['audio/*'],
    'after'  => ['@*/feed*'],
];
$filters->filters['abspann-anstoss'] = [
    'after' => [config('Admin')->gateway . '/podcasts/*', config('Admin')->gateway . '/settings/*'],
];
