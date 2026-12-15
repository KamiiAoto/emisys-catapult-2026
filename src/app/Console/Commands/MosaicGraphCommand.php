<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\SnapshotId;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Standalone CLI command to extract a typed PHP structure graph and coverage report
 * from an approved read-only source directory (G1-E01).
 *
 * Exit codes:
 * - 0: Extraction succeeded with >= 1 parsed PHP file, 0 parse failures, no truncation, and 0 DVB violations.
 * - 1: Invalid arguments or path escaping the allowed root directory.
 * - 2: One or more PHP files failed syntax parsing.
 * - 3: Safety limits reached (truncated extraction).
 * - 4: Zero in-scope PHP files found (out-of-scope / empty target directory).
 * - 5: DVB GraphScopeValidator reported contract violations.
 * - 6: `--strict-coverage` was enabled and declared-scope coverage was not achieved.
 */
final class MosaicGraphCommand extends Command
{
    public const EXIT_INVALID_INPUT = 1;

    public const EXIT_PARSE_FAILED = 2;

    public const EXIT_TRUNCATED = 3;

    public const EXIT_NO_IN_SCOPE_FILES = 4;

    public const EXIT_VALIDATION_VIOLATIONS = 5;

    public const EXIT_STRICT_COVERAGE_UNMET = 6;

    protected $signature = 'mosaic:graph
        {path : Relative path under the allowed source root (e.g. samples/reservation-app/marked)}
        {--root= : Allowed read-only base directory (defaults to Laravel base_path())}
        {--project=sample-reservation-app : Snapshot project identifier}
        {--import=cli-import : Snapshot import identifier}
        {--run=cli-run : Snapshot run identifier}
        {--revision=working-tree : Snapshot revision label}
        {--max-files=500 : Maximum number of source files to load}
        {--max-bytes=10485760 : Maximum total source bytes to load}
        {--max-nodes=10000 : Maximum number of graph nodes}
        {--max-edges=50000 : Maximum number of graph edges}
        {--strict-coverage : Return non-zero if declared-scope coverage is not fully established}
        {--pretty : Pretty-print JSON output}';

    protected $description = 'Extract a static PHP structure graph and coverage report from a read-only source directory (G1-E01)';

    public function handle(PhpProjectGraphExtractor $extractor): int
    {
        $rawPath = (string) $this->argument('path');
        if (trim($rawPath) === '') {
            $this->emitError('invalid_path', 'The path argument must be a non-empty relative path.');

            return self::EXIT_INVALID_INPUT;
        }

        $rootOpt = $this->option('root');
        $allowedRoot = is_string($rootOpt) && trim($rootOpt) !== '' ? $rootOpt : base_path();

        $projectId = $this->stringOption('project', 'sample-reservation-app');
        $importId = $this->stringOption('import', 'cli-import');
        $runId = $this->stringOption('run', 'cli-run');
        $revision = $this->stringOption('revision', 'working-tree');

        try {
            $limits = new ExtractionLimits(
                maxFiles: $this->positiveIntOption('max-files', 500),
                maxTotalBytes: $this->positiveIntOption('max-bytes', 10_485_760),
                maxNodes: $this->positiveIntOption('max-nodes', 10_000),
                maxEdges: $this->positiveIntOption('max-edges', 50_000),
            );

            $snapshot = new SnapshotId($projectId, $importId, $runId, $revision, $rawPath);
            $result = $extractor->extractFromDirectory($allowedRoot, $rawPath, $snapshot, $limits);
        } catch (InvalidArgumentException $e) {
            $this->emitError('invalid_input', $e->getMessage());

            return self::EXIT_INVALID_INPUT;
        }

        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        if ((bool) $this->option('pretty')) {
            $flags |= JSON_PRETTY_PRINT;
        }

        $this->line(json_encode($result->toArray(), $flags));

        if ($result->verificationReport->allViolations !== []) {
            return self::EXIT_VALIDATION_VIOLATIONS;
        }

        if ($result->failedFileCount() > 0) {
            return self::EXIT_PARSE_FAILED;
        }

        if ($result->truncated) {
            return self::EXIT_TRUNCATED;
        }

        if ($result->parsedFileCount() === 0) {
            return self::EXIT_NO_IN_SCOPE_FILES;
        }

        if ((bool) $this->option('strict-coverage') && ! $result->verificationReport->declaredScopeCoveragePassed) {
            return self::EXIT_STRICT_COVERAGE_UNMET;
        }

        return self::SUCCESS;
    }

    private function stringOption(string $name, string $default): string
    {
        $val = $this->option($name);

        return is_string($val) && trim($val) !== '' ? $val : $default;
    }

    private function positiveIntOption(string $name, int $default): int
    {
        $val = $this->option($name);
        if ($val === null || $val === '') {
            return $default;
        }

        if (is_int($val)) {
            return $val;
        }

        if (is_string($val) && preg_match('/\A[1-9][0-9]*\z/', $val) === 1) {
            return (int) $val;
        }

        throw new InvalidArgumentException("Option --{$name} must be a positive integer.");
    }

    private function emitError(string $code, string $message): void
    {
        $payload = [
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
        $this->line(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
