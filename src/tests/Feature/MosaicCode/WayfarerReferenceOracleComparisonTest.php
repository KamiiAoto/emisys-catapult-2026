<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\AnalysisCoverage;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphValidator;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\Traversal\GraphExplorer;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalInput;
use App\MosaicCode\Graph\Traversal\TraversalOutcome;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use App\MosaicCode\Graph\TypedEdge;
use PHPUnit\Framework\TestCase;

/**
 * Independent simple reference explorer oracle comparison (G1-P03 Section 10).
 *
 * Implements a minimal brute-force reference oracle completely independent of GraphExplorer
 * and cross-checks DirectNeighbors, ForwardReachability, BackwardReachability, and ShortestPath
 * across a matrix of small graphs (cycles, self-edges, parallel edges, diamonds, disconnected
 * components, mixed CONTAINS/CALLS) and multiple input enumeration permutations.
 */
final class WayfarerReferenceOracleComparisonTest extends TestCase
{
    public function test_graph_explorer_matches_independent_brute_force_reference_oracle(): void
    {
        $snap = new SnapshotId('oracle-repo', 'imp-1', 'run-1', 'rev-1', 'root');

        $nodeIds = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];
        $edgeSpecs = [
            // Diamond + parallel edges + cycle + self-edge + mixed CONTAINS/CALLS + disconnected component (F -> G)
            ['e_ab1', 'A', 'B', RelationType::Calls],
            ['e_ab2', 'A', 'B', RelationType::Calls],
            ['e_ac', 'A', 'C', RelationType::Calls],
            ['e_bd', 'B', 'D', RelationType::Calls],
            ['e_cd', 'C', 'D', RelationType::Calls],
            ['e_da', 'D', 'A', RelationType::Calls],
            ['e_aa', 'A', 'A', RelationType::Calls],
            ['e_de', 'D', 'E', RelationType::Contains],
            ['e_fg', 'F', 'G', RelationType::Calls],
        ];

        $permutations = [
            'original' => [$nodeIds, $edgeSpecs],
            'reversed' => [array_reverse($nodeIds), array_reverse($edgeSpecs)],
            'interleaved' => [
                ['G', 'A', 'F', 'B', 'E', 'C', 'D'],
                [
                    $edgeSpecs[4], $edgeSpecs[0], $edgeSpecs[8], $edgeSpecs[2],
                    $edgeSpecs[6], $edgeSpecs[1], $edgeSpecs[7], $edgeSpecs[3], $edgeSpecs[5],
                ],
            ],
        ];

        $explorer = new GraphExplorer;
        $validator = new GraphValidator;

        $relationSets = [
            [RelationType::Calls],
            [RelationType::Contains],
            [RelationType::Calls, RelationType::Contains],
        ];
        $directions = [
            TraversalDirection::Forward,
            TraversalDirection::Backward,
            TraversalDirection::Both,
        ];

