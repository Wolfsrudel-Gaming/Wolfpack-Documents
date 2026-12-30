<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * Zeichenwerkzeuge für Ausweiskarten. Jede Kartenseite ist ein SVG in Millimetern (ID-1: 85,6 × 54 mm, hochkant 54 × 85,6,
 * Reisepass 125 × 88); Fotos, Unterschriften, Logos und QR-Code liegen als HTML dazwischen, gezeichnet wird streng der Reihe
 * nach. Linienstich, Folien, Metall und Leder sind Bilder aus public/assets/img/card (Erzeugung: bin/cards). Alles ist reine
 * Spielgrafik des fiktiven Staats San Andreas.
 */
final class IdCard
{
    /** Zeichenbreiten der Kartenschrift in Hundertsteln (normal, fett); Reihenfolge wie CHARS. */
    private const CHARS = ' !"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~ÄÖÜäöüßéèçñ–…·’';
    private const W = [
        [23, 23, 29, 46, 46, 73, 55, 16, 27, 27, 32, 48, 23, 27, 23, 23, 46, 46, 46, 46, 46, 46, 46, 46, 46, 46, 23, 23, 48, 48, 48, 46, 83, 55, 55, 59, 59, 55, 50, 64, 59, 23, 41, 55, 46, 68, 59, 64, 55, 64, 59, 55, 50, 59, 55, 77, 55, 55, 50, 23, 23, 23, 38, 46, 27, 46, 46, 41, 46, 46, 23, 46, 46, 23, 18, 41, 18, 68, 46, 46, 46, 46, 27, 41, 23, 46, 41, 59, 41, 41, 41, 27, 21, 27, 48, 55, 64, 59, 46, 46, 46, 50, 46, 46, 41, 46, 46, 82, 23, 18],
        [23, 27, 39, 46, 46, 73, 59, 20, 27, 27, 32, 48, 23, 27, 23, 23, 46, 46, 46, 46, 46, 46, 46, 46, 46, 46, 27, 27, 48, 48, 48, 50, 80, 59, 59, 59, 59, 55, 50, 64, 59, 23, 46, 59, 50, 68, 59, 64, 55, 64, 59, 55, 50, 59, 55, 77, 55, 55, 50, 27, 23, 27, 48, 46, 27, 46, 50, 46, 50, 46, 27, 50, 50, 23, 23, 46, 23, 73, 50, 50, 50, 50, 32, 46, 27, 50, 46, 64, 46, 46, 41, 32, 23, 32, 48, 59, 64, 59, 46, 50, 50, 50, 46, 46, 46, 50, 46, 82, 23, 23],
    ];
    /** Die Kartenschrift läuft schmal und wird dafür etwas größer gesetzt. */
    private const SCALE = 1.1;
    private const FONTS = [
        '' => "'WP Card','Arial Narrow',Arial,'Liberation Sans Narrow',sans-serif", 'mono' => "'WP OCR','Courier New','Liberation Mono',monospace",
        'title' => "'WP Title',Georgia,'Times New Roman',serif", 'serif' => "Georgia,'Times New Roman','Liberation Serif',serif",
    ];

    private string $svg = '';
    /** Verläufe, Pfade und Filter nach Kennung; jede Ebene nimmt nur die benutzten mit. */
    private array $defs = [];
    private string $out = '';
    public string $uid;
    public float $y = 0;
    /** Oberfläche: pvc (Kunststoffkarte), paper (Passseite, Einband) oder leather (Lederetui). */
    public string $surface = 'pvc';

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

    /** Definition mit id-Attribut (Verlauf, Pfad, Filter, Zuschnitt). */
    public function def(string $svg): self
    {
        preg_match('/ id="([^"]+)"/', $svg, $m);
        $this->defs[$m[1]] = $svg;
        return $this;
    }

    public function html(string $html): self
    {
        $this->flush();
        $this->out .= $html;
        return $this;
    }

