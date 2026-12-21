<?php

// Deliberately use PHP's default (coercive) caller mode to test the input boundaries.

namespace Tests\Feature;

use App\MosaicCode\Graph\AnalysisCoverage;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphValidator;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TypedEdge;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypeError;

final class MosaicCodeGraphTest extends TestCase
{
    private const REVISION = '0123456789abcdef0123456789abcdef01234567';

    public function test_a_single_node_preserves_its_reference_and_unestablished_coverage(): void
    {
        $snapshot = self::snapshot();
        $range = new SourceRange(self::snapshot(), 'src/Demo.php', 1, 3);
        $node = new StructureNode(new StructureRef($snapshot, 'demo-file'), StructureType::File, $range);
        $graph = new GraphResult($snapshot, [$node], []);

        self::assertSame([], (new GraphValidator)->validate($graph));
        self::assertSame([$node], $graph->nodes);
        self::assertSame([], $graph->edges);
        self::assertSame($range, $graph->nodes[0]->source);
        self::assertSame(AnalysisCoverage::Unestablished, $graph->coverage);
    }

    public function test_the_directed_multigraph_preserves_cycles_self_edges_and_parallel_edges(): void
    {
        $snapshot = self::snapshot();
        $a = new StructureRef($snapshot, '1');
        $b = new StructureRef(self::snapshot(), '01');
        $aRange = new SourceRange($snapshot, 'src/Demo.php', 1, 20);
        $nodes = [
            new StructureNode($a, StructureType::ClassDefinition, $aRange),
            new StructureNode($b, StructureType::Method),
        ];

        $firstSite = new SourceRange($snapshot, 'src/Demo.php', 5, 5);
        $secondSite = new SourceRange($snapshot, 'src/Demo.php', 8, 8);
        $edges = [
            new TypedEdge('contains', $a, $b, RelationType::Contains),
            new TypedEdge('call-at-5', $a, $b, RelationType::Calls, $firstSite),
            new TypedEdge('call-at-8', $a, $b, RelationType::Calls, $secondSite),
            new TypedEdge('return-call', $b, $a, RelationType::Calls),
            new TypedEdge('recursive-call', $b, $b, RelationType::Calls),
        ];
        $graph = new GraphResult($snapshot, $nodes, $edges);

        self::assertSame([], (new GraphValidator)->validate($graph));
        self::assertSame($nodes, $graph->nodes);
        self::assertSame($edges, $graph->edges);
        self::assertSame($firstSite, $graph->edges[1]->site);
        self::assertSame($secondSite, $graph->edges[2]->site);
        self::assertNull($graph->nodes[1]->source);
        self::assertSame(AnalysisCoverage::Unestablished, $graph->coverage);

        $reordered = new GraphResult($snapshot, array_reverse($nodes), array_reverse($edges));
        self::assertSame([], (new GraphValidator)->validate($reordered));
        self::assertSame(array_reverse($edges), $reordered->edges);
    }

    public function test_an_empty_fixture_does_not_establish_coverage(): void
    {
        $graph = new GraphResult(self::snapshot(), [], []);

        self::assertSame([], (new GraphValidator)->validate($graph));
        self::assertSame(AnalysisCoverage::Unestablished, $graph->coverage);
    }

    #[DataProvider('missingEndpoints')]
    public function test_missing_edge_endpoints_are_reported(string $sourceId, string $targetId, array $expected): void
    {
        $snapshot = self::snapshot();
        $here = new StructureRef($snapshot, 'here');
        $node = new StructureNode($here, StructureType::FunctionDefinition);
        $edge = new TypedEdge(
            'call',
            new StructureRef($snapshot, $sourceId),
            new StructureRef($snapshot, $targetId),
            RelationType::Calls,
        );
        $graph = new GraphResult($snapshot, [$node], [$edge]);

        self::assertSame($expected, (new GraphValidator)->validate($graph));
    }

    public static function missingEndpoints(): iterable
    {
        yield 'missing source' => ['missing', 'here', [
            ['code' => 'missing_endpoint', 'path' => 'edges.0.source'],
        ]];
        yield 'missing target' => ['here', 'missing', [
            ['code' => 'missing_endpoint', 'path' => 'edges.0.target'],
        ]];
        yield 'both missing' => ['missing-source', 'missing-target', [
            ['code' => 'missing_endpoint', 'path' => 'edges.0.source'],
            ['code' => 'missing_endpoint', 'path' => 'edges.0.target'],
        ]];
    }

