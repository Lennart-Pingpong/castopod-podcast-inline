<?php

declare(strict_types=1);

/**
 * castpod-patches: Haken je Folge, Umschalten von audio_id, Zurückhalten, Vorbelegung (Abspann T3).
 *
 * 04.12.2026, Abspann-Patch T3. Auftrag: „wenn der haken gesetzt ist dann erstellst du eine kopie mit
 * dem abspann dran. lass das original liegen. dann kann man den haken auch wieder rausmachen.“
 *
 * Grundsatz: Wohin audio_id zeigt, ist eine reine Funktion des Datenbankstands (ziel()). Jeder, der
 * einen Eingang davon ändert (Haken, Kopie fertig, Abspann getauscht/entfernt), ruft danach schalten().
 * schalten() sperrt zuerst die Folgen-Zeile und die Abspann-Zeile (SELECT … FOR UPDATE) und entscheidet dann auf
 * frisch gelesenen Daten. Wer zuletzt kommt, sieht den letzten Stand.
 *
 * Nicht unter der Bau-Sperre (GET_LOCK, 15–60 s): der Haken im Browser müsste so lange warten. Die Zeilensperre
 * hält Millisekunden; Haken und Bau serialisieren sich daran, wenn sie umschalten.
 */

namespace Modules\Abspann;

use App\Models\EpisodeModel;
use CodeIgniter\Database\BaseConnection;

