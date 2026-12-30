<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\ImportEvidenceDocument;
use App\Services\ImportApplier;
use App\Services\ImportedGraphLinker;
use DomainException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class CandidatePublicationRaceTest extends TestCase
{
    use DatabaseMigrations;

    public static function schedules(): array
    {
        return ['same run lock' => ['lock'], 'new publication' => ['publish'], 'publication rollback' => ['rollback']];
    }

    public static function worker(): void
    {
        [$config,$id,$writer,$mode] = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        if (! app()->environment('testing') || $config['driver'] !== 'mysql') {
            throw new RuntimeException('Expected test MySQL');
        }
        config(['database.connections.peer' => $config]);
        DB::setDefaultConnection('peer');
        DB::statement('set session innodb_lock_wait_timeout=10');
        DB::beginTransaction();
        Import::query()->lockForUpdate()->findOrFail($id);
        $old = GraphRun::latestPublished($id) ?? throw new RuntimeException('Missing run');
        echo "ready\n";
        fflush(STDOUT);
        $deadline = microtime(true) + 6;
        $waiting = null;
        do {
            foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                $sql = (string) $row->Info;
                if ((int) $row->Id === $writer && str_contains($sql, '`imports`') && (str_ends_with($sql, 'for update') || str_starts_with($sql, 'update '))) {
                    $waiting = $sql;
                    break 2;
                }
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        if ($waiting === null) {
            throw new RuntimeException('No concurrent writer on imports');
        }
        echo str_ends_with($waiting, 'for update') ? "import lock\n" : "late update\n";
        if ($mode === 'lock') {
            // G6 と同じ順で同一 run を取得する。
            GraphRun::query()->lockForUpdate()->findOrFail($old->id);
        } else {
            $new = $old->replicate();
            $new->saveOrFail();
            Import::whereKey($id)->update(['declared_version' => 'v2', 'declared_scope' => 'new']);
            ImportEvidenceDocument::query()->insert([
                'import_id' => $id, 'path' => 'README.md', 'path_sha256' => hash('sha256', 'README.md'),
                'doc_kind' => 'readme', 'title' => 'new', 'content' => 'new', 'content_sha256' => hash('sha256', 'new'),
            ]);
        }
        if ($mode === 'rollback') {
            DB::rollBack();
        } else {
            DB::commit();
        }
        echo 'finished';
    }

    #[DataProvider('schedules')]
    public function test_mysql_candidate_race(string $mode): void
    {
        if (DB::getDriverName() !== 'mysql') {
            self::markTestSkipped('Requires two MySQL sessions');
        }
        $root = sys_get_temp_dir().'/candidate-race-'.uniqid();
        File::ensureDirectoryExists($root.'/app');
        File::ensureDirectoryExists($root.'/config');
        File::put($root.'/app/Rule.php', '<?php namespace Demo; class Rule {const LIMIT=125; function check($x){return $x > self::LIMIT;}}');
        File::put($root.'/config/app.php', "<?php return ['version'=>'v1','scope'=>'old'];");
        File::put($root.'/README.md', 'old');
        $import = Import::factory()->create(['status' => ImportStatus::Processing]);
        app(ImportApplier::class)->apply($import, $root);
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Tests\Feature\MosaicCode\CandidatePublicationRaceTest::worker();
            PHP;
        $input = [config('database.connections.'.DB::getDefaultConnection()), $import->id, DB::scalar('select connection_id()'), $mode];
        $child = new Process([PHP_BINARY, '-r', $code], base_path(), ['APP_ENV' => 'testing'], json_encode($input, JSON_THROW_ON_ERROR)."\n", 20);
        $linked = false;
        $reads = [];
        DB::listen(function (QueryExecuted $q) use (&$linked, &$reads, $child) {
            if (str_contains($q->sql, 'graph_kari_links') && str_contains($q->sql, 'exists')) {
                $linked = true;
            }
            if ($child->isStarted() && str_starts_with($q->sql, 'select')) {
                $reads[] = $q->sql;
            }
        });
        Event::listen(TransactionCommitted::class, static function () use (&$linked, $child) {
            if ($linked && ! $child->isStarted()) {
                $child->start();
                self::assertTrue($child->waitUntil(fn ($type, $data) => str_contains($data, "ready\n")), $child->getErrorOutput());
            }
        });
        try {
            $rejected = false;
            try {
                app(ImportedGraphLinker::class)->run($import->id, $root);
            } catch (DomainException $e) {
                self::assertSame('Import or graph is not published.', $e->getMessage());
                $rejected = true;
            }
            self::assertSame(0, $child->wait(), $child->getOutput().$child->getErrorOutput());
            $old = GraphRun::where('import_id', $import->id)->oldest('id')->firstOrFail();
            $published = $mode === 'publish';
            $doc = ImportEvidenceDocument::where('import_id', $import->id)->sole();
            self::assertSame($published ? ['v2', 'new', 'new', 0, 'not_analyzed'] : ['v1', 'old', 'old', 1, 'completed'],
                [$import->refresh()->declared_version, $import->declared_scope, $doc->content, $old->reviewCandidates()->count(), $old->candidate_scan_status]);
            self::assertSame($published, $rejected);
            self::assertSame($published, GraphRun::latestPublished($import->id)?->id !== $old->id);
            self::assertSame("ready\nimport lock\nfinished", $child->getOutput());
            foreach (['imports', 'graph_runs'] as $i => $table) {
                self::assertStringContainsString($table, $reads[$i]);
                self::assertStringEndsWith('for update', $reads[$i]);
            }
        } finally {
            $child->stop(1);
            File::deleteDirectory($root);
        }
    }
}
