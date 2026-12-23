<?php

declare(strict_types=1);

namespace App\MosaicCode\Evidence;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Domain-agnostic indexer for README, specs, docs, and PR/Issue/meeting records
 * inside an imported repository snapshot.
 *
 * Never executes files, skips symlinks and excluded directories, enforces strict
 * count/size caps, and does not memorize business or facility names.
 */
final class RepoEvidenceIndexer
{
    /** @var list<string> */
    private const IGNORED_DIRS = ['.git', 'vendor', 'node_modules', 'storage', 'bootstrap'];

    /** @var list<string> */
    private const DOC_DIRS = ['docs', 'doc', 'specs', 'spec', 'records'];

    /** @var list<string> */
    private const EXTENSIONS = ['md', 'markdown', 'txt'];

    public function __construct(
        private readonly int $maxFiles = 200,
        private readonly int $maxBytesPerFile = 262_144,
        private readonly int $maxTotalBytes = 4_194_304,
    ) {}

    /**
     * @return list<array{
     *     path: string,
     *     path_sha256: string,
     *     doc_kind: string,
     *     title: string,
     *     content: string,
     *     content_sha256: string,
     *     declared_version: ?string,
     *     declared_scope: ?string,
     *     metadata_json: array<string, string>,
     * }>
     */
    public function collect(string $root): array
    {
        $resolvedRoot = realpath($root);
        if ($resolvedRoot === false || ! is_dir($resolvedRoot)) {
            return [];
        }

        $base = rtrim(str_replace('\\', '/', $resolvedRoot), '/').'/';
        $paths = [];

        $rootEntries = @scandir($resolvedRoot);
        if (is_array($rootEntries)) {
            sort($rootEntries, SORT_STRING);
            foreach ($rootEntries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $resolvedRoot.DIRECTORY_SEPARATOR.$entry;
                if (is_link($full) || ! is_file($full)) {
                    continue;
                }
                if (preg_match('/\A(?:readme|spec|design|decisions?|architecture|changelog)(?:[._-][a-z0-9_-]+)?\.(?:md|markdown|txt)\z/i', $entry) === 1) {
                    $paths[$entry] = $full;
                }
            }
        }

        foreach (self::DOC_DIRS as $dirName) {
            $dirPath = $resolvedRoot.DIRECTORY_SEPARATOR.$dirName;
            if (! is_dir($dirPath) || is_link($dirPath)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dirPath, FilesystemIterator::SKIP_DOTS),
            );
            /** @var SplFileInfo $info */
            foreach ($iterator as $info) {
                if (! $info->isFile() || $info->isLink()) {
                    continue;
                }
                $ext = strtolower($info->getExtension());
                if (! in_array($ext, self::EXTENSIONS, true)) {
                    continue;
                }
                $full = str_replace('\\', '/', $info->getPathname());
                $rel = str_starts_with($full, $base) ? substr($full, strlen($base)) : $info->getFilename();
                if ($this->hasIgnoredSegment($rel)) {
                    continue;
                }
                $paths[$rel] = $info->getPathname();
            }
        }

        ksort($paths, SORT_STRING);

        $documents = [];
        $totalBytes = 0;
        foreach ($paths as $rel => $fullPath) {
            if (count($documents) >= $this->maxFiles) {
                break;
            }
            $size = @filesize($fullPath);
            if (! is_int($size) || $size > $this->maxBytesPerFile) {
                continue;
            }
            if ($totalBytes + $size > $this->maxTotalBytes) {
                break;
            }
            $content = @file_get_contents($fullPath);
            if (! is_string($content) || ! mb_check_encoding($content, 'UTF-8')) {
                continue;
            }
            $totalBytes += strlen($content);
            $meta = $this->parseHeaderMetadata($content);

            $documents[] = [
                'path' => $rel,
                'path_sha256' => hash('sha256', $rel),
                'doc_kind' => $this->classifyDocKind($rel),
                'title' => $this->extractTitle($content, $rel),
                'content' => $content,
                'content_sha256' => hash('sha256', $content),
                'declared_version' => $this->extractDeclaredVersion($content, $meta),
                'declared_scope' => $this->extractDeclaredScope($meta),
                'metadata_json' => $meta,
            ];
        }

