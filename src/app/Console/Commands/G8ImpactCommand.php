<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\ExtractionTimeout;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\Traversal\GraphExplorer;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalLimits;
use App\MosaicCode\Graph\Traversal\TraversalMode;
use App\MosaicCode\Graph\Traversal\TraversalOutcome;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Standalone Artisan CLI to explore structural impact scope from a specified node
 * using G1 static graph extraction and the Wayfarer GraphExplorer (Issue #65 / G8-W2).
 *
 * Preserves CONTAINS/CALLS relation separation, open-world coverage/uncertainty reporting,
 * and deterministic bounded exploration without DB, UI, or AI coupling.
 *
 * Example:
 *   php artisan g8:impact 'method:Sample\ReservationApp\Reservation::minutes' --pretty
 *   php artisan g8:impact 'file:app/Reservation.php' --mode=forward_reachability --relation=CONTAINS --pretty
 *
 * Meaning of found before --max-results projection:
 * - direct_neighbors: an allowed adjacent node, including the start via a self-loop.
 * - backward_reachability / forward_reachability: a node other than the start.
 * - depth_bounded_subgraph: a different node within the radius, except that an
 *   explicit radius of zero requests the start itself.
 * - shortest_path: an observed path, including zero hops for identical endpoints.
 *   Discovery does not imply complete enumeration or real-code completeness.
 *
 * For shortest_path, exploration_truncated=true makes total_matched_result_count
 * null and total_count_exact false. matched_result_count_lower_bound counts only
 * witnessed paths, even when results_truncated=false. Omitting paths solely due
 * to --max-results sets results_truncated=true without interrupting exploration.
 *
 * Exit codes:
 * - 0: Exploration completed, including when only --max-results limits the output.
 * - 1: Invalid CLI arguments, path traversal / missing directory, invalid query/limits, or non-node-missing InvalidInput.
 * - 2: Specified start or target node does not exist in the extracted graph (`missing_start_node` / `missing_target_node`).
 * - 3: Extraction cut (--max-files, --max-bytes, --max-nodes, --max-edges or other
 *   extraction_truncated), timeout (--max-ms, extraction_timeout), or exploration
 *   cut by depth, visited nodes or processed edges, even after a path was found.
 * - 4: Without extraction truncation, no PHP file parsed successfully or graph verification failed.
 */
final class G8ImpactCommand extends Command
{
    public const EXIT_INVALID_INPUT = 1;

    public const EXIT_NODE_NOT_FOUND = 2;

    public const EXIT_TRUNCATED = 3;

    public const EXIT_EXTRACTION_FAILED = 4;

    protected $signature = 'g8:impact
        {node : Starting node ID in the extracted graph (e.g. method:Sample\\ReservationApp\\Reservation::minutes)}
        {path=samples/reservation-app/marked : Relative path under the allowed source root}
        {--root= : Allowed read-only base directory (defaults to Laravel base_path())}
        {--mode=backward_reachability : Traversal mode (backward_reachability|forward_reachability|direct_neighbors|depth_bounded_subgraph|shortest_path)}
        {--direction= : Traversal direction (backward|forward|both; defaults by mode)}
        {--relation=* : Allowed relation types (CALLS, CONTAINS; repeatable or comma-separated; defaults to CALLS)}
        {--target= : Target node ID (required for shortest_path, forbidden for other modes)}
        {--max-depth=10 : Maximum traversal depth (>= 0)}
        {--max-visited-nodes=1000 : Maximum visited nodes (>= 0)}
        {--max-processed-edges=5000 : Maximum processed edges (>= 0)}
        {--max-results=500 : Maximum returned results (>= 0)}
        {--project=sample-reservation-app : Snapshot project identifier}
        {--import=cli-import : Snapshot import identifier}
        {--run=cli-run : Snapshot run identifier}
        {--revision=working-tree : Snapshot revision label}
        {--max-files=500 : Maximum source files to load (>= 1)}
        {--max-bytes=10485760 : Maximum total source bytes to load (>= 1)}
        {--max-nodes=10000 : Maximum graph nodes during extraction (>= 1)}
        {--max-edges=50000 : Maximum graph edges during extraction (>= 1)}
        {--max-ms=30000 : Maximum extraction duration in milliseconds (>= 1)}
        {--pretty : Pretty-print JSON output}';

    protected $description = 'コード構造グラフの CONTAINS/CALLS をたどり、指定ノードからの影響範囲を JSON で出力する（G8 / Wayfarer）';

    public function handle(PhpProjectGraphExtractor $extractor, GraphExplorer $explorer): int
    {
        $pretty = (bool) $this->option('pretty');

        try {
            $nodeId = $this->requiredNonBlankArgument('node');
            $rawPath = $this->requiredNonBlankArgument('path');

            $rootOpt = $this->option('root');
            $allowedRoot = is_string($rootOpt) && trim($rootOpt) !== '' ? $rootOpt : base_path();

            $mode = $this->parseMode();
            $direction = $this->parseDirection($mode);
            $relations = $this->parseRelations();
            $targetNodeId = $this->optionalNonBlankOption('target');

            $traversalLimits = new TraversalLimits(
                maxDepth: $this->nonNegativeIntOption('max-depth', 10),
                maxVisitedNodes: $this->nonNegativeIntOption('max-visited-nodes', 1_000),
                maxProcessedEdges: $this->nonNegativeIntOption('max-processed-edges', 5_000),
                maxResults: $this->nonNegativeIntOption('max-results', 500),
            );

            $extractionLimits = (new ExtractionLimits(
                maxFiles: $this->positiveIntOption('max-files', 500),
                maxTotalBytes: $this->positiveIntOption('max-bytes', 10_485_760),
                maxNodes: $this->positiveIntOption('max-nodes', 10_000),
                maxEdges: $this->positiveIntOption('max-edges', 50_000),
                maxMilliseconds: $this->positiveIntOption('max-ms', 30_000),
            ))->start();

            $snapshot = new SnapshotId(
                projectId: $this->stringOption('project', 'sample-reservation-app'),
                importId: $this->stringOption('import', 'cli-import'),
                runId: $this->stringOption('run', 'cli-run'),
                revision: $this->stringOption('revision', 'working-tree'),
                rootPath: $rawPath,
            );

            $startRef = new StructureRef($snapshot, $nodeId);
            $targetRef = $targetNodeId !== null ? new StructureRef($snapshot, $targetNodeId) : null;

            // Validate query contract before touching the filesystem.
            $query = new TraversalQuery(
                mode: $mode,
                start: $startRef,
                direction: $direction,
                allowedRelationTypes: $relations,
                target: $targetRef,
                limits: $traversalLimits,
            );

            $extraction = $extractor->extractFromDirectory($allowedRoot, $rawPath, $snapshot, $extractionLimits);
        } catch (ExtractionTimeout $e) {
            $this->emitJson([
                'error' => [
                    'code' => 'extraction_timeout',
                    'message' => $e->getMessage(),
                ],
            ], $pretty);

            return self::EXIT_TRUNCATED;
        } catch (InvalidArgumentException $e) {
            $this->emitJson([
                'error' => [
                    'code' => 'invalid_input',
                    'message' => $e->getMessage(),
                ],
            ], $pretty);

            return self::EXIT_INVALID_INPUT;
        }

        $snapshotPayload = self::snapshotToArray($extraction->graph->snapshot);
        $extractionSummary = [
            'parsed_file_count' => $extraction->parsedFileCount(),
            'failed_file_count' => $extraction->failedFileCount(),
            'excluded_file_count' => $extraction->excludedFileCount(),
            'truncated' => $extraction->truncated,
            'coverage_verdict' => $extraction->verificationReport->coverageVerdict->value,
            'manifest_authenticity_verified' => $extraction->verificationReport->manifestAuthenticityVerified,
        ];

        // A limit can even prevent loading the first file. Do not infer node absence
        // or report a completed traversal from an unfinished extraction.
        if ($extraction->truncated) {
            $this->emitJson([
                'snapshot' => $snapshotPayload,
                'extraction' => $extractionSummary,
                'error' => [
                    'code' => 'extraction_truncated',
                    'message' => 'Source extraction was truncated before traversal.',
                ],
            ], $pretty);

            return self::EXIT_TRUNCATED;
        }

        if ($extraction->verificationReport->allViolations !== []) {
            $this->emitJson([
                'snapshot' => $snapshotPayload,
                'extraction' => $extractionSummary,
                'error' => [
                    'code' => 'extraction_verification_failed',
                    'message' => 'Extracted graph failed GraphScopeValidator verification.',
                ],
            ], $pretty);

            return self::EXIT_EXTRACTION_FAILED;
        }

        if ($extraction->parsedFileCount() === 0) {
            $this->emitJson([
                'snapshot' => $snapshotPayload,
                'extraction' => $extractionSummary,
                'error' => [
                    'code' => 'no_in_scope_files',
                    'message' => 'No in-scope PHP files were successfully parsed from the target directory.',
                ],
            ], $pretty);

            return self::EXIT_EXTRACTION_FAILED;
        }

        $result = $explorer->exploreExtractionResult($extraction, $query);

        $this->emitJson([
            'snapshot' => $snapshotPayload,
            'extraction' => $extractionSummary,
            'traversal' => $result->toArray(),
        ], $pretty);

        if ($result->limitsReport->explorationTruncated) {
            return self::EXIT_TRUNCATED;
        }

        if ($result->outcome === TraversalOutcome::InvalidInput) {
            foreach ($result->diagnostics as $diag) {
                if ($diag->code === 'missing_start_node' || $diag->code === 'missing_target_node') {
                    return self::EXIT_NODE_NOT_FOUND;
                }
            }

            return self::EXIT_INVALID_INPUT;
        }

        return self::SUCCESS;
    }

    private function requiredNonBlankArgument(string $name): string
    {
        $raw = $this->argument($name);
        if (! is_string($raw) || trim($raw) === '') {
            throw new InvalidArgumentException("Argument '{$name}' must be a non-empty string.");
        }

        return $raw;
    }

    private function optionalNonBlankOption(string $name): ?string
    {
        $raw = $this->option($name);
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw) || trim($raw) === '') {
            throw new InvalidArgumentException("Option --{$name} must be a non-empty string.");
        }

        return $raw;
    }

    private function stringOption(string $name, string $default): string
    {
        $val = $this->option($name);
        if ($val === null || $val === '') {
            return $default;
        }

        if (! is_string($val) || trim($val) === '') {
            throw new InvalidArgumentException("Option --{$name} must be a non-empty string.");
        }

        return $val;
    }

    private function parseMode(): TraversalMode
    {
        $raw = $this->option('mode');
        if (! is_string($raw) || trim($raw) === '') {
            throw new InvalidArgumentException('Option --mode must be a valid traversal mode.');
        }

        $mode = TraversalMode::tryFrom(trim($raw));
        if ($mode === null) {
            $allowed = implode(', ', array_map(static fn (TraversalMode $m): string => $m->value, TraversalMode::cases()));
            throw new InvalidArgumentException("Unsupported --mode '{$raw}'. Allowed values: {$allowed}.");
        }

        return $mode;
    }

    private function parseDirection(TraversalMode $mode): TraversalDirection
    {
        $raw = $this->option('direction');
        if ($raw === null || $raw === '') {
            return match ($mode) {
                TraversalMode::ForwardReachability, TraversalMode::ShortestPath => TraversalDirection::Forward,
                TraversalMode::BackwardReachability, TraversalMode::DirectNeighbors, TraversalMode::DepthBoundedSubgraph => TraversalDirection::Backward,
            };
        }

        if (trim($raw) === '') {
            throw new InvalidArgumentException('Option --direction must be one of: forward, backward, both.');
        }

        $direction = TraversalDirection::tryFrom(trim($raw));
        if ($direction === null) {
            throw new InvalidArgumentException("Unsupported --direction '{$raw}'. Allowed values: forward, backward, both.");
        }

        return $direction;
    }

    /**
     * @return non-empty-list<RelationType>
     */
    private function parseRelations(): array
    {
        $raw = $this->option('relation');
        if ($raw === []) {
            return [RelationType::Calls];
        }

        /** @var list<RelationType> $parsed */
        $parsed = [];
        foreach ($raw as $entry) {
            if (! is_string($entry) || trim($entry) === '') {
                throw new InvalidArgumentException('Option --relation must specify CALLS and/or CONTAINS.');
            }
            foreach (explode(',', $entry) as $token) {
                $normalized = strtoupper(trim($token));
                $parsed[] = match ($normalized) {
                    'CALLS' => RelationType::Calls,
                    'CONTAINS' => RelationType::Contains,
                    default => throw new InvalidArgumentException("Unsupported --relation '{$token}'. Allowed values: CALLS, CONTAINS."),
                };
            }
        }

        return $parsed;
    }

    /**
     * @return array{project_id: string, import_id: string, run_id: string, revision: string, root_path: string}
     */
    private static function snapshotToArray(SnapshotId $snapshot): array
    {
        return [
            'project_id' => $snapshot->projectId,
            'import_id' => $snapshot->importId,
            'run_id' => $snapshot->runId,
            'revision' => $snapshot->revision,
            'root_path' => $snapshot->rootPath,
        ];
    }

    private function nonNegativeIntOption(string $name, int $default): int
    {
        $val = $this->option($name);
        if ($val === null || $val === '') {
            return $default;
        }

        if (is_int($val) && $val >= 0) {
            return $val;
        }

        if (is_string($val) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $val) === 1) {
            return (int) $val;
        }

        throw new InvalidArgumentException("Option --{$name} must be a non-negative integer.");
    }

    private function positiveIntOption(string $name, int $default): int
    {
        $val = $this->option($name);
        if ($val === null || $val === '') {
            return $default;
        }

        if (is_int($val) && $val >= 1) {
            return $val;
        }

        if (is_string($val) && preg_match('/\A[1-9][0-9]*\z/', $val) === 1) {
            return (int) $val;
        }

        throw new InvalidArgumentException("Option --{$name} must be a positive integer.");
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function emitJson(array $payload, bool $pretty): void
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        $this->output->writeln(json_encode($payload, $flags), OutputInterface::OUTPUT_RAW);
    }
}
