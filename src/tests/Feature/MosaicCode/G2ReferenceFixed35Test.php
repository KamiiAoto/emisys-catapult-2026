<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\Matching\KariNodeMatcher;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reuses all 35 fixed tests from G2-I01-PREP (tests/run.php) against KariNodeMatcher.
 *
 * IMPORTANT DISTINCTION:
 * This suite exercises the handcrafted reference graph from G2-I01-PREP/fixtures/graph.json
 * with exact expectations preserved unchanged (10 C4 reference-graph cases + 25 synthetic controls).
 * Real G1 extractor + live K1 integration is verified separately in G2RealG1K1IntegrationTest.
 */
final class G2ReferenceFixed35Test extends TestCase
{
    private const REFERENCE_SNAPSHOT = [
        'project_id' => 'c4-fixture',
        'import_id' => 'marked-fixture',
        'revision' => '0d7ade35514850cf0bd598be8df33e47dff321d3:marked',
        'manifest_sha256' => '7c6799164e0858f582f4edc3f420487a1488a3e5ec9ca7ea5de30a8479e06520',
    ];

    /** @var array<string, mixed> */
    private array $graph;

    /** @var array<string, mixed> */
    private array $k1;

    /** @var array<string, string> */
    private array $bytes;

    /** @var array<string, mixed> */
    private array $q001;

    /** @var array<string, mixed> */
    private array $q004;

    protected function setUp(): void
    {
        parent::setUp();

        $sampleRoot = dirname(__DIR__, 3).'/samples/reservation-app';
        $this->graph = self::referenceGraph();
        $k1Json = file_get_contents($sampleRoot.'/expected/marked.json');
        self::assertIsString($k1Json);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($k1Json, true, 512, JSON_THROW_ON_ERROR);
        $this->k1 = $decoded;

        $this->bytes = [];
        foreach (array_keys($this->graph['file_sha256']) as $path) {
            $raw = file_get_contents($sampleRoot.'/marked/'.$path);
            self::assertIsString($raw);
            $this->bytes[$path] = $raw;
        }

        /** @var list<array<string, mixed>> $markers */
        $markers = $this->k1['markers'];
        $this->q001 = $markers[3];
        $this->q004 = $markers[0];
    }

    /**
     * Cases 1-10: C4 marked reference-graph expectations (exact match with G2-I01-PREP/tests/run.php).
     */
    #[DataProvider('c4ReferenceExpectedProvider')]
    public function test_c4_reference_graph_marker_classification(
        int $index,
        string $code,
        string $expectedStatus,
        ?string $expectedMatchLevel,
        ?string $expectedNodeId,
    ): void {
        $matcher = new KariNodeMatcher($this->graph, self::REFERENCE_SNAPSHOT, $this->bytes);
        $out = $matcher->matchAll($this->k1, self::REFERENCE_SNAPSHOT);

        self::assertArrayHasKey($index, $out);
        $row = $out[$index];
        self::assertSame($code, $row['code']);
        self::assertSame(
            [$expectedStatus, $expectedMatchLevel, $expectedNodeId],
            [$row['status'], $row['match_level'], $row['node_ids'][0] ?? null],
        );
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string, 3: ?string, 4: ?string}>
     */
    public static function c4ReferenceExpectedProvider(): array
    {
        return [
            'C4 Q-004' => [0, 'Q-004', 'linked', 'direct', 'CancellationPolicy::canCancel'],
            'C4 Q-005' => [1, 'Q-005', 'linked', 'direct', 'CancellationPolicy::fee'],
            'C4 Q-006' => [2, 'Q-006', 'linked', 'direct', 'PriceCalculator::price'],
            'C4 Q-001' => [3, 'Q-001', 'linked', 'enclosing_fallback', 'ReservationRules'],
            'C4 Q-002' => [4, 'Q-002', 'linked', 'enclosing_fallback', 'ReservationRules'],
            'C4 Q-003' => [5, 'Q-003', 'linked', 'enclosing_fallback', 'ReservationRules'],
            'C4 Q-007' => [6, 'Q-007', 'linked', 'enclosing_fallback', 'ReservationRules'],
            'C4 Q-008' => [7, 'Q-008', 'out_of_scope', null, null],
            'C4 Q-009' => [8, 'Q-009', 'out_of_scope', null, null],
            'C4 Q-010' => [9, 'Q-010', 'out_of_scope', null, null],
        ];
    }