    public function test_duplicate_node_and_edge_ids_are_reported_without_deduplicating_the_graph(): void
    {
        $snapshot = self::snapshot();
        $reference = new StructureRef($snapshot, 'duplicate');
        $nodes = [
            new StructureNode($reference, StructureType::File),
            new StructureNode(new StructureRef(self::snapshot(), 'duplicate'), StructureType::FunctionDefinition),
        ];
        $edges = [
            new TypedEdge('duplicate-edge', $reference, $reference, RelationType::Contains),
            new TypedEdge('duplicate-edge', $reference, $reference, RelationType::Calls),
        ];
        $graph = new GraphResult($snapshot, $nodes, $edges);

        self::assertSame([
            ['code' => 'duplicate_node_id', 'path' => 'nodes.1.reference.nodeId'],
            ['code' => 'duplicate_edge_id', 'path' => 'edges.1.id'],
        ], (new GraphValidator)->validate($graph));
        self::assertSame($nodes, $graph->nodes);
        self::assertSame($edges, $graph->edges);
    }

    #[DataProvider('otherSnapshots')]
    public function test_a_foreign_snapshot_is_rejected_even_if_the_node_id_exists_locally(SnapshotId $foreign): void
    {
        $snapshot = self::snapshot();
        $localRef = new StructureRef($snapshot, 'same-id');
        $foreignRef = new StructureRef($foreign, 'same-id');
        $node = new StructureNode($localRef, StructureType::FunctionDefinition);
        $edges = [
            new TypedEdge('wrong-source', $foreignRef, $localRef, RelationType::Calls),
            new TypedEdge('wrong-target', $localRef, $foreignRef, RelationType::Calls),
        ];
        $graph = new GraphResult($snapshot, [$node], $edges);

        self::assertFalse($snapshot->equals($foreign));
        self::assertSame([
            ['code' => 'snapshot_mismatch', 'path' => 'edges.0.source'],
            ['code' => 'snapshot_mismatch', 'path' => 'edges.1.target'],
        ], (new GraphValidator)->validate($graph));
    }

    public static function otherSnapshots(): iterable
    {
        yield 'same commit, different project' => [self::snapshot(projectId: 'other-project')];
        yield 'same commit, different import' => [self::snapshot(importId: 'other-import')];
        yield 'same commit, different run' => [self::snapshot(runId: 'other-run')];
        yield 'same commit, different sample directory' => [self::snapshot(rootPath: 'samples/revised')];
        yield 'different source revision' => [self::snapshot(revision: 'fedcba9876543210fedcba9876543210fedcba98')];
    }

    public function test_foreign_nodes_and_source_locations_cannot_substitute_for_local_references(): void
    {
        $snapshot = self::snapshot();
        $foreign = self::snapshot(importId: 'old-import');
        $foreignRange = new SourceRange($foreign, 'src/Demo.php', 1, 1);
        $localRef = new StructureRef($snapshot, 'here');
        $nodes = [
            new StructureNode(new StructureRef($foreign, 'there'), StructureType::FunctionDefinition),
            new StructureNode($localRef, StructureType::FunctionDefinition, $foreignRange),
        ];
        $edge = new TypedEdge(
            'call',
            $localRef,
            new StructureRef($snapshot, 'there'),
            RelationType::Calls,
            $foreignRange,
        );
        $graph = new GraphResult($snapshot, $nodes, [$edge]);

        self::assertSame([
            ['code' => 'snapshot_mismatch', 'path' => 'nodes.0.reference'],
            ['code' => 'snapshot_mismatch', 'path' => 'nodes.1.source'],
            ['code' => 'missing_endpoint', 'path' => 'edges.0.target'],
            ['code' => 'snapshot_mismatch', 'path' => 'edges.0.site'],
        ], (new GraphValidator)->validate($graph));
    }

