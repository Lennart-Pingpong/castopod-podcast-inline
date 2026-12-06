<?php

declare(strict_types=1);

/**
 * castpod-patches: ffmpeg-Aufrufe für den Abspann (Lautheit messen, Abspann passend kodieren).
 *
 * 03.12.2026, Abspann-Patch T2. Entscheidung 2 (Redaktion): Der Abspann wird auf die Lautheit der
 * Folge gebracht. Gemessen wird EBU R128 integriert (ffmpeg ebur128). Die Verstärkung allein würde
 * beim Servus-KI-Abspann den True Peak über −1 dBTP heben (gemessen: −0,93 dBTP schon vor der
 * Anhebung), darum folgt ein Begrenzer bei vierfacher Abtastrate (nähert den True Peak an) mit
 * Laufzeitausgleich (latency=true, sonst verschiebt er den Abspann um die Attack-Zeit). Das Ergebnis
 * wird nach dem Kodieren noch einmal gemessen; passt es nicht, wird nachgeregelt, und nach vier
 * Versuchen ist es ein Fehler statt eines zu lauten oder zu leisen Abspanns.
 *
 * Jeder Aufruf läuft unter `timeout` (Kritik-Lehre 22.09.2026: ein hängendes ffmpeg rechnete Stunden).
 */

namespace Modules\Abspann\Bau;

use RuntimeException;

final class Klang
{
    /** Obergrenze True Peak des fertigen Abspanns (Auftrag T2: ≤ −1 dBTP) */
    public const TP_GRENZE = -1.0;

    /** Begrenzer-Ziel vor dem Kodieren; der MP3-Encoder legt meist ein paar Zehntel dB drauf */
    private const TP_BEGRENZER = -1.5;

    /**
     * So nah muss der kodierte Abspann an der Folgen-Lautheit liegen (Auftrag: ±1 LU, wir halten enger).
     * 03.12.2026: mit 0,5 blieb der Servus-KI-Abspann bei −15,0 gegen −14,5 LUFS stehen, weil der
     * Begrenzer rund 0,3–0,5 LU kostet; mit 0,3 regelt der zweite Versuch nach.
     */
    public const LU_TOLERANZ = 0.3;

    public function __construct(
        private readonly int $zeitlimit = 900,
        private readonly string $ffmpeg = 'ffmpeg',
    ) {
    }

    /**
     * Lautheit (LUFS, integriert) und True Peak (dBTP) der ersten Audiospur.
     *
     * @return array{i: float, tp: float}
     */
    public function lautheit(string $pfad): array
    {
        $aus = $this->ffmpeg(['-i', $pfad, '-map', '0:a:0', '-af', 'ebur128=peak=true', '-f', 'null', '-']);
        // Zusammenfassung am Ende: „I: -14.5 LUFS“ und „Peak: 0.3 dBFS“ (bei peak=true der True Peak)
        $pos = strrpos($aus, 'Summary:');
        $teil = $pos === false ? '' : substr($aus, $pos);
        if (! preg_match('/\bI:\s+(-?[\d.]+|-inf)\s+LUFS/', $teil, $i) || ! preg_match('/Peak:\s+(-?[\d.]+|-inf)\s+dBFS/', $teil, $tp)) {
            throw new RuntimeException('Lautheit nicht messbar: ' . $this->ende($aus));
        }

        if ($i[1] === '-inf' || (float) $i[1] < -70) {
            throw new RuntimeException('Die Folge ist zu leise, um ihre Lautheit zu messen.');
        }

        return ['i' => (float) $i[1], 'tp' => $tp[1] === '-inf' ? -INF : (float) $tp[1]];
    }

