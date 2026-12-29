<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Zeichenwerkzeuge für Ausweiskarten. Jede Kartenseite ist ein SVG in Millimetern (ID-1: 85,6 × 54 mm, hochkant 54 × 85,6,
 * Reisepass 125 × 88); Fotos, Unterschriften, Logos und QR-Code liegen als HTML darüber, damit „Als Bild speichern“
 * und die drehbare Karte im Spiel sie mitnehmen. Die Sicherheitsmerkmale (Guillochen, Rosetten, Mikroschrift, Hologramm)
 * sind reine Spielgrafik des fiktiven Staats San Andreas.
 */
final class IdCard
{
    private string $svg = '';
    private string $defs = '';
    private string $html = '';
    public string $uid;
    public float $y = 0;

    public function __construct(public float $w = 85.6, public float $h = 54.0, private string $seed = 'x')
    {
        $this->uid = 'c' . substr(md5($seed . $w . random_int(0, PHP_INT_MAX)), 0, 7);
    }

    // ------------------------------------------------------------ Grundformen

    public function raw(string $svg): self
    {
        $this->svg .= $svg;
        return $this;
    }

    public function def(string $svg): self
    {
        $this->defs .= $svg;
        return $this;
    }

    public function html(string $html): self
    {
        $this->html .= $html;
        return $this;
    }

    public function rect(float $x, float $y, float $w, float $h, string $fill, float $r = 0, string $more = ''): self
    {
        return $this->raw("<rect x=\"$x\" y=\"$y\" width=\"$w\" height=\"$h\" rx=\"$r\" fill=\"$fill\" $more/>");
    }

    /** Verlauf; gibt die Füllung zurück. $stops: [Position 0–1 => Farbe]. */
    public function gradient(string $id, array $stops, float $x2 = 1, float $y2 = 1): string
    {
        $s = '';
        foreach ($stops as [$o, $c, $a]) {
            $s .= "<stop offset=\"$o\" stop-color=\"$c\" stop-opacity=\"$a\"/>";
        }
        $this->defs .= "<linearGradient id=\"{$this->uid}$id\" x1=\"0\" y1=\"0\" x2=\"$x2\" y2=\"$y2\">$s</linearGradient>";
        return "url(#{$this->uid}$id)";
    }

    /** Ungefähre Textbreite (Arial) in Vielfachen der Schriftgröße. */
    public static function measure(string $t, bool $bold = false): float
    {
        $w = 0.0;
        foreach (mb_str_split($t) as $c) {
            $w += match (true) {
                str_contains("iljI.,:;'|!", $c) => .25, str_contains('ft()[]/- r', $c) => .33, str_contains('mM', $c) => .84, str_contains('wW', $c) => .86,
                $c >= '0' && $c <= '9' => .556, mb_strtoupper($c) === $c => .69, default => .54,
            };
        }
        return $w * ($bold ? 1.06 : 1);
    }

    private static function width(string $t, float $size, array $o): float
    {
        return (($o['f'] ?? '') === 'mono' ? mb_strlen($t) * .602 : self::measure($t, !empty($o['b'])) * (($o['f'] ?? '') === 'serif' ? .97 : 1)) * $size;
    }

    /** Text. Optionen: b fett, c Farbe, a Ausrichtung, w Höchstbreite (wird verkleinert), f Schrift, ls Laufweite, o Deckkraft, x weitere Attribute. */
    public function text(float $x, float $y, string $t, float $size, array $o = []): self
    {
        if (trim($t) === '') {
            return $this;
        }
        if (isset($o['w'])) {
            $need = function (string $x) use (&$size, $o): float {
                return self::width($x, $size, $o) + ($o['ls'] ?? 0) * mb_strlen($x);
            };
            if ($need($t) > $o['w']) {
                $size *= max(.55, $o['w'] / $need($t)); // erst verkleinern, dann kürzen
                while (mb_strlen($t) > 2 && $need($t) > $o['w'] * 1.02) {
                    $t = rtrim(mb_substr($t, 0, -2), ' ,.-…') . '…';
                }
            }
        }
        $font = ['mono' => "'Courier New',Courier,'Liberation Mono',monospace", 'serif' => "Georgia,'Times New Roman','Liberation Serif',serif"][$o['f'] ?? ''] ?? "Arial,Helvetica,'Liberation Sans',sans-serif";
        return $this->raw('<text x="' . round($x, 2) . '" y="' . round($y, 2) . '" font-family="' . $font . '" font-size="' . round($size, 2) . '"' . (!empty($o['b']) ? ' font-weight="700"' : '')
            . ' fill="' . ($o['c'] ?? '#141a22') . '"' . (isset($o['a']) ? ' text-anchor="' . $o['a'] . '"' : '') . (isset($o['ls']) ? ' letter-spacing="' . $o['ls'] . '"' : '')
            . (isset($o['o']) ? ' opacity="' . $o['o'] . '"' : '') . ' ' . ($o['x'] ?? '') . '>' . e($t) . '</text>');
    }

