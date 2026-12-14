<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\SampleGraphExtractor;
use App\MosaicCode\Graph\SnapshotId;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Output\OutputInterface;

final class G1GraphCommand extends Command
{
    protected $signature = 'g1:graph {path=samples/reservation-app/marked}
        {--root=} {--max-files=500} {--max-bytes=10485760} {--max-nodes=10000}
        {--max-edges=50000} {--max-ms=30000} {--pretty}';

    protected $description = 'サンプル直下の app/*.php を静的解析し G0 JSON を出力する（DB 書込みなし）';

    public function handle(SampleGraphExtractor $extractor): int
    {
        try {
            $path = (string) $this->argument('path');
            $snapshot = new SnapshotId('sample-reservation-app', 'sample', 'cli', $path, $path);
            $limits = new ExtractionLimits($this->limit('max-files'), $this->limit('max-bytes'),
                $this->limit('max-nodes'), $this->limit('max-edges'), $this->limit('max-ms'));
            $output = $extractor->extract((string) ($this->option('root') ?? base_path()), $snapshot, $limits);
        } catch (InvalidArgumentException $e) {
            $output = SampleGraphExtractor::failure($e->getMessage());
        }
        $this->output->writeln(json_encode($output, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES |
            JSON_UNESCAPED_UNICODE | ($this->option('pretty') ? JSON_PRETTY_PRINT : 0)), OutputInterface::OUTPUT_RAW);

        return $output['coverage']['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }

    private function limit(string $key): int
    {
        $value = filter_var($this->option($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false) {
            throw new InvalidArgumentException("Invalid limit --{$key}");
        }

        return $value;
    }
}
