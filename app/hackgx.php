<?php
declare(strict_types=1);
defined('SAMS_ROOT') || exit;

/**
 * gx: die kleine Skriptsprache am Hacking-PC (angelehnt an Python). Der Spieler schreibt damit eigene Skripte.
 *
 * Alles läuft in diesem Interpreter: kein eval, kein Zugriff auf Dateien, Datenbank oder Netz. Ein Skript bekommt Bytes hinein
 * (Variable data) und gibt Bytes (out) oder Text (print) heraus. Schritte, Längen, Zahlen und Verschachtelung sind begrenzt.
 */
final class GxError extends RuntimeException
{
}

final class Gx
{
    public const MAX_SOURCE = 6000;
    private const MAX_STEPS = 400000;
    private const MAX_LIST = 4096;
    private const MAX_INT = 0xFFFFFFFFFFFF;
    private const TOKEN = '/\G(?:(?<n>0x[0-9a-f]+|0b[01]+|\d+)(?![a-z0-9_])|(?<w>[a-z_]\w*)|(?<s>"[^"]*"|\'[^\']*\')|(?<o><<=|>>=|\/\/=|\/\/|<<|>>|<=|>=|==|!=|[-+*%&|^]=|[-+*\/%&|^~<>=()\[\],:]))/i';
    /** Vorrang wie in Python (schwach nach stark). */
    private const BINARY = [['|'], ['^'], ['&'], ['<<', '>>'], ['+', '-'], ['*', '/', '//', '%']];
    private const WORDS = ['for', 'in', 'while', 'if', 'elif', 'else', 'break', 'continue', 'pass', 'and', 'or', 'not', 'True', 'False'];

    /** @var array<int, array{0:int,1:array,2:int}> Zeilen: Einrückung, Zeichen, Nummer */
    private array $lines = [];
    private int $at = 0;
    private array $tok = [];
    private int $p = 0;
    private int $line = 0;
    private int $depth = 0;
    private int $steps = 0;
    private array $vars = [];
    private array $out = [];
    private array $print = [];

    /** Skript ausführen. @return array{out: int[], print: string[], error: string} */
    public static function run(string $code, array $data): array
    {
        $g = new self();
        $error = '';
        try {
            if (strlen($code) > self::MAX_SOURCE) {
                throw new GxError('Skript zu lang (höchstens ' . self::MAX_SOURCE . ' Zeichen)');
            }
            $g->vars['data'] = array_slice(array_values(array_map('intval', $data)), 0, self::MAX_LIST);
            $g->read($code);
            $g->block($g->parse(0, 0));
        } catch (GxError $e) {
            $error = ($g->line ? 'Zeile ' . $g->line . ': ' : '') . $e->getMessage();
        }
        return ['out' => $g->out, 'print' => $g->print, 'error' => $error];
    }

    /** Einzelnen Ausdruck berechnen (Befehl calc). */
    public static function calc(string $expr): int
    {
        $g = new self();
        $g->read($expr);
        if (count($g->lines) !== 1) {
            throw new GxError('Ausdruck fehlt');
        }
        $g->tok = $g->lines[0][1];
        $v = $g->int($g->ev($g->expr()));
        $g->p < count($g->tok) && throw new GxError('„' . $g->tok[$g->p][1] . '“ passt hier nicht');
        return $v;
    }

    // ------------------------------------------------------------- einlesen

    private function read(string $code): void
    {
        foreach (preg_split('/\r\n|\r|\n/', $code) as $i => $raw) {
            $this->line = $i + 1;
            $raw = str_replace("\t", '    ', $raw);
            $body = ltrim($raw, ' ');
            $tok = [];
            for ($o = 0, $n = strlen($body); $o < $n;) {
                if ($body[$o] === ' ') {
                    $o++;
                    continue;
                }
                if ($body[$o] === '#') {
                    break;
                }
                if (!preg_match(self::TOKEN, $body, $m, PREG_UNMATCHED_AS_NULL, $o)) {
                    throw new GxError('„' . mb_substr(mb_strcut($body, $o), 0, 1) . '“ kenne ich nicht');
                }
                $tok[] = $m['n'] !== null ? ['n', $this->number($m['n'])] : ($m['w'] !== null ? [in_array($m['w'], self::WORDS, true) ? 'k' : 'w', $m['w']] : ($m['s'] !== null ? ['s', substr($m['s'], 1, -1)] : ['o', $m['o']]));
                $o += strlen($m[0]);
            }
            if ($tok) {
                $this->lines[] = [strlen($raw) - strlen($body), $tok, $i + 1];
            }
        }
        $this->line = 0;
    }

