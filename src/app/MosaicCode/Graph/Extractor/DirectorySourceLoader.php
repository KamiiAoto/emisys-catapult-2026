<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Extractor;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\PathIdentityStatus;
use InvalidArgumentException;

/**
 * Read-only, containment-checked directory loader for static source snapshots.
 *
 * Prevents path traversal (`..`), absolute paths outside the approved root, and
 * symlinks escaping the target directory. Never executes loaded files and never
 * leaks external file contents or host absolute paths into diagnostics.
 *
 * Rejected entries (escaping symlinks, unreadable files, enumeration failures) are
 * returned explicitly so callers never silently drop them from declared-scope coverage.
 */
final class DirectorySourceLoader
{
    /** @var list<string> */
    private const IGNORED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

    /**
     * Resolve `$relativePath` strictly inside `$allowedBaseRoot` and read all regular files.
     *
     * @return array{
     *     rootRelativePath: string,
     *     unique: bool,
     *     files: array<string, string>,
     *     rejectedEntries: list<array{logicalPath: string, reason: string, pathIdentityStatus: PathIdentityStatus}>,
     *     enumerationFailed: bool,
     *     truncated: bool,
     *     diagnostics: list<string>,
     * }
     */
    public function load(
        string $allowedBaseRoot,
        string $relativePath,
        ExtractionLimits $limits = new ExtractionLimits,
        bool $sample = false,
    ): array {
        $resolvedBase = realpath($allowedBaseRoot);
        if ($resolvedBase === false || ! is_dir($resolvedBase)) {
            throw new InvalidArgumentException('Allowed base root directory does not exist.');
        }

        $normalizedRel = $relativePath === '.'
            ? '.'
            : GraphInput::relativePath($relativePath, 'path');

        $candidateTarget = $normalizedRel === '.'
            ? $resolvedBase
            : $resolvedBase.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $normalizedRel);

        $resolvedTarget = realpath($candidateTarget);
        if ($resolvedTarget === false || ! is_dir($resolvedTarget)) {
            throw new InvalidArgumentException("Target source directory does not exist: {$normalizedRel}");
        }

        if (! self::isWithinRoot($resolvedBase, $resolvedTarget)) {
            throw new InvalidArgumentException("Target path escapes allowed root directory: {$normalizedRel}");
        }

        $diagnostics = [];
        $truncated = false;
        $enumerationFailed = false;
        /** @var list<array{rel: string, real: string}> $discovered */
        $discovered = [];
        /** @var list<array{logicalPath: string, reason: string, pathIdentityStatus: PathIdentityStatus}> $rejectedEntries */
        $rejectedEntries = [];
        /** @var array<string, true> $visitedRealDirs */
        $visitedRealDirs = [$resolvedTarget => true];

        $this->scanDirectory(
            resolvedTarget: $resolvedTarget,
            currentDir: $resolvedTarget,
            relPrefix: '',
            visitedRealDirs: $visitedRealDirs,
            discovered: $discovered,
            rejectedEntries: $rejectedEntries,
            enumerationFailed: $enumerationFailed,
            diagnostics: $diagnostics,
            limits: $limits, sample: $sample,
        );

        usort(
            $discovered,
            static fn (array $a, array $b): int => strcmp($a['rel'], $b['rel']),
        );

        /** @var array<string, string> $files */
        $files = [];
        $totalBytes = 0;
        $identities = [];
        $unique = $sample;

        foreach ($discovered as $entry) {
            if (count($files) >= $limits->maxFiles) {
                $truncated = true;
                $diagnostics[] = "File count limit ({$limits->maxFiles}) reached; remaining files were not loaded.";
                break;
            }

            $limits->checkpoint();
            if ($sample) {
                $stat = @stat($entry['real']);
                if (! $stat || ! $stat['ino']) {
                    $unique = false;
                } else {
                    $key = $stat['dev'].':'.$stat['ino'];
                    if (isset($identities[$key])) {
                        $unique = false;
                    }
                    $identities[$key] = true;
                }
            }
            $remaining = $limits->maxTotalBytes - $totalBytes;
            $raw = @file_get_contents($entry['real'], length: $remaining === PHP_INT_MAX ? $remaining : $remaining + 1);
            if ($raw === false) {
                $diagnostics[] = "Failed to read file bytes: {$entry['rel']}";
                $rejectedEntries[] = [
                    'logicalPath' => $entry['rel'],
                    'reason' => 'file_read_failed',
                    'pathIdentityStatus' => PathIdentityStatus::LogicalFixtureOnly,
                ];

                continue;
            }

            $size = strlen($raw);
            if ($totalBytes + $size > $limits->maxTotalBytes) {
                $truncated = true;
                $diagnostics[] = "Total source byte limit ({$limits->maxTotalBytes}) reached at '{$entry['rel']}'.";
                break;
            }

            $totalBytes += $size;
            $files[$entry['rel']] = $raw;
        }

        usort(
            $rejectedEntries,
            static fn (array $a, array $b): int => strcmp($a['logicalPath'], $b['logicalPath']),
        );

