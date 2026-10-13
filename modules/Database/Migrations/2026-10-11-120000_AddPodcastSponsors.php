<?php

declare(strict_types=1);

/**
 * castpod-patches: Tabelle cp_podcast_sponsors.
 *
 * Liegt unter /app/modules/Database/Migrations, weil CodeIgniter Migrationen nur in
 * <Namespace-Wurzel>/Database/Migrations der registrierten Namespaces sucht
 * ("Modules" → /app/modules/). Läuft mit `php spark migrate --all` oder `-n Modules`.
 *
 * Das Bild selbst ist ein Eintrag in Castopods cp_media (Typ image), die Datei
 * liegt über Castopods FileManager im Speicher (S3).
 */

namespace Modules\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddPodcastSponsors extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'podcast_id' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'media_id' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'link_url' => [
                'type'       => 'VARCHAR',
                'constraint' => 512,
                'null'       => true,
            ],
            'position' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'created_by' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('media_id');
        $this->forge->addKey(['podcast_id', 'position']);
        // Podcast weg → Zeilen weg. Die Bilder bleiben dann als verwaiste cp_media-Einträge
        // samt Objekten im Speicher liegen (Castopods Löschweg kennt diese Tabelle nicht).
        $this->forge->addForeignKey('podcast_id', 'podcasts', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('media_id', 'media', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('created_by', 'users', 'id', '', 'SET NULL');
        $this->forge->createTable('podcast_sponsors');
    }

    public function down(): void
    {
        // Mit Einträgen würde das Zurückrollen Bilder im Speicher verwaisen lassen.
        // Erst über die Oberfläche entfernen, dann zurückrollen.
        if ($this->db->tableExists('podcast_sponsors')
            && $this->db->table('podcast_sponsors')->countAllResults() > 0) {
            throw new \RuntimeException(
                'cp_podcast_sponsors enthält noch Sponsoren – erst im Admin entfernen, dann zurückrollen.'
            );
        }

        $this->forge->dropTable('podcast_sponsors', true);
    }
}
