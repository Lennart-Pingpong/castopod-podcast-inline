<?php

declare(strict_types=1);

/**
 * castpod-patches: Shownotes → Castopod-Kapitel abgleichen (eine Folge je Aufruf).
 *
 * Schreibt über denselben Weg wie Castopods Kapitel-Upload: Chapters-Entity +
 * MediaModel::saveMedia (Datei über den FileManager in den Speicher, Zeile in cp_media),
 * löscht nur über MediaModel::deleteMedia. Danach EpisodeModel::clearCache.
 *
 * Herkunft steht in cp_kapitel_herkunft (Migrationen 2026-10-13-120000/-130000). Regeln:
 *   keine Kapitel                              → erzeugen
 *   von uns, Kapitel geändert                  → neue Datei, umstellen; alte (nur unsere) löscht der NÄCHSTE Lauf
 *   von uns, gleich                            → nichts (kein Schreiben, kein Cache-Leeren)
 *   von uns, Zeitstempel entfernt              → unsere Kapitel abhängen; Datei löscht der nächste Lauf
 *   hochgeladen / im Admin ersetzt / extern    → nie anfassen
 *   von uns, im Admin gelöscht, Kapitel gleich → nicht wieder anlegen
 *
 * Rennen mit Castopods Upload (Runde 2, Befund A1): Castopod ersetzt beim Upload über bestehende
 * Kapitel die Datei unter DERSELBEN media_id (erst S3, dann die Zeile). Darum
 *   1. beim Umstellen die alte cp_media-Zeile sperren (FOR UPDATE) und ihren Fingerabdruck in der
 *      Transaktion prüfen – ersetzt → nichts umstellen, eigene neue Datei löschen;
 *   2. nach dem Commit Abdruck UND Inhalt der alten Datei erneut prüfen – ersetzt → zurückstellen;
 *   3. die alte Datei erst im nächsten Lauf löschen, wieder nur unverändert – ersetzt → zurückstellen.
 * Meldungen gehen als „error“ ins Log (production loggt warning nicht) und in die Kommandoausgabe.
 */

namespace Modules\Kapitel;

use App\Models\EpisodeModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Files\File;
use Modules\Media\Entities\Chapters;
use Modules\Media\Models\MediaModel;
use RuntimeException;
use Throwable;

final class Abgleich
{
    public const NEU = 'neu';

    public const AKTUALISIEREN = 'aktualisieren';

    public const ENTFERNEN = 'entfernen';

    public const UNVERAENDERT = 'unverändert';

    public const UEBERSPRUNGEN = 'übersprungen';

    public const ZURUECKGESTELLT = 'zurückgestellt';

    private const UNVERAENDERT_ALT = 'unverändert';

    private const ERSETZT = 'ersetzt';

    private const UNBEKANNT = 'unbekannt';

    private const FEHLT = 'fehlt';

    private const ABDRUCK_SPALTEN = 'file_key, file_size, file_metadata, updated_at, updated_by';

    /** @var list<string> Meldungen des laufenden abgleichen()-Aufrufs */
    private array $meldungen = [];

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /** Ist diese cp_media-Zeile von uns erzeugt (und seitdem nicht im Admin ersetzt)? Für die Folgenseite. */
    public static function istAutomatisch(int $mediaId): bool
    {
        $db = db_connect();
        $h = $db->table('kapitel_herkunft')->where('media_id', $mediaId)->get()->getRowArray();

        return $h !== null && hash_equals((string) $h['media_fingerprint'], self::fingerabdruck($db, $mediaId) ?? '');
    }

    /**
     * Folgen für den Lauf: alle (auch geplante/unveröffentlichte), optional eingegrenzt.
     *
     * @return list<array<string, mixed>>
     */
    public function folgen(?string $handle, ?int $folgeId): array
    {
        $q = $this->db->table('episodes e')
            ->select('e.id, e.slug, e.title, e.description_markdown, e.chapters_id, e.chapters_remote_url, e.updated_by, p.id AS podcast_id, p.handle, p.language_code, m.file_metadata AS audio_metadata')
            ->join('podcasts p', 'p.id = e.podcast_id')
            ->join('media m', 'm.id = e.audio_id', 'left')
            ->orderBy('p.handle')->orderBy('e.id');
        if ($handle !== null) {
            $q->where('p.handle', $handle);
        }
        if ($folgeId !== null) {
            $q->where('e.id', $folgeId);
        }

        return $q->get()->getResultArray();
    }