final class Schalter
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * Alles, was eine Entscheidung braucht, in einer Abfrage: Folge, Podcast, Abspann des Podcasts,
     * Haken-Zeile und die drei Medien (Audio der Folge, Original, Kopie).
     */
    private function lageSql(string $wo): string
    {
        $t = fn (string $n): string => $this->db->prefixTable($n);

        return 'SELECT e.id AS folge_id, e.podcast_id, e.guid, e.slug, e.audio_id, e.published_at, e.created_at AS folge_angelegt,
                p.handle, pa.media_id AS abspann_media_id, pa.abspann_sha256 AS fassung, pa.vorbelegen_seit,
                ea.episode_id AS zeile, ea.gewuenscht, ea.gewuenscht_seit, ea.original_media_id, ea.kopie_media_id,
                ea.original_sha256, ea.abspann_sha256, ea.status, ea.fehler, ea.status_am, ea.erstmals_fertig_am,
                am.file_key AS audio_key, am.file_mimetype AS audio_mime,
                om.id AS orig_da, km.id AS kopie_da, (kd.sha256 = ea.kopie_sha256 AND g.quelle_sha256 = ea.original_sha256) AS kopie_aus_original
            FROM ' . $t('episodes') . ' e
            JOIN ' . $t('podcasts') . ' p ON p.id = e.podcast_id
            LEFT JOIN ' . $t('podcast_abspann') . ' pa ON pa.podcast_id = e.podcast_id
            LEFT JOIN ' . $t('episode_abspann') . ' ea ON ea.episode_id = e.id
            LEFT JOIN ' . $t('media') . ' am ON am.id = e.audio_id
            LEFT JOIN ' . $t('media') . ' om ON om.id = ea.original_media_id
            LEFT JOIN ' . $t('media') . ' km ON km.id = ea.kopie_media_id
            LEFT JOIN ' . $t('abspann_datei') . ' kd ON kd.media_id = ea.kopie_media_id
            LEFT JOIN ' . $t('abspann_gebaut') . ' g ON g.sha256 = ea.kopie_sha256
            WHERE ' . $wo;
    }

    public function lage(int $episodeId): ?object
    {
        return $this->db->query($this->lageSql('e.id = ?'), [$episodeId])->getRow();
    }

    /**
     * Haken wirksam? Mit Zeile: der gespeicherte Haken. Ohne Zeile: Vorbelegung des Podcasts, aber nur
     * für Folgen, die nach dem Einschalten angelegt wurden, und nie für importierte Folgen (die tragen ein
     * Veröffentlichungsdatum VOR ihrer Anlage – so kamen Servus KI 1–18 aus Podigee, mit Abspann im Audio).
     */
    public static function gewuenscht(object $l): bool
    {
        if ($l->zeile !== null) {
            return (int) $l->gewuenscht === 1;
        }

        return self::vorbelegt($l);
    }

    public static function vorbelegt(object $l): bool
    {
        return $l->vorbelegen_seit !== null
            && (string) $l->folge_angelegt >= (string) $l->vorbelegen_seit
            && ($l->published_at === null || (string) $l->published_at >= (string) $l->folge_angelegt);
    }

    /** wann der Haken wirksam wurde (für „vor der Veröffentlichung gesetzt?“) */
    public static function gewuenschtSeit(object $l): ?string
    {
        return $l->zeile !== null ? $l->gewuenscht_seit : (self::vorbelegt($l) ? $l->folge_angelegt : null);
    }

    public static function istMp3(object $l): bool
    {
        // nach dem Inhalt (MIME), nicht nach dem Schlüssel – wie der Bau (Kritik T3 F6)
        return $l->audio_mime === 'audio/mpeg';
    }

    /**
     * Die Kopie ist noch so, wie wir sie gebaut haben, und aus dem heutigen Original gebaut – beides über Fingerabdrücke
     * (cp_abspann_datei, cp_abspann_gebaut; vom Bau gepflegt). Keine Zeitstempel.
     */
    public static function kopiePasst(object $l): bool
    {
        return $l->kopie_da !== null && (int) $l->kopie_aus_original === 1;
    }

    /** Art der Audiodatei aus dem Inhalt (MIME), nicht aus dem Schlüssel: Castopod behält beim Ersetzen den alten Namen (F6). */
    public static function format(?string $mime): string
    {
        return match ($mime) {
            'audio/mpeg' => 'MP3',
            'audio/mp4', 'audio/x-m4a', 'audio/m4a', 'video/mp4' => 'M4A',
            null, ''     => 'unbekannt',
            default      => strtoupper((string) preg_replace('#^.*/(x-)?#', '', $mime)),
        };
    }

    /** Hörer bekommen gerade die passende Kopie. */
    public static function laeuftMitAbspann(object $l): bool
    {
        return $l->kopie_media_id !== null && (int) $l->audio_id === (int) $l->kopie_media_id && self::kopiePasst($l);
    }

    /**
     * Wohin audio_id zeigen soll; null = nicht anfassen.
     * - Kopie: Haken, Abspann hinterlegt, Kopie aus dem heutigen Original gebaut. Eine Kopie mit ÄLTEREM Abspann zählt
     *   auch (Abspann getauscht: Hörer behalten die alte Kopie, bis die neue fertig ist).
     * - sonst das Original.
     */
    public static function ziel(object $l): ?int
    {
        if ($l->zeile === null) {
            return null;
        }

        if (self::gewuenscht($l) && $l->fassung !== null && self::kopiePasst($l)) {
            return (int) $l->kopie_media_id;
        }

        return $l->orig_da !== null ? (int) $l->original_media_id : null;
    }

    /**
     * Entscheidung 6 („erst ausliefern, wenn die Kopie fertig ist“): Diese Folge darf Hörern gerade nicht
     * ausgeliefert werden. Gilt nur für die ERSTveröffentlichung: Der Haken war vor der Veröffentlichung gesetzt,
     * und die Folge hat veröffentlicht noch nie mit Abspann ausgeliefert. War sie schon draußen (ohne oder mit
     * Abspann), ist eine Fassung verteilt, und ein Verschwinden aus dem Feed schadet mehr – nach einem Ersetzen
     * läuft die neue Datei ohne Abspann, bis die neue Kopie fertig ist (Architekt, 04.12.2026, G2).
     * M4A (geht nie) und „kein Abspann hinterlegt“ halten nicht zurück: Da kommt keine Kopie.
     */
    public static function zurueckgehalten(object $l): bool
    {
        $seit = self::gewuenschtSeit($l);
        if (! self::gewuenscht($l) || $l->abspann_media_id === null || ! self::istMp3($l) || $seit === null
            || ($l->erstmals_fertig_am ?? null) !== null) {
            return false;
        }

        if ($l->published_at !== null && (string) $l->published_at < (string) $seit) {
            return false;
        }

        return ! self::laeuftMitAbspann($l);
    }

    /**
     * Veröffentlichte Folgen eines Podcasts, die gerade zurückgehalten werden (für den Feed).
     * Eine Abfrage; ohne Abspann am Podcast kommt sofort nichts zurück.
     *
     * @return list<object>
     */
    public function zurueckgehalteneFolgen(int $podcastId): array
    {
        $rows = $this->db->query(
            $this->lageSql('e.podcast_id = ? AND pa.media_id IS NOT NULL AND e.published_at IS NOT NULL
                AND (ea.gewuenscht = 1 OR (ea.episode_id IS NULL AND pa.vorbelegen_seit IS NOT NULL))'),
            [$podcastId]
        )->getResult();

        return array_values(array_filter($rows, self::zurueckgehalten(...)));
    }

    public function zurueckgehalteneFolge(string $handle, string $slug): ?object
    {
        $l = $this->db->query($this->lageSql('p.handle = ? AND e.slug = ?'), [$handle, $slug])->getRow();

        return $l !== null && self::zurueckgehalten($l) ? $l : null;
    }

    /**
     * audio_id nach ziel() setzen. Eigene Transaktion mit Zeilensperre; Cache des Podcasts danach leeren.
     *
     * @return array{vorher: ?int, nachher: ?int}
     */
    public function schalten(int $episodeId): array
    {
        $r = $this->inTransaktion(function () use ($episodeId): array {
            $this->sperren($episodeId);
            $l = $this->lage($episodeId);
            $ziel = $l === null ? null : self::ziel($l);
            $vorher = $l === null || $l->audio_id === null ? null : (int) $l->audio_id;
            $geaendert = $ziel !== null && $ziel !== $vorher;
            if ($geaendert) {
                // is_published_on_hubs = 0 wie Castopods attemptEdit, damit Hubs den geänderten Feed erfahren
                $this->db->table('episodes')->where('id', $episodeId)->update(['audio_id' => $ziel, 'is_published_on_hubs' => 0]);
            }

            $nachher = $geaendert ? $ziel : $vorher;
            // G2: einmal veröffentlicht MIT Abspann ausgeliefert → nie mehr zurückhalten
            if ($l !== null && $l->erstmals_fertig_am === null && $nachher !== null && $nachher === (int) $l->kopie_media_id
                && self::kopiePasst($l) && $l->published_at !== null && (string) $l->published_at <= gmdate('Y-m-d H:i:s')) {
                $this->db->table('episode_abspann')->where('episode_id', $episodeId)->update(['erstmals_fertig_am' => gmdate('Y-m-d H:i:s')]);
            }

            return ['vorher' => $vorher, 'nachher' => $nachher, 'geaendert' => $geaendert];
        });

        if ($r['geaendert']) {
            $this->cacheLeeren($episodeId);
            log_message('info', "Abspann: Folge #{$episodeId} audio_id {$r['vorher']} → {$r['nachher']}");
        }

        return ['vorher' => $r['vorher'], 'nachher' => $r['nachher']];
    }

    /**
     * Sperren in fester Reihenfolge: erst die Folge (cp_episodes, gibt es immer), dann unsere Zeile. Ohne diese
     * Reihenfolge liefen INSERT IGNORE + SELECT … FOR UPDATE bei zwei gleichzeitigen Klicks in einen InnoDB-Deadlock.
     */
    private function sperren(int $episodeId): void
    {
        $this->abfrage('SELECT id FROM ' . $this->db->prefixTable('episodes') . ' WHERE id = ? FOR UPDATE', [$episodeId]);
        $this->abfrage('SELECT episode_id FROM ' . $this->db->prefixTable('episode_abspann') . ' WHERE episode_id = ? FOR UPDATE', [$episodeId]);
    }

    /** Abfrage, die bei einem Datenbankfehler wirft (CI gibt in einer Transaktion sonst nur false zurück) */
    private function abfrage(string $sql, array $werte = []): mixed
    {
        $r = $this->db->query($sql, $werte);
        if ($r === false) {
            $f = $this->db->error();

            throw new \RuntimeException((string) ($f['message'] ?? 'Datenbankfehler'), (int) ($f['code'] ?? 0));
        }

        return $r;
    }

    /** Transaktion: bei einer Ausnahme zurückrollen und weiterwerfen */
    private function inTransaktion(callable $arbeit): mixed
    {
        $this->db->transBegin();
        try {
            $r = $arbeit();
            $this->db->transCommit();

            return $r;
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Derselbe Aufruf, den Castopod nach jedem Bearbeiten einer Folge macht (EpisodeModel afterUpdate):
     * Feed-, Seiten- und Folgen-Cache des Podcasts weg (podcast#<id>*, podcast-<handle>*, …).
     * Ohne das zeigt der Feed die alte length und /audio/ leitet auf die alte Datei weiter
     * (getEpisodeBySlug cacht die Folge samt audio_id für ein Jahrzehnt).
     */
    public function cacheLeeren(int $episodeId): void
    {
        (new EpisodeModel())->clearCache(['id' => $episodeId]);
    }

    /**
     * Haken setzen oder entfernen und sofort umschalten.
     *
     * @return array{vorher: ?int, nachher: ?int, bauen: bool}
     */
    public function hakenSetzen(int $episodeId, int $podcastId, bool $an, ?int $userId): array
    {
        $t = $this->db->prefixTable('episode_abspann');
        $jetzt = date('Y-m-d H:i:s');
        $this->inTransaktion(function () use ($t, $episodeId, $podcastId, $an, $userId, $jetzt): void {
            $this->abfrage('SELECT id FROM ' . $this->db->prefixTable('episodes') . ' WHERE id = ? FOR UPDATE', [$episodeId]);
            $this->abfrage("INSERT IGNORE INTO {$t} (episode_id, podcast_id, gewuenscht) VALUES (?, ?, 0)", [$episodeId, $podcastId]);
            $alt = $this->abfrage("SELECT gewuenscht, status FROM {$t} WHERE episode_id = ? FOR UPDATE", [$episodeId])->getRow();
            $daten = ['gewuenscht' => $an ? 1 : 0, 'updated_by' => $userId, 'updated_at' => $jetzt];
            if ($an && (int) $alt->gewuenscht !== 1) {
                $daten['gewuenscht_seit'] = $jetzt;
            }

            if ($an && $alt->status === null) {
                $daten['status'] = 'wartet';
                $daten['status_am'] = $jetzt;
            }

            $this->db->table('episode_abspann')->where('episode_id', $episodeId)->update($daten);
        });

        $r = $this->schalten($episodeId);
        $l = $this->lage($episodeId);

        return $r + ['bauen' => $l !== null && $an && ! self::laeuftMitAbspann($l) && $l->fassung !== null && self::istMp3($l)];
    }

    /**
     * Vorbelegung festschreiben: Folgen, die nach dem Einschalten angelegt wurden und noch keine Zeile
     * haben, bekommen gewuenscht=1 (gewuenscht_seit = Anlage der Folge). Nötig, bevor die Vorbelegung
     * ausgeschaltet wird, und damit abspann:bauen sie findet.
     */
    public function vorbelegungAnwenden(?int $podcastId = null): int
    {
        $e = $this->db->prefixTable('episodes');
        $pa = $this->db->prefixTable('podcast_abspann');
        $ea = $this->db->prefixTable('episode_abspann');
        $this->db->query(
            "INSERT IGNORE INTO {$ea} (episode_id, podcast_id, gewuenscht, gewuenscht_seit, status, status_am)
             SELECT e.id, e.podcast_id, 1, e.created_at, 'wartet', UTC_TIMESTAMP() FROM {$e} e
             JOIN {$pa} pa ON pa.podcast_id = e.podcast_id
             LEFT JOIN {$ea} ea ON ea.episode_id = e.id
             WHERE ea.episode_id IS NULL AND pa.vorbelegen_seit IS NOT NULL AND e.created_at >= pa.vorbelegen_seit
               AND (e.published_at IS NULL OR e.published_at >= e.created_at)"
            . ($podcastId !== null ? ' AND e.podcast_id = ' . (int) $podcastId : '')
        );

        return $this->db->affectedRows();
    }

    /** alle Folgen eines Podcasts neu entscheiden (z. B. nachdem der Abspann entfernt wurde) */
    public function podcastSchalten(int $podcastId): int
    {
        $n = 0;
        foreach ($this->db->table('episode_abspann ea')->select('ea.episode_id')
            ->join('episodes e', 'e.id = ea.episode_id')->where('e.podcast_id', $podcastId)->get()->getResult() as $r) {
            $s = $this->schalten((int) $r->episode_id);
            $n += $s['vorher'] !== $s['nachher'] ? 1 : 0;
        }

        return $n;
    }

    /**
     * Den Bau im Hintergrund anstoßen (Haken gesetzt, Folge angelegt/ersetzt/veröffentlicht/gelöscht,
     * Abspann getauscht). Der Webprozess wartet nicht; Sperre je Folge und der Cron als Netz sorgen dafür,
     * dass nichts doppelt oder gar nicht passiert. Ausgabe ins Log writable/logs/abspann-anstoss.log.
     *
     * @param list<string> $argumente z. B. ['--folge', '57']
     */
    public static function anstossen(array $argumente): bool
    {
        if (getenv('ABSPANN_KEIN_ANSTOSS') === '1') {
            return false;
        }

        $befehl = 'nohup /usr/local/bin/php ' . escapeshellarg(ROOTPATH . 'spark') . ' abspann:bauen '
            . implode(' ', array_map('escapeshellarg', $argumente))
            . ' >> ' . escapeshellarg(WRITEPATH . 'logs/abspann-anstoss.log') . ' 2>&1 < /dev/null &';
        @exec($befehl, $aus, $rc);
        if ($rc !== 0) {
            log_message('error', "Abspann: Anstoß gescheitert (Exit {$rc}): {$befehl}");

            return false;
        }

        return true;
    }
}