        foreach ($permutations as $permName => [$permNodes, $permEdges]) {
            $nodes = array_map(
                static fn (string $id): StructureNode => new StructureNode(new StructureRef($snap, $id), StructureType::Method),
                $permNodes,
            );
            $edges = array_map(
                static fn (array $spec): TypedEdge => new TypedEdge(
                    $spec[0],
                    new StructureRef($snap, $spec[1]),
                    new StructureRef($snap, $spec[2]),
                    $spec[3],
                ),
                $permEdges,
            );
            $graph = new GraphResult($snap, $nodes, $edges, AnalysisCoverage::Unestablished);
            $input = new TraversalInput($graph);

            foreach ($relationSets as $rels) {
                foreach (['A', 'D', 'E', 'F'] as $start) {
                    // 1. DirectNeighbors across Forward / Backward / Both
                    foreach ($directions as $dir) {
                        $actual = $explorer->explore(
                            $input,
                            TraversalQuery::directNeighbors(
                                start: new StructureRef($snap, $start),
                                direction: $dir,
                                allowedRelationTypes: $rels,
                            ),
                        );
                        $expectedNeighbors = self::oracleDirectNeighbors($edgeSpecs, $start, $rels, $dir);

                        self::assertSame(
                            $expectedNeighbors,
                            $actual->reachableNodeIds(),
                            "DirectNeighbors mismatch ({$permName}, start={$start}, dir={$dir->value})",
                        );
                        self::assertSame(
                            $expectedNeighbors === [] ? TraversalOutcome::NotFoundInObservedGraph : TraversalOutcome::Found,
                            $actual->outcome,
                        );
                        $this->assertSubgraphLevelAValid($validator, $actual->subgraph->snapshot, $actual->subgraph->nodes, $actual->subgraph->edges);
                    }

                    // 2. ForwardReachability
                    $actualFwd = $explorer->explore(
                        $input,
                        TraversalQuery::forwardReachability(new StructureRef($snap, $start), $rels),
                    );
                    $expectedFwd = self::oracleReachableSet($edgeSpecs, $start, $rels, TraversalDirection::Forward);
                    $actualFwdSorted = $actualFwd->reachableNodeIds();
                    sort($actualFwdSorted, SORT_STRING);
                    self::assertSame($expectedFwd, $actualFwdSorted, "ForwardReachability mismatch ({$permName}, start={$start})");
                    $this->assertSubgraphLevelAValid($validator, $actualFwd->subgraph->snapshot, $actualFwd->subgraph->nodes, $actualFwd->subgraph->edges);

                    // 3. BackwardReachability
                    $actualBwd = $explorer->explore(
                        $input,
                        TraversalQuery::backwardReachability(new StructureRef($snap, $start), $rels),
                    );
                    $expectedBwd = self::oracleReachableSet($edgeSpecs, $start, $rels, TraversalDirection::Backward);
                    $actualBwdSorted = $actualBwd->reachableNodeIds();
                    sort($actualBwdSorted, SORT_STRING);
                    self::assertSame($expectedBwd, $actualBwdSorted, "BackwardReachability mismatch ({$permName}, start={$start})");
                    $this->assertSubgraphLevelAValid($validator, $actualBwd->subgraph->snapshot, $actualBwd->subgraph->nodes, $actualBwd->subgraph->edges);

                    // 4. ShortestPath (exact hop count AND exact canonical set of all minimum-edge-count paths!)
                    foreach (['A', 'D', 'E', 'G'] as $target) {
                        foreach ($directions as $dir) {
                            $actualSp = $explorer->explore(
                                $input,
                                TraversalQuery::shortestPath(
                                    start: new StructureRef($snap, $start),
                                    target: new StructureRef($snap, $target),
                                    direction: $dir,
                                    allowedRelationTypes: $rels,
                                ),
                            );
                            $expectedPaths = self::oracleAllShortestPaths($edgeSpecs, $start, $target, $rels, $dir);

                            if ($expectedPaths === []) {
                                self::assertSame(TraversalOutcome::NotFoundInObservedGraph, $actualSp->outcome);
                                self::assertSame([], $actualSp->paths);
                            } else {
                                self::assertSame(TraversalOutcome::Found, $actualSp->outcome);
                                $actualPathEdgeSignatures = array_map(
                                    static fn ($p): string => implode('>', $p->edgeIds()),
                                    $actualSp->paths,
                                );
                                self::assertSame(
                                    $expectedPaths,
                                    $actualPathEdgeSignatures,
                                    "ShortestPath mismatch ({$permName}, {$start}->{$target}, dir={$dir->value})",
                                );
                            }
                            $this->assertSubgraphLevelAValid($validator, $actualSp->subgraph->snapshot, $actualSp->subgraph->nodes, $actualSp->subgraph->edges);
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  list<StructureNode>  $nodes
     * @param  list<TypedEdge>  $edges
     */
    private function assertSubgraphLevelAValid(GraphValidator $validator, SnapshotId $snap, array $nodes, array $edges): void
    {
        $violations = $validator->validate(new GraphResult($snap, $nodes, $edges, AnalysisCoverage::Unestablished));
        self::assertSame([], $violations, 'Returned TraversalSubgraph violated Level A graph integrity.');
    }

    /**
     * Independent brute-force oracle: allowed step list for a node.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: RelationType}>  $edgeSpecs
     * @param  list<RelationType>  $allowed
     * @return list<array{edgeId: string, to: string, dir: string}>
     */
    private static function oracleStepsFrom(array $edgeSpecs, string $node, array $allowed, TraversalDirection $dir): array
    {
        $steps = [];
        foreach ($edgeSpecs as [$id, $src, $dst, $type]) {
            if (! in_array($type, $allowed, true)) {
                continue;
            }
            if (($dir === TraversalDirection::Forward || $dir === TraversalDirection::Both) && $src === $node) {
                $steps[] = ['edgeId' => $id, 'to' => $dst, 'dir' => 'forward'];
            }
            if (($dir === TraversalDirection::Backward || $dir === TraversalDirection::Both) && $dst === $node) {
                $steps[] = ['edgeId' => $id, 'to' => $src, 'dir' => 'backward'];
            }
        }

        usort($steps, static function (array $a, array $b): int {
            return strcmp($a['to'], $b['to'])
                ?: strcmp($a['dir'], $b['dir'])
                ?: strcmp($a['edgeId'], $b['edgeId']);
        });

        return $steps;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: RelationType}>  $edgeSpecs
     * @param  list<RelationType>  $allowed
     * @return list<string>
     */
    private static function oracleDirectNeighbors(array $edgeSpecs, string $start, array $allowed, TraversalDirection $dir): array
    {
        $set = [];
        foreach (self::oracleStepsFrom($edgeSpecs, $start, $allowed, $dir) as $step) {
            $set[$step['to']] = true;
        }
        $ids = array_keys($set);
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: RelationType}>  $edgeSpecs
     * @param  list<RelationType>  $allowed
     * @return list<string>
     */
    private static function oracleReachableSet(array $edgeSpecs, string $start, array $allowed, TraversalDirection $dir): array
    {
        $visited = [$start => true];
        $queue = [$start];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach (self::oracleStepsFrom($edgeSpecs, $cur, $allowed, $dir) as $step) {
                if (! isset($visited[$step['to']])) {
                    $visited[$step['to']] = true;
                    $queue[] = $step['to'];
                }
            }
        }
        $ids = array_keys($visited);
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * Brute-force iterative-deepening / layer-by-layer enumeration of all minimum-edge-count paths.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: RelationType}>  $edgeSpecs
     * @param  list<RelationType>  $allowed
     * @return list<string> Canonical `edgeId1>edgeId2>...` signatures in deterministic order
     */
    private static function oracleAllShortestPaths(
        array $edgeSpecs,
        string $start,
        string $target,
        array $allowed,
        TraversalDirection $dir,
    ): array {
        if ($start === $target) {
            return [''];
        }

        // Each frontier entry: [currentNode, list<string> edgeIds]
        $frontier = [[$start, []]];
        $visitedMinDepth = [$start => 0];
        $maxHops = 7;

        for ($depth = 1; $depth <= $maxHops; $depth++) {
            $nextFrontier = [];
            $foundSignatures = [];

            foreach ($frontier as [$cur, $edgeIds]) {
                foreach (self::oracleStepsFrom($edgeSpecs, $cur, $allowed, $dir) as $step) {
                    $nextNode = $step['to'];
                    if (isset($visitedMinDepth[$nextNode]) && $visitedMinDepth[$nextNode] < $depth) {
                        continue;
                    }
                    $newEdgeIds = [...$edgeIds, $step['edgeId']];
                    if ($nextNode === $target) {
                        $foundSignatures[] = implode('>', $newEdgeIds);
                    } else {
                        $nextFrontier[] = [$nextNode, $newEdgeIds];
                    }
                }
            }

            if ($foundSignatures !== []) {
                return $foundSignatures;
            }

            foreach ($nextFrontier as [$n]) {
                $visitedMinDepth[$n] = $depth;
            }
            $frontier = $nextFrontier;
            if ($frontier === []) {
                break;
            }
        }

        return [];
    }
}