    public function test_graph_lists_are_immutable_even_if_the_caller_used_references(): void
    {
        $snapshot = self::snapshot();
        $ref = new StructureRef($snapshot, 'here');
        $node = new StructureNode($ref, StructureType::File);
        $edge = new TypedEdge('self', $ref, $ref, RelationType::Calls);
        $nodes = [&$node];
        $edges = [&$edge];
        $graph = new GraphResult($snapshot, $nodes, $edges);
        $originalNodes = $graph->nodes;
        $originalEdges = $graph->edges;

        $node = null;
        $edge = null;

        self::assertSame($originalNodes, $graph->nodes);
        self::assertSame($originalEdges, $graph->edges);
        self::assertSame([], (new GraphValidator)->validate($graph));
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_inputs_are_rejected_in_coercive_caller_mode(string $exception, Closure $make): void
    {
        $this->expectException($exception);
        $make();
    }

    public static function invalidInputs(): iterable
    {
        $snapshot = self::snapshot();
        $ref = new StructureRef($snapshot, 'n');
        $node = new StructureNode($ref, StructureType::File);

        yield 'integer project ID' => [InvalidArgumentException::class, fn () => new SnapshotId(1, 'i', 'run', self::REVISION, '.')];
        yield 'boolean import ID' => [InvalidArgumentException::class, fn () => new SnapshotId('p', true, 'run', self::REVISION, '.')];
        yield 'empty run ID' => [InvalidArgumentException::class, fn () => new SnapshotId('p', 'i', '', self::REVISION, '.')];
        yield 'integer revision' => [InvalidArgumentException::class, fn () => new SnapshotId('p', 'i', 'run', 42, '.')];
        yield 'parent segment in sample root' => [InvalidArgumentException::class, fn () => self::snapshot(rootPath: 'samples/../demo')];
        yield 'integer node ID' => [InvalidArgumentException::class, fn () => new StructureRef($snapshot, 1)];
        yield 'boolean node ID' => [InvalidArgumentException::class, fn () => new StructureRef($snapshot, true)];
        yield 'blank node ID' => [InvalidArgumentException::class, fn () => new StructureRef($snapshot, ' ')];
        yield 'float edge ID' => [InvalidArgumentException::class, fn () => new TypedEdge(1.0, $ref, $ref, RelationType::Calls)];
        yield 'numeric string start line' => [InvalidArgumentException::class, fn () => new SourceRange($snapshot, 'Demo.php', '1', 2)];
        yield 'numeric string end line' => [InvalidArgumentException::class, fn () => new SourceRange($snapshot, 'Demo.php', 1, '2')];
        yield 'boolean start line' => [InvalidArgumentException::class, fn () => new SourceRange($snapshot, 'Demo.php', true, 2)];
        yield 'float end line' => [InvalidArgumentException::class, fn () => new SourceRange($snapshot, 'Demo.php', 1, 2.0)];
        yield 'zero start line' => [InvalidArgumentException::class, fn () => new SourceRange($snapshot, 'Demo.php', 0, 1)];
        yield 'reversed line range' => [InvalidArgumentException::class, fn () => new SourceRange($snapshot, 'Demo.php', 2, 1)];
        yield 'absolute source path' => [InvalidArgumentException::class, fn () => new SourceRange($snapshot, '/Demo.php', 1, 1)];
        yield 'drive-qualified source path' => [InvalidArgumentException::class, fn () => new SourceRange($snapshot, 'C:/Demo.php', 1, 1)];
        yield 'parent segment in source path' => [InvalidArgumentException::class, fn () => new SourceRange($snapshot, 'src/../Demo.php', 1, 1)];
        yield 'NUL in source path' => [InvalidArgumentException::class, fn () => new SourceRange($snapshot, "src/\0Demo.php", 1, 1)];
        // @phpstan-ignore argument.type (intentional invalid runtime input for coercive caller test)
        yield 'malformed edge list member' => [InvalidArgumentException::class, fn () => new GraphResult($snapshot, [$node], [['source' => 'n']])];
        // @phpstan-ignore argument.type (intentional invalid runtime input for coercive caller test)
        yield 'malformed node list member' => [InvalidArgumentException::class, fn () => new GraphResult($snapshot, [true], [])];
        // @phpstan-ignore argument.type (intentional associative array input for coercive caller test)
        yield 'associative node collection' => [InvalidArgumentException::class, fn () => new GraphResult($snapshot, ['n' => $node], [])];
        // @phpstan-ignore argument.type (intentional scalar input for coercive caller test)
        yield 'scalar node collection' => [TypeError::class, fn () => new GraphResult($snapshot, 'false', [])];
        // @phpstan-ignore argument.type (intentional string endpoint for coercive caller test)
        yield 'untyped source endpoint' => [TypeError::class, fn () => new TypedEdge('e', 'n', $ref, RelationType::Calls)];
        // @phpstan-ignore argument.type (intentional foreign enum for coercive caller test)
        yield 'foreign enum as structure type' => [TypeError::class, fn () => new StructureNode($ref, RelationType::Calls)];
        // @phpstan-ignore argument.type (intentional unknown string enum for coercive caller test)
        yield 'unknown structure type' => [TypeError::class, fn () => new StructureNode($ref, 'UNKNOWN')];
        // @phpstan-ignore argument.type (intentional unknown string enum for coercive caller test)
        yield 'unknown relation type' => [TypeError::class, fn () => new TypedEdge('e', $ref, $ref, 'UNKNOWN')];
        // @phpstan-ignore argument.type (intentional invalid coverage string for coercive caller test)
        yield 'complete coverage claim' => [TypeError::class, fn () => new GraphResult($snapshot, [], [], coverage: 'complete_for_declared_scope')];
        // @phpstan-ignore argument.type (intentional string false coverage for coercive caller test)
        yield 'string false coverage' => [TypeError::class, fn () => new GraphResult($snapshot, [], [], coverage: 'false')];
        // @phpstan-ignore argument.type (intentional integer coverage for coercive caller test)
        yield 'integer coverage' => [TypeError::class, fn () => new GraphResult($snapshot, [], [], coverage: 1)];
    }

    private static function snapshot(
        string $projectId = 'project',
        string $importId = 'import',
        string $runId = 'run',
        string $revision = self::REVISION,
        string $rootPath = 'samples/original',
    ): SnapshotId {
        return new SnapshotId($projectId, $importId, $runId, $revision, $rootPath);
    }
}
