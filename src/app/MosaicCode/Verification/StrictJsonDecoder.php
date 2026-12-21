<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

/**
 * Strict RFC 8259 raw JSON decoder for G7 mechanical verification.
 *
 * Preserves duplicate-key detection (including Unicode-escaped and nested keys),
 * rejects lone UTF-16 surrogates and invalid UTF-8, enforces raw byte and depth limits,
 * rejects non-finite constants and trailing tokens, and keeps JSON objects strictly
 * distinct from JSON arrays and ints strictly distinct from floats.
 */
final class StrictJsonDecoder
{
    private string $raw = '';

    private int $length = 0;

    private int $pos = 0;

    private int $maxDepth = 32;

    /**
     * Decode a raw UTF-8 JSON string strictly.
     *
     * @throws StrictJsonException
     */
    public function decode(string $raw, int $maxBytes = 65536, int $maxDepth = 32): mixed
    {
        if (! mb_check_encoding($raw, 'UTF-8')) {
            throw new StrictJsonException('invalid_unicode', 'Raw JSON payload is not valid UTF-8.');
        }

        if (strlen($raw) > $maxBytes) {
            throw new StrictJsonException('raw_limit', "Raw JSON payload exceeds byte limit of {$maxBytes}.");
        }

        $this->raw = $raw;
        $this->length = strlen($raw);
        $this->pos = 0;
        $this->maxDepth = $maxDepth;

        $this->skipWhitespace();
        if ($this->pos >= $this->length) {
            throw new StrictJsonException('invalid_json', 'Empty JSON payload.');
        }

        $value = $this->parseValue(0);
        $this->skipWhitespace();

        if ($this->pos !== $this->length) {
            throw new StrictJsonException('invalid_json', 'Trailing characters after JSON root value.');
        }

        return $value;
    }

    private function parseValue(int $depth): mixed
    {
        if ($depth > $this->maxDepth) {
            throw new StrictJsonException('depth_limit', "JSON nesting exceeds maximum depth of {$this->maxDepth}.");
        }

        $this->skipWhitespace();
        if ($this->pos >= $this->length) {
            throw new StrictJsonException('invalid_json', 'Unexpected end of JSON input.');
        }

        $ch = $this->raw[$this->pos];

        return match ($ch) {
            '{' => $this->parseObject($depth),
            '[' => $this->parseArray($depth),
            '"' => $this->parseString(),
            't' => $this->parseLiteral('true', true),
            'f' => $this->parseLiteral('false', false),
            'n' => $this->parseLiteral('null', null),
            default => $this->parseNumberOrFail($ch),
        };
    }

    private function parseObject(int $depth): StrictJsonObject
    {
        $this->pos++; // consume '{'
        $this->skipWhitespace();

        $properties = [];
        $seen = [];

        if ($this->pos < $this->length && $this->raw[$this->pos] === '}') {
            $this->pos++;

            return new StrictJsonObject($properties);
        }

        while (true) {
            $this->skipWhitespace();
            if ($this->pos >= $this->length || $this->raw[$this->pos] !== '"') {
                throw new StrictJsonException('invalid_json', 'Expected string key in JSON object.');
            }

            if ($depth + 1 > $this->maxDepth) {
                throw new StrictJsonException('depth_limit', "JSON nesting exceeds maximum depth of {$this->maxDepth}.");
            }

            $key = $this->parseString();
            $seenKey = 'k:'.$key;
            if (isset($seen[$seenKey])) {
                throw new StrictJsonException('duplicate_key', "Duplicate JSON object key '{$key}'.");
            }
            $seen[$seenKey] = true;

            $this->skipWhitespace();
            if ($this->pos >= $this->length || $this->raw[$this->pos] !== ':') {
                throw new StrictJsonException('invalid_json', "Expected ':' after JSON object key.");
            }
            $this->pos++;

            $properties[$key] = $this->parseValue($depth + 1);

            $this->skipWhitespace();
            if ($this->pos >= $this->length) {
                throw new StrictJsonException('invalid_json', 'Unterminated JSON object.');
            }

            $next = $this->raw[$this->pos];
            if ($next === '}') {
                $this->pos++;

                return new StrictJsonObject($properties);
            }

            if ($next !== ',') {
                throw new StrictJsonException('invalid_json', "Expected ',' or '}' in JSON object.");
            }

            $this->pos++;
        }
    }