    /**
     * Kodiert den Abspann im Format der Folge (Abtastrate, Kanäle, CBR mit derselben Bitrate bzw.
     * VBR) und auf die Lautheit $zielI.
     *
     * @return array{i: float, tp: float, verstaerkung: float, begrenzer: float, versuche: int, quelle_i: float}
     */
    public function abspannKodieren(string $quelle, string $ziel, Mp3Datei $folge, float $zielI): array
    {
        $quelleL = $this->lautheit($quelle);
        $verstaerkung = $zielI - $quelleL['i'];
        $begrenzer = self::TP_BEGRENZER;
        // 04.12.2026, Kritik T2 B1: -reservoir 0, damit der zweite Frame ohne den ersten dekodierbar ist
        // (siehe ersterFrameWeg)
        $format = ['-ar', (string) $folge->abtastrate, '-ac', (string) $folge->kanaele, '-c:a', 'libmp3lame', '-reservoir', '0'];
        if ($folge->istCbr()) {
            $format = [...$format, '-b:a', $folge->bitrate() . 'k'];
        } else {
            // VBR-Folge: VBR-Abspann; V2 ist LAMEs Standard für Sprache in guter Qualität
            $format = [...$format, '-q:a', '2'];
        }

        for ($versuch = 1; $versuch <= 4; $versuch++) {
            $filter = sprintf(
                'aresample=%d,adelay=%dS:all=1,volume=%.2fdB,aresample=%d,alimiter=limit=%.4f:level=false:latency=true:attack=5:release=50,aresample=%d',
                $folge->abtastrate,
                self::VORLAUF,
                $verstaerkung,
                $folge->abtastrate * 4,
                10 ** ($begrenzer / 20),
                $folge->abtastrate,
            );
            $this->ffmpeg(['-y', '-i', $quelle, '-map', '0:a:0', '-af', $filter, ...$format,
                '-map_metadata', '-1', '-id3v2_version', '0', '-write_id3v1', '0', '-write_xing', '1', '-f', 'mp3', $ziel]);
            $l = $this->lautheit($ziel);
            $tpOk = $l['tp'] <= self::TP_GRENZE;
            $iOk = abs($l['i'] - $zielI) <= self::LU_TOLERANZ;
            if ($tpOk && $iOk) {
                self::ersterFrameWeg($ziel);

                return ['i' => $l['i'], 'tp' => $l['tp'], 'verstaerkung' => $verstaerkung, 'begrenzer' => $begrenzer,
                    'versuche' => $versuch, 'quelle_i' => $quelleL['i']];
            }

            if (! $tpOk) {
                $begrenzer -= $l['tp'] - self::TP_GRENZE + 0.3;
            }

            if (! $iOk) {
                $verstaerkung += $zielI - $l['i'];
            }
        }

        throw new RuntimeException(sprintf(
            'Abspann lässt sich nicht auf %.1f LUFS bei höchstens %.1f dBTP bringen (zuletzt %.1f LUFS, %.1f dBTP).',
            $zielI, self::TP_GRENZE, $l['i'], $l['tp']
        ));
    }

    /**
     * Encoder-Delay 576 Samples, in denen der Abspann vorn Stille bekommt (adelay); der erste Frame (1152
     * Samples: 576 Delay + 529 Decoder-Delay + 47 der Stille) enthält damit nur Stille und fällt weg. An der
     * Naht bleiben so 529 statt 1105 Samples des Abspanns übrig – die Lücke wird 13,1 ms kürzer, ohne die
     * Folge anzufassen. 04.12.2026, Kritik T2 B1 (gemessen 47,3 → 34,3 ms an Folge 16).
     * Das LAME-Padding im Kopf-Frame bleibt richtig: Es betrifft nur das Ende, und das ändert sich nicht.
     */
    public const VORLAUF = 576;

    public static function ersterFrameWeg(string $pfad): void
    {
        $d = new Mp3Datei($pfad);
        if ($d->kopfFrame === null || count($d->frames) < 2) {
            throw new RuntimeException('Kodierter Abspann ohne Kopf-Frame oder zu kurz – erster Frame nicht entfernbar.');
        }

        $alles = file_get_contents($pfad);
        $neu = substr($alles, 0, $d->frames[0]) . substr($alles, $d->frames[1]);
        if (file_put_contents($pfad, $neu) !== strlen($neu)) {
            throw new RuntimeException('Kodierter Abspann ließ sich nicht schreiben.');
        }
    }

    /** ab dieser Korrelation gilt der Abspann als schon in der Datei (gemessen 05.12.2026: fremdes Material ≤ 0,08, eingebaut ≥ 0,86) */
    public const SCHON_DRIN_AB = 0.5;

