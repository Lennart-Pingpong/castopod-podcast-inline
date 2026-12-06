<?php

declare(strict_types=1);

/**
 * castpod-patches: Abspann je Podcast (Tabelle cp_podcast_abspann).
 *
 * Eine Zeile je Podcast, angelegt beim ersten Speichern. Die Datei ist ein Castopod-Medium
 * (cp_media, Typ audio) und liegt über Castopods FileManager im Speicher (S3).
 */

namespace Modules\Abspann\Models;

use CodeIgniter\Model;
use Modules\Media\Entities\Audio;
use Modules\Media\Models\MediaModel;

class PodcastAbspannModel extends Model
{
    /** Größte Datei in KB (CI rechnet max_size in KB). Schutzgrenze, kein Gestaltungsmaß. */
    public const MAX_KB = 30720;

    /** Längster Abspann in Sekunden. Schutzgrenze gegen „versehentlich die ganze Folge“. */
    public const MAX_SEKUNDEN = 120;

    /**
     * Erlaubte Endung → erlaubte MIME-Typen (finfo) und getID3-Format.
     * 03.12.2026, Abspann-Patch T1: CIs ext_in prüft guessExtension(), das für M4A aus manchen
     * Programmen „mp4“ liefert. Darum eigene Zuordnung: Endung des Namens + Inhalt müssen passen.
     */
    public const FORMATE = [
        'wav' => ['mime' => ['audio/x-wav', 'audio/wav', 'audio/wave', 'audio/vnd.wave'], 'getid3' => 'wav'],
        'mp3' => ['mime' => ['audio/mpeg', 'audio/mp3', 'audio/mpeg3'], 'getid3' => 'mp3'],
        'm4a' => ['mime' => ['audio/x-m4a', 'audio/m4a', 'audio/mp4', 'video/mp4'], 'getid3' => 'mp4'],
    ];

    protected $table = 'podcast_abspann';

    protected $primaryKey = 'podcast_id';

    protected $useAutoIncrement = false;

    protected $returnType = 'object';

    protected $allowedFields = ['podcast_id', 'media_id', 'dateiname', 'abspann_sha256', 'abspann_am', 'vorbelegen', 'vorbelegen_seit', 'updated_by', 'updated_at'];

    protected $useTimestamps = false;

    /**
     * Ablage im Speicher: podcasts/<handle>/abspann/. Liegt bewusst unter dem Podcast-Ordner, damit
     * Castopods Podcast-Löschen (deleteAll('podcasts/<handle>')) ihn mitnimmt. „Bildgrößen neu
     * erzeugen“ (deletePodcastImageSizes) trifft nur *_*jpg/jpeg/png/webp, also keine Audiodatei.
     */
    public static function praefix(string $handle): string
    {
        return 'podcasts/' . $handle . '/abspann/';
    }

    /** Zeile des Podcasts oder null, wenn nie etwas eingestellt wurde. */
    public function fuerPodcast(int $podcastId): ?object
    {
        return $this->find($podcastId);
    }

    /** Das Abspann-Medium, sofern hinterlegt und vorhanden. */
    public function medium(?object $zeile): ?Audio
    {
        if ($zeile === null || $zeile->media_id === null) {
            return null;
        }

        $audio = (new MediaModel('audio'))->find((int) $zeile->media_id);

        return $audio instanceof Audio ? $audio : null;
    }
}
