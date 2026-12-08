<?php

namespace App\Api;

use Illuminate\Validation\ValidationException;

/**
 * Safe arithmetic formulas for salary components (no eval).
 *
 *   numbers, + - * / %, parentheses, comparisons (< <= > >= == !=), and / or
 *   variables: CTC (monthly), ANNUAL_CTC, GROSS (monthly gross so far), and other component codes
 *   functions: min, max, round(x[, digits]), floor, ceil, abs, if(condition, then, else)
 *   REMAINDER  (whole formula) = monthly CTC left after every other component and employer contributions
 */
class Formula
{
    private const FUNCS = ['min', 'max', 'round', 'floor', 'ceil', 'abs', 'if'];

    private array $tokens = [];

    private int $pos = 0;

    private array $vars = [];

    /** Codes a formula refers to (to order components and catch cycles). */
    public static function references(string $formula): array
    {
        preg_match_all('/[A-Za-z_][A-Za-z0-9_]*/', $formula, $m);

        return array_values(array_unique(array_filter(array_map('strtoupper', $m[0]),
            fn ($t) => ! in_array(strtolower($t), self::FUNCS, true) && ! in_array($t, ['AND', 'OR'], true))));
    }

    public static function isRemainder(?string $formula): bool
    {
        return strtoupper(trim((string) $formula)) === 'REMAINDER';
    }

    /** Evaluate $formula with $vars (upper-case keys). Throws a ValidationException on bad syntax or unknown names. */
    public static function evaluate(string $formula, array $vars, string $field = 'formula'): float
    {
        $f = new self();
        $f->vars = array_change_key_case($vars, CASE_UPPER);
        $f->tokens = $f->tokenize($formula, $field);
        $f->pos = 0;
        if (! $f->tokens) {
            return 0.0;
        }
        $value = $f->parseOr($field);
        if ($f->pos < count($f->tokens)) {
            throw ValidationException::withMessages([$field => 'Unexpected "' . $f->tokens[$f->pos][1] . '" in the formula.']);
        }

        return is_finite($value) ? $value : 0.0;
    }

    /** Syntax check without real values (every referenced name must be in $known). */
    public static function validate(string $formula, array $known, string $field = 'formula'): void
    {
        if (self::isRemainder($formula)) {
            return;
        }
        $unknown = array_diff(self::references($formula), array_map('strtoupper', $known));
        if ($unknown) {
            throw ValidationException::withMessages([$field => 'Unknown name(s) in the formula: ' . implode(', ', $unknown) . '. Use CTC, ANNUAL_CTC, GROSS or a component code.']);
        }
        self::evaluate($formula, array_fill_keys(array_map('strtoupper', $known), 1), $field);
    }

    private function tokenize(string $s, string $field): array
    {
        $out = [];
        $i = 0;
        $n = strlen($s);
        while ($i < $n) {
            $c = $s[$i];
            if (ctype_space($c)) {
                $i++;
            } elseif (ctype_digit($c) || ($c === '.' && $i + 1 < $n && ctype_digit($s[$i + 1]))) {
                preg_match('/\d*\.?\d+(?:[eE][-+]?\d+)?|\d+\.?/A', $s, $m, 0, $i);
                $out[] = ['num', (float) $m[0]];
                $i += strlen($m[0]);
            } elseif (ctype_alpha($c) || $c === '_') {
                preg_match('/[A-Za-z_][A-Za-z0-9_]*/A', $s, $m, 0, $i);
                $out[] = ['id', $m[0]];
                $i += strlen($m[0]);
            } else {
                $two = substr($s, $i, 2);
                if (in_array($two, ['<=', '>=', '==', '!=', '&&', '||'], true)) {
                    $out[] = ['op', $two];
                    $i += 2;
                } elseif (str_contains('+-*/%()<>,', $c)) {
                    $out[] = ['op', $c];
                    $i++;
                } else {
                    throw ValidationException::withMessages([$field => "Character \"{$c}\" is not allowed in a formula."]);
                }
            }
        }

        return $out;
    }

    private function peek(): ?array
    {
        return $this->tokens[$this->pos] ?? null;
    }

    private function isOp(string $op): bool
    {
        $t = $this->peek();

        return $t && $t[0] === 'op' && $t[1] === $op;
    }

    private function isWord(string $w): bool
    {
        $t = $this->peek();

        return $t && $t[0] === 'id' && strtoupper($t[1]) === $w;
    }

    private function expect(string $op, string $field): void
    {
        if (! $this->isOp($op)) {
            throw ValidationException::withMessages([$field => "Missing \"{$op}\" in the formula."]);
        }
        $this->pos++;
    }