    /** Case 11: same code different locations preserved */
    public function test_same_code_different_locations_preserved(): void
    {
        $matcher = new KariNodeMatcher($this->graph, self::REFERENCE_SNAPSHOT, $this->bytes);
        $second = $this->q004;
        $second['code'] = $this->q001['code'];

        $out = $matcher->matchAll(['markers' => [$this->q001, $second]], self::REFERENCE_SNAPSHOT);

        self::assertCount(2, $out);
        self::assertNotSame($out[0]['node_ids'], $out[1]['node_ids']);
        self::assertSame(1, $out[1]['input_index']);
    }

    /** Case 12: marker_present false unchanged */
    public function test_marker_present_false_unchanged(): void
    {
        $withFalse = $this->matchSingle($this->graph, self::REFERENCE_SNAPSHOT, $this->bytes, $this->q001 + ['marker_present' => false]);
        $withoutFlag = $this->matchSingle($this->graph, self::REFERENCE_SNAPSHOT, $this->bytes, $this->q001);

        self::assertSame($withoutFlag, $withFalse);
    }

    /** Cases 13-16: stale project_id / import_id / revision / manifest_sha256 */
    #[DataProvider('staleKeyProvider')]
    public function test_stale_snapshot_key_mismatch(string $key): void
    {
        $differentSnapshot = self::REFERENCE_SNAPSHOT;
        $differentSnapshot[$key] = $key === 'manifest_sha256' ? str_repeat('a', 64) : 'different';

        $row = $this->matchSingle($this->graph, self::REFERENCE_SNAPSHOT, $this->bytes, $this->q001, $differentSnapshot);

        self::assertSame('stale', $row['status']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function staleKeyProvider(): array
    {
        return [
            'stale project_id' => ['project_id'],
            'stale import_id' => ['import_id'],
            'stale revision' => ['revision'],
            'stale manifest_sha256' => ['manifest_sha256'],
        ];
    }

    /** Case 17: wrong supplied source snapshot rejected */
    public function test_wrong_supplied_source_snapshot_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('source_snapshot_mismatch');

        new KariNodeMatcher($this->graph, array_replace(self::REFERENCE_SNAPSHOT, ['revision' => 'other']), $this->bytes);
    }

    /** Case 18: wrong file bytes rejected */
    public function test_wrong_file_bytes_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('source_digest_mismatch');

        /** @var string $file */
        $file = $this->q001['file'];
        new KariNodeMatcher($this->graph, self::REFERENCE_SNAPSHOT, array_replace($this->bytes, [$file => 'different']));
    }

    /** Case 19: hash inconsistent with actual line */
    public function test_hash_inconsistent_with_actual_line(): void
    {
        $row = $this->matchSingle(
            $this->graph,
            self::REFERENCE_SNAPSHOT,
            $this->bytes,
            array_replace($this->q001, ['snippet_hash' => str_repeat('0', 64)]),
        );

        self::assertSame('snippet_hash_mismatch', $row['reason']);
    }

    /** Case 20: internally consistent forged snippet still rejected */
    public function test_internally_consistent_forged_snippet_still_rejected(): void
    {
        $row = $this->matchSingle(
            $this->graph,
            self::REFERENCE_SNAPSHOT,
            $this->bytes,
            array_replace($this->q001, ['snippet' => 'x', 'snippet_hash' => hash('sha256', 'x')]),
        );

        self::assertSame('snippet_hash_mismatch', $row['reason']);
    }