    /** Text mit Umbruch; $this->y ist danach die Position unter dem Text. */
    public function para(float $x, float $y, string $t, float $size, float $w, array $o = [], int $max = 6): self
    {
        $lines = [];
        foreach (explode("\n", str_replace("\r", '', $t)) as $p) {
            $l = '';
            foreach (preg_split('/\s+/', trim($p)) as $word) {
                if ($l !== '' && self::width("$l $word", $size, $o) > $w) {
                    $lines[] = $l;
                    $l = $word;
                } else {
                    $l = trim("$l $word");
                }
            }
            $lines[] = $l;
        }
        foreach (array_slice($lines, 0, $max) as $l) {
            $this->text($x, $y, $l, $size, $o + ['w' => $w]);
            $y += $size * 1.22;
        }
        $this->y = $y;
        return $this;
    }

    /** Datenfeld: kleine Beschriftung (mit Feldnummer), darunter der Wert. Leere Werte entfallen. */
    public function field(float $x, float $y, string $no, string $label, string $value, array $o = []): self
    {
        if (trim($value) === '') {
            return $this;
        }
        $s = $o['s'] ?? 2.2;
        $lab = $o['l'] ?? 1.2;
        $this->text($x, $y, trim($no . ' ' . $label), $lab, ['c' => $o['lc'] ?? '#3c5877', 'w' => $o['w'] ?? 40]);
        return $this->text($x, $y + $s * .98, $value, $s, ['b' => $o['b'] ?? true, 'c' => $o['c'] ?? '#141a22', 'w' => $o['w'] ?? 40, 'f' => $o['f'] ?? '']);
    }

    // ------------------------------------------------------ Sicherheitsuntergrund

    /** Wellen-Guilloche: eng geführte, sich überlagernde Linienbündel. */
    public function waves(string $c1, string $c2, float $opacity = .5, float $y0 = 0, ?float $y1 = null): self
    {
        $y1 ??= $this->h;
        $r = hexdec(substr(md5($this->seed . $c1), 0, 4)) / 65535 * 6.28;
        foreach ([[$c1, 1.0, .13], [$c2, 1.7, .21]] as $n => [$col, $f, $k]) {
            $d = '';
            for ($i = 0; $i < 17; $i++) {
                $p = '';
                for ($x = -1; $x <= $this->w + 1.5; $x += 1.5) {
                    $m = ($y0 + $y1) / 2 + ($n ? 3 : -3);
                    $amp = ($y1 - $y0) * (.19 + .15 * sin($x * .055 * $f + $r + $n));
                    $y = $m + $amp * sin($x * $k + $r) + ($i - 8) * (.75 + .5 * cos($x * .09 * $f + $n + $r));
                    $p .= ($p === '' ? 'M' : 'L') . round($x, 1) . ' ' . round($y, 2);
                }
                $d .= $p;
            }
            $this->svg .= "<path d=\"$d\" fill=\"none\" stroke=\"$col\" stroke-width=\".07\" opacity=\"$opacity\"/>";
        }
        return $this;
    }

    /** Rosette aus gedrehten Ellipsen (klassisches Guillochenmuster). */
    public function rosette(float $cx, float $cy, float $r, string $col, float $opacity = .5, int $n = 30): self
    {
        $s = '';
        for ($i = 0; $i < $n; $i++) {
            $a = round(180 / $n * $i, 2);
            $s .= "<ellipse rx=\"$r\" ry=\"" . round($r * .38, 2) . "\" transform=\"rotate($a)\"/>";
            $s .= $i % 2 ? '<ellipse rx="' . round($r * .62, 2) . '" ry="' . round($r * .2, 2) . "\" transform=\"rotate($a)\"/>" : '';
        }
        return $this->raw("<g transform=\"translate($cx $cy)\" fill=\"none\" stroke=\"$col\" stroke-width=\".06\" opacity=\"$opacity\">$s<circle r=\"" . round($r * 1.03, 2) . '"/><circle r="' . round($r * .4, 2) . '"/></g>');
    }