    private function number(string $s): int
    {
        $v = stripos($s, '0x') === 0 ? hexdec(substr($s, 2)) : (stripos($s, '0b') === 0 ? bindec(substr($s, 2)) : (strlen($s) > 15 ? INF : (int) $s));
        if (!is_int($v) || $v > self::MAX_INT) {
            throw new GxError('Zahl zu groß');
        }
        return $v;
    }

    /** Block ab der Einrückung $indent. */
    private function parse(int $indent, int $level): array
    {
        if ($level > 12) {
            throw new GxError('zu tief verschachtelt');
        }
        $out = [];
        while ($this->at < count($this->lines) && $this->lines[$this->at][0] >= $indent) {
            [$in, $this->tok, $this->line] = $this->lines[$this->at++];
            $this->p = 0;
            if ($in !== $indent) {
                throw new GxError('Einrückung passt nicht');
            }
            $out[] = $this->statement($indent, $level);
        }
        return $out;
    }

    private function statement(int $indent, int $level): array
    {
        $line = $this->line;
        if ($this->take('k', 'for')) {
            $name = $this->name();
            $this->need('k', 'in');
            $list = $this->expr();
            return ['for', $line, $name, $list, $this->body($indent, $level)];
        }
        if ($this->take('k', 'while')) {
            $cond = $this->expr();
            return ['while', $line, $cond, $this->body($indent, $level)];
        }
        if ($this->take('k', 'if')) {
            $cond = $this->expr();
            $arms = [[$cond, $this->body($indent, $level)]];
            while ($this->at < count($this->lines) && $this->lines[$this->at][0] === $indent && $this->lines[$this->at][1][0][0] === 'k' && in_array($w = $this->lines[$this->at][1][0][1], ['elif', 'else'], true)) {
                [, $this->tok, $this->line] = $this->lines[$this->at++];
                $this->p = 1;
                $arms[] = [$w === 'elif' ? $this->expr() : null, $this->body($indent, $level)];
                if ($w === 'else') {
                    break;
                }
            }
            return ['if', $line, $arms];
        }
        return $this->simple();
    }

    private function simple(): array
    {
        $line = $this->line;
        foreach (['break', 'continue', 'pass'] as $w) {
            if ($this->take('k', $w)) {
                $this->end();
                return [$w, $line];
            }
        }
        $left = $this->expr();
        $op = $this->tok[$this->p] ?? null;
        if ($op && $op[0] === 'o' && str_ends_with($op[1], '=') && !in_array($op[1], ['==', '!=', '<=', '>='], true)) {
            $this->p++;
            if ($left[0] !== 'v' && $left[0] !== 'i') {
                throw new GxError('links vom = muss ein Name stehen');
            }
            $right = $this->expr();
            $this->end();
            return ['set', $line, $left, $op[1] === '=' ? $right : ['b', substr($op[1], 0, -1), $left, $right]];
        }
        $this->end();
        return ['do', $line, $left];
    }

    /** Rumpf nach dem Doppelpunkt: in derselben Zeile oder eingerückt darunter. */
    private function body(int $indent, int $level): array
    {
        if (!$this->take('o', ':')) {
            throw new GxError('Doppelpunkt fehlt');
        }
        if ($this->p < count($this->tok)) {
            return [$this->simple()];
        }
        $next = $this->lines[$this->at] ?? null;
        if (!$next || $next[0] <= $indent) {
            throw new GxError('darunter fehlt ein eingerückter Block');
        }
        return $this->parse($next[0], $level + 1);
    }

    private function take(string $kind, string $value): bool
    {
        $t = $this->tok[$this->p] ?? null;
        if ($t && $t[0] === $kind && $t[1] === $value) {
            $this->p++;
            return true;
        }
        return false;
    }

    private function need(string $kind, string $value): void
    {
        if (!$this->take($kind, $value)) {
            throw new GxError('„' . $value . '“ fehlt');
        }
    }

    private function name(): string
    {
        $t = $this->tok[$this->p++] ?? ['', ''];
        if ($t[0] !== 'w') {
            throw new GxError('Name erwartet');
        }
        return $t[1];
    }

