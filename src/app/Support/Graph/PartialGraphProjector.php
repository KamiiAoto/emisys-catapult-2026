<?php

declare(strict_types=1);

namespace App\Support\Graph;

use DomainException;
use InvalidArgumentException;

/** Isolated reference, NOT a Laravel controller or production DB adapter. */
final class PartialGraphProjector
{
    private const TYPES = ['CONTAINS', 'CALLS'];

    private const NODE_TYPES = ['FILE', 'CLASS', 'FUNCTION', 'METHOD'];

    private static function require(bool $condition, string $reason): void
    {
        if (! $condition) {
            throw new DomainException($reason);
        }
    }

    private static function id(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= 9007199254740991;
    }

    private static function path(mixed $value): bool
    {
        return is_string($value) && $value !== '' && ! str_starts_with($value, '/')
            && ! str_contains($value, '\\') && ! str_contains($value, "\0")
            && ! preg_match('/^[A-Za-z]:/', $value)
            && ! array_intersect(explode('/', $value), ['', '.', '..']);
    }

    /** Normalized parameters; HTTP string parsing belongs to the controller. */
    public static function options(array $options): array
    {
        $defaults = ['direction' => 'both', 'edge_types' => self::TYPES, 'depth' => 2, 'max_nodes' => 20, 'max_edges' => 40];
        if (array_diff_key($options, $defaults)) {
            throw new InvalidArgumentException('unknown_option');
        }
        $o = $options + $defaults;
        if (! in_array($o['direction'], ['incoming', 'outgoing', 'both'], true)
            || ! is_array($o['edge_types']) || ! array_is_list($o['edge_types']) || ! $o['edge_types']) {
            throw new InvalidArgumentException('invalid_option');
        }
        $types = [];
        foreach ($o['edge_types'] as $type) {
            if (! in_array($type, self::TYPES, true) || in_array($type, $types, true)) {
                throw new InvalidArgumentException('invalid_edge_types');
            }
            $types[] = $type;
        }
        foreach (['depth' => [0, 3], 'max_nodes' => [1, 50], 'max_edges' => [1, 100]] as $key => [$min, $max]) {
            if (! is_int($o[$key]) || $o[$key] < $min || $o[$key] > $max) {
                throw new InvalidArgumentException('invalid_'.$key);
            }
        }

        return $o;
    }

