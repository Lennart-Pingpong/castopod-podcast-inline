<?php

declare(strict_types=1);

/**
 * castpod-patches: baut je Folge mit Haken die Kopie „Original + Abspann“ als eigenes Medium.
 *
 * 03.12.2026, Abspann-Patch T2; T3 (04./05.12.2026) schaltet audio_id um. Auftrag: „wenn der haken gesetzt ist dann
 * erstellst du eine kopie mit dem abspann dran. lass das original liegen.“
 *
 * Grundsätze (Entscheidung der Redaktion vom 05.12.2026: einfach, Fingerabdruck statt verschachtelter Prüfungen):
 * - Dieser Code LÖSCHT NIE eine Audiodatei (kein S3-Objekt, keine cp_media-Zeile). Was nicht mehr gebraucht wird,
 *   bleibt liegen; aufräumen nur von Hand mit `spark abspann:aufraeumen` (listet, löscht erst mit --loeschen).
 * - Erkennen allein über den Fingerabdruck (SHA-256) jeder Datei, die je zur Folge gehörte (cp_abspann_datei).
 *   Castopods „Audio ersetzen“ schreibt in die Datei hinter audio_id (nach dem Umschalten also in die Kopie). Hat eine
 *   bekannte Datei einen anderen Fingerabdruck als vermerkt, ist dort eine neu hochgeladene Datei: sie wird das
 *   Original, die Kopie wird neu gebaut. Die bisherige Original-Datei bleibt liegen.
 * - Der Fingerabdruck des Originals (ohne Abspann) steht fest in cp_episode_abspann.original_sha256; gebaut wird immer
 *   aus einer Datei mit genau diesem Fingerabdruck, nie aus der gerade ausgelieferten. Eine Datei mit dem Fingerabdruck
 *   einer unserer Kopien (cp_abspann_gebaut) wird nie Original, und vor jedem Bau prüft Klang::abspannAmEnde(), ob der
 *   Abspann schon in der Datei steckt – zwei Abspänne hintereinander sind der schlimmste Fall.
 *
 * Nebenläufigkeit: je Folge eine MariaDB-Sperre GET_LOCK('castpod_abspann_folge_<id>'), sie stirbt mit der Verbindung.
 * Trifft ein Anstoß auf einen laufenden Bau, tut er nichts („belegt“); was sich während des Baus geändert hat, sieht der
 * nächste Lauf (Cron) am Fingerabdruck. Ein Wettlauf mit Castopods Schreiben kostet darum höchstens Zeit, nie eine Datei.
 */

namespace Modules\Abspann\Bau;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Files\File;
use Modules\Abspann\Schalter;
use Modules\Kapitel\Abgleich;
use Modules\Media\Entities\Audio;
use Modules\Media\FileManagers\FS;
use Modules\Media\FileManagers\S3;
use Modules\Media\Models\MediaModel;
use RuntimeException;
use Throwable;

final class KopieBauer
{
    public const GEBAUT = 'gebaut';

    public const AKTUELL = 'aktuell';

    public const FEHLER = 'fehler';

    public const BELEGT = 'belegt';

    public const UEBERSPRUNGEN = 'übersprungen';

    /** Original hat sich während des Laufs geändert: der nächste Lauf baut */
    public const SPAETER = 'nächster Lauf';

    /** Klartext für die Redaktion (Entscheidung 8: erst nur MP3, bei M4A klare Meldung) */
    public const NUR_MP3 = 'Abspann geht nur bei MP3-Folgen. Diese Folge ist %s.';

    public const KEIN_ABSPANN = 'Für diesen Podcast ist kein Abspann hinterlegt.';

    public const SCHON_DRIN = 'Diese Datei hat den Abspann schon drin. Es wird keine Kopie gebaut.';

    public const ORIGINAL_FEHLT = 'Die Original-Datei ohne Abspann ist nicht mehr da (überschrieben). Bitte das Original neu hochladen.';

    private BaseConnection $db;

    private Schalter $schalter;

    /** @var list<string> Meldungen des letzten bearbeiten()-Aufrufs */
    public array $meldungen = [];

    public function __construct(private readonly Klang $klang = new Klang())
    {
        $this->db = db_connect();
        $this->schalter = new Schalter($this->db);
    }

    public static function praefix(string $handle): string
    {
        return 'podcasts/' . $handle . '/abspann-kopien/';
    }