    private function end(): void
    {
        if ($this->p < count($this->tok)) {
            throw new GxError('„' . $this->tok[$this->p][1] . '“ passt hier nicht');
        }
    }

    private function expr(): array
    {
        if (++$this->depth > 40) {
            throw new GxError('zu tief verschachtelt');
        }
        $a = $this->both();
        while ($this->take('k', 'or')) {
            $a = ['or', $a, $this->both()];
        }
        $this->depth--;
        return $a;
    }

    private function both(): array
    {
        $a = $this->negation();
        while ($this->take('k', 'and')) {
            $a = ['and', $a, $this->negation()];
        }
        return $a;
    }

    private function negation(): array
    {
        $not = false;
        while ($this->take('k', 'not')) {
            $not = !$not;
        }
        $a = $this->binary(0);
        $t = $this->tok[$this->p] ?? null;
        if ($t && $t[0] === 'o' && in_array($t[1], ['==', '!=', '<', '>', '<=', '>='], true)) {
            $this->p++;
            $a = ['b', $t[1], $a, $this->binary(0)];
        }
        return $not ? ['not', $a] : $a;
    }

    private function binary(int $level): array
    {
        if (!isset(self::BINARY[$level])) {
            return $this->unary();
        }
        $a = $this->binary($level + 1);
        while (($t = $this->tok[$this->p] ?? null) && $t[0] === 'o' && in_array($t[1], self::BINARY[$level], true)) {
            $this->p++;
            $a = ['b', $t[1], $a, $this->binary($level + 1)];
        }
        return $a;
    }

    private function unary(): array
    {
        $ops = [];
        while (($t = $this->tok[$this->p] ?? null) && $t[0] === 'o' && in_array($t[1], ['-', '~', '+'], true)) {
            $this->p++;
            $ops[] = $t[1];
            count($ops) > 8 && throw new GxError('zu viele Vorzeichen');
        }
        $a = $this->atom();
        foreach (array_reverse($ops) as $op) {
            $a = $op === '+' ? $a : ['u', $op, $a];
        }
        return $a;
    }

    private function atom(): array
    {
        $t = $this->tok[$this->p++] ?? null;
        if (!$t) {
            throw new GxError('hier fehlt etwas');
        }
        if ($t[0] === 'n' || $t[0] === 's') {
            $a = $t;
        } elseif ($t[0] === 'k' && ($t[1] === 'True' || $t[1] === 'False')) {
            $a = ['n', $t[1] === 'True' ? 1 : 0];
        } elseif ($t[0] === 'w') {
            $a = $this->take('o', '(') ? ['c', $t[1], $this->items(')')] : ['v', $t[1]];
        } elseif ($t[1] === '(') {
            $a = $this->expr();
            $this->need('o', ')');
        } elseif ($t[1] === '[') {
            $a = ['l', $this->items(']')];
        } else {
            throw new GxError('„' . $t[1] . '“ passt hier nicht');
        }
        while ($this->take('o', '[')) {
            $from = $this->take('o', ':') ? null : $this->expr();
            if ($from !== null && $this->take('o', ']')) {
                $a = ['i', $a, $from];
                continue;
            }
            $from === null || $this->need('o', ':');
            $to = $this->take('o', ']') ? null : $this->expr();
            $to === null || $this->need('o', ']');
            $a = ['cut', $a, $from, $to];
        }
        return $a;
    }

    private function items(string $close): array
    {
        $out = [];
        while (!$this->take('o', $close)) {
            $out && $this->need('o', ',');
            if ($out && $this->take('o', $close)) {
                break;
            }
            $out[] = $this->expr();
        }
        return $out;
    }

    // ------------------------------------------------------------ ausführen