    /**
     * @param array<string, mixed> $f Zeile aus folgen()
     *
     * @return array{aktion: string, grund: ?string, ergebnis: array<string, mixed>, media_id: ?int, meldungen: list<string>}
     */
    public function abgleichen(array $f, bool $trocken): array
    {
        $this->meldungen = [];
        self::pause('folge_' . (int) $f['id']); // Prüfstand: Ausnahme gezielt bei einer Folge (A4)
        $meta = json_decode((string) ($f['audio_metadata'] ?? ''), true);
        $dauer = (float) ($meta['playtime_seconds'] ?? 0);
        $md = (string) $f['description_markdown'];
        $ergebnis = Parser::lies($md, $dauer);
        $json = $ergebnis['erkannt'] ? Parser::json($ergebnis['kapitel']) : null;
        $jsonHash = $json === null ? null : hash('sha256', $json);
        $beschreibungHash = hash('sha256', $md);

        $raus = fn (string $aktion, ?string $grund = null, ?int $mediaId = null): array => [
            'aktion' => $aktion, 'grund' => $grund, 'ergebnis' => $ergebnis, 'media_id' => $mediaId, 'meldungen' => $this->meldungen,
        ];

        $episodeId = (int) $f['id'];
        $herkunft = $this->herkunft($episodeId);

        // 0. Alte Datei aus dem letzten Lauf: löschen, wenn unverändert – ersetzt → Upload wieder anhängen.
        // Läuft auch im Trockenlauf (dann nur prüfen und melden), damit --trocken dasselbe sagt wie der echte Lauf.
        $altOffen = null;
        if ($herkunft !== null && $herkunft['alt_media_id'] !== null) {
            $nach = $this->nachlauf($episodeId, $herkunft, $trocken);
            if ($nach === 'zurueck') {
                if (! $trocken) {
                    $this->cacheLeeren($episodeId);
                }

                return $raus(self::ZURUECKGESTELLT, 'Upload über unsere alte Datei – wieder angehängt');
            }
            if (! $trocken) {
                $herkunft = $this->herkunft($episodeId);
            }
            // Noch ausstehend (z. B. nicht lesbar): kein neues Umstellen, sonst würde ihr Verweis
            // überschrieben und sie bliebe für immer verwaist im Speicher.
            $altOffen = $nach === 'offen' ? (int) $herkunft['alt_media_id'] : null;
        }
        $kapitelId = $this->kapitelId($episodeId);
        $unsere = $herkunft !== null && $herkunft['media_id'] !== null ? (int) $herkunft['media_id'] : null;

        // 1. Fremde Kapitel: nie anfassen
        if ($kapitelId === null && trim((string) $f['chapters_remote_url']) !== '') {
            return $raus(self::UEBERSPRUNGEN, 'externe Kapitel-Adresse');
        }
        if ($kapitelId !== null && $kapitelId !== $unsere) {
            return $raus(self::UEBERSPRUNGEN, 'hochgeladen', $kapitelId);
        }
        if ($kapitelId !== null && ! hash_equals((string) $herkunft['media_fingerprint'], self::fingerabdruck($this->db, $kapitelId) ?? '')) {
            return $raus(self::UEBERSPRUNGEN, 'hochgeladen (im Admin ersetzt)', $kapitelId);
        }

        // 2. Keine Kapitel an der Folge
        if ($kapitelId === null) {
            if ($json === null) {
                return $raus(self::UEBERSPRUNGEN, $ergebnis['grund']);
            }
            if ($herkunft !== null && $herkunft['json_sha256'] !== null && hash_equals((string) $herkunft['json_sha256'], $jsonHash)) {
                return $raus(self::UEBERSPRUNGEN, 'im Admin gelöscht (Kapitel unverändert)');
            }
            if ($altOffen !== null) {
                return $raus(self::UEBERSPRUNGEN, "alte Datei #{$altOffen} noch ausstehend – nächster Lauf");
            }
            if ($trocken) {
                return $raus(self::NEU);
            }
            $neu = $this->schreibeDatei($f, $json);
            $stand = $this->mitNeuerDatei($neu, $jsonHash, function () use ($episodeId, $neu, $json, $beschreibungHash): string {
                self::pause('vor_umstellen');

                return $this->umstellen($episodeId, null, $neu, $json, $beschreibungHash);
            });
            if ($stand !== 'ok') {
                $this->loescheEigene($neu['id'], $neu['file_key'], $neu['fingerprint'], $jsonHash);

                return $raus(self::UEBERSPRUNGEN, 'Folge während des Laufs geändert');
            }
            $this->cacheLeeren($episodeId);

            return $raus(self::NEU, null, $neu['id']);
        }

        // 3. Unsere Kapitel
        if ($json !== null && hash_equals((string) $herkunft['json_sha256'], $jsonHash)) {
            return $raus(self::UNVERAENDERT, null, $kapitelId);
        }
        if ($altOffen !== null) {
            return $raus(self::UEBERSPRUNGEN, "alte Datei #{$altOffen} noch ausstehend – nächster Lauf", $kapitelId);
        }
        if ($trocken) {
            return $json === null ? $raus(self::ENTFERNEN, $ergebnis['grund'], $kapitelId) : $raus(self::AKTUALISIEREN, null, $kapitelId);
        }
        $alt = [
            'id'          => $kapitelId,
            'file_key'    => (string) $herkunft['file_key'],
            'fingerprint' => (string) $herkunft['media_fingerprint'],
            'json_sha256' => (string) $herkunft['json_sha256'],
        ];
        $neu = $json === null ? null : $this->schreibeDatei($f, $json);
        $stand = $this->mitNeuerDatei($neu, $jsonHash, function () use ($episodeId, $alt, $neu, $json, $beschreibungHash): string {
            self::pause('vor_umstellen');

            return $this->umstellen($episodeId, $alt, $neu, $json, $beschreibungHash);
        });
        if ($stand !== 'ok') {
            if ($neu !== null) {
                $this->loescheEigene($neu['id'], $neu['file_key'], $neu['fingerprint'], (string) $jsonHash);
            }

            return $stand === 'ersetzt'
                ? $raus(self::UEBERSPRUNGEN, 'hochgeladen (im Admin ersetzt)', $kapitelId)
                : $raus(self::UEBERSPRUNGEN, 'Folge während des Laufs geändert', $kapitelId);
        }
        self::pause('nach_commit');
        // Nachprüfung: kam ein Upload zwischen Sperre und Commit auf die alte Datei? Dann sofort zurück.
        // Nicht lesbar (S3-Fehler) heißt NICHT „ersetzt“: dann bleibt die alte Datei ausstehend, der
        // nächste Lauf prüft erneut (Runde 3, Befund A5).
        $zustand = $this->zustandAlt($alt);
        if ($zustand === self::ERSETZT) {
            $this->nachlauf($episodeId, $this->herkunft($episodeId), false);
            $this->cacheLeeren($episodeId);

            return $raus(self::ZURUECKGESTELLT, 'Upload über unsere alte Datei während des Laufs – wieder angehängt');
        }
        if ($zustand === self::UNBEKANNT || $zustand === self::FEHLT) {
            $this->melde("alte Datei #{$alt['id']} nach dem Umstellen nicht lesbar – bleibt liegen, der nächste Lauf prüft erneut", true);
        }
        self::pause('nach_pruefung');
        $this->melde("alte Datei #{$alt['id']} wird beim nächsten Lauf gelöscht", false);
        $this->cacheLeeren($episodeId);

        return $json === null ? $raus(self::ENTFERNEN, $ergebnis['grund']) : $raus(self::AKTUALISIEREN, null, $neu['id']);
    }

