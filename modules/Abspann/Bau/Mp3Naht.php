<?php

declare(strict_types=1);

/**
 * castpod-patches: hängt einen fertig kodierten Abspann (MP3) an eine Folge (MP3), ohne die Folge
 * neu zu kodieren.
 *
 * 03.12.2026, Abspann-Patch T2 (Auftrag: „lass das original liegen“, Plan Falle 4: „Die 40 Minuten
 * Sprache sollen nicht ein zweites Mal durch den Encoder“). Die Kopie besteht aus:
 *
 *   Bytes des Originals vor dem Kopf-Frame (ID3v2 mit Cover, unverändert)
 *   neuer Xing/Info-Frame (Frames, Bytes, TOC, LAME-Lücken, LAME-Prüfsummen neu)
 *   Audio-Frames des Originals (unverändert, samt Müll zwischen Frames)
 *   Audio-Frames des Abspanns (ohne dessen eigenen Kopf-Frame)
 *   Nachspann des Originals (ID3v1/APE/Lyrics3/Reste) – ans Ende geschoben, nie in die Mitte
 *
 * Der Abspann muss mit demselben MPEG-Typ kodiert sein (Version, Abtastrate, Kanäle); das prüft
 * fuegen() und bricht sonst ab. Der Bit-Reservoir-Anfang ist unkritisch: LAME beginnt jeden Strom mit
 * main_data_begin = 0, der erste Abspann-Frame braucht also nichts aus den Frames davor.
 *
 * Lücke an der Naht: Die Folge endet mit dem Encoder-Padding ihres letzten Frames, der Abspann
 * beginnt mit dem Encoder-Delay seines ersten Frames. Beides bleibt als kurze, fast stille Stelle
 * stehen (gemessen und im Bericht genannt), weil ein Kürzen das Neukodieren der Folge verlangte.
 */

namespace Modules\Abspann\Bau;

use RuntimeException;

final class Mp3Naht
{
    /** CRC-16/ARC (Polynom 0x8005 gespiegelt), wie im LAME-Kopf */
    private static ?array $tabelle = null;

