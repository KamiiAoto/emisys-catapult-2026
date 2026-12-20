<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use App\Models\GraphRun;
use App\Models\Import;
use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\SampleGraphExtractor;
use LogicException;

/** Test imports only. No live import may be associated with an unverified folder. */
final readonly class SampleGraphWriter
{
    public function __construct(
        private SampleGraphExtractor $extractor = new SampleGraphExtractor,
        private GraphRunPublisher $publisher = new GraphRunPublisher,
    ) {}

    public function run(int $importId, string $root, string $path, ExtractionLimits $limits = new ExtractionLimits): GraphRun
    {
        if (! app()->environment('testing')) {
            throw new LogicException('Requires an isolated test database and no outer transaction.');
        }

        return $this->publisher->run($importId, fn (Import $import, GraphRun $run): array => $this->extractor->extract(
            $root, new SnapshotId((string) $import->project_id, (string) $importId, (string) $run->id, $import->commit_sha ?? 'sample', $path), $limits,
        ));
    }
}