    /** @return string '' | 'break' | 'continue' */
    private function block(array $list): string
    {
        foreach ($list as $s) {
            $this->line = $s[1];
            $this->step();
            switch ($s[0]) {
                case 'set':
                    $this->assign($s[2], $this->ev($s[3]));
                    break;
                case 'do':
                    $this->ev($s[2]);
                    break;
                case 'break':
                case 'continue':
                    return $s[0];
                case 'if':
                    foreach ($s[2] as [$cond, $body]) {
                        if ($cond === null || $this->true($this->ev($cond))) {
                            if (($r = $this->block($body)) !== '') {
                                return $r;
                            }
                            break;
                        }
                    }
                    break;
                case 'for':
                    $over = $this->ev($s[3]);
                    if (!is_array($over)) {
                        throw new GxError('for braucht eine Liste, z. B. data oder range(8)');
                    }
                    foreach ($over as $v) {
                        $this->vars[$s[2]] = $v;
                        if ($this->block($s[4]) === 'break') {
                            break;
                        }
                        $this->line = $s[1];
                    }
                    break;
                case 'while':
                    while ($this->true($this->ev($s[2]))) {
                        if ($this->block($s[3]) === 'break') {
                            break;
                        }
                        $this->line = $s[1];
                    }
                    break;
            }
        }
        return '';
    }

    private function step(): void
    {
        if (++$this->steps > self::MAX_STEPS) {
            throw new GxError('abgebrochen, das Skript läuft zu lange (Endlosschleife?)');
        }
    }

    private function assign(array $left, int|string|array $v): void
    {
        if ($left[0] === 'v') {
            if (count($this->vars) > 200) {
                throw new GxError('zu viele Variablen');
            }
            $this->vars[$left[1]] = $v;
            return;
        }
        if ($left[1][0] !== 'v' || !is_array($this->vars[$left[1][1]] ?? null)) {
            throw new GxError('nur eine Liste hat Felder zum Ändern');
        }
        $this->vars[$left[1][1]][$this->index($this->vars[$left[1][1]], $this->ev($left[2]))] = $this->int($v);
    }

    private function index(array $list, mixed $i): int
    {
        $i = $this->int($i);
        $k = $i < 0 ? $i + count($list) : $i;
        if ($k < 0 || $k >= count($list)) {
            throw new GxError('Feld ' . $i . ' gibt es nicht, die Liste hat ' . count($list));
        }
        return $k;
    }

    private function true(mixed $v): bool
    {
        return $v !== 0 && $v !== '' && $v !== [];
    }

    private function int(mixed $v): int
    {
        if (!is_int($v)) {
            throw new GxError(is_array($v) ? 'hier passt keine Liste, nur eine Zahl' : 'hier passt kein Text, nur eine Zahl');
        }
        return $v;
    }

    private function ev(array $n): int|string|array
    {
        $this->step();
        switch ($n[0]) {
            case 'n':
            case 's':
                return $n[1];
            case 'v':
                return $this->vars[$n[1]] ?? throw new GxError('„' . $n[1] . '“ hat noch keinen Wert');
            case 'l':
                return array_map(fn($x) => $this->int($this->ev($x)), $n[1]);
            case 'i':
                $a = $this->ev($n[1]);
                return is_array($a) ? $a[$this->index($a, $this->ev($n[2]))] : throw new GxError('nur eine Liste hat Felder');
            case 'cut':
                $a = $this->ev($n[1]);
                if (!is_array($a)) {
                    throw new GxError('nur eine Liste lässt sich teilen');
                }
                $pos = fn(?array $x, int $default) => $x === null ? $default : (($v = $this->int($this->ev($x))) < 0 ? max(0, $v + count($a)) : min($v, count($a)));
                $from = $pos($n[2], 0);
                $this->steps += count($a) >> 3;
                return array_slice($a, $from, max(0, $pos($n[3], count($a)) - $from));
            case 'or':
                return $this->true($a = $this->ev($n[1])) ? $a : $this->ev($n[2]);
            case 'and':
                return $this->true($a = $this->ev($n[1])) ? $this->ev($n[2]) : $a;
            case 'not':
                return $this->true($this->ev($n[1])) ? 0 : 1;
            case 'u':
                $a = $this->int($this->ev($n[2]));
                return $n[1] === '-' ? -$a : ~$a;
            case 'b':
                return $this->math($n[1], $this->ev($n[2]), $this->ev($n[3]));
            default:
                return $this->call($n[1], array_map(fn($x) => $this->ev($x), $n[2]));
        }
    }