    /**
     * Schreibt die Kopie nach $ziel. Rückgabe: Kennzahlen für Bericht und Prüfung.
     *
     * @return array{frames:int, bytes:int, art:string, delay:?int, padding:?int, frames_original:int, frames_abspann:int}
     */
    public static function fuegen(Mp3Datei $folge, Mp3Datei $abspann, string $ziel): array
    {
        if ($folge->version !== $abspann->version || $folge->abtastrate !== $abspann->abtastrate || $folge->kanaele !== $abspann->kanaele) {
            throw new RuntimeException(sprintf(
                'Abspann passt nicht zur Folge (MPEG %s/%d Hz/%d Kanäle gegen %s/%d Hz/%d Kanäle).',
                $abspann->version, $abspann->abtastrate, $abspann->kanaele, $folge->version, $folge->abtastrate, $folge->kanaele
            ));
        }

        $alt = $folge->kopfFrame;
        // ab hier steht der neue Kopf-Frame; ein VBRI-Frame des Originals wird durch ihn ersetzt
        $kopfAnfang = $alt === null ? $folge->ersterFrame : $alt['offset'];

        // Vorlage für den neuen Kopf-Frame
        if ($alt !== null && $alt['art'] !== 'VBRI') {
            $frame = $alt['bytes'];
            $art = $alt['art'];
            $felder = $alt['felder'];
            $lameOffset = $alt['lame']['offset'] ?? null;
        } else {
            [$frame, $felder] = self::neuerKopfFrame($folge);
            $art = 'Xing';
            $lameOffset = null;
        }

        // Info = CBR. Hat der Abspann eine andere Bitrate, ist die Kopie VBR und muss „Xing“ heißen.
        $cbr = $folge->istCbr() && $abspann->istCbr() && $folge->bitrate() === $abspann->bitrate();
        $art = $cbr ? ($art === 'Xing' && $alt !== null ? 'Xing' : 'Info') : 'Xing';
        $kopfKopf = Mp3Datei::kopf(substr($frame, 0, 4));
        $x = 4 + $kopfKopf['seiteninfo'];
        $frame = substr_replace($frame, $art, $x, 4);

        $nFolge = count($folge->frames);
        $nAbspann = count($abspann->frames);
        $nGesamt = $nFolge + $nAbspann;
        $laengeFolge = $folge->audioEnde - $folge->ersterFrame;
        $laengeAbspann = $abspann->audioEnde - $abspann->ersterFrame;
        $bytesGesamt = strlen($frame) + $laengeFolge + $laengeAbspann;

        if (isset($felder['frames'])) {
            $frame = substr_replace($frame, pack('N', $nGesamt), $felder['frames'], 4);
        }

        if (isset($felder['bytes'])) {
            $frame = substr_replace($frame, pack('N', $bytesGesamt), $felder['bytes'], 4);
        }

        if (isset($felder['toc'])) {
            // TOC: für jedes Prozent der Spielzeit der Byte-Anteil (0–255), ab dem Kopf-Frame gerechnet
            $toc = '';
            $verschiebung = strlen($frame) - $folge->ersterFrame;  // Frame-Offset im Original → in der Kopie (relativ zum Kopf)
            for ($i = 0; $i < 100; $i++) {
                $n = intdiv($i * $nGesamt, 100);
                $rel = $n < $nFolge
                    ? $folge->frames[$n] + $verschiebung
                    : strlen($frame) + $laengeFolge + ($abspann->frames[$n - $nFolge] - $abspann->ersterFrame);
                $toc .= chr(min(255, intdiv($rel * 256, $bytesGesamt)));
            }

            $frame = substr_replace($frame, $toc, $felder['toc'], 100);
        }

        $delay = null;
        $padding = null;
        if ($lameOffset !== null) {
            // Lücken: Anfang wie das Original (damit die Folge sampelgleich bleibt), Ende wie der Abspann
            $delay = $folge->kopfFrame['lame']['delay'];
            $padding = $abspann->luecken()[1] ?? 0;
            $frame = substr_replace($frame, chr(($delay >> 4) & 0xFF) . chr((($delay & 0x0F) << 4) | (($padding >> 8) & 0x0F)) . chr($padding & 0xFF), $lameOffset + 21, 3);
            // Music Length: alle MPEG-Bytes samt Kopf-Frame
            $frame = substr_replace($frame, pack('N', $bytesGesamt), $lameOffset + 28, 4);
            // Music CRC: über alle Audio-Bytes nach dem Kopf-Frame
            $crc = self::crcDatei($folge->pfad(), $folge->ersterFrame, $folge->audioEnde, 0);
            $crc = self::crcDatei($abspann->pfad(), $abspann->ersterFrame, $abspann->audioEnde, $crc);
            $frame = substr_replace($frame, pack('n', $crc), $lameOffset + 32, 2);
            // Tag-CRC: über alle Bytes des Frames bis vor das Feld
            $frame = substr_replace($frame, pack('n', self::crc(substr($frame, 0, $lameOffset + 34), 0)), $lameOffset + 34, 2);
        }

        $aus = fopen($ziel, 'wb');
        if ($aus === false) {
            throw new RuntimeException("Kann {$ziel} nicht schreiben.");
        }

        try {
            self::kopieren($folge->pfad(), 0, $kopfAnfang, $aus);
            self::schreiben($aus, $frame);
            self::kopieren($folge->pfad(), $folge->ersterFrame, $folge->audioEnde, $aus);
            self::kopieren($abspann->pfad(), $abspann->ersterFrame, $abspann->audioEnde, $aus);
            self::kopieren($folge->pfad(), $folge->audioEnde, $folge->groesse, $aus);
        } finally {
            fclose($aus);
        }

        $erwartet = $kopfAnfang + $bytesGesamt + ($folge->groesse - $folge->audioEnde);
        clearstatcache(true, $ziel);
        if (filesize($ziel) !== $erwartet) {
            throw new RuntimeException('Kopie hat ' . filesize($ziel) . " Bytes, erwartet {$erwartet}.");
        }

        return [
            'frames'          => $nGesamt,
            'bytes'           => $bytesGesamt,
            'art'             => $art,
            'delay'           => $delay,
            'padding'         => $padding,
            'frames_original' => $nFolge,
            'frames_abspann'  => $nAbspann,
        ];
    }

