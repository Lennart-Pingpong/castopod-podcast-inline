<?php

declare(strict_types=1);

/**
 * castpod-patches: Was der Abspann-Patch liegen lässt – auflisten und nur auf ausdrücklichen Befehl löschen.
 *
 * 05.12.2026, Abspann T3 (Entscheidung der Redaktion: einfache Lösung). Der Bau löscht nie eine Audiodatei. Übrig
 * bleiben dabei: frühere Kopien (nach Neubau: Original ersetzt, Abspann getauscht), frühere Original-Dateien (nach
 * „Audio ersetzen“ in die ausgelieferte Kopie wird die Kopie-Datei das Original), Dateien gelöschter Folgen (Castopod
 * löscht nur das Medium hinter audio_id) und Objekte unter abspann-kopien/ ohne cp_media-Zeile (Absturz beim Hochladen).
 *
 * „Übrig“ heißt: Audio-Medium, das wir kennen (cp_abspann_datei) oder das unter abspann-kopien/ liegt, und das weder
 * eine Folge ausliefert (audio_id) noch Original/Kopie einer bestehenden Folge noch Abspann eines Podcasts ist.
 * Unmittelbar vor jedem Löschen wird das für genau diese Datei noch einmal geprüft.
 */

namespace Modules\Abspann\Bau;

use CodeIgniter\Database\BaseConnection;
use Modules\Kapitel\Abgleich;
use Modules\Media\Entities\Audio;
use Modules\Media\FileManagers\S3;
use Modules\Media\Models\MediaModel;

