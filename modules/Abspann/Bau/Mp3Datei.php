<?php

declare(strict_types=1);

/**
 * castpod-patches: liest den Aufbau einer MP3-Datei, ohne sie zu verändern.
 *
 * 03.12.2026, Abspann-Patch T2. Grundlage für das Anhängen des Abspanns, ohne die Folge neu zu
 * kodieren: Wir müssen wissen, wo der ID3v2-Kopf endet, wo der Xing/Info-Frame (mit LAME-Kopf)
 * liegt, wo jeder Audio-Frame beginnt und was am Ende hinter den Frames steht (ID3v1, APEv2,
 * Lyrics3 oder Reste). Nur MPEG Layer III, alle drei Versionen (1, 2, 2.5).
 *
 * Gelesen wird über einen Datei-Handle in Häppchen. Eine 3-Stunden-Folge mit 400 000 Frames passt
 * so in den Speicher (nur die Frame-Anfänge als int-Liste), die Datei selbst nicht.
 */

namespace Modules\Abspann\Bau;

use RuntimeException;

final class Mp3Datei
{
    /** kbit/s je Bitraten-Index, [MPEG-1, MPEG-2/2.5] für Layer III */
    private const BITRATEN = [
        1 => [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0],
        2 => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160, 0],
    ];

    private const ABTASTRATEN = [
        1  => [44100, 48000, 32000],
        2  => [22050, 24000, 16000],
        25 => [11025, 12000, 8000],
    ];

    /** längster Müll, den wir zwischen zwei Frames überspringen, bevor wir „Ende der Frames“ annehmen */
    private const MAX_SPRUNG = 65536;

    public int $groesse;

    /** erstes Byte nach dem/den ID3v2-Kopf/Köpfen (0, wenn keiner) */
    public int $id3v2Ende = 0;

    /** Kopf-Frame (Xing/Info/VBRI) oder null. Felder siehe kopfFrameLesen(). */
    public ?array $kopfFrame = null;

    /** Byte-Anfang des ersten Audio-Frames (nach dem Kopf-Frame) */
    public int $ersterFrame;

    /** erstes Byte nach dem letzten vollständigen Audio-Frame; alles danach ist Nachspann (Tags, Reste) */
    public int $audioEnde;

    /** @var list<int> Byte-Anfang jedes Audio-Frames (ohne Kopf-Frame) */
    public array $frames = [];

    /** übersprungene Bytes zwischen Frames (bleiben beim Kopieren an ihrer Stelle) */
    public int $muell = 0;

    /** 1, 2 oder 25 (MPEG-2.5) */
    public int $version;

    public int $abtastrate;

    public int $kanaele;

    public int $samplesProFrame;

    /** @var array<int, int> kbit/s → Anzahl Frames */
    public array $bitraten = [];

    /** ID3v2-Frame-Kennungen, die im Kopf stehen (für Warnungen wie TLEN) */
    public array $id3v2Rahmen = [];

    /** @var resource */
    private $h;

    public function __construct(private readonly string $pfad)
    {
        $h = fopen($pfad, 'rb');
        if ($h === false) {
            throw new RuntimeException("Datei nicht lesbar: {$pfad}");
        }

        $this->h = $h;
        try {
            $this->groesse = (int) filesize($pfad);
            $this->lesen();
        } finally {
            fclose($this->h);
        }
    }

    public function pfad(): string
    {
        return $this->pfad;
    }

    /** CBR = alle Audio-Frames mit derselben Bitrate */
    public function istCbr(): bool
    {
        return count($this->bitraten) === 1;
    }

    /** häufigste Bitrate in kbit/s */
    public function bitrate(): int
    {
        $b = $this->bitraten;
        arsort($b);

        return (int) array_key_first($b);
    }

    /** LAME-Kopf vorhanden: [delay, padding] in Samples, sonst null */
    public function luecken(): ?array
    {
        if (($this->kopfFrame['lame'] ?? null) === null) {
            return null;
        }

        return [$this->kopfFrame['lame']['delay'], $this->kopfFrame['lame']['padding']];
    }

    /**
     * Zerlegt einen 4-Byte-Frame-Kopf. null = kein gültiger Layer-III-Kopf.
     *
     * @return array{version:int, bitrate:int, abtastrate:int, padding:int, modus:int, laenge:int, spf:int, seiteninfo:int}|null
     */
    public static function kopf(string $b): ?array
    {
        if (strlen($b) < 4) {
            return null;
        }

        $b0 = ord($b[0]);
        $b1 = ord($b[1]);
        $b2 = ord($b[2]);
        $b3 = ord($b[3]);
        if ($b0 !== 0xFF || ($b1 & 0xE0) !== 0xE0) {
            return null;
        }

        $v = ($b1 >> 3) & 3;           // 0 = 2.5, 1 = reserviert, 2 = 2, 3 = 1
        $layer = ($b1 >> 1) & 3;       // 1 = Layer III
        $bri = ($b2 >> 4) & 15;
        $sri = ($b2 >> 2) & 3;
        if ($v === 1 || $layer !== 1 || $bri === 0 || $bri === 15 || $sri === 3) {
            return null;
        }

        $version = [0 => 25, 2 => 2, 3 => 1][$v];
        $bitrate = self::BITRATEN[$version === 1 ? 1 : 2][$bri];
        $abtastrate = self::ABTASTRATEN[$version][$sri];
        $padding = ($b2 >> 1) & 1;
        $modus = ($b3 >> 6) & 3;       // 3 = mono
        $spf = $version === 1 ? 1152 : 576;
        $laenge = intdiv(($version === 1 ? 144000 : 72000) * $bitrate, $abtastrate) + $padding;
        $seiteninfo = $version === 1 ? ($modus === 3 ? 17 : 32) : ($modus === 3 ? 9 : 17);

        return [
            'version'    => $version,
            'bitrate'    => $bitrate,
            'abtastrate' => $abtastrate,
            'padding'    => $padding,
            'modus'      => $modus,
            'laenge'     => $laenge,
            'spf'        => $spf,
            'seiteninfo' => $seiteninfo,
        ];
    }

    private function lesenBei(int $pos, int $n): string
    {
        if ($pos < 0 || $pos >= $this->groesse || $n <= 0) {
            return '';
        }

        fseek($this->h, $pos);

        return (string) fread($this->h, $n);
    }

    private function lesen(): void
    {
        // 1. ID3v2 (auch mehrere hintereinander, v2.4 mit Fußzeile)
        $pos = 0;
        while (true) {
            $k = $this->lesenBei($pos, 10);
            if (strlen($k) < 10 || ! str_starts_with($k, 'ID3')) {
                break;
            }

            $groesse = ((ord($k[6]) & 0x7F) << 21) | ((ord($k[7]) & 0x7F) << 14) | ((ord($k[8]) & 0x7F) << 7) | (ord($k[9]) & 0x7F);
            $fusszeile = (ord($k[5]) & 0x10) !== 0 ? 10 : 0;
            $this->id3v2RahmenMerken($pos, ord($k[3]), $groesse);
            $pos += 10 + $groesse + $fusszeile;
        }

        $this->id3v2Ende = $pos;

        // 2. Ende der Frames: bekannte Tags am Dateiende abziehen
        $grenze = $this->nachspannAnfang();

        // 3. erster gültiger Frame (zwei aufeinanderfolgende Köpfe passen zueinander)
        $start = $this->naechsterFrame($pos, $grenze, null);
        if ($start === null) {
            throw new RuntimeException('Keine MP3-Frames gefunden.');
        }

        $erster = self::kopf($this->lesenBei($start, 4));
        $this->version = $erster['version'];
        $this->abtastrate = $erster['abtastrate'];
        $this->kanaele = $erster['modus'] === 3 ? 1 : 2;
        $this->samplesProFrame = $erster['spf'];

        // 4. Kopf-Frame (Xing/Info/VBRI) im ersten Frame?
        $this->kopfFrame = $this->kopfFrameLesen($start, $erster);
        $pos = $this->kopfFrame === null ? $start : $start + $erster['laenge'];
        $this->ersterFrame = $pos;

        // 5. alle Frames ablaufen
        $ende = $pos;
        while ($pos < $grenze) {
            $kopf = self::kopf($this->lesenBei($pos, 4));
            if ($kopf !== null && $this->passt($kopf) && $pos + $kopf['laenge'] <= $grenze) {
                $this->frames[] = $pos;
                $this->bitraten[$kopf['bitrate']] = ($this->bitraten[$kopf['bitrate']] ?? 0) + 1;
                $pos += $kopf['laenge'];
                $ende = $pos;

                continue;
            }

            // Müll zwischen Frames: weitersuchen, aber nur, wenn danach wirklich wieder Frames kommen
            $weiter = $this->naechsterFrame($pos + 1, $grenze, $erster);
            if ($weiter === null || $weiter - $pos > self::MAX_SPRUNG) {
                break;
            }

            $this->muell += $weiter - $pos;
            $pos = $weiter;
        }

        if ($this->frames === []) {
            throw new RuntimeException('Keine MP3-Audio-Frames gefunden.');
        }

        $this->audioEnde = $ende;
    }

    /** gleiche MPEG-Version, Abtastrate und Kanalzahl wie der erste Frame */
    private function passt(array $kopf): bool
    {
        return $kopf['version'] === $this->version
            && $kopf['abtastrate'] === $this->abtastrate
            && ($kopf['modus'] === 3 ? 1 : 2) === $this->kanaele;
    }

    /**
     * Sucht ab $von den nächsten Frame-Kopf, dem ein zweiter passender Kopf folgt (oder genau die
     * Grenze). $wie = Kopf, zu dem er passen muss (Version, Abtastrate), null beim ersten Frame.
     */
    private function naechsterFrame(int $von, int $grenze, ?array $wie): ?int
    {
        $bis = min($grenze, $von + self::MAX_SPRUNG + 4);
        $block = $this->lesenBei($von, $bis - $von);
        $n = strlen($block);
        for ($i = 0; $i + 4 <= $n; $i++) {
            $i = strpos($block, "\xFF", $i);
            if ($i === false || $i + 4 > $n) {
                return null;
            }

            $k = self::kopf(substr($block, $i, 4));
            if ($k === null || ($wie !== null && ($k['version'] !== $wie['version'] || $k['abtastrate'] !== $wie['abtastrate']))) {
                continue;
            }

            $naechste = $von + $i + $k['laenge'];
            if ($naechste === $grenze) {
                return $von + $i;
            }

            $k2 = self::kopf($this->lesenBei($naechste, 4));
            if ($k2 !== null && $k2['version'] === $k['version'] && $k2['abtastrate'] === $k['abtastrate']) {
                return $von + $i;
            }
        }

        return null;
    }

    /**
     * Anfang der Tags am Dateiende: ID3v1 (128 Bytes „TAG“), davor APEv2 (Fußzeile „APETAGEX“)
     * und Lyrics3v2 („LYRICS200“). Die Frame-Suche endet hier; was dahinter liegt, wird beim
     * Anhängen hinter den Abspann geschoben, damit kein ID3v1 in der Mitte der Datei landet.
     */
    private function nachspannAnfang(): int
    {
        $ende = $this->groesse;
        for ($runde = 0; $runde < 4; $runde++) {
            if ($ende >= 128 && $this->lesenBei($ende - 128, 3) === 'TAG') {
                $ende -= 128;

                continue;
            }

            if ($ende >= 32 && $this->lesenBei($ende - 32, 8) === 'APETAGEX') {
                $fuss = $this->lesenBei($ende - 32, 32);
                $groesse = unpack('V', substr($fuss, 12, 4))[1];
                $flags = unpack('V', substr($fuss, 20, 4))[1];
                $neu = $ende - $groesse - (($flags & 0x80000000) !== 0 ? 32 : 0);
                if ($neu >= 0 && $neu < $ende) {
                    $ende = $neu;

                    continue;
                }
            }

            if ($ende >= 15 && $this->lesenBei($ende - 9, 9) === 'LYRICS200') {
                $groesse = (int) $this->lesenBei($ende - 15, 6);
                $neu = $ende - 15 - $groesse;
                if ($groesse > 0 && $neu >= 0 && $this->lesenBei($neu, 11) === 'LYRICSBEGIN') {
                    $ende = $neu;

                    continue;
                }
            }

            break;
        }

        return $ende;
    }

    /**
     * Kopf-Frame im ersten Frame erkennen.
     *
     * @return array<string, mixed>|null offset, laenge, art (Xing|Info|VBRI), kopf (4 Bytes), flags,
     *                                   felder (Byte-Offsets relativ zum Frame), lame (null oder Felder)
     */
    private function kopfFrameLesen(int $start, array $kopf): ?array
    {
        $frame = $this->lesenBei($start, $kopf['laenge']);
        $x = 4 + $kopf['seiteninfo'];
        $art = substr($frame, $x, 4);
        if ($art === 'Xing' || $art === 'Info') {
            $flags = unpack('N', substr($frame, $x + 4, 4))[1];
            $p = $x + 8;
            $felder = [];
            foreach (['frames' => 1, 'bytes' => 2, 'toc' => 4, 'qualitaet' => 8] as $name => $bit) {
                if (($flags & $bit) !== 0) {
                    $felder[$name] = $p;
                    $p += $name === 'toc' ? 100 : 4;
                }
            }

            $lame = null;
            $kennung = substr($frame, $p, 4);
            if (strlen($frame) >= $p + 36 && in_array($kennung, ['LAME', 'Lavc', 'Lavf', 'L3.9', 'GOGO'], true)) {
                $d = substr($frame, $p + 21, 3);
                $lame = [
                    'offset'  => $p,
                    'delay'   => (ord($d[0]) << 4) | (ord($d[1]) >> 4),
                    'padding' => ((ord($d[1]) & 0x0F) << 8) | ord($d[2]),
                ];
            }

            return [
                'offset' => $start,
                'laenge' => $kopf['laenge'],
                'art'    => $art,
                'flags'  => $flags,
                'felder' => $felder,
                'lame'   => $lame,
                'bytes'  => $frame,
            ];
        }

        // Fraunhofer-VBRI steht immer 32 Bytes nach dem Kopf; wir ersetzen ihn durch einen Xing-Frame
        if (substr($frame, 36, 4) === 'VBRI') {
            return [
                'offset' => $start,
                'laenge' => $kopf['laenge'],
                'art'    => 'VBRI',
                'flags'  => 0,
                'felder' => [],
                'lame'   => null,
                'bytes'  => $frame,
            ];
        }

        return null;
    }

    private function id3v2RahmenMerken(int $pos, int $hauptversion, int $groesse): void
    {
        if ($hauptversion < 3 || $groesse > 64 * 1024 * 1024) {
            return;
        }

        $tag = $this->lesenBei($pos + 10, $groesse);
        $p = 0;
        while ($p + 10 <= strlen($tag)) {
            $id = substr($tag, $p, 4);
            if (! preg_match('/^[A-Z0-9]{4}$/', $id)) {
                break;
            }

            $g = substr($tag, $p + 4, 4);
            $laenge = $hauptversion === 4
                ? ((ord($g[0]) & 0x7F) << 21) | ((ord($g[1]) & 0x7F) << 14) | ((ord($g[2]) & 0x7F) << 7) | (ord($g[3]) & 0x7F)
                : unpack('N', $g)[1];
            $this->id3v2Rahmen[] = $id;
            $p += 10 + $laenge;
        }
    }
}