    private function parseOr(string $f): float
    {
        $v = $this->parseAnd($f);
        while ($this->isOp('||') || $this->isWord('OR')) {
            $this->pos++;
            $r = $this->parseAnd($f);
            $v = ($v != 0 || $r != 0) ? 1.0 : 0.0;
        }

        return $v;
    }

    private function parseAnd(string $f): float
    {
        $v = $this->parseCompare($f);
        while ($this->isOp('&&') || $this->isWord('AND')) {
            $this->pos++;
            $r = $this->parseCompare($f);
            $v = ($v != 0 && $r != 0) ? 1.0 : 0.0;
        }

        return $v;
    }

    private function parseCompare(string $f): float
    {
        $v = $this->parseAdd($f);
        foreach (['<=', '>=', '==', '!=', '<', '>'] as $op) {
            if ($this->isOp($op)) {
                $this->pos++;
                $r = $this->parseAdd($f);

                return match ($op) {
                    '<=' => $v <= $r, '>=' => $v >= $r, '==' => abs($v - $r) < 0.000001,
                    '!=' => abs($v - $r) >= 0.000001, '<' => $v < $r, '>' => $v > $r,
                } ? 1.0 : 0.0;
            }
        }

        return $v;
    }

    private function parseAdd(string $f): float
    {
        $v = $this->parseMul($f);
        while ($this->isOp('+') || $this->isOp('-')) {
            $op = $this->tokens[$this->pos++][1];
            $r = $this->parseMul($f);
            $v = $op === '+' ? $v + $r : $v - $r;
        }

        return $v;
    }

    private function parseMul(string $f): float
    {
        $v = $this->parseUnary($f);
        while ($this->isOp('*') || $this->isOp('/') || $this->isOp('%')) {
            $op = $this->tokens[$this->pos++][1];
            $r = $this->parseUnary($f);
            $v = match ($op) {
                '*' => $v * $r,
                '/' => $r == 0 ? 0.0 : $v / $r,
                '%' => $r == 0 ? 0.0 : fmod($v, $r),
            };
        }

        return $v;
    }

    private function parseUnary(string $f): float
    {
        if ($this->isOp('-')) {
            $this->pos++;

            return -$this->parseUnary($f);
        }
        if ($this->isOp('+')) {
            $this->pos++;

            return $this->parseUnary($f);
        }

        return $this->parsePrimary($f);
    }

    private function parsePrimary(string $f): float
    {
        $t = $this->peek();
        if (! $t) {
            throw ValidationException::withMessages([$f => 'The formula ends too early.']);
        }
        if ($t[0] === 'num') {
            $this->pos++;

            return $t[1];
        }
        if ($this->isOp('(')) {
            $this->pos++;
            $v = $this->parseOr($f);
            $this->expect(')', $f);

            return $v;
        }
        if ($t[0] === 'id') {
            $this->pos++;
            $name = strtolower($t[1]);
            if (in_array($name, self::FUNCS, true) && $this->isOp('(')) {
                $this->pos++;
                $args = [];
                if (! $this->isOp(')')) {
                    do {
                        $args[] = $this->parseOr($f);
                    } while ($this->isOp(',') && ++$this->pos);
                }
                $this->expect(')', $f);

                return $this->call($name, $args, $f);
            }
            $key = strtoupper($t[1]);
            if (! array_key_exists($key, $this->vars)) {
                throw ValidationException::withMessages([$f => "Unknown name \"{$t[1]}\" in the formula."]);
            }

            return (float) $this->vars[$key];
        }
        throw ValidationException::withMessages([$f => 'Unexpected "' . $t[1] . '" in the formula.']);
    }

    private function call(string $name, array $a, string $f): float
    {
        $need = ['min' => 1, 'max' => 1, 'round' => 1, 'floor' => 1, 'ceil' => 1, 'abs' => 1, 'if' => 3][$name];
        if (count($a) < $need || ($name === 'if' && count($a) !== 3)) {
            throw ValidationException::withMessages([$f => "{$name}() needs " . ($name === 'if' ? 'three values: if(condition, then, else)' : 'a value') . '.']);
        }

        return match ($name) {
            'min' => min($a),
            'max' => max($a),
            'round' => round($a[0], (int) ($a[1] ?? 0)),
            'floor' => floor($a[0]),
            'ceil' => ceil($a[0]),
            'abs' => abs($a[0]),
            'if' => $a[0] != 0 ? $a[1] : $a[2],
        };
    }
}
