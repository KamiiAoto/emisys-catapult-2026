<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Candidate\ComparisonCandidate;
use App\MosaicCode\Candidate\ConfigValueCatalog;
use App\MosaicCode\Candidate\UnifiedCandidateG7Adapter;
use App\MosaicCode\Candidate\UnifiedComparisonExtractor;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Verification\CandidateVerificationOutcome;
use App\MosaicCode\Verification\TrustedVerificationContext;
use PHPUnit\Framework\TestCase;

final class UnifiedComparisonExtractorTest extends TestCase
{
    public function test_class_const_expression_fingerprint_preserves_numeric_v1_and_fingerprints_other_ast_without_evaluation(): void
    {
        $makeSource = static fn (string $expression, string $comment = ''): string => <<<PHP
<?php
final class SizePolicy
{
    public const MAX_BYTES = {$expression};

    public function accepts(int \$size): bool
    {
        // {$comment}
        return \$size > self::MAX_BYTES;
    }
}
PHP;
        $extractor = new UnifiedComparisonExtractor;
        $candidate = $extractor->extractFromSource('app/SizePolicy.php', $makeSource('100 * 1024 * 1024'))[0];
        $sameExpression = $extractor->extractFromSource('app/SizePolicy.php', $makeSource('100*1024*1024', 'unrelated edit'))[0];
        $changedExpression = $extractor->extractFromSource('app/SizePolicy.php', $makeSource('200 * 1024 * 1024'))[0];
        $simpleNumber = $extractor->extractFromSource('app/SizePolicy.php', $makeSource('42'))[0];
        $unresolvedExpression = $extractor->extractFromSource('app/SizePolicy.php', $makeSource('10 + 20'))[0];

        self::assertMatchesRegularExpression('/^origin_expression_v1:[a-f0-9]{64}$/D', (string) $candidate->originExpressionFingerprint);
        self::assertSame($candidate->originExpressionFingerprint, $sameExpression->originExpressionFingerprint);
        self::assertNotSame($candidate->originExpressionFingerprint, $changedExpression->originExpressionFingerprint);
        self::assertMatchesRegularExpression('/^origin_expression_v1:[a-f0-9]{64}$/D', (string) $simpleNumber->originExpressionFingerprint);
        self::assertMatchesRegularExpression('/^origin_expression_v2:[a-f0-9]{64}$/D', (string) $unresolvedExpression->originExpressionFingerprint);
        self::assertNull($unresolvedExpression->originValue);
        self::assertNull($candidate->originValue);
        self::assertArrayNotHasKey('origin_expression_fingerprint', $candidate->toArray());

        $fingerprintsByLocation = ComparisonCandidate::classConstantExpressionFingerprintsByLocation(
            $makeSource('100 * 1024 * 1024'),
        );
        self::assertNotNull($candidate->originLocation);
        $originLocationKey = $candidate->originLocation['start_offset'].':'.$candidate->originLocation['end_offset'];
        self::assertSame($candidate->originExpressionFingerprint, $fingerprintsByLocation[$originLocationKey]);
    }

