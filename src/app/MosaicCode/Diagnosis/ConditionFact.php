<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\GraphInput;
use InvalidArgumentException;

/**
 * Explicit specification, requirement, or constraint condition evaluated during SDA (G3-P01).
 */
final readonly class ConditionFact
{
    public const STATUS_KNOWN_SATISFIED = 'known_satisfied';

    public const STATUS_KNOWN_UNSATISFIED = 'known_unsatisfied';

    public const STATUS_UNDETERMINED = 'undetermined';

    public const STATUS_CONFLICTED = 'conflicted';

    private const ALLOWED_STATUSES = [
        self::STATUS_KNOWN_SATISFIED => true,
        self::STATUS_KNOWN_UNSATISFIED => true,
        self::STATUS_UNDETERMINED => true,
        self::STATUS_CONFLICTED => true,
    ];

    public string $id;

    public string $description;

    public DeficiencyCategory $category;

    public string $status;

    /** @var list<string> */
    public array $supportingEvidenceIds;

    /** @var list<string> */
    public array $contradictingEvidenceIds;

    /**
     * @param  list<string>  $supportingEvidenceIds
     * @param  list<string>  $contradictingEvidenceIds
     */
    public function __construct(
        mixed $id,
        mixed $description,
        mixed $category,
        mixed $status,
        mixed $supportingEvidenceIds = [],
        mixed $contradictingEvidenceIds = [],
    ) {
        $this->id = GraphInput::nonBlankString($id, 'id');
        $this->description = GraphInput::nonBlankString($description, 'description');

        if (! $category instanceof DeficiencyCategory) {
            throw new InvalidArgumentException('category must be an instance of DeficiencyCategory.');
        }

        $normStatus = GraphInput::nonBlankString($status, 'status');
        if (! isset(self::ALLOWED_STATUSES[$normStatus])) {
            throw new InvalidArgumentException("Invalid condition status '{$normStatus}'.");
        }

        $sup = self::validateIdList($supportingEvidenceIds, 'supportingEvidenceIds');
        $con = self::validateIdList($contradictingEvidenceIds, 'contradictingEvidenceIds');

        $this->category = $category;
        $this->status = $normStatus;
        $this->supportingEvidenceIds = $sup;
        $this->contradictingEvidenceIds = $con;
    }

    /**
     * @return list<string>
     */
    private static function validateIdList(mixed $list, string $field): array
    {
        if (! is_array($list) || ! array_is_list($list)) {
            throw new InvalidArgumentException("{$field} must be a list of non-blank evidence ID strings.");
        }

        /** @var array<string, string> $seen */
        $seen = [];
        foreach ($list as $idx => $entry) {
            $id = GraphInput::nonBlankString($entry, "{$field}.{$idx}");
            $seen['id:'.$id] = $id;
        }
        $ids = array_values($seen);
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'description' => $this->description,
            'category' => $this->category->value,
            'status' => $this->status,
            'supporting_evidence_ids' => $this->supportingEvidenceIds,
            'contradicting_evidence_ids' => $this->contradictingEvidenceIds,
        ];
    }
}
