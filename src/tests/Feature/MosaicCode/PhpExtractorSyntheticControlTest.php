<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\ExpectedGraphFixture;
use App\MosaicCode\Graph\ExpectedRelation;
use App\MosaicCode\Graph\ExpectedStructure;
use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\FixtureMatchMode;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureType;
use PHPUnit\Framework\TestCase;

final class PhpExtractorSyntheticControlTest extends TestCase
{
    public function test_namespaces_static_calls_same_method_names_recursion_cycles_parallel_calls_and_standalone_functions(): void
    {
        $snap = new SnapshotId('synth', 'imp-1', 'run-1', 'rev-synth-1', '.');

        $sources = [
            'src/Functions.php' => <<<'PHP'
<?php
namespace App\Util;

function helper(): int {
    return helper();
}

function entry(): int {
    return helper() + helper();
}
PHP,
            'src/Alpha.php' => <<<'PHP'
<?php
namespace App\One;

use App\Two\Worker as TwoWorker;
use function App\Util\entry;

class Worker {
    public static function boot(): void {
        self::run(new TwoWorker());
    }

    public static function run(TwoWorker $other): void {
        $other->run(new self());
        entry();
    }
}
PHP,
            'src/Beta.php' => <<<'PHP'
<?php
namespace App\Two;

use App\One\Worker as OneWorker;

class Worker {
    public function run(OneWorker $one): void {
        OneWorker::run($this);
    }
}
PHP,
        ];

        $extractor = new PhpProjectGraphExtractor;
        $result = $extractor->extractFromSources($snap, $sources);

        // Zero unresolved calls -> DeclaredScopeCovered + Full fixture match, yet Level C stays false!
        self::assertTrue($result->verificationReport->referenceIntegrityPassed);
        self::assertTrue($result->verificationReport->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $result->verificationReport->coverageVerdict);
        self::assertFalse($result->verificationReport->realCodeExtractionCompletenessProven);
        self::assertSame([], $result->unresolvedReferences);

        // Independent Full ExpectedGraphFixture verifies exact nodes, CONTAINS, recursion, cycle, and parallel edges.
        $fixture = new ExpectedGraphFixture(
            $snap,
            [
                new ExpectedStructure('file:src/Alpha.php', StructureType::File, 'src/Alpha.php', 1, 16),
                new ExpectedStructure('class:App\\One\\Worker', StructureType::ClassDefinition, 'src/Alpha.php', 7, 16),
                new ExpectedStructure('method:App\\One\\Worker::boot', StructureType::Method, 'src/Alpha.php', 8, 10),
                new ExpectedStructure('method:App\\One\\Worker::run', StructureType::Method, 'src/Alpha.php', 12, 15),
                new ExpectedStructure('file:src/Beta.php', StructureType::File, 'src/Beta.php', 1, 10),
                new ExpectedStructure('class:App\\Two\\Worker', StructureType::ClassDefinition, 'src/Beta.php', 6, 10),
                new ExpectedStructure('method:App\\Two\\Worker::run', StructureType::Method, 'src/Beta.php', 7, 9),
                new ExpectedStructure('file:src/Functions.php', StructureType::File, 'src/Functions.php', 1, 10),
                new ExpectedStructure('function:App\\Util\\helper', StructureType::FunctionDefinition, 'src/Functions.php', 4, 6),
                new ExpectedStructure('function:App\\Util\\entry', StructureType::FunctionDefinition, 'src/Functions.php', 8, 10),
            ],
            [
                // CONTAINS
                new ExpectedRelation('file:src/Alpha.php', 'class:App\\One\\Worker', RelationType::Contains),
                new ExpectedRelation('class:App\\One\\Worker', 'method:App\\One\\Worker::boot', RelationType::Contains),
                new ExpectedRelation('class:App\\One\\Worker', 'method:App\\One\\Worker::run', RelationType::Contains),
                new ExpectedRelation('file:src/Beta.php', 'class:App\\Two\\Worker', RelationType::Contains),
                new ExpectedRelation('class:App\\Two\\Worker', 'method:App\\Two\\Worker::run', RelationType::Contains),
                new ExpectedRelation('file:src/Functions.php', 'function:App\\Util\\helper', RelationType::Contains),
                new ExpectedRelation('file:src/Functions.php', 'function:App\\Util\\entry', RelationType::Contains),
                // CALLS: static self::, mutual cycle across same-named methods in distinct namespaces, standalone fn, recursion, parallel calls!
                new ExpectedRelation('method:App\\One\\Worker::boot', 'method:App\\One\\Worker::run', RelationType::Calls, 'src/Alpha.php', 9, 9),
                new ExpectedRelation('method:App\\One\\Worker::run', 'method:App\\Two\\Worker::run', RelationType::Calls, 'src/Alpha.php', 13, 13),
                new ExpectedRelation('method:App\\One\\Worker::run', 'function:App\\Util\\entry', RelationType::Calls, 'src/Alpha.php', 14, 14),
                new ExpectedRelation('method:App\\Two\\Worker::run', 'method:App\\One\\Worker::run', RelationType::Calls, 'src/Beta.php', 8, 8),
                new ExpectedRelation('function:App\\Util\\helper', 'function:App\\Util\\helper', RelationType::Calls, 'src/Functions.php', 5, 5),
                new ExpectedRelation('function:App\\Util\\entry', 'function:App\\Util\\helper', RelationType::Calls, 'src/Functions.php', 9, 9),
                new ExpectedRelation('function:App\\Util\\entry', 'function:App\\Util\\helper', RelationType::Calls, 'src/Functions.php', 9, 9),
            ],
            ['src/Alpha.php', 'src/Beta.php', 'src/Functions.php'],
            FixtureMatchMode::Full,
        );

        $report = (new GraphScopeValidator)->validate($result->graph, $result->manifest, $result->coverageReport, $fixture);
        self::assertTrue($report->isVerifiedForDeclaredScope());
        self::assertNotNull($report->fixtureComparison);
        self::assertTrue($report->fixtureComparison->fullMatchEstablished);
        self::assertFalse($report->fixtureComparison->provesRealCodeCompleteness);
        self::assertFalse($report->realCodeExtractionCompletenessProven);
    }