    /** Zeile Mikroschrift. */
    public function micro(float $x, float $y, float $w, string $t, string $col, float $size = .55): self
    {
        $n = (int) ceil($w / max(.1, self::measure($t . ' ') * $size));
        $id = $this->uid . 'm' . substr(md5("$x$y"), 0, 4);
        $this->defs .= "<clipPath id=\"$id\"><rect x=\"$x\" y=\"" . ($y - 1) . "\" width=\"$w\" height=\"2\"/></clipPath>";
        return $this->raw("<g clip-path=\"url(#$id)\">")->text($x, $y, str_repeat($t . ' ', min(60, $n)), $size, ['c' => $col])->raw('</g>');
    }

    /** Landschaft von San Andreas: Sonne, Bergketten, Skyline und Palmen als zarter Unterdruck. */
    public function scene(string $sky, string $mount, string $city, float $o = .3): self
    {
        $w = $this->w;
        $h = $this->h;
        $this->raw("<g opacity=\"$o\">");
        $sun = '';
        for ($i = 0; $i < 28; $i++) {
            $sun .= '<path d="M0 0L60 -1.1L60 1.1Z" transform="rotate(' . round(360 / 28 * $i, 1) . ')"/>';
        }
        $this->raw('<g transform="translate(' . $w * .68 . ' ' . $h * .56 . ")\" fill=\"$sky\" opacity=\".35\">$sun</g><circle cx=\"" . $w * .68 . '" cy="' . $h * .56 . "\" r=\"8.5\" fill=\"$sky\"/>");
        foreach ([[.60, .23, .45, 3], [.70, .16, .7, 11]] as [$b, $a, $op, $seed]) {
            $p = "M0 $h";
            for ($i = 0; $i <= 14; $i++) {
                $p .= 'L' . round($w / 14 * $i, 1) . ' ' . round($h * ($b - $a * abs(sin($i * 1.9 + $seed)) * ($i % 2 ? 1 : .45)), 1);
            }
            $this->raw("<path d=\"{$p}L$w {$h}Z\" fill=\"$mount\" opacity=\"$op\"/>");
        }
        $b = '';
        for ($i = 0, $x = $w * .30; $x < $w * .98; $i++) {
            $bw = 1.4 + (($i * 7) % 5) * .45;
            $bh = 4 + (($i * 13) % 9) * 1.25 + ($i === 9 ? 6 : 0);
            $b .= 'M' . round($x, 1) . ' ' . round($h * .88, 1) . 'v-' . round($bh, 1) . ($i % 3 ? 'h' : "l" . round($bw / 2, 2) . ' -1l' . round($bw / 2, 2) . ' 1h') . ($i % 3 ? round($bw, 1) : 0) . 'v' . round($bh, 1) . 'Z';
            $x += $bw + .35;
        }
        $this->raw("<path d=\"$b\" fill=\"$city\" opacity=\".8\"/><path d=\"M0 " . $h * .86 . 'Q' . $w * .4 . ' ' . $h * .8 . " $w " . $h * .87 . "V{$h}H0Z\" fill=\"$city\" opacity=\".55\"/>");
        foreach ([[.36, 1.0], [.93, 1.25], [.87, .8]] as [$px, $s]) {
            $f = '';
            foreach ([-165, -140, -105, -75, -40, -15] as $a) {
                $f .= "<path d=\"M0 0Q3 -1.6 6 1.2Q3 -.4 0 0Z\" transform=\"rotate(" . ($a + 20) . ")\"/>";
            }
            $this->raw('<g transform="translate(' . round($w * $px, 1) . ' ' . round($h * .88 - 13 * $s, 1) . ") scale($s)\" fill=\"$city\"><path d=\"M-.25 0Q.9 6 .1 13H1Q1.5 6 .35 0Z\"/>$f</g>");
        }
        return $this->raw('</g>');
    }