    /**
     * Input: one fully loaded, authorized, succeeded run (trusted adapter to be built),
     * one location, and complete link result for that run and location. IDs are public
     * integers; each node/edge has internal graph_run_id, stripped from output.
     * Null link => link_pending. Other run states resolved by future query service.
     */
    public static function project(array $run, array $location, ?array $link, array $options = []): array
    {
        $o = self::options($options);
        foreach (['project_id', 'import_id', 'graph_run_id'] as $key) {
            self::require(self::id($run[$key] ?? null), 'invalid_run_scope');
        }
        foreach (['project_id', 'import_id'] as $key) {
            self::require(($location[$key] ?? null) === $run[$key], 'location_scope_mismatch');
        }
        self::require(self::id($location['id'] ?? null) && self::id($location['kari_id'] ?? null)
            && is_string($location['code'] ?? null) && $location['code'] !== '', 'invalid_location');
        self::require(($run['status'] ?? null) === 'succeeded' && is_string($run['revision'] ?? null), 'run_not_publishable');
        $coverage = $run['coverage'] ?? [];
        self::require(is_array($coverage) && in_array($coverage['status'] ?? null, ['complete_for_declared_scope', 'partial'], true), 'invalid_coverage');
        foreach (['unsupported_count', 'unresolved_reference_count'] as $key) {
            self::require(is_int($coverage[$key] ?? null) && $coverage[$key] >= 0, 'invalid_coverage_count');
        }
        self::require($coverage['status'] !== 'complete_for_declared_scope' || $coverage['unresolved_reference_count'] === 0, 'inconsistent_coverage');
        $snapshot = ['import_id' => $run['import_id'], 'graph_run_id' => $run['graph_run_id'], 'revision' => $run['revision']];
        $base = ['status' => 'succeeded', 'error_message' => '', 'snapshot' => $snapshot, 'center' => null, 'nodes' => [], 'edges' => [], 'link' => null, 'coverage' => null, 'truncated' => false];
        self::require(is_array($run['nodes'] ?? null) && array_is_list($run['nodes']) && is_array($run['edges'] ?? null) && array_is_list($run['edges']), 'invalid_graph_arrays');
        $nodes = [];
        foreach ($run['nodes'] as $n) {
            self::require(is_array($n) && ($n['graph_run_id'] ?? null) === $run['graph_run_id']
                && self::id($n['id'] ?? null) && ! isset($nodes[$n['id']])
                && in_array($n['type'] ?? null, self::NODE_TYPES, true)
                && is_string($n['name'] ?? null) && self::path($n['path'] ?? null)
                && self::id($n['start_line'] ?? null) && self::id($n['end_line'] ?? null)
                && $n['start_line'] <= $n['end_line'], 'invalid_node');
            $nodes[$n['id']] = array_intersect_key($n, array_flip(['id', 'type', 'name', 'path', 'start_line', 'end_line']));
        }
        $edges = [];
        foreach ($run['edges'] as $e) {
            self::require(is_array($e) && ($e['graph_run_id'] ?? null) === $run['graph_run_id']
                && self::id($e['id'] ?? null) && ! isset($edges[$e['id']])
                && self::id($e['source'] ?? null) && self::id($e['target'] ?? null)
                && isset($nodes[$e['source']], $nodes[$e['target']])
                && in_array($e['type'] ?? null, self::TYPES, true)
                && in_array($e['status'] ?? null, ['confirmed', 'candidate'], true)
                && is_string($e['origin'] ?? null) && $e['origin'] !== ''
                && ($e['status'] !== 'confirmed' || $e['origin'] === 'parser'), 'invalid_edge');
            $site = $e['site'] ?? null;
            if ($site !== null) {
                self::require(is_array($site) && self::path($site['path'] ?? null) && self::id($site['line'] ?? null), 'invalid_site');
                $site = ['path' => $site['path'], 'line' => $site['line']];
            }
            $edges[$e['id']] = array_intersect_key($e, array_flip(['id', 'source', 'target', 'type', 'status', 'origin'])) + ['site' => $site];
        }
        ksort($nodes, SORT_NUMERIC);
        ksort($edges, SORT_NUMERIC);
        $publicCoverage = array_intersect_key($coverage, array_flip(['status', 'unsupported_count', 'unresolved_reference_count']));
        if ($link === null) {
            return array_replace($base, ['coverage' => $publicCoverage]);
        }
        self::require(($link['graph_run_id'] ?? null) === $run['graph_run_id']
            && ($link['kari_location_id'] ?? null) === $location['id']
            && ($link['import_id'] ?? null) === $location['import_id'], 'link_scope_mismatch');
        $status = $link['status'] ?? null;
        self::require(in_array($status, ['linked', 'ambiguous', 'out_of_scope', 'unmatched'], true)
            && is_array($link['node_ids'] ?? null) && array_is_list($link['node_ids']), 'invalid_link');
        $seed = [];
        foreach ($link['node_ids'] as $id) {
            self::require(self::id($id) && isset($nodes[$id]) && ! isset($seed[$id]), 'invalid_link_node');
            $seed[$id] = true;
        }
        ksort($seed, SORT_NUMERIC);
        $count = count($seed);
        self::require(match ($status) {
            'linked' => $count === 1, 'ambiguous' => $count >= 2, default => $count === 0
        }, 'link_cardinality');
        $match = $link['match_level'] ?? '';
        $precision = $link['precision'] ?? '';
        $reason = $link['reason'] ?? '';
        self::require(is_string($match) && is_string($precision) && is_string($reason), 'invalid_link_fields');
        // G2 ambiguous metadata may be empty pending adapter agreement; never imply a confirmed center.
        self::require($status !== 'linked' || (in_array($match, ['direct', 'enclosing_fallback'], true) && $precision !== ''), 'invalid_link_match');
        self::require(! in_array($status, ['unmatched', 'out_of_scope'], true) || ($match === '' && $precision === '' && $reason !== ''), 'invalid_negative_link');
        self::require($status !== 'ambiguous' || in_array($match, ['', 'direct', 'enclosing_fallback'], true), 'invalid_ambiguous_match');
        if ($count > $o['max_nodes']) {
            throw new InvalidArgumentException('max_nodes_below_seed_count');
        }
        $publicLink = ['code' => $location['code'], 'status' => $status, 'match_level' => $match, 'precision' => $precision, 'reason' => $reason, 'node_ids' => array_keys($seed)];
        $base = array_replace($base, ['link' => $publicLink, 'coverage' => $publicCoverage, 'center' => $status === 'linked' ? array_key_first($seed) : null]);
        if (! $seed) {
            return $base;
        }
        $eligible = array_filter($edges, fn ($e) => in_array($e['type'], $o['edge_types'], true));
        $adj = [];
        foreach ($eligible as $e) {
            if ($o['direction'] !== 'incoming') {
                $adj[$e['source']][$e['target']] = true;
            }
            if ($o['direction'] !== 'outgoing') {
                $adj[$e['target']][$e['source']] = true;
            }
        }
        // Multi-source BFS, globally ordered by (distance, numeric public ID).
        // Expand at most depth layers and stop adding at the display node limit.
        $selected = $seed;
        $front = $seed;
        for ($d = 0; $d < $o['depth'] && $front && count($selected) < $o['max_nodes']; $d++) {
            $next = [];
            foreach ($front as $id => $_) {
                foreach ($adj[$id] ?? [] as $neighbor => $_unused) {
                    if (! isset($selected[$neighbor])) {
                        $next[$neighbor] = true;
                    }
                }
            }
            ksort($next, SORT_NUMERIC);
            $front = array_slice($next, 0, $o['max_nodes'] - count($selected), true);
            $selected += $front;
        }
        // Any outgoing boundary (in requested direction) means reachable nodes were omitted.
        $truncated = false;
        foreach ($selected as $id => $_) {
            if (array_diff_key($adj[$id] ?? [], $selected)) {
                $truncated = true;
                break;
            }
        }
        // Induced selected-type edges, including loops and parallel edges, even at depth 0.
        // Direction restricts discovery only. Edge cap is applied after endpoint filtering.
        $visibleEdges = array_filter($eligible, fn ($e) => isset($selected[$e['source']], $selected[$e['target']]));
        $truncated = $truncated || count($visibleEdges) > $o['max_edges'];
        $visibleEdges = array_slice($visibleEdges, 0, $o['max_edges'], true);

        return array_replace($base, [
            'nodes' => array_values(array_intersect_key($nodes, $selected)),
            'edges' => array_values($visibleEdges),
            'truncated' => $truncated,
        ]);
    }
}
