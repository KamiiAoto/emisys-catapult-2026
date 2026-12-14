<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\SampleGraphExtractor;
use App\MosaicCode\Graph\SnapshotId;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class G1ExtractionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/g1-test-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/app', 0700, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function extract(ExtractionLimits $limits = new ExtractionLimits): array
    {
        return (new SampleGraphExtractor)->extract($this->root, new SnapshotId('p', 'i', 'r', 's', '.'), $limits);
    }

    public function test_artisan_g0_four_revisions_are_deterministic(): void
    {
        foreach (['marked' => 35, 'unmarked' => 31, 'fixed' => 31, 'refactored' => 38] as $dir => $line) {
            $args = ['path' => 'samples/reservation-app/'.$dir];
            self::assertSame(0, Artisan::call('g1:graph', $args));
            $json = Artisan::output();
            Artisan::call('g1:graph', $args);
            self::assertSame($json, Artisan::output());
            $out = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::assertNull($out['snapshot']['manifest_sha256']);
            self::assertFalse($out['coverage']['manifest_authenticity_verified']);
            self::assertSame('partial', $out['coverage']['status']);
            self::assertCount(4, $out['coverage']['parsed_paths']);
            self::assertCount(3, $out['coverage']['unsupported']);
            self::assertSame([], $out['coverage']['violations']);
            $names = array_column($out['nodes'], 'name', 'id');
            $found = false;
            foreach ($out['edges'] as $edge) {
                self::assertSame('parser', $edge['origin']);
                self::assertSame('confirmed', $edge['status']);
                if (str_ends_with($names[$edge['source']], '::errors') && str_ends_with($names[$edge['target']], '::minutes')) {
                    self::assertSame('CALLS', $edge['type']);
                    self::assertSame($line, $edge['site']['line']);
                    $found = true;
                }
            }
            self::assertTrue($found);
        }
    }

    public function test_only_app_direct_php_without_execution_and_with_explicit_exclusions(): void
    {
        mkdir($this->root.'/app/sub');
        mkdir($this->root.'/vendor');
        foreach (['outside.php', 'app/sub/n.php', 'app/F.PHP', 'app/view.blade.php', 'vendor/V.php'] as $file) {
            file_put_contents($this->root.'/'.$file, '<?php class {');
        }
        $marker = $this->root.'/marker';
        file_put_contents($this->root.'/app/Test.php', '<?php file_put_contents('.var_export($marker, true).",'BAD');");
        $out = $this->extract();
        self::assertFileDoesNotExist($marker);
        self::assertSame(['app/Test.php'], $out['coverage']['parsed_paths']);
        self::assertSame(['app/view.blade.php'], array_column($out['coverage']['unsupported'], 'path'));
        self::assertSame(['app/F.PHP', 'app/sub/n.php', 'outside.php', 'vendor'], array_column($out['coverage']['excluded_paths'], 'path'));
        self::assertSame('partial', $out['coverage']['status']);
        self::assertCount(1, $out['coverage']['unresolved_references']);
        self::assertCount(1, $out['nodes']);
        self::assertCount(0, $out['edges']);
    }

    public function test_typed_keys_and_parallel_edges_include_same_line_ordinal(): void
    {
        file_put_contents($this->root.'/app/X@#->.php', '<?php function a(){ a(); b(); b(); } function b(){ a(); }');
        $out = $this->extract();
        self::assertSame('complete_for_declared_scope', $out['coverage']['status']);
        $names = array_column($out['nodes'], 'name', 'id');
        $pairs = [];
        $keys = [];
        foreach ($out['nodes'] as $node) {
            $tuple = [$node['type'], $node['path'], $node['name'], 1, 1];
            self::assertSame(hash('sha256', json_encode(['node', $tuple, 1], JSON_THROW_ON_ERROR)), $node['id']);
        }
        foreach ($out['edges'] as $edge) {
            $keys[] = $edge['id'];
            if ($edge['type'] === 'CALLS') {
                $pairs[] = $names[$edge['source']].$names[$edge['target']].$edge['site']['ordinal'];
                $tuple = ['CALLS', $edge['source'], $edge['target'], 'app/X@#->.php', 1, 1];
                self::assertSame(hash('sha256', json_encode(['edge', $tuple, $edge['site']['ordinal']], JSON_THROW_ON_ERROR)), $edge['id']);
            }
        }
        self::assertSame(['aa1', 'ab1', 'ab2', 'ba1'], $pairs);
        self::assertCount(6, array_unique($keys));
    }

    public function test_invalid_input_all_failed_and_verified_partial_are_distinct(): void
    {
        self::assertSame('failed', $this->extract()['coverage']['status']);
        foreach (['A' => '<?php class {', 'B' => "<?php // \xff", 'C' => ''] as $file => $bytes) {
            file_put_contents($this->root.'/app/'.$file.'.php', $bytes);
        }
        $out = $this->extract();
        self::assertSame('failed', $out['coverage']['status']);
        self::assertSame([], $out['nodes']);
        file_put_contents($this->root.'/app/D.php', '<?php class D{}');
        $out = $this->extract();
        self::assertSame('partial', $out['coverage']['status']);
        self::assertSame(['app/D.php'], $out['coverage']['parsed_paths']);
        self::assertCount(3, $out['coverage']['failed_paths']);
        self::assertCount(3, $out['coverage']['diagnostics']);
        self::assertFalse($out['coverage']['truncated']);
        self::assertSame(1, Artisan::call('g1:graph', ['path' => '../outside']));
        self::assertSame('failed', json_decode(Artisan::output(), true)['coverage']['status']);
        symlink('/etc/hosts', $this->root.'/app/link.php');
        self::assertSame('failed', $this->extract()['coverage']['status']);
    }

    public function test_caps_never_claim_complete(): void
    {
        file_put_contents($this->root.'/app/A.php', '<?php function a(){a();}');
        file_put_contents($this->root.'/app/B.php', '<?php class B{}');
        foreach ([new ExtractionLimits(maxFiles: 1), new ExtractionLimits(maxTotalBytes: 2),
            new ExtractionLimits(maxNodes: 1), new ExtractionLimits(maxEdges: 1)] as $limits) {
            $coverage = $this->extract($limits)['coverage'];
            self::assertTrue($coverage['truncated']);
            self::assertNotEmpty($coverage['diagnostics']);
            self::assertContains($coverage['status'], ['partial', 'failed']);
        }
        file_put_contents($this->root.'/app/B.php', '<?php '.str_repeat('1;', 20000));
        $out = $this->extract(new ExtractionLimits(maxMilliseconds: 1));
        self::assertSame(['extraction_time_limit'], $out['coverage']['diagnostics']);
        self::assertTrue($out['coverage']['truncated']);
        self::assertSame('failed', $out['coverage']['status']);
    }
}