    /** Staatssiegel (Stern über Bergen, umlaufende Schrift). */
    public function seal(float $cx, float $cy, float $r, string $col, float $o = 1, string $ring = ''): self
    {
        $ring = $ring !== '' ? $ring : mb_strtoupper(dt('Staat San Andreas')) . ' ★ ' . mb_strtoupper(dt('Amtlicher Ausweis')) . ' ★ ';
        $id = $this->uid . 's' . substr(md5("$cx$cy$r"), 0, 4);
        $tr = $r * .8;
        $this->defs .= "<path id=\"$id\" d=\"M" . -$tr . ' 0A' . "$tr $tr 0 1 1 $tr 0A$tr $tr 0 1 1 " . -$tr . ' 0"/>';
        $star = self::star(0, -$r * .18, $r * .3, $r * .12);
        $beads = '';
        for ($i = 0; $i < 48; $i++) {
            $beads .= '<circle cx="' . round($r * .97 * cos($i * M_PI / 24), 2) . '" cy="' . round($r * .97 * sin($i * M_PI / 24), 2) . '" r="' . round($r * .02, 3) . '"/>';
        }
        $len = round(2 * M_PI * $tr * .985, 2);
        return $this->raw("<g transform=\"translate($cx $cy)\" fill=\"$col\" opacity=\"$o\"><g fill=\"none\" stroke=\"$col\"><circle r=\"$r\" stroke-width=\"" . round($r * .03, 3) . '"/><circle r="' . round($r * .7, 2) . '" stroke-width="' . round($r * .025, 3) . "\"/></g>$beads"
            . "<path d=\"$star\"/><path d=\"M" . -$r * .58 . ' ' . $r * .34 . 'L' . -$r * .26 . ' ' . $r * .02 . 'L' . -$r * .06 . ' ' . $r * .22 . 'L' . $r * .2 . ' ' . -$r * .04 . 'L' . $r * .58 . ' ' . $r * .34 . 'A' . $r * .67 . ' ' . $r * .67 . ' 0 0 1 ' . -$r * .58 . ' ' . $r * .34 . "Z\" opacity=\".85\"/>"
            // Ringtext nie mit Verlauf füllen: PDF-Ausgaben zeichnen ★ sonst als Quadrat
            . "<text font-family=\"Arial,sans-serif\" font-weight=\"700\" fill=\"" . (str_starts_with($col, 'url') ? '#e3bf62' : $col) . '" font-size="' . round($r * .15, 2) . "\"><textPath href=\"#$id\" textLength=\"$len\" lengthAdjust=\"spacing\">" . e($ring) . '</textPath></text></g>');
    }

    public static function star(float $cx, float $cy, float $R, float $r, int $n = 5): string
    {
        $p = '';
        for ($i = 0; $i < $n * 2; $i++) {
            $a = -M_PI / 2 + $i * M_PI / $n;
            $q = $i % 2 ? $r : $R;
            $p .= ($i ? 'L' : 'M') . round($cx + $q * cos($a), 3) . ' ' . round($cy + $q * sin($a), 3);
        }
        return $p . 'Z';
    }

    /** Hologramm-Folie: irisierendes Muster aus Sternen und Linien. */
    public function holo(float $cx, float $cy, float $r, float $o = .55): self
    {
        $f = $this->gradient('h' . (int) ($cx * 10), [[0, '#ff5fa2', .9], [.18, '#ffb84d', .9], [.36, '#f6f36b', .85], [.52, '#5fe08f', .9], [.7, '#4fb8ff', .9], [.86, '#a778ff', .9], [1, '#ff5fa2', .9]]);
        $s = '';
        for ($i = 0; $i < 24; $i++) {
            $s .= '<path d="M0 0L' . $r . ' ' . round($r * .05, 2) . 'V' . round(-$r * .05, 2) . 'Z" transform="rotate(' . $i * 15 . ')"/>';
        }
        for ($i = 0; $i < 12; $i++) {
            $s .= '<path d="' . self::star(round($r * .72 * cos($i * M_PI / 6), 2), round($r * .72 * sin($i * M_PI / 6), 2), $r * .11, $r * .045) . '"/>';
        }
        return $this->raw("<g class=\"idc-holo\" transform=\"translate($cx $cy)\" fill=\"$f\" opacity=\"$o\"><circle r=\"$r\" opacity=\".28\"/><g opacity=\".55\">$s</g><circle r=\"" . $r * .5 . '" fill="none" stroke="#fff" stroke-width=".15"/><path d="' . self::star(0, 0, $r * .42, $r * .17) . '" opacity=".95"/></g>');
    }