    /**
     * @return list<mixed>
     */
    private function parseArray(int $depth): array
    {
        $this->pos++; // consume '['
        $this->skipWhitespace();

        $items = [];

        if ($this->pos < $this->length && $this->raw[$this->pos] === ']') {
            $this->pos++;

            return $items;
        }

        while (true) {
            $items[] = $this->parseValue($depth + 1);
            $this->skipWhitespace();

            if ($this->pos >= $this->length) {
                throw new StrictJsonException('invalid_json', 'Unterminated JSON array.');
            }

            $next = $this->raw[$this->pos];
            if ($next === ']') {
                $this->pos++;

                return $items;
            }

            if ($next !== ',') {
                throw new StrictJsonException('invalid_json', "Expected ',' or ']' in JSON array.");
            }

            $this->pos++;
        }
    }

    private function parseString(): string
    {
        $this->pos++; // consume opening '"'
        $out = '';

        while ($this->pos < $this->length) {
            $ch = $this->raw[$this->pos];

            if ($ch === '"') {
                $this->pos++;

                return $out;
            }

            if ($ch === '\\') {
                $this->pos++;
                if ($this->pos >= $this->length) {
                    throw new StrictJsonException('invalid_json', 'Unterminated escape sequence in JSON string.');
                }

                $esc = $this->raw[$this->pos];
                $this->pos++;

                $out .= match ($esc) {
                    '"' => '"',
                    '\\' => '\\',
                    '/' => '/',
                    'b' => "\x08",
                    'f' => "\x0C",
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    'u' => $this->parseUnicodeEscape(),
                    default => throw new StrictJsonException('invalid_json', "Invalid JSON escape '\\{$esc}'."),
                };

                continue;
            }

            if (ord($ch) < 0x20) {
                throw new StrictJsonException('invalid_json', 'Unescaped control character in JSON string.');
            }

            $out .= $ch;
            $this->pos++;
        }

        throw new StrictJsonException('invalid_json', 'Unterminated JSON string.');
    }

    private function parseUnicodeEscape(): string
    {
        $codeUnit = $this->readHex4();

        if ($codeUnit >= 0xD800 && $codeUnit <= 0xDBFF) {
            if (
                $this->pos + 1 >= $this->length
                || $this->raw[$this->pos] !== '\\'
                || $this->raw[$this->pos + 1] !== 'u'
            ) {
                throw new StrictJsonException('invalid_unicode', 'Unpaired UTF-16 high surrogate in JSON string.');
            }

            $this->pos += 2;
            $low = $this->readHex4();

            if ($low < 0xDC00 || $low > 0xDFFF) {
                throw new StrictJsonException('invalid_unicode', 'Invalid UTF-16 low surrogate in JSON string.');
            }

            $codePoint = 0x10000 + (($codeUnit - 0xD800) << 10) + ($low - 0xDC00);

            return mb_chr($codePoint, 'UTF-8');
        }

        if ($codeUnit >= 0xDC00 && $codeUnit <= 0xDFFF) {
            throw new StrictJsonException('invalid_unicode', 'Unpaired UTF-16 low surrogate in JSON string.');
        }

        return mb_chr($codeUnit, 'UTF-8');
    }

