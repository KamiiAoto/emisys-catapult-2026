<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\GraphValidator;
use App\MosaicCode\Graph\GraphVerificationReport;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureNode;
use InvalidArgumentException;

/**
 * App-owned trusted verification context for G7 candidate reference validation.
 *
 * Binds an already-validated GraphResult / AnalysisTargetManifest / CoverageReport
 * (reusing existing DVB GraphValidator, GraphScopeValidator, GraphVerificationReport,
 * and VerificationSubjectBinding) together with trusted source lines and same-snapshot
 * KARI codes / marker positions.
 *
 * Never constructed from untrusted AI output.
 */
final readonly class TrustedVerificationContext
{
    /** @var array<string, StructureNode> */
    public array $nodesById;

    /** @var array<string, true> */
    public array $kariCodeLookup;

    /** @var array<string, array<int, true>> */
    public array $markedLinesLookup;

    /**
     * @param  array<string, list<string>>  $sourceLinesByPath
     * @param  list<string>  $kariCodes
     * @param  array<string, list<int>>  $markedLinesByPath
     */
    public function __construct(
        public GraphResult $graph,
        public AnalysisTargetManifest $manifest,
        public CoverageReport $coverageReport,
        public GraphVerificationReport $verificationReport,
        public array $sourceLinesByPath,
        public array $kariCodes,
        public array $markedLinesByPath,
        public string $contextBinding,
    ) {
        if ($this->contextBinding === '') {
            throw new InvalidArgumentException('contextBinding must be a non-empty string.');
        }

        $nodesById = [];
        foreach ($this->graph->nodes as $node) {
            $nodesById['n:'.$node->reference->nodeId] = $node;
        }
        $this->nodesById = $nodesById;

        $kariLookup = [];
        foreach ($this->kariCodes as $code) {
            $kariLookup['k:'.$code] = true;
        }
        $this->kariCodeLookup = $kariLookup;

        $markedLookup = [];
        foreach ($this->markedLinesByPath as $path => $lines) {
            $lineMap = [];
            foreach ($lines as $line) {
                $lineMap[$line] = true;
            }
            $markedLookup[$path] = $lineMap;
        }
        $this->markedLinesLookup = $markedLookup;
    }

    /**
     * Build a TrustedVerificationContext by running the existing DVB GraphValidator
     * and GraphScopeValidator against the provided GraphResult, AnalysisTargetManifest,
     * and CoverageReport.
     *
     * @param  array<string, list<string>>  $sourceLinesByPath
     * @param  list<string>  $kariCodes
     * @param  array<string, list<int>>  $markedLinesByPath
     */
    public static function fromGraphScope(
        GraphResult $graph,
        AnalysisTargetManifest $manifest,
        CoverageReport $coverageReport,
        array $sourceLinesByPath,
        array $kariCodes,
        array $markedLinesByPath,
        ?string $contextBinding = null,
        ?GraphScopeValidator $scopeValidator = null,
        ?GraphValidator $graphValidator = null,
    ): self {
        $graphValidator ??= new GraphValidator;
        $refViolations = $graphValidator->validate($graph);
        if ($refViolations !== []) {
            throw new InvalidArgumentException('GraphResult failed existing GraphValidator reference integrity checks.');
        }

        $scopeValidator ??= new GraphScopeValidator;
        $report = $scopeValidator->validate($graph, $manifest, $coverageReport);

        $binding = $contextBinding ?? self::deriveContextBinding(
            $report,
            $kariCodes,
            $markedLinesByPath,
        );

        return new self(
            graph: $graph,
            manifest: $manifest,
            coverageReport: $coverageReport,
            verificationReport: $report,
            sourceLinesByPath: $sourceLinesByPath,
            kariCodes: $kariCodes,
            markedLinesByPath: $markedLinesByPath,
            contextBinding: $binding,
        );
    }

    public function snapshot(): SnapshotId
    {
        return $this->graph->snapshot;
    }

    /**
     * Derive a deterministic app-owned context binding from DVB VerificationSubjectBinding
     * plus same-snapshot KARI codes and marker positions.
     *
     * @param  list<string>  $kariCodes
     * @param  array<string, list<int>>  $markedLinesByPath
     */
    public static function deriveContextBinding(
        GraphVerificationReport $report,
        array $kariCodes,
        array $markedLinesByPath,
    ): string {
        $sortedCodes = $kariCodes;
        sort($sortedCodes, SORT_STRING);

        $normalizedMarkers = [];
        ksort($markedLinesByPath, SORT_STRING);
        foreach ($markedLinesByPath as $path => $lines) {
            $sortedLines = $lines;
            sort($sortedLines, SORT_NUMERIC);
            $normalizedMarkers[bin2hex($path)] = array_values(array_unique($sortedLines));
        }

        return hash('sha256', json_encode([
            'kind' => 'g7_trusted_context_binding_v1',
            'graphDigest' => $report->subject->graphDigest,
            'manifestDigest' => $report->subject->manifestDigest,
            'coverageDigest' => $report->subject->coverageDigest,
            'kariCodes' => array_map(static fn (string $c): string => bin2hex($c), $sortedCodes),
            'markedLines' => $normalizedMarkers,
        ], JSON_THROW_ON_ERROR));
    }
}