    private function math(string $op, int|string|array $a, int|string|array $b): int|string|array
    {
        if ($op === '==' || $op === '!=') {
            return ($a === $b) === ($op === '==') ? 1 : 0;
        }
        if ($op === '+' && is_array($a) && is_array($b)) {
            $this->steps += (count($a) + count($b)) >> 3;
            return count($a) + count($b) <= self::MAX_LIST ? array_merge($a, $b) : throw new GxError('Liste zu lang');
        }
        if ($op === '+' && is_string($a) && is_string($b)) {
            return strlen($a . $b) <= 2000 ? $a . $b : throw new GxError('Text zu lang');
        }
        $a = $this->int($a);
        $b = $this->int($b);
        if (($op === '<<' || $op === '>>') && ($b < 0 || $b > 40)) {
            throw new GxError('Verschiebung nur um 0 bis 40 Stellen');
        }
        if ($b === 0 && in_array($op, ['/', '//', '%'], true)) {
            throw new GxError('Teilen durch 0');
        }
        $v = match ($op) {
            '+' => $a + $b, '-' => $a - $b, '*' => $a * $b, '&' => $a & $b, '|' => $a | $b, '^' => $a ^ $b, '>>' => $a >> $b,
            '<<' => $a * (1 << $b),
            '/', '//' => (int) floor($a / $b), '%' => (($a % $b) + $b) % $b, // Rest wie in Python nie negativ bei positivem Teiler
            '<' => (int) ($a < $b), '>' => (int) ($a > $b), '<=' => (int) ($a <= $b), '>=' => (int) ($a >= $b),
        };
        return is_int($v) && abs($v) <= self::MAX_INT ? $v : throw new GxError('Zahl zu groß');
    }

    private function call(string $name, array $a): int|string|array
    {
        $count = ['len' => [1, 1], 'range' => [1, 3], 'rol' => [2, 2], 'ror' => [2, 2], 'hex' => [1, 1], 'chr' => [1, 1], 'out' => [1, 1], 'print' => [0, 20]][$name] ?? throw new GxError('Funktion „' . $name . '“ gibt es nicht (man gx)');
        if (count($a) < $count[0] || count($a) > $count[1]) {
            throw new GxError($name . '() braucht ' . ($count[0] === $count[1] ? $count[0] : $count[0] . ' bis ' . $count[1]) . ' Werte');
        }
        switch ($name) {
            case 'len':
                return is_array($a[0]) ? count($a[0]) : (is_string($a[0]) ? mb_strlen($a[0]) : throw new GxError('len() braucht eine Liste'));
            case 'range':
                [$from, $to, $by] = count($a) === 1 ? [0, $this->int($a[0]), 1] : [$this->int($a[0]), $this->int($a[1]), $this->int($a[2] ?? 1)];
                if ($by === 0 || abs($to - $from) / abs($by) > self::MAX_LIST) {
                    throw new GxError('range() liefert höchstens ' . self::MAX_LIST . ' Werte');
                }
                $list = [];
                for ($i = $from; $by > 0 ? $i < $to : $i > $to; $i += $by) {
                    $list[] = $i;
                }
                $this->steps += count($list) >> 2;
                return $list;
            case 'rol':
            case 'ror':
                $b = $this->int($a[0]) & 255;
                $k = (($name === 'rol' ? 1 : -1) * $this->int($a[1])) & 7;
                return (($b << $k) | ($b >> (8 - $k))) & 255;
            case 'hex':
                $v = $this->int($a[0]);
                return ($v < 0 ? '-' : '') . '0x' . str_pad(strtoupper(dechex(abs($v))), 2, '0', STR_PAD_LEFT);
            case 'chr':
                $v = $this->int($a[0]);
                return $v >= 32 && $v < 127 ? chr($v) : '.';
            case 'out':
                foreach (is_array($a[0]) ? $a[0] : [$a[0]] as $b) {
                    $b = $this->int($b);
                    if ($b < 0 || $b > 255) {
                        throw new GxError('out() nimmt nur Bytes von 0 bis 255, nicht ' . $b);
                    }
                    count($this->out) < self::MAX_LIST ? $this->out[] = $b : throw new GxError('zu viel Ausgabe');
                }
                return 0;
            default:
                if (count($this->print) >= 300) {
                    throw new GxError('zu viel Ausgabe');
                }
                $this->print[] = mb_substr(implode(' ', array_map(fn($v) => is_array($v) ? '[' . implode(', ', array_slice($v, 0, 64)) . (count($v) > 64 ? ', …' : '') . ']' : (string) $v, $a)), 0, 400);
                return 0;
        }
    }
}
