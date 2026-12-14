<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/** @internal */
final class GraphInput
{
    public static function nonBlankString(mixed $value, string $field): string
    {
        // PHP checks scalar parameter types using the caller's strict_types.
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("$field must be a non-blank string.");
        }

        return $value;
    }

    public static function relativePath(mixed $value, string $field): string
    {
        $path = self::nonBlankString($value, $field);

        if (strpbrk($path, "\\:\0") !== false) {
            throw new InvalidArgumentException("$field must be a normalized relative path.");
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException("$field must be a normalized relative path.");
            }
        }

        return $path;
    }

    public static function sha256Hex(mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match('/\A[0-9a-f]{64}\z/', $value) !== 1) {
            throw new InvalidArgumentException("$field must be a lowercase 64-character SHA-256 hex digest.");
        }

        return $value;
    }

    public static function nonNegativeInt(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException("$field must be a non-negative integer.");
        }

        return $value;
    }

    public static function strictBool(mixed $value, string $field): bool
    {
        if (! is_bool($value)) {
            throw new InvalidArgumentException("$field must be a strict boolean.");
        }

        return $value;
    }

    /**
     * Count 1-based inclusive logical lines without mutating raw source bytes.
     *
     * Rules:
     * - Empty content ("") has 0 lines.
     * - A single trailing LF ("\n") or CRLF ("\r\n") terminates the final line and
     *   does not create an extra empty line.
     * - Both LF and CRLF line breaks are recognized; contentSha256 is always computed
     *   separately over raw unmodified bytes.
     */
    public static function countLines(string $rawBytes): int
    {
        if ($rawBytes === '') {
            return 0;
        }

        if (str_ends_with($rawBytes, "\r\n")) {
            $trimmedTrailingEol = substr($rawBytes, 0, -2);
        } elseif (str_ends_with($rawBytes, "\n")) {
            $trimmedTrailingEol = substr($rawBytes, 0, -1);
        } else {
            $trimmedTrailingEol = $rawBytes;
        }

        $breaks = preg_match_all('/\r\n|\n/', $trimmedTrailingEol);

        return ($breaks === false ? 0 : $breaks) + 1;
    }

    /**
     * Compute a collision-detection key for potential case-insensitive / Windows
     * trailing-dot / trailing-space path aliases (e.g., Demo.php, demo.php, Demo.php., Demo.php ).
     *
     * IMPORTANT: Used solely to detect potential OS-dependent alias collisions.
     * Logical paths in the graph are NEVER merged or equated by this key.
     */
    public static function potentialOsAliasKey(string $logicalPath): string
    {
        $segments = array_map(
            static fn (string $segment): string => rtrim(mb_strtolower($segment, 'UTF-8'), '. '),
            explode('/', $logicalPath),
        );

        return implode('/', $segments);
    }

    public static function diagnosticPath(string $parent, string $segment): string
    {
        if (preg_match('/\A[A-Za-z0-9_.-]+\z/', $segment) === 1) {
            return $parent === '' ? $segment : "$parent.$segment";
        }

        $encoded = json_encode($segment, JSON_INVALID_UTF8_SUBSTITUTE);
        if (! is_string($encoded)) {
            $encoded = '"'.bin2hex($segment).'"';
        }

        return ($parent === '' ? '$' : $parent)."[$encoded]";
    }
}
