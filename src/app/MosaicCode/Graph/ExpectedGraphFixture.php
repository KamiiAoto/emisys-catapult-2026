<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/**
 * Independently authored synthetic expectation fixture for reconciliation and mutation tests.
 *
 * Matching this fixture proves agreement with the synthetic test expectation ONLY;
 * it NEVER proves extraction completeness over arbitrary real source code.
 */
final readonly class ExpectedGraphFixture
{
    public SnapshotId $snapshot;

    /** @var list<ExpectedStructure> */
    public array $structures;

    /** @var list<ExpectedRelation> */
    public array $relations;

    /** @var list<string> */
    public array $expectedParsedPaths;

    public FixtureMatchMode $matchMode;

    /**
     * @param  list<ExpectedStructure>  $structures
     * @param  list<ExpectedRelation>  $relations
     * @param  list<string>  $expectedParsedPaths
     */
    public function __construct(
        mixed $snapshot,
        mixed $structures,
        mixed $relations,
        mixed $expectedParsedPaths,
        mixed $matchMode = FixtureMatchMode::Full,
    ) {
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }

        if (! $matchMode instanceof FixtureMatchMode) {
            throw new InvalidArgumentException('matchMode must be an instance of FixtureMatchMode.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($structures) || ! array_is_list($structures)) {
            throw new InvalidArgumentException('structures must be a list of ExpectedStructure instances.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($relations) || ! array_is_list($relations)) {
            throw new InvalidArgumentException('relations must be a list of ExpectedRelation instances.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($expectedParsedPaths) || ! array_is_list($expectedParsedPaths)) {
            throw new InvalidArgumentException('expectedParsedPaths must be a list of logical relative paths.');
        }

        $structureList = [];
        foreach ($structures as $item) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element type guard for untyped/coercive callers despite PHPDoc)
            if (! $item instanceof ExpectedStructure) {
                throw new InvalidArgumentException('Each expected structure must be an ExpectedStructure.');
            }
            $structureList[] = $item;
        }

        $relationList = [];
        foreach ($relations as $item) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element type guard for untyped/coercive callers despite PHPDoc)
            if (! $item instanceof ExpectedRelation) {
                throw new InvalidArgumentException('Each expected relation must be an ExpectedRelation.');
            }
            $relationList[] = $item;
        }

        $pathList = [];
        foreach ($expectedParsedPaths as $index => $path) {
            $pathList[] = GraphInput::relativePath($path, "expectedParsedPaths.$index");
        }

        $this->snapshot = $snapshot;
        $this->structures = $structureList;
        $this->relations = $relationList;
        $this->expectedParsedPaths = $pathList;
        $this->matchMode = $matchMode;
    }
}