        return $documents;
    }

    /**
     * @param  array<string, string>  $configSourcesByPath
     * @return array{declared_version: ?string, declared_scope: ?string}
     */
    public function detectConfigContext(array $configSourcesByPath): array
    {
        $versions = [];
        $scopes = [];
        foreach ($configSourcesByPath as $source) {
            if (preg_match_all("/['\"](?:version|app_version|spec_version)['\"]\s*=>\s*['\"]([^'\"]+)['\"]/", $source, $vm) > 0) {
                foreach ($vm[1] as $v) {
                    $trimmed = trim($v);
                    if ($trimmed !== '') {
                        $versions[$trimmed] = true;
                    }
                }
            }
            if (preg_match_all("/['\"](?:facility|scope|tenant|target_scope)['\"]\s*=>\s*['\"]([^'\"]+)['\"]/", $source, $sm) > 0) {
                foreach ($sm[1] as $s) {
                    $trimmed = trim($s);
                    if ($trimmed !== '') {
                        $scopes[$trimmed] = true;
                    }
                }
            }
        }

        return [
            'declared_version' => count($versions) === 1 ? array_key_first($versions) : null,
            'declared_scope' => count($scopes) === 1 ? array_key_first($scopes) : null,
        ];
    }

    private function classifyDocKind(string $relPath): string
    {
        $lower = strtolower($relPath);
        if (str_starts_with(basename($lower), 'readme')) {
            return 'readme';
        }
        if (preg_match('#(?:^|/)prs?/|/\bpr-\d+|\bpr-\d+#i', $lower) === 1) {
            return 'pr';
        }
        if (preg_match('#(?:^|/)issues?/|/\bissue-\d+|\bissue-\d+#i', $lower) === 1) {
            return 'issue';
        }
        if (preg_match('#(?:^|/)meetings?/|/\bminutes?/|議事#iu', $lower) === 1) {
            return 'meeting';
        }

        return 'spec';
    }

    private function extractTitle(string $content, string $fallbackPath): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $content) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (str_starts_with($trimmed, '#')) {
                $title = trim(ltrim($trimmed, '#'));
                if ($title !== '') {
                    return mb_substr($title, 0, 250);
                }
            }

            return mb_substr($trimmed, 0, 250);
        }

        return basename($fallbackPath);
    }

    /**
     * @return array<string, string>
     */
    private function parseHeaderMetadata(string $content): array
    {
        $meta = [];
        $lines = array_slice(preg_split("/\r\n|\n|\r/", $content) ?: [], 0, 25);
        foreach ($lines as $line) {
            if (preg_match('/^\s*[-*]\s*([^:：]{1,32})\s*[:：]\s*(.+?)\s*$/u', $line, $m) === 1) {
                $key = mb_strtolower(trim($m[1]));
                $val = trim($m[2]);
                if ($key !== '' && $val !== '') {
                    $meta[$key] = mb_substr($val, 0, 128);
                }
            }
        }

        return $meta;
    }

    /**
     * @param  array<string, string>  $meta
     */
    private function extractDeclaredVersion(string $content, array $meta): ?string
    {
        foreach (['対象版', '版', 'version', 'target_version', 'spec_version'] as $k) {
            if (! isset($meta[$k])) {
                continue;
            }
            if (preg_match('/\b(v\d+(?:\.\d+)*)\b/i', $meta[$k], $m) === 1) {
                return strtolower($m[1]);
            }

            return mb_substr($meta[$k], 0, 64);
        }

        $firstLine = trim((string) strtok($content, "\r\n"));
        if (preg_match('/\[(v\d+(?:\.\d+)*)\]/i', $firstLine, $m) === 1) {
            return strtolower($m[1]);
        }

        return null;
    }

    /**
     * @param  array<string, string>  $meta
     */
    private function extractDeclaredScope(array $meta): ?string
    {
        foreach (['対象施設', '施設', '対象範囲', 'scope', 'facility', 'tenant', 'target_scope'] as $k) {
            if (! isset($meta[$k])) {
                continue;
            }
            $raw = $meta[$k];
            if (preg_match('/\A([a-z0-9][a-z0-9._-]{1,63})\b/i', $raw, $m) === 1) {
                return strtolower($m[1]);
            }

            return mb_substr($raw, 0, 128);
        }

        return null;
    }

    private function hasIgnoredSegment(string $relPath): bool
    {
        foreach (explode('/', str_replace('\\', '/', $relPath)) as $seg) {
            if (in_array($seg, self::IGNORED_DIRS, true)) {
                return true;
            }
        }

        return false;
    }
}
