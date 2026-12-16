<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Console\Commands\G8ImpactCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * End-to-end Artisan CLI verification for `php artisan g8:impact` (Issue #65 / G8-W2).
 */
final class G8ImpactCommandTest extends TestCase
{
    private const NS = 'Sample\\ReservationApp';

    private string $tmpRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'g8-impact-cmd-test-'.bin2hex(random_bytes(6));
        mkdir($this->tmpRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmpRoot);
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: int, 3: int}>
     */
    public static function c4VariantsProvider(): array
    {
        // [variant, errors->minutes line, price->minutes line, total unresolved refs]
        return [
            'marked' => ['marked', 35, 15, 11],
            'unmarked' => ['unmarked', 31, 14, 11],
            'fixed' => ['fixed', 31, 14, 9],
            'refactored' => ['refactored', 38, 17, 11],
        ];
    }

    public function test_default_invocation_on_c4_marked_returns_expected_backward_calls_impact_and_is_deterministic(): void
    {
        $args = [
            'node' => 'method:'.self::NS.'\\Reservation::minutes',
        ];

        $exit1 = Artisan::call('g8:impact', $args);
        $raw1 = Artisan::output();

        $exit2 = Artisan::call('g8:impact', $args);
        $raw2 = Artisan::output();

        self::assertSame(G8ImpactCommand::SUCCESS, $exit1);
        self::assertSame(G8ImpactCommand::SUCCESS, $exit2);
        self::assertSame($raw1, $raw2);

        $decoded = json_decode($raw1, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('sample-reservation-app', $decoded['snapshot']['project_id']);
        self::assertSame('samples/reservation-app/marked', $decoded['snapshot']['root_path']);
        self::assertSame(4, $decoded['extraction']['parsed_file_count']);
        self::assertSame(0, $decoded['extraction']['failed_file_count']);
        self::assertSame(3, $decoded['extraction']['excluded_file_count']);
        self::assertFalse($decoded['extraction']['truncated']);
        self::assertSame('partial', $decoded['extraction']['coverage_verdict']);
        self::assertFalse($decoded['extraction']['manifest_authenticity_verified']);

        $traversal = $decoded['traversal'];
        self::assertSame('backward_reachability', $traversal['query']['mode']);
        self::assertSame('backward', $traversal['query']['direction']);
        self::assertSame(['Calls'], $traversal['query']['allowed_relation_types']);
        self::assertSame('found', $traversal['outcome']);
        self::assertTrue($traversal['assurance']['level_a_input_graph_integrity_passed']);
        self::assertTrue($traversal['assurance']['backward_calls_included']);
        self::assertFalse($traversal['assurance']['level_d_real_code_relation_completeness_proven']);
        self::assertSame(
            [
                'method:'.self::NS.'\\Reservation::minutes',
                'method:'.self::NS.'\\PriceCalculator::price',
                'method:'.self::NS.'\\ReservationRules::errors',
            ],
            $traversal['reachable_node_ids'],
        );
        self::assertSame(11, $traversal['uncertainty']['total_unresolved_reference_count']);
    }

    #[DataProvider('c4VariantsProvider')]
    public function test_c4_all_four_variants_match_expected_call_sites_and_impact_scope(
        string $variant,
        int $expectedErrorsLine,
        int $expectedPriceLine,
        int $expectedUnresolvedCount,
    ): void {
        $exit = Artisan::call('g8:impact', [
            'node' => 'method:'.self::NS.'\\Reservation::minutes',
            'path' => "samples/reservation-app/{$variant}",
            '--revision' => "c4:{$variant}",
            '--pretty' => true,
        ]);

        self::assertSame(G8ImpactCommand::SUCCESS, $exit);

        $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("c4:{$variant}", $decoded['snapshot']['revision']);
        self::assertSame('found', $decoded['traversal']['outcome']);
        self::assertSame(
            [
                'method:'.self::NS.'\\Reservation::minutes',
                'method:'.self::NS.'\\PriceCalculator::price',
                'method:'.self::NS.'\\ReservationRules::errors',
            ],
            $decoded['traversal']['reachable_node_ids'],
        );
        self::assertSame($expectedUnresolvedCount, $decoded['traversal']['uncertainty']['total_unresolved_reference_count']);

        $linesBySource = [];
        foreach ($decoded['traversal']['subgraph']['edges'] as $edge) {
            $linesBySource[$edge['source']] = $edge['site']['start_line'] ?? null;
        }
        self::assertSame($expectedErrorsLine, $linesBySource['method:'.self::NS.'\\ReservationRules::errors'] ?? null);
        self::assertSame($expectedPriceLine, $linesBySource['method:'.self::NS.'\\PriceCalculator::price'] ?? null);
    }

    public function test_contains_and_calls_relations_remain_strictly_separated_unless_explicitly_combined(): void
    {
        // 1. Forward CONTAINS from file -> class -> methods only
        $exitFwdContains = Artisan::call('g8:impact', [
            'node' => 'file:app/Reservation.php',
            '--mode' => 'forward_reachability',
            '--relation' => ['CONTAINS'],
        ]);
        self::assertSame(G8ImpactCommand::SUCCESS, $exitFwdContains);
        $fwdContains = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['Contains'], $fwdContains['traversal']['query']['allowed_relation_types']);
        self::assertSame('forward', $fwdContains['traversal']['query']['direction']);
        self::assertFalse($fwdContains['traversal']['assurance']['backward_calls_included']);
        self::assertSame(
            [
                'file:app/Reservation.php',
                'class:'.self::NS.'\\Reservation',
                'method:'.self::NS.'\\Reservation::__construct',
                'method:'.self::NS.'\\Reservation::minutes',
            ],
            $fwdContains['traversal']['reachable_node_ids'],
        );

        // 2. Backward CONTAINS from method -> owning class & file only (never CALLS callers)
        $exitBwdContains = Artisan::call('g8:impact', [
            'node' => 'method:'.self::NS.'\\Reservation::minutes',
            '--mode' => 'backward_reachability',
            '--relation' => ['CONTAINS'],
        ]);
        self::assertSame(G8ImpactCommand::SUCCESS, $exitBwdContains);
        $bwdContains = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            [
                'method:'.self::NS.'\\Reservation::minutes',
                'class:'.self::NS.'\\Reservation',
                'file:app/Reservation.php',
            ],
            $bwdContains['traversal']['reachable_node_ids'],
        );

        // 3. Explicit CALLS + CONTAINS direct neighbors in both directions (comma-separated)
        $exitCombined = Artisan::call('g8:impact', [
            'node' => 'method:'.self::NS.'\\Reservation::minutes',
            '--mode' => 'direct_neighbors',
            '--direction' => 'both',
            '--relation' => ['CALLS,CONTAINS'],
        ]);
        self::assertSame(G8ImpactCommand::SUCCESS, $exitCombined);
        $combined = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['Calls', 'Contains'], $combined['traversal']['query']['allowed_relation_types']);
        self::assertSame(
            [
                'class:'.self::NS.'\\Reservation',
                'method:'.self::NS.'\\PriceCalculator::price',
                'method:'.self::NS.'\\ReservationRules::errors',
            ],
            $combined['traversal']['reachable_node_ids'],
        );
    }

    public function test_refactored_two_hop_shortest_path_and_depth_truncation_exit_codes(): void
    {
        $fee = 'method:'.self::NS.'\\CancellationPolicy::fee';
        $canCancel = 'method:'.self::NS.'\\CancellationPolicy::canCancel';
        $deadline = 'method:'.self::NS.'\\CancellationPolicy::deadline';

        // Full 2-hop path succeeds with EXIT 0
        $exitFull = Artisan::call('g8:impact', [
            'node' => $fee,
            'path' => 'samples/reservation-app/refactored',
            '--mode' => 'shortest_path',
            '--target' => $deadline,
            '--relation' => ['CALLS'],
        ]);
        self::assertSame(G8ImpactCommand::SUCCESS, $exitFull);
        $full = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('found', $full['traversal']['outcome']);
        self::assertSame(2, $full['traversal']['observed_shortest_distance']);
        self::assertSame([$fee, $canCancel, $deadline], $full['traversal']['paths'][0]['node_ids']);

        // Truncated at max-depth=1 returns EXIT_TRUNCATED (3)
        $exitTrunc = Artisan::call('g8:impact', [
            'node' => $fee,
            'path' => 'samples/reservation-app/refactored',
            '--mode' => 'shortest_path',
            '--target' => $deadline,
            '--relation' => ['CALLS'],
            '--max-depth' => '1',
        ]);
        self::assertSame(G8ImpactCommand::EXIT_TRUNCATED, $exitTrunc);
        $trunc = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('truncated_by_limits', $trunc['traversal']['outcome']);
        self::assertTrue($trunc['traversal']['limits']['truncated_by_depth']);
        self::assertFalse($trunc['traversal']['assurance']['level_c_traversal_completed_within_declared_contract']);

        // depth_bounded_subgraph with max-depth=1 completes cleanly with EXIT 0
        $exitSub = Artisan::call('g8:impact', [
            'node' => $fee,
            'path' => 'samples/reservation-app/refactored',
            '--mode' => 'depth_bounded_subgraph',
            '--direction' => 'forward',
            '--relation' => ['CALLS'],
            '--max-depth' => '1',
        ]);
        self::assertSame(G8ImpactCommand::SUCCESS, $exitSub);
        $sub = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([$fee, $canCancel], $sub['traversal']['reachable_node_ids']);
    }

    public function test_partial_source_undetermined_vs_complete_graph_not_found_and_cycle_termination(): void
    {
        // Partial C4 graph: forward CALLS from Reservation::minutes -> undetermined_due_to_partial_source (EXIT 0)
        $exitUndet = Artisan::call('g8:impact', [
            'node' => 'method:'.self::NS.'\\Reservation::minutes',
            '--mode' => 'direct_neighbors',
            '--direction' => 'forward',
            '--relation' => ['CALLS'],
        ]);
        self::assertSame(G8ImpactCommand::SUCCESS, $exitUndet);
        $undet = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('undetermined_due_to_partial_source', $undet['traversal']['outcome']);
        self::assertSame([], $undet['traversal']['reachable_node_ids']);

        // Complete synthetic graph with cycle + disconnected node + side-effect guard
        $cleanDir = $this->tmpRoot.DIRECTORY_SEPARATOR.'clean-cycle';
        mkdir($cleanDir, 0777, true);
        $markerFile = $this->tmpRoot.DIRECTORY_SEPARATOR.'must-not-run.marker';
        file_put_contents(
            $cleanDir.DIRECTORY_SEPARATOR.'Cycle.php',
            "<?php\nfunction alpha(): void { beta(); alpha(); }\nfunction beta(): void { alpha(); }\nfunction isolated(): void {}\n",
        );

        // Cycle terminates cleanly and returns both alpha and beta
        $exitCycle = Artisan::call('g8:impact', [
            'node' => 'function:alpha',
            'path' => 'clean-cycle',
            '--root' => $this->tmpRoot,
            '--mode' => 'backward_reachability',
            '--relation' => ['CALLS'],
        ]);
        self::assertSame(G8ImpactCommand::SUCCESS, $exitCycle);
        $cycle = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('found', $cycle['traversal']['outcome']);
        self::assertSame(['function:alpha', 'function:beta'], $cycle['traversal']['reachable_node_ids']);

        // Disconnected shortest_path on complete graph -> not_found_in_observed_graph (EXIT 0)
        $exitNotFound = Artisan::call('g8:impact', [
            'node' => 'function:alpha',
            'path' => 'clean-cycle',
            '--root' => $this->tmpRoot,
            '--mode' => 'shortest_path',
            '--target' => 'function:isolated',
            '--relation' => ['CALLS'],
        ]);
        self::assertSame(G8ImpactCommand::SUCCESS, $exitNotFound);
        $notFound = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('not_found_in_observed_graph', $notFound['traversal']['outcome']);
        self::assertSame([], $notFound['traversal']['paths']);

        // Side-effect PHP is never executed
        $sideEffectDir = $this->tmpRoot.DIRECTORY_SEPARATOR.'no-exec';
        mkdir($sideEffectDir, 0777, true);
        file_put_contents(
            $sideEffectDir.DIRECTORY_SEPARATOR.'Danger.php',
            "<?php\nfile_put_contents(".var_export($markerFile, true).", 'pwned');\nfunction f(): void {}\n",
        );
        Artisan::call('g8:impact', [
            'node' => 'function:f',
            'path' => 'no-exec',
            '--root' => $this->tmpRoot,
        ]);
        self::assertFileDoesNotExist($markerFile);
    }

    public function test_non_existent_start_and_target_nodes_return_exit_node_not_found(): void
    {
        // Missing start node
        $exitStart = Artisan::call('g8:impact', [
            'node' => 'method:Sample\\ReservationApp\\NoSuchClass::nope',
        ]);
        self::assertSame(G8ImpactCommand::EXIT_NODE_NOT_FOUND, $exitStart);
        $startOut = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('invalid_input', $startOut['traversal']['outcome']);
        self::assertSame('missing_start_node', $startOut['traversal']['diagnostics'][0]['code']);
        self::assertSame([], $startOut['traversal']['reachable_node_ids']);

        // Missing target node (CancellationPolicy::deadline does not exist in `marked`)
        $exitTarget = Artisan::call('g8:impact', [
            'node' => 'method:'.self::NS.'\\CancellationPolicy::fee',
            'path' => 'samples/reservation-app/marked',
            '--mode' => 'shortest_path',
            '--target' => 'method:'.self::NS.'\\CancellationPolicy::deadline',
        ]);
        self::assertSame(G8ImpactCommand::EXIT_NODE_NOT_FOUND, $exitTarget);
        $targetOut = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('invalid_input', $targetOut['traversal']['outcome']);
        self::assertSame('missing_target_node', $targetOut['traversal']['diagnostics'][0]['code']);
    }

    public function test_invalid_arguments_path_traversal_and_extraction_failures_return_explicit_error_codes(): void
    {
        $invalidCases = [
            'blank_node' => ['node' => '   '],
            'path_traversal' => ['node' => 'file:a.php', 'path' => '../compose.yaml'],
            'absolute_path' => ['node' => 'file:a.php', 'path' => '/etc/passwd'],
            'missing_dir' => ['node' => 'file:a.php', 'path' => 'samples/does-not-exist'],
            'bad_mode' => ['node' => 'file:app/Reservation.php', '--mode' => 'unknown_mode'],
            'bad_direction' => ['node' => 'file:app/Reservation.php', '--direction' => 'sideways'],
            'incompatible_direction' => ['node' => 'file:app/Reservation.php', '--mode' => 'backward_reachability', '--direction' => 'forward'],
            'bad_relation' => ['node' => 'file:app/Reservation.php', '--relation' => ['IMPORTS']],
            'empty_relation_token' => ['node' => 'file:app/Reservation.php', '--relation' => ['CALLS,']],
            'shortest_path_without_target' => ['node' => 'file:app/Reservation.php', '--mode' => 'shortest_path'],
            'non_shortest_path_with_target' => ['node' => 'file:app/Reservation.php', '--mode' => 'backward_reachability', '--target' => 'file:app/ReservationRules.php'],
            'negative_max_depth' => ['node' => 'file:app/Reservation.php', '--max-depth' => '-1'],
            'non_numeric_max_depth' => ['node' => 'file:app/Reservation.php', '--max-depth' => 'abc'],
            'zero_max_files' => ['node' => 'file:app/Reservation.php', '--max-files' => '0'],
            'zero_max_ms' => ['node' => 'file:app/Reservation.php', '--max-ms' => '0'],
        ];

        foreach ($invalidCases as $label => $args) {
            $exit = Artisan::call('g8:impact', $args);
            self::assertSame(G8ImpactCommand::EXIT_INVALID_INPUT, $exit, "Case '{$label}' should return EXIT_INVALID_INPUT");
            $out = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('invalid_input', $out['error']['code'], "Case '{$label}' should emit invalid_input error JSON");
        }

        // Non-PHP-only directory -> EXIT_EXTRACTION_FAILED (4)
        $nonPhpDir = $this->tmpRoot.DIRECTORY_SEPARATOR.'non-php-only';
        mkdir($nonPhpDir, 0777, true);
        file_put_contents($nonPhpDir.DIRECTORY_SEPARATOR.'schema.sql', "SELECT 1;\n");

        $exitNoPhp = Artisan::call('g8:impact', [
            'node' => 'file:schema.sql',
            'path' => 'non-php-only',
            '--root' => $this->tmpRoot,
        ]);
        self::assertSame(G8ImpactCommand::EXIT_EXTRACTION_FAILED, $exitNoPhp);
        $noPhpOut = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('no_in_scope_files', $noPhpOut['error']['code']);

        // Syntax-broken-only PHP directory -> EXIT_EXTRACTION_FAILED (4)
        $brokenDir = $this->tmpRoot.DIRECTORY_SEPARATOR.'broken-php';
        mkdir($brokenDir, 0777, true);
        file_put_contents($brokenDir.DIRECTORY_SEPARATOR.'Bad.php', "<?php\nclass { broken\n");

        $exitBroken = Artisan::call('g8:impact', [
            'node' => 'file:Bad.php',
            'path' => 'broken-php',
            '--root' => $this->tmpRoot,
        ]);
        self::assertSame(G8ImpactCommand::EXIT_EXTRACTION_FAILED, $exitBroken);

        // Zero boundary limit (--max-depth=0) is accepted (never rejected as invalid input) and reports truncation
        $exitZeroDepth = Artisan::call('g8:impact', [
            'node' => 'method:'.self::NS.'\\Reservation::minutes',
            '--max-depth' => '0',
        ]);
        self::assertSame(G8ImpactCommand::EXIT_TRUNCATED, $exitZeroDepth);
        $zeroDepthOut = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('truncated_by_limits', $zeroDepthOut['traversal']['outcome']);
        self::assertSame(0, $zeroDepthOut['traversal']['limits']['configured']['max_depth']);
    }

    public function test_pr119_start_alone_is_not_evidence_of_reachability(): void
    {
        $errors = 'method:'.self::NS.'\\ReservationRules::errors';
        $minutes = 'method:'.self::NS.'\\Reservation::minutes';
        foreach ([
            ['node' => $errors],
            ['node' => $errors, '--mode' => 'depth_bounded_subgraph'],
            ['node' => $minutes, '--mode' => 'forward_reachability'],
            ['node' => $errors, '--mode' => 'direct_neighbors'],
        ] as $args) {
            self::assertSame(0, Artisan::call('g8:impact', $args));
            $out = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('partial', $out['extraction']['coverage_verdict']);
            self::assertSame('undetermined_due_to_partial_source', $out['traversal']['outcome']);
            $direct = ($args['--mode'] ?? null) === 'direct_neighbors';
            self::assertSame($direct ? [] : [$args['node']], $out['traversal']['reachable_node_ids']);
        }

        // Projection can hide both callers without changing the outcome.
        self::assertSame(0, Artisan::call('g8:impact', ['node' => $minutes, '--max-results' => '1']));
        $result = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['traversal'];
        self::assertSame('found', $result['outcome']);
        self::assertSame([$minutes], $result['reachable_node_ids']);
        self::assertTrue($result['limits']['results_truncated']);
        self::assertSame(3, $result['limits']['total_matched_result_count']);
    }

    public function test_pr119_isolated_node_with_and_without_a_broken_caller(): void
    {
        $dir = $this->tmpRoot.'/isolated';
        mkdir($dir);
        file_put_contents($dir.'/Isolated.php', "<?php\nfunction isolated(): void {}\n");
        $args = ['node' => 'function:isolated', 'path' => 'isolated', '--root' => $this->tmpRoot];

        self::assertSame(0, Artisan::call('g8:impact', $args));
        $clean = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('declared_scope_covered', $clean['extraction']['coverage_verdict']);
        self::assertSame('not_found_in_observed_graph', $clean['traversal']['outcome']);

        file_put_contents($dir.'/Bad.php', "<?php\nfunction caller(){ isolated(); alpha(");
        self::assertSame(0, Artisan::call('g8:impact', $args));
        $broken = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('failed', $broken['extraction']['coverage_verdict']);
        self::assertSame('undetermined_due_to_partial_source', $broken['traversal']['outcome']);
        self::assertSame(['function:isolated'], $broken['traversal']['reachable_node_ids']);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function extractionCutsProvider(): array
    {
        $minutes = 'method:'.self::NS.'\\Reservation::minutes';

        return [
            'edges' => [['node' => $minutes, '--max-edges' => '1']],
            'files' => [['node' => $minutes, '--max-files' => '1']],
            'nodes' => [['node' => $minutes, '--max-nodes' => '1']],
            'bytes' => [['node' => $minutes, '--max-bytes' => '1']],
            'unread target' => [[
                'node' => 'file:app/CancellationPolicy.php',
                '--mode' => 'shortest_path',
                '--target' => $minutes,
                '--max-files' => '1',
            ]],
        ];
    }

    #[DataProvider('extractionCutsProvider')]
    public function test_pr119_extraction_cut_precedes_node_lookup(array $args): void
    {
        $exit = Artisan::call('g8:impact', $args);
        $out = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($out['extraction']['truncated']);
        self::assertSame(3, $exit);
        self::assertSame('extraction_truncated', $out['error']['code']);
        self::assertArrayNotHasKey('traversal', $out);
    }

    /** @return array<string, array{array<string, string>, int, int, bool, int, bool}> */
    public static function diamondLimitsProvider(): array
    {
        // Options, exit, paths returned, exploration cut, lower bound, output cut.
        return [
            'full' => [[], 0, 2, false, 2, false],
            'after first path' => [['--max-processed-edges' => '3'], 3, 1, true, 1, false],
            'before first path' => [['--max-processed-edges' => '2'], 3, 0, true, 0, false],
            'depth' => [['--max-depth' => '1'], 3, 0, true, 0, false],
            'nodes' => [['--max-visited-nodes' => '3'], 3, 0, true, 0, false],
            'projection only' => [['--max-results' => '1'], 0, 1, false, 2, true],
            'both' => [['--max-processed-edges' => '3', '--max-results' => '0'], 3, 0, true, 1, true],
        ];
    }

    #[DataProvider('diamondLimitsProvider')]
    public function test_pr119_shortest_path_counts_and_exit_status(
        array $options, int $exit, int $returned, bool $cut, int $lowerBound, bool $projected,
    ): void {
        $dir = $this->tmpRoot.'/diamond';
        mkdir($dir);
        file_put_contents($dir.'/Diamond.php', <<<'PHP'
        <?php
        function a(): void { b(); c(); }
        function b(): void { t(); }
        function c(): void { t(); }
        function t(): void {}
        PHP);

        $actual = Artisan::call('g8:impact', $options + [
            'node' => 'function:a', 'path' => 'diamond', '--root' => $this->tmpRoot,
            '--mode' => 'shortest_path', '--target' => 'function:t',
        ]);
        $result = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['traversal'];
        $limits = $result['limits'];
        self::assertCount($returned, $result['paths']);
        self::assertSame($lowerBound > 0 ? 'found' : 'truncated_by_limits', $result['outcome']);
        self::assertSame($lowerBound > 0 ? 2 : null, $result['observed_shortest_distance']);
        self::assertSame($cut, $limits['exploration_truncated']);
        self::assertSame(! $cut, $result['assurance']['level_c_traversal_completed_within_declared_contract']);
        self::assertSame($projected, $limits['results_truncated']);
        self::assertSame($lowerBound, $limits['matched_result_count_lower_bound']);
        self::assertSame(! $cut && ! $projected, $limits['total_count_exact']);
        self::assertSame($cut || $projected ? null : 2, $limits['total_matched_result_count']);
        self::assertSame($exit, $actual);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function selfLoopCases(): iterable
    {
        foreach (['declared_scope_covered', 'partial'] as $coverage) {
            $alone = $coverage === 'partial' ? 'undetermined_due_to_partial_source' : 'not_found_in_observed_graph';
            foreach ([
                'direct_neighbors' => 'found',
                'backward_reachability' => $alone,
                'forward_reachability' => $alone,
                'depth_bounded_subgraph' => $alone,
                'shortest_path' => 'found',
            ] as $mode => $outcome) {
                yield $coverage.' '.$mode => [$coverage, $mode, $outcome];
            }
        }
    }

    #[DataProvider('selfLoopCases')]
    public function test_g8_f2_self_loop_contract(string $coverage, string $mode, string $outcome): void
    {
        $dir = $this->tmpRoot.'/loop';
        mkdir($dir);
        $source = '<?php function a(){ a(); }';
        if ($coverage === 'partial') {
            $source .= ' function b(){ missing(); }';
        }
        file_put_contents($dir.'/Loop.php', $source);

        $node = 'function:a';
        $args = ['node' => $node, 'path' => 'loop', '--root' => $this->tmpRoot, '--mode' => $mode];
        if ($mode === 'shortest_path') {
            $args['--target'] = $node;
        }

        self::assertSame(0, Artisan::call('g8:impact', $args));
        $out = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($coverage, $out['extraction']['coverage_verdict']);
        $result = $out['traversal'];
        self::assertSame($outcome, $result['outcome']);
        self::assertFalse($result['limits']['exploration_truncated']);
        self::assertSame([$node], $result['reachable_node_ids']);
        $edges = $result['subgraph']['edges'];
        self::assertCount(1, $edges);
        self::assertSame('Calls', $edges[0]['type']);
        self::assertSame($node, $edges[0]['source']);
        self::assertSame($node, $edges[0]['target']);

        if ($mode === 'shortest_path') {
            self::assertSame(0, $result['observed_shortest_distance']);
            self::assertCount(1, $result['paths']);
            self::assertSame([$node], $result['paths'][0]['node_ids']);
            self::assertSame(0, $result['paths'][0]['hop_count']);
            self::assertSame([], $result['paths'][0]['steps']);
        }
    }
}
