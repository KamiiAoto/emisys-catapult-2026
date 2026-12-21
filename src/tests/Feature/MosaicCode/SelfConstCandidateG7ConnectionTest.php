<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Candidate\SelfConstCandidateG7Adapter;
use App\MosaicCode\Candidate\SelfConstComparisonExtractor;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Verification\CandidateVerificationCategory;
use App\MosaicCode\Verification\CandidateVerificationOutcome;
use App\MosaicCode\Verification\G3CandidateReferenceValidator;
use App\MosaicCode\Verification\TrustedVerificationContext;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SelfConstCandidateG7ConnectionTest extends TestCase
{
    public function test_extracted_candidate_passes_g7_as_unapproved_candidate_and_rejects_tampered_quote_and_wrong_version(): void
    {
        $relativePath = 'app/EntryGate.php';
        $source = <<<'PHP'
<?php

namespace Synthetic\Entry;

class EntryGate
{
    public const OPEN_TIME = '09:00';

    public function canEnter(string $time): bool
    {
        return $time >= self::OPEN_TIME;
    }
}
PHP;

        $v1 = new SnapshotId(
            projectId: 'synthetic-entry-gate',
            importId: 'imp-v1',
            runId: 'run-v1',
            revision: 'd928768cb85e24b3ef044ac2049c013f41e4095e:v1',
            rootPath: '.',
        );
        $v2 = new SnapshotId(
            projectId: 'synthetic-entry-gate',
            importId: 'imp-v2',
            runId: 'run-v2',
            revision: 'd928768cb85e24b3ef044ac2049c013f41e4095e:v2',
            rootPath: '.',
        );

        $contextV1 = $this->buildContext($relativePath, $source, $v1);
        $contextV2 = $this->buildContext($relativePath, $source, $v2);

        $candidates = (new SelfConstComparisonExtractor)->extractFromSource($relativePath, $source, $v1);
        self::assertCount(1, $candidates);

        $adapter = new SelfConstCandidateG7Adapter;
        $validator = new G3CandidateReferenceValidator;

        // 1. Valid candidate passes G7 strictly as an unapproved candidate.
        $verified = $adapter->verify($candidates, [$relativePath => $source], $contextV1, $validator);
        $result = $verified['result'];

        self::assertSame(CandidateVerificationOutcome::Candidate, $result->outcome);
        self::assertTrue($result->passed());
        self::assertSame([], $result->violations);
        self::assertTrue($result->isCandidateOnly);
        self::assertFalse($result->semanticValidityProven);
        self::assertFalse($result->businessCorrectnessProven);
        self::assertFalse($result->approvalGranted);

        self::assertCount(1, $result->candidates);
        self::assertTrue($result->candidates[0]->isCandidateOnly);
        self::assertFalse($result->candidates[0]->confirmedFact);
        self::assertSame('        return $time >= self::OPEN_TIME;', $result->candidates[0]->quote);
        self::assertSame(['method:Synthetic\\Entry\\EntryGate::canEnter'], $result->candidates[0]->nodeIds);

        // Verify exact G7 schema has no added keys and factual description does not claim KARI.
        $decoded = json_decode($verified['raw_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['candidates'], array_keys($decoded));
        self::assertSame(['description', 'evidence', 'node_ids', 'kari_codes'], array_keys($decoded['candidates'][0]));
        self::assertSame(['file', 'start_line', 'end_line', 'quote'], array_keys($decoded['candidates'][0]['evidence']));
        self::assertStringContainsString('比較演算子 >=', $decoded['candidates'][0]['description']);
        self::assertStringNotContainsString('仮置き', $decoded['candidates'][0]['description']);
        self::assertStringNotContainsString('KARI', $decoded['candidates'][0]['description']);

        // Original byte offsets remain tracked on the adapter side.
        self::assertCount(1, $verified['candidate_map']);
        self::assertSame(171, $verified['candidate_map'][0]['source_candidate']->startOffset);
        self::assertSame(186, $verified['candidate_map'][0]['source_candidate']->endOffset);
        self::assertSame('self::OPEN_TIME', substr($source, 171, 186 - 171));

        // 2a. Tampered quote is rejected by G7.
        $tampered = $decoded;
        $tampered['candidates'][0]['evidence']['quote'] = '        return $time >= self::CLOSE_TIME;';
        $tamperedResult = $validator->validate(
            json_encode($tampered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $contextV1,
            $contextV1->contextBinding,
        );
        self::assertSame(CandidateVerificationOutcome::Rejected, $tamperedResult->outcome);
        self::assertSame('evidence_mismatch', $tamperedResult->classification());
        self::assertSame(CandidateVerificationCategory::SourceEvidence, $tamperedResult->violations[0]->category);

        // 2b. Shifted version binding is rejected by G7.
        $wrongVersionResult = $validator->validate(
            $verified['raw_json'],
            $contextV2,
            $verified['request_binding'],
        );
        self::assertSame(CandidateVerificationOutcome::Rejected, $wrongVersionResult->outcome);
        self::assertSame('stale_or_wrong_context', $wrongVersionResult->classification());
        self::assertSame(CandidateVerificationCategory::ContextBinding, $wrongVersionResult->violations[0]->category);

        // 2c. Adapter itself refuses to pair v1 candidate with v2 trusted context.
        $this->expectException(InvalidArgumentException::class);
        $adapter->adapt($candidates, [$relativePath => $source], $contextV2);
    }

    public function test_multiple_same_line_candidates_share_full_line_quote_without_mixing_byte_offsets(): void
    {
        $relativePath = 'app/ReservationRules.php';
        $fullPath = dirname(__DIR__, 3).'/samples/reservation-app/unmarked/'.$relativePath;
        $source = file_get_contents($fullPath);
        self::assertIsString($source);

        $snapshot = new SnapshotId(
            projectId: 'sample-reservation-app',
            importId: 'unmarked',
            runId: 'g3-g7-conn',
            revision: 'd928768cb85e24b3ef044ac2049c013f41e4095e:unmarked',
            rootPath: 'samples/reservation-app/unmarked',
        );

        $context = $this->buildContext($relativePath, $source, $snapshot);
        $allCandidates = (new SelfConstComparisonExtractor)->extractFromSource($relativePath, $source, $snapshot);
        $line38Candidates = array_values(array_filter(
            $allCandidates,
            static fn ($c): bool => $c->startLine === 38,
        ));
        self::assertCount(3, $line38Candidates);

        $verified = (new SelfConstCandidateG7Adapter)->verify(
            $line38Candidates,
            [$relativePath => $source],
            $context,
        );

        $result = $verified['result'];
        self::assertSame(CandidateVerificationOutcome::Candidate, $result->outcome);
        self::assertTrue($result->passed());
        self::assertCount(3, $result->candidates);
        self::assertCount(3, $verified['candidate_map']);

        // All 3 G7 entries carry the exact same full-line quote for line 38.
        $expectedLine38 = '        if ($startHour < self::OPEN_HOUR || $endHour > self::CLOSE_HOUR || ($endHour === self::CLOSE_HOUR && $endMinute > 0)) {';
        foreach ($result->candidates as $g7Cand) {
            self::assertSame(38, $g7Cand->startLine);
            self::assertSame(38, $g7Cand->endLine);
            self::assertSame($expectedLine38, $g7Cand->quote);
            self::assertTrue($g7Cand->isCandidateOnly);
            self::assertFalse($g7Cand->confirmedFact);
        }

        // Adapter preserves distinct byte offsets and identities for each occurrence.
        $offsets = [];
        $expectedSlices = [
            ['constant' => 'OPEN_HOUR', 'operator' => '<', 'slice' => 'self::OPEN_HOUR'],
            ['constant' => 'CLOSE_HOUR', 'operator' => '>', 'slice' => 'self::CLOSE_HOUR'],
            ['constant' => 'CLOSE_HOUR', 'operator' => '===', 'slice' => 'self::CLOSE_HOUR'],
        ];

        foreach ($expectedSlices as $i => $expected) {
            $entry = $verified['candidate_map'][$i];
            $srcCand = $entry['source_candidate'];
            self::assertSame($i, $entry['index']);
            self::assertSame($expectedLine38, $entry['g7_quote']);
            self::assertSame($expected['constant'], $srcCand->constantName);
            self::assertSame($expected['operator'], $srcCand->operator);
            self::assertSame($expected['slice'], substr($source, $srcCand->startOffset, $srcCand->endOffset - $srcCand->startOffset));
            $offsets[] = [$srcCand->startOffset, $srcCand->endOffset];
        }

        self::assertCount(3, array_unique(array_map(static fn (array $o): string => "{$o[0]}:{$o[1]}", $offsets)));
    }

    public function test_rejects_same_logical_lines_with_different_line_endings_against_trusted_manifest(): void
    {
        $relativePath = 'app/EntryGate.php';
        $lfSource = <<<'PHP'
<?php

namespace Synthetic\Entry;

class EntryGate
{
    public const OPEN_TIME = '09:00';

    public function canEnter(string $time): bool
    {
        return $time >= self::OPEN_TIME;
    }
}
PHP;
        $crlfSource = str_replace("\n", "\r\n", $lfSource);
        self::assertNotSame($lfSource, $crlfSource);
        self::assertNotSame(hash('sha256', $lfSource), hash('sha256', $crlfSource));

        $snapshot = new SnapshotId(
            projectId: 'synthetic-entry-gate',
            importId: 'imp-eol',
            runId: 'run-eol',
            revision: 'd928768cb85e24b3ef044ac2049c013f41e4095e:eol',
            rootPath: '.',
        );

        $context = $this->buildContext($relativePath, $lfSource, $snapshot);
        $extractor = new SelfConstComparisonExtractor;
        $adapter = new SelfConstCandidateG7Adapter;

        // Original matching LF raw source passes G7 as an unapproved candidate.
        $lfCandidates = $extractor->extractFromSource($relativePath, $lfSource, $snapshot);
        self::assertCount(1, $lfCandidates);
        $verified = $adapter->verify($lfCandidates, [$relativePath => $lfSource], $context);
        self::assertSame(CandidateVerificationOutcome::Candidate, $verified['result']->outcome);
        self::assertTrue($verified['result']->passed());
        self::assertTrue($verified['result']->isCandidateOnly);
        self::assertFalse($verified['result']->approvalGranted);

        // Same logical lines with CRLF line endings must be rejected because raw SHA-256 differs from manifest.
        $crlfCandidates = $extractor->extractFromSource($relativePath, $crlfSource, $snapshot);
        self::assertCount(1, $crlfCandidates);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Raw source SHA-256 does not match trusted manifest for '{$relativePath}'.");
        $adapter->verify($crlfCandidates, [$relativePath => $crlfSource], $context);
    }

    private function buildContext(string $relativePath, string $source, SnapshotId $snapshot): TrustedVerificationContext
    {
        $extraction = (new PhpProjectGraphExtractor)->extractFromSources(
            snapshot: $snapshot,
            rawFilesByRelativePath: [$relativePath => $source],
        );

        $text = str_starts_with($source, "\xEF\xBB\xBF") ? substr($source, 3) : $source;
        $lines = preg_split("/\r\n|\n|\r/", $text);
        self::assertIsArray($lines);
        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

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
