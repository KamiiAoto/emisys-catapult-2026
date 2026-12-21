<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisResult;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\HypothesisSemanticRole;
use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\BuildsF8KernelRegressionFixture;

final class SdaF5CollisionTest extends TestCase
{
    use BuildsF8KernelRegressionFixture;

    private const BASE = 'hyp.other_unidentified';

    private const FALLBACK = self::BASE.'.open_world';

    private function runDiagnosis(array $claims): DiagnosisResult
    {
        $condition = new ConditionFact('c', 'local', DeficiencyCategory::InformationState, 'known_satisfied', ['v']);
        $record = $this->makeVerificationEvidence('v', 'passed', $this->f8InRangeLocation(), ['c']);
        $input = $this->buildDiagnosisInput($this->buildF8Environment(), [$condition], [$record], ['c'], $claims, requireCodeFixVerification: false);

        return (new StructuralDeficiencyDiagnoser)->diagnose($input);
    }

    private function checkReferences(array $claims, string $expected): DiagnosisResult
    {
        $result = $this->runDiagnosis($claims);
        $byId = [];
        $live = [];
        foreach ($result->evaluatedHypotheses as $evaluation) {
            $id = $evaluation->hypothesis->id;
            self::assertArrayNotHasKey($id, $byId);
            $byId[$id] = $evaluation;
            if (in_array($evaluation->status->value, ['supported', 'undetermined'], true)) {
                $live[] = $id;
            }
        }
        self::assertCount(count($claims) + 1, $byId);
        foreach ($claims as $claim) {
            self::assertSame($claim->toArray(), $byId[$claim->id]->hypothesis->toArray());
        }
        self::assertSame(HypothesisKind::OtherUnidentified, $byId[$expected]->hypothesis->kind);
        self::assertSame('undetermined', $byId[$expected]->status->value);
        self::assertContains($expected, $live);
        self::assertSame($live, $result->survivingHypothesisIds);
        self::assertSame(array_values(array_diff($live, [$expected])), $result->survivingKnownHypothesisIds);
        self::assertSame($live, $result->toAtlasPerturbSummary()['surviving_hypothesis_ids']);
        self::assertSame($live, $result->toArray()['hypotheses']['surviving_ids']);
        self::assertSame($result->toArray(), $this->runDiagnosis($claims)->toArray());
        self::assertSame($result->toArray(), $this->runDiagnosis(array_reverse($claims))->toArray());

        return $result;
    }

    public function test_existing_names_and_first_free_suffix_are_stable(): void
    {
        $known = static fn (string $id) => new DiagnosticHypothesis($id, HypothesisKind::ImplementationBug, 'known', ['c']);
        $this->checkReferences([$known('ordinary')], self::BASE);
        $this->checkReferences([$known(self::FALLBACK)], self::BASE);
        $claims = [$known(self::BASE)];
        $this->checkReferences($claims, self::FALLBACK);
        foreach (['', '.1', '.2', '.3', '.5'] as $suffix) {
            $claims[] = $known(self::FALLBACK.$suffix);
        }
        $this->checkReferences($claims, self::FALLBACK.'.4');
    }

    public function test_supported_refuted_and_pending_ids_remain_distinct_from_the_sentinel(): void
    {
        $first = new DiagnosticHypothesis(self::BASE, HypothesisKind::ImplementationBug, 'first', ['c']);
        foreach (['supported' => [['c'], []], 'refuted' => [[], ['c']], 'undetermined' => [['pending'], []]] as $state => [$required, $refuting]) {
            $observations = [];
            foreach (['ordinary', self::FALLBACK] as $id) {
                $claim = new DiagnosticHypothesis($id, HypothesisKind::ConfirmedFixedValue, 'second', $required, $refuting, [DeficiencyCategory::InformationState], false, HypothesisSemanticRole::Other);
                $result = $this->checkReferences([$first, $claim], $id === 'ordinary' ? self::FALLBACK : self::FALLBACK.'.1');
                $entry = array_values(array_filter($result->evaluatedHypotheses, static fn ($item) => $item->hypothesis->id === $id))[0];
                self::assertSame($state, $entry->status->value);
                self::assertSame($state !== 'refuted', in_array($id, $result->survivingHypothesisIds, true));
                $detail = $entry->toArray();
                unset($detail['hypothesis']['id']);
                $observations[] = [$result->status, $detail];
            }
            self::assertSame($observations[0], $observations[1]);
        }
    }
}
