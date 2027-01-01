<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Extractor;

use App\MosaicCode\Graph\PathIdentityStatus;
use App\MosaicCode\Graph\SnapshotId;
use InvalidArgumentException;
use Throwable;

/** G0 §2. Sample folders only. No K2 identity claim or import lookup. */
final readonly class SampleGraphExtractor
{
    public const VERSION = 'g1-sample-1';

    public function __construct(
        private DirectorySourceLoader $loader = new DirectorySourceLoader,
        private PhpProjectGraphExtractor $extractor = new PhpProjectGraphExtractor,
    ) {}

    /** @return array<string,mixed> */
    public function extract(string $root, SnapshotId $snapshot, ExtractionLimits $limits = new ExtractionLimits): array
    {
        $budget = $limits->start();
        try {
            $input = $this->loader->load($root, $snapshot->rootPath, $budget, sample: true);
            $result = $this->extractor->extractFromSources(
                snapshot: $snapshot, rawFilesByRelativePath: $input['files'], limits: $budget,
                initialTruncated: $input['truncated'], initialDiagnostics: $input['diagnostics'],
                pathIdentityStatus: $input['unique'] ? PathIdentityStatus::ResolvedUnique : PathIdentityStatus::LogicalFixtureOnly,
                rejectedEntries: $input['rejectedEntries'], enumerationFailed: $input['enumerationFailed'], sample: true,
            );
            $data = $this->normalizeWithNodeKeyMap($result)['graph'];
            $budget->checkpoint();

            return $data;
        } catch (ExtractionTimeout $e) {
            return self::failure($e->getMessage(), true);
        } catch (InvalidArgumentException $e) {
            return self::failure($e->getMessage());
        } catch (Throwable $e) {
            return self::failure('extraction_failed: '.$e::class);
        }
    }

    /** @return array<string,mixed> */
    public static function failure(string $reason, bool $truncated = false): array
    {
        return ['nodes' => [], 'edges' => [], 'coverage' => [
            'status' => 'failed', 'scope' => 'app/*.php', 'truncated' => $truncated, 'diagnostics' => [$reason],
            'requested_paths' => [], 'parsed_paths' => [], 'excluded_paths' => [], 'unsupported' => [],
            'failed_paths' => [], 'unanalyzed_paths' => [], 'unresolved_references' => [],
        ]];
    }

    /**
     * Keep the raw node reference and the G0 storage key from the same extraction.
     * The map is internal and scoped to this extraction; it must not be serialized
     * with the graph or used to resolve nodes of a different run.
     *
     * @internal
     *
     * @return array{graph: array<string, mixed>, node_keys_by_raw_id: array<string, string>}
     */
    public function normalizeWithNodeKeyMap(PhpGraphExtractionResult $result, string $scope = 'app/*.php'): array
    {
        $data = $result->toArray();
        $data['schema_version'] = '0.1';
        $data['extractor']['version'] = self::VERSION;
        $data['snapshot']['analysis_manifest_sha256'] = $result->manifestSha256;
        $data['snapshot']['manifest_sha256'] = null;

        $coverage = &$data['coverage'];
        $coverage['scope'] = $scope;
        $coverage['dvb_verdict'] = $coverage['verdict'];
        unset($coverage['verdict'], $coverage['claimed_status']);
        $coverage['unsupported'] = [];
        $excluded = $coverage['excluded_paths'];
        $coverage['excluded_paths'] = [];
        foreach ($excluded as $item) {
            $coverage[str_starts_with($item['reason'], 'non_php_') ? 'unsupported' : 'excluded_paths'][] = $item;
        }

        // DVB reports a failed file independently. G0 allows the verified remainder to be partial.
        $report = $result->verificationReport;
        if ($report->allViolations !== [] || ! $report->appliesTo($result->graph, $result->manifest, $result->coverageReport)
            || $result->parsedFileCount() === 0 || $data['nodes'] === []) {
            $coverage['status'] = 'failed';
            $coverage['diagnostics'][] = $report->allViolations === [] ? 'no_valid_graph' : 'verification_failed';
            $data['nodes'] = $data['edges'] = [];
            unset($data['summary']);

            return ['graph' => $data, 'node_keys_by_raw_id' => []];
        }
        $coverage['status'] = $report->declaredScopeCoveragePassed ? 'complete_for_declared_scope' : 'partial';
        $ids = [];
        $seen = [];
        $counts = [];
        foreach ($data['nodes'] as &$node) {
            $tuple = [$node['type'], $node['path'], $node['name'], $node['start_line'], $node['end_line']];
            [$key] = self::key('node', $tuple, $counts, $seen);
            $ids[$node['id']] = $key;
            $node['id'] = $key;
        }
        unset($node);
        foreach ($data['edges'] as &$edge) {
            $edge['source'] = $ids[$edge['source']];
            $edge['target'] = $ids[$edge['target']];
            if ($edge['site'] !== null) {
                $edge['site']['line'] = $edge['site']['start_line'];
            }
            $tuple = [$edge['type'], $edge['source'], $edge['target'], $edge['site']['path'] ?? null,
                $edge['site']['start_line'] ?? null, $edge['site']['end_line'] ?? null];
            [$edge['id'], $ordinal] = self::key('edge', $tuple, $counts, $seen);
            if ($edge['site'] !== null) {
                $edge['site']['ordinal'] = $ordinal;
            }
        }

        return ['graph' => $data, 'node_keys_by_raw_id' => $ids];
    }

    // Ordered JSON tuples preserve boundaries, byte case, null and integer types.
    private static function key(string $kind, array $tuple, array &$counts, array &$seen): array
    {
        $group = json_encode([$kind, $tuple], JSON_THROW_ON_ERROR);
        $ordinal = $counts[$group] = ($counts[$group] ?? 0) + 1;
        $key = hash('sha256', json_encode([$kind, $tuple, $ordinal], JSON_THROW_ON_ERROR));
        if (isset($seen[$key])) {
            throw new InvalidArgumentException('duplicate_graph_key');
        }
        $seen[$key] = true;

        return [$key, $ordinal];
    }
}
