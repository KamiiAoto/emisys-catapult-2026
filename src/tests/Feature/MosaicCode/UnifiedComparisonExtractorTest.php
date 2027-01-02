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
    public function test_class_const_expression_fingerprint_is_ast_normalized_and_restricted_to_numeric_forms(): void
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
        $unsupported = $extractor->extractFromSource('app/SizePolicy.php', $makeSource('10 + 20'))[0];

        self::assertMatchesRegularExpression('/^origin_expression_v1:[a-f0-9]{64}$/D', (string) $candidate->originExpressionFingerprint);
        self::assertSame($candidate->originExpressionFingerprint, $sameExpression->originExpressionFingerprint);
        self::assertNotSame($candidate->originExpressionFingerprint, $changedExpression->originExpressionFingerprint);
        self::assertMatchesRegularExpression('/^origin_expression_v1:[a-f0-9]{64}$/D', (string) $simpleNumber->originExpressionFingerprint);
        self::assertNull($unsupported->originExpressionFingerprint);
        self::assertNull($candidate->originValue);
        self::assertArrayNotHasKey('origin_expression_fingerprint', $candidate->toArray());

        $fingerprintsByLocation = ComparisonCandidate::classConstantExpressionFingerprintsByLocation(
            $makeSource('100 * 1024 * 1024'),
        );
        self::assertNotNull($candidate->originLocation);
        $originLocationKey = $candidate->originLocation['start_offset'].':'.$candidate->originLocation['end_offset'];
        self::assertSame($candidate->originExpressionFingerprint, $fingerprintsByLocation[$originLocationKey]);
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
