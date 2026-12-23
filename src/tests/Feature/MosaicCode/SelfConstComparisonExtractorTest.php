<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Candidate\SelfConstComparisonCandidate;
use App\MosaicCode\Candidate\SelfConstComparisonExtractor;
use App\MosaicCode\Graph\SnapshotId;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class SelfConstComparisonExtractorTest extends TestCase
{
    public function test_extractor_api_does_not_accept_markers_or_ground_truth_positions(): void
    {
        $method = new ReflectionMethod(SelfConstComparisonExtractor::class, 'extractFromSource');
        $params = array_map(static fn ($p): string => $p->getName(), $method->getParameters());

        self::assertSame(['filePath', 'source', 'snapshot'], $params);
    }

    public function test_c4_unmarked_reservation_rules_extracts_direct_comparisons_only(): void
    {
        $relativePath = 'app/ReservationRules.php';
        $fullPath = dirname(__DIR__, 3).'/samples/reservation-app/unmarked/'.$relativePath;
        $source = file_get_contents($fullPath);
        self::assertIsString($source);
        self::assertStringNotContainsString('KARI(', $source);

        $snapshot = new SnapshotId(
            projectId: 'sample-reservation-app',
            importId: 'unmarked',
            runId: 'g3-min-check',
            revision: 'd928768cb85e24b3ef044ac2049c013f41e4095e:unmarked',
            rootPath: 'samples/reservation-app/unmarked',
        );

        $extractor = new SelfConstComparisonExtractor;
        $candidates = $extractor->extractFromSource($relativePath, $source, $snapshot);

        // Expected direct comparisons in unmarked/app/ReservationRules.php:
        // line 38: $startHour < self::OPEN_HOUR || $endHour > self::CLOSE_HOUR || ($endHour === self::CLOSE_HOUR && $endMinute > 0)
        // line 46: $activeCount >= self::MAX_ACTIVE_PER_CUSTOMER
        // Excluded (not direct comparison operand):
        // line 31: $reservation->minutes() % self::SLOT_MINUTES !== 0
        // line 32: self::SLOT_MINUTES.' 分単位で予約してください。'
        // line 42: $now->modify('+'.self::MAX_DAYS_AHEAD.' days')
        // line 43 / 47: string concatenation
        self::assertCount(4, $candidates);

        $expected = [
            ['constant' => 'OPEN_HOUR', 'operator' => '<', 'side' => 'right', 'line' => 38, 'text' => 'self::OPEN_HOUR'],
            ['constant' => 'CLOSE_HOUR', 'operator' => '>', 'side' => 'right', 'line' => 38, 'text' => 'self::CLOSE_HOUR'],
            ['constant' => 'CLOSE_HOUR', 'operator' => '===', 'side' => 'right', 'line' => 38, 'text' => 'self::CLOSE_HOUR'],
            ['constant' => 'MAX_ACTIVE_PER_CUSTOMER', 'operator' => '>=', 'side' => 'right', 'line' => 46, 'text' => 'self::MAX_ACTIVE_PER_CUSTOMER'],
        ];

        $offsets = [];
        foreach ($expected as $i => $exp) {
            $cand = $candidates[$i];
            self::assertSame($relativePath, $cand->file);
            self::assertSame($exp['constant'], $cand->constantName);
            self::assertSame($exp['operator'], $cand->operator);
            self::assertSame($exp['side'], $cand->side);
            self::assertSame($exp['line'], $cand->startLine);
            self::assertSame($exp['line'], $cand->endLine);
            self::assertSame($exp['text'], substr($source, $cand->startOffset, $cand->endOffset - $cand->startOffset));
            self::assertSame('method:Sample\\ReservationApp\\ReservationRules::errors', $cand->enclosingScope);
            self::assertSame($snapshot->revision, $cand->toArray()['target_version']);
            self::assertSame(hash('sha256', $source), $cand->contentSha256);
            self::assertSame('review_candidate', $cand->toArray()['status']);
            self::assertTrue($cand->isCandidateOnly);
            self::assertFalse($cand->confirmedKari);
            $offsets[] = [$cand->startOffset, $cand->endOffset];
        }

        // All 3 occurrences on line 38 must have distinct offsets.
        self::assertNotSame($offsets[0], $offsets[1]);
        self::assertNotSame($offsets[1], $offsets[2]);
        self::assertNotSame($offsets[0], $offsets[2]);

        // Indirect uses must not appear.
        $constants = array_map(static fn (SelfConstComparisonCandidate $c): string => $c->constantName, $candidates);
        self::assertNotContains('SLOT_MINUTES', $constants);
        self::assertNotContains('MAX_DAYS_AHEAD', $constants);
    }

    public function test_synthetic_markerless_php_handles_same_line_both_sides_and_excludes_indirect_uses(): void
    {
        $source = <<<'PHP'
<?php

namespace Synthetic\Demo;

class LimitChecker
{
    public const MIN_QTY = 1;

    public const MAX_QTY = 10;

    public const STEP = 5;

    public function check(int $qty): bool
    {
        if ($qty % self::STEP !== 0) {
            return false;
        }

        return self::MIN_QTY <= $qty && self::MAX_QTY > self::MIN_QTY && $qty !== self::class;
    }
}
PHP;

        $candidates = (new SelfConstComparisonExtractor)->extractFromSource('app/LimitChecker.php', $source);

        self::assertCount(3, $candidates);

        self::assertSame('MIN_QTY', $candidates[0]->constantName);
        self::assertSame('<=', $candidates[0]->operator);
        self::assertSame('left', $candidates[0]->side);
        self::assertSame('self::MIN_QTY', substr($source, $candidates[0]->startOffset, $candidates[0]->endOffset - $candidates[0]->startOffset));
        self::assertSame('method:Synthetic\\Demo\\LimitChecker::check', $candidates[0]->enclosingScope);
        self::assertNull($candidates[0]->snapshot);

        self::assertSame('MAX_QTY', $candidates[1]->constantName);
        self::assertSame('>', $candidates[1]->operator);
        self::assertSame('left', $candidates[1]->side);
        self::assertSame('self::MAX_QTY', substr($source, $candidates[1]->startOffset, $candidates[1]->endOffset - $candidates[1]->startOffset));

        self::assertSame('MIN_QTY', $candidates[2]->constantName);
        self::assertSame('>', $candidates[2]->operator);
        self::assertSame('right', $candidates[2]->side);
        self::assertSame('self::MIN_QTY', substr($source, $candidates[2]->startOffset, $candidates[2]->endOffset - $candidates[2]->startOffset));

        // Same line, strictly increasing distinct offsets.
        self::assertSame($candidates[0]->startLine, $candidates[1]->startLine);
        self::assertSame($candidates[1]->startLine, $candidates[2]->startLine);
        self::assertLessThan($candidates[1]->startOffset, $candidates[0]->endOffset);
        self::assertLessThan($candidates[2]->startOffset, $candidates[1]->endOffset);
    }
}
