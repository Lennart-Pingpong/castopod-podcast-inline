<?php

declare(strict_types=1);

/**
 * castpod-patches: Abspann T3 (Haken je Folge, Umschalten über audio_id). Stand 05.12.2026 (Runde 5, einfache Linie).
 *
 * cp_podcast_abspann.vorbelegen_seit     ab wann neue Folgen den Haken von selbst bekommen (Vorbelegung)
 * cp_episode_abspann.gewuenscht_seit     wann der Haken gesetzt wurde (Zurückhalten nur bei Erstveröffentlichung)
 * cp_episode_abspann.erstmals_fertig_am  wann die Folge zum ersten Mal veröffentlicht MIT Abspann auslieferte
 * cp_abspann_datei                       Fingerabdruck (SHA-256) jeder Audiodatei, die je zu einer Folge mit Abspann-Zeile
 *                                        gehörte: Original, Kopie, frühere Originale und Kopien. Ändert sich ein
 *                                        Fingerabdruck, liegt dort eine neu hochgeladene Datei. „kennung“ ist die
 *                                        S3-Kennung (ETag) beim letzten Nachrechnen – nur ein Merkzettel, damit nicht jeder
 *                                        Lauf jede Datei herunterlädt. Einträge werden nie automatisch gelöscht (nur
 *                                        abspann:aufraeumen).
 * cp_abspann_gebaut                      Fingerabdruck jeder Kopie, die wir je gebaut haben, mit dem Fingerabdruck des
 *                                        Originals, aus dem sie gebaut ist. Eine Datei mit einem dieser Fingerabdrücke
 *                                        wird nie Original (sonst bekäme sie einen zweiten Abspann).
 * cp_episode_abspann.original_sha256     ab T3: Fingerabdruck DES Originals (ohne Abspann), aus dem jede Kopie gebaut wird
 * cp_episode_abspann.original_groesse,
 *                    kopie_groesse       entfallen (wurden nur geschrieben, nie gelesen)
 */

namespace Modules\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddAbspannT3 extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('podcast_abspann', [
            'vorbelegen_seit' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addColumn('episode_abspann', [
            'gewuenscht_seit'    => ['type' => 'DATETIME', 'null' => true, 'after' => 'gewuenscht'],
            'erstmals_fertig_am' => ['type' => 'DATETIME', 'null' => true, 'after' => 'status_am'],
        ]);
        $this->forge->dropColumn('episode_abspann', ['original_groesse', 'kopie_groesse']);
        $this->forge->addField([
            'media_id'   => ['type' => 'INT', 'unsigned' => true],
            'episode_id' => ['type' => 'INT', 'unsigned' => true],
            'sha256'     => ['type' => 'CHAR', 'constraint' => 64],
            'kennung'    => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
        ]);
        $this->forge->addPrimaryKey('media_id');
        $this->forge->addKey('episode_id');
        $this->forge->createTable('abspann_datei');

        $this->forge->addField([
            'sha256'         => ['type' => 'CHAR', 'constraint' => 64],
            'episode_id'     => ['type' => 'INT', 'unsigned' => true],
            'quelle_sha256'  => ['type' => 'CHAR', 'constraint' => 64],
        ]);
        $this->forge->addPrimaryKey('sha256');
        $this->forge->createTable('abspann_gebaut');

        // Bestand: Original und Kopie jeder Zeile mit ihrem Fingerabdruck aus T2 (Kennung leer → der erste Lauf rechnet nach)
        $d = $this->db->prefixTable('abspann_datei');
        $ea = $this->db->prefixTable('episode_abspann');
        $this->db->query("INSERT IGNORE INTO {$d} (media_id, episode_id, sha256)
            SELECT original_media_id, episode_id, original_sha256 FROM {$ea} WHERE original_media_id IS NOT NULL AND original_sha256 IS NOT NULL");
        $this->db->query("INSERT IGNORE INTO {$d} (media_id, episode_id, sha256)
            SELECT kopie_media_id, episode_id, kopie_sha256 FROM {$ea} WHERE kopie_media_id IS NOT NULL AND kopie_sha256 IS NOT NULL");
        $this->db->query("INSERT IGNORE INTO {$this->db->prefixTable('abspann_gebaut')} (sha256, episode_id, quelle_sha256)
            SELECT kopie_sha256, episode_id, original_sha256 FROM {$ea} WHERE kopie_sha256 IS NOT NULL AND original_sha256 IS NOT NULL");
        $e = $this->db->prefixTable('episodes');
        $this->db->query("UPDATE {$ea} ea JOIN {$e} e ON e.id = ea.episode_id SET ea.erstmals_fertig_am = ea.status_am
            WHERE e.audio_id = ea.kopie_media_id AND e.published_at IS NOT NULL AND e.published_at <= UTC_TIMESTAMP()");
    }

    public function down(): void
    {
        // Rückweg: Frühere Originale/Kopien, die nur noch hier verzeichnet sind, wären danach niemandem mehr bekannt.
        // Dann erst `spark abspann:aufraeumen` (listet sie) – die Migration verweigert.
        $d = $this->db->prefixTable('abspann_datei');
        $uebrig = $this->db->query("SELECT COUNT(*) AS n FROM {$d} d JOIN {$this->db->prefixTable('media')} m ON m.id = d.media_id
            WHERE d.media_id NOT IN (SELECT audio_id FROM {$this->db->prefixTable('episodes')} WHERE audio_id IS NOT NULL)
              AND d.media_id NOT IN (SELECT original_media_id FROM {$this->db->prefixTable('episode_abspann')} WHERE original_media_id IS NOT NULL)
              AND d.media_id NOT IN (SELECT kopie_media_id FROM {$this->db->prefixTable('episode_abspann')} WHERE kopie_media_id IS NOT NULL)")->getRow()->n;
        if ((int) $uebrig > 0) {
            throw new \RuntimeException("{$uebrig} Audiodatei(en) sind nur in cp_abspann_datei verzeichnet – erst `spark abspann:aufraeumen` ansehen.");
        }

        $this->forge->dropTable('abspann_datei', true);
        $this->forge->dropTable('abspann_gebaut', true);
        $this->forge->dropColumn('episode_abspann', ['gewuenscht_seit', 'erstmals_fertig_am']);
        $this->forge->addColumn('episode_abspann', [
            'original_groesse' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true, 'after' => 'original_sha256'],
            'kopie_groesse'    => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true, 'after' => 'kopie_sha256'],
        ]);
        $this->forge->dropColumn('podcast_abspann', 'vorbelegen_seit');
    }
}
