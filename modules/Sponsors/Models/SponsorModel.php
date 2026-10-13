<?php

declare(strict_types=1);

/**
 * castpod-patches: Sponsorenbilder je Podcast (Tabelle cp_podcast_sponsors).
 *
 * Eine Zeile verweist auf ein Castopod-Medium (cp_media, Typ image). Das Medium
 * trägt Original und Anzeigefassung ("klein") im Speicher.
 */

namespace Modules\Sponsors\Models;

use CodeIgniter\Model;
use Modules\Media\Entities\Image;
use Modules\Media\Models\MediaModel;

class SponsorModel extends Model
{
    /** Höchstzahl je Podcast (Lennart: „bis zu 6“). */
    public const MAX = 6;

    /** Größte Datei in KB (CodeIgniters max_size rechnet in KB). */
    public const MAX_KB = 5120;

    /** Ablage im Speicher: bewusst NICHT unter podcasts/, siehe Bericht (deletePodcastImageSizes). */
    public const KEY_PREFIX = 'sponsors/';

    /** Anzeigefassung: passt in diesen Kasten, Seitenverhältnis bleibt, nie vergrößert. */
    public const KLEIN_BREITE = 800;

    public const KLEIN_HOEHE = 400;

    protected $table = 'podcast_sponsors';

    protected $returnType = 'object';

    protected $allowedFields = ['podcast_id', 'media_id', 'link_url', 'position', 'created_by', 'created_at'];

    protected $useTimestamps = false;

    /**
     * Sponsoren eines Podcasts in Reihenfolge des Hinzufügens, je mit ->image (Image-Entity).
     * Einträge, deren Medium fehlt, werden übersprungen.
     *
     * @return list<object>
     */
    public function getForPodcast(int $podcastId): array
    {
        $rows = $this->where('podcast_id', $podcastId)
            ->orderBy('position', 'ASC')
            ->orderBy('id', 'ASC')
            ->findAll();

        $mediaModel = new MediaModel('image');
        $result = [];
        foreach ($rows as $row) {
            $image = $mediaModel->getMediaById((int) $row->media_id);
            if (! $image instanceof Image) {
                log_message('warning', "Sponsor #{$row->id}: Medium #{$row->media_id} fehlt.");
                continue;
            }

            $row->image = $image;
            $result[] = $row;
        }

        return $result;
    }

    /**
     * Maße der Anzeigefassung: in KLEIN_BREITE × KLEIN_HOEHE eingepasst, nie größer als das Original.
     *
     * @return array{width: int, height: int}
     */
    public static function kleinMasse(int $breite, int $hoehe): array
    {
        $faktor = min(1, self::KLEIN_BREITE / $breite, self::KLEIN_HOEHE / $hoehe);

        return [
            'width'  => max(1, (int) round($breite * $faktor)),
            'height' => max(1, (int) round($hoehe * $faktor)),
        ];
    }
}
