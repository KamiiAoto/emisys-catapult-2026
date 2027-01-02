<?php

declare(strict_types=1);

namespace Tests\Unit\MosaicCode;

use App\MosaicCode\Diagnosis\DiagnosisInput;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;
use App\MosaicCode\Graph\AnalysisCoverage;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\FileCoverageRecord;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\GraphValidator;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\PathIdentityStatus;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TargetScopeStatus;
use App\MosaicCode\Verification\CandidateVerificationCategory;
use App\MosaicCode\Verification\CandidateVerificationOutcome;
use App\MosaicCode\Verification\G3CandidateReferenceValidator;
use App\MosaicCode\Verification\StrictJsonDecoder;
use App\MosaicCode\Verification\StrictJsonException;
use App\MosaicCode\Verification\TrustedVerificationContext;
use PHPUnit\Framework\TestCase;

final class G7CandidateVerificationTest extends TestCase
{
    private string $fixtureRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtureRoot = dirname(__DIR__, 2).'/Fixtures/g7-i01-prep';
    }

    public function test_fixture_provenance_and_54_fixed_case_inventory_are_intact(): void
    {
        $provenance = $this->readJsonFile($this->fixtureRoot.'/provenance.json');
        $markedBytes = file_get_contents($this->fixtureRoot.'/marked.json');
        $this->assertIsString($markedBytes);
        $this->assertSame($provenance['expected_blob'], $this->gitBlobSha1($markedBytes));

        foreach ($provenance['git_blobs'] as $relativePath => $expectedBlob) {
            $bytes = file_get_contents($this->fixtureRoot.'/marked/'.$relativePath);
            $this->assertIsString($bytes, "Missing fixture file: {$relativePath}");
            $this->assertSame($expectedBlob, $this->gitBlobSha1($bytes), "Git blob mismatch for {$relativePath}");
        }

        $cases = $this->readJsonFile($this->fixtureRoot.'/cases.json');
        $this->assertCount(54, $cases);

        $a1Count = count(array_filter($cases, static fn (array $c): bool => $c['group'] === 'A1'));
        $g3Count = count(array_filter($cases, static fn (array $c): bool => $c['group'] === 'G3'));

        $this->assertSame(28, $a1Count);
        $this->assertSame(26, $g3Count);
    }

    public function test_all_26_fixed_g3_cases_match_oracle_expectations_without_modifying_expectations(): void
    {
        $context = $this->buildTrustedContextFromFixture();
        $validator = new G3CandidateReferenceValidator;
        $cases = $this->readJsonFile($this->fixtureRoot.'/cases.json');

        $g3Cases = array_values(array_filter($cases, static fn (array $c): bool => $c['group'] === 'G3'));
        $this->assertCount(26, $g3Cases);

        foreach ($g3Cases as $case) {
            $requestBinding = $case['binding'] === 'current'
                ? $context->contextBinding
                : 'wrong-binding';

            $result = $validator->validate($case['raw'], $context, $requestBinding);

            $this->assertSame(
                $case['expected'],
                $result->classification(),
                "G3 case '{$case['id']}' classification mismatch.",
            );

            // Structural/referential verification NEVER proves semantic validity or grants approval.
            $this->assertTrue($result->isCandidateOnly);
            $this->assertFalse($result->semanticValidityProven);
            $this->assertFalse($result->businessCorrectnessProven);
            $this->assertFalse($result->approvalGranted);

            if ($case['expected'] === 'candidate') {
                $this->assertSame(CandidateVerificationOutcome::Candidate, $result->outcome);
                $this->assertTrue($result->passed());
                $this->assertSame([], $result->violations);
            } elseif ($case['expected'] === 'review_existing_overlap') {
                $this->assertSame(CandidateVerificationOutcome::ReviewExistingOverlap, $result->outcome);
                $this->assertTrue($result->passed());
                $this->assertSame([], $result->violations);
            } else {
                $this->assertSame(CandidateVerificationOutcome::Rejected, $result->outcome);
                $this->assertFalse($result->passed());
                $this->assertNotEmpty($result->violations);
            }
        }
    }

    public function test_unsupported_semantic_claim_is_candidate_only_and_never_proves_semantic_validity(): void
    {
        $context = $this->buildTrustedContextFromFixture();
        $validator = new G3CandidateReferenceValidator;
        $cases = $this->readJsonFile($this->fixtureRoot.'/cases.json');

        $semanticCase = null;
        foreach ($cases as $case) {
            if ($case['group'] === 'G3' && $case['id'] === 'unsupported_semantic_claim') {
                $semanticCase = $case;
                break;
            }
        }

        $this->assertNotNull($semanticCase);

        $result = $validator->validate($semanticCase['raw'], $context, $context->contextBinding);

        $this->assertSame(CandidateVerificationOutcome::Candidate, $result->outcome);
        $this->assertCount(1, $result->candidates);
        $this->assertTrue($result->candidates[0]->isCandidateOnly);
        $this->assertFalse($result->candidates[0]->confirmedFact);
        $this->assertFalse($result->semanticValidityProven);
        $this->assertFalse($result->businessCorrectnessProven);
        $this->assertFalse($result->approvalGranted);
    }

    public function test_rejects_mismatched_dvb_verification_subject_binding(): void
    {
        $context = $this->buildTrustedContextFromFixture();

        // Create a different GraphResult (empty nodes) while keeping the old GraphVerificationReport.
        $tamperedGraph = new GraphResult(
            snapshot: $context->snapshot(),
            nodes: [],
            edges: [],
            coverage: AnalysisCoverage::Unestablished,
        );

        $tamperedContext = new TrustedVerificationContext(
            graph: $tamperedGraph,
            manifest: $context->manifest,
            coverageReport: $context->coverageReport,
            verificationReport: $context->verificationReport,
            sourceLinesByPath: $context->sourceLinesByPath,
            kariCodes: $context->kariCodes,
            markedLinesByPath: $context->markedLinesByPath,
            contextBinding: $context->contextBinding,
        );

        $validator = new G3CandidateReferenceValidator;
        $result = $validator->validate('{"candidates":[]}', $tamperedContext, $tamperedContext->contextBinding);

        $this->assertSame(CandidateVerificationOutcome::Rejected, $result->outcome);
        $this->assertSame('graph_subject_mismatch', $result->classification());
        $this->assertSame(CandidateVerificationCategory::ContextBinding, $result->violations[0]->category);
        $this->assertFalse($result->dimensionChecks[CandidateVerificationCategory::ContextBinding->value]);
    }

    public function test_rejects_graph_failing_dvb_graph_validator(): void
    {
        $context = $this->buildTrustedContextFromFixture();
        $snapshot = $context->snapshot();

        // Duplicate node ID in GraphResult triggers GraphValidator violation.
        $dupNode = $context->graph->nodes[0];
        $brokenGraph = new GraphResult(
            snapshot: $snapshot,
            nodes: [$dupNode, $dupNode],
            edges: [],
            coverage: AnalysisCoverage::Unestablished,
        );

        $scopeValidator = new GraphScopeValidator;
        $brokenReport = $scopeValidator->validate($brokenGraph, $context->manifest, $context->coverageReport);
        $this->assertFalse($brokenReport->referenceIntegrityPassed);

        $brokenContext = new TrustedVerificationContext(
            graph: $brokenGraph,
            manifest: $context->manifest,
            coverageReport: $context->coverageReport,
            verificationReport: $brokenReport,
            sourceLinesByPath: $context->sourceLinesByPath,
            kariCodes: $context->kariCodes,
            markedLinesByPath: $context->markedLinesByPath,
            contextBinding: $context->contextBinding,
        );

        $validator = new G3CandidateReferenceValidator;
        $result = $validator->validate('{"candidates":[]}', $brokenContext, $brokenContext->contextBinding);

        $this->assertSame(CandidateVerificationOutcome::Rejected, $result->outcome);
        $this->assertSame('graph_reference_integrity_failed', $result->classification());
    }

    public function test_strict_json_decoder_catches_escaped_duplicate_keys_surrogates_and_limits(): void
    {
        $decoder = new StrictJsonDecoder;

        // Escaped duplicate key
        try {
            $decoder->decode('{"candidates":[],"candidat\\u0065s":[]}');
            $this->fail('Expected duplicate_key exception.');
        } catch (StrictJsonException $e) {
            $this->assertSame('duplicate_key', $e->reasonCode);
        }

        // Lone high surrogate
        try {
            $decoder->decode('{"a":"\\ud800"}');
            $this->fail('Expected invalid_unicode exception.');
        } catch (StrictJsonException $e) {
            $this->assertSame('invalid_unicode', $e->reasonCode);
        }

        // Non-finite constant
        try {
            $decoder->decode('{"a":NaN}');
            $this->fail('Expected invalid_json exception.');
        } catch (StrictJsonException $e) {
            $this->assertSame('invalid_json', $e->reasonCode);
        }

        // Trailing data
        try {
            $decoder->decode('{}{}');
            $this->fail('Expected invalid_json exception.');
        } catch (StrictJsonException $e) {
            $this->assertSame('invalid_json', $e->reasonCode);
        }

        // Raw byte limit
        try {
            $decoder->decode('{"a":"1234567890"}', maxBytes: 8);
            $this->fail('Expected raw_limit exception.');
        } catch (StrictJsonException $e) {
            $this->assertSame('raw_limit', $e->reasonCode);
        }

        // Depth limit
        try {
            $decoder->decode('[[[[]]]]', maxDepth: 2);
            $this->fail('Expected depth_limit exception.');
        } catch (StrictJsonException $e) {
            $this->assertSame('depth_limit', $e->reasonCode);
        }
    }

    public function test_app_owned_keys_are_categorized_under_candidate_boundary(): void
    {
        $context = $this->buildTrustedContextFromFixture();
        $validator = new G3CandidateReferenceValidator;

        $result = $validator->validate(
            '{"candidates":[],"snapshot":"forged"}',
            $context,
            $context->contextBinding,
        );

        $this->assertSame(CandidateVerificationOutcome::Rejected, $result->outcome);
        $this->assertSame('invalid_fields', $result->classification());
        $this->assertSame(CandidateVerificationCategory::CandidateBoundary, $result->violations[0]->category);
    }

    public function test_sda_target_reaches_g7_as_an_offline_candidate_only(): void
    {
        $context = $this->buildTrustedContextFromFixture();
        $snapshot = $context->snapshot();
        $file = 'app/ReservationRules.php';
        $location = new SourceRange($snapshot, $file, 18, 18, $context->nodesById['n:ReservationRules']->source?->contentSha256);
        $input = new DiagnosisInput(
            target: new DiagnosisTarget(
                snapshot: $snapshot,
                structureRef: new StructureRef($snapshot, 'ReservationRules'),
                focusLocation: $location,
                targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
                scopeDescription: 'C4 fixed offline candidate',
            ),
            graph: $context->graph,
            manifest: $context->manifest,
            coverageReport: $context->coverageReport,
            verificationReport: $context->verificationReport,
        );
        $diagnosis = (new StructuralDeficiencyDiagnoser)->diagnose($input);
        $this->assertTrue($diagnosis->binding->matchesInput($input));
        $this->assertFalse($diagnosis->assurance->realCodeIntentProven);
        $target = $diagnosis->target;
        $this->assertTrue($target->snapshot->equals($snapshot));
        $focus = $target->focusLocation;
        $structureRef = $target->structureRef;
        $this->assertNotNull($focus);
        $this->assertNotNull($structureRef);

        // This is a fixed stand-in, not a production mapping from SDA results to AI candidates.
        $payload = ['candidates' => [[
            'description' => '固定の営業時間上限の根拠を確認したい',
            'evidence' => [
                'file' => $focus->path,
                'start_line' => $focus->startLine,
                'end_line' => $focus->endLine,
                'quote' => '    public const CLOSE_HOUR = 18;',
            ],
            'node_ids' => [$structureRef->nodeId],
            'kari_codes' => [],
        ]]];
        $validator = new G3CandidateReferenceValidator;
        $validJson = json_encode($payload, JSON_THROW_ON_ERROR);
        $valid = $validator->validate($validJson, $context, $context->contextBinding);

        $this->assertSame(CandidateVerificationOutcome::Candidate, $valid->outcome);
        $this->assertCount(1, $valid->candidates);
        $this->assertSame([$structureRef->nodeId], $valid->candidates[0]->nodeIds);
        $this->assertTrue($valid->isCandidateOnly);
        $this->assertFalse($valid->semanticValidityProven);
        $this->assertFalse($valid->approvalGranted);

        $unknownNode = $payload;
        $unknownNode['candidates'][0]['node_ids'] = ['not-in-the-graph'];
        $wrongQuote = $payload;
        $wrongQuote['candidates'][0]['evidence']['quote'] = '    public const CLOSE_HOUR = 19;';
        $badResults = [
            'unknown_node' => $validator->validate(json_encode($unknownNode, JSON_THROW_ON_ERROR), $context, $context->contextBinding),
            'evidence_mismatch' => $validator->validate(json_encode($wrongQuote, JSON_THROW_ON_ERROR), $context, $context->contextBinding),
        ];
        foreach ($badResults as $classification => $bad) {
            $this->assertSame(CandidateVerificationOutcome::Rejected, $bad->outcome);
            $this->assertSame($classification, $bad->classification());
            $this->assertSame([], $bad->candidates);
        }
    }

    private function buildTrustedContextFromFixture(): TrustedVerificationContext
    {
        $graphData = $this->readJsonFile($this->fixtureRoot.'/graph.json');
        $markedData = $this->readJsonFile($this->fixtureRoot.'/marked.json');
        $provenance = $this->readJsonFile($this->fixtureRoot.'/provenance.json');

        $snapshot = new SnapshotId(
            projectId: $graphData['snapshot']['project_id'],
            importId: $graphData['snapshot']['import_id'],
            runId: 'g7-fixture-run',
            revision: $graphData['snapshot']['revision'],
            rootPath: '.',
        );

        $sourceLinesByPath = [];
        $manifestEntries = [];
        $fileCoverageRecords = [];

        foreach ($provenance['git_blobs'] as $relativePath => $_blob) {
            $rawBytes = file_get_contents($this->fixtureRoot.'/marked/'.$relativePath);
            $this->assertIsString($rawBytes);

            $text = str_starts_with($rawBytes, "\xEF\xBB\xBF") ? substr($rawBytes, 3) : $rawBytes;
            $lines = preg_split("/\r\n|\n|\r/", $text);
            $this->assertIsArray($lines);
            if ($lines !== [] && end($lines) === '') {
                array_pop($lines);
            }
            $sourceLinesByPath[$relativePath] = $lines;

            $scopeLabel = $graphData['scope'][$relativePath] ?? 'unsupported_language';
            $inScope = $scopeLabel === 'parsed';

            $manifestEntries[] = ManifestFileEntry::fromRawContent(
                snapshot: $snapshot,
                logicalPath: $relativePath,
                rawBytes: $rawBytes,
                scopeStatus: $inScope ? TargetScopeStatus::InScope : TargetScopeStatus::ExcludedOutOfScope,
                exclusionReason: $inScope ? null : $scopeLabel,
                pathIdentityStatus: PathIdentityStatus::LogicalFixtureOnly,
            );

            $fileCoverageRecords[] = new FileCoverageRecord(
                snapshot: $snapshot,
                logicalPath: $relativePath,
                contentSha256: hash('sha256', $rawBytes),
                status: $inScope ? FileAnalysisStatus::Parsed : FileAnalysisStatus::Excluded,
                diagnosticReason: $inScope ? null : $scopeLabel,
            );
        }

        $manifest = new AnalysisTargetManifest(
            snapshot: $snapshot,
            files: $manifestEntries,
            declaredStructureTypes: [
                StructureType::File,
                StructureType::ClassDefinition,
                StructureType::Method,
            ],
            declaredRelationTypes: [],
            externallyAuthenticated: false,
        );

        $nodes = [];
        foreach ($graphData['nodes'] as $nodeData) {
            $type = match ($nodeData['type']) {
                'FILE' => StructureType::File,
                'CLASS' => StructureType::ClassDefinition,
                'METHOD' => StructureType::Method,
                'FUNCTION' => StructureType::FunctionDefinition,
                default => $this->fail("Unsupported fixture node type: {$nodeData['type']}"),
            };

            $nodes[] = new StructureNode(
                reference: new StructureRef($snapshot, $nodeData['id']),
                type: $type,
                source: new SourceRange(
                    snapshot: $snapshot,
                    path: $nodeData['path'],
                    startLine: $nodeData['start_line'],
                    endLine: $nodeData['end_line'],
                    contentSha256: $graphData['file_sha256'][$nodeData['path']] ?? null,
                ),
            );
        }

        $graph = new GraphResult(
            snapshot: $snapshot,
            nodes: $nodes,
            edges: [],
            coverage: AnalysisCoverage::Unestablished,
        );

        $coverageReport = new CoverageReport(
            snapshot: $snapshot,
            claimedStatus: CoverageClaim::Partial,
            fileRecords: $fileCoverageRecords,
            relationRecords: [],
            unresolvedReferenceCount: 0,
            truncated: false,
            diagnostics: [],
        );

        $kariCodes = [];
        $markedLinesByPath = [];
        foreach ($markedData['markers'] as $marker) {
            $kariCodes[] = $marker['code'];
            $markedLinesByPath[$marker['file']][] = $marker['line'];
        }
        $kariCodes = array_values(array_unique($kariCodes));

        $context = TrustedVerificationContext::fromGraphScope(
            graph: $graph,
            manifest: $manifest,
            coverageReport: $coverageReport,
            sourceLinesByPath: $sourceLinesByPath,
            kariCodes: $kariCodes,
            markedLinesByPath: $markedLinesByPath,
            scopeValidator: new GraphScopeValidator,
            graphValidator: new GraphValidator,
        );

        // Confirm existing DVB GraphScopeValidator passed Level A & had zero violations.
        $this->assertTrue($context->verificationReport->referenceIntegrityPassed);
        $this->assertSame([], $context->verificationReport->allViolations);

        return $context;
    }

    /**
     * @return array<mixed>
     */
    private function readJsonFile(string $path): array
    {
        $raw = file_get_contents($path);
        $this->assertIsString($raw, "Unable to read {$path}");
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function gitBlobSha1(string $bytes): string
    {
        return sha1('blob '.strlen($bytes)."\0".$bytes);
    }
}