    /** Bisher Gezeichnetes als eigene Ebene ablegen, damit Folgendes darüber liegt. */
    private function flush(): void
    {
        if ($this->svg === '') {
            return;
        }
        $defs = implode('', array_filter($this->defs, fn($k) => str_contains($this->svg, '#' . $k), ARRAY_FILTER_USE_KEY));
        $this->out .= '<svg class="idc-art" viewBox="0 0 ' . $this->w . ' ' . $this->h . '" width="' . $this->w . 'mm" height="' . $this->h . 'mm" xmlns="http://www.w3.org/2000/svg">' . ($defs !== '' ? "<defs>$defs</defs>" : '') . $this->svg . '</svg>';
        $this->svg = '';
    }

    /** Bildfläche aus public/assets/img/card; ohne Maße über die ganze Karte. */
    public function image(string $name, ?float $x = null, float $y = 0, float $w = 0, float $h = 0, string $style = '', string $cls = ''): self
    {
        $box = $x === null ? $this->box(0, 0, $this->w, $this->h) : $this->box($x, $y, $w, $h);
        return $this->html('<img class="idc-img ' . $cls . '" src="assets/img/card/' . $name . '.webp?v=' . e(SAMS_VERSION) . '" alt="" style="' . $box . ($style !== '' ? ';' . $style : '') . '">');
    }

    /** Freie Sicherheitslinien (dark|light) über die Karte; hochkant wird ein passender Ausschnitt genommen. */
    public function lines(string $tone, float $opacity, bool $mirror = false): self
    {
        $m = $mirror ? ';transform:scaleX(-1)' : '';
        return $this->h > $this->w ? $this->image("lines_$tone", $this->w - $this->h * 1.585, 0, $this->h * 1.585, $this->h, "opacity:$opacity$m") : $this->image("lines_$tone", null, 0, 0, 0, "opacity:$opacity$m");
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
        $this->def("<linearGradient id=\"{$this->uid}$id\" x1=\"0\" y1=\"0\" x2=\"$x2\" y2=\"$y2\">$s</linearGradient>");
        return "url(#{$this->uid}$id)";
    }

    /** Textbreite der Kartenschrift in Vielfachen der Schriftgröße. */
    public static function measure(string $t, bool $bold = false): float
    {
        static $map = null;
        $map ??= array_flip(mb_str_split(self::CHARS));
        $w = 0;
        foreach (mb_str_split($t) as $c) {
            $w += isset($map[$c]) ? self::W[(int) $bold][$map[$c]] : (mb_strtoupper($c) === $c ? 62 : 50);
        }
        return $w / 100;
    }

    private static function width(string $t, float $size, array $o): float
    {
        return $size * match ($o['f'] ?? '') {
            'mono' => mb_strlen($t) * .602, 'title' => mb_strlen($t) * .70, 'serif' => self::measure($t, true) * 1.22, default => self::measure($t, !empty($o['b'])) * self::SCALE,
        };
    }

