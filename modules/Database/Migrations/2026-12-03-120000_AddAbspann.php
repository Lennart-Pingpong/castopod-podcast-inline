<?php

declare(strict_types=1);

/**
 * castpod-patches: Abspann je Podcast, Haken je Folge (Datenmodell für T1–T3 in einem Schritt).
 *
 * 03.12.2026, Abspann-Patch T1: zwei eigene Tabellen statt neuer Spalten an cp_podcasts/cp_episodes.
 * Castopods Kern-Tabellen bleiben unberührt, und das Zurückrollen ist ein reines DROP.
 *
 * cp_podcast_abspann  – eine Zeile je Podcast: Abspann-Datei (cp_media, Typ audio), Vorbelegung
 *                       des Hakens für neue Folgen, Fassungs-Kennung (SHA-256 der Datei).
 * cp_episode_abspann  – eine Zeile je Folge: Haken, Original- und Kopie-Medium, aus welcher
 *                       Abspann-Fassung und welchem Original-Stand die Kopie gebaut ist, Status.
 *
 * Fremdschlüssel (Grundsatz: nichts von hier reißt eine Castopod-Zeile mit, nichts von hier
 * blockiert Castopods eigene Löschwege):
 * - Verweise auf cp_media: ON DELETE SET NULL. Die Richtung geht von uns zu cp_media, ein Löschen
 *   bei uns kann also nie ein Medium löschen. RESTRICT wäre falsch: Castopod löscht beim Entfernen
 *   einer Folge erst die Folge, dann deren Medien – ein RESTRICT von uns liefe dort in einen Fehler.
 * - cp_episode_abspann.episode_id hat BEWUSST keinen Fremdschlüssel. Castopod löscht die Folge
 *   vor ihren Medien und kennt nur das Medium hinter audio_id. Mit CASCADE wäre unsere Zeile weg
 *   und mit ihr das Wissen, welches zweite Medium (Original oder Kopie) noch im Bucket liegt
 *   (Plan, Falle 2). Ohne Fremdschlüssel bleibt die Zeile als Grabstein, T3 räumt danach auf.
 * - cp_podcast_abspann.podcast_id: CASCADE. Castopod löscht beim Entfernen eines Podcasts den
 *   ganzen Ordner podcasts/<handle>/ im Speicher, unser Abspann liegt darunter und geht mit.
 */

namespace Modules\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddAbspann extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'podcast_id' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            // die Abspann-Datei; NULL = kein Abspann hinterlegt
            'media_id' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            // Name, unter dem die Datei hochgeladen wurde (nur Anzeige, im Bucket heißt sie zufällig)
            'dateiname' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            // Fassungs-Kennung: SHA-256 der Abspann-Datei. Eine Kopie, deren abspann_sha256 hiervon
            // abweicht, ist veraltet (T2/T3: „Abspann getauscht → neu bauen“).
            'abspann_sha256' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            // wann die Fassung zuletzt gesetzt oder entfernt wurde
            'abspann_am' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            // Haken bei neuen Folgen vorbelegen (Entscheidung 4)
            'vorbelegen' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'updated_by' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('podcast_id');
        $this->forge->addUniqueKey('media_id');
        $this->forge->addForeignKey('podcast_id', 'podcasts', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('media_id', 'media', 'id', '', 'SET NULL');
        $this->forge->addForeignKey('updated_by', 'users', 'id', '', 'SET NULL');
        $this->forge->createTable('podcast_abspann');

        $this->forge->addField([
            // kein Fremdschlüssel, siehe Kopf
            'episode_id' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            // für das Aufräumen nach gelöschter Folge, wenn cp_episodes die Zuordnung nicht mehr kennt
            'podcast_id' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            // Haken: Kopie mit Abspann gewünscht
            'gewuenscht' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'unsigned'   => true,
                'default'    => 0,
            ],
            // die hochgeladene Datei ohne Abspann; wird nie verändert oder gelöscht, solange die Folge lebt
            'original_media_id' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'kopie_media_id' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            // Stand des Originals, aus dem die Kopie gebaut wurde (Falle 1: Castopod überschreibt in place)
            'original_sha256' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'original_groesse' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'null'     => true,
            ],
            // Abspann-Fassung, mit der die Kopie gebaut wurde (= cp_podcast_abspann.abspann_sha256 damals)
            'abspann_sha256' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            // Stand der Kopie selbst: erkennt, wenn Castopod die Kopie-Datei überschrieben hat
            'kopie_sha256' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'kopie_groesse' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'null'     => true,
            ],
            // NULL = nie angestoßen
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['wartet', 'baut', 'fertig', 'fehler'],
                'null'       => true,
            ],
            'fehler' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'status_am' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'updated_by' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('episode_id');
        $this->forge->addKey('podcast_id');
        $this->forge->addKey('status');
        $this->forge->addUniqueKey('original_media_id');
        $this->forge->addUniqueKey('kopie_media_id');
        $this->forge->addForeignKey('original_media_id', 'media', 'id', '', 'SET NULL');
        $this->forge->addForeignKey('kopie_media_id', 'media', 'id', '', 'SET NULL');
        $this->forge->addForeignKey('updated_by', 'users', 'id', '', 'SET NULL');
        $this->forge->createTable('episode_abspann');
    }

    public function down(): void
    {
        // Wie bei den Sponsoren: mit verknüpften Medien würde das Zurückrollen Dateien im Speicher
        // verwaisen lassen (niemand wüsste mehr, wozu sie gehören). Erst entfernen, dann zurückrollen.
        // Geprüft wird VOR dem ersten DROP, damit kein halber Rückbau stehen bleibt.
        $belegt = [];
        if ($this->db->tableExists('podcast_abspann')
            && $this->db->table('podcast_abspann')->where('media_id IS NOT NULL')->countAllResults() > 0) {
            $belegt[] = 'cp_podcast_abspann (Abspann-Dateien)';
        }

        if ($this->db->tableExists('episode_abspann')
            && $this->db->table('episode_abspann')
                ->groupStart()->where('kopie_media_id IS NOT NULL')->orWhere('original_media_id IS NOT NULL')->groupEnd()
                ->countAllResults() > 0) {
            $belegt[] = 'cp_episode_abspann (Original/Kopie je Folge)';
        }

        if ($belegt !== []) {
            throw new \RuntimeException(
                'Abspann-Tabellen verweisen noch auf Medien: ' . implode(', ', $belegt)
                . ' – erst im Admin entfernen, dann zurückrollen.'
            );
        }

        $this->forge->dropTable('episode_abspann', true);
        $this->forge->dropTable('podcast_abspann', true);
    }
}