    public function test_class_constant_fingerprints_cover_unresolved_scalar_expressions_without_evaluation(): void
    {
        $source = <<<'PHP'
<?php
final class SchedulePolicy
{
    public const OPEN_TIME = '18:00';
    public const SUM_LIMIT = 60 + 30;
    public const POWER_LIMIT = 2 ** 10;
    public const SHIFT_LIMIT = 10 << 20;
    public const MAX_LIMIT = PHP_INT_MAX;

    public function acceptsTime(string $value): bool { return $value === self::OPEN_TIME; }
    public function acceptsSum(int $value): bool { return $value <= self::SUM_LIMIT; }
    public function acceptsPower(int $value): bool { return $value <= self::POWER_LIMIT; }
    public function acceptsShift(int $value): bool { return $value <= self::SHIFT_LIMIT; }
    public function acceptsMax(int $value): bool { return $value <= self::MAX_LIMIT; }
}
PHP;
        $extractor = new UnifiedComparisonExtractor;
        $candidates = $extractor->extractFromSource('app/SchedulePolicy.php', $source);
        $byConstant = [];
        foreach ($candidates as $candidate) {
            if ($candidate->originKind === 'class_const' && $candidate->constantName !== null) {
                $byConstant[$candidate->constantName] = $candidate;
            }
        }

        self::assertSame(['OPEN_TIME', 'SUM_LIMIT', 'POWER_LIMIT', 'SHIFT_LIMIT', 'MAX_LIMIT'], array_keys($byConstant));
        self::assertSame('18:00', $byConstant['OPEN_TIME']->originValue);
        self::assertNotNull($byConstant['OPEN_TIME']->originLocation);
        foreach (['OPEN_TIME', 'SUM_LIMIT', 'POWER_LIMIT', 'SHIFT_LIMIT', 'MAX_LIMIT'] as $constantName) {
            self::assertMatchesRegularExpression(
                '/^origin_expression_v2:[a-f0-9]{64}$/D',
                (string) $byConstant[$constantName]->originExpressionFingerprint,
            );
        }
        foreach (['SUM_LIMIT', 'POWER_LIMIT', 'SHIFT_LIMIT', 'MAX_LIMIT'] as $constantName) {
            self::assertNull($byConstant[$constantName]->originValue);
        }

        $sameAst = $extractor->extractFromSource(
            'app/SchedulePolicy.php',
            str_replace(['60 + 30', '2 ** 10', '10 << 20'], ['60+30', '2**10', '10<<20'], $source),
        );
        $changedAst = $extractor->extractFromSource('app/SchedulePolicy.php', str_replace('60 + 30', '60 + 31', $source));
        $sumFingerprint = static fn (array $items): ?string => array_values(array_filter(
            $items,
            static fn (ComparisonCandidate $candidate): bool => $candidate->constantName === 'SUM_LIMIT',
        ))[0]->originExpressionFingerprint ?? null;
        self::assertSame($sumFingerprint($candidates), $sumFingerprint($sameAst));
        self::assertNotSame($sumFingerprint($candidates), $sumFingerprint($changedAst));

        $binarySource = <<<'PHP'
<?php
final class BinaryPolicy
{
    public const RAW = "\xFF";
    public function accepts(string $value): bool { return $value === self::RAW; }
    public function isBlocked(int $days): bool { if ($days > 14) { return false; } return true; }
}
PHP;
        $binaryCandidates = $extractor->extractFromSource('app/BinaryPolicy.php', $binarySource);
        $binaryConstant = array_values(array_filter(
            $binaryCandidates,
            static fn (ComparisonCandidate $candidate): bool => $candidate->originKind === 'class_const'
                && $candidate->constantName === 'RAW',
        ))[0] ?? null;
        self::assertInstanceOf(ComparisonCandidate::class, $binaryConstant);
        self::assertMatchesRegularExpression('/^origin_expression_v2:[a-f0-9]{64}$/D', (string) $binaryConstant->originExpressionFingerprint);
        $literalIndex = null;
        foreach ($binaryCandidates as $index => $candidate) {
            if ($candidate->matchKind === 'literal_direct' && $candidate->originValue === '14') {
                $literalIndex = $index;
                break;
            }
        }
        self::assertIsInt($literalIndex);
        $literalFingerprints = ComparisonCandidate::literalControlFlowFingerprints($binarySource, $binaryCandidates);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', (string) ($literalFingerprints[$literalIndex] ?? null));
    }

