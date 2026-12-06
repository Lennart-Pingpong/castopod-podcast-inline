<?php

declare(strict_types=1);

/**
 * castpod-patches: `php spark abspann:bauen` – baut für jede Folge mit Abspann-Haken die Kopie
 * „Original + Abspann“, wenn sie fehlt oder veraltet ist (Original geändert oder Abspann des
 * Podcasts getauscht). Die Logik steckt in modules/Abspann/Bau.
 *
 * 03.12.2026, Abspann-Patch T2. Seit T3 (04.12.2026) schaltet der Lauf audio_id auch um (Haken + fertige
 * Kopie → Kopie, sonst Original) und erkennt neu hochgeladene Dateien am Fingerabdruck. Er löscht nie eine
 * Audiodatei (Runde 5, 05.12.2026); am Ende meldet er nur die Summe dessen, was liegt (abspann:aufraeumen).
 * Angestoßen wird er sofort aus dem Admin (Haken, Anlegen/Ersetzen/Veröffentlichen/Löschen einer Folge,
 * Abspann getauscht) und als Netz vom Cron (werkzeuge/abspann-cron.sh).
 *
 *   docker exec -u www-data castopod php /app/spark abspann:bauen [--podcast <id|handle>] [--folge <id>] [--neu]
 *
 * Exit-Codes wie kapitel:aus-shownotes (der Cron-Wrapper meldet alles ≠ 0):
 *   0 = gelaufen, ohne Fehler und Warnung
 *   1 = FEHLER bei mindestens einer Folge (auch „nur MP3“ – die Redaktion soll es sehen)
 *   3 = WARNUNG (z. B. Umschalten gescheitert)
 * Mehrere Läufe gleichzeitig sind erlaubt; jede Folge baut nur einer (Sperre je Folge).
 */

namespace Modules\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Abspann\Bau\Aufraeumer;
use Modules\Abspann\Bau\KopieBauer;
use Modules\Abspann\Schalter;

class AbspannBauen extends BaseCommand
{
    protected $group = 'castpod-patches';

    protected $name = 'abspann:bauen';

    protected $description = 'Baut für Folgen mit Abspann-Haken die Kopie mit angehängtem Abspann (Original bleibt unverändert).';

    protected $usage = 'abspann:bauen [--podcast <id|handle>] [--folge <id>] [--neu]';

    /**
     * @var array<string, string>
     */
    protected $options = [
        '--podcast' => 'nur dieser Podcast (id oder Handle)',
        '--folge'   => 'nur diese Folge (cp_episodes.id)',
        '--neu'     => 'auch aktuelle Kopien neu bauen',
    ];

    public function run(array $params)
    {
        // wie kapitel:aus-shownotes: „--folge 57“ und „--folge=57“ annehmen
        $opt = static function (string $name): mixed {
            foreach (CLI::getOptions() as $k => $v) {
                if (str_starts_with((string) $k, $name . '=')) {
                    return substr((string) $k, strlen($name) + 1);
                }
            }

            return CLI::getOption($name);
        };
        $podcast = $opt('podcast');
        $folge = $opt('folge');
        $neu = CLI::getOption('neu') !== null || array_key_exists('neu', $params);
        if ($folge !== null && ! ctype_digit((string) $folge)) {
            CLI::error('--folge erwartet eine Zahl (cp_episodes.id)');

            return 1;
        }

        $podcastId = null;
        if ($podcast !== null) {
            $row = db_connect()->table('podcasts')->select('id')
                ->where(ctype_digit((string) $podcast) ? 'id' : 'handle', $podcast)->get()->getRow();
            if ($row === null) {
                CLI::error("Podcast {$podcast} gibt es nicht.");

                return 1;
            }

            $podcastId = (int) $row->id;
        }

        $bauer = new KopieBauer();
        foreach ($bauer->alteArbeitsverzeichnisseWeg() as $pfad) {
            CLI::write("Reste eines abgebrochenen Laufs entfernt: {$pfad}");
        }

        $fehler = 0;
        $warnungen = 0;
        $n = (new Schalter())->vorbelegungAnwenden($podcastId);
        if ($n > 0) {
            CLI::write("Vorbelegung: {$n} neue Folge(n) bekommen den Haken");
        }

        $folgen = $bauer->kandidaten($podcastId, $folge === null ? null : (int) $folge);
        CLI::write(count($folgen) . ' Folge(n) mit Abspann-Zeile');
        $zaehler = [];
        foreach ($folgen as $id) {
            $start = microtime(true);
            $r = $bauer->bearbeiten($id, $neu);
            $zaehler[$r['aktion']] = ($zaehler[$r['aktion']] ?? 0) + 1;
            $fehler += $r['aktion'] === KopieBauer::FEHLER ? 1 : 0;
            CLI::write(sprintf('#%d: %s%s (%.1f s)', $id, $r['aktion'], $r['grund'] !== null ? ' – ' . $r['grund'] : '', microtime(true) - $start));
            foreach ($bauer->meldungen as $m) {
                $warnungen += str_starts_with($m, 'WARNUNG ') ? 1 : 0;
                CLI::write('    ' . $m);
            }
        }

        // nur melden, nie löschen (Runde 5): Summe der liegengebliebenen Dateien, aus der Datenbank
        $uebrig = (new Aufraeumer())->uebrigeMedien();
        if ($uebrig !== []) {
            CLI::write(sprintf('Übrig: %d Audiodatei(en), %.1f MB – ansehen/löschen von Hand: spark abspann:aufraeumen',
                count($uebrig), array_sum(array_map(static fn ($m): int => (int) $m->file_size, $uebrig)) / 1048576));
        }

        ksort($zaehler);
        CLI::write('Summe: ' . ($zaehler === [] ? '–' : implode(', ', array_map(static fn ($k, $v): string => "{$k} {$v}", array_keys($zaehler), $zaehler))));

        return $fehler > 0 ? 1 : ($warnungen > 0 ? 3 : 0);
    }
}
