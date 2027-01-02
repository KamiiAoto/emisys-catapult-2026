<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ImportStatus;
use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\ReviewPrecedent;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 候補 ID 付き 4 経路の過大 ID による 500 防止の回帰テスト（#310）。
 */
final class CandidateRouteIdValidationTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * 整数や浮動小数点に変換せず、文字列のまま正の 10 進数に 1 を足す。
     */
    private function incrementDecimalString(string $digits): string
    {
        $chars = str_split($digits);
        $carry = 1;
        for ($i = count($chars) - 1; $i >= 0 && $carry > 0; $i--) {
            $sum = (int) $chars[$i] + $carry;
            if ($sum >= 10) {
                $chars[$i] = '0';
                $carry = 1;
            } else {
                $chars[$i] = (string) $sum;
                $carry = 0;
            }
        }
        if ($carry > 0) {
            array_unshift($chars, '1');
        }

        return implode('', $chars);
    }

    /**
     * @return array{member: User, outsider: User, project: Project, other_project: Project, candidate_id: int}
     */
    private function seedFixture(): array
    {
        $member = User::factory()->create();
        $outsider = User::factory()->create();

        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        $otherProject = Project::factory()->create(['created_by' => $outsider->id]);
        $otherProject->members()->attach($outsider->id);

        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Succeeded,
            'commit_sha' => str_repeat('a', 40),
        ]);

        $run = GraphRun::query()->create([
            'import_id' => $import->id,
            'extractor_version' => 'unified-test',
            'status' => 'succeeded',
            'candidate_scan_status' => 'completed',
            'coverage_status' => 'complete_for_declared_scope',
            'coverage_detail' => ['scope' => 'app/**/*.php'],
        ]);

        $candidateId = DB::table('graph_review_candidates')->insertGetId([
            'graph_run_id' => $run->id,
            'file_path' => 'app/Rules.php',
            'file_path_sha256' => hash('sha256', 'app/Rules.php'),
            'start_line' => 10,
            'end_line' => 10,
            'start_offset' => 100,
            'end_offset' => 120,
            'constant_name' => 'MAX_LIMIT',
            'origin_kind' => 'class_const',
            'origin_symbol' => 'self::MAX_LIMIT',
            'origin_value' => '10',
            'origin_status' => 'resolved_const',
            'match_kind' => 'direct',
            'operator' => '<',
            'side' => 'right',
            'snippet' => 'if ($n < self::MAX_LIMIT) {}',
            'comparison_expression' => 'if ($n < self::MAX_LIMIT) {}',
            'content_sha256' => hash('sha256', 'if ($n < self::MAX_LIMIT) {}'),
            'status' => 'candidate',
            'g7_verified' => true,
            'g7_outcome' => 'candidate',
            'counts_as_new' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'member' => $member,
            'outsider' => $outsider,
            'project' => $project,
            'other_project' => $otherProject,
            'candidate_id' => $candidateId,
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function candidateRoutes(int $projectId, string $candidateParam): array
    {
        $base = "/api/projects/{$projectId}/structure-map/candidates/{$candidateParam}";

        return [
            ['GET', "{$base}/a1-input", []],
            ['POST', "{$base}/adopt", ['description' => '採用テスト']],
            ['GET', "{$base}/precedents", []],
            ['POST', "{$base}/precedents", [
                'title' => '事例登録テスト',
                'candidate_disposition' => 'accepted_as_kari',
                'spec_decision_status' => 'undecided',
                'code_reflection_status' => 'not_reflected',
                'effective_evidence_types' => ['code'],
                'conditions_to_verify' => ['check'],
            ]],
        ];
    }

    private function assertNoSideEffects(int $candidateId): void
    {
        self::assertSame(0, Kari::query()->count());
        self::assertSame(0, ReviewPrecedent::query()->count());
        self::assertSame(0, DB::table('kari_locations')->count());
        self::assertSame(0, DB::table('kari_status_histories')->count());
        self::assertSame(0, DB::table('graph_kari_links')->count());

        $candidate = GraphReviewCandidate::query()->findOrFail($candidateId);
        self::assertNull($candidate->overlaps_kari_code);
        self::assertNull($candidate->overlap_reason);
        self::assertFalse((bool) $candidate->confirmed_kari);
        self::assertTrue((bool) $candidate->counts_as_new);
    }

    #[Test]
    public function 過大な候補idや非数値は4経路すべてで404となり別候補へ誤変換や保存副作用を起こさない(): void
    {
        $ctx = $this->seedFixture();
        $intMax = (string) PHP_INT_MAX;
        $intMaxPlusOne = $this->incrementDecimalString($intMax);
        $zeroPaddedOverMaxLength = str_repeat('0', strlen($intMax)).(string) $ctx['candidate_id'];

        $invalidIds = [
            '99999999999999999999',
            $intMaxPlusOne,
            $zeroPaddedOverMaxLength,
        ];

        foreach ($invalidIds as $candidateParam) {
            foreach ($this->candidateRoutes($ctx['project']->id, $candidateParam) as [$method, $uri, $payload]) {
                $this->actingAs($ctx['member'])
                    ->json($method, $uri, $payload)
                    ->assertNotFound();
            }
        }

        // 非数値は whereNumber('candidate') でルート不一致となる。
        // GET は Route::fallback で 404、POST は fallback が GET/HEAD 専用のため既存の 405 となる。
        foreach ($this->candidateRoutes($ctx['project']->id, 'abc') as [$method, $uri, $payload]) {
            $expectedStatus = $method === 'GET' ? 404 : 405;
            $this->actingAs($ctx['member'])
                ->json($method, $uri, $payload)
                ->assertStatus($expectedStatus);
        }

        $this->assertNoSideEffects($ctx['candidate_id']);
    }

    #[Test]
    public function 通常の存在しないidとphp_int_maxは既存どおり422となる(): void
    {
        $ctx = $this->seedFixture();
        $intMax = (string) PHP_INT_MAX;

        foreach (['999999999', $intMax] as $candidateParam) {
            foreach ($this->candidateRoutes($ctx['project']->id, $candidateParam) as [$method, $uri, $payload]) {
                $this->actingAs($ctx['member'])
                    ->json($method, $uri, $payload)
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors('candidate');
            }
        }

        $this->assertNoSideEffects($ctx['candidate_id']);
    }

    #[Test]
    public function 認証と案件権限と正常idの既存動作を維持する(): void
    {
        $ctx = $this->seedFixture();
        $validId = (string) $ctx['candidate_id'];
        $intMaxPlusOne = $this->incrementDecimalString((string) PHP_INT_MAX);

        // 未認証: 正常 ID・巨大 ID・PHP_INT_MAX+1 とも 401
        foreach ([$validId, '99999999999999999999', $intMaxPlusOne] as $candidateParam) {
            foreach ($this->candidateRoutes($ctx['project']->id, $candidateParam) as [$method, $uri, $payload]) {
                $this->json($method, $uri, $payload)->assertUnauthorized();
            }
        }

        // 非メンバー: 正常 ID は 403、巨大 ID・PHP_INT_MAX+1 は 404（500 にならない）
        foreach ($this->candidateRoutes($ctx['project']->id, $validId) as [$method, $uri, $payload]) {
            $this->actingAs($ctx['outsider'])
                ->json($method, $uri, $payload)
                ->assertForbidden();
        }
        foreach (['99999999999999999999', $intMaxPlusOne] as $candidateParam) {
            foreach ($this->candidateRoutes($ctx['project']->id, $candidateParam) as [$method, $uri, $payload]) {
                $this->actingAs($ctx['outsider'])
                    ->json($method, $uri, $payload)
                    ->assertNotFound();
            }
        }

        // 別案件メンバーから自案件の候補 ID を指定した場合は既存通り 422
        foreach ($this->candidateRoutes($ctx['other_project']->id, $validId) as [$method, $uri, $payload]) {
            $this->actingAs($ctx['outsider'])
                ->json($method, $uri, $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('candidate');
        }

        $this->assertNoSideEffects($ctx['candidate_id']);

        // 正常 ID（認証済みメンバー）: 4 経路とも既存どおり動作
        $routes = $this->candidateRoutes($ctx['project']->id, $validId);
        $this->actingAs($ctx['member'])->json($routes[0][0], $routes[0][1], $routes[0][2])->assertOk();
        $this->actingAs($ctx['member'])->json($routes[2][0], $routes[2][1], $routes[2][2])->assertOk();
        $this->actingAs($ctx['member'])->json($routes[3][0], $routes[3][1], $routes[3][2])->assertCreated();
        $this->actingAs($ctx['member'])->json($routes[1][0], $routes[1][1], $routes[1][2])->assertCreated();

        self::assertSame(1, ReviewPrecedent::query()->count());
        self::assertSame(1, Kari::query()->count());
    }
}