    public function test_dynamic_calls_and_untyped_receivers_are_recorded_as_unresolved_never_guessed(): void
    {
        $snap = new SnapshotId('synth', 'imp-dyn', 'run-1', 'rev-dyn', '.');
        $sources = [
            'src/Dyn.php' => <<<'PHP'
<?php
class Box {
    public function target(): void {}

    public function callDynamic(mixed $untyped, string $method, callable $fn, string $cls): void {
        $this->$method();
        $untyped->target();
        $fn();
        $cls::target();
    }
}
PHP,
        ];

        $result = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources);

        $callsEdges = array_filter($result->graph->edges, static fn ($e): bool => $e->type === RelationType::Calls);
        self::assertCount(0, $callsEdges);
        self::assertCount(4, $result->unresolvedReferences);
        self::assertSame(CoverageVerdict::Partial, $result->verificationReport->coverageVerdict);
        self::assertFalse($result->verificationReport->declaredScopeCoveragePassed);

        $reasons = array_map(static fn ($u): string => $u->reason, $result->unresolvedReferences);
        self::assertContains('dynamic_call', $reasons);
        self::assertContains('untyped_receiver', $reasons);
    }

    public function test_syntax_error_empty_file_and_non_php_files_are_distinguished_honestly(): void
    {
        $snap = new SnapshotId('synth', 'imp-edge', 'run-1', 'rev-edge', '.');
        $sources = [
            'src/Broken.php' => "<?php\nclass Broken { public function ( }\n",
            'src/Empty.php' => '',
            'db/schema.sql' => "CREATE TABLE t (id INT);\n",
            'views/page.blade.php' => "<div>{{ \$x }}</div>\n",
        ];

        $result = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources);

        self::assertTrue($result->verificationReport->referenceIntegrityPassed);
        self::assertSame([], $result->verificationReport->allViolations);
        self::assertSame(1, $result->parsedFileCount());
        self::assertSame(1, $result->failedFileCount());
        self::assertSame(2, $result->excludedFileCount());
        // Failed file forces CoverageVerdict::Failed (never upgrades to Partial or DeclaredScopeCovered).
        self::assertSame(CoverageVerdict::Failed, $result->verificationReport->coverageVerdict);
        self::assertFalse($result->verificationReport->declaredScopeCoveragePassed);

        // Empty PHP file has a File node with source = null; Broken.php produced NO guessed nodes.
        self::assertCount(1, $result->graph->nodes);
        self::assertSame('file:src/Empty.php', $result->graph->nodes[0]->reference->nodeId);
        self::assertNull($result->graph->nodes[0]->source);

        $statuses = [];
        foreach ($result->coverageReport->fileRecords as $rec) {
            $statuses[$rec->logicalPath] = $rec->status;
        }
        self::assertSame(FileAnalysisStatus::Failed, $statuses['src/Broken.php']);
        self::assertSame(FileAnalysisStatus::Parsed, $statuses['src/Empty.php']);
        self::assertSame(FileAnalysisStatus::Excluded, $statuses['db/schema.sql']);
        self::assertSame(FileAnalysisStatus::Excluded, $statuses['views/page.blade.php']);
    }

    public function test_line_shift_and_content_hash_change_are_reflected_in_source_range_and_manifest(): void
    {
        $extractor = new PhpProjectGraphExtractor;
        $snap1 = new SnapshotId('synth', 'imp-1', 'run-1', 'rev-1', '.');
        $snap2 = new SnapshotId('synth', 'imp-2', 'run-1', 'rev-2', '.');
        $snap3 = new SnapshotId('synth', 'imp-3', 'run-1', 'rev-3', '.');

        $v1 = "<?php\nclass Svc {\n    public const V = 1;\n    public function f(): void {}\n}\n";
        $v2 = "<?php\nclass Svc {\n    public const V = 2;\n    public function f(): void {}\n}\n";
        $v3 = "<?php\n\nclass Svc {\n    public const V = 2;\n    public function f(): void {}\n}\n";

        $r1 = $extractor->extractFromSources($snap1, ['src/Svc.php' => $v1]);
        $r2 = $extractor->extractFromSources($snap2, ['src/Svc.php' => $v2]);
        $r3 = $extractor->extractFromSources($snap3, ['src/Svc.php' => $v3]);

        // v1 -> v2: same line range (4..4), different raw contentSha256 & manifestSha256.
        self::assertSame(4, $r1->graph->nodes[2]->source?->startLine);
        self::assertSame(4, $r2->graph->nodes[2]->source?->startLine);
        self::assertNotSame($r1->graph->nodes[2]->source->contentSha256, $r2->graph->nodes[2]->source->contentSha256);
        self::assertNotSame($r1->manifestSha256, $r2->manifestSha256);

        // v2 -> v3: inserted blank line shifts method f() to line 5..5.
        self::assertSame(5, $r3->graph->nodes[2]->source?->startLine);
        self::assertNotSame($r2->manifestSha256, $r3->manifestSha256);
    }

    public function test_node_limit_marks_extraction_truncated_and_blocks_complete_claim(): void
    {
        $snap = new SnapshotId('synth', 'imp-lim', 'run-1', 'rev-lim', '.');
        $sources = [
            'src/A.php' => "<?php\nclass A { public function m(): void {} }\n",
            'src/B.php' => "<?php\nclass B { public function m(): void {} }\n",
        ];

        $result = (new PhpProjectGraphExtractor)->extractFromSources($snap, $sources, new ExtractionLimits(maxNodes: 2));

        self::assertTrue($result->truncated);
        self::assertFalse($result->verificationReport->declaredScopeCoveragePassed);
        self::assertNotEmpty($result->diagnostics);
    }
}
