<?php

declare(strict_types=1);

/**
 * castpod-patches: Kapitel aus den Shownotes (Folgenbeschreibung, Markdown) lesen.
 *
 * Reine Funktion ohne Datenbank und Speicher – damit der Testkorpus
 * (werkzeuge/testdaten/kapitel/) sie ohne Castopod prüfen kann.
 *
 * Regeln (Lennart, 13.10.2026, berichte/etappe4.md „Runde 2“/„Runde 3“):
 * - Ein Kapitel ist eine Zeile, die mit einer Zeit H:MM:SS oder HH:MM:SS BEGINNT (davor nur
 *   Leerraum), gefolgt von Leerraum und einem Titel. Leerraum = \h, also auch das geschützte
 *   Leerzeichen U+00A0 (&nbsp;) und U+202F aus Word/Google Docs. Ohne Titel kein Kapitel.
 *   Streng: keine Listenzeichen, keine Klammern um die Zeit, kein MM:SS ohne Stunden.
 * - Zeiten mitten in der Zeile zählen nie, auch nicht hinter dem ersten Zeitstempel
 *   („00:00:00 Intro bis 05:00“ ist EIN Kapitel mit diesem Titel).
 * - Nichts vor oder nach der Liste verwirft die Liste – es zählen nur die Kapitelzeilen.
 * - Zeiten in Links und Code zählen nicht (maskiert). Titel: Markdown/HTML/Trennzeichen bereinigt.
 * - Zeitstempel ≥ Folgendauer werden verworfen.
 * - Unter den Kapitelzeilen: mindestens 3 und streng aufsteigend – sonst keine Kapitel
 *   (lieber keine als falsche in den Apps).
 */

namespace Modules\Kapitel;

final class Parser
{
    public const MINDESTZAHL = 3;

    private const TITEL_MAX = 200;

    /** Ersatz für ":" in Bereichen, in denen keine Zeitstempel gesucht werden (Links, Code). */
    private const MASKE = "\u{2236}";

    /** Kapitelzeile: Zeilenanfang, (H)H:MM:SS, Leerraum, Titel. */
    private const ZEILE = '~^\h*(\d{1,2}):([0-5]\d):([0-5]\d)(?![\p{N}:.,])(?!\h*Uhr\b)\h+(\S.*)$~u';

    /**
     * Sieht aus wie ein Kapitel, zählt aber nicht (nur für den Hinweis im Trockenlauf, Runde 3):
     * Zeit (auch MM:SS) am Zeilenanfang hinter Listenzeichen/Nummer/#/Fett/Klammer, oder
     * irgendwo in der Zeile eine HH:MM:SS-Zeit.
     */
    private const AEHNLICH = '~^\h*(?:[-*+•·–—]\h*|\d{1,3}[.)]\h*|#{1,6}\h*|\*\*|__|[(\[])*\h*\d{1,2}:\d\d(?!\d)|\d{1,2}:[0-5]\d:[0-5]\d(?!\d)~u';

    /**
     * @return array{erkannt: bool, grund: ?string, kapitel: list<array{startTime: int, title: string}>, verworfen: list<int>, gefunden: int, hinweise: list<string>}
     */
    public static function lies(string $markdown, float $dauer = 0.0): array
    {
        $text = self::klartext($markdown);
        $roh = self::stempelMitTitel($text);

        $kapitel = [];
        $verworfen = [];
        foreach ($roh as $k) {
            if ($dauer > 0 && $k['startTime'] >= $dauer) {
                $verworfen[] = $k['startTime'];

                continue;
            }
            $kapitel[] = $k;
        }

        $grund = null;
        if (count($kapitel) < self::MINDESTZAHL) {
            $grund = $roh === [] ? 'keine Zeitstempel' : sprintf('zu wenige Zeitstempel (%d)', count($kapitel));
        } else {
            for ($i = 1, $n = count($kapitel); $i < $n; $i++) {
                if ($kapitel[$i]['startTime'] <= $kapitel[$i - 1]['startTime']) {
                    $grund = sprintf('nicht aufsteigend (%d s nach %d s)', $kapitel[$i]['startTime'], $kapitel[$i - 1]['startTime']);
                    break;
                }
            }
        }

        return [
            'erkannt'   => $grund === null,
            'grund'     => $grund,
            'kapitel'   => $grund === null ? $kapitel : [],
            'verworfen' => $verworfen,
            'gefunden'  => count($roh),
            'hinweise'  => self::aehnlich($text),
        ];
    }

