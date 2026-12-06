<?php

declare(strict_types=1);

/**
 * castpod-patches: `php spark abspann:aufraeumen` – zeigt, was der Abspann-Patch liegen gelassen hat (frühere Kopien
 * und Original-Dateien, Dateien gelöschter Folgen, Objekte ohne cp_media-Zeile), mit Größe. Gelöscht wird nur mit
 * --loeschen, und nur von Hand: kein Cron ruft diesen Befehl. 05.12.2026, Abspann T3 Runde 5.
 *
 *   docker exec -u www-data castopod php /app/spark abspann:aufraeumen [--podcast <handle>] [--folge <id>] [--loeschen]
 */

namespace Modules\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Abspann\Bau\Aufraeumer;

class AbspannAufraeumen extends BaseCommand
{
    protected $group = 'castpod-patches';

    protected $name = 'abspann:aufraeumen';

    protected $description = 'Listet liegengebliebene Audiodateien des Abspann-Patches; löscht sie nur mit --loeschen.';

    protected $usage = 'abspann:aufraeumen [--podcast <handle>] [--folge <id>] [--loeschen]';

    /** @var array<string, string> */
    protected $options = [
        '--podcast'  => 'nur dieser Podcast (Handle)',
        '--folge'    => 'nur, was zu dieser Folge gehört (cp_episodes.id, auch gelöschte)',
        '--loeschen' => 'die gelisteten Dateien wirklich löschen',
    ];

    public function run(array $params)
    {
        $handle = CLI::getOption('podcast');
        $handle = is_string($handle) ? $handle : null;
        $folge = CLI::getOption('folge');
        $folge = is_string($folge) && ctype_digit($folge) ? (int) $folge : null;
        $loeschen = CLI::getOption('loeschen') !== null || array_key_exists('loeschen', $params);
        $a = new Aufraeumer();
        $mb = static fn (int $b): string => number_format($b / 1048576, 1, ',', '.') . ' MB';

        $medien = $a->uebrigeMedien($handle, null, $folge);
        $zeilen = $a->zeilenGeloeschterFolgen($handle, $folge);
        try {
            $objekte = $a->objekteOhneZeile($handle, $folge);
        } catch (\Throwable $e) {
            CLI::write('WARNUNG Objekte ohne cp_media-Zeile nicht prüfbar (Speicher): ' . mb_substr($e->getMessage(), 0, 160));
            $objekte = [];
            $speicherFehler = true;
        }

        $folgeText = static fn (?int $f): string => $f === null ? 'Folge ?' : "Folge #{$f}";
        foreach ($medien as $m) {
            CLI::write(sprintf('übrig  cp_media #%d  %s  %s  (%s, %s, %s)', $m->id, $mb((int) $m->file_size), $m->file_key,
                $folgeText($m->folge), $m->rolle, $m->datum));
        }

        foreach ($objekte as $o) {
            CLI::write(sprintf('übrig  Objekt ohne Zeile  %s  %s  (%s, unbekannt, %s)', $mb($o['size']), $o['key'], $folgeText($o['folge']), $o['datum']));
        }

        foreach ($zeilen as $id) {
            CLI::write("übrig  Abspann-Zeile der gelöschten Folge #{$id}");
        }

        $summe = array_sum(array_map(static fn ($m): int => (int) $m->file_size, $medien)) + array_sum(array_column($objekte, 'size'));
        CLI::write(sprintf('Summe: %d Datei(en), %s; %d Zeile(n) gelöschter Folgen', count($medien) + count($objekte), $mb($summe), count($zeilen)));
        if (! $loeschen) {
            CLI::write('Nichts gelöscht. Zum Löschen: --loeschen');

            return isset($speicherFehler) ? 3 : 0;
        }

        $fehler = 0;
        foreach ($medien as $m) {
            $r = $a->medienLoeschen((int) $m->id);
            $fehler += str_contains($r, ' gelöscht (') ? 0 : 1;
            CLI::write($r);
        }

        foreach ($objekte as $o) {
            $r = $a->objektLoeschen($o['key']);
            $fehler += str_ends_with($r, ' gelöscht') ? 0 : 1;
            CLI::write($r);
        }

        foreach ($zeilen as $id) {
            CLI::write($a->zeileLoeschen($id));
        }

        return $fehler > 0 || isset($speicherFehler) ? 3 : 0;
    }
}
