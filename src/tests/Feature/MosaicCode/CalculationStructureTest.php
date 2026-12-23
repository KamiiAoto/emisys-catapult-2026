<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\GraphReviewCandidate;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * PR-A スコープ: 計算構造（乗除・倍率・単位換算）の AST 抽出 → G7 参照照合 → A1 入力生成の検証。
 *
 * 1. C4 unmarked の PriceCalculator（$yenPerHour=1000, / 60）が通常取込み＋G7検証を通過し、
 *    既存の比較候補も維持される。
 * 2. C4 marked では Q-006（目印付き）と $yenPerHour（via行）の重複判定を維持する。
 * 3. A1 入力は auto_confirmed=false / external_ai_called=false で、仮置き自動作成や送信は行わない。
 *
 * ※ structural_features_json および /precedents による役割推定転用テストは PR-B で移植する。
 */
final class CalculationStructureTest extends TestCase
{
    use DatabaseMigrations;

    private function runFixtureImport(Project $project, User $member, string $sourceDir, string $sha): Import
    {
        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Processing,
        ]);

        $this->mock(GithubRepository::class, function ($mock) use ($sourceDir, $sha): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($sourceDir, $sha): array {
                $root = $dir.'/source';
                self::assertTrue(File::copyDirectory($sourceDir, $root));

                return ['root' => $root, 'commit_sha' => $sha];
            });
            $mock->shouldReceive('compare')->andReturn(null);
        });

        app()->call([new RunImport($import->id), 'handle']);

        return $import->refresh();
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array<string, mixed>|null
     */
    private function findCalc(array $candidates, string $file, string $operator, ?string $tokenContains = null, ?int $line = null): ?array
    {
        foreach ($candidates as $c) {
            if (($c['file'] ?? '') !== $file) {
                continue;
            }
            if ((string) ($c['operator'] ?? '') !== $operator) {
                continue;
            }
            if ($tokenContains !== null && ! str_contains((string) ($c['token'] ?? ''), $tokenContains)) {
                continue;
            }
            if ($line !== null && (int) ($c['start_line'] ?? 0) !== $line) {
                continue;
            }

            return $c;
        }

        return null;
    }

    public function test_c4_price_calculator_extraction_g7_a1_and_marked_q006_overlap(): void
    {
        $unmarked = base_path('samples/reservation-app/unmarked');
        $marked = base_path('samples/reservation-app/marked');
        if (! is_dir($unmarked) || ! is_dir($marked)) {
            $this->markTestSkipped('C4 fixture missing.');
        }

        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        // --- 1. C4 unmarked ---
        $this->runFixtureImport($project, $member, $unmarked, str_repeat('u', 40));
        $map = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        self::assertSame('succeeded', $map['analysis_status']);
        self::assertFalse($map['source_parsed_on_read']);

        $rate = $this->findCalc($map['candidates'], 'app/PriceCalculator.php', '*', 'yenPerHour');
        $conv60 = $this->findCalc($map['candidates'], 'app/PriceCalculator.php', '/', '60');
        self::assertNotNull($rate, 'Expected calc_var_hop for $yenPerHour');
        self::assertNotNull($conv60, 'Expected calc_literal for / 60');

        self::assertSame('calc_var_hop', $rate['match_kind']);
        self::assertSame('1000', $rate['origin_info']['value']);
        self::assertTrue($rate['g7_verified']);
        self::assertSame('candidate', $rate['g7_outcome']);
        self::assertTrue($rate['counts_as_new']);
        self::assertFalse($rate['confirmed_kari']);

        self::assertSame('calc_literal', $conv60['match_kind']);
        self::assertSame('60', $conv60['origin_info']['value']);
        self::assertTrue($conv60['g7_verified']);
        self::assertTrue($conv60['counts_as_new']);

        // Existing comparison candidates remain intact!
        $openHour = null;
        foreach ($map['candidates'] as $c) {
            if (($c['token'] ?? '') === 'self::OPEN_HOUR' && ($c['operator'] ?? '') === '<') {
                $openHour = $c;
                break;
            }
        }
        self::assertNotNull($openHour);

        // A1 input works seamlessly without auto-confirming or calling external AI
        $a1 = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map/candidates/{$rate['db_id']}/a1-input")
            ->assertOk()
            ->json('data');
        self::assertFalse($a1['auto_confirmed']);
        self::assertFalse($a1['external_ai_called']);
        self::assertSame('1000', $a1['current_implementation']['origin_value']);
        self::assertSame('no_match', $a1['reference_precedents']['status']);
        self::assertSame(0, Kari::query()->where('project_id', $project->id)->count());

        // --- 2. C4 marked (Q-006 on $yenPerHour = 1000; stays intact & overlaps via line) ---
        $markedProject = Project::factory()->create(['created_by' => $member->id]);
        $markedProject->members()->attach($member->id);
        $this->runFixtureImport($markedProject, $member, $marked, str_repeat('m', 40));

        Kari::query()->where('project_id', $markedProject->id)->where('code', 'Q-006')->firstOrFail();

        $markedMap = $this->actingAs($member)->getJson("/api/projects/{$markedProject->id}/structure-map")->assertOk()->json('data');
        // Unchanged G7 classifies `$yenPerHour` (via line 13) as `review_existing_overlap` against Q-006!
        self::assertNull($this->findCalc($markedMap['candidates'], 'app/PriceCalculator.php', '*', 'yenPerHour'));
        $markedRateRow = GraphReviewCandidate::query()
            ->where('graph_run_id', $markedMap['snapshot']['graph_run_id'])
            ->where('file_path', 'app/PriceCalculator.php')
            ->where('match_kind', 'calc_var_hop')
            ->where('origin_symbol', '$yenPerHour')
            ->firstOrFail();
        self::assertFalse($markedRateRow->g7_verified);
        self::assertSame('review_existing_overlap', $markedRateRow->g7_outcome);
        self::assertSame('Q-006', $markedRateRow->overlaps_kari_code);
        self::assertSame('same_via_line_kari_overlap', $markedRateRow->overlap_reason);
        self::assertFalse($markedRateRow->counts_as_new);
        self::assertNotNull($this->findCalc($markedMap['candidates'], 'app/PriceCalculator.php', '/', '60'));
    }
}