        return [
            'rootRelativePath' => $normalizedRel,
            'files' => $files,
            'unique' => $unique,
            'rejectedEntries' => $rejectedEntries,
            'enumerationFailed' => $enumerationFailed,
            'truncated' => $truncated,
            'diagnostics' => $diagnostics,
        ];
    }

    /**
     * @param  array<string, true>  $visitedRealDirs
     * @param  list<array{rel: string, real: string}>  $discovered
     * @param  list<array{logicalPath: string, reason: string, pathIdentityStatus: PathIdentityStatus}>  $rejectedEntries
     * @param  list<string>  $diagnostics
     */
    private function scanDirectory(
        string $resolvedTarget,
        string $currentDir,
        string $relPrefix,
        array &$visitedRealDirs,
        array &$discovered,
        array &$rejectedEntries,
        bool &$enumerationFailed,
        array &$diagnostics,
        ExtractionLimits $limits, bool $sample,
    ): void {
        $entries = @scandir($currentDir);
        if ($entries === false) {
            $enumerationFailed = true;
            $displayRel = $relPrefix === '' ? '.' : $relPrefix;
            $diagnostics[] = "Failed to enumerate directory: {$displayRel}";

            return;
        }

        sort($entries, SORT_STRING);

        foreach ($entries as $name) {
            $limits->checkpoint();
            if ($name === '.' || $name === '..') {
                continue;
            }

            $rel = $relPrefix === '' ? $name : "{$relPrefix}/{$name}";
            if ($sample && ! mb_check_encoding($rel, 'UTF-8')) {
                throw new InvalidArgumentException('invalid_utf8_path');
            }
            $segments = explode('/', $rel);
            if ($this->hasIgnoredSegment($segments)) {
                if ($sample) {
                    $rejectedEntries[] = ['logicalPath' => $rel, 'reason' => 'excluded_directory', 'pathIdentityStatus' => PathIdentityStatus::LogicalFixtureOnly];
                }

                continue;
            }

            $fullPath = $currentDir.DIRECTORY_SEPARATOR.$name;

            if (is_link($fullPath)) {
                if ($sample) {
                    throw new InvalidArgumentException("symlink_rejected: {$rel}");
                }
                $linkReal = realpath($fullPath);
                if ($linkReal === false || ! self::isWithinRoot($resolvedTarget, $linkReal)) {
                    $diagnostics[] = "Rejected symlink escaping target root: {$rel}";
                    $rejectedEntries[] = [
                        'logicalPath' => $rel,
                        'reason' => 'symlink_escape_rejected',
                        'pathIdentityStatus' => PathIdentityStatus::Indeterminate,
                    ];

                    continue;
                }

                if (is_dir($linkReal)) {
                    if (isset($visitedRealDirs[$linkReal])) {
                        $diagnostics[] = "Rejected cyclic directory symlink: {$rel}";
                        $rejectedEntries[] = [
                            'logicalPath' => $rel,
                            'reason' => 'symlink_cycle_rejected',
                            'pathIdentityStatus' => PathIdentityStatus::Indeterminate,
                        ];

                        continue;
                    }

                    $visitedRealDirs[$linkReal] = true;
                    $this->scanDirectory(
                        resolvedTarget: $resolvedTarget,
                        currentDir: $linkReal,
                        relPrefix: $rel,
                        visitedRealDirs: $visitedRealDirs,
                        discovered: $discovered,
                        rejectedEntries: $rejectedEntries,
                        enumerationFailed: $enumerationFailed,
                        diagnostics: $diagnostics,
                        limits: $limits, sample: $sample,
                    );

                    continue;
                }
            }

            if (is_dir($fullPath)) {
                $dirReal = realpath($fullPath);
                if ($dirReal === false || ! self::isWithinRoot($resolvedTarget, $dirReal)) {
                    $enumerationFailed = true;
                    $diagnostics[] = "Rejected directory outside target root: {$rel}";

                    continue;
                }

                if (isset($visitedRealDirs[$dirReal])) {
                    continue;
                }
                $visitedRealDirs[$dirReal] = true;

                $this->scanDirectory(
                    resolvedTarget: $resolvedTarget,
                    currentDir: $dirReal,
                    relPrefix: $rel,
                    visitedRealDirs: $visitedRealDirs,
                    discovered: $discovered,
                    rejectedEntries: $rejectedEntries,
                    enumerationFailed: $enumerationFailed,
                    diagnostics: $diagnostics,
                    limits: $limits, sample: $sample,
                );

                continue;
            }

            $realFile = realpath($fullPath);
            if ($realFile === false || ! is_file($realFile) || ! self::isWithinRoot($resolvedTarget, $realFile)) {
                $diagnostics[] = "Rejected unreadable or escaping file: {$rel}";
                $rejectedEntries[] = [
                    'logicalPath' => $rel,
                    'reason' => 'unreadable_or_escaping_file',
                    'pathIdentityStatus' => PathIdentityStatus::Indeterminate,
                ];

                continue;
            }

            $discovered[] = ['rel' => $rel, 'real' => $realFile];
        }
    }

    /**
     * @param  list<string>  $segments
     */
    private function hasIgnoredSegment(array $segments): bool
    {
        foreach ($segments as $segment) {
            if (in_array($segment, self::IGNORED_DIRECTORIES, true)) {
                return true;
            }
        }

        return false;
    }

    private static function isWithinRoot(string $root, string $candidate): bool
    {
        $normRoot = rtrim(str_replace('\\', '/', $root), '/');
        $normCand = rtrim(str_replace('\\', '/', $candidate), '/');

        if ($normRoot === $normCand) {
            return true;
        }

        return str_starts_with($normCand, $normRoot.'/');
    }
}