    /** Case 21: marker line not target line */
    public function test_marker_line_not_target_line(): void
    {
        $row = $this->matchSingle(
            $this->graph,
            self::REFERENCE_SNAPSHOT,
            $this->bytes,
            array_replace($this->q001, ['line' => 12]),
        );

        self::assertSame('snippet_hash_mismatch', $row['reason']);
    }

    /** Case 22: line out of range */
    public function test_line_out_of_range(): void
    {
        $row = $this->matchSingle(
            $this->graph,
            self::REFERENCE_SNAPSHOT,
            $this->bytes,
            array_replace($this->q001, ['line' => 999]),
        );

        self::assertSame('line_out_of_range', $row['reason']);
    }

    /** Case 23: string line rejected */
    public function test_string_line_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('marker_shape');

        $this->matchSingle(
            $this->graph,
            self::REFERENCE_SNAPSHOT,
            $this->bytes,
            array_replace($this->q001, ['line' => '13']),
        );
    }

    /** Case 24: traversal path rejected */
    public function test_traversal_path_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('marker_shape');

        $this->matchSingle(
            $this->graph,
            self::REFERENCE_SNAPSHOT,
            $this->bytes,
            array_replace($this->q001, ['file' => '../app/a.php']),
        );
    }

    /** Case 25: unknown path not out_of_scope */
    public function test_unknown_path_not_out_of_scope(): void
    {
        $row = $this->matchSingle(
            $this->graph,
            self::REFERENCE_SNAPSHOT,
            $this->bytes,
            array_replace($this->q001, ['file' => 'app/unknown.php']),
        );

        self::assertSame('source_or_scope_unverified', $row['reason']);
    }

    /** Case 26: case mismatch not linked */
    public function test_case_mismatch_not_linked(): void
    {
        $row = $this->matchSingle(
            $this->graph,
            self::REFERENCE_SNAPSHOT,
            $this->bytes,
            array_replace($this->q001, ['file' => 'app/reservationRules.php']),
        );

        self::assertSame('unmatched', $row['status']);
    }

    /** Case 27: parse failed distinct */
    public function test_parse_failed_distinct(): void
    {
        $graph = $this->graph;
        /** @var string $file */
        $file = $this->q001['file'];
        $graph['scope'][$file] = 'parse_failed';
        $graph['nodes'] = array_values(array_filter(
            $graph['nodes'],
            static fn (array $node): bool => $node['path'] !== $file,
        ));

        $row = $this->matchSingle($graph, self::REFERENCE_SNAPSHOT, $this->bytes, $this->q001);

        self::assertSame('parse_failed', $row['reason']);
    }

    /** Case 28: no containing node */
    public function test_no_containing_node(): void
    {
        $graph = $this->graph;
        /** @var string $file */
        $file = $this->q001['file'];
        $graph['nodes'] = array_values(array_filter(
            $graph['nodes'],
            static fn (array $node): bool => $node['path'] !== $file,
        ));

        $row = $this->matchSingle($graph, self::REFERENCE_SNAPSHOT, $this->bytes, $this->q001);

        self::assertSame('no_containing_node', $row['reason']);
    }

    /** Case 29: file fallback */
    public function test_file_fallback(): void
    {
        $graph = $this->graph;
        /** @var string $file */
        $file = $this->q001['file'];
        $graph['nodes'] = array_values(array_filter(
            $graph['nodes'],
            static fn (array $node): bool => $node['path'] !== $file || $node['type'] === 'FILE',
        ));

        $row = $this->matchSingle($graph, self::REFERENCE_SNAPSHOT, $this->bytes, $this->q001);

        self::assertSame('file', $row['precision']);
        self::assertSame('enclosing_fallback', $row['match_level']);
    }

    /** Case 30: ambiguous same rank preserve all sorted */
    public function test_ambiguous_same_rank_preserve_all_sorted(): void
    {
        $graph = $this->graph;
        /** @var string $file */
        $file = $this->q001['file'];
        $graph['nodes'][] = [
            'id' => 'A-alternative',
            'type' => 'CLASS',
            'path' => $file,
            'start_line' => 10,
            'end_line' => 56,
        ];

        $row = $this->matchSingle($graph, self::REFERENCE_SNAPSHOT, $this->bytes, $this->q001);

        self::assertSame('ambiguous', $row['status']);
        self::assertSame(['A-alternative', 'ReservationRules'], $row['node_ids']);
    }

    /** Case 31: duplicate node ID rejected */
    public function test_duplicate_node_id_rejected(): void
    {
        $graph = $this->graph;
        $graph['nodes'][] = $graph['nodes'][0];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_node');

        new KariNodeMatcher($graph, self::REFERENCE_SNAPSHOT, $this->bytes);
    }

    /** Case 32: range outside file rejected */
    public function test_range_outside_file_rejected(): void
    {
        $graph = $this->graph;
        $graph['nodes'][0]['end_line'] = 999;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('node_range');

        new KariNodeMatcher($graph, self::REFERENCE_SNAPSHOT, $this->bytes);
    }

    /** Case 33: node order invariance */
    public function test_node_order_invariance(): void
    {
        $forward = (new KariNodeMatcher($this->graph, self::REFERENCE_SNAPSHOT, $this->bytes))
            ->matchAll($this->k1, self::REFERENCE_SNAPSHOT);
        $reversed = (new KariNodeMatcher(
            array_replace($this->graph, ['nodes' => array_reverse($this->graph['nodes'])]),
            self::REFERENCE_SNAPSHOT,
            $this->bytes,
        ))->matchAll($this->k1, self::REFERENCE_SNAPSHOT);

        self::assertSame($forward, $reversed);
    }

    /** Case 34: warning does not invent location */
    public function test_warning_does_not_invent_location(): void
    {
        $matcher = new KariNodeMatcher($this->graph, self::REFERENCE_SNAPSHOT, $this->bytes);

        self::assertSame(
            [],
            $matcher->matchAll(['markers' => [], 'warnings' => [['type' => 'no_snippet']]], self::REFERENCE_SNAPSHOT),
        );
    }

    /** Case 35: BOM CRLF normalization */
    public function test_bom_crlf_normalization(): void
    {
        $graph = $this->graph;
        $bytes = $this->bytes;
        /** @var string $path */
        $path = $this->q001['file'];
        $bytes[$path] = "\xEF\xBB\xBF".str_replace("\n", "\r\n", $bytes[$path]);
        $graph['file_sha256'][$path] = hash('sha256', $bytes[$path]);

        $newSnapshot = self::REFERENCE_SNAPSHOT;
        $newSnapshot['manifest_sha256'] = hash('sha256', 'synthetic BOM CRLF');
        $graph['snapshot'] = $newSnapshot;

        $row = $this->matchSingle($graph, $newSnapshot, $bytes, $this->q001);

        self::assertSame('linked', $row['status']);
    }

    /**
     * @param  array<string, mixed>  $graph
     * @param  array<string, mixed>  $sourceSnapshot
     * @param  array<string, string>  $bytes
     * @param  array<string, mixed>  $marker
     * @param  array<string, mixed>|null  $markerSnapshot
     * @return array<string, mixed>
     */
    private function matchSingle(
        array $graph,
        array $sourceSnapshot,
        array $bytes,
        array $marker,
        ?array $markerSnapshot = null,
    ): array {
        return (new KariNodeMatcher($graph, $sourceSnapshot, $bytes))
            ->matchAll(['markers' => [$marker]], $markerSnapshot ?? $sourceSnapshot)[0];
    }

    /**
     * Exact reference graph fixture from G2-I01-PREP/fixtures/graph.json.
     *
     * @return array<string, mixed>
     */
    private static function referenceGraph(): array
    {
        return [
            'snapshot' => self::REFERENCE_SNAPSHOT,
            'nodes' => [
                ['id' => 'app/CancellationPolicy.php', 'type' => 'FILE', 'path' => 'app/CancellationPolicy.php', 'start_line' => 1, 'end_line' => 29],
                ['id' => 'CancellationPolicy', 'type' => 'CLASS', 'path' => 'app/CancellationPolicy.php', 'start_line' => 10, 'end_line' => 29],
                ['id' => 'CancellationPolicy::canCancel', 'type' => 'METHOD', 'path' => 'app/CancellationPolicy.php', 'start_line' => 12, 'end_line' => 18],
                ['id' => 'CancellationPolicy::fee', 'type' => 'METHOD', 'path' => 'app/CancellationPolicy.php', 'start_line' => 20, 'end_line' => 28],
                ['id' => 'app/PriceCalculator.php', 'type' => 'FILE', 'path' => 'app/PriceCalculator.php', 'start_line' => 1, 'end_line' => 17],
                ['id' => 'PriceCalculator', 'type' => 'CLASS', 'path' => 'app/PriceCalculator.php', 'start_line' => 8, 'end_line' => 17],
                ['id' => 'PriceCalculator::price', 'type' => 'METHOD', 'path' => 'app/PriceCalculator.php', 'start_line' => 10, 'end_line' => 16],
                ['id' => 'app/Reservation.php', 'type' => 'FILE', 'path' => 'app/Reservation.php', 'start_line' => 1, 'end_line' => 27],
                ['id' => 'Reservation', 'type' => 'CLASS', 'path' => 'app/Reservation.php', 'start_line' => 11, 'end_line' => 27],
                ['id' => 'Reservation::__construct', 'type' => 'METHOD', 'path' => 'app/Reservation.php', 'start_line' => 13, 'end_line' => 20],
                ['id' => 'Reservation::minutes', 'type' => 'METHOD', 'path' => 'app/Reservation.php', 'start_line' => 23, 'end_line' => 26],
                ['id' => 'app/ReservationRules.php', 'type' => 'FILE', 'path' => 'app/ReservationRules.php', 'start_line' => 1, 'end_line' => 56],
                ['id' => 'ReservationRules', 'type' => 'CLASS', 'path' => 'app/ReservationRules.php', 'start_line' => 10, 'end_line' => 56],
                ['id' => 'ReservationRules::errors', 'type' => 'METHOD', 'path' => 'app/ReservationRules.php', 'start_line' => 31, 'end_line' => 55],
            ],
            'scope' => [
                'app/CancellationPolicy.php' => 'parsed',
                'app/PriceCalculator.php' => 'parsed',
                'app/Reservation.php' => 'parsed',
                'app/ReservationRules.php' => 'parsed',
                'database/schema.sql' => 'unsupported_language',
                'public/reserve.js' => 'unsupported_language',
                'resources/views/complete.blade.php' => 'unsupported_language',
            ],
            'file_sha256' => [
                'app/CancellationPolicy.php' => 'ab287e3dc4d00a054e2322fd5e2d1c8a4350f3b71dd347a2c40719628cb2eeee',
                'app/PriceCalculator.php' => '8401c099de9e2b5ed1f79a3dd0b95244c8023d36038a183e755da4b804079484',
                'app/Reservation.php' => 'e63bbe1b013c2dc372581b1a2d35c0140c6928893f85aaf4471f39a01e24a86f',
                'app/ReservationRules.php' => 'c9293a847af7bcaf391432ec823cc9b714b3b0ae3e2805306d5e81041c35a1fd',
                'database/schema.sql' => '8eb2d731f55c83089c34f841634126fa6652521b9de81b08ef16e6104c4cdb19',
                'public/reserve.js' => 'f23a99bbdad8ee65ce52a3047e1c66223308dc96d2583500f37beb7c9b44c151',
                'resources/views/complete.blade.php' => '31fe4e27147cd73815179879f52fea4e4f9037fc10448831a00e685a2519f89d',
            ],
        ];
    }
}
