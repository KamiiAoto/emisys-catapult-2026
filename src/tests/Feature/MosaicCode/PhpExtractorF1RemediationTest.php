<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Console\Commands\MosaicGraphCommand;
use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\PathIdentityStatus;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\TargetScopeStatus;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * G1-E01-F1 regression & positive-control tests covering CE-01a, CE-01b, CE-02,
 * CE-03, CE-04, CE-04b, CE-05, CE-06, related type invalidation, and OBS-01.
 */
final class PhpExtractorF1RemediationTest extends TestCase
{
    public function test_ce01a_reassignment_to_unknown_invalidates_stale_type_while_simple_assignment_still_resolves(): void
    {
        $snap = new SnapshotId('f1', 'imp', 'run', 'rev-ce01a', '.');
        $sources = [
            'src/Reassign.php' => <<<'PHP'
<?php
class Alpha { public function run(): void {} }
class Caller {
    public function stale(mixed $unknown): void {
        $x = new Alpha();
        $x = $unknown;
        $x->run();
    }

    public function valid(): void {
        $y = new Alpha();
        $y->run();
    }
}
PHP,
        ];

        $res = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources);
        $calls = array_values(array_filter($res->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        // Only `valid()` produces a confirmed edge; `stale()` must NOT emit a false edge!
        self::assertCount(1, $calls);
        self::assertSame('method:Caller::valid', $calls[0]->source->nodeId);
        self::assertSame('method:Alpha::run', $calls[0]->target->nodeId);

        self::assertCount(1, $res->unresolvedReferences);
        self::assertSame('untyped_receiver', $res->unresolvedReferences[0]->reason);
        self::assertSame(7, $res->unresolvedReferences[0]->line);
        self::assertSame(CoverageVerdict::Partial, $res->verificationReport->coverageVerdict);
        self::assertFalse($res->verificationReport->declaredScopeCoveragePassed);
    }

    public function test_ce01b_branch_isolation_and_strict_join_prevent_leakage_while_preserving_guaranteed_same_type(): void
    {
        $snap = new SnapshotId('f1', 'imp', 'run', 'rev-ce01b-neg', '.');
        $negSources = [
            'src/BranchNeg.php' => <<<'PHP'
<?php
class Alpha { public function run(): void {} }
class Beta  { public function run(): void {} }
class Caller {
    public function leakElse(bool $cond): void {
        if ($cond) {
            $x = new Alpha();
        } else {
            $x->run();
        }
    }

    public function conflictingJoin(bool $cond): void {
        if ($cond) {
            $y = new Alpha();
        } else {
            $y = new Beta();
        }
        $y->run();
    }

    public function noElse(bool $cond): void {
        if ($cond) {
            $z = new Alpha();
        }
        $z->run();
    }
}
PHP,
        ];

        $neg = (new PhpProjectGraphExtractor)->extractFromSources($snap, $negSources);
        $negCalls = array_values(array_filter($neg->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertCount(0, $negCalls);
        self::assertCount(3, $neg->unresolvedReferences);
        foreach ($neg->unresolvedReferences as $u) {
            self::assertSame('untyped_receiver', $u->reason);
        }
        self::assertSame(CoverageVerdict::Partial, $neg->verificationReport->coverageVerdict);
        self::assertFalse($neg->verificationReport->declaredScopeCoveragePassed);

        // Positive control: identical type guaranteed across all branches survives join!
        $posSnap = new SnapshotId('f1', 'imp', 'run', 'rev-ce01b-pos', '.');
        $posSources = [
            'src/BranchPos.php' => <<<'PHP'
<?php
class Alpha { public function run(): void {} }
class Caller {
    public function guaranteedSame(bool $cond): void {
        if ($cond) {
            $y = new Alpha();
        } else {
            $y = new Alpha();
        }
        $y->run();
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

    public function test_s43_loops_unset_compound_ref_and_try_catch_conservatively_invalidate_types(): void
    {
        $snap = new SnapshotId('f1', 'imp', 'run', 'rev-s43', '.');
        $sources = [
            'src/Invalidation.php' => <<<'PHP'
<?php
class Alpha { public function run(): void {} }
class Caller {
    public function loopMut(bool $c, mixed $u): void {
        $x = new Alpha();
        while ($c) {
            $x->run();
            $x = $u;
        }
        $x->run();
    }

    public function unsetVar(): void {
        $x = new Alpha();
        unset($x);
        $x->run();
    }

    public function compoundAndRef(mixed $u): void {
        $a = new Alpha();
        $a ??= $u;
        $a->run();

        $b = new Alpha();
        $alias = &$b;
        $b->run();
    }

    public function tryMut(mixed $u): void {
        $x = new Alpha();
        try {
            $x = $u;
        } catch (\Throwable $e) {
            $x->run();
        }
    }
}
PHP,
        ];

        $res = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources);
        $calls = array_values(array_filter($res->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertCount(0, $calls);
        self::assertCount(6, $res->unresolvedReferences);
        self::assertSame(CoverageVerdict::Partial, $res->verificationReport->coverageVerdict);
        self::assertFalse($res->verificationReport->declaredScopeCoveragePassed);
    }

    public function test_ce02_closures_and_arrow_functions_do_not_leak_outer_scope_or_misattribute_calls(): void
    {
        $snap = new SnapshotId('f1', 'imp', 'run', 'rev-ce02', '.');
        $sources = [
            'src/Closure.php' => <<<'PHP'
<?php
class Alpha { public function run(): void {} }
class Beta  { public function run(): void {} }
class Host {
    public function run(): void {}

    public function shadow(Alpha $x): void {
        $fn = function (Beta $x): void {
            $x->run();
        };
        $st = static function (): void {
            $this->run();
        };
        $ar = fn (Beta $x) => $x->run();
    }
}
PHP,
        ];

        $res = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources);
        $calls = array_values(array_filter($res->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertCount(0, $calls);
        self::assertCount(3, $res->unresolvedReferences);
        $reasons = array_map(static fn ($u): string => $u->reason, $res->unresolvedReferences);
        self::assertSame([
            'unsupported_closure_scope',
            'unsupported_closure_scope',
            'unsupported_arrow_function_scope',
        ], $reasons);
        self::assertNotEmpty($res->diagnostics);
        self::assertSame(CoverageVerdict::Partial, $res->verificationReport->coverageVerdict);
        self::assertFalse($res->verificationReport->declaredScopeCoveragePassed);
    }

    public function test_ce03_duplicate_and_conditional_declarations_are_marked_ambiguous_never_last_wins(): void
    {
        $snap = new SnapshotId('f1', 'imp', 'run', 'rev-ce03', '.');
        $sources = [
            'src/A.php' => <<<'PHP'
<?php
class Dup { public static function go(): void {} }
function dupFn(): void {}
PHP,
            'src/B.php' => <<<'PHP'
<?php
class dup { public static function go(): void {} }
function DUPFN(): void {}
PHP,
            'src/Cond.php' => <<<'PHP'
<?php
if (true) {
    class CondCls { public static function run(): void {} }
    function condFn(): void {}
}
PHP,
            'src/Caller.php' => <<<'PHP'
<?php
class Caller {
    public function f(Dup $d): void {
        Dup::go();
        $d->go();
        dupFn();
        CondCls::run();
        condFn();
    }
}
PHP,
        ];

        $res = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources);
        $calls = array_values(array_filter($res->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        // Distinct declarations in A.php and B.php remain structurally visible as nodes.
        $nodeIds = array_map(static fn ($n): string => $n->reference->nodeId, $res->graph->nodes);
        self::assertContains('class:Dup', $nodeIds);
        self::assertContains('class:dup', $nodeIds);
        self::assertContains('function:dupFn', $nodeIds);
        self::assertContains('function:DUPFN', $nodeIds);

        // ZERO confirmed CALLS edges to ambiguous or conditional symbols!
        self::assertCount(0, $calls);
        $reasons = array_map(static fn ($u): string => $u->reason, $res->unresolvedReferences);
        self::assertContains('ambiguous_class_symbol', $reasons);
        self::assertContains('ambiguous_function_symbol', $reasons);
        self::assertContains('conditional_declaration_unsupported', $reasons);
        self::assertNotEmpty($res->diagnostics);
        self::assertSame(CoverageVerdict::Partial, $res->verificationReport->coverageVerdict);
        self::assertFalse($res->verificationReport->declaredScopeCoveragePassed);
    }

    public function test_ce04_trait_interface_enum_and_anonymous_class_are_never_misattributed_to_file_and_block_complete_coverage(): void
    {
        $snap = new SnapshotId('f1', 'imp', 'run', 'rev-ce04', '.');
        $sources = [
            'src/Unsupported.php' => <<<'PHP'
<?php
function helper(): void {}

interface MyIface {
    public function contract(): void;
}

trait MyTrait {
    public function fromTrait(): void {
        helper();
    }
}

enum MyEnum {
    case A;
    public function fromEnum(): void {
        helper();
    }
}

class Holder {
    use MyTrait;

    public function withAnon(): void {
        $obj = new class {
            public function insideAnon(): void {
                helper();
            }
        };
    }
}
PHP,
        ];

        $res = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources);
        $calls = array_values(array_filter($res->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertCount(0, $calls);
        $reasons = array_map(static fn ($u): string => $u->reason, $res->unresolvedReferences);
        self::assertContains('unsupported_interface_declaration', $reasons);
        self::assertContains('unsupported_trait_declaration', $reasons);
        self::assertContains('unsupported_enum_declaration', $reasons);
        self::assertContains('unsupported_trait_use', $reasons);
        self::assertContains('unsupported_anonymous_class', $reasons);
        self::assertNotEmpty($res->diagnostics);
        self::assertSame(CoverageVerdict::Partial, $res->verificationReport->coverageVerdict);
        self::assertFalse($res->verificationReport->declaredScopeCoveragePassed);
    }

    public function test_ce04b_namespaced_top_level_calls_multi_namespace_alias_fqn_and_global_fallback(): void
    {
        $snap = new SnapshotId('f1', 'imp', 'run', 'rev-ce04b', '.');
        $sources = [
            'src/Global.php' => <<<'PHP'
<?php
function globalHelper(): void {}
PHP,
            'src/Lib.php' => <<<'PHP'
<?php
namespace Lib;

function aliasedTarget(): void {}
PHP,
            'src/AppBoot.php' => <<<'PHP'
<?php
namespace App;

use function Lib\aliasedTarget as runAlias;

function boot(): void {}

boot();
runAlias();
\Lib\aliasedTarget();
globalHelper();
PHP,
        ];

        $res = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources);
        $calls = array_values(array_filter($res->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertSame([], $res->unresolvedReferences);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $res->verificationReport->coverageVerdict);
        self::assertCount(4, $calls);

        $targets = array_map(static fn ($e): string => $e->target->nodeId, $calls);
        self::assertSame([
            'function:App\\boot',
            'function:Lib\\aliasedTarget',
            'function:Lib\\aliasedTarget',
            'function:globalHelper',
        ], $targets);
        foreach ($calls as $edge) {
            self::assertSame('file:src/AppBoot.php', $edge->source->nodeId);
        }
    }

    public function test_ce05_late_static_binding_on_non_final_class_is_unresolved_while_self_explicit_and_final_resolve(): void
    {
        $snap = new SnapshotId('f1', 'imp', 'run', 'rev-ce05-neg', '.');
        $negSources = [
            'src/Lsb.php' => <<<'PHP'
<?php
class Base {
    public static function entry(): void {
        static::hook();
    }
    public static function hook(): void {}
    public function invoke(Base $b): void {
        $b->hook();
    }
}
class Child extends Base {
    public static function hook(): void {}
}
PHP,
        ];

        $neg = (new PhpProjectGraphExtractor)->extractFromSources($snap, $negSources);
        $negCalls = array_values(array_filter($neg->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertCount(0, $negCalls);
        $reasons = array_map(static fn ($u): string => $u->reason, $neg->unresolvedReferences);
        self::assertContains('late_static_binding_ambiguous', $reasons);
        self::assertContains('polymorphic_overridden_method', $reasons);
        self::assertSame(CoverageVerdict::Partial, $neg->verificationReport->coverageVerdict);
        self::assertFalse($neg->verificationReport->declaredScopeCoveragePassed);

        // Positive control: `self::`, explicit `Class::`, and `static::` inside a `final class` resolve cleanly.
        $posSnap = new SnapshotId('f1', 'imp', 'run', 'rev-ce05-pos', '.');
        $posSources = [
            'src/Sealed.php' => <<<'PHP'
<?php
final class Sealed {
    public static function entry(): void {
        self::hook();
        static::hook();
        Sealed::hook();
    }
    public static function hook(): void {}
}
PHP,
        ];

        $pos = (new PhpProjectGraphExtractor)->extractFromSources($posSnap, $posSources);
        $posCalls = array_values(array_filter($pos->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls));

        self::assertCount(3, $posCalls);
        self::assertSame([], $pos->unresolvedReferences);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $pos->verificationReport->coverageVerdict);
    }

    public function test_ce06_escaping_symlink_is_reflected_in_manifest_and_coverage_blocks_strict_cli_and_leaks_nothing(): void
    {
        $tmpRoot = sys_get_temp_dir().'/e01-f1-ce06-'.bin2hex(random_bytes(4));
        $targetDir = $tmpRoot.'/target';
        mkdir($targetDir, 0777, true);
        $secretToken = 'TOP_SECRET_EXTERNAL_PAYLOAD_DO_NOT_LEAK';
        file_put_contents($tmpRoot.'/secret.php', "<?php // {$secretToken}\nclass Secret {}\n");
        file_put_contents($targetDir.'/Good.php', "<?php\nclass Good { public function a(): void { \$this->b(); } public function b(): void {} }\n");
        file_put_contents($targetDir.'/schema.sql', "SELECT 1;\n");
        $linkCreated = @symlink($tmpRoot.'/secret.php', $targetDir.'/Escape.php');
        self::assertTrue($linkCreated, 'Test requires symlink creation inside Linux container');

        try {
            $snap = new SnapshotId('f1', 'imp', 'run', 'rev-ce06', 'target');
            $res = (new PhpProjectGraphExtractor)->extractFromDirectory($tmpRoot, 'target', $snap);

            // Escape.php MUST NOT be silently dropped; it is InScope + Indeterminate + Failed!
            $manifestByPath = [];
            foreach ($res->manifest->files as $entry) {
                $manifestByPath[$entry->logicalPath] = $entry;
            }
            self::assertArrayHasKey('Escape.php', $manifestByPath);
            self::assertSame(TargetScopeStatus::InScope, $manifestByPath['Escape.php']->scopeStatus);
            self::assertSame(PathIdentityStatus::Indeterminate, $manifestByPath['Escape.php']->pathIdentityStatus);

            // Legitimate non-PHP file remains ExcludedOutOfScope / Excluded, distinct from Escape.php!
            self::assertArrayHasKey('schema.sql', $manifestByPath);
            self::assertSame(TargetScopeStatus::ExcludedOutOfScope, $manifestByPath['schema.sql']->scopeStatus);

            $covByPath = [];
            foreach ($res->coverageReport->fileRecords as $rec) {
                $covByPath[$rec->logicalPath] = $rec;
            }
            self::assertSame(FileAnalysisStatus::Failed, $covByPath['Escape.php']->status);
            self::assertSame('symlink_escape_rejected', $covByPath['Escape.php']->diagnosticReason);
            self::assertSame(FileAnalysisStatus::Excluded, $covByPath['schema.sql']->status);
            self::assertSame(FileAnalysisStatus::Parsed, $covByPath['Good.php']->status);

            self::assertSame(CoverageVerdict::Failed, $res->verificationReport->coverageVerdict);
            self::assertFalse($res->verificationReport->declaredScopeCoveragePassed);

            // CLI with --strict-coverage MUST exit non-zero and never leak external secret or host root!
            $exitCode = Artisan::call('mosaic:graph', [
                'path' => 'target',
                '--root' => $tmpRoot,
                '--strict-coverage' => true,
            ]);
            $output = Artisan::output();
            self::assertNotSame(MosaicGraphCommand::SUCCESS, $exitCode);
            self::assertStringNotContainsString($secretToken, $output);
            self::assertStringNotContainsString($tmpRoot, $output);
        } finally {
            @unlink($targetDir.'/Escape.php');
            @unlink($targetDir.'/Good.php');
            @unlink($targetDir.'/schema.sql');
            @unlink($tmpRoot.'/secret.php');
            @rmdir($targetDir);
            @rmdir($tmpRoot);
        }
    }

    public function test_obs01_mid_file_truncation_marks_diagnostic_reason_and_exposes_partially_extracted_paths(): void
    {
        $snap = new SnapshotId('f1', 'imp', 'run', 'rev-obs01', '.');
        $sources = [
            'src/Big.php' => <<<'PHP'
<?php
class Big {
    public function m1(): void {}
    public function m2(): void {}
    public function m3(): void {}
}
PHP,
        ];

        $res = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources, new ExtractionLimits(maxNodes: 3));

        self::assertTrue($res->truncated);
        self::assertSame([], $res->verificationReport->allViolations);
        self::assertSame(CoverageVerdict::Partial, $res->verificationReport->coverageVerdict);
        self::assertFalse($res->verificationReport->declaredScopeCoveragePassed);

        self::assertCount(1, $res->coverageReport->fileRecords);
        self::assertSame(FileAnalysisStatus::Parsed, $res->coverageReport->fileRecords[0]->status);
        self::assertSame('extraction_truncated_mid_file', $res->coverageReport->fileRecords[0]->diagnosticReason);

        $arr = $res->toArray();
        self::assertSame([
            ['path' => 'src/Big.php', 'reason' => 'extraction_truncated_mid_file'],
        ], $arr['coverage']['partially_extracted_paths']);
    }
}