    /** Text. Optionen: b fett, c Farbe, a Ausrichtung, w Höchstbreite (wird verkleinert), f Schrift, ls Laufweite, o Deckkraft, r erhaben (Lasergravur), x weitere Attribute. */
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
        return $this->glyphs($x, $y, $t, $size, $o);
    }

    private function glyphs(float $x, float $y, string $t, float $size, array $o): self
    {
        $mono = ($o['f'] ?? '') === 'mono';
        $size *= ($o['f'] ?? '') === '' ? self::SCALE : 1;
        $one = fn(float $d, string $col, float $op) => '<text x="' . round($x + $d, 3) . '" y="' . round($y + $d, 3) . '" font-family="' . self::FONTS[$o['f'] ?? ''] . '" font-size="' . round($size, 2) . '"'
            . (!empty($o['b']) ? ($mono ? ' stroke="' . $col . '" stroke-width="' . round($size * .028, 3) . '"' : ' font-weight="700"') : '') . ' fill="' . $col . '"' . (isset($o['a']) ? ' text-anchor="' . $o['a'] . '"' : '')
            . (isset($o['ls']) ? ' letter-spacing="' . $o['ls'] . '"' : '') . ($op < 1 ? ' opacity="' . round($op, 2) . '"' : '') . ' ' . ($o['x'] ?? '') . '>' . e($t) . '</text>';
        $op = (float) ($o['o'] ?? 1);
        return $this->raw((empty($o['r']) ? '' : $one(-.07, '#fff', .85 * $op) . $one(.075, '#000', .28 * $op)) . $one(0, $o['c'] ?? '#141a22', $op));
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
        return $this->text($x, $y + $s * .98, $value, $s, ['b' => $o['b'] ?? true, 'c' => $o['c'] ?? '#141a22', 'w' => $o['w'] ?? 40, 'f' => $o['f'] ?? '', 'r' => $o['r'] ?? false]);
    }

    // ------------------------------------------------------ Sicherheitsuntergrund

    /** Zeile Mikroschrift. */
    public function micro(float $x, float $y, float $w, string $t, string $col, float $size = .55): self
    {
        $n = (int) ceil($w / max(.1, self::measure($t . ' ') * $size));
        $id = $this->uid . 'm' . substr(md5("$x$y"), 0, 4);
        $this->def("<clipPath id=\"$id\"><rect x=\"$x\" y=\"" . ($y - 1) . "\" width=\"$w\" height=\"2\"/></clipPath>");
        return $this->raw("<g clip-path=\"url(#$id)\">")->text($x, $y, str_repeat($t . ' ', min(60, $n)), $size, ['c' => $col])->raw('</g>');
    }

    /** Staatssiegel (Stern über Bergen, umlaufende Schrift). */
    public function seal(float $cx, float $cy, float $r, string $col, float $o = 1, string $ring = ''): self
    {
        $ring = $ring !== '' ? $ring : mb_strtoupper(dt('Staat San Andreas')) . ' ★ ' . mb_strtoupper(dt('Amtlicher Ausweis')) . ' ★ ';
        $id = $this->uid . 's' . substr(md5("$cx$cy$r"), 0, 4);
        $tr = $r * .8;
        $this->def("<path id=\"$id\" d=\"M" . -$tr . ' 0A' . "$tr $tr 0 1 1 $tr 0A$tr $tr 0 1 1 " . -$tr . ' 0"/>');
        $star = self::star(0, -$r * .18, $r * .3, $r * .12);
        $beads = '';
        for ($i = 0; $i < 48; $i++) {
            $beads .= '<circle cx="' . round($r * .97 * cos($i * M_PI / 24), 2) . '" cy="' . round($r * .97 * sin($i * M_PI / 24), 2) . '" r="' . round($r * .02, 3) . '"/>';
        }
        $len = round(2 * M_PI * $tr * .985, 2);
        return $this->raw("<g transform=\"translate($cx $cy)\" fill=\"$col\" opacity=\"$o\"><g fill=\"none\" stroke=\"$col\"><circle r=\"$r\" stroke-width=\"" . round($r * .03, 3) . '"/><circle r="' . round($r * .7, 2) . '" stroke-width="' . round($r * .025, 3) . "\"/></g>$beads"
            . "<path d=\"$star\"/><path d=\"M" . -$r * .58 . ' ' . $r * .34 . 'L' . -$r * .26 . ' ' . $r * .02 . 'L' . -$r * .06 . ' ' . $r * .22 . 'L' . $r * .2 . ' ' . -$r * .04 . 'L' . $r * .58 . ' ' . $r * .34 . 'A' . $r * .67 . ' ' . $r * .67 . ' 0 0 1 ' . -$r * .58 . ' ' . $r * .34 . "Z\" opacity=\".85\"/>"
            // Ringtext nie mit Verlauf füllen: PDF-Ausgaben zeichnen ★ sonst als Quadrat
            . "<text font-family=\"" . self::FONTS[''] . "\" font-weight=\"700\" fill=\"" . (str_starts_with($col, 'url') ? '#e3bf62' : $col) . '" font-size="' . round($r * .15, 2) . "\"><textPath href=\"#$id\" textLength=\"$len\" lengthAdjust=\"spacing\">" . e($ring) . '</textPath></text></g>');
    }

    /** Text im Kreis (Schrift nach außen), beginnt links. */
    public function ring(float $cx, float $cy, float $r, string $t, float $size, string $col): self
    {
        $id = $this->uid . 'r' . substr(md5("$cx$cy$r"), 0, 4);
        $this->def("<path id=\"$id\" d=\"M" . ($cx - $r) . " {$cy}A$r $r 0 1 1 " . ($cx + $r) . " {$cy}A$r $r 0 1 1 " . ($cx - $r) . " $cy\"/>");
        return $this->along($id, $t, $size, $col, 'textLength="' . round(2 * M_PI * $r * .985, 2) . '" lengthAdjust="spacing"');
    }

    /** Text mittig auf dem gebogenen Schriftband einer Marke (Bandoberkante $y, halbe Breite $w). */
    public function arc(float $cx, float $y, float $w, string $t, float $size, string $col): self
    {
        $size = min($size, ($w * 2 - 3.4) / max(.1, self::measure($t, true) * self::SCALE));
        $id = $this->uid . 'a' . substr(md5("$cx$y$w"), 0, 4);
        $this->def("<path id=\"$id\" d=\"M" . ($cx - $w) . ' ' . round($y + 2.3 + $size * .38, 2) . "q$w -2.6 " . 2 * $w . ' 0"/>');
        return $this->along($id, $t, $size, $col, 'startOffset="50%" text-anchor="middle"');
    }

    private function along(string $id, string $t, float $size, string $col, string $attr): self
    {
        $one = fn(string $c, float $d, string $o) => '<text transform="translate(' . "$d $d" . ')" font-family="' . self::FONTS[''] . '" font-weight="700" font-size="' . round($size * self::SCALE, 2) . "\" fill=\"$c\" opacity=\"$o\"><textPath href=\"#$id\" $attr>" . e($t) . '</textPath></text>';
        return $this->raw($one('#000', .11, '.6') . $one('#fff', -.05, '.5') . $one($col, 0, '1'));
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

    /** Hologramm (Staatssiegel): zwei Farbzustände übereinander, im Spiel wechselt der Neigungswinkel zwischen ihnen. */
    public function holo(float $cx, float $cy, float $r): self
    {
        $b = $this->box($cx - $r, $cy - $r, 2 * $r, 2 * $r);
        return $this->html('<div class="idc-foil" style="' . $b . '">' . $this->pair('foil') . '</div>');
    }

    /** Durchsichtige Schutzfolie mit Siegelraster über der ganzen Karte. */
    public function sheet(float $opacity = .24): self
    {
        $b = $this->h > $this->w ? $this->box($this->w - $this->h * 1.585, 0, $this->h * 1.585, $this->h) : $this->box(0, 0, $this->w, $this->h);
        return $this->html('<div class="idc-foil sheet" style="' . $b . ';opacity:' . $opacity . '">' . $this->pair('sheet') . '</div>');
    }

    private function pair(string $n): string
    {
        $i = fn(int $k, string $c) => '<img class="' . $c . '" src="assets/img/card/' . $n . $k . '.webp?v=' . e(SAMS_VERSION) . '" alt="">';
        return $i(1, 'a') . $i(2, 'b');
    }

    /** Kunststoffoberfläche mit Körnung und Haarkratzern, Glanz und Kartenkante (immer zuletzt). */
    private function finish(): void
    {
        $g = $this->gradient('gl', [[0, '#ffffff', .30], [.24, '#ffffff', .05], [.40, '#ffffff', .20], [.47, '#ffffff', .03], [.75, '#ffffff', 0], [1, '#000000', .07]]);
        $r = $this->w > 100 ? 2.2 : 3.18;
        [$w, $h] = [$this->w, $this->h];
        if ($this->surface === 'pvc') {
            $n = hexdec(substr(md5($this->seed), 0, 2));
            $v = $h > $w;
            $this->image('pvc', $v ? $w - $h * 1.585 : 0, 0, $v ? $h * 1.585 : $w, $h, 'transform:scale(' . ($n & 1 ? 1 : -1) . ',' . ($n & 2 ? 1 : -1) . ')');
        }
        if ($this->surface !== 'leather') {
            $this->raw("<rect width=\"$w\" height=\"$h\" fill=\"$g\"/>");
        }
        $edge = fn(float $i, string $c, float $o, float $sw) => '<rect x="' . $i . '" y="' . $i . '" width="' . ($w - 2 * $i) . '" height="' . ($h - 2 * $i) . "\" rx=\"" . ($r - $i) . "\" fill=\"none\" stroke=\"$c\" stroke-opacity=\"$o\" stroke-width=\"$sw\"/>";
        $this->raw($edge(.09, '#000', .30, .18) . ($this->surface === 'leather' ? $edge(.30, '#c9a880', .16, .22) : $edge(.30, '#fff', .55, .22)));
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

    /** Buchstaben mit Akzenten durch Grundbuchstaben ersetzen (ohne iconv im Betrieb im Spielserver über eine Liste). */
    private static function ascii(string $s): string
    {
        if (function_exists('iconv')) {
            return (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        }
        static $map = null;
        if ($map === null) {
            foreach (['A' => 'ÀÁÂÃÅĀĂĄ', 'C' => 'ÇĆČĈ', 'D' => 'ĎĐÐ', 'E' => 'ÈÉÊËĒĖĘĚ', 'G' => 'ĞĢ', 'H' => 'Ħ', 'I' => 'ÌÍÎÏĪĮİ', 'K' => 'Ķ', 'L' => 'ŁĹĽĻ', 'N' => 'ÑŃŇŅ',
                'O' => 'ÒÓÔÕØŌŐ', 'R' => 'ŔŘ', 'S' => 'ŚŠŞȘ', 'T' => 'ŤŢȚ', 'U' => 'ÙÚÛŪŮŰŲ', 'W' => 'Ŵ', 'Y' => 'ÝŸ', 'Z' => 'ŹŻŽ', 'AE' => 'Æ', 'OE' => 'Œ', 'TH' => 'Þ'] as $to => $from) {
                foreach (mb_str_split($from) as $c) {
                    $map[$c] = (string) $to;
                }
            }
        }
        return (string) preg_replace('/[^\x00-\x7F]/', '', strtr($s, $map));
    }

    public static function mrzText(string $s, int $len = 0): string
    {
        $s = strtr(mb_strtoupper($s), ['Ä' => 'AE', 'Ö' => 'OE', 'Ü' => 'UE', 'ß' => 'SS', 'ẞ' => 'SS']);
        $s = preg_replace('/[^A-Z0-9<]/', '<', self::ascii($s) ?: $s);
        return $len ? substr(str_pad($s, $len, '<'), 0, $len) : $s;
    }

    public function mrz(float $x, float $y, float $w, array $lines, float $size): self
    {
        foreach ($lines as $i => $l) {
            $this->raw('<text x="' . $x . '" y="' . round($y + $i * $size * 1.22, 2) . '" font-family="' . self::FONTS['mono'] . '" font-size="' . $size . '" textLength="' . $w . '" lengthAdjust="spacing" fill="#16161a" stroke="#16161a" stroke-width=".05" xml:space="preserve">' . e($l) . '</text>');
        }
        return $this;
    }

    /** Kontaktchip. */
    public function chip(float $x, float $y, float $s = 1): self
    {
        return $this->rect($x - .12, $y - .12, 12.64 * $s, 10.44 * $s, '#000', 1.6 * $s, 'opacity=".28"')->image('chip', $x, $y, 12.4 * $s, 10.2 * $s);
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
        return $this->html('<div class="idc-photo ' . $cls . '" style="' . $this->box($x, $y, $w, $h) . '">' . $in . ($cls === 'ghost' ? '' : '<img class="ov" src="assets/img/card/lines_light.webp?v=' . e(SAMS_VERSION) . '" alt="">') . '</div>');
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
        $this->flush();
        $shape = $this->h > $this->w ? ' vert' : ($this->w > 100 ? ' pass' : '');
        return '<section class="paper idcard ' . $side . $shape . (doc_us() ? ' us' : '') . ' idc ' . $this->surface . ' ' . $cls . '">' . $mark . $this->out . '</section>';
    }
}
