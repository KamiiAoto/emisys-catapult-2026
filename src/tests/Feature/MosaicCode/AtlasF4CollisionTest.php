<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Atlas\AtlasDiagnosisBundle;
use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\HypothesisSemanticRole;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\BuildsF8KernelRegressionFixture;

final class AtlasF4CollisionTest extends TestCase
{
    use BuildsF8KernelRegressionFixture;

    private const BASE = 'hyp.other_unidentified';

    private function diagnose(array $claims, bool $conflict = false): AtlasDiagnosisBundle
    {
        $records = [$this->makeVerificationEvidence('v', 'passed', $this->f8InRangeLocation(), ['c'])];
        if ($conflict) {
            $records[] = $this->makeVerificationEvidence('bad', 'failed', $this->f8InRangeLocation(), ['c']);
        }
        $c = new ConditionFact('c', 'local', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, array_column($records, 'id'));

        return $this->runAtlasRegressionCase($this->buildF8Environment(), [$c], $records, ['c'], $claims)['bundle'];
    }

    private function residual(array $claims, AtlasDiagnosisBundle $bundle): string
    {
        $actual = [];
        foreach ($bundle->diagnosisResult->evaluatedHypotheses as $item) {
            self::assertArrayNotHasKey($item->hypothesis->id, $actual);
            $actual[$item->hypothesis->id] = $item->hypothesis;
        }
        foreach ($claims as $claim) {
            self::assertArrayHasKey($claim->id, $actual);
            self::assertSame($claim->toArray(), $actual[$claim->id]->toArray());
            unset($actual[$claim->id]);
        }
        self::assertCount(1, $actual);
        $other = array_values($actual)[0];
        self::assertSame(HypothesisKind::OtherUnidentified, $other->kind);

        return $other->id;
    }

    public function test_generated_ids_remain_free_under_repeated_collisions_and_reordering(): void
    {
        $claims = [];
        foreach ([self::BASE, '7', '07', '1.10', '1.1'] as $key) {
            $claims[] = new DiagnosticHypothesis($key, HypothesisKind::ImplementationBug, 'input', ['c']);
        }
        for ($i = 0; $i < 4; $i++) {
            $a = $this->diagnose($claims);
            $id = $this->residual($claims, $a);
            foreach ([$claims, array_reverse($claims)] as $order) {
                $b = $this->diagnose($order);
                self::assertSame($id, $this->residual($claims, $b));
                self::assertSame($a->toPerturbPayload(), $b->toPerturbPayload());
            }
            $claims[] = new DiagnosticHypothesis($id, HypothesisKind::ImplementationBug, 'occupied', [], ['c']);
        }
    }

    public function test_roles_conditions_and_evidence_survive_renaming(): void
    {
        foreach ([false, true] as $conflict) {
            $digests = [];
            foreach (HypothesisSemanticRole::cases() as $role) {
                $rows = [];
                foreach (['normal', self::BASE] as $id) {
                    $claim = new DiagnosticHypothesis($id, HypothesisKind::ConfirmedFixedValue, 'fixed', ['c'], ['other'], [DeficiencyCategory::InformationState], semanticRole: $role);
                    $bundle = $this->diagnose([$claim], $conflict);
                    $this->residual([$claim], $bundle);
                    $d = $bundle->diagnosisResult;
                    $conditions = str_replace(
                        "Confirmed fixed hypothesis {$id} conflicts with eligible rule ",
                        'Confirmed fixed hypothesis <input> conflicts with eligible rule ',
                        json_encode($d->evaluatedConditions, JSON_THROW_ON_ERROR),
                    );
                    $rows[] = [$d->status, $bundle->resolutionClassification, $conditions, $d->conflictResolutionConditionIds, $bundle->manualReviewRequired, $bundle->questionRequired, $bundle->questionGenerationEligible];
                    if ($conflict) {
                        self::assertNotEmpty($d->conflictedConditions);
                    }
                    if ($id === self::BASE) {
                        $digests[] = $d->binding->diagnosisContextDigest;
                    }
                }
                self::assertEquals($rows[0], $rows[1]);
            }
            self::assertCount(4, array_unique($digests));
        }
    }

    public function test_existing_residual_is_not_duplicated(): void
    {
        $known = new DiagnosticHypothesis(self::BASE, HypothesisKind::ImplementationBug, 'known');
        $other = new DiagnosticHypothesis('existing', HypothesisKind::OtherUnidentified, 'other');
        $bundle = $this->diagnose([$known, $other]);
        self::assertSame($other->id, $this->residual([$known], $bundle));
    }
}