    /**
     * Neuer Xing-Frame für ein Original ohne (oder mit VBRI-)Kopf: Kopf des ersten Audio-Frames,
     * Bitrate so weit hoch, dass Frames/Bytes/TOC hineinpassen. Kein LAME-Kopf (wir kennen die
     * Lücken des Originals nicht, also behaupten wir keine).
     *
     * @return array{0:string, 1:array<string,int>}
     */
    private static function neuerKopfFrame(Mp3Datei $folge): array
    {
        $h = fopen($folge->pfad(), 'rb');
        fseek($h, $folge->frames[0]);
        $k = (string) fread($h, 4);
        fclose($h);

        $b2 = ord($k[2]) & 0x0D;  // Bitrate und Padding leeren (Abtastrate, privat bleiben)
        $kopf = null;
        for ($bri = 1; $bri < 15; $bri++) {
            $versuch = $k[0] . $k[1] . chr($b2 | ($bri << 4)) . $k[3];
            // CRC-Schutz aus: der Kopf-Frame trägt keine gültige CRC
            $versuch[1] = chr(ord($versuch[1]) | 0x01);
            $kopf = Mp3Datei::kopf($versuch);
            if ($kopf !== null && $kopf['laenge'] >= 4 + $kopf['seiteninfo'] + 8 + 4 + 4 + 100) {
                break;
            }
        }

        $frame = $versuch . str_repeat("\0", $kopf['laenge'] - 4);
        $x = 4 + $kopf['seiteninfo'];
        $frame = substr_replace($frame, 'Xing' . pack('N', 0x07), $x, 8);

        return [$frame, ['frames' => $x + 8, 'bytes' => $x + 12, 'toc' => $x + 16]];
    }

    /** @param resource $aus */
    private static function kopieren(string $pfad, int $von, int $bis, $aus): void
    {
        if ($bis <= $von) {
            return;
        }

        $ein = fopen($pfad, 'rb');
        try {
            fseek($ein, $von);
            $kopiert = stream_copy_to_stream($ein, $aus, $bis - $von);
            if ($kopiert !== $bis - $von) {
                throw new RuntimeException("Kopieren aus {$pfad} unvollständig ({$kopiert} von " . ($bis - $von) . ' Bytes).');
            }
        } finally {
            fclose($ein);
        }
    }

    /** @param resource $aus */
    private static function schreiben($aus, string $daten): void
    {
        if (fwrite($aus, $daten) !== strlen($daten)) {
            throw new RuntimeException('Schreiben der Kopie unvollständig.');
        }
    }

    public static function crc(string $daten, int $crc): int
    {
        if (self::$tabelle === null) {
            self::$tabelle = [];
            for ($i = 0; $i < 256; $i++) {
                $c = $i;
                for ($j = 0; $j < 8; $j++) {
                    $c = ($c & 1) !== 0 ? ($c >> 1) ^ 0xA001 : $c >> 1;
                }

                self::$tabelle[$i] = $c;
            }
        }

        $t = self::$tabelle;
        foreach (unpack('C*', $daten) as $b) {
            $crc = ($crc >> 8) ^ $t[($crc ^ $b) & 0xFF];
        }

        return $crc;
    }

    private static function crcDatei(string $pfad, int $von, int $bis, int $crc): int
    {
        $h = fopen($pfad, 'rb');
        try {
            fseek($h, $von);
            $rest = $bis - $von;
            while ($rest > 0) {
                $stueck = (string) fread($h, min(1 << 20, $rest));
                if ($stueck === '') {
                    throw new RuntimeException("Lesen aus {$pfad} brach ab.");
                }

                $crc = self::crc($stueck, $crc);
                $rest -= strlen($stueck);
            }
        } finally {
            fclose($h);
        }

        return $crc;
    }
}
