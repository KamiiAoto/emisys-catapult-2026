<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\Extractor\DirectorySourceLoader;
use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\Extractor\SampleGraphExtractor;
use App\MosaicCode\Graph\Matching\G1GraphKariMatcher;
use App\MosaicCode\Graph\PathIdentityStatus;
use App\MosaicCode\Graph\SnapshotId;
use App\Services\MarkerScanner;
use Tests\TestCase;

final class G6NodeKeyMappingTest extends TestCase
{
    public function test_same_extraction_maps_raw_g2_ids_to_the_existing_g1_storage_keys(): void
    {
        $root = dirname(__DIR__, 3);
        $path = 'samples/reservation-app/marked';
        $snapshot = new SnapshotId('p', '1', '1', 'marked', $path);
        $limits = new ExtractionLimits;
        $budget = $limits->start();
        $input = (new DirectorySourceLoader)->load($root, $path, $budget, sample: true);
        $raw = (new PhpProjectGraphExtractor)->extractFromSources(
            snapshot: $snapshot,
            rawFilesByRelativePath: $input['files'],
            limits: $budget,
            initialTruncated: $input['truncated'],
            initialDiagnostics: $input['diagnostics'],
            pathIdentityStatus: $input['unique'] ? PathIdentityStatus::ResolvedUnique : PathIdentityStatus::LogicalFixtureOnly,
            rejectedEntries: $input['rejectedEntries'],
            enumerationFailed: $input['enumerationFailed'],
            sample: true,
        );

        $extractor = new SampleGraphExtractor;
        ['graph' => $graph, 'node_keys_by_raw_id' => $keys] = $extractor->normalizeWithNodeKeyMap($raw);
        self::assertSame($extractor->extract($root, $snapshot, $limits), $graph);
        self::assertArrayNotHasKey('node_keys_by_raw_id', $graph);
        self::assertSame(array_column($graph['nodes'], 'id'), array_values($keys));
        self::assertCount(count($keys), array_unique($keys));

        $nodes = array_column($graph['nodes'], null, 'id');
        $markers = (new MarkerScanner)->scan($root.'/'.$path);
        $matched = (new G1GraphKariMatcher($raw, $snapshot, $input['files']))
            ->matchAll($markers, $snapshot, $raw->manifestSha256);

        self::assertSame(7, $matched->summary['linked_direct'] + $matched->summary['linked_enclosing_fallback']);
        foreach ($matched->results as $row) {
            foreach ($row['node_ids'] as $rawId) {
                self::assertArrayHasKey($rawId, $keys);
                $node = $nodes[$keys[$rawId]];
                $summary = $matched->matchedNodes[$rawId];
                foreach (['type', 'name', 'path', 'start_line', 'end_line'] as $field) {
                    self::assertSame($summary[$field], $node[$field]);
                }
            }
        }
    }

    public function test_failed_extraction_returns_no_candidate_mapping(): void
    {
        $snapshot = new SnapshotId('p', '1', '1', 'empty', '.');
        $raw = (new PhpProjectGraphExtractor)->extractFromSources(
            snapshot: $snapshot,
            rawFilesByRelativePath: [],
            sample: true,
        );

        $result = (new SampleGraphExtractor)->normalizeWithNodeKeyMap($raw);
        self::assertSame('failed', $result['graph']['coverage']['status']);
        self::assertSame([], $result['graph']['nodes']);
        self::assertSame([], $result['node_keys_by_raw_id']);
    }
}