    /** Glanz der Laminierung und Kartenkante (immer zuletzt). */
    private function finish(): void
    {
        $g = $this->gradient('gl', [[0, '#ffffff', .16], [.28, '#ffffff', .02], [.5, '#ffffff', .1], [.62, '#ffffff', 0], [1, '#000000', .06]]);
        $r = $this->w > 100 ? 2.2 : 3.18;
        $this->raw("<rect width=\"{$this->w}\" height=\"{$this->h}\" fill=\"$g\"/><rect x=\".12\" y=\".12\" width=\"" . ($this->w - .24) . '" height="' . ($this->h - .24) . "\" rx=\"$r\" fill=\"none\" stroke=\"#000\" stroke-opacity=\".22\" stroke-width=\".2\"/>");
    }

    // --------------------------------------------------------- Maschinenlesbares

    /** 2D-Barcode im PDF417-Aussehen (Zierelement, nicht lesbar – dafür gibt es den QR-Code). */
    public function pdf417(float $x, float $y, float $w, float $h, string $data, int $rows = 16, int $cols = 9): self
    {
        $mod = 17 * ($cols + 2) + 17 + 18;
        $u = $w / $mod;
        $rh = $h / $rows;
        $d = '';
        $bar = function (float $m, float $len, float $yy, float $hh) use (&$d, $x, $u) {
            $d .= 'M' . round($x + $m * $u, 3) . ' ' . round($yy, 3) . 'h' . round($len * $u, 3) . 'v' . round($hh, 3) . 'h-' . round($len * $u, 3) . 'z';
        };
        foreach ([[0, 8], [9, 1], [11, 1], [13, 1]] as [$m, $l]) {
            $bar($m, $l, $y, $h);
        }
        foreach ([[0, 7], [8, 1], [10, 1], [12, 1], [16, 1]] as [$m, $l]) {
            $bar($mod - 18 + $m, $l, $y, $h);
        }
        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols + 2; $c++) {
                $hx = hash('crc32b', $data . '|' . $r . '|' . ($c === 0 || $c === $cols + 1 ? intdiv($r, 3) : $c . $r));
                $rest = 17;
                $m = 17 + $c * 17;
                for ($i = 0; $i < 8; $i++) {
                    $l = $i === 7 ? $rest : min(1 + hexdec($hx[$i]) % 4, $rest - (7 - $i));
                    if ($i % 2 === 0) {
                        $bar($m, $l, $y + $r * $rh, $rh);
                    }
                    $m += $l;
                    $rest -= $l;
                }
            }
        }
        return $this->raw("<path d=\"$d\" fill=\"#111\"/>");
    }

    public function barcode(float $x, float $y, float $w, float $h, string $data): self
    {
        $svg = barcode_svg($data, 30);
        return $this->html('<div class="idc-bc" style="' . $this->box($x, $y, $w, $h) . '">' . $svg . '</div>');
    }

    /** Prüfziffer nach ICAO 9303. */
    public static function mrzCheck(string $s): string
    {
        $sum = 0;
        foreach (str_split($s) as $i => $c) {
            $sum += ($c === '<' ? 0 : (ctype_digit($c) ? (int) $c : ord($c) - 55)) * [7, 3, 1][$i % 3];
        }
        return (string) ($sum % 10);
    }

    public static function mrzText(string $s, int $len = 0): string
    {
        $s = strtr(mb_strtoupper($s), ['Ä' => 'AE', 'Ö' => 'OE', 'Ü' => 'UE', 'ß' => 'SS', 'ẞ' => 'SS']);
        $s = preg_replace('/[^A-Z0-9<]/', '<', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s);
        return $len ? substr(str_pad($s, $len, '<'), 0, $len) : $s;
    }

    public function mrz(float $x, float $y, float $w, array $lines, float $size): self
    {
        foreach ($lines as $i => $l) {
            $this->raw('<text x="' . $x . '" y="' . round($y + $i * $size * 1.22, 2) . '" font-family="\'OCR-B\',\'Courier New\',\'Liberation Mono\',monospace" font-weight="700" font-size="' . $size . '" textLength="' . $w . '" lengthAdjust="spacingAndGlyphs" fill="#151515" xml:space="preserve">' . e($l) . '</text>');
        }
        return $this;
    }

    /** Kontaktchip. */
    public function chip(float $x, float $y, float $s = 1): self
    {
        $g = $this->gradient('ch', [[0, '#f7e7a6', 1], [.4, '#c99a36', 1], [.6, '#f3dc8a', 1], [1, '#a97a22', 1]]);
        return $this->raw("<g transform=\"translate($x $y) scale($s)\"><rect width=\"12.4\" height=\"10.2\" rx=\"1.6\" fill=\"$g\" stroke=\"#7d5b16\" stroke-width=\".15\"/><g fill=\"none\" stroke=\"#6d4e10\" stroke-width=\".22\"><path d=\"M0 3.3H4.1M0 6.9H4.1M8.3 3.3H12.4M8.3 6.9H12.4M4.1 0V10.2M8.3 0V10.2\"/><rect x=\"4.1\" y=\"2.6\" width=\"4.2\" height=\"5\" rx=\".8\" fill=\"$g\"/></g></g>");
    }

    // --------------------------------------------------------- Ebenen aus HTML

    private function box(float $x, float $y, float $w, float $h): string
    {
        return "left:{$x}mm;top:{$y}mm;width:{$w}mm;height:{$h}mm";
    }

    /** Lichtbild; ohne Foto Initialen. $cls: '' | 'ghost' | 'gray' */
    public function photo(float $x, float $y, float $w, float $h, string $src, string $initials, string $cls = ''): self
    {
        $in = $src !== '' ? '<img src="' . e($src) . '" alt="" referrerpolicy="no-referrer">'
            : '<svg viewBox="0 0 60 78"><rect width="60" height="78" fill="#c3cfda"/><circle cx="30" cy="30" r="13" fill="#8fa1b2"/><path d="M6 78C6 58 16 49 30 49S54 58 54 78Z" fill="#8fa1b2"/>' . ($cls === 'ghost' ? '' : '<text x="30" y="72" text-anchor="middle" font-family="Arial" font-weight="700" font-size="13" fill="#fff">' . e($initials) . '</text>') . '</svg>';
        return $this->html('<div class="idc-photo ' . $cls . '" style="' . $this->box($x, $y, $w, $h) . '">' . $in . '</div>');
    }

    public function qr(array $doc, float $x, float $y, float $s): self
    {
        return $this->rect($x - .5, $y - .5, $s + 1, $s + 1, '#fff', .4)->html('<div class="idc-qr" style="' . $this->box($x, $y, $s, $s) . '">' . qr_html($doc, 'qr') . '</div>');
    }

    /** Handschriftliche Unterschrift der Inhaberin / des Inhabers (Schreibschrift aus dem Namen). */
    public function holder(float $x, float $y, float $w, string $name, float $size = 4.6): self
    {
        $size = min($size, $w / max(1, mb_strlen($name) * .36));
        return $this->html('<span class="idc-hand" style="left:' . $x . 'mm;top:' . $y . 'mm;width:' . $w . 'mm;font-size:' . round($size, 2) . 'mm">' . e(str_replace(' ', "\u{00a0}", $name)) . '</span>');
    }

    /** Unterschrift der ausstellenden Person. */
    public function issuer(array $u, float $x, float $y, float $w, float $h): self
    {
        return $this->html('<div class="idc-sig" style="' . $this->box($x, $y, $w, $h) . '">' . signature_html($u, -2) . '</div>');
    }

    /** Dienstsiegel der ausstellenden Stelle (Einstellungen → Siegel; bei der Verwaltung deren eigenes). Mittelpunkt und Radius. */
    public function stamp(array $doc, float $cx, float $cy, float $r): self
    {
        return $this->html('<div class="idc-seal" style="' . $this->box($cx - $r, $cy - $r, 2 * $r, 2 * $r) . '">' . seal_svg($doc) . '</div>');
    }

    public function logo(float $x, float $y, float $s, string $style = ''): self
    {
        return $this->html('<div class="idc-logo" style="' . $this->box($x, $y, $s, $s) . ';' . $style . '">' . logo_html('') . '</div>');
    }

    public function render(string $side, string $cls, string $mark): string
    {
        $this->finish();
        $shape = $this->h > $this->w ? ' vert' : ($this->w > 100 ? ' pass' : '');
        return '<section class="paper idcard ' . $side . $shape . (doc_us() ? ' us' : '') . ' idc ' . $cls . '">' . $mark
            . '<svg class="idc-art" viewBox="0 0 ' . $this->w . ' ' . $this->h . '" width="' . $this->w . 'mm" height="' . $this->h . 'mm" xmlns="http://www.w3.org/2000/svg"><defs>' . $this->defs . '</defs>' . $this->svg . '</svg>'
            . $this->html . '</section>';
    }
}
