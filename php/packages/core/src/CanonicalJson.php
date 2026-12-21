<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

use InvalidArgumentException;
use JsonException;

/** IK-CJSON/1, not RFC 8785. Preserves decimal lexemes and decoded object names. */
final class CanonicalJson
{
    private int $offset = 0;
    private const MAX_BYTES = 65536;
    private const MAX_DEPTH = 32;
    private const MAX_EXPONENT = 1000000;

    private function __construct(private readonly string $source) {}

    public static function canonicalize(string $bodyJson): string
    {
        if (strlen($bodyJson) > self::MAX_BYTES) {
            throw new InvalidArgumentException('JSON body exceeds 64 KiB.');
        }
        self::utf16($bodyJson);
        $parser = new self($bodyJson);
        $result = $parser->value(0);
        $parser->whitespace();
        if ($parser->offset !== strlen($bodyJson)) {
            throw new InvalidArgumentException('Trailing JSON content.');
        }
        return $result;
    }

    public static function hashV1(string $preimage): string
    {
        return 'v1:' . hash('sha256', $preimage);
    }

    /** Big-endian UTF-16 preserves ordinal code-unit ordering with strcmp. */
    public static function utf16(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid UTF-8.');
        }
        return mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');
    }

    public static function quote(string $value): string
    {
        $units = self::utf16($value);
        $out = '"';
        for ($i = 0, $n = strlen($units); $i < $n; $i += 2) {
            $unit = (ord($units[$i]) << 8) | ord($units[$i + 1]);
            $out .= match (true) {
                $unit === 34 => '\\"',
                $unit === 92 => '\\\\',
                $unit < 32 || $unit > 126 => sprintf('\\u%04x', $unit),
                default => chr($unit),
            };
        }
        return $out . '"';
    }

    private function whitespace(): void
    {
        $this->offset += strspn($this->source, " \t\r\n", $this->offset);
    }

    private function take(string $token): bool
    {
        $this->whitespace();
        if (substr($this->source, $this->offset, strlen($token)) !== $token) {
            return false;
        }
        $this->offset += strlen($token);
        return true;
    }

    private function requireToken(string $token): void
    {
        if (!$this->take($token)) {
            throw new InvalidArgumentException('Malformed JSON structure.');
        }
    }

    private function value(int $depth): string
    {
        $this->whitespace();
        $ch = $this->source[$this->offset] ?? '';
        if ($ch === '{' || $ch === '[') {
            if ($depth >= self::MAX_DEPTH) {
                throw new InvalidArgumentException('JSON nesting exceeds v1 limit.');
            }
            $this->offset++;
            return $ch === '{' ? $this->object($depth) : $this->array($depth);
        }
        if ($ch === '"') {
            return self::quote($this->string());
        }
        foreach (['true', 'false', 'null'] as $literal) {
            if ($this->take($literal)) {
                return $literal;
            }
        }
        if (preg_match('/\G(-?)(0|[1-9][0-9]*)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?/', $this->source, $m, PREG_UNMATCHED_AS_NULL, $this->offset) !== 1) {
            throw new InvalidArgumentException('Invalid JSON value.');
        }
        $this->offset += strlen($m[0]);
        return self::number($m[1], $m[2], $m[3] ?? '', $m[4] ?? '0');
    }

    private function object(int $depth): string
    {
        $entries = [];
        if ($this->take('}')) {
            return '{}';
        }
        do {
            $this->whitespace();
            $key = $this->string();
            // Prefix prevents PHP's numeric-string array-key coercion.
            $sortKey = 'k' . self::utf16($key);
            if (array_key_exists($sortKey, $entries)) {
                throw new InvalidArgumentException('Duplicate JSON object key.');
            }
            $this->requireToken(':');
            $entries[$sortKey] = self::quote($key) . ':' . $this->value($depth + 1);
        } while ($this->take(','));
        $this->requireToken('}');
        ksort($entries, SORT_STRING);
        return '{' . implode(',', $entries) . '}';
    }

    private function array(int $depth): string
    {
        $entries = [];
        if ($this->take(']')) {
            return '[]';
        }
        do {
            $entries[] = $this->value($depth + 1);
        } while ($this->take(','));
        $this->requireToken(']');
        return '[' . implode(',', $entries) . ']';
    }

    private function string(): string
    {
        $start = $this->offset;
        if (($this->source[$this->offset] ?? '') !== '"') {
            throw new InvalidArgumentException('Expected JSON string.');
        }
        $this->offset++;
        $length = strlen($this->source);
        while ($this->offset < $length) {
            $ch = $this->source[$this->offset++];
            if ($ch === '\\') {
                $this->offset++;
            } elseif ($ch === '"') {
                // Decode only a string token: no number rounding or duplicate loss.
                try {
                    return json_decode(substr($this->source, $start, $this->offset - $start), false, 2, JSON_THROW_ON_ERROR);
                } catch (JsonException $error) {
                    throw new InvalidArgumentException('Invalid JSON string.', 0, $error);
                }
            }
        }
        throw new InvalidArgumentException('Unterminated JSON string.');
    }

    private static function number(string $sign, string $whole, string $fraction, string $exponent): string
    {
        // Compare magnitude before integer conversion, including huge exponent lexemes.
        $magnitude = ltrim(ltrim($exponent, '+-'), '0');
        if (strlen($magnitude) > 7 || (strlen($magnitude) === 7 && strcmp($magnitude, '1000000') > 0)) {
            throw new InvalidArgumentException('Exponent exceeds v1 limit.');
        }
        $scale = (int) $magnitude * (str_starts_with($exponent, '-') ? -1 : 1);
        $digits = ltrim($whole . $fraction, '0');
        if ($digits === '') {
            return '0';
        }
        $coefficient = rtrim($digits, '0');
        $scale += strlen($digits) - strlen($coefficient) - strlen($fraction);
        if (abs($scale) > self::MAX_EXPONENT) {
            throw new InvalidArgumentException('Normalized exponent exceeds v1 limit.');
        }
        return $sign . $coefficient . ($scale === 0 ? '' : 'e' . $scale);
    }
}
