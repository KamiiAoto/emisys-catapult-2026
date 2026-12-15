<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/**
 * Independent input manifest fixing the declared analysis target scope for a SnapshotId.
 *
 * Kept strictly separate from GraphResult so target scope cannot be reverse-derived from
 * whatever the extractor happened to emit.
 *
 * IMPORTANT DISTINCTION:
 * Internal consistency of this manifest (checked by GraphScopeValidator) is distinct from
 * external authenticity of how the manifest was produced (`externallyAuthenticated`).
 * Pre-agreement internal DTO only (not a finalized C1/C2/ingestion specification).
 */
final readonly class AnalysisTargetManifest
{
    public SnapshotId $snapshot;

    /** @var list<ManifestFileEntry> */
    public array $files;

    /** @var list<StructureType> */
    public array $declaredStructureTypes;

    /** @var list<RelationType> */
    public array $declaredRelationTypes;

    public bool $externallyAuthenticated;

    /**
     * @param  list<ManifestFileEntry>  $files
     * @param  list<StructureType>  $declaredStructureTypes
     * @param  list<RelationType>  $declaredRelationTypes
     */
    public function __construct(
        mixed $snapshot,
        mixed $files,
        mixed $declaredStructureTypes,
        mixed $declaredRelationTypes,
        mixed $externallyAuthenticated = false,
    ) {
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($files) || ! array_is_list($files)) {
            throw new InvalidArgumentException('files must be a list of ManifestFileEntry instances.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($declaredStructureTypes) || ! array_is_list($declaredStructureTypes)) {
            throw new InvalidArgumentException('declaredStructureTypes must be a list of StructureType enums.');
        }

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($declaredRelationTypes) || ! array_is_list($declaredRelationTypes)) {
            throw new InvalidArgumentException('declaredRelationTypes must be a list of RelationType enums.');
        }

        $fileList = [];
        foreach ($files as $entry) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element type guard for untyped/coercive callers despite PHPDoc)
            if (! $entry instanceof ManifestFileEntry) {
                throw new InvalidArgumentException('Each manifest file entry must be a ManifestFileEntry.');
            }
            $fileList[] = $entry;
        }

        $structureTypes = [];
        foreach ($declaredStructureTypes as $type) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element type guard for untyped/coercive callers despite PHPDoc)
            if (! $type instanceof StructureType) {
                throw new InvalidArgumentException('Each declared structure type must be a StructureType.');
            }
            $structureTypes[] = $type;
        }

        $relationTypes = [];
        foreach ($declaredRelationTypes as $type) {
            // @phpstan-ignore instanceof.alwaysTrue (runtime element type guard for untyped/coercive callers despite PHPDoc)
            if (! $type instanceof RelationType) {
                throw new InvalidArgumentException('Each declared relation type must be a RelationType.');
            }
            $relationTypes[] = $type;
        }

        $this->snapshot = $snapshot;
        $this->files = $fileList;
        $this->declaredStructureTypes = $structureTypes;
        $this->declaredRelationTypes = $relationTypes;
        $this->externallyAuthenticated = GraphInput::strictBool($externallyAuthenticated, 'externallyAuthenticated');
    }
}
