<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Matching;

use InvalidArgumentException;

/**
 * Isolated G2 KARI-to-graph-node matcher reused from G2-I01-PREP reference/KariNodeMatcher.php.
 *
 * No Laravel/DB persistence, no K1 rescanning.
 * Preserves every input location independently (never keys by KARI code) and rejects
 * cross-snapshot matches as `stale`.
 *
 * @phpstan-type SnapshotArray array{project_id: string, import_id: string, revision: string, manifest_sha256: string}
 * @phpstan-type NodeArray array{id: string, type: 'FILE'|'CLASS'|'FUNCTION'|'METHOD', path: string, start_line: int, end_line: int}
 * @phpstan-type MatchResultArray array{
 *     input_index: int,
 *     import_id: string,
 *     code: string,
 *     file: string,
 *     target_line: int,
 *     status: 'linked'|'ambiguous'|'out_of_scope'|'unmatched'|'stale',
 *     match_level: 'direct'|'enclosing_fallback'|null,
 *     node_ids: list<string>,
 *     precision: string|null,
 *     basis: string,
 *     reason: string|null,
 * }
 */
final class KariNodeMatcher
{
    /** @var array<string, int> */
    private const RANK = ['FILE' => 0, 'CLASS' => 1, 'FUNCTION' => 2, 'METHOD' => 2];

    /** @var array<string, list<NodeArray>> */
    private array $nodesByPath = [];

    /** @var array<string, list<string>> */
    private array $lines = [];

    /** @var SnapshotArray */
    private readonly array $graphSnapshot;

    /** @var array<string, string> */
    private readonly array $graphScope;

    /**
     * @param  array<string, mixed>  $graph
     * @param  array<string, mixed>  $sourceSnapshot
     * @param  array<string, mixed>  $sourceBytes
     */
    public function __construct(array $graph, array $sourceSnapshot, array $sourceBytes)
    {
        $validatedGraphSnapshot = $this->validateSnapshot($graph['snapshot'] ?? null);
        $validatedSourceSnapshot = $this->validateSnapshot($sourceSnapshot);
        self::need($this->sameSnapshot($validatedGraphSnapshot, $validatedSourceSnapshot), 'source_snapshot_mismatch');

        self::need(
            is_array($graph['scope'] ?? null)
            && is_array($graph['file_sha256'] ?? null)
            && is_array($graph['nodes'] ?? null)
            && array_is_list($graph['nodes']),
            'graph_shape',
        );

        /** @var array<string, string> $validatedScope */
        $validatedScope = [];
        foreach ($graph['scope'] as $path => $scope) {
            self::need(
                self::safePath($path)
                && is_string($scope)
                && in_array($scope, ['parsed', 'unsupported_language', 'excluded_path', 'parse_failed'], true),
                'scope_shape',
            );
            /** @var string $path */
            $validatedScope[$path] = $scope;
        }

        // Digests are supplied by a trusted boundary adapter, not inferred from K1 markers.
        /** @var array<string, string> $fileSha256 */
        $fileSha256 = [];
        foreach ($graph['file_sha256'] as $path => $digest) {
            self::need(self::safePath($path) && self::digest($digest), 'file_digest_shape');
            /** @var string $path */
            /** @var string $digest */
            $fileSha256[$path] = $digest;
        }

        foreach ($sourceBytes as $path => $bytes) {
            self::need(
                self::safePath($path)
                && is_string($bytes)
                && isset($fileSha256[$path])
                && hash_equals($fileSha256[$path], hash('sha256', $bytes)),
                'source_digest_mismatch',
            );
            /** @var string $path */
            if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
                $bytes = substr($bytes, 3);
            }
            self::need(preg_match('//u', $bytes) === 1, 'invalid_source_utf8');
            $this->lines[$path] = explode("\n", $bytes); // same split and trim as MarkerScanner
        }

        $seen = [];
        foreach ($graph['nodes'] as $node) {
            self::need(
                is_array($node)
                && is_string($node['id'] ?? null) && $node['id'] !== ''
                && ! isset($seen['id:'.$node['id']])
                && is_string($node['type'] ?? null) && isset(self::RANK[$node['type']])
                && self::safePath($node['path'] ?? null)
                && ($validatedScope[$node['path']] ?? null) === 'parsed'
                && isset($this->lines[$node['path']])
                && is_int($node['start_line'] ?? null)
                && is_int($node['end_line'] ?? null)
                && $node['start_line'] >= 1
                && $node['end_line'] >= $node['start_line'],
                'invalid_node',
            );

            /** @var NodeArray $validatedNode */
            $validatedNode = [
                'id' => $node['id'],
                'type' => $node['type'],
                'path' => $node['path'],
                'start_line' => $node['start_line'],
                'end_line' => $node['end_line'],
            ];

            $lines = $this->lines[$validatedNode['path']];
            $lineCount = count($lines) - (end($lines) === '' ? 1 : 0);
            self::need($validatedNode['end_line'] <= $lineCount, 'node_range');

            $seen['id:'.$validatedNode['id']] = true;
            $this->nodesByPath[$validatedNode['path']][] = $validatedNode;
        }