    public static function sperrName(int $episodeId): string
    {
        return 'castpod_abspann_folge_' . $episodeId;
    }

    /**
     * Jede Folge mit Abspann-Zeile – auch ohne Haken: eine neue Datei kann in jeder bekannten Datei landen
     * (z. B. Haken aus und Ersetzen verschränkt, Kritik T3 F4). Die Prüfung kostet je Datei eine S3-Abfrage (HEAD).
     *
     * @return list<int>
     */
    public function kandidaten(?int $podcastId, ?int $folgeId): array
    {
        $q = $this->db->table('episode_abspann ea')->select('ea.episode_id')
            ->join('episodes e', 'e.id = ea.episode_id')->orderBy('ea.episode_id');
        if ($podcastId !== null) {
            $q->where('e.podcast_id', $podcastId);
        }

        if ($folgeId !== null) {
            $q->where('ea.episode_id', $folgeId);
        }

        return array_map(static fn ($r): int => (int) $r->episode_id, $q->get()->getResult());
    }

    /**
     * Eine Folge: Fingerabdrücke prüfen, bei Bedarf bauen, audio_id entscheiden.
     *
     * @param bool $neu auch eine aktuelle Kopie neu bauen
     *
     * @return array{aktion: string, grund: ?string}
     */
    public function bearbeiten(int $episodeId, bool $neu = false): array
    {
        $this->meldungen = [];
        if ((int) $this->db->query('SELECT GET_LOCK(?, 0) AS l', [self::sperrName($episodeId)])->getRow()->l !== 1) {
            return ['aktion' => self::BELEGT, 'grund' => 'ein anderer Lauf baut gerade diese Folge'];
        }

        try {
            $r = $this->bearbeitenGesperrt($episodeId, $neu);
            try {
                $this->schalter->schalten($episodeId);
            } catch (Throwable $e) {
                $this->meldungen[] = 'WARNUNG Umschalten: ' . $e->getMessage();
            }

            return $r;
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [self::sperrName($episodeId)]);
        }
    }

    /** @return array{aktion: string, grund: ?string} */
    private function bearbeitenGesperrt(int $episodeId, bool $neu): array
    {
        $arbeit = null;
        try {
            if ($this->zustand($episodeId) === null) {
                return ['aktion' => self::UEBERSPRUNGEN, 'grund' => 'keine Folge (mehr)'];
            }

            $this->dateienPruefen($episodeId);
            $z = $this->zustand($episodeId);
            if ((int) $z->gewuenscht !== 1) {
                return ['aktion' => self::UEBERSPRUNGEN, 'grund' => 'kein Haken (mehr)'];
            }

            $original = $z->original_media_id === null ? null : $this->medium((int) $z->original_media_id);
            if ($original === null) {
                return $this->fehler($z, 'Das Original der Folge fehlt.');
            }

            if ($z->orig_sha_ist !== $z->original_sha256) {
                return $this->fehler($z, self::ORIGINAL_FEHLT);
            }

            // Art aus dem Inhalt (MIME), nicht aus dem Schlüssel: Castopod behält beim Ersetzen den Namen (Kritik T3 F6)
            if ($original->file_mimetype !== 'audio/mpeg') {
                return $this->fehler($z, sprintf(self::NUR_MP3, Schalter::format($original->file_mimetype)));
            }

            if ($z->abspann_media_id === null || $z->fassung === null) {
                return $this->fehler($z, self::KEIN_ABSPANN);
            }

            if (! $neu && $z->kopie_media_id !== null && $z->abspann_sha256 === $z->fassung && $z->kopie_passt) {
                if ($z->status !== 'fertig') {
                    $this->status($episodeId, 'fertig', null);
                }

                return ['aktion' => self::AKTUELL, 'grund' => null];
            }

            $this->status($episodeId, 'baut', null);
            $arbeit = $this->arbeitsverzeichnis();
            $origPfad = $arbeit . '/original.mp3';
            $this->holen((string) $original->file_key, $origPfad);
            $origSha = hash_file('sha256', $origPfad);
            // eben erst ersetzt (nach dem Prüfen oben): nur aus dem Original mit dem vermerkten Fingerabdruck bauen
            if ($origSha !== $z->original_sha256) {
                $this->status($episodeId, 'wartet', null);

                return ['aktion' => self::SPAETER, 'grund' => 'Original während des Laufs ersetzt'];
            }

            return $this->bauen($z, $original, $origPfad, $origSha, $arbeit);
        } catch (Throwable $e) {
            log_message('error', 'abspann:bauen Folge #{id}: {msg}', ['id' => $episodeId, 'msg' => $e->getMessage()]);
            $this->status($episodeId, 'fehler', $e->getMessage());

            return ['aktion' => self::FEHLER, 'grund' => $e->getMessage()];
        } finally {
            if ($arbeit !== null) {
                $this->aufraeumen($arbeit);
            }
        }
    }

    /**
     * Fingerabdrücke aller Dateien der Folge mit dem Vermerk vergleichen (Original, Kopie, audio_id, frühere Dateien).
     * Neu hochgeladene Datei = vermerkte Datei mit anderem Fingerabdruck, der keiner unserer Kopien gehört. Sie wird das
     * Original. Sind es mehrere (z. B. erst verschränkt in die Kopie, dann noch einmal über das Formular, Kritik T3 N1),
     * gewinnt die Datei hinter audio_id – dorthin schreibt Castopod das jeweils nächste Hochladen. Nichts wird gelöscht.
     * Trägt das Original nicht mehr seinen Fingerabdruck (z. B. mit einer Kopie überschrieben), wird eine andere bekannte
     * Datei mit diesem Fingerabdruck das Original; gibt es keine, meldet der Bau ORIGINAL_FEHLT.
     */
    private function dateienPruefen(int $episodeId): void
    {
        $z = $this->zustand($episodeId);
        $ids = array_map(static fn ($r): int => (int) $r->media_id,
            $this->db->table('abspann_datei')->select('media_id')->where('episode_id', $episodeId)->get()->getResult());
        foreach ([$z->audio_id, $z->original_media_id, $z->kopie_media_id] as $id) {
            if ($id !== null && ! in_array((int) $id, $ids, true)) {
                $ids[] = (int) $id;
            }
        }

        $neue = [];
        foreach ($ids as $id) {
            $m = $this->medium($id);
            if ($m === null) {
                continue;   // von Castopod gelöscht (z. B. Folge gelöscht)
            }

            $v = $this->db->table('abspann_datei')->where('media_id', $id)->get()->getRow();
            $kennung = $this->kennung((string) $m->file_key);
            if ($v !== null && $kennung !== '' && $v->kennung === $kennung) {   // '' = Speicher ohne Kennung: immer nachrechnen
                continue;
            }

            $arbeit = $this->arbeitsverzeichnis();
            try {
                $this->holen((string) $m->file_key, $arbeit . '/pruefen');
                $sha = hash_file('sha256', $arbeit . '/pruefen');
            } finally {
                $this->aufraeumen($arbeit);
            }

            if ($v !== null && $v->sha256 === $sha) {
                $this->db->table('abspann_datei')->where('media_id', $id)->update(['kennung' => $kennung]);

                continue;
            }

            $kopie = $this->db->table('abspann_gebaut')->where('sha256', $sha)->countAllResults() > 0;
            $this->db->table('abspann_datei')->replace(['media_id' => $id, 'episode_id' => $episodeId, 'sha256' => $sha, 'kennung' => $kennung]);
            if ($kopie) {
                $this->meldungen[] = "cp_media #{$id} trägt eine unserer Kopien (Fingerabdruck) – wird nie Original";
            } elseif ($v !== null || ($z->original_sha256 === null && (int) $z->audio_id === $id)) {
                // geänderte bekannte Datei, oder die erste Datei einer Folge ohne Original
                $neue[] = $id;
            }
        }

        if ($neue === []) {
            $this->originalSuchen($episodeId);

            return;
        }

        $neu = in_array((int) $z->audio_id, $neue, true) ? (int) $z->audio_id : max($neue);
        if (count($neue) > 1) {
            $this->meldungen[] = 'mehrere neue Audiodateien (cp_media #' . implode(', #', $neue) . "): #{$neu} wird das Original, die anderen bleiben liegen";
        }

        $sha = $this->db->table('abspann_datei')->select('sha256')->where('media_id', $neu)->get()->getRow()->sha256;
        $daten = ['original_media_id' => $neu, 'original_sha256' => $sha, 'status' => 'wartet', 'fehler' => null];
        if ($neu === (int) $z->kopie_media_id) {
            $daten += ['kopie_media_id' => null, 'kopie_sha256' => null, 'abspann_sha256' => null];
        }

        $this->db->table('episode_abspann')->where('episode_id', $episodeId)->update($daten);
        $this->meldungen[] = (int) $z->original_media_id === $neu
            ? "Original cp_media #{$neu} hat einen neuen Fingerabdruck " . substr($sha, 0, 12) . '… (neu hochgeladen)'
            : "neue Audiodatei in cp_media #{$neu} ist jetzt das Original (Fingerabdruck " . substr($sha, 0, 12) . '…)'
                . ($z->original_media_id === null ? '' : "; die bisherige Original-Datei #{$z->original_media_id} bleibt liegen");
    }

    /** Trägt das eingetragene Original nicht mehr den Fingerabdruck des Originals, eine andere bekannte Datei damit nehmen */
    private function originalSuchen(int $episodeId): void
    {
        $z = $this->zustand($episodeId);
        if ($z->original_sha256 === null || $z->orig_sha_ist === $z->original_sha256) {
            return;
        }

        $t = $this->db->table('abspann_datei d')->select('d.media_id')->join('media m', 'm.id = d.media_id')
            ->where('d.episode_id', $episodeId)->where('d.sha256', $z->original_sha256)->get()->getRow();
        if ($t !== null) {
            $this->db->table('episode_abspann')->where('episode_id', $episodeId)->update(['original_media_id' => $t->media_id]);
            $this->meldungen[] = "Original (Fingerabdruck " . substr($z->original_sha256, 0, 12) . "…) liegt in cp_media #{$t->media_id}";
        }
    }

    /** @return array{aktion: string, grund: ?string} */
    private function bauen(object $z, object $original, string $origPfad, string $origSha, string $arbeit): array
    {
        $abspannMedium = $this->medium((int) $z->abspann_media_id);
        if ($abspannMedium === null) {
            throw new RuntimeException('Abspann-Medium fehlt in der Datenbank.');
        }

        $abspannPfad = $arbeit . '/abspann.' . (pathinfo((string) $abspannMedium->file_key, PATHINFO_EXTENSION) ?: 'bin');
        $this->holen((string) $abspannMedium->file_key, $abspannPfad);
        if (hash_file('sha256', $abspannPfad) !== $z->fassung) {
            throw new RuntimeException('Abspann im Speicher passt nicht zur Fassungs-Kennung.');
        }

        $r = $this->klang->abspannAmEnde($origPfad, $abspannPfad, $arbeit);
        $this->meldungen[] = sprintf('Abspann am Ende des Originals: Korrelation %.3f (schon drin ab %.1f)', $r, Klang::SCHON_DRIN_AB);
        if ($r >= Klang::SCHON_DRIN_AB) {
            // jede Kopie aus dieser Datei hätte den Abspann zweimal: eine eingetragene Kopie wird abgehängt (sie bleibt liegen)
            if ($z->kopie_media_id !== null) {
                $this->db->table('episode_abspann')->where('episode_id', $z->episode_id)
                    ->update(['kopie_media_id' => null, 'kopie_sha256' => null, 'abspann_sha256' => null]);
                $this->meldungen[] = "Kopie cp_media #{$z->kopie_media_id} hätte den Abspann zweimal – abgehängt, bleibt liegen";
            }

            // $z ist vor „baut“ gelesen: Status direkt setzen (fehler() schriebe bei gleicher Meldung nicht – 05.12.2026, „baut“ blieb stehen)
            $this->status((int) $z->episode_id, 'fehler', self::SCHON_DRIN);

            return ['aktion' => self::FEHLER, 'grund' => self::SCHON_DRIN];
        }

        try {
            $folge = new Mp3Datei($origPfad);
        } catch (Throwable $e) {
            throw new RuntimeException('Die Folge lässt sich nicht als MP3 lesen: ' . $e->getMessage(), 0, $e);
        }

        $laut = $this->klang->lautheit($origPfad);
        $kodiert = $arbeit . '/abspann-kodiert.mp3';
        $k = $this->klang->abspannKodieren($abspannPfad, $kodiert, $folge, $laut['i']);
        $abspann = new Mp3Datei($kodiert);

        $kopiePfad = $arbeit . '/kopie.mp3';
        $naht = Mp3Naht::fuegen($folge, $abspann, $kopiePfad);

        // Gegenprobe vor dem Hochladen: die Kopie zerlegt sich wie erwartet
        $probe = new Mp3Datei($kopiePfad);
        if (count($probe->frames) !== $naht['frames'] || $probe->id3v2Ende !== $folge->id3v2Ende) {
            throw new RuntimeException('Gegenprobe der Kopie gescheitert (Frames ' . count($probe->frames) . " statt {$naht['frames']}).");
        }

        $kopieSha = hash_file('sha256', $kopiePfad);
        if (in_array('TLEN', $folge->id3v2Rahmen, true)) {
            $this->meldungen[] = 'WARNUNG ID3v2 enthält TLEN (Länge); der Wert gilt für das Original, nicht für die Kopie.';
        }

        $this->meldungen[] = sprintf(
            'Folge %.1f LUFS; Abspann %.1f → %.1f LUFS, %.1f dBTP (Verstärkung %+.2f dB, Begrenzer %.1f dB, Versuch %d); Frames %d + %d, %s, Lücken %s/%s',
            $laut['i'], $k['quelle_i'], $k['i'], $k['tp'], $k['verstaerkung'], $k['begrenzer'], $k['versuche'],
            $naht['frames_original'], $naht['frames_abspann'], $naht['art'], $naht['delay'] ?? '–', $naht['padding'] ?? '–'
        );

        // Die Sperre muss noch uns gehören (Verbindung zwischendurch verloren → ein anderer Lauf könnte bauen)
        if ((int) $this->db->query('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS m', [self::sperrName((int) $z->episode_id)])->getRow()->m !== 1) {
            throw new RuntimeException('Sperre verloren, Kopie wird nicht abgelegt.');
        }

        $neu = new Audio([
            'file_key'    => self::praefix($z->handle) . $z->episode_id . '-' . bin2hex(random_bytes(8)) . '.mp3',
            'uploaded_by' => (int) $original->uploaded_by,
            'updated_by'  => (int) $original->uploaded_by,
        ]);
        $neu->setFile(new File($kopiePfad));
        $neuId = (new MediaModel('audio'))->saveMedia($neu);
        if ($neuId === false) {
            throw new RuntimeException('Kopie konnte nicht als Medium gespeichert werden.');
        }

        $this->db->table('abspann_datei')->replace(['media_id' => $neuId, 'episode_id' => $z->episode_id, 'sha256' => $kopieSha,
            'kennung' => $this->kennung((string) $neu->file_key)]);
        $this->db->table('abspann_gebaut')->replace(['sha256' => $kopieSha, 'episode_id' => $z->episode_id, 'quelle_sha256' => $origSha]);
        try {
            $ok = $this->db->table('episode_abspann')->where('episode_id', $z->episode_id)->where('status', 'baut')->update([
                'original_media_id' => $original->id,
                'kopie_media_id'    => $neuId,
                'original_sha256'   => $origSha,
                'abspann_sha256'    => $z->fassung,
                'kopie_sha256'      => $kopieSha,
                'status'            => 'fertig',
                'fehler'            => null,
                'status_am'         => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            $ok = false;
            $dbFehler = $e->getMessage();
        }

        if ($ok === false || $this->db->affectedRows() !== 1) {
            throw new RuntimeException($ok === false
                ? 'Datenbankfehler beim Eintragen der Kopie (' . ($dbFehler ?? $this->db->error()['message'] ?? 'unbekannt') . "), neue Kopie #{$neuId} bleibt liegen."
                : "Zeile war nicht mehr im Zustand „baut“, neue Kopie #{$neuId} bleibt liegen.");
        }

        $this->meldungen[] = "neue Kopie cp_media #{$neuId}" . ($z->kopie_media_id === null ? '' : ", die bisherige Kopie #{$z->kopie_media_id} bleibt liegen");

        return ['aktion' => self::GEBAUT, 'grund' => null];
    }

    /** Zeile + Folge + Podcast + Abspann + vermerkter Fingerabdruck des Originals, frisch gelesen */
    private function zustand(int $episodeId): ?object
    {
        return $this->db->table('episode_abspann ea')
            ->select('ea.*, e.audio_id, p.handle, pa.media_id AS abspann_media_id, pa.abspann_sha256 AS fassung, od.sha256 AS orig_sha_ist, '
                . '(kd.sha256 = ea.kopie_sha256 AND g.quelle_sha256 = ea.original_sha256) AS kopie_passt')
            ->join('episodes e', 'e.id = ea.episode_id')
            ->join('podcasts p', 'p.id = e.podcast_id')
            ->join('podcast_abspann pa', 'pa.podcast_id = p.id', 'left')
            ->join('abspann_datei od', 'od.media_id = ea.original_media_id', 'left')
            ->join('abspann_datei kd', 'kd.media_id = ea.kopie_media_id', 'left')
            ->join('abspann_gebaut g', 'g.sha256 = ea.kopie_sha256', 'left')
            ->where('ea.episode_id', $episodeId)
            ->get()->getRow();
    }

    private function medium(int $id): ?object
    {
        return $this->db->table('media')->where('id', $id)->get()->getRow();
    }

    /** Objekt aus dem Speicher in eine lokale Datei (nur lesen) */
    private function holen(string $key, string $ziel): void
    {
        $fm = service('file_manager');
        if ($fm instanceof S3) {
            $fm->s3->getObject(['Bucket' => config('Media')->s3['bucket'], 'Key' => Abgleich::kopfSchluessel($fm, $key), 'SaveAs' => $ziel]);
        } elseif ($fm instanceof FS) {
            helper('media');
            if (! copy(media_path_absolute($key), $ziel)) {
                throw new RuntimeException("Datei {$key} nicht lesbar.");
            }
        } else {
            $inhalt = $fm->getFileContents($key);
            if ($inhalt === false || file_put_contents($ziel, $inhalt) === false) {
                throw new RuntimeException("Objekt {$key} nicht lesbar.");
            }
        }

        clearstatcache(true, $ziel);
        if (! is_file($ziel)) {
            throw new RuntimeException("Objekt {$key} nicht geholt.");
        }
    }

    /** aktuelle Kennung eines Objekts ohne Download (S3: HeadObject-ETag) */
    private function kennung(string $key): string
    {
        $fm = service('file_manager');
        if ($fm instanceof S3) {
            return (string) $fm->s3->headObject(['Bucket' => config('Media')->s3['bucket'], 'Key' => Abgleich::kopfSchluessel($fm, $key)])->get('ETag');
        }

        if ($fm instanceof FS) {
            helper('media');
            clearstatcache(true, media_path_absolute($key));

            return filesize(media_path_absolute($key)) . '-' . filemtime(media_path_absolute($key));
        }

        return '';
    }

    /**
     * Arbeitsverzeichnisse abgestürzter Läufe (SIGKILL, Container-Neustart mitten im Bau) entfernen:
     * finally läuft dann nicht, und 30–60 MB je Folge blieben in /tmp liegen. Nur Ordner, deren
     * Prozess nicht mehr lebt.
     *
     * @return list<string>
     */
    public function alteArbeitsverzeichnisseWeg(): array
    {
        $weg = [];
        foreach (glob(sys_get_temp_dir() . '/castpod-abspann-*', GLOB_ONLYDIR) ?: [] as $pfad) {
            if (preg_match('#/castpod-abspann-(\d+)-[0-9a-f]+$#', $pfad, $t) && ! file_exists('/proc/' . $t[1])) {
                $this->aufraeumen($pfad);
                $weg[] = $pfad;
            }
        }

        return $weg;
    }

    private function arbeitsverzeichnis(): string
    {
        $pfad = sys_get_temp_dir() . '/castpod-abspann-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (! mkdir($pfad, 0700)) {
            throw new RuntimeException("Arbeitsverzeichnis {$pfad} nicht anlegbar.");
        }

        return $pfad;
    }

    private function aufraeumen(string $pfad): void
    {
        foreach (glob($pfad . '/*') ?: [] as $f) {
            @unlink($f);
        }

        @rmdir($pfad);
    }

    /** @return array{aktion: string, grund: string} */
    private function fehler(object $z, string $text): array
    {
        // nur schreiben, wenn sich etwas ändert (sonst würde jeder Cron-Lauf status_am verschieben)
        if ($z->status !== 'fehler' || $z->fehler !== $text) {
            $this->status((int) $z->episode_id, 'fehler', $text);
        }

        return ['aktion' => self::FEHLER, 'grund' => $text];
    }

    private function status(int $episodeId, string $status, ?string $fehler): void
    {
        $this->db->table('episode_abspann')->where('episode_id', $episodeId)->update([
            'status'    => $status,
            'fehler'    => $fehler,
            'status_am' => date('Y-m-d H:i:s'),
        ]);
    }
}
