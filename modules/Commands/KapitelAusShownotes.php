<?php

declare(strict_types=1);

/**
 * castpod-patches: `php spark kapitel:aus-shownotes` – Castopod-Kapitel aus den Zeitstempeln
 * der Folgenbeschreibung. Liegt in modules/Commands, weil CodeIgniter spark-Kommandos nur in
 * <Namespace-Wurzel>/Commands sucht ("Modules" → /app/modules/). Die Logik steckt in
 * modules/Kapitel (Parser, Abgleich).
 *
 * Live über Host-Cron (Castopods Zeitplaner ist Kerncode):
 *   docker exec -u www-data castopod php /app/spark kapitel:aus-shownotes
 * Exit-Codes (Runde 4, Befund A6 – der Cron-Wrapper meldet alles ≠ 0 per ntfy):
 *   0 = gelaufen, ohne WARNUNG (auch ohne Änderungen)
 *   1 = FEHLER: Ausnahme bei mindestens einer Folge (hat Vorrang vor 3)
 *   2 = ein anderer Lauf ist gerade aktiv, nichts getan
 *   3 = WARNUNG bei mindestens einer Folge (z. B. alte Datei nicht lesbar und darum ausstehend,
 *       Upload über unsere alte Datei zurückgestellt, Datei nicht gelöscht) – braucht einen Blick
 * Gilt für den Trockenlauf genauso (er meldet dieselben WARNUNGen wie der echte Lauf).
 */

namespace Modules\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Kapitel\Abgleich;
use Throwable;

class KapitelAusShownotes extends BaseCommand
{
    protected $group = 'castpod-patches';

    protected $name = 'kapitel:aus-shownotes';

    protected $description = 'Erzeugt Castopod-Kapitel aus Zeitstempeln in der Folgenbeschreibung (hochgeladene Kapitel bleiben unberührt).';

    protected $usage = 'kapitel:aus-shownotes [--podcast=<handle>] [--folge=<id>] [--trocken] [--alle]';

    /**
     * @var array<string, string>
     */
    protected $options = [
        '--podcast' => 'nur dieser Podcast (Handle)',
        '--folge'   => 'nur diese Folge (cp_episodes.id)',
        '--trocken' => 'nichts schreiben, nur auflisten, was passieren würde',
        '--alle'    => 'auch Folgen ohne Zeitstempel und ohne Aktion auflisten',
    ];

    public function run(array $params)
    {
        // CodeIgniter kennt nur „--folge 57“; „--folge=57“ landete als Option „folge=57“ und wurde
        // still ignoriert (Lauf über alle Folgen). Beide Schreibweisen annehmen.
        $opt = static function (string $name): mixed {
            foreach (CLI::getOptions() as $k => $v) {
                if (str_starts_with((string) $k, $name . '=')) {
                    return substr((string) $k, strlen($name) + 1);
                }
            }

            return CLI::getOption($name);
        };
        $handle = $opt('podcast');
        $folge = $opt('folge');
        $trocken = CLI::getOption('trocken') !== null || array_key_exists('trocken', $params);
        $alle = CLI::getOption('alle') !== null || array_key_exists('alle', $params);
        if ($folge !== null && ! ctype_digit((string) $folge)) {
            CLI::error('--folge erwartet eine Zahl (cp_episodes.id)');

            return 1;
        }

        $db = db_connect();
        // Ein Lauf zur Zeit – auch wenn jemand von Hand startet, während der Cron läuft.
        if ((int) $db->query("SELECT GET_LOCK('castpod_kapitel_aus_shownotes', 0) AS l")->getRow()->l !== 1) {
            CLI::write('Ein anderer Lauf ist aktiv – nichts getan.');

            return 2;
        }

        $abgleich = new Abgleich();
        $zaehler = [];
        $fehler = 0;
        $warnungen = 0;
        $folgen = $abgleich->folgen(is_string($handle) ? $handle : null, $folge === null ? null : (int) $folge);
        CLI::write(($trocken ? 'TROCKEN – ' : '') . count($folgen) . ' Folge(n)');
        foreach ($folgen as $f) {
            try {
                $r = $abgleich->abgleichen($f, $trocken);
            } catch (Throwable $e) {
                $fehler++;
                CLI::error(sprintf('#%d @%s/%s: FEHLER %s', $f['id'], $f['handle'], $f['slug'], $e->getMessage()));
                log_message('error', 'kapitel:aus-shownotes: Folge {id}: {msg}', ['id' => $f['id'], 'msg' => $e->getMessage()]);
                $db->transRollback(); // falls die Ausnahme mitten in einer Transaktion kam

                continue;
            }
            $schluessel = $r['aktion'] . ($r['grund'] !== null && $r['aktion'] === Abgleich::UEBERSPRUNGEN ? ': ' . $r['grund'] : '');
            $zaehler[$schluessel] = ($zaehler[$schluessel] ?? 0) + 1;
            // ohne einen einzigen Zeitstempel: nur in der Summe (sonst 50 Zeilen Rauschen je Lauf)
            $hinweise = $trocken ? $r['ergebnis']['hinweise'] : [];
            $stumm = $r['aktion'] === Abgleich::UEBERSPRUNGEN && $r['grund'] === 'keine Zeitstempel' && $r['meldungen'] === [] && $hinweise === [];
            if ($stumm && ! $alle) {
                continue;
            }
            CLI::write(sprintf(
                '#%d @%s/%s: %s | erkannt: %s%s',
                $f['id'],
                $f['handle'],
                $f['slug'],
                $schluessel . ($r['grund'] !== null && $r['aktion'] !== Abgleich::UEBERSPRUNGEN ? ' (' . $r['grund'] . ')' : ''),
                $r['ergebnis']['erkannt'] ? 'ja, ' . count($r['ergebnis']['kapitel']) . ' Kapitel' : 'nein (' . $r['ergebnis']['grund'] . ')',
                $r['media_id'] !== null ? ' | cp_media #' . $r['media_id'] : '',
            ));
            foreach ($r['ergebnis']['kapitel'] as $k) {
                CLI::write(sprintf('    %s  %s', gmdate('H:i:s', $k['startTime']), $k['title']));
            }
            foreach ($r['ergebnis']['verworfen'] as $s) {
                CLI::write(sprintf('    %s  (verworfen: nach dem Ende der Folge)', gmdate('H:i:s', $s)));
            }
            foreach ($hinweise as $h) {
                // Nur Hinweis (Runde 3): Zeile sieht aus wie ein Kapitel, zählt nach der Regel aber nicht
                CLI::write('    sieht aus wie Kapitel, zählt nicht: ' . $h);
            }
            $warnungen += count(array_filter($r['meldungen'], static fn (string $m): bool => str_starts_with($m, 'WARNUNG ')));
            foreach ($r['meldungen'] as $m) {
                CLI::write('    ' . $m); // landet über die Cron-Zeile im Log; WARNUNG-Zeilen zusätzlich im Castopod-Log (error)
            }
        }
        $db->query("SELECT RELEASE_LOCK('castpod_kapitel_aus_shownotes')");

        ksort($zaehler);
        CLI::write('Summe: ' . ($zaehler === [] ? '–' : implode(', ', array_map(static fn ($k, $v): string => "{$k} {$v}", array_keys($zaehler), $zaehler))) . ($fehler > 0 ? ", FEHLER {$fehler}" : '') . ($warnungen > 0 ? ", WARNUNG {$warnungen}" : ''));

        return $fehler > 0 ? 1 : ($warnungen > 0 ? 3 : 0);
    }
}