    /**
     * Wie stark gleicht das Ende der Folge dem Abspann? (Runde 5, 05.12.2026: „bescheuert wäre, wenn wir mit zwei
     * Abspännen hintereinander enden“.) Normierte Kreuzkorrelation der Wellenform (Mono, 4 kHz) zwischen einem 4-s-Stück
     * aus der Mitte des Abspanns und den letzten drei Minuten der Folge. Die Lage sucht erst die Lautstärke-Hüllkurve
     * (10-ms-Schritte, billig, aber allein nicht trennscharf), dann die Wellenform um die besten Hüllkurven-Lagen.
     * Dieselbe Aufnahme liegt nahe 1, auch leiser oder neu kodiert; fremdes Material nahe 0.
     */
    public function abspannAmEnde(string $folge, string $abspann, string $arbeit): float
    {
        $a = $this->pcm($abspann, [], $arbeit);
        $stueck = 4 * self::RATE;
        if (count($a) < $stueck + 2 * self::RATE) {
            return 0.0;
        }

        $f = $this->pcm($folge, ['-sseof', '-' . self::SUCHFENSTER_S], $arbeit);
        $start = intdiv(count($a) - $stueck, 2);
        $probe = array_slice($a, $start, $stueck);
        $hp = self::huelle($probe);
        $hf = self::huelle($f);
        $lagen = [];
        for ($l = 0; $l + count($hp) <= count($hf); $l++) {
            $lagen[$l] = self::korrelation($hp, array_slice($hf, $l, count($hp)));
        }

        arsort($lagen);
        $beste = 0.0;
        foreach (array_slice(array_keys($lagen), 0, 5) as $l) {
            for ($v = $l * self::SCHRITT - self::SCHRITT; $v <= $l * self::SCHRITT + self::SCHRITT; $v++) {
                if ($v >= 0 && $v + $stueck <= count($f)) {
                    $beste = max($beste, self::korrelation($probe, array_slice($f, $v, $stueck)));
                }
            }
        }

        return $beste;
    }

    private const RATE = 4000;

    /** so weit vor dem Dateiende wird gesucht: auch Nachspann, Outtakes oder Bonus hinter einem eingebauten Abspann */
    private const SUCHFENSTER_S = 180;

    private const SCHRITT = 40;

    /** @return list<int> Mono-Samples, 4 kHz */
    private function pcm(string $pfad, array $vorne, string $arbeit): array
    {
        $roh = $arbeit . '/pcm-' . bin2hex(random_bytes(4)) . '.raw';
        $this->ffmpeg([...$vorne, '-i', $pfad, '-map', '0:a:0', '-ac', '1', '-ar', (string) self::RATE, '-f', 's16le', '-y', $roh]);
        $werte = array_values(unpack('s*', (string) file_get_contents($roh)) ?: []);
        @unlink($roh);

        return $werte;
    }

    /** @return list<float> Pegel in dB je 10 ms */
    private static function huelle(array $x): array
    {
        $aus = [];
        foreach (array_chunk($x, self::SCHRITT) as $block) {
            $e = 0.0;
            foreach ($block as $v) {
                $e += $v * $v;
            }

            $aus[] = 10 * log10($e / count($block) + 1.0);
        }

        return $aus;
    }

    /** Pearson-Korrelation zweier gleich langer Reihen */
    private static function korrelation(array $x, array $y): float
    {
        $n = count($x);
        $mx = array_sum($x) / $n;
        $my = array_sum($y) / $n;
        $sxy = $sxx = $syy = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $dx = $x[$i] - $mx;
            $dy = $y[$i] - $my;
            $sxy += $dx * $dy;
            $sxx += $dx * $dx;
            $syy += $dy * $dy;
        }

        return $sxx > 0 && $syy > 0 ? $sxy / sqrt($sxx * $syy) : 0.0;
    }

    /** @param list<string> $argumente */
    private function ffmpeg(array $argumente): string
    {
        $befehl = 'timeout ' . $this->zeitlimit . ' ' . escapeshellarg($this->ffmpeg) . ' -nostdin -hide_banner -nostats '
            . implode(' ', array_map('escapeshellarg', $argumente)) . ' 2>&1';
        exec($befehl, $zeilen, $rc);
        $aus = implode("\n", $zeilen);
        if ($rc === 124) {
            throw new RuntimeException("ffmpeg nach {$this->zeitlimit} s abgebrochen.");
        }

        if ($rc !== 0) {
            throw new RuntimeException("ffmpeg Exit {$rc}: " . $this->ende($aus));
        }

        return $aus;
    }

    private function ende(string $aus): string
    {
        return trim(mb_substr($aus, -400));
    }
}
