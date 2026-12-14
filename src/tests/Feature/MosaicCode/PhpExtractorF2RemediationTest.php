<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Console\Commands\MosaicGraphCommand;
use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * G1-E01-F2 regression & positive-control tests covering CE-R2-01 through CE-R2-05
 * and all Section 8 control scenarios.
 */
final class PhpExtractorF2RemediationTest extends TestCase
{
    public function test_ce_r2_01_private_static_with_subclass_is_ambiguous_while_final_self_and_explicit_resolve(): void
    {
        $negSnap = new SnapshotId('f2', 'imp', 'run', 'rev-r2-01-neg', '.');
        $negSources = [
            'src/LsbPrivate.php' => <<<'PHP'
<?php
class Base {
    private static function hook(): string {
        return 'base';
    }

    public static function entry(): string {
        return static::hook();
    }
}

class Child extends Base {
    public static function hook(): string {
        return 'child';
    }
}
PHP,
        ];

        $neg = (new PhpProjectGraphExtractor)->extractFromSources($negSnap, $negSources);
        $negCalls = array_values(array_filter($neg->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertCount(0, $negCalls);
        self::assertCount(1, $neg->unresolvedReferences);
        self::assertSame('late_static_binding_ambiguous', $neg->unresolvedReferences[0]->reason);
        self::assertSame(CoverageVerdict::Partial, $neg->verificationReport->coverageVerdict);
        self::assertFalse($neg->verificationReport->declaredScopeCoveragePassed);

        // Positive controls: `final class`, non-private `final static` method, `self::`, and explicit `Class::`.
        $posSnap = new SnapshotId('f2', 'imp', 'run', 'rev-r2-01-pos', '.');
        $posSources = [
            'src/LsbSafe.php' => <<<'PHP'
<?php
class OpenWithFinalMethod {
    final public static function lockedHook(): string {
        return 'locked';
    }

    private static function priv(): string {
        return 'priv';
    }

    public static function run(): void {
        static::lockedHook();
        self::priv();
        OpenWithFinalMethod::lockedHook();
    }
}

final class SealedClass {
    private static function secret(): string {
        return 'sealed';
    }

    public static function run(): void {
        static::secret();
    }
}
PHP,
        ];

        $pos = (new PhpProjectGraphExtractor)->extractFromSources($posSnap, $posSources);
        $posCalls = array_values(array_filter($pos->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertCount(4, $posCalls);
        self::assertSame([], $pos->unresolvedReferences);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $pos->verificationReport->coverageVerdict);
    }

    public function test_ce_r2_02_by_ref_vs_by_value_for_functions_methods_constructors_named_args_unpack_and_unknowns(): void
    {
        $negSnap = new SnapshotId('f2', 'imp', 'run', 'rev-r2-02-neg', '.');
        $negSources = [
            'src/ByRefAll.php' => <<<'PHP'
<?php
class Alpha { public function run(): void {} }

function mutateFn(int $keep, mixed &$target): void {
    $target = null;
}

class Mutator {
    public function __construct(mixed &$target) {
        $target = null;
    }

    public function mutateMethod(mixed &$target): void {
        $target = null;
    }

    public static function mutateStatic(mixed &$target): void {
        $target = null;
    }
}

class Caller {
    public function testAll(array $pack): void {
        $a = new Alpha();
        mutateFn(1, $a);
        $a->run();

        $b = new Alpha();
        mutateFn(target: $b, keep: 1);
        $b->run();

        $c = new Alpha();
        mutateFn(...$pack, ...[$c]);
        $c->run();

        $d = new Alpha();
        $m = new Mutator($d);
        $d->run();

        $e = new Alpha();
        $m->mutateMethod($e);
        $e->run();

        $f = new Alpha();
        Mutator::mutateStatic($f);
        $f->run();

        $g = new Alpha();
        unknownExternalFn($g);
        $g->run();
    }
}
PHP,
        ];

        $neg = (new PhpProjectGraphExtractor)->extractFromSources($negSnap, $negSources);
        $negCalls = array_values(array_filter($neg->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));
        $targets = array_map(static fn ($e): string => $e->target->nodeId, $negCalls);

        // ZERO false edges to Alpha::run across all 7 by-ref / unpack / named-arg / unknown cases!
        self::assertNotContains('method:Alpha::run', $targets);
        // Legitimate calls to mutateFn / mutateMethod / mutateStatic are still recorded!
        self::assertContains('function:mutateFn', $targets);
        self::assertContains('method:Mutator::mutateMethod', $targets);
        self::assertContains('method:Mutator::mutateStatic', $targets);

        $untypedLines = array_values(array_map(
            static fn ($u): int => $u->line,
            array_filter($neg->unresolvedReferences, static fn ($u): bool => $u->reason === 'untyped_receiver'),
        ));
        self::assertCount(7, $untypedLines);
        self::assertSame(CoverageVerdict::Partial, $neg->verificationReport->coverageVerdict);

        // Positive controls: purely by-value function, method, static method, and constructor preserve `$x`!
        $posSnap = new SnapshotId('f2', 'imp', 'run', 'rev-r2-02-pos', '.');
        $posSources = [
            'src/ByValSafe.php' => <<<'PHP'
<?php
class Alpha { public function run(): void {} }

function readOnlyFn(Alpha $a): void {}

class SafeHelper {
    public function __construct(Alpha $a) {}
    public function readOnlyMethod(Alpha $a): void {}
    public static function readOnlyStatic(Alpha $a): void {}
}

class Caller {
    public function safeAll(): void {
        $x = new Alpha();
        readOnlyFn($x);
        $h = new SafeHelper($x);
        $h->readOnlyMethod($x);
        SafeHelper::readOnlyStatic($x);
        $x->run();
    }
}
PHP,
        ];

        $pos = (new PhpProjectGraphExtractor)->extractFromSources($posSnap, $posSources);
        $posCalls = array_values(array_filter($pos->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));
        $posTargets = array_map(static fn ($e): string => $e->target->nodeId, $posCalls);

        self::assertContains('method:Alpha::run', $posTargets);
        self::assertSame([], $pos->unresolvedReferences);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $pos->verificationReport->coverageVerdict);
    }

    public function test_ce_r2_03_by_ref_capture_stays_tainted_after_reassignment_while_by_value_capture_preserves_outer_var(): void
    {
        $snap = new SnapshotId('f2', 'imp', 'run', 'rev-r2-03', '.');
        $sources = [
            'src/ClosureRef.php' => <<<'PHP'
<?php
class Alpha { public function run(): void {} }
class Caller {
    public function refAndReassign(): void {
        $x = new Alpha();
        $mut = function () use (&$x): void {
            $x = null;
        };
        $x = new Alpha();
        $mut();
        $x->run();
    }

    public function byValueCapture(): void {
        $y = new Alpha();
        $reader = function () use ($y): void {};
        $y->run();
    }
}
PHP,
        ];

        $res = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources);
        $calls = array_values(array_filter($res->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        // Only `byValueCapture()` produces a confirmed edge to Alpha::run;
        // `refAndReassign()` MUST NOT restore `$x` after `use (&$x)` even after `$x = new Alpha()`!
        self::assertCount(1, $calls);
        self::assertSame('method:Caller::byValueCapture', $calls[0]->source->nodeId);
        self::assertSame('method:Alpha::run', $calls[0]->target->nodeId);

        $reasons = array_map(static fn ($u): string => $u->reason, $res->unresolvedReferences);
        self::assertContains('untyped_receiver', $reasons);
        self::assertContains('unsupported_closure_scope', $reasons);
        self::assertSame(CoverageVerdict::Partial, $res->verificationReport->coverageVerdict);
    }

    public function test_ce_r2_04_switch_case_cond_side_effects_and_fallthrough_vs_clean_switch(): void
    {
        $negSnap = new SnapshotId('f2', 'imp', 'run', 'rev-r2-04-neg', '.');
        $negSources = [
            'src/SwitchNeg.php' => <<<'PHP'
<?php
class Alpha { public function run(): void {} }
class Caller {
    public function condSideEffect(mixed $unknown): void {
        $x = new Alpha();
        switch (1) {
            case ($x = $unknown):
                break;
            case 1:
                $x->run();
                break;
        }
    }

    public function fallthrough(int $n): void {
        switch ($n) {
            case 1:
                $y = new Alpha();
            case 2:
                $y->run();
                break;
        }
    }
}
PHP,
        ];

        $neg = (new PhpProjectGraphExtractor)->extractFromSources($negSnap, $negSources);
        $negCalls = array_values(array_filter($neg->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertCount(0, $negCalls);
        self::assertCount(2, $neg->unresolvedReferences);
        self::assertSame(CoverageVerdict::Partial, $neg->verificationReport->coverageVerdict);

        // Positive control: side-effect-free switch preserving identical type across all cases + default.
        $posSnap = new SnapshotId('f2', 'imp', 'run', 'rev-r2-04-pos', '.');
        $posSources = [
            'src/SwitchPos.php' => <<<'PHP'
<?php
class Alpha { public function run(): void {} }
class Caller {
    public function cleanSwitch(int $code): void {
        switch ($code) {
            case 1:
                $x = new Alpha();
                break;
            default:
                $x = new Alpha();
                break;
        }
        $x->run();
    }
}
PHP,
        ];

        $pos = (new PhpProjectGraphExtractor)->extractFromSources($posSnap, $posSources);
        $posCalls = array_values(array_filter($pos->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertCount(1, $posCalls);
        self::assertSame('method:Alpha::run', $posCalls[0]->target->nodeId);
        self::assertSame([], $pos->unresolvedReferences);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $pos->verificationReport->coverageVerdict);
    }

    public function test_ce_r2_05_enumeration_failure_sets_truncated_consistently_and_clean_dir_succeeds(): void
    {
        $snap = new SnapshotId('f2', 'imp', 'run', 'rev-r2-05', '.');
        $res = (new PhpProjectGraphExtractor)->extractFromSources(
            snapshot: $snap,
            rawFilesByRelativePath: ['Good.php' => "<?php\nclass Good { public function f(): void {} }\n"],
            initialDiagnostics: ['Failed to enumerate directory: locked'],
            enumerationFailed: true,
        );

        self::assertTrue($res->enumerationFailed);
        self::assertTrue($res->truncated);
        self::assertTrue($res->coverageReport->truncated);
        self::assertTrue($res->toArray()['coverage']['truncated']);
        self::assertSame(CoverageVerdict::Partial, $res->verificationReport->coverageVerdict);
        self::assertFalse($res->verificationReport->declaredScopeCoveragePassed);

        // Readable clean directory positive control passes normal and --strict-coverage CLI.
        $tmpRoot = sys_get_temp_dir().'/e01-f2-clean-'.bin2hex(random_bytes(4));
        mkdir($tmpRoot.'/clean', 0777, true);
        file_put_contents($tmpRoot.'/clean/Ok.php', "<?php\nclass Ok { public function a(): void { \$this->b(); } public function b(): void {} }\n");
        try {
            $exit = Artisan::call('mosaic:graph', [
                'path' => 'clean',
                '--root' => $tmpRoot,
                '--strict-coverage' => true,
            ]);
            self::assertSame(MosaicGraphCommand::SUCCESS, $exit);
        } finally {
            @unlink($tmpRoot.'/clean/Ok.php');
            @rmdir($tmpRoot.'/clean');
            @rmdir($tmpRoot);
        }
    }
}