        foreach ($validatedScope as $path => $scope) {
            self::need($scope !== 'parsed' || isset($this->lines[$path]), 'parsed_source_missing');
        }

        $this->graphSnapshot = $validatedGraphSnapshot;
        $this->graphScope = $validatedScope;
    }

    /**
     * K1's line is already the target code line. Preserve individual locations, never key by code.
     *
     * @param  array<string, mixed>  $k1
     * @param  array<string, mixed>  $markerSnapshot
     * @return list<MatchResultArray>
     */
    public function matchAll(array $k1, array $markerSnapshot): array
    {
        $validatedMarkerSnapshot = $this->validateSnapshot($markerSnapshot);
        self::need(is_array($k1['markers'] ?? null) && array_is_list($k1['markers']), 'marker_list');

        $results = [];
        $index = 0;
        foreach ($k1['markers'] as $marker) {
            self::need(is_array($marker), 'marker_shape');
            $results[] = ['input_index' => $index] + $this->matchOne($marker, $validatedMarkerSnapshot);
            $index++;
        }

        return $results;
    }

    /**
     * @param  array<mixed, mixed>  $marker
     * @param  SnapshotArray  $snapshot
     * @return array{
     *     import_id: string,
     *     code: string,
     *     file: string,
     *     target_line: int,
     *     status: 'linked'|'ambiguous'|'out_of_scope'|'unmatched'|'stale',
     *     match_level: 'direct'|'enclosing_fallback'|null,
     *     node_ids: list<string>,
     *     precision: string|null,
     *     basis: string,
     *     reason: string|null,
     * }
     */
    private function matchOne(array $marker, array $snapshot): array
    {
        self::need(
            is_string($marker['code'] ?? null) && preg_match('/\AQ-[0-9]{3}\z/', $marker['code']) === 1
            && self::safePath($marker['file'] ?? null)
            && is_int($marker['line'] ?? null) && $marker['line'] >= 1
            && is_string($marker['snippet'] ?? null) && $marker['snippet'] !== ''
            && self::digest($marker['snippet_hash'] ?? null)
            && (! array_key_exists('marker_present', $marker) || is_bool($marker['marker_present'])),
            'marker_shape',
        );

        /** @var string $code */
        $code = $marker['code'];
        /** @var string $path */
        $path = $marker['file'];
        /** @var int $line */
        $line = $marker['line'];
        /** @var string $snippet */
        $snippet = $marker['snippet'];
        /** @var string $snippetHash */
        $snippetHash = $marker['snippet_hash'];

        if (! $this->sameSnapshot($this->graphSnapshot, $snapshot)) {
            return self::makeResult($snapshot['import_id'], $code, $path, $line, 'stale', 'snapshot_mismatch', 'snapshot_mismatch');
        }

        $scope = $this->graphScope[$path] ?? null;
        // Scope classification is supplied by G1 evidence; absence does not prove exclusion.
        if (in_array($scope, ['unsupported_language', 'excluded_path'], true)) {
            return self::makeResult($snapshot['import_id'], $code, $path, $line, 'out_of_scope', 'declared_scope_exclusion', $scope);
        }
        if ($scope === 'parse_failed') {
            return self::makeResult($snapshot['import_id'], $code, $path, $line, 'unmatched', 'in_scope_lookup_failed', 'parse_failed');
        }
        if ($scope !== 'parsed' || ! isset($this->lines[$path])) {
            return self::makeResult($snapshot['import_id'], $code, $path, $line, 'unmatched', 'in_scope_lookup_failed', 'source_or_scope_unverified');
        }
        if (! array_key_exists($line - 1, $this->lines[$path])) {
            return self::makeResult($snapshot['import_id'], $code, $path, $line, 'unmatched', 'in_scope_lookup_failed', 'line_out_of_range');
        }

        $actual = trim($this->lines[$path][$line - 1]);
        if ($actual !== $snippet || ! hash_equals($snippetHash, hash('sha256', $actual))) {
            return self::makeResult($snapshot['import_id'], $code, $path, $line, 'unmatched', 'in_scope_lookup_failed', 'snippet_hash_mismatch');
        }

        $best = -1;
        $chosen = [];
        foreach ($this->nodesByPath[$path] ?? [] as $node) {
            if ($node['start_line'] <= $line && $line <= $node['end_line']) {
                $rank = self::RANK[$node['type']];
                if ($rank > $best) {
                    $best = $rank;
                    $chosen = [];
                }
                if ($rank === $best) {
                    $chosen[] = $node;
                }
            }
        }

        if ($chosen === []) {
            return self::makeResult($snapshot['import_id'], $code, $path, $line, 'unmatched', 'in_scope_lookup_failed', 'no_containing_node');
        }

        /** @var list<string> $ids */
        $ids = array_column($chosen, 'id');
        sort($ids, SORT_STRING);

        $types = array_values(array_unique(array_column($chosen, 'type')));
        $precision = count($types) === 1 ? strtolower($types[0]) : null;
        $level = $best === 2 ? 'direct' : 'enclosing_fallback';

        if (count($ids) > 1) {
            return self::makeResult($snapshot['import_id'], $code, $path, $line, 'ambiguous', 'same_rank_containment', 'multiple_containing_nodes', $ids, $level, $precision);
        }

        // Do not infer a constant AST from a class fallback. Generic basis is a proposal.
        $basis = $best === 2 ? 'same_snapshot_containment' : 'enclosing_'.$precision.'_fallback';

        return self::makeResult($snapshot['import_id'], $code, $path, $line, 'linked', $basis, null, $ids, $level, $precision);
    }

    /**
     * @param  'linked'|'ambiguous'|'out_of_scope'|'unmatched'|'stale'  $status
     * @param  list<string>  $nodeIds
     * @param  'direct'|'enclosing_fallback'|null  $matchLevel
     * @return array{
     *     import_id: string,
     *     code: string,
     *     file: string,
     *     target_line: int,
     *     status: 'linked'|'ambiguous'|'out_of_scope'|'unmatched'|'stale',
     *     match_level: 'direct'|'enclosing_fallback'|null,
     *     node_ids: list<string>,
     *     precision: string|null,
     *     basis: string,
     *     reason: string|null,
     * }
     */
    private static function makeResult(
        string $importId,
        string $code,
        string $file,
        int $targetLine,
        string $status,
        string $basis,
        ?string $reason = null,
        array $nodeIds = [],
        ?string $matchLevel = null,
        ?string $precision = null,
    ): array {
        return [
            'import_id' => $importId,
            'code' => $code,
            'file' => $file,
            'target_line' => $targetLine,
            'status' => $status,
            'match_level' => $matchLevel,
            'node_ids' => $nodeIds,
            'precision' => $precision,
            'basis' => $basis,
            'reason' => $reason,
        ];
    }

    /**
     * @return SnapshotArray
     */
    private function validateSnapshot(mixed $snapshot): array
    {
        self::need(is_array($snapshot), 'snapshot_shape');
        foreach (['project_id', 'import_id', 'revision'] as $key) {
            self::need(is_string($snapshot[$key] ?? null) && $snapshot[$key] !== '', 'snapshot_shape');
        }
        self::need(self::digest($snapshot['manifest_sha256'] ?? null), 'snapshot_shape');

        /** @var SnapshotArray $validated */
        $validated = [
            'project_id' => $snapshot['project_id'],
            'import_id' => $snapshot['import_id'],
            'revision' => $snapshot['revision'],
            'manifest_sha256' => $snapshot['manifest_sha256'],
        ];

        return $validated;
    }

    /**
     * @param  SnapshotArray  $a
     * @param  SnapshotArray  $b
     */
    private function sameSnapshot(array $a, array $b): bool
    {
        foreach (['project_id', 'import_id', 'revision', 'manifest_sha256'] as $key) {
            if ($a[$key] !== $b[$key]) {
                return false;
            }
        }

        return true;
    }

    private static function safePath(mixed $path): bool
    {
        return is_string($path)
            && $path !== ''
            && preg_match('//u', $path) === 1
            && ! str_contains($path, "\0")
            && ! str_contains($path, '\\')
            && ! str_contains($path, ':')
            && array_intersect(explode('/', $path), ['', '.', '..']) === [];
    }

    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    private static function need(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new InvalidArgumentException($message);
        }
    }
}