final class Aufraeumer
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * @param ?int $folge nur, was zu dieser Folge gehört (cp_abspann_datei oder Schlüssel abspann-kopien/<folge>-…)
     *
     * @return list<object{id: int, file_key: string, file_size: int, folge: ?int, rolle: string, datum: string}> übrige
     *         Audio-Medien (nur Datenbank, billig); Rolle: alte Kopie (Fingerabdruck einer gebauten Kopie), frühere Datei
     *         (sonst bekannt: früheres Original oder eine neuere, nicht gewählte Hochladung), unbekannt
     */
    public function uebrigeMedien(?string $handle = null, ?int $nurId = null, ?int $folge = null): array
    {
        $t = fn (string $n): string => $this->db->prefixTable($n);
        $rows = $this->db->query("SELECT m.id, m.file_key, m.file_size, m.updated_at AS datum, d.episode_id,
                CASE WHEN g.sha256 IS NOT NULL THEN 'alte Kopie' WHEN d.media_id IS NOT NULL THEN 'frühere Datei' ELSE 'unbekannt' END AS rolle
            FROM {$t('media')} m
            LEFT JOIN {$t('abspann_datei')} d ON d.media_id = m.id
            LEFT JOIN {$t('abspann_gebaut')} g ON g.sha256 = d.sha256
            WHERE m.type = 'audio'
              AND (m.id IN (SELECT media_id FROM {$t('abspann_datei')}) OR m.file_key LIKE 'podcasts/%/abspann-kopien/%')
              AND m.id NOT IN (SELECT audio_id FROM {$t('episodes')} WHERE audio_id IS NOT NULL)
              AND m.id NOT IN (SELECT ea.original_media_id FROM {$t('episode_abspann')} ea JOIN {$t('episodes')} e ON e.id = ea.episode_id WHERE ea.original_media_id IS NOT NULL)
              AND m.id NOT IN (SELECT ea.kopie_media_id FROM {$t('episode_abspann')} ea JOIN {$t('episodes')} e ON e.id = ea.episode_id WHERE ea.kopie_media_id IS NOT NULL)
              AND m.id NOT IN (SELECT media_id FROM {$t('podcast_abspann')} WHERE media_id IS NOT NULL)"
            . ($nurId !== null ? ' AND m.id = ' . $nurId : '') . ' ORDER BY m.id')->getResult();

        foreach ($rows as $r) {
            $r->folge = $r->episode_id !== null ? (int) $r->episode_id : self::folgeAusSchluessel((string) $r->file_key);
        }

        return array_values(array_filter($rows, static fn ($r): bool => ($handle === null || str_starts_with((string) $r->file_key, "podcasts/{$handle}/"))
            && ($folge === null || $r->folge === $folge)));
    }

    /** unsere Kopien heißen abspann-kopien/<folge>-<zufall>.mp3 */
    public static function folgeAusSchluessel(string $key): ?int
    {
        return preg_match('#/abspann-kopien/(\d+)-[0-9a-f]+\.mp3$#', $key, $t) === 1 ? (int) $t[1] : null;
    }

    /** @return list<array{key: string, size: int, folge: ?int, datum: string}> Objekte unter abspann-kopien/ ohne cp_media-Zeile (S3-Liste) */
    public function objekteOhneZeile(?string $handle = null, ?int $folge = null): array
    {
        $fm = service('file_manager');
        if (! $fm instanceof S3) {
            return [];
        }

        $q = $this->db->table('podcasts')->select('handle');
        if ($handle !== null) {
            $q->where('handle', $handle);
        }

        $aus = [];
        foreach ($q->get()->getResult() as $p) {
            $praefix = KopieBauer::praefix((string) $p->handle);
            $kopf = Abgleich::kopfSchluessel($fm, $praefix);
            foreach ($fm->s3->getPaginator('ListObjectsV2', ['Bucket' => config('Media')->s3['bucket'], 'Prefix' => $kopf]) as $seite) {
                foreach ($seite['Contents'] ?? [] as $o) {
                    $key = $praefix . substr((string) $o['Key'], strlen($kopf));
                    $nr = self::folgeAusSchluessel($key);
                    if (($folge === null || $nr === $folge) && $this->db->table('media')->where('file_key', $key)->countAllResults() === 0) {
                        $aus[] = ['key' => $key, 'size' => (int) $o['Size'], 'folge' => $nr, 'datum' => $o['LastModified']->format('Y-m-d H:i:s')];
                    }
                }
            }
        }

        return $aus;
    }

    /** @return list<int> Abspann-Zeilen, deren Folge Castopod gelöscht hat */
    public function zeilenGeloeschterFolgen(?string $handle = null, ?int $folge = null): array
    {
        $q = $this->db->table('episode_abspann ea')->select('ea.episode_id')
            ->join('episodes e', 'e.id = ea.episode_id', 'left')->where('e.id IS NULL', null, false);
        if ($folge !== null) {
            $q->where('ea.episode_id', $folge);
        }

        if ($handle !== null) {
            $q->join('podcasts p', 'p.id = ea.podcast_id')->where('p.handle', $handle);
        }

        return array_map(static fn ($r): int => (int) $r->episode_id, $q->get()->getResult());
    }

    /** ein übriges Medium löschen (Zeile, dann Objekt) – nur, wenn es unmittelbar vorher noch übrig ist */
    public function medienLoeschen(int $id): string
    {
        $m = $this->uebrigeMedien(null, $id)[0] ?? null;
        if ($m === null) {
            return "cp_media #{$id} ist nicht (mehr) übrig – bleibt";
        }

        if (! (new MediaModel('audio'))->delete($id)) {
            return "cp_media #{$id}: Zeile ließ sich nicht löschen";
        }

        $this->db->table('abspann_datei')->where('media_id', $id)->delete();

        return (new Audio(['file_key' => $m->file_key]))->deleteFile()
            ? "cp_media #{$id} gelöscht ({$m->file_key})"
            : "cp_media #{$id}: Zeile gelöscht, Objekt {$m->file_key} nicht (bitte von Hand)";
    }

    public function objektLoeschen(string $key): string
    {
        if ($this->db->table('media')->where('file_key', $key)->countAllResults() > 0) {
            return "{$key} hat inzwischen eine cp_media-Zeile – bleibt";
        }

        return service('file_manager')->delete($key) ? "Objekt {$key} gelöscht" : "Objekt {$key} ließ sich nicht löschen";
    }

    /** Zeile einer gelöschten Folge weg, sobald keines ihrer Medien mehr da ist */
    public function zeileLoeschen(int $episodeId): string
    {
        $z = $this->db->table('episode_abspann')->where('episode_id', $episodeId)->get()->getRow();
        foreach ([$z?->original_media_id, $z?->kopie_media_id] as $id) {
            if ($id !== null && $this->db->table('media')->where('id', $id)->countAllResults() > 0) {
                return "Zeile der gelöschten Folge #{$episodeId} bleibt: cp_media #{$id} ist noch da";
            }
        }

        $this->db->table('episode_abspann')->where('episode_id', $episodeId)->delete();
        $this->db->query('DELETE FROM ' . $this->db->prefixTable('abspann_datei') . ' WHERE episode_id = ? AND media_id NOT IN (SELECT id FROM '
            . $this->db->prefixTable('media') . ')', [$episodeId]);

        return "Zeile der gelöschten Folge #{$episodeId} entfernt";
    }
}