    public function test_literal_control_flow_fingerprint_keeps_outer_branch_and_ignores_only_exception_message(): void
    {
        $fingerprintFor = static function (string $source): ?string {
            $candidates = (new UnifiedComparisonExtractor)->extractFromSource('app/ThresholdPolicy.php', $source);
            $target = array_values(array_filter(
                $candidates,
                static fn (ComparisonCandidate $candidate): bool => $candidate->matchKind === 'literal_direct'
                    && in_array($candidate->originValue, ['14', '30'], true),
            ))[0] ?? null;
            if (! $target instanceof ComparisonCandidate) {
                return null;
            }

            return ComparisonCandidate::literalControlFlowFingerprints($source, [$target])[0] ?? null;
        };

        $outerIfBefore = <<<'PHP'
<?php
function archive_allowed(string $kind, int $days): bool
{
    if ($kind === 'a') {
        if ($days > 14) { return false; }
    }
    return true;
}
PHP;
        $outerIfAfter = str_replace(['$kind === \'a\'', '$days > 14'], ['$kind === \'b\'', '$days > 30'], $outerIfBefore);
        self::assertNotSame($fingerprintFor($outerIfBefore), $fingerprintFor($outerIfAfter));

        $switchBefore = <<<'PHP'
<?php
function archive_allowed(string $kind, int $days): bool
{
    switch ($kind) {
        case 'a':
            if ($days > 14) { return false; }
            break;
        default:
            return true;
    }
    return true;
}
PHP;
        $switchAfter = <<<'PHP'
<?php
function archive_allowed(string $kind, int $days): bool
{
    switch ($kind) {
        case 'a':
            break;
        case 'b':
            if ($days > 30) { return false; }
            break;
        default:
            return true;
    }
    return true;
}
PHP;
        self::assertNotSame($fingerprintFor($switchBefore), $fingerprintFor($switchAfter));

        $elseifBefore = <<<'PHP'
<?php
function archive_allowed(string $kind, int $days): bool
{
    if ($kind === 'a') { return true; }
    elseif ($kind === 'b' && $days > 14) { return false; }
    return true;
}
PHP;
        $elseifAfter = str_replace(['$days > 14', "'a'", "'b'"], ['$days > 30', "'b'", "'c'"], $elseifBefore);
        self::assertNotSame($fingerprintFor($elseifBefore), $fingerprintFor($elseifAfter));

        $unrelatedFunctionBefore = $outerIfBefore."\nfunction unrelated(int \$days): bool { return \$days > 14; }\n";
        $unrelatedFunctionAfter = str_replace(
            'function unrelated(int $days): bool { return $days > 14; }',
            'function unrelated(int $days): bool { return $days > 30; }',
            $unrelatedFunctionBefore,
        );
        self::assertSame($fingerprintFor($unrelatedFunctionBefore), $fingerprintFor($unrelatedFunctionAfter));

        $elseBefore = <<<'PHP'
<?php
function archive_allowed(string $kind, int $days): bool
{
    if ($kind === 'a') {
        if ($days > 14) { return false; }
    } else {
        return true;
    }
    return true;
}
PHP;
        $elseAfter = str_replace(['$kind === \'a\'', '$days > 14'], ['$kind === \'b\'', '$days > 30'], $elseBefore);
        self::assertNotSame($fingerprintFor($elseBefore), $fingerprintFor($elseAfter));

        $exceptionBefore = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) { throw new \RuntimeException('blocked'); }
    return true;
}
PHP;
        $exceptionMessageEdit = str_replace('blocked', 'closed', $exceptionBefore);
        self::assertSame($fingerprintFor($exceptionBefore), $fingerprintFor($exceptionMessageEdit));
        $exceptionClassEdit = str_replace('RuntimeException', 'LogicException', $exceptionBefore);
        self::assertNotSame($fingerprintFor($exceptionBefore), $fingerprintFor($exceptionClassEdit));

        $returnBefore = str_replace("throw new \\RuntimeException('blocked');", 'return false;', $exceptionBefore);
        $returnValueEdit = str_replace('return false', 'return true', $returnBefore);
        self::assertNotSame($fingerprintFor($returnBefore), $fingerprintFor($returnValueEdit));
    }

    public function test_literal_control_flow_fingerprint_ignores_unrelated_sibling_statements_only(): void
    {
        $fingerprintFor = static function (string $source): ?string {
            $candidates = (new UnifiedComparisonExtractor)->extractFromSource('app/ThresholdPolicy.php', $source);
            $target = array_values(array_filter(
                $candidates,
                static fn (ComparisonCandidate $candidate): bool => $candidate->matchKind === 'literal_direct'
                    && $candidate->originValue === '14'
                    && $candidate->comparisonExpression === '$days > 14',
            ))[0] ?? null;
            if (! $target instanceof ComparisonCandidate) {
                return null;
            }

            return ComparisonCandidate::literalControlFlowFingerprints($source, [$target])[0] ?? null;
        };
        $base = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) {
        return false;
    }

    return true;
}
PHP;
        $withPrecedingStatement = str_replace(
            '    if ($days > 14)',
            implode("\n", ['    $z = 1;', '    if ($days > 14)']),
            $base,
        );
        $withUnrelatedCalculation = <<<'PHP'
