<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureRef;
use InvalidArgumentException;

/**
 * Exact target under SDA diagnosis without fabricating unmodeled graph nodes (G3-P01 / Sections 6 & 11).
 *
 * Explicitly records granularity (e.g. `enclosing_class_constant_not_directly_modeled` when G1
 * represents the enclosing class rather than a PHP constant node, or `out_of_scope_file` for SQL)
 * and keeps provisional KARI code labels strictly separated from G2 (#37) formal binding.
 */
final readonly class DiagnosisTarget
{
    public const GRANULARITY_EXACT_NODE = 'exact_node';

    public const GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED = 'enclosing_class_constant_not_directly_modeled';

    public const GRANULARITY_ENCLOSING_METHOD_EXPRESSION = 'enclosing_method_expression';

    public const GRANULARITY_OUT_OF_SCOPE_FILE = 'out_of_scope_file';

    private const ALLOWED_GRANULARITIES = [
        self::GRANULARITY_EXACT_NODE => true,
        self::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED => true,
        self::GRANULARITY_ENCLOSING_METHOD_EXPRESSION => true,
        self::GRANULARITY_OUT_OF_SCOPE_FILE => true,
    ];

    public SnapshotId $snapshot;

    public ?StructureRef $structureRef;

    public ?SourceRange $focusLocation;

    public string $targetGranularity;

    public string $scopeDescription;

    public ?string $kariCode;

    public bool $kariBindingEstablished;

    public function __construct(
        mixed $snapshot,
        mixed $structureRef,
        mixed $focusLocation,
        mixed $targetGranularity,
        mixed $scopeDescription,
        mixed $kariCode = null,
        mixed $kariBindingEstablished = false,
    ) {
        if (! $snapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('snapshot must be an instance of SnapshotId.');
        }

        if ($structureRef !== null && ! $structureRef instanceof StructureRef) {
            throw new InvalidArgumentException('structureRef must be an instance of StructureRef or null.');
        }

        if ($focusLocation !== null && ! $focusLocation instanceof SourceRange) {
            throw new InvalidArgumentException('focusLocation must be an instance of SourceRange or null.');
        }

        if ($structureRef === null && $focusLocation === null) {
            throw new InvalidArgumentException('DiagnosisTarget requires at least one of structureRef or focusLocation.');
        }

        $gran = GraphInput::nonBlankString($targetGranularity, 'targetGranularity');
        if (! isset(self::ALLOWED_GRANULARITIES[$gran])) {
            throw new InvalidArgumentException("Invalid targetGranularity '{$gran}'.");
        }
        if ($gran === self::GRANULARITY_EXACT_NODE && $structureRef === null) {
            throw new InvalidArgumentException('GRANULARITY_EXACT_NODE requires a non-null structureRef.');
        }

        $scope = GraphInput::nonBlankString($scopeDescription, 'scopeDescription');
        $kari = $kariCode === null ? null : GraphInput::nonBlankString($kariCode, 'kariCode');
        $kariBound = GraphInput::strictBool($kariBindingEstablished, 'kariBindingEstablished');

        if ($kariBound && $kari === null) {
            throw new InvalidArgumentException('kariBindingEstablished cannot be true when kariCode is null.');
        }

        $this->snapshot = $snapshot;
        $this->structureRef = $structureRef;
        $this->focusLocation = $focusLocation;
        $this->targetGranularity = $gran;
        $this->scopeDescription = $scope;
        $this->kariCode = $kari;
        $this->kariBindingEstablished = $kariBound;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'snapshot' => [
                'project_id' => $this->snapshot->projectId,
                'import_id' => $this->snapshot->importId,
                'run_id' => $this->snapshot->runId,
                'revision' => $this->snapshot->revision,
                'root_path' => $this->snapshot->rootPath,
            ],
            'structure_node_id' => $this->structureRef?->nodeId,
            'focus_location' => $this->focusLocation === null ? null : [
                'path' => $this->focusLocation->path,
                'start_line' => $this->focusLocation->startLine,
                'end_line' => $this->focusLocation->endLine,
                'content_sha256' => $this->focusLocation->contentSha256,
            ],
            'target_granularity' => $this->targetGranularity,
            'scope_description' => $this->scopeDescription,
            'kari_code' => $this->kariCode,
            'kari_binding_established' => $this->kariBindingEstablished,
        ];
    }
}