    /**
     * Ausstehende alte Datei: unverändert → löschen; ersetzt (Upload) → Upload wieder an die Folge;
     * nachweislich nicht vorhanden → vergessen; nicht lesbar → stehen lassen (nächster Lauf).
     * Im Trockenlauf wird nur geprüft und gemeldet, was der echte Lauf täte.
     *
     * @param array<string, mixed> $h Herkunftszeile
     *
     * @return 'zurueck'|'offen'|'erledigt'
     */
    private function nachlauf(int $episodeId, array $h, bool $trocken): string
    {
        $alt = [
            'id'          => (int) $h['alt_media_id'],
            'file_key'    => (string) $h['alt_file_key'],
            'fingerprint' => (string) $h['alt_fingerprint'],
            'json_sha256' => (string) $h['alt_json_sha256'],
        ];
        $vergessen = fn () => $this->db->table('kapitel_herkunft')->where('episode_id', $episodeId)
            ->update(['alt_media_id' => null, 'alt_file_key' => null, 'alt_json_sha256' => null, 'alt_fingerprint' => null]);

        if ($this->db->table('media')->where('id', $alt['id'])->countAllResults() === 0) {
            $trocken || $vergessen();

            return 'erledigt';
        }
        $zustand = $this->zustandAlt($alt);
        if ($zustand === self::UNBEKANNT) {
            $this->melde("alte Datei #{$alt['id']} nicht lesbar (Speicher) – nichts gelöscht, nichts zurückgestellt, nächster Lauf prüft erneut", true);

            return 'offen';
        }
        if ($zustand === self::FEHLT) {
            // Castopods Upload schreibt das Objekt immer – ein fehlendes Objekt kann kein Upload sein.
            // Abdruck ist unverändert (sonst wäre es ERSETZT), die cp_media-Zeile ist also unsere.
            $this->melde("alte Datei #{$alt['id']} ({$alt['file_key']}) fehlt im Speicher – vergessen" . ($trocken ? ' (würde)' : ''), false);
            if (! $trocken) {
                if (! $this->kapitelIdVon($alt['id'])) {
                    (new MediaModel('chapters'))->delete($alt['id']);
                }
                $vergessen();
            }

            return 'erledigt';
        }
        if ($zustand === self::UNVERAENDERT_ALT) {
            if ($trocken) {
                $this->melde("alte Datei #{$alt['id']} würde gelöscht", false);

                return 'erledigt';
            }
            if ($this->loescheEigene($alt['id'], $alt['file_key'], $alt['fingerprint'], $alt['json_sha256'])) {
                $this->melde("alte Datei #{$alt['id']} gelöscht", false);
                $vergessen();

                return 'erledigt';
            }

            return 'offen';
        }

        // Ersetzt: jemand hat über unsere alte Datei hochgeladen. Upload wieder anhängen – nur, wenn
        // die Folge noch auf unserer jetzigen Datei (oder auf keiner) steht.
        if ($trocken) {
            $this->melde("Upload über unsere alte Datei #{$alt['id']} erkannt – würde wieder an die Folge gehängt", true);

            return 'zurueck';
        }
        $jetzt = $h['media_id'] === null ? null : (int) $h['media_id'];
        $this->db->transBegin();
        try {
            $q = $this->db->table('episodes')->where('id', $episodeId);
            $jetzt === null ? $q->where('chapters_id', null) : $q->where('chapters_id', $jetzt);
            $q->update(['chapters_id' => $alt['id']]);
            if ($this->db->affectedRows() !== 1) {
                $this->db->transRollback();
                $this->melde("alte Datei #{$alt['id']} wurde im Admin ersetzt, die Folge zeigt inzwischen andere Kapitel – nichts geändert", true);
                $vergessen();

                return 'erledigt';
            }
            $this->db->table('kapitel_herkunft')->where('episode_id', $episodeId)->update([
                'media_id' => null, 'file_key' => null, 'json_sha256' => null, 'media_fingerprint' => null,
                'alt_media_id' => null, 'alt_file_key' => null, 'alt_json_sha256' => null, 'alt_fingerprint' => null,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->db->transCommit();
        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
        $this->melde("Upload über unsere alte Datei #{$alt['id']} erkannt – wieder an die Folge gehängt", true);
        if ($jetzt !== null) {
            $this->loescheEigene($jetzt, (string) $h['file_key'], (string) $h['media_fingerprint'], (string) $h['json_sha256']);
        }

        return 'zurueck';
    }

    /**
     * Zustand unserer alten Datei: unverändert / ersetzt (Abdruck anders ODER Inhalt gelesen und anders) /
     * unbekannt (Inhalt nicht lesbar) / fehlt (nicht lesbar UND nachweislich nicht vorhanden). Ein Lesefehler ist
     * kein Beweis für einen Upload (Befund A5); ein fehlendes Objekt kann keiner sein (Befund A6).
     *
     * @param array{id: int, file_key: string, fingerprint: string, json_sha256: string} $alt
     *
     * @return self::UNVERAENDERT_ALT|self::ERSETZT|self::UNBEKANNT|self::FEHLT
     */
    private function zustandAlt(array $alt): string
    {
        if (! hash_equals($alt['fingerprint'], self::fingerabdruck($this->db, $alt['id']) ?? '')) {
            return self::ERSETZT;
        }
        try {
            self::pause('s3_lesen_ausnahme');
            // Castopods getFileContents fängt jede SDK-Ausnahme selbst und liefert false (Timeout, 403, 404 …);
            // der Störschalter s3_lesen stellt genau diesen Weg nach.
            $inhalt = self::stoerung('s3_lesen') ? false : service('file_manager')->getFileContents($alt['file_key']);
        } catch (Throwable) {
            $inhalt = false;
        }
        if (! is_string($inhalt)) {
            // Nicht lesbar: nur ein eindeutiges „gibt es nicht“ zählt als FEHLT, alles andere bleibt unbekannt
            return $this->objektFehlt($alt['file_key']) === true ? self::FEHLT : self::UNBEKANNT;
        }

        return hash_equals($alt['json_sha256'], hash('sha256', $inhalt)) ? self::UNVERAENDERT_ALT : self::ERSETZT;
    }

    /**
     * Gibt es das Objekt nachweislich nicht? true nur bei eindeutigem „nicht vorhanden“ (S3 HEAD → 404,
     * lokal: Datei fehlt bei vorhandenem Ordner); false = vorhanden; null = unklar (Fehler, Timeout, 403 …).
     * Bekannte Grenze: ein falsch konfigurierter Bucket (NoSuchBucket) antwortet bei HEAD ebenfalls 404 – dann
     * würden nur EIGENE alte Dateien (Abdruck unverändert) vergessen, ihre Objekte blieben im echten Bucket liegen.
     */
    private function objektFehlt(string $key): ?bool
    {
        $fm = service('file_manager');
        try {
            if ($fm instanceof \Modules\Media\FileManagers\S3) {
                $s3 = config('Media')->s3;
                if (self::stoerung('kopf_403')) {
                    // Prüfstand: S3 antwortet 403 – geht durch denselben catch wie eine echte Antwort
                    throw new \Aws\S3\Exception\S3Exception('Forbidden (Prüfstand)', new \Aws\Command('HeadObject'), [
                        'response' => new \GuzzleHttp\Psr7\Response(403),
                    ]);
                }
                $fm->s3->headObject(['Bucket' => $s3['bucket'], 'Key' => self::kopfSchluessel($fm, $key)]);

                return false;
            }
            if ($fm instanceof \Modules\Media\FileManagers\FS) {
                helper('media');
                $pfad = media_path_absolute($key);
                clearstatcache(true, $pfad);
                if (is_file($pfad)) {
                    return false;
                }

                return is_dir(dirname($pfad)) ? true : null;
            }
        } catch (\Aws\S3\Exception\S3Exception $e) {
            return $e->getStatusCode() === 404 ? true : null;
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Objektschlüssel im Bucket – über Castopods eigenes S3::prefixKey (private, darum per Reflection), damit
     * HEAD exakt das Objekt fragt, das Castopod liest und schreibt (Kritik Runde 4: rtrim mit „/“ wich ab,
     * sobald keyPrefix auf „/“ endet).
     */
    public static function kopfSchluessel(\Modules\Media\FileManagers\S3 $fm, string $key): string
    {
        return (string) (new \ReflectionMethod($fm, 'prefixKey'))->invoke($fm, $key);
    }

    /** @return array<string, mixed>|null */
    private function herkunft(int $episodeId): ?array
    {
        return $this->db->table('kapitel_herkunft')->where('episode_id', $episodeId)->get()->getRowArray();
    }

    private function kapitelId(int $episodeId): ?int
    {
        $id = $this->db->table('episodes')->select('chapters_id')->where('id', $episodeId)->get()->getRow()?->chapters_id;

        return $id === null ? null : (int) $id;
    }

    /** Meldung für Kommandoausgabe; $fehler zusätzlich als „error“ ins Log (production loggt warning nicht). */
    private function melde(string $text, bool $fehler): void
    {
        $this->meldungen[] = ($fehler ? 'WARNUNG ' : '') . $text;
        if ($fehler) {
            log_message('error', 'kapitel:aus-shownotes: {t}', ['t' => $text]);
        }
    }

    /**
     * Nur für den Prüfstand (werkzeuge/pruefe-etappe4.sh), auf live nie gesetzt:
     * CASTPOD_KAPITEL_PRUEFPAUSE="<punkt>:<sekunden>" hält an dieser Stelle an (Rennen konstruieren),
     * CASTPOD_KAPITEL_PRUEFFEHLER="<punkt>[,<punkt>]" wirft hier eine Ausnahme (Abbruch mitten im Schreiben);
     * besondere Punkte: s3_lesen (getFileContents liefert false), s3_lesen_ausnahme (Lesen wirft),
     * kopf_403 (HEAD antwortet 403 – über den echten catch-Zweig).
     */
    private static function pause(string $punkt): void
    {
        $p = (string) getenv('CASTPOD_KAPITEL_PRUEFPAUSE');
        if ($p !== '' && str_starts_with($p, $punkt . ':')) {
            // Marke für den Prüfstand: „jetzt angehalten“ – der zweite Prozess wartet darauf statt auf eine feste Zeit
            @touch(WRITEPATH . 'temp/kapitel-pause-' . $punkt);
            usleep((int) ((float) substr($p, strlen($punkt) + 1) * 1_000_000));
            @unlink(WRITEPATH . 'temp/kapitel-pause-' . $punkt);
        }
        if (self::stoerung($punkt)) {
            throw new RuntimeException("Prüfstand: Abbruch bei {$punkt}");
        }
    }

    /** Nur Prüfstand: CASTPOD_KAPITEL_PRUEFFEHLER enthält (kommagetrennt) diesen Punkt. */
    private static function stoerung(string $punkt): bool
    {
        return in_array($punkt, explode(',', (string) getenv('CASTPOD_KAPITEL_PRUEFFEHLER')), true);
    }

    /**
     * Schritte nach dem Hochladen der neuen Datei: bricht etwas ab, bevor die Folge auf sie zeigt,
     * wird sie wieder gelöscht – sonst bliebe sie verwaist im Speicher.
     *
     * @param array{id: int, file_key: string, fingerprint: string}|null $neu
     */
    private function mitNeuerDatei(?array $neu, ?string $jsonHash, callable $schritte): mixed
    {
        try {
            return $schritte();
        } catch (Throwable $e) {
            if ($neu !== null && $this->kapitelIdVon($neu['id']) === false) {
                $this->loescheEigene($neu['id'], $neu['file_key'], $neu['fingerprint'], (string) $jsonHash);
            }

            throw $e;
        }
    }

    /** Hängt diese cp_media-Zeile an einer Folge? */
    private function kapitelIdVon(int $mediaId): bool
    {
        return $this->db->table('episodes')->where('chapters_id', $mediaId)->countAllResults() > 0;
    }

    /**
     * Neue Kapitel-Datei über Castopods Medienweg. Eigener Schlüssel je Inhalt
     * (…-chapters-auto-<hash>.json): Apps, die die alte Adresse zwischengespeichert haben,
     * holen nach einer Änderung sicher die neue.
     *
     * @param array<string, mixed> $f
     *
     * @return array{id: int, file_key: string, fingerprint: string}
     */
    private function schreibeDatei(array $f, string $json): array
    {
        $tmp = WRITEPATH . 'temp/kapitel-' . bin2hex(random_bytes(8)) . '.json';
        if (file_put_contents($tmp, $json) === false) {
            throw new RuntimeException("Kapitel: {$tmp} nicht schreibbar");
        }
        try {
            // saveMedia schreibt erst die Datei, dann die Zeile: ein schon belegter Schlüssel (cp_media.file_key
            // ist UNIQUE) würde das fremde Objekt überschreiben und dann am Insert scheitern. Darum auf einen
            // freien Schlüssel ausweichen (-2, -3, …), nie überschreiben.
            $basis = 'podcasts/' . $f['handle'] . '/' . $f['slug'] . '-chapters-auto-' . substr(hash('sha256', $json), 0, 12);
            for ($n = 1, $key = $basis . '.json'; $this->db->table('media')->where('file_key', $key)->countAllResults() > 0; $key = $basis . '-' . ++$n . '.json') {
                if ($n >= 20) {
                    throw new RuntimeException("Kapitel: Schlüssel {$basis}.json und 19 Ausweichnamen belegt – nichts geschrieben");
                }
            }
            $kapitel = new Chapters([
                'file_key'      => $key,
                'language_code' => $f['language_code'],
                'uploaded_by'   => (int) $f['updated_by'],
                'updated_by'    => (int) $f['updated_by'],
            ]);
            $kapitel->setFile(new File($tmp, true));
            $id = (new MediaModel('chapters'))->saveMedia($kapitel);
            if (! $id) {
                throw new RuntimeException("Kapitel: cp_media-Zeile für Folge {$f['id']} nicht gespeichert");
            }
        } finally {
            @unlink($tmp);
        }

        return ['id' => (int) $id, 'file_key' => $key, 'fingerprint' => (string) self::fingerabdruck($this->db, (int) $id)];
    }

    /**
     * Folge von $alt (oder keinen Kapiteln) auf $neu (oder keine) umstellen – in einer Transaktion:
     * alte cp_media-Zeile sperren (FOR UPDATE) und ihren Abdruck prüfen, dann
     * UPDATE … WHERE chapters_id = <vorher> (vergleichen und setzen in einem Schritt), Herkunft mit.
     *
     * @param array{id: int, file_key: string, fingerprint: string, json_sha256: string}|null $alt
     * @param array{id: int, file_key: string, fingerprint: string}|null $neu
     *
     * @return 'ok'|'ersetzt'|'geaendert'
     */
    private function umstellen(int $episodeId, ?array $alt, ?array $neu, ?string $json, string $beschreibungHash): string
    {
        $this->db->transBegin();

        try {
            if ($alt !== null) {
                // Sperrendes Lesen: sieht den letzten Stand und hält Castopods updateMedia bis zum Commit an
                $zeile = $this->db->query('SELECT ' . self::ABDRUCK_SPALTEN . ' FROM ' . $this->db->prefixTable('media')
                    . ' WHERE id = ? FOR UPDATE', [$alt['id']])->getRowArray();
                if ($zeile === null || ! hash_equals($alt['fingerprint'], self::abdruck($zeile))) {
                    $this->db->transRollback();

                    return 'ersetzt';
                }
            }
            $q = $this->db->table('episodes')->where('id', $episodeId);
            $alt === null ? $q->where('chapters_id', null) : $q->where('chapters_id', $alt['id']);
            $q->update(['chapters_id' => $neu['id'] ?? null]);
            if ($this->db->affectedRows() !== 1) {
                $this->db->transRollback();

                return 'geaendert';
            }
            $this->db->table('kapitel_herkunft')->replace([
                'episode_id'          => $episodeId,
                'media_id'            => $neu['id'] ?? null,
                'file_key'            => $neu['file_key'] ?? null,
                'json_sha256'         => $json === null ? null : hash('sha256', $json),
                'media_fingerprint'   => $neu['fingerprint'] ?? null,
                'beschreibung_sha256' => $beschreibungHash,
                'alt_media_id'        => $alt['id'] ?? null,
                'alt_file_key'        => $alt['file_key'] ?? null,
                'alt_json_sha256'     => $alt['json_sha256'] ?? null,
                'alt_fingerprint'     => $alt['fingerprint'] ?? null,
                'updated_at'          => gmdate('Y-m-d H:i:s'),
            ]);
            $this->db->transCommit();
        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return 'ok';
    }

    /**
     * Löscht eine Kapitel-Datei – aber nur, wenn sie nachweislich unsere ist:
     * cp_media-Zeile unverändert seit unserem Schreiben, gleicher Schlüssel, Inhalt = unser JSON,
     * und keine Folge zeigt (mehr) auf sie. Sonst bleibt sie liegen (Meldung, Log-Stufe error).
     */
    private function loescheEigene(int $mediaId, string $key, string $fingerabdruck, string $jsonHash): bool
    {
        $media = (new MediaModel('chapters'))->find($mediaId);
        try {
            $inhalt = $media instanceof Chapters ? service('file_manager')->getFileContents($media->file_key) : false;
        } catch (Throwable) {
            $inhalt = false;
        }
        $gruende = array_filter([
            ! $media instanceof Chapters ? 'cp_media-Zeile fehlt' : null,
            $media instanceof Chapters && $media->file_key !== $key ? 'anderer Schlüssel' : null,
            ! hash_equals($fingerabdruck, self::fingerabdruck($this->db, $mediaId) ?? '') ? 'im Admin ersetzt' : null,
            ! is_string($inhalt) || ! hash_equals($jsonHash, hash('sha256', $inhalt)) ? 'Inhalt nicht unser JSON' : null,
            $this->db->table('episodes')->where('chapters_id', $mediaId)->countAllResults() > 0 ? 'noch an einer Folge' : null,
        ]);
        if ($gruende !== []) {
            $this->melde("cp_media #{$mediaId} ({$key}) NICHT gelöscht: " . implode(', ', $gruende), true);

            return false;
        }

        return (bool) (new MediaModel('chapters'))->deleteMedia($media);
    }

    /** Wie Castopod nach dem Bearbeiten einer Folge: Podcast-, Folgen- und Seitencaches. */
    private function cacheLeeren(int $episodeId): void
    {
        (new EpisodeModel())->clearCache(['id' => $episodeId]);
    }

    /**
     * Stand einer cp_media-Zeile; ändert sich, sobald Castopod die Datei ersetzt (updateMedia).
     * ACHTUNG (Befund A3): Wer diese Formel ändert, muss media_fingerprint/alt_fingerprint aller
     * Herkunftszeilen per Migration neu rechnen – sonst gelten alle erzeugten Kapitel still als
     * „im Admin ersetzt“ und werden nie wieder gepflegt. Die SQL-Fassung in werkzeuge/pruefe-etappe2.sh
     * rechnet dieselbe Formel nach.
     */
    private static function fingerabdruck(BaseConnection $db, int $mediaId): ?string
    {
        $m = $db->table('media')->select(self::ABDRUCK_SPALTEN)->where('id', $mediaId)->get()->getRowArray();

        return $m === null ? null : self::abdruck($m);
    }

    /** @param array<string, mixed> $zeile */
    private static function abdruck(array $zeile): string
    {
        return hash('sha256', implode("\x1f", array_map('strval', $zeile)));
    }
}