<?php
function archive_allowed(int $days, int $x): bool
{
    $seconds = $x / 86400;
    if ($days > 14) {
        return false;
    }

    return true;
}
PHP;
        $withChangedSiblingIf = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) {
        return false;
    }
    if ($days > 7) {
        return false;
    }

    return true;
}
PHP;
        $baseFingerprint = $fingerprintFor($base);
        self::assertNotNull($baseFingerprint);
        self::assertSame($baseFingerprint, $fingerprintFor($withPrecedingStatement));
        self::assertSame($fingerprintFor($withUnrelatedCalculation), $fingerprintFor(
            str_replace('/ 86400', '/ 3600', $withUnrelatedCalculation),
        ));
        self::assertSame($fingerprintFor($withChangedSiblingIf), $fingerprintFor(
            str_replace('$days > 7', '$days > 9', $withChangedSiblingIf),
        ));
        self::assertNotSame($baseFingerprint, $fingerprintFor(str_replace('return false', 'return true', $base)));
    }

    public function test_direct_literal_shape_preserves_operand_structure_and_literal_type(): void
    {
        $before = ComparisonCandidate::storedLiteralComparisonShape('$days > 14', 'numeric_literal', '14', '>', 'right');
        $changed = ComparisonCandidate::storedLiteralComparisonShape('$days > 30', 'numeric_literal', '30', '>', 'right');
        $otherVariable = ComparisonCandidate::storedLiteralComparisonShape('$quota > 30', 'numeric_literal', '30', '>', 'right');
        $otherOperator = ComparisonCandidate::storedLiteralComparisonShape('$days < 30', 'numeric_literal', '30', '<', 'right');
        $oppositeSide = ComparisonCandidate::storedLiteralComparisonShape('30 < $days', 'numeric_literal', '30', '<', 'left');
        $wrongStoredValue = ComparisonCandidate::storedLiteralComparisonShape('$days > 30', 'numeric_literal', '14', '>', 'right');

        self::assertNotNull($before);
        self::assertSame($before, $changed);
        self::assertNotSame($changed, $otherVariable);
        self::assertNotSame($changed, $otherOperator);
        self::assertNotSame($changed, $oppositeSide);
        self::assertNull($wrongStoredValue);
    }

    public function test_extracts_all_four_structures_and_passes_unchanged_g7(): void
    {
        $sources = [
            'app/RuleSample.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo\Generic;

use Illuminate\Support\Facades\Config;

final class RuleSample
{
    public const DIRECT_CAP = 12;

    public const HOP_CAP = 20;

    /**
     * @param  array<string, int>  $cfg
     */
    public function __construct(
        private readonly array $cfg,
    ) {}

    public function directCheck(int $n): bool
    {
        return $n >= self::DIRECT_CAP;
    }

    public function varHopReturn(int $n): bool
    {
        $cap = self::HOP_CAP;

        return $n > $cap;
    }

    public function varHopIf(int $n): bool
    {
        $cap = self::HOP_CAP;
        if ($n >= $cap) {
            return true;
        }

        return false;
    }

    public function configArrayHop(int $n): bool
    {
        $limit = $this->cfg['max_units'];

        return $n > $limit;
    }

    public function configHelperCall(int $n): bool
    {
        return $n >= Config::get('generic.nested.window_sec');
    }

    public function literalCheck(int $sec, string $clock, string $date, int $errors): bool
    {
        return $errors === 0 && $sec >= 15 && $clock < '21:15' && $date >= '2027-01-01';
    }
}
PHP,
        ];

        $configSources = [
            'config/generic.php' => <<<'PHP'
<?php

return [
    'max_units' => 9,
    'nested' => [
        'window_sec' => 180,
    ],
];
PHP,
        ];

        $snapshot = new SnapshotId('proj-u', 'imp-1', 'run-1', 'rev-a', '.');
        $catalog = ConfigValueCatalog::fromSources($configSources);
        $extractor = new UnifiedComparisonExtractor;
        $cands = $extractor->extractFromSource('app/RuleSample.php', $sources['app/RuleSample.php'], $snapshot, catalog: $catalog);

        $byKind = [];
        foreach ($cands as $c) {
            $byKind[$c->matchKind][] = $c;
            self::assertTrue($c->isCandidateOnly);
            self::assertFalse($c->confirmedKari);
            self::assertSame('insufficient', $c->evidenceStatus);
        }

        self::assertCount(1, $byKind['direct'] ?? []);
        self::assertCount(2, $byKind['local_var_hop'] ?? []);
        self::assertCount(2, $byKind['config_hop'] ?? []);
        self::assertCount(3, $byKind['literal_direct'] ?? []); // 15, '21:15', '2027-01-01' (=== 0 skipped)

        // Verify resolved config origins
        $cfgBySymbol = [];
        foreach ($byKind['config_hop'] as $cc) {
            $cfgBySymbol[$cc->originSymbol] = $cc;
        }
        self::assertArrayHasKey('generic.max_units', $cfgBySymbol);
        self::assertSame('9', $cfgBySymbol['generic.max_units']->originValue);
        self::assertSame('resolved_in_config', $cfgBySymbol['generic.max_units']->originStatus);
        self::assertSame('$limit', $cfgBySymbol['generic.max_units']->viaVariable);
        self::assertSame('config/generic.php', $cfgBySymbol['generic.max_units']->originLocation['file'] ?? null);

        self::assertArrayHasKey('generic.nested.window_sec', $cfgBySymbol);
        self::assertSame('180', $cfgBySymbol['generic.nested.window_sec']->originValue);
        self::assertSame('resolved_in_config', $cfgBySymbol['generic.nested.window_sec']->originStatus);

        // Pass ALL extracted candidates through unchanged G7 validator
        $graphExtraction = (new PhpProjectGraphExtractor)->extractFromSources(
            snapshot: $snapshot,
            rawFilesByRelativePath: $sources,
        );
        $lines = preg_split("/\r\n|\n|\r/", $sources['app/RuleSample.php']);
        self::assertIsArray($lines);
        $context = TrustedVerificationContext::fromGraphScope(
            graph: $graphExtraction->graph,
            manifest: $graphExtraction->manifest,
            coverageReport: $graphExtraction->coverageReport,
            sourceLinesByPath: ['app/RuleSample.php' => $lines],
            kariCodes: [],
            markedLinesByPath: [],
        );

        $verified = (new UnifiedCandidateG7Adapter)->verify($cands, $sources, $context);
        self::assertSame(CandidateVerificationOutcome::Candidate, $verified['result']->outcome);
        self::assertTrue($verified['result']->passed());
        self::assertCount(count($cands), $verified['result']->candidates);
        self::assertTrue($verified['result']->isCandidateOnly);
        self::assertFalse($verified['result']->semanticValidityProven);
    }

    public function test_ambiguous_or_missing_config_key_stays_unresolved_candidate(): void
    {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo\Config;

final class AmbiguousReader
{
    /** @param array<string, int> $settings */
    public function __construct(private readonly array $settings) {}

    public function checkShared(int $n): bool
    {
        $lim = $this->settings['shared_limit'];

        return $n >= $lim;
    }

    public function checkMissing(int $n): bool
    {
        return $n > $this->settings['unknown_limit'];
    }
}
PHP;
        $configSources = [
            'config/alpha.php' => "<?php\nreturn ['shared_limit' => 5];\n",
            'config/beta.php' => "<?php\nreturn ['shared_limit' => 10];\n",
        ];

        $cands = (new UnifiedComparisonExtractor)->extractFromSource(
            'app/AmbiguousReader.php',
            $source,
            new SnapshotId('p', 'i', 'r', 'v1', '.'),
            configSourcesByPath: $configSources,
        );

        self::assertCount(2, $cands);
        $byReason = [];
        foreach ($cands as $c) {
            self::assertSame('unresolved', $c->originStatus);
            self::assertNull($c->originValue);
            self::assertSame('insufficient', $c->evidenceStatus);
            $byReason[$c->uncertaintyReason] = $c;
        }
        self::assertArrayHasKey('ambiguous_config_key', $byReason);
        self::assertArrayHasKey('config_origin_not_found', $byReason);
    }

    public function test_identical_structure_formal_and_tentative_both_remain_insufficient_candidates(): void
    {
        $makeSource = static fn (string $cls, string $const, int $val): string => <<<PHP
<?php
declare(strict_types=1);
namespace Demo\\Control;
final class {$cls}
{
    public const {$const} = {$val};
    public function check(int \$x): bool
    {
        return \$x > self::{$const};
    }
}
PHP;
        $extractor = new UnifiedComparisonExtractor;
        $formal = $extractor->extractFromSource('app/Formal.php', $makeSource('Formal', 'LIMIT_A', 100));
        $tentative = $extractor->extractFromSource('app/Tentative.php', $makeSource('Tentative', 'LIMIT_B', 100));

        self::assertCount(1, $formal);
        self::assertCount(1, $tentative);
        self::assertSame($formal[0]->matchKind, $tentative[0]->matchKind);
        self::assertSame($formal[0]->evidenceStatus, $tentative[0]->evidenceStatus);
        self::assertSame('insufficient', $formal[0]->evidenceStatus);
        self::assertFalse($formal[0]->confirmedKari);
        self::assertFalse($tentative[0]->confirmedKari);
        self::assertInstanceOf(ComparisonCandidate::class, $formal[0]);
    }
}
