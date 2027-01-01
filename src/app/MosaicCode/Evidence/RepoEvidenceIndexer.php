<?php

declare(strict_types=1);

namespace App\MosaicCode\Evidence;

use FilesystemIterator;
use PhpParser\Error;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;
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

    private const SCOPE_KEYS = ['対象施設', '施設', '対象範囲', 'scope', 'facility', 'tenant', 'target_scope'];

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
                $full = str_replace(DIRECTORY_SEPARATOR, '/', $info->getPathname());
                if (! str_starts_with($full, $base) || str_contains($full, '\\')) {
                    continue;
                }
                $rel = substr($full, strlen($base));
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
            // Preserve the exact path/hash pair, and do not spend the document budget on unsavable paths.
            if (! mb_check_encoding($rel, 'UTF-8') || mb_strlen($rel, 'UTF-8') > 1024) {
                continue;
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
                'metadata_json' => array_map(static fn (string $value): string => mb_substr($value, 0, 128), $meta),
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
        $productVersions = [];
        $productScopes = [];
        $auxVersions = [];
        $auxScopes = [];
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        foreach ($configSourcesByPath as $path => $source) {
            if (in_array($path, ['config/services.php', 'config/oauth.php', 'config/auth.php'], true)) {
                continue;
            }
            try {
                $statements = $parser->parse($source) ?? [];
            } catch (Error) {
                continue;
            }
            $return = end($statements);
            if (! $return instanceof Return_ || ! $return->expr instanceof Array_) {
                continue;
            }

            // サービスの入れ子やコメントを読まず、汎用キー単独はアプリ設定に限る。
            $fields = [];
            foreach ($return->expr->items as $item) {
                if ($item->key instanceof String_) {
                    $fields[$item->key->value][] = $item->value instanceof String_ ? $item->value->value : null;
                }
            }
            $product = in_array($path, ['config/app.php', 'config/product.php', 'config/spec.php'], true);
            $paired = isset($fields['version'])
                && (isset($fields['scope']) || isset($fields['facility']) || isset($fields['tenant']));
            foreach ($fields as $key => $values) {
                foreach ($values as $value) {
                    if (in_array($key, ['app_version', 'spec_version'], true) || (($product || $paired) && $key === 'version')) {
                        if ($product) {
                            $productVersions[] = $this->contextValue($value, 64);
                        } else {
                            $auxVersions[] = $this->contextValue($value, 64);
                        }
                    }
                    if ($key === 'target_scope' || (($product || $paired) && in_array($key, ['scope', 'facility', 'tenant'], true))) {
                        if ($product) {
                            $productScopes[] = $this->contextValue($value, 128);
                        } else {
                            $auxScopes[] = $this->contextValue($value, 128);
                        }
                    }
                }
            }
        }

        // 製品設定（app/product/spec）に対象宣言がある場合、矛盾・不正値・部分宣言も含めて
        // 補助設定へフォールバックせず、版と施設を異なる信頼階層から混ぜない。
        $hasProductDeclaration = $productVersions !== [] || $productScopes !== [];
        $versions = $hasProductDeclaration ? $productVersions : $auxVersions;
        $scopes = $hasProductDeclaration ? $productScopes : $auxScopes;

        return [
            'declared_version' => count(array_unique($versions)) === 1 ? $versions[0] : null,
            'declared_scope' => count(array_unique($scopes)) === 1 ? $scopes[0] : null,
        ];
    }

    private function contextValue(?string $value, int $limit): ?string
    {
        if ($value === null || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit || preg_match('/\p{C}/u', $value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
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
            if (preg_match('/^\s*[-*]\s*([^:：]{1,32})\s*[:：]\s*(.*?)\s*$/u', $line, $m) === 1) {
                $key = mb_strtolower(trim($m[1]));
                $val = trim($m[2]);
                if ($key !== '' && ($val !== '' || in_array($key, self::SCOPE_KEYS, true))) {
                    $meta[$key] = isset($meta[$key]) && $meta[$key] !== $val ? '' : $val;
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

            return $this->contextValue($meta[$k], 64);
        }

        $firstLine = trim((string) strtok($content, "\r\n"));
        if (preg_match('/\[(v\d+(?:\.\d+)*)\]/i', $firstLine, $m) === 1) {
            return $this->contextValue(strtolower($m[1]), 64);
        }

        return null;
    }

    /**
     * @param  array<string, string>  $meta
     */
    private function extractDeclaredScope(array $meta): ?string
    {
        $values = array_unique(array_intersect_key($meta, array_flip(self::SCOPE_KEYS)));

        return count($values) === 1 ? $this->contextValue(reset($values), 128) : null;
    }

    /** @param array<string, mixed>|null $metadata */
    public static function hasScopeDeclaration(?array $metadata): bool
    {
        return array_intersect(self::SCOPE_KEYS, array_keys($metadata ?? [])) !== [];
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
