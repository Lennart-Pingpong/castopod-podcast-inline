<?php

declare(strict_types=1);

/**
 * castpod-patches: Darf die angemeldete Person im Namen von Podcast X schreiben?
 *
 * Eine Stelle für Vorlage (Editor zeigen ja/nein) und Controller (403 ja/nein).
 * Castopod-Rechte (modules/Auth/Config/AuthGroups.php, Rollen admin und editor):
 * - interact-as: „Kann als Podcast #{id} interagieren …“ – Grundlage für beide.
 * - manage-publications: verlangt Castopods Route post-attempt-create (Beitrag).
 * - episodes.manage-comments: verlangt Castopods Route comment-attempt-create (Kommentar).
 */

namespace Modules\Schreiben;

final class Recht
{
    public static function darfBeitrag(int $podcastId): bool
    {
        return self::darf($podcastId, ['interact-as', 'manage-publications']);
    }

    public static function darfKommentar(int $podcastId): bool
    {
        return self::darf($podcastId, ['interact-as', 'episodes.manage-comments']);
    }

    /**
     * @param list<string> $rechte
     */
    private static function darf(int $podcastId, array $rechte): bool
    {
        if (! auth()->loggedIn()) {
            return false;
        }
        $nutzer = auth()->user();
        foreach ($rechte as $recht) {
            if (! $nutzer->can("podcast#{$podcastId}.{$recht}")) {
                return false;
            }
        }

        return true;
    }
}
