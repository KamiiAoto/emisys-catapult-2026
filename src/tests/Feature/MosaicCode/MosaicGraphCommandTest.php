<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Console\Commands\MosaicGraphCommand;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class MosaicGraphCommandTest extends TestCase
{
    public function test_mosaic_graph_command_extracts_c4_marked_json_with_expected_nodes_edges_and_coverage(): void
    {
        $exitCode = Artisan::call('mosaic:graph', [
            'path' => 'samples/reservation-app/marked',
            '--revision' => '53eb9cc8:marked',
        ]);

        self::assertSame(MosaicGraphCommand::SUCCESS, $exitCode);

        $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('sample-reservation-app', $decoded['snapshot']['project_id']);
        self::assertSame('53eb9cc8:marked', $decoded['snapshot']['revision']);
        self::assertSame(14, $decoded['summary']['node_count']);
        self::assertSame(10, $decoded['summary']['edge_counts_by_type']['CONTAINS']);
        self::assertSame(3, $decoded['summary']['edge_counts_by_type']['CALLS']);
        self::assertSame(4, $decoded['summary']['parsed_file_count']);
        self::assertSame(3, $decoded['summary']['excluded_file_count']);
        self::assertSame(11, $decoded['summary']['unresolved_reference_count']);
        self::assertSame('partial', $decoded['coverage']['verdict']);
        self::assertTrue($decoded['coverage']['reference_integrity_passed']);
        self::assertFalse($decoded['coverage']['real_code_extraction_completeness_proven']);
        self::assertFalse($decoded['coverage']['manifest_authenticity_verified']);
    }

    public function test_mosaic_graph_command_rejects_path_traversal_and_missing_directories(): void
    {
        $traversalExit = Artisan::call('mosaic:graph', [
            'path' => '../compose.yaml',
        ]);
        self::assertSame(MosaicGraphCommand::EXIT_INVALID_INPUT, $traversalExit);

        $absExit = Artisan::call('mosaic:graph', [
            'path' => '/etc/passwd',
        ]);
        self::assertSame(MosaicGraphCommand::EXIT_INVALID_INPUT, $absExit);

        $missingExit = Artisan::call('mosaic:graph', [
            'path' => 'samples/does-not-exist',
        ]);
        self::assertSame(MosaicGraphCommand::EXIT_INVALID_INPUT, $missingExit);
    }

    public function test_mosaic_graph_command_distinguishes_parse_failure_truncation_out_of_scope_only_and_never_executes_php(): void
    {
        $tmpRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mosaic-graph-cmd-test-'.bin2hex(random_bytes(6));
        $markerFile = $tmpRoot.DIRECTORY_SEPARATOR.'pwned.marker';

        mkdir($tmpRoot.DIRECTORY_SEPARATOR.'bad-php', 0777, true);
        mkdir($tmpRoot.DIRECTORY_SEPARATOR.'non-php-only', 0777, true);
        mkdir($tmpRoot.DIRECTORY_SEPARATOR.'clean-php', 0777, true);
        mkdir($tmpRoot.DIRECTORY_SEPARATOR.'no-exec-php', 0777, true);

        try {
            file_put_contents($tmpRoot.DIRECTORY_SEPARATOR.'bad-php'.DIRECTORY_SEPARATOR.'Broken.php', "<?php\nclass { broken\n");
            file_put_contents($tmpRoot.DIRECTORY_SEPARATOR.'non-php-only'.DIRECTORY_SEPARATOR.'schema.sql', "SELECT 1;\n");
            file_put_contents($tmpRoot.DIRECTORY_SEPARATOR.'clean-php'.DIRECTORY_SEPARATOR.'Ok.php', "<?php\nclass Ok { public function a(): void { \$this->b(); } public function b(): void {} }\n");
            file_put_contents(
                $tmpRoot.DIRECTORY_SEPARATOR.'no-exec-php'.DIRECTORY_SEPARATOR.'SideEffect.php',
                "<?php\nfile_put_contents(".var_export($markerFile, true).", 'executed');\n",
            );

            // 1. Parse failure -> non-zero EXIT_PARSE_FAILED (2)
            $parseExit = Artisan::call('mosaic:graph', ['path' => 'bad-php', '--root' => $tmpRoot]);
            self::assertSame(MosaicGraphCommand::EXIT_PARSE_FAILED, $parseExit);

            // 2. Out-of-scope-only directory -> non-zero EXIT_NO_IN_SCOPE_FILES (4)
            $outOfScopeExit = Artisan::call('mosaic:graph', ['path' => 'non-php-only', '--root' => $tmpRoot]);
            self::assertSame(MosaicGraphCommand::EXIT_NO_IN_SCOPE_FILES, $outOfScopeExit);

            // 3. Limit hit -> non-zero EXIT_TRUNCATED (3)
            $truncExit = Artisan::call('mosaic:graph', [
                'path' => 'samples/reservation-app/marked',
                '--max-files' => '1',
            ]);
            self::assertSame(MosaicGraphCommand::EXIT_TRUNCATED, $truncExit);

            // 4. --strict-coverage fails on C4 (unresolved builtins) but passes on clean-php!
            $strictC4Exit = Artisan::call('mosaic:graph', [
                'path' => 'samples/reservation-app/marked',
                '--strict-coverage' => true,
            ]);
            self::assertSame(MosaicGraphCommand::EXIT_STRICT_COVERAGE_UNMET, $strictC4Exit);

            $strictCleanExit = Artisan::call('mosaic:graph', [
                'path' => 'clean-php',
                '--root' => $tmpRoot,
                '--strict-coverage' => true,
            ]);
            self::assertSame(MosaicGraphCommand::SUCCESS, $strictCleanExit);

            // 5. Input PHP is NEVER executed!
            Artisan::call('mosaic:graph', ['path' => 'no-exec-php', '--root' => $tmpRoot]);
            self::assertFileDoesNotExist($markerFile);
        } finally {
            foreach (['bad-php/Broken.php', 'non-php-only/schema.sql', 'clean-php/Ok.php', 'no-exec-php/SideEffect.php', 'pwned.marker'] as $f) {
                $p = $tmpRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $f);
                if (file_exists($p)) {
                    unlink($p);
                }
            }
            foreach (['bad-php', 'non-php-only', 'clean-php', 'no-exec-php'] as $d) {
                $p = $tmpRoot.DIRECTORY_SEPARATOR.$d;
                if (is_dir($p)) {
                    rmdir($p);
                }
            }
            if (is_dir($tmpRoot)) {
                rmdir($tmpRoot);
            }
        }
    }
}
