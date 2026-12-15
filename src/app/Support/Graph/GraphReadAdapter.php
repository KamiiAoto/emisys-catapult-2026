<?php

declare(strict_types=1);

namespace App\Support\Graph;

use DomainException;

/** Normalization of the proposed G1/G6 read contract. No Eloquent or writes. */
final class GraphReadAdapter
{
    public static function id(mixed $v): int
    {
        if (is_string($v) && preg_match('/\A[1-9][0-9]{0,15}\z/D', $v)) {
            $v = (int) $v;
        }
        if (! is_int($v) || $v < 1 || $v > 9007199254740991) {
            throw new DomainException('invalid_db_integer');
        }

        return $v;
    }

    /** @param array<string,mixed> $import */
    public static function revision(array $import): string
    {
        if (is_string($import['commit_sha'] ?? null) && $import['commit_sha'] !== '') {
            return $import['commit_sha'];
        }
        if (is_string($import['manifest_sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $import['manifest_sha256'])) {
            return 'sha256:'.$import['manifest_sha256'];
        }
        throw new DomainException('missing_revision');
    }

    /** @return array<string,mixed> */
    public static function unavailable(string $status, ?array $snapshot, string $errorMessage = ''): array
    {
        if (
            ! in_array($status, ['not_generated', 'processing', 'failed'], true)
            || (($status === 'not_generated') !== ($snapshot === null))
            || ($status !== 'failed' && $errorMessage !== '')
        ) {
            throw new DomainException('invalid_unavailable');
        }

        return ['status' => $status, 'error_message' => $errorMessage, 'snapshot' => $snapshot, 'center' => null, 'nodes' => [], 'edges' => [], 'link' => null, 'coverage' => null, 'truncated' => false];
    }

    /** Select newest publishable succeeded run, otherwise newest non-legacy processing/failed run, from a single import. */
    public static function selectRun(array $rows, int $importId): ?array
    {
        $latest = $success = null;
        foreach ($rows as $row) {
            if (self::id($row['import_id']) !== $importId || ! in_array($row['status'], ['processing', 'succeeded', 'failed'], true)) {
                throw new DomainException('invalid_run_scope_or_status');
            }
            if (($row['extractor_version'] ?? null) === 'legacy') {
                continue;
            }
            $id = self::id($row['id']);
            if ($row['status'] === 'succeeded') {
                $hasCoverageStatus = array_key_exists('coverage_status', $row);
                $hasCoverageDetail = array_key_exists('coverage_detail', $row);
                $publishable = (! $hasCoverageStatus || in_array($row['coverage_status'], ['complete_for_declared_scope', 'partial'], true))
                    && (! $hasCoverageDetail || $row['coverage_detail'] !== null);
                if ($publishable && ($success === null || $id > self::id($success['id']))) {
                    $success = $row;
                }

                continue;
            }
            if ($latest === null || $id > self::id($latest['id'])) {
                $latest = $row;
            }
        }

        return $success ?? $latest;
    }

    /** Coverage detail format is an explicit integration prerequisite, not yet approved. */
    public static function coverage(string $status, mixed $detail): array
    {
        if (is_string($detail)) {
            $detail = json_decode($detail, true, 512, JSON_THROW_ON_ERROR);
        }
        if (! is_array($detail) || ! in_array($status, ['partial', 'complete_for_declared_scope'], true)) {
            throw new DomainException('invalid_coverage_detail');
        }
        if (array_key_exists('status', $detail) && $detail['status'] !== $status) {
            throw new DomainException('coverage_status_mismatch');
        }
        foreach (['unsupported', 'unresolved_references'] as $key) {
            if (! isset($detail[$key]) || ! is_array($detail[$key]) || ! array_is_list($detail[$key])) {
                throw new DomainException('missing_coverage_list');
            }
        }
        if ($status === 'complete_for_declared_scope' && ($detail['unresolved_references'] !== [] || ! empty($detail['diagnostics']))) {
            throw new DomainException('inconsistent_coverage');
        }

        return ['status' => $status, 'unsupported_count' => count($detail['unsupported']), 'unresolved_reference_count' => count($detail['unresolved_references'])];
    }

    /** @return array<string,mixed> */
    public static function node(array $row): array
    {
        return ['id' => self::id($row['id']), 'graph_run_id' => self::id($row['graph_run_id']), 'type' => $row['type'], 'name' => $row['name'], 'path' => $row['path'], 'start_line' => self::id($row['start_line']), 'end_line' => self::id($row['end_line'])];
    }

    /** @return array<string,mixed> */
    public static function edge(array $row): array
    {
        if (($row['site_path'] === null) !== ($row['site_line'] === null)) {
            throw new DomainException('incomplete_site');
        }

        return ['id' => self::id($row['id']), 'graph_run_id' => self::id($row['graph_run_id']), 'source' => self::id($row['source_node_id']), 'target' => self::id($row['target_node_id']), 'type' => $row['type'], 'status' => $row['status'], 'origin' => $row['origin'], 'site' => $row['site_path'] === null ? null : ['path' => $row['site_path'], 'line' => self::id($row['site_line'])]];
    }

    /** Aggregate complete G6 rows. No row is not the same as a negative match. */
    public static function link(array $rows, int $runId, array $location): ?array
    {
        if ($rows === []) {
            return null;
        }
        $first = $rows[0];
        $meta = ['status', 'match_level', 'precision', 'basis', 'reason'];
        $nodes = [];
        foreach ($rows as $row) {
            if (self::id($row['graph_run_id']) !== $runId || self::id($row['kari_location_id']) !== $location['id']) {
                throw new DomainException('link_scope_mismatch');
            }
            foreach ($meta as $key) {
                if (! array_key_exists($key, $row) || ! array_key_exists($key, $first) || $row[$key] !== $first[$key]) {
                    throw new DomainException('mixed_link_metadata');
                }
            }
            if ($row['node_id'] !== null) {
                $id = self::id($row['node_id']);
                if (isset($nodes[$id])) {
                    throw new DomainException('duplicate_link_node');
                }
                $nodes[$id] = true;
            }
        }
        $status = $first['status'];
        $count = count($nodes);
        if (! match ($status) {
            'linked' => count($rows) === 1 && $count === 1,
            'ambiguous' => $count >= 2 && count($rows) === $count,
            'unmatched', 'out_of_scope' => count($rows) === 1 && $count === 0,
            default => false,
        }) {
            throw new DomainException('invalid_link_rows');
        }

        return ['graph_run_id' => $runId, 'kari_location_id' => $location['id'], 'import_id' => $location['import_id'], 'status' => $status, 'match_level' => $first['match_level'], 'precision' => $first['precision'], 'reason' => $first['reason'], 'node_ids' => array_keys($nodes)];
    }
}
