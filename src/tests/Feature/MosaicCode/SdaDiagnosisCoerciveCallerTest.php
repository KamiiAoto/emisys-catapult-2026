<?php

// Deliberately WITHOUT declare(strict_types=1) to verify G3-P01 coercive caller boundaries.

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisAssurance;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisInput;
use App\MosaicCode\Diagnosis\DiagnosisLifecycleState;
use App\MosaicCode\Diagnosis\DiagnosisResult;
use App\MosaicCode\Diagnosis\DiagnosisSubjectBinding;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\EvaluatedHypothesis;
use App\MosaicCode\Diagnosis\HypothesisEvaluationStatus;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;
use App\MosaicCode\Diagnosis\TraversalRequirement;
use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Non-strict_types coercive caller and sealed-result boundary test suite for G3-P01.
 */
final class SdaDiagnosisCoerciveCallerTest extends TestCase
{
    public function test_diagnosis_result_is_sealed_and_all_public_dtos_reject_coercive_or_invalid_inputs(): void
    {
        $ref = new ReflectionClass(DiagnosisResult::class);
        self::assertTrue($ref->isFinal());
        self::assertTrue($ref->isReadOnly());
        self::assertTrue($ref->getConstructor()?->isPrivate());
        self::assertFalse($ref->hasMethod('build'));
        self::assertTrue($ref->hasMethod('execute'));

        $snap = new SnapshotId('p', 'i', 'r', 'rev', '.');
        $sref = new StructureRef($snap, 'method:A::m');

        $attacks = [
            'ConditionFact invalid status' => static fn () => new ConditionFact('c1', 'desc', DeficiencyCategory::InformationState, 'invalid_status'),
            'ConditionFact int id' => static fn () => new ConditionFact(123, 'desc', DeficiencyCategory::InformationState, ConditionFact::STATUS_UNDETERMINED),
            'DiagnosisEvidence invalid kind' => static fn () => new DiagnosisEvidence('e1', 'unknown_kind', 'sum'),
            // @phpstan-ignore argument.type (deliberately testing runtime rejection of non-string attribute value)
            'DiagnosisEvidence non-string attribute' => static fn () => new DiagnosisEvidence('e1', DiagnosisEvidence::KIND_SPECIFICATION, 'sum', null, null, null, ['k' => 123]),
            'DiagnosisLifecycleState coercive int bool' => static fn () => new DiagnosisLifecycleState(placeholderCandidatePresent: 1),
            'DiagnosisLifecycleState string bool' => static fn () => new DiagnosisLifecycleState(fixVerified: 'yes'),
            'DiagnosticHypothesis invalid kind' => static fn () => new DiagnosticHypothesis('h1', 'fixed', 'sum'),
            // @phpstan-ignore argument.type (deliberately testing runtime rejection of associative list)
            'DiagnosticHypothesis associative deficiencies' => static fn () => new DiagnosticHypothesis('h1', HypothesisKind::ConfirmedFixedValue, 'sum', [], [], ['a' => DeficiencyCategory::InformationState]),
            'EvaluatedHypothesis wrong type' => static fn () => new EvaluatedHypothesis('not-hyp', HypothesisEvaluationStatus::Supported),
            'DiagnosisTarget both null' => static fn () => new DiagnosisTarget($snap, null, null, DiagnosisTarget::GRANULARITY_EXACT_NODE, 'scope'),
            'DiagnosisTarget invalid granularity' => static fn () => new DiagnosisTarget($snap, $sref, null, 'bad_granularity', 'scope'),
            'DiagnosisTarget exact_node with null structureRef' => static fn () => new DiagnosisTarget($snap, null, new SourceRange($snap, 'a.php', 1, 1), DiagnosisTarget::GRANULARITY_EXACT_NODE, 'scope'),
            'DiagnosisTarget kariBound without code' => static fn () => new DiagnosisTarget($snap, $sref, null, DiagnosisTarget::GRANULARITY_EXACT_NODE, 'scope', null, true),
            'DiagnosticHypothesis overlapping required and refuting' => static fn () => new DiagnosticHypothesis('h.overlap', HypothesisKind::ImplementationBug, 'bad', ['c1'], ['c1']),
            'DiagnosisEvidence invalid snapshot policy' => static fn () => new DiagnosisEvidence('e1', DiagnosisEvidence::KIND_SPECIFICATION, 'sum', crossSnapshotPolicy: 'bad_policy'),
            'DiagnosisEvidence carry_forward without reverificationId' => static fn () => new DiagnosisEvidence('e1', DiagnosisEvidence::KIND_CODE_OBSERVATION, 'sum', crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD),
            'TraversalRequirement both null' => static fn () => new TraversalRequirement('r1', 'p', null, null, TraversalDirection::Forward, [RelationType::Calls]),
            'DiagnosisAssurance completed status contradiction' => static fn () => new DiagnosisAssurance(true, CoverageVerdict::Partial, false, CoverageVerdict::Partial, false, false, true, [], DiagnosisAssurance::EXPLORATION_COMPLETED),
            'DiagnosisInput bad target' => static fn () => new DiagnosisInput('bad', 'bad'),
            'DiagnosisAssurance coercive bool' => static fn () => new DiagnosisAssurance(1, CoverageVerdict::Partial, false, CoverageVerdict::Partial, false, true, true, []),
            'DiagnosisAssurance complete without DeclaredScopeCovered' => static fn () => new DiagnosisAssurance(true, CoverageVerdict::Partial, true, CoverageVerdict::Partial, false, true, true, []),
            'DiagnosisSubjectBinding bad input' => static fn () => DiagnosisSubjectBinding::create('bad'),
            'DiagnosisResult::execute bad input' => static fn () => DiagnosisResult::execute('bad'),
            'StructuralDeficiencyDiagnoser::diagnose bad input' => static fn () => (new StructuralDeficiencyDiagnoser)->diagnose('bad'),
        ];

        foreach ($attacks as $label => $attack) {
            try {
                $attack();
                self::fail("Expected InvalidArgumentException for: {$label}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // CE-G3-R1-06b: DiagnosisInput::fromExtractionResult() must ALSO reject coercive non-strict bool/arg inputs!
        $extractor = new PhpProjectGraphExtractor;
        $c4Snap = new SnapshotId('sample-reservation-app', 'coercive', 'run-1', '53eb9cc8:marked', 'samples/reservation-app/marked');
        $ext = $extractor->extractFromDirectory(dirname(__DIR__, 3), 'samples/reservation-app/marked', $c4Snap);
        $c4Target = new DiagnosisTarget(
            $c4Snap,
            new StructureRef($c4Snap, 'class:Sample\\ReservationApp\\ReservationRules'),
            new SourceRange($c4Snap, 'app/ReservationRules.php', 13, 13),
            DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
            'Coercive fromExtractionResult test',
        );

        $fromExtAttacks = [
            'fromExtractionResult coercive int requireCoverageForResolution=0' => static fn () => DiagnosisInput::fromExtractionResult($c4Target, $ext, requireCoverageForResolution: 0),
            'fromExtractionResult coercive string requireCompleteExploration=yes' => static fn () => DiagnosisInput::fromExtractionResult($c4Target, $ext, requireCompleteExploration: 'yes'),
            'fromExtractionResult coercive int requireCodeFixVerificationForResolution=1' => static fn () => DiagnosisInput::fromExtractionResult($c4Target, $ext, requireCodeFixVerificationForResolution: 1),
            'fromExtractionResult coercive string requireMarkerRemovalForResolution=0' => static fn () => DiagnosisInput::fromExtractionResult($c4Target, $ext, requireMarkerRemovalForResolution: '0'),
            'fromExtractionResult non-PhpGraphExtractionResult' => static fn () => DiagnosisInput::fromExtractionResult($c4Target, 'bad'),
        ];

        foreach ($fromExtAttacks as $label => $attack) {
            try {
                $attack();
                self::fail("Expected InvalidArgumentException for: {$label}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
