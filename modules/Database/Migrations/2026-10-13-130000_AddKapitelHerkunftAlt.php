<?php

declare(strict_types=1);

/**
 * castpod-patches: cp_kapitel_herkunft um die „alte Datei“ erweitern (Runde 2, Befund A1).
 *
 * Nach dem Umstellen auf neue Kapitel wird die alte, von uns erzeugte Datei nicht sofort
 * gelöscht, sondern erst im nächsten Lauf – und nur, wenn sie dann noch unverändert ist.
 * Lädt jemand im Admin genau in diesem Moment über die alte Datei hoch (Castopod ersetzt sie
 * unter derselben media_id), erkennt der nächste Lauf das am Fingerabdruck und hängt den
 * Upload wieder an die Folge, statt ihn zu löschen.
 */

namespace Modules\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddKapitelHerkunftAlt extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('kapitel_herkunft', [
            'alt_media_id' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
                'after'    => 'beschreibung_sha256',
            ],
            'alt_file_key' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'after'      => 'alt_media_id',
            ],
            'alt_json_sha256' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
                'after'      => 'alt_file_key',
            ],
            'alt_fingerprint' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
                'after'      => 'alt_json_sha256',
            ],
        ]);
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('kapitel_herkunft')
            . ' ADD CONSTRAINT ' . $this->db->prefixTable('kapitel_herkunft') . '_alt_media_id_foreign'
            . ' FOREIGN KEY (alt_media_id) REFERENCES ' . $this->db->prefixTable('media') . ' (id) ON DELETE SET NULL');
    }

    public function down(): void
    {
        // Eine ausstehende alte Datei bliebe sonst ohne Verweis im Speicher liegen.
        if ($this->db->table('kapitel_herkunft')->where('alt_media_id IS NOT NULL')->countAllResults() > 0) {
            throw new \RuntimeException(
                'cp_kapitel_herkunft hat noch ausstehende alte Kapitel-Dateien – erst einen Lauf von kapitel:aus-shownotes abwarten.'
            );
        }
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('kapitel_herkunft')
            . ' DROP FOREIGN KEY ' . $this->db->prefixTable('kapitel_herkunft') . '_alt_media_id_foreign');
        $this->forge->dropColumn('kapitel_herkunft', ['alt_media_id', 'alt_file_key', 'alt_json_sha256', 'alt_fingerprint']);
    }
}