    private function readHex4(): int
    {
        if ($this->pos + 4 > $this->length) {
            throw new StrictJsonException('invalid_json', 'Incomplete Unicode escape sequence.');
        }

        $hex = substr($this->raw, $this->pos, 4);
        if (! ctype_xdigit($hex)) {
            throw new StrictJsonException('invalid_json', "Invalid hex digits in Unicode escape '{$hex}'.");
        }

        $this->pos += 4;

        return (int) hexdec($hex);
    }

    private function parseLiteral(string $literal, ?bool $value): ?bool
    {
        $len = strlen($literal);
        if (substr($this->raw, $this->pos, $len) !== $literal) {
            throw new StrictJsonException('invalid_json', "Invalid JSON token at offset {$this->pos}.");
        }

        $this->pos += $len;

        return $value;
    }

    private function parseNumberOrFail(string $ch): int|float
    {
        if ($ch !== '-' && ($ch < '0' || $ch > '9')) {
            throw new StrictJsonException('invalid_json', "Unexpected JSON token '{$ch}' at offset {$this->pos}.");
        }

        $start = $this->pos;
        $isFloat = false;

        if ($this->raw[$this->pos] === '-') {
            $this->pos++;
        }

        if ($this->pos >= $this->length) {
            throw new StrictJsonException('invalid_json', 'Invalid JSON number.');
        }

        if ($this->raw[$this->pos] === '0') {
            $this->pos++;
            if ($this->pos < $this->length && $this->raw[$this->pos] >= '0' && $this->raw[$this->pos] <= '9') {
                throw new StrictJsonException('invalid_json', 'Leading zeros are not allowed in JSON numbers.');
            }
        } elseif ($this->raw[$this->pos] >= '1' && $this->raw[$this->pos] <= '9') {
            $this->pos++;
            while ($this->pos < $this->length && $this->raw[$this->pos] >= '0' && $this->raw[$this->pos] <= '9') {
                $this->pos++;
            }
        } else {
            throw new StrictJsonException('invalid_json', 'Invalid JSON number.');
        }

        if ($this->pos < $this->length && $this->raw[$this->pos] === '.') {
            $isFloat = true;
            $this->pos++;
            if ($this->pos >= $this->length || $this->raw[$this->pos] < '0' || $this->raw[$this->pos] > '9') {
                throw new StrictJsonException('invalid_json', 'Expected digit after decimal point in JSON number.');
            }
            while ($this->pos < $this->length && $this->raw[$this->pos] >= '0' && $this->raw[$this->pos] <= '9') {
                $this->pos++;
            }
        }

        if ($this->pos < $this->length && ($this->raw[$this->pos] === 'e' || $this->raw[$this->pos] === 'E')) {
            $isFloat = true;
            $this->pos++;
            if ($this->pos < $this->length && ($this->raw[$this->pos] === '+' || $this->raw[$this->pos] === '-')) {
                $this->pos++;
            }
            if ($this->pos >= $this->length || $this->raw[$this->pos] < '0' || $this->raw[$this->pos] > '9') {
                throw new StrictJsonException('invalid_json', 'Expected digit in JSON number exponent.');
            }
            while ($this->pos < $this->length && $this->raw[$this->pos] >= '0' && $this->raw[$this->pos] <= '9') {
                $this->pos++;
            }
        }

        $slice = substr($this->raw, $start, $this->pos - $start);

        if ($isFloat) {
            $value = (float) $slice;
            if (! is_finite($value)) {
                throw new StrictJsonException('invalid_json', 'Non-finite JSON number.');
            }

            return $value;
        }

        $intValue = filter_var($slice, FILTER_VALIDATE_INT);
        if ($intValue !== false) {
            return $intValue;
        }

        $floatValue = (float) $slice;
        if (! is_finite($floatValue)) {
            throw new StrictJsonException('invalid_json', 'Non-finite JSON number.');
        }

        return $floatValue;
    }

    private function skipWhitespace(): void
    {
        while ($this->pos < $this->length) {
            $ch = $this->raw[$this->pos];
            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                $this->pos++;
            } else {
                break;
            }
        }
    }
}
