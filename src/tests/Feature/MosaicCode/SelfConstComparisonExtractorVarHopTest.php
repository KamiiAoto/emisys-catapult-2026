<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Candidate\SelfConstCandidateG7Adapter;
use App\MosaicCode\Candidate\SelfConstComparisonCandidate;
use App\MosaicCode\Candidate\SelfConstComparisonExtractor;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Verification\CandidateVerificationCategory;
use App\MosaicCode\Verification\CandidateVerificationOutcome;
use App\MosaicCode\Verification\G3CandidateReferenceValidator;
use App\MosaicCode\Verification\TrustedVerificationContext;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SelfConstComparisonExtractorVarHopTest extends TestCase
{
    public function test_extracts_positive_renamed_variable_and_preserves_distinct_assign_and_use_positions(): void
    {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

namespace Synthetic\Shipping;

final class DailyParcelQuota
{
    public const MAX_DAILY_PARCELS = 25;

    public function exceedsQuota(int $submittedCount): bool
    {
        $threshold = self::MAX_DAILY_PARCELS;

        return $submittedCount > $threshold;
    }
}
PHP;

        $candidates = (new SelfConstComparisonExtractor)->extractFromSource('app/Shipping/DailyParcelQuota.php', $source);

        self::assertCount(1, $candidates);
        $cand = $candidates[0];

        self::assertSame('local_var_hop', $cand->matchKind);
        self::assertSame('$threshold', $cand->viaVariable);
        self::assertSame('MAX_DAILY_PARCELS', $cand->constantName);
        self::assertSame('>', $cand->operator);
        self::assertSame('right', $cand->side);
        self::assertSame('method:Synthetic\\Shipping\\DailyParcelQuota::exceedsQuota', $cand->enclosingScope);
        self::assertTrue($cand->isCandidateOnly);
        self::assertFalse($cand->confirmedKari);

        // Assignment-side constant reference position.
        self::assertSame(13, $cand->assignmentStartLine);
        self::assertSame(13, $cand->assignmentEndLine);
        self::assertNotNull($cand->assignmentStartOffset);
        self::assertNotNull($cand->assignmentEndOffset);
        self::assertSame(
            'self::MAX_DAILY_PARCELS',
            substr($source, $cand->assignmentStartOffset, $cand->assignmentEndOffset - $cand->assignmentStartOffset),
        );

        // Comparison-side variable use position.
        self::assertSame(15, $cand->startLine);
        self::assertSame(15, $cand->endLine);
        self::assertSame(
            '$threshold',
            substr($source, $cand->startOffset, $cand->endOffset - $cand->startOffset),
        );
        self::assertNotSame($cand->assignmentStartOffset, $cand->startOffset);

        $array = $cand->toArray();
        self::assertSame('local_var_hop', $array['match_kind']);
        self::assertSame('$threshold', $array['via_variable']);
        self::assertSame('review_candidate', $array['status']);
        self::assertTrue($array['is_candidate_only']);
        self::assertFalse($array['confirmed_kari']);
        self::assertSame(13, $array['assignment']['start_line']);
        self::assertSame(15, $array['comparison_use']['start_line']);
    }

    public function test_extracts_positive_scalar_literal_comparison_peers(): void
    {
        $extractor = new SelfConstComparisonExtractor;

        $literalCases = [
            'int_literal' => ['$limit >= 3', '>='],
            'negative_int_literal' => ['$limit > -1', '>'],
            'float_literal' => ['$limit < 2.5', '<'],
            'string_literal' => ["\$limit >= '09:00'", '>='],
            'bool_literal' => ['$limit === true', '==='],
        ];

        foreach ($literalCases as $name => [$expr, $operator]) {
            $source = <<<PHP
<?php

declare(strict_types=1);

namespace Synthetic\\Scalar;

final class ScalarPeer_{$name}
{
    public const SAMPLE_VALUE = 3;

    public function check(): bool
    {
        \$limit = self::SAMPLE_VALUE;

        return {$expr};
    }
}
PHP;
            $candidates = $extractor->extractFromSource("app/Scalar/{$name}.php", $source);
            self::assertCount(1, $candidates, "Expected scalar literal case '{$name}' to be extracted.");
            self::assertSame('local_var_hop', $candidates[0]->matchKind);
            self::assertSame('left', $candidates[0]->side);
            self::assertSame($operator, $candidates[0]->operator);
        }
    }

    public function test_direct_comparisons_are_not_restricted_by_var_hop_peer_rules(): void
    {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

namespace Synthetic\Direct;

final class DirectUnrestricted
{
    public const MAX_ITEMS = 5;

    private function mutateAndGet(int &$count): int
    {
        $count++;

        return $count;
    }

    public function withCall(int $count): bool
    {
        return $this->mutateAndGet($count) >= self::MAX_ITEMS;
    }

    public function withAssign(int $count): bool
    {
        return ($count = 10) >= self::MAX_ITEMS;
    }
}
PHP;

        $candidates = (new SelfConstComparisonExtractor)->extractFromSource('app/Direct/DirectUnrestricted.php', $source);
        self::assertCount(2, $candidates);
        self::assertSame('direct', $candidates[0]->matchKind);
        self::assertSame('direct', $candidates[1]->matchKind);
    }

    public function test_negative_cases_including_side_effects_and_non_simple_peers_are_ignored(): void
    {
        $extractor = new SelfConstComparisonExtractor;

        $negativeCases = [
            'overwrite_before_comparison' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class OverwriteCase
{
    public const MAX_ITEMS = 5;
    public function check(int $count): bool
    {
        $limit = self::MAX_ITEMS;
        $limit = 10;
        return $count >= $limit;
    }
}
PHP,
            'branch_assignment' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class BranchCase
{
    public const MAX_ITEMS = 5;
    public function check(int $count, bool $enabled): bool
    {
        if ($enabled) {
            $limit = self::MAX_ITEMS;
        }
        return $count >= $limit;
    }
}
PHP,
            'reference_assignment_alias' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class RefAssignCase
{
    public const MAX_ITEMS = 5;
    public function check(int $count): bool
    {
        $limit = self::MAX_ITEMS;
        $alias = &$limit;
        return $count >= $alias;
    }
}
PHP,
            'reference_assignment_target' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class RefTargetCase
{
    public const MAX_ITEMS = 5;
    public function check(int $count): bool
    {
        $sourceVal = self::MAX_ITEMS;
        $limit = &$sourceVal;
        return $count >= $limit;
    }
}
PHP,
            'cross_branch_comparison' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class CrossBranchCompareCase
{
    public const MAX_ITEMS = 5;
    public function check(int $count, bool $strict): bool
    {
        $limit = self::MAX_ITEMS;
        if ($strict) {
            return $count >= $limit;
        }
        return false;
    }
}
PHP,
            'compound_target_expression' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class CompoundCase
{
    public const MAX_ITEMS = 5;
    public function check(int $count): bool
    {
        $limit = self::MAX_ITEMS;
        return $count >= $limit + 1;
    }
}
PHP,
            'overwrite_target_var_in_comparison_left' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class OverwriteInComparisonLeft
{
    public const MAX_ITEMS = 5;
    public function check(): bool
    {
        $limit = self::MAX_ITEMS;
        return ($limit = 10) >= $limit;
    }
}
PHP,
            'overwrite_target_var_in_comparison_right' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class OverwriteInComparisonRight
{
    public const MAX_ITEMS = 5;
    public function check(): bool
    {
        $limit = self::MAX_ITEMS;
        return $limit >= ($limit = 10);
    }
}
PHP,
            'assign_other_var_in_comparison' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class AssignOtherInComparison
{
    public const MAX_ITEMS = 5;
    public function check(int $count): bool
    {
        $limit = self::MAX_ITEMS;
        return ($count = 10) >= $limit;
    }
}
PHP,
            'increment_target_var_in_comparison' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class IncrementInComparison
{
    public const MAX_ITEMS = 5;
    public function check(): bool
    {
        $limit = self::MAX_ITEMS;
        return $limit >= $limit++;
    }
}
PHP,
            'pass_by_ref_free_function_call' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
function mutateByRef(int &$value): int
{
    $value = 0;
    return $value;
}
final class PassByRefFuncCase
{
    public const MAX_ITEMS = 5;
    public function check(): bool
    {
        $limit = self::MAX_ITEMS;
        return $limit >= mutateByRef($limit);
    }
}
PHP,
            'pass_by_ref_method_call' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class PassByRefMethodCase
{
    public const MAX_ITEMS = 5;
    private function mutateByRef(int &$value): int
    {
        $value = 0;
        return $value;
    }
    public function check(): bool
    {
        $limit = self::MAX_ITEMS;
        return $limit >= $this->mutateByRef($limit);
    }
}
PHP,
            'peer_method_call' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class PeerMethodCallCase
{
    public const MAX_ITEMS = 5;
    private function getCount(): int
    {
        return 10;
    }
    public function check(): bool
    {
        $limit = self::MAX_ITEMS;
        return $this->getCount() >= $limit;
    }
}
PHP,
            'same_variable_comparison' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class SameVarCase
{
    public const MAX_ITEMS = 5;
    public function check(): bool
    {
        $limit = self::MAX_ITEMS;
        return $limit >= $limit;
    }
}
PHP,
            'compound_peer_expression' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class CompoundPeerCase
{
    public const MAX_ITEMS = 5;
    public function check(int $count): bool
    {
        $limit = self::MAX_ITEMS;
        return ($count + 1) >= $limit;
    }
}
PHP,
            'interpolated_string_peer' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class InterpolatedPeerCase
{
    public const MAX_ITEMS = 5;
    public function check(int $count): bool
    {
        $limit = self::MAX_ITEMS;
        return "{$count}" >= $limit;
    }
}
PHP,
            'superglobal_peer' => <<<'PHP'
<?php
declare(strict_types=1);
namespace Synthetic\Neg;
final class SuperglobalPeerCase
{
    public const MAX_ITEMS = 5;
    public function check(): bool
    {
        $limit = self::MAX_ITEMS;
        return $_GET['count'] >= $limit;
    }
}
PHP,
        ];

        foreach ($negativeCases as $name => $source) {
            self::assertSame(
                [],
                $extractor->extractFromSource("app/Neg/{$name}.php", $source),
                "Negative case '{$name}' must not be extracted.",
            );
        }
    }

    public function test_t2_local_var_hop_passes_unchanged_g7_as_unapproved_candidate_with_full_multiline_quote(): void
    {
        $relativePath = 'app/Booking/ReservationQuota.php';
        $source = $this->t2Source();
        $snapshotV2 = $this->makeSnapshot('v2');

        $candidates = (new SelfConstComparisonExtractor)->extractFromSource($relativePath, $source, $snapshotV2);
        self::assertCount(1, $candidates);
        $cand = $candidates[0];
        self::assertSame('local_var_hop', $cand->matchKind);

        $contextV2 = $this->buildContext($relativePath, $source, $snapshotV2);
        $adapter = new SelfConstCandidateG7Adapter;
        $verified = $adapter->verify($candidates, [$relativePath => $source], $contextV2);

        $result = $verified['result'];
        self::assertSame(CandidateVerificationOutcome::Candidate, $result->outcome);
        self::assertTrue($result->passed());
        self::assertSame([], $result->violations);
        self::assertTrue($result->isCandidateOnly);
        self::assertFalse($result->semanticValidityProven);
        self::assertFalse($result->businessCorrectnessProven);
        self::assertFalse($result->approvalGranted);

        $expectedQuote = implode("\n", [
            '        $limit = self::MAX_BOOKINGS_PER_USER;',
            '',
            '        return $activeCount >= $limit;',
        ]);
        self::assertCount(1, $result->candidates);
        $g7Cand = $result->candidates[0];
        self::assertSame($relativePath, $g7Cand->file);
        self::assertSame(13, $g7Cand->startLine);
        self::assertSame(15, $g7Cand->endLine);
        self::assertSame($expectedQuote, $g7Cand->quote);
        self::assertSame(['method:CivicsHall\\Booking\\ReservationQuota::hasReachedLimit'], $g7Cand->nodeIds);
        self::assertSame([], $g7Cand->kariCodes);
        self::assertTrue($g7Cand->isCandidateOnly);
        self::assertFalse($g7Cand->confirmedFact);

        // Verify unchanged G7 payload schema and factual non-claiming description.
        $decoded = json_decode($verified['raw_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['candidates'], array_keys($decoded));
        self::assertSame(['description', 'evidence', 'node_ids', 'kari_codes'], array_keys($decoded['candidates'][0]));
        self::assertSame(['file', 'start_line', 'end_line', 'quote'], array_keys($decoded['candidates'][0]['evidence']));
        self::assertStringNotContainsString('仮置き', $decoded['candidates'][0]['description']);
        self::assertStringNotContainsString('KARI', $decoded['candidates'][0]['description']);
        self::assertStringContainsString('変数の対応や仕様確定は未保証', $decoded['candidates'][0]['description']);

        // Verify adapter keeps both byte positions separately.
        self::assertCount(1, $verified['candidate_map']);
        $mapEntry = $verified['candidate_map'][0];
        self::assertSame('local_var_hop', $mapEntry['match_kind']);
        self::assertNotNull($mapEntry['assignment_byte_position']);
        $assignPos = $mapEntry['assignment_byte_position'];
        $compPos = $mapEntry['comparison_byte_position'];
        self::assertSame(13, $assignPos['start_line']);
        self::assertSame(13, $assignPos['end_line']);
        self::assertSame(
            'self::MAX_BOOKINGS_PER_USER',
            substr($source, $assignPos['start_offset'], $assignPos['end_offset'] - $assignPos['start_offset']),
        );
        self::assertSame(15, $compPos['start_line']);
        self::assertSame(15, $compPos['end_line']);
        self::assertSame(
            '$limit',
            substr($source, $compPos['start_offset'], $compPos['end_offset'] - $compPos['start_offset']),
        );
        self::assertNotSame($assignPos['start_offset'], $compPos['start_offset']);
    }

    public function test_adapter_rejects_tampered_assignment_and_comparison_positions(): void
    {
        $relativePath = 'app/Booking/ReservationQuota.php';
        $source = $this->t2Source();
        $snapshot = $this->makeSnapshot('v2');
        $context = $this->buildContext($relativePath, $source, $snapshot);
        $adapter = new SelfConstCandidateG7Adapter;

        $candidates = (new SelfConstComparisonExtractor)->extractFromSource($relativePath, $source, $snapshot);
        self::assertCount(1, $candidates);
        $orig = $candidates[0];
        self::assertNotNull($orig->assignmentStartOffset);
        self::assertNotNull($orig->assignmentEndOffset);
        self::assertNotNull($orig->assignmentStartLine);
        self::assertNotNull($orig->assignmentEndLine);

        $tamperedCases = [
            'assignment_offset_shifted' => new SelfConstComparisonCandidate(
                file: $orig->file,
                startOffset: $orig->startOffset,
                endOffset: $orig->endOffset,
                startLine: $orig->startLine,
                endLine: $orig->endLine,
                constantName: $orig->constantName,
                operator: $orig->operator,
                side: $orig->side,
                enclosingScope: $orig->enclosingScope,
                snapshot: $orig->snapshot,
                contentSha256: $orig->contentSha256,
                matchKind: 'local_var_hop',
                viaVariable: $orig->viaVariable,
                assignmentStartOffset: $orig->assignmentStartOffset + 1,
                assignmentEndOffset: $orig->assignmentEndOffset,
                assignmentStartLine: $orig->assignmentStartLine,
                assignmentEndLine: $orig->assignmentEndLine,
            ),
            'assignment_line_shifted' => new SelfConstComparisonCandidate(
                file: $orig->file,
                startOffset: $orig->startOffset,
                endOffset: $orig->endOffset,
                startLine: $orig->startLine,
                endLine: $orig->endLine,
                constantName: $orig->constantName,
                operator: $orig->operator,
                side: $orig->side,
                enclosingScope: $orig->enclosingScope,
                snapshot: $orig->snapshot,
                contentSha256: $orig->contentSha256,
                matchKind: 'local_var_hop',
                viaVariable: $orig->viaVariable,
                assignmentStartOffset: $orig->assignmentStartOffset,
                assignmentEndOffset: $orig->assignmentEndOffset,
                assignmentStartLine: 14,
                assignmentEndLine: 14,
            ),
            'comparison_offset_shifted' => new SelfConstComparisonCandidate(
                file: $orig->file,
                startOffset: $orig->startOffset + 1,
                endOffset: $orig->endOffset,
                startLine: $orig->startLine,
                endLine: $orig->endLine,
                constantName: $orig->constantName,
                operator: $orig->operator,
                side: $orig->side,
                enclosingScope: $orig->enclosingScope,
                snapshot: $orig->snapshot,
                contentSha256: $orig->contentSha256,
                matchKind: 'local_var_hop',
                viaVariable: $orig->viaVariable,
                assignmentStartOffset: $orig->assignmentStartOffset,
                assignmentEndOffset: $orig->assignmentEndOffset,
                assignmentStartLine: $orig->assignmentStartLine,
                assignmentEndLine: $orig->assignmentEndLine,
            ),
            'comparison_line_shifted' => new SelfConstComparisonCandidate(
                file: $orig->file,
                startOffset: $orig->startOffset,
                endOffset: $orig->endOffset,
                startLine: 16,
                endLine: 16,
                constantName: $orig->constantName,
                operator: $orig->operator,
                side: $orig->side,
                enclosingScope: $orig->enclosingScope,
                snapshot: $orig->snapshot,
                contentSha256: $orig->contentSha256,
                matchKind: 'local_var_hop',
                viaVariable: $orig->viaVariable,
                assignmentStartOffset: $orig->assignmentStartOffset,
                assignmentEndOffset: $orig->assignmentEndOffset,
                assignmentStartLine: $orig->assignmentStartLine,
                assignmentEndLine: $orig->assignmentEndLine,
            ),
            'assignment_after_comparison' => new SelfConstComparisonCandidate(
                file: $orig->file,
                startOffset: $orig->assignmentStartOffset,
                endOffset: $orig->assignmentEndOffset,
                startLine: $orig->assignmentStartLine,
                endLine: $orig->assignmentEndLine,
                constantName: $orig->constantName,
                operator: $orig->operator,
                side: $orig->side,
                enclosingScope: $orig->enclosingScope,
                snapshot: $orig->snapshot,
                contentSha256: $orig->contentSha256,
                matchKind: 'local_var_hop',
                viaVariable: $orig->viaVariable,
                assignmentStartOffset: $orig->startOffset,
                assignmentEndOffset: $orig->endOffset,
                assignmentStartLine: $orig->startLine,
                assignmentEndLine: $orig->endLine,
            ),
            'non_method_scope' => new SelfConstComparisonCandidate(
                file: $orig->file,
                startOffset: $orig->startOffset,
                endOffset: $orig->endOffset,
                startLine: $orig->startLine,
                endLine: $orig->endLine,
                constantName: $orig->constantName,
                operator: $orig->operator,
                side: $orig->side,
                enclosingScope: 'class:CivicsHall\\Booking\\ReservationQuota',
                snapshot: $orig->snapshot,
                contentSha256: $orig->contentSha256,
                matchKind: 'local_var_hop',
                viaVariable: $orig->viaVariable,
                assignmentStartOffset: $orig->assignmentStartOffset,
                assignmentEndOffset: $orig->assignmentEndOffset,
                assignmentStartLine: $orig->assignmentStartLine,
                assignmentEndLine: $orig->assignmentEndLine,
            ),
        ];

        foreach ($tamperedCases as $label => $tampered) {
            try {
                $adapter->adapt([$tampered], [$relativePath => $source], $context);
                self::fail("Expected InvalidArgumentException for tampered case '{$label}'.");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_adapter_rejects_assignment_and_comparison_in_different_methods(): void
    {
        $relativePath = 'app/Booking/TwoMethods.php';
        $source = <<<'PHP'
<?php

declare(strict_types=1);

namespace CivicsHall\Booking;

final class TwoMethods
{
    public const MAX_BOOKINGS_PER_USER = 3;

    public function assignOnly(): void
    {
        $limit = self::MAX_BOOKINGS_PER_USER;
    }

    public function compareOnly(int $activeCount, int $limit): bool
    {
        return $activeCount >= $limit;
    }
}
PHP;
        $snapshot = $this->makeSnapshot('v2');
        $context = $this->buildContext($relativePath, $source, $snapshot);

        $assignPos = strpos($source, 'self::MAX_BOOKINGS_PER_USER');
        $compPos = strpos($source, '$limit;');
        self::assertIsInt($assignPos);
        self::assertIsInt($compPos);

        $crossMethod = new SelfConstComparisonCandidate(
            file: $relativePath,
            startOffset: $compPos,
            endOffset: $compPos + strlen('$limit'),
            startLine: 18,
            endLine: 18,
            constantName: 'MAX_BOOKINGS_PER_USER',
            operator: '>=',
            side: 'right',
            enclosingScope: 'method:CivicsHall\\Booking\\TwoMethods::assignOnly',
            snapshot: $snapshot,
            contentSha256: hash('sha256', $source),
            matchKind: 'local_var_hop',
            viaVariable: '$limit',
            assignmentStartOffset: $assignPos,
            assignmentEndOffset: $assignPos + strlen('self::MAX_BOOKINGS_PER_USER'),
            assignmentStartLine: 13,
            assignmentEndLine: 13,
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("does not contain {$relativePath}:13-18");
        (new SelfConstCandidateG7Adapter)->adapt([$crossMethod], [$relativePath => $source], $context);
    }

    public function test_g7_rejects_tampered_multiline_quote_and_different_version(): void
    {
        $relativePath = 'app/Booking/ReservationQuota.php';
        $source = $this->t2Source();
        $v1 = $this->makeSnapshot('v1');
        $v2 = $this->makeSnapshot('v2');

        $contextV1 = $this->buildContext($relativePath, $source, $v1);
        $contextV2 = $this->buildContext($relativePath, $source, $v2);

        $candidates = (new SelfConstComparisonExtractor)->extractFromSource($relativePath, $source, $v2);
        $adapter = new SelfConstCandidateG7Adapter;
        $validator = new G3CandidateReferenceValidator;

        $adapted = $adapter->adapt($candidates, [$relativePath => $source], $contextV2);
        $decoded = json_decode($adapted['raw_json'], true, 512, JSON_THROW_ON_ERROR);

        $tamperedQuotes = [
            'assignment_line_tampered' => implode("\n", [
                '        $limit = self::OTHER_LIMIT;',
                '',
                '        return $activeCount >= $limit;',
            ]),
            'comparison_line_tampered' => implode("\n", [
                '        $limit = self::MAX_BOOKINGS_PER_USER;',
                '',
                '        return $activeCount >= $other;',
            ]),
            'assignment_line_only' => '        $limit = self::MAX_BOOKINGS_PER_USER;',
        ];

        foreach ($tamperedQuotes as $label => $quote) {
            $payload = $decoded;
            $payload['candidates'][0]['evidence']['quote'] = $quote;
            $res = $validator->validate(
                json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $contextV2,
                $adapted['request_binding'],
            );
            self::assertSame(CandidateVerificationOutcome::Rejected, $res->outcome, "Expected rejection for '{$label}'.");
            self::assertSame('evidence_mismatch', $res->classification());
            self::assertSame(CandidateVerificationCategory::SourceEvidence, $res->violations[0]->category);
        }

        // G7 rejects payload/binding from v2 validated against v1 context.
        $wrongVersionResult = $validator->validate(
            $adapted['raw_json'],
            $contextV1,
            $adapted['request_binding'],
        );
        self::assertSame(CandidateVerificationOutcome::Rejected, $wrongVersionResult->outcome);
        self::assertSame('stale_or_wrong_context', $wrongVersionResult->classification());
        self::assertSame(CandidateVerificationCategory::ContextBinding, $wrongVersionResult->violations[0]->category);

        // Adapter refuses pairing v2 candidate with v1 context.
        $this->expectException(InvalidArgumentException::class);
        $adapter->adapt($candidates, [$relativePath => $source], $contextV1);
    }

    private function t2Source(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

namespace CivicsHall\Booking;

final class ReservationQuota
{
    public const MAX_BOOKINGS_PER_USER = 3;

    public function hasReachedLimit(int $activeCount): bool
    {
        $limit = self::MAX_BOOKINGS_PER_USER;

        return $activeCount >= $limit;
    }
}
PHP;
    }

    private function makeSnapshot(string $revision): SnapshotId
    {
        return new SnapshotId(
            projectId: 'synthetic-civics-hall',
            importId: 'var-hop-'.$revision,
            runId: 'var-hop-run-'.$revision,
            revision: $revision,
            rootPath: '.',
        );
    }

    private function buildContext(string $relativePath, string $source, SnapshotId $snapshot): TrustedVerificationContext
    {
        $extraction = (new PhpProjectGraphExtractor)->extractFromSources(
            snapshot: $snapshot,
            rawFilesByRelativePath: [$relativePath => $source],
        );

        $lines = preg_split("/\r\n|\n|\r/", $source);
        self::assertIsArray($lines);

        return TrustedVerificationContext::fromGraphScope(
            graph: $extraction->graph,
            manifest: $extraction->manifest,
            coverageReport: $extraction->coverageReport,
            sourceLinesByPath: [$relativePath => $lines],
            kariCodes: [],
            markedLinesByPath: [],
        );
    }
}