    /**
     * Zeilen, die wie ein Kapitel aussehen, aber nach der Regel nicht zählen – damit Lennart im
     * Trockenlauf sieht, warum eine Marke fehlt. Ändert am Ergebnis nichts.
     *
     * @return list<string>
     */
    private static function aehnlich(string $text): array
    {
        $raus = [];
        foreach (explode("\n", $text) as $zeile) {
            if (preg_match(self::ZEILE, $zeile, $m) && self::titel($m[4]) !== '') {
                continue;
            }
            if (preg_match(self::AEHNLICH, $zeile)) {
                $z = trim((string) preg_replace('~[\s\h]+~u', ' ', str_replace(self::MASKE, ':', $zeile)));
                $raus[] = mb_strlen($z) > 100 ? mb_substr($z, 0, 99) . '…' : $z;
            }
        }

        return $raus;
    }

    /**
     * Podcasting-2.0-Kapitel (JSON Chapters 1.2.0), stabil serialisiert: gleiche Kapitel → gleiche Bytes.
     *
     * @param list<array{startTime: int, title: string}> $kapitel
     */
    public static function json(array $kapitel): string
    {
        $liste = [];
        foreach ($kapitel as $k) {
            $eintrag = ['startTime' => $k['startTime']];
            if ($k['title'] !== '') {
                $eintrag['title'] = $k['title'];
            }
            $liste[] = $eintrag;
        }

        return json_encode(
            ['version' => '1.2.0', 'chapters' => $liste],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ) . "\n";
    }

    /** Markdown/HTML → Klartext mit Zeilen; Links und Code maskiert, URLs entfernt. */
    private static function klartext(string $md): string
    {
        $maske = static fn (string $s): string => str_replace(':', self::MASKE, $s);

        $t = str_replace(["\r\n", "\r"], "\n", $md);
        $t = (string) preg_replace('~<!--.*?-->~s', '', $t);
        // HTML-Links: Text behalten, Zeiten darin nicht zählen
        $t = (string) preg_replace_callback('~<a\b[^>]*>(.*?)</a>~is', static fn ($m): string => $maske(strip_tags($m[1])), $t);
        // Block-Tags werden Zeilenumbrüche (HTML-Liste: ein Eintrag je Zeile)
        $t = (string) preg_replace('~<\s*/?\s*(?:br|p|li|ul|ol|div|h[1-6]|tr|blockquote)\b[^>]*>~i', "\n", $t);
        $t = strip_tags($t);
        // Markdown-Bilder weg, Markdown-Links: Text behalten (maskiert), Adresse weg
        $t = (string) preg_replace('~!\[[^\]]*\]\([^)]*\)~', '', $t);
        $t = (string) preg_replace_callback('~\[([^\]]*)\]\([^)]*\)~', static fn ($m): string => $maske($m[1]), $t);
        $t = (string) preg_replace('~\bhttps?://\S+~iu', '', $t);
        $t = (string) preg_replace_callback('~`+([^`]*)`+~', static fn ($m): string => $maske($m[1]), $t);

        return html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @return list<array{startTime: int, title: string}>
     */
    private static function stempelMitTitel(string $text): array
    {
        $ergebnis = [];
        foreach (explode("\n", $text) as $zeile) {
            if (! preg_match(self::ZEILE, $zeile, $m)) {
                continue;
            }
            $titel = self::titel($m[4]);
            if ($titel === '') {
                continue; // Lennart: „danach eine Beschreibung“ – ohne Titel kein Kapitel
            }
            $ergebnis[] = ['startTime' => (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3], 'title' => $titel];
        }

        return $ergebnis;
    }

    private static function titel(string $s): string
    {
        $s = str_replace(self::MASKE, ':', $s);
        $s = (string) preg_replace('~^\s*(?:#{1,6}|[-*+•·]|\d+[.)])\s+~u', '', $s);
        $s = str_replace(['**', '__', '~~'], '', $s);
        $s = (string) preg_replace('~(?<![\p{L}\p{N}])[*_]+|[*_]+(?![\p{L}\p{N}])~u', '', $s);
        $s = (string) preg_replace('~\(\s*\)|\[\s*\]~u', '', $s);
        $s = (string) preg_replace('~[\s\h]+~u', ' ', $s);
        $s = (string) preg_replace('~^[\s\h\-–—:|•·.,;)\]]+|[\s\h\-–—:|•·,;(\[]+$~u', '', $s);
        if (mb_strlen($s) > self::TITEL_MAX) {
            $s = rtrim(mb_substr($s, 0, self::TITEL_MAX - 1)) . '…';
        }

        return $s;
    }
}
