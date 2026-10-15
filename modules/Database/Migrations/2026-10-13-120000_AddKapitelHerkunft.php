<?php

declare(strict_types=1);

/**
 * castpod-patches: Tabelle cp_kapitel_herkunft – welche Castopod-Kapitel hat
 * `spark kapitel:aus-shownotes` erzeugt?
 *
 * Castopod selbst kennt nur cp_episodes.chapters_id → cp_media. Ob die Datei
 * hochgeladen oder von uns erzeugt wurde, steht nirgends; am Dateinamen zu raten
 * wäre unsicher. Darum diese Tabelle: genau eine Zeile je Folge, die wir je
 * angefasst haben.
 *
 * - media_id: die von uns erzeugte cp_media-Zeile. Löscht jemand die Kapitel im
 *   Admin, setzt der Fremdschlüssel sie auf NULL (Kommando lässt sie dann liegen).
 * - media_fingerprint: Stand der cp_media-Zeile direkt nach unserem Schreiben. Lädt
 *   jemand im Admin eine Datei über unsere Kapitel (Castopod ersetzt dann die Datei
 *   unter derselben media_id), ändert sich der Stand – und wir fassen sie nie wieder an.
 * - json_sha256: Inhalt, den wir geschrieben haben (Idempotenz, Prüfung vor dem Löschen).
 */

namespace Modules\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddKapitelHerkunft extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'episode_id' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'media_id' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'file_key' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'json_sha256' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'media_fingerprint' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'beschreibung_sha256' => [
                'type'       => 'CHAR',
                'constraint' => 64,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('episode_id');
        $this->forge->addUniqueKey('media_id');
        // Folge gelöscht → Zeile weg (Castopod löscht dabei auch die Kapitel-Datei).
        $this->forge->addForeignKey('episode_id', 'episodes', 'id', '', 'CASCADE');
        // Kapitel im Admin gelöscht → media_id NULL, die Zeile bleibt als Gedächtnis.
        $this->forge->addForeignKey('media_id', 'media', 'id', '', 'SET NULL');
        $this->forge->createTable('kapitel_herkunft');
    }

    public function down(): void
    {
        // Ohne die Tabelle gelten unsere Kapitel als „hochgeladen“: das Kommando fasst sie nie
        // wieder an, und die Folgenseite zeigt sie zusätzlich als eigenen Kapitel-Block. Darum wie
        // bei den Sponsoren: erst die automatischen Kapitel im Admin löschen, dann zurückrollen.
        // (Beobachtet 13.10.: ein `migrate:rollback` des Etappe-3-Prüfstands traf diese neueste
        // Migration statt der Sponsoren und warf die Herkunft von Folge 57 weg.)
        if ($this->db->tableExists('kapitel_herkunft')
            && $this->db->table('kapitel_herkunft')->where('media_id IS NOT NULL')->countAllResults() > 0) {
            throw new \RuntimeException(
                'cp_kapitel_herkunft verweist noch auf automatisch erzeugte Kapitel – erst im Admin löschen, dann zurückrollen.'
            );
        }

        $this->forge->dropTable('kapitel_herkunft', true);
    }
}
