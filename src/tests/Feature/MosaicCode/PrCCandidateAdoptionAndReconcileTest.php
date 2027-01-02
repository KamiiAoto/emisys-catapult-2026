<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Jobs\RunImport;
use App\Models\GraphKariLink;
use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\User;
use App\MosaicCode\Candidate\ComparisonCandidate;
use App\MosaicCode\Precedents\StructuralContextAnalyzer;
use App\Services\AdoptionEvidence;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Concerns\UsesAnswerLink;
use Tests\TestCase;

/**
 * PR-C 単独検証（PR-D の質問生成器・デモ Seeder・外部 API なし）:
 * 1. 目印なし候補の明示採用（G7 検証・最新版の照合・由来区別・誤警告なし）
 * 2. 重複採用の冪等性（200）および古い取込み版の候補採用拒否（409 version_mismatch）
 * 3. 同一行の別候補（OPEN_HOUR / CLOSE_HOUR / 0）の独立性維持
 * 4. 採用 → 手書き質問 → ローカル送信 → 架空回答 → impact_guide（auto_code_modified=false）
 *    → コード修正 → 再取込み（重複登録なし・changed_matched・answered と fixed の独立管理）→ 反映確認（fixed）
 * 5. 再取込み時の複数一致（ambiguous_hold）および条件消失（not_found_hold）の明示保留
 */
final class PrCCandidateAdoptionAndReconcileTest extends TestCase
{
    use DatabaseMigrations, UsesAnswerLink;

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
    private function findCandidate(array $candidates, string $file, string $token, string $operator): ?array
    {
        foreach ($candidates as $c) {
            if (($c['file'] ?? '') === $file
                && (string) ($c['token'] ?? '') === $token
                && (string) ($c['operator'] ?? '') === $operator) {
                return $c;
            }
        }

        return null;
    }

    private function runLiteralFixtureImport(Project $project, User $member, string $file, string $source, string $sha): Import
    {
        $dir = sys_get_temp_dir().'/prc-literal-'.bin2hex(random_bytes(6));
        self::assertTrue(File::copyDirectory(base_path('samples/reservation-app/unmarked'), $dir));
        File::put($dir.'/'.$file, $source);

        try {
            return $this->runFixtureImport($project, $member, $dir, $sha);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function literalCandidate(
        Import $import,
        string $file,
        string $value,
        ?string $comparisonExpression = null,
        ?string $scope = null,
    ): GraphReviewCandidate {
        $run = GraphRun::latestPublished($import->id);
        self::assertNotNull($run);

        $query = GraphReviewCandidate::query()
            ->where('graph_run_id', $run->id)
            ->where('file_path', $file)
            ->where('match_kind', 'literal_direct')
            ->where('origin_value', $value);
        if ($comparisonExpression !== null) {
            $query->where('comparison_expression', $comparisonExpression);
        }
        if ($scope !== null) {
            $query->where('enclosing_scope', $scope);
        }

        return $query->sole();
    }

    private function classConstCandidate(
        Import $import,
        string $file,
        string $constantName,
        ?string $scope = null,
        string $matchKind = 'direct',
    ): GraphReviewCandidate {
        $run = GraphRun::latestPublished($import->id);
        self::assertNotNull($run);

        $query = GraphReviewCandidate::query()
            ->where('graph_run_id', $run->id)
            ->where('file_path', $file)
            ->where('match_kind', $matchKind)
            ->where('constant_name', $constantName);
        if ($scope !== null) {
            $query->where('enclosing_scope', $scope);
        }

        return $query->sole();
    }

    private function adoptCandidate(Project $project, GraphReviewCandidate $candidate, string $description): Kari
    {
        $response = $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate->id}/adopt", [
            'description' => $description,
        ])->assertCreated();

        return Kari::query()->findOrFail((int) $response->json('data.id'));
    }

    private function assertReconciledLiteralLink(
        Import $import,
        Kari $kari,
        string $file,
        string $nodeName = 'archive_allowed',
        string $nodeType = 'FUNCTION',
    ): void {
        $location = KariLocation::query()
            ->where('import_id', $import->id)
            ->where('kari_id', $kari->id)
            ->sole();
        $run = GraphRun::latestPublished($import->id);
        self::assertNotNull($run);
        $link = GraphKariLink::query()
            ->where('graph_run_id', $run->id)
            ->where('kari_location_id', $location->id)
            ->sole();

        self::assertSame($file, $location->file_path);
        self::assertSame('linked', $link->status);
        self::assertSame('candidate_adopted_reconciled', $link->basis);
        self::assertSame($nodeType, $link->node->type);
        self::assertSame($nodeName, $link->node->name);
        self::assertSame($file, $link->node->path);
    }

    #[DataProvider('unrelatedLiteralControlFlowEdits')]
    public function test_direct_literal_reconciliation_ignores_unrelated_sibling_edits(
        string $case,
        string $before,
        string $after,
        string $firstStatus,
    ): void {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $file = 'app/ThresholdPolicy.php';
        $import1 = $this->runLiteralFixtureImport($project, $member, $file, $before, str_repeat('6', 40));
        $oldCandidate = $this->literalCandidate($import1, $file, '14', '$days > 14', 'function:archive_allowed');

        $this->actingAs($member);
        $kari = $this->adoptCandidate($project, $oldCandidate, '対象条件の照合');
        $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$oldCandidate->id}/adopt", [
            'description' => '同一候補の再採用',
        ])->assertOk()->assertJsonPath('data.id', $kari->id);

        $import2 = $this->runLiteralFixtureImport($project, $member, $file, $after, str_repeat('7', 40));
        $kari = $kari->refresh();
        self::assertSame($firstStatus, $kari->reconcile_status, "{$case}: unchanged target condition should reconcile");
        self::assertSame('$days > 14', $this->literalCandidate($import2, $file, '14')->comparison_expression);
        self::assertReconciledLiteralLink($import2, $kari, $file);
        self::assertSame(
            $oldCandidate->id,
            $kari->source_candidate_id,
            "{$case}: original adoption evidence should remain unchanged",
        );

        $import3 = $this->runLiteralFixtureImport($project, $member, $file, $after, str_repeat('8', 40));
        $kari = $kari->refresh();
        self::assertSame('matched', $kari->reconcile_status, "{$case}: repeated import should remain matched");
        self::assertReconciledLiteralLink($import3, $kari, $file);
        self::assertSame($oldCandidate->id, $kari->source_candidate_id);
    }

    /** @return array<string, array{case: string, before: string, after: string, firstStatus: string}> */
    public static function unrelatedLiteralControlFlowEdits(): array
    {
        $base = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) {
        return false;
    }

    return true;
}
PHP;
        $withCalculation = <<<'PHP'
<?php
function archive_allowed(int $days, int $x): bool
{
    $seconds = $x / 86400;
    if ($days > 14) {
        return false;
    }

    return true;
}
PHP;
        $withSiblingIf = <<<'PHP'
<?php
function archive_allowed(int $days, int $other): bool
{
    if ($days > 14) {
        return false;
    }
    if ($other > 7) {
        return false;
    }

    return true;
}
PHP;

        return [
            'preceding_statement' => [
                'case' => 'preceding_statement',
                'before' => $base,
                'after' => str_replace('    if ($days > 14)', '    $z = 1;'."\n".'    if ($days > 14)', $base),
                'firstStatus' => 'changed_matched',
            ],
            'unrelated_calculation' => [
                'case' => 'unrelated_calculation',
                'before' => $withCalculation,
                'after' => str_replace('/ 86400', '/ 3600', $withCalculation),
                'firstStatus' => 'matched',
            ],
            'sibling_if_literal' => [
                'case' => 'sibling_if_literal',
                'before' => $withSiblingIf,
                'after' => str_replace('$other > 7', '$other > 9', $withSiblingIf),
                'firstStatus' => 'matched',
            ],
        ];
    }

    public function test_direct_literal_value_change_and_same_value_reimport_reconcile_by_saved_structure(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $file = 'app/ThresholdPolicy.php';
        $v1 = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) {
        return false;
    }

    return true;
}
PHP;
        $v2 = str_replace('$days > 14', '$days > 30', $v1);

        $import1 = $this->runLiteralFixtureImport($project, $member, $file, $v1, str_repeat('6', 40));
        $oldCandidate = $this->literalCandidate($import1, $file, '14');
        self::assertSame('$days > 14', $oldCandidate->comparison_expression);
        self::assertSame('function:archive_allowed', $oldCandidate->enclosing_scope);
        self::assertArrayHasKey('cond_in_if', $oldCandidate->structural_features_json ?? []);
        self::assertArrayHasKey('effect_guard_return', $oldCandidate->structural_features_json ?? []);
        self::assertMatchesRegularExpression('/^literal_guard_v3:[a-f0-9]{64}$/D', (string) $oldCandidate->literal_guard_fingerprint);

        $canonicalCandidate = new ComparisonCandidate(
            file: $oldCandidate->file_path,
            startOffset: $oldCandidate->start_offset,
            endOffset: $oldCandidate->end_offset,
            startLine: $oldCandidate->start_line,
            endLine: $oldCandidate->end_line,
            matchKind: $oldCandidate->match_kind,
            originKind: $oldCandidate->origin_kind,
            originSymbol: (string) $oldCandidate->origin_symbol,
            originValue: $oldCandidate->origin_value,
            originStatus: $oldCandidate->origin_status,
            originLocation: null,
            originContentSha256: $oldCandidate->origin_content_sha256,
            viaVariable: $oldCandidate->via_variable,
            viaLocation: null,
            operator: $oldCandidate->operator,
            side: $oldCandidate->side,
            comparisonExpression: $oldCandidate->comparison_expression,
            enclosingScope: $oldCandidate->enclosing_scope,
            snapshot: null,
            contentSha256: $oldCandidate->content_sha256,
            uncertaintyReason: $oldCandidate->uncertainty_reason ?? '',
            constantName: $oldCandidate->constant_name,
        );
        $expectedCanonicalForm = (new StructuralContextAnalyzer)->analyzeSource($v1, [$canonicalCandidate])[0]['canonical_form'];
        self::assertSame($expectedCanonicalForm, $oldCandidate->canonical_form);
        $apiCandidates = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map?import_id={$import1->id}")
            ->assertOk()->json('data.candidates');
        $apiCandidate = array_values(array_filter(
            $apiCandidates,
            static fn (array $candidate): bool => ($candidate['db_id'] ?? null) === $oldCandidate->id,
        ))[0] ?? null;
        self::assertIsArray($apiCandidate);
        self::assertSame($expectedCanonicalForm, $apiCandidate['canonical_form']);
        self::assertArrayNotHasKey('literal_guard_fingerprint', $apiCandidate);

        $this->actingAs($member);
        $kari = $this->adoptCandidate($project, $oldCandidate, '架空の日数条件');
        $adoptionEvidenceId = AdoptionEvidence::candidate($kari, $import1, GraphRun::latestPublished($import1->id))?->id;
        self::assertSame($oldCandidate->id, $adoptionEvidenceId);
        $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$oldCandidate->id}/adopt", [
            'description' => '同一候補の再採用',
        ])->assertOk()->assertJsonPath('data.id', $kari->id);
        self::assertSame(1, Kari::query()->where('project_id', $project->id)->count());

        $import2 = $this->runLiteralFixtureImport($project, $member, $file, $v2, str_repeat('7', 40));
        $kari = $kari->refresh();
        self::assertSame('changed_matched', $kari->reconcile_status);
        self::assertSame(1, KariLocation::query()->where('import_id', $import2->id)->where('kari_id', $kari->id)->count());
        $changedCandidate = $this->literalCandidate($import2, $file, '30');
        $reconcileEvidence = AdoptionEvidence::candidate($kari, $import2, GraphRun::latestPublished($import2->id));
        self::assertNotNull($reconcileEvidence);
        self::assertSame($changedCandidate->id, $reconcileEvidence->id);
        self::assertSame($oldCandidate->id, $kari->source_candidate_id);
        self::assertReconciledLiteralLink($import2, $kari, $file);

        $import3 = $this->runLiteralFixtureImport($project, $member, $file, $v2, str_repeat('8', 40));
        $kari = $kari->refresh();
        self::assertSame('matched', $kari->reconcile_status);
        self::assertSame(1, KariLocation::query()->where('import_id', $import3->id)->where('kari_id', $kari->id)->count());
        $sameValueCandidate = $this->literalCandidate($import3, $file, '30');
        self::assertSame(
            $sameValueCandidate->id,
            AdoptionEvidence::candidate($kari, $import3, GraphRun::latestPublished($import3->id))?->id,
        );
        self::assertSame($oldCandidate->id, $kari->source_candidate_id);
        self::assertReconciledLiteralLink($import3, $kari, $file);
    }

    public function test_class_constant_expression_change_and_unrelated_file_edit_reconcile_by_saved_expression(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $file = 'app/ThresholdPolicy.php';
        $makeSource = static fn (string $expression, string $note): string => <<<PHP
<?php
namespace Demo\\Storage;
final class StoragePolicy
{
    public const MAX_BYTES = {$expression};

    public function accepts(int \$bytes): bool
    {
        // {$note}
        return \$bytes <= self::MAX_BYTES;
    }
}
PHP;
        $v1 = $makeSource('100 * 1024 * 1024', 'baseline');
        $v2 = $makeSource('200 * 1024 * 1024', 'baseline');

        $import1 = $this->runLiteralFixtureImport($project, $member, $file, $v1, str_repeat('a', 40));
        $oldCandidate = $this->classConstCandidate($import1, $file, 'MAX_BYTES', 'method:Demo\\Storage\\StoragePolicy::accepts');
        self::assertNull($oldCandidate->origin_value);
        self::assertMatchesRegularExpression('/^origin_expression_v1:[a-f0-9]{64}$/D', (string) $oldCandidate->origin_expression_fingerprint);
        $apiCandidates = $this->actingAs($member)
            ->getJson("/api/projects/{$project->id}/structure-map?import_id={$import1->id}")
            ->assertOk()->json('data.candidates');
        $apiCandidate = array_values(array_filter(
            $apiCandidates,
            static fn (array $candidate): bool => ($candidate['db_id'] ?? null) === $oldCandidate->id,
        ))[0] ?? null;
        self::assertIsArray($apiCandidate);
        self::assertArrayNotHasKey('origin_expression_fingerprint', $apiCandidate);

        $this->actingAs($member);
        $kari = $this->adoptCandidate($project, $oldCandidate, '計算式変更の照合');
        $import2 = $this->runLiteralFixtureImport($project, $member, $file, $v2, str_repeat('b', 40));
        $kari = $kari->refresh();
        self::assertSame('changed_matched', $kari->reconcile_status);
        self::assertStringContainsString('計算結果は評価していません', (string) $kari->reconcile_note);
        self::assertSame($oldCandidate->id, $kari->source_candidate_id);
        self::assertReconciledLiteralLink($import2, $kari, $file, 'Demo\\Storage\\StoragePolicy::accepts', 'METHOD');

        $changedCandidate = $this->classConstCandidate($import2, $file, 'MAX_BYTES', 'method:Demo\\Storage\\StoragePolicy::accepts');
        self::assertNotSame($oldCandidate->origin_expression_fingerprint, $changedCandidate->origin_expression_fingerprint);
        self::assertNull($changedCandidate->origin_value);
        self::assertSame($oldCandidate->canonical_form, $changedCandidate->canonical_form);
        $v3 = $makeSource('200 * 1024 * 1024', 'baseline');
        $import3 = $this->runLiteralFixtureImport($project, $member, $file, $v3, str_repeat('c', 40));
        $kari = $kari->refresh();
        self::assertSame('matched', $kari->reconcile_status);
        $sameExpressionCandidate = $this->classConstCandidate($import3, $file, 'MAX_BYTES', 'method:Demo\\Storage\\StoragePolicy::accepts');
        self::assertSame($changedCandidate->start_line, $sameExpressionCandidate->start_line);
        self::assertSame($changedCandidate->origin_expression_fingerprint, $sameExpressionCandidate->origin_expression_fingerprint);
        self::assertReconciledLiteralLink($import3, $kari, $file, 'Demo\\Storage\\StoragePolicy::accepts', 'METHOD');

        $v4 = $makeSource('200 * 1024 * 1024', 'unrelated comment changed');
        $import4 = $this->runLiteralFixtureImport($project, $member, $file, $v4, str_repeat('d', 40));
        $kari = $kari->refresh();
        self::assertSame('matched', $kari->reconcile_status);
        $unrelatedEditCandidate = $this->classConstCandidate($import4, $file, 'MAX_BYTES', 'method:Demo\\Storage\\StoragePolicy::accepts');
        self::assertSame($sameExpressionCandidate->start_line, $unrelatedEditCandidate->start_line);
        self::assertSame($sameExpressionCandidate->origin_expression_fingerprint, $unrelatedEditCandidate->origin_expression_fingerprint);
        self::assertReconciledLiteralLink($import4, $kari, $file, 'Demo\\Storage\\StoragePolicy::accepts', 'METHOD');
    }

    public function test_calculation_class_constant_candidate_uses_the_declaration_expression_fingerprint(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $file = 'app/ThresholdPolicy.php';
        $before = <<<'PHP'
<?php
namespace Demo\Storage;
final class StoragePolicy
{
    public const MAX_BYTES = 100 * 1024 * 1024;

    public function accepts(int $bytes): bool
    {
        return $bytes <= self::MAX_BYTES * 2;
    }
}
PHP;
        $after = str_replace('100 * 1024 * 1024', '200 * 1024 * 1024', $before);

        $import1 = $this->runLiteralFixtureImport($project, $member, $file, $before, str_repeat('e', 40));
        $oldCandidate = $this->classConstCandidate(
            $import1,
            $file,
            'MAX_BYTES',
            'method:Demo\\Storage\\StoragePolicy::accepts',
            'calc_direct',
        );
        self::assertMatchesRegularExpression('/^origin_expression_v1:[a-f0-9]{64}$/D', (string) $oldCandidate->origin_expression_fingerprint);
        $this->actingAs($member);
        $kari = $this->adoptCandidate($project, $oldCandidate, '計算候補の定数式変更');

        $import2 = $this->runLiteralFixtureImport($project, $member, $file, $after, str_repeat('f', 40));
        $kari = $kari->refresh();
        self::assertSame('changed_matched', $kari->reconcile_status);
        self::assertStringContainsString('計算結果は評価していません', (string) $kari->reconcile_note);
        $newCandidate = $this->classConstCandidate(
            $import2,
            $file,
            'MAX_BYTES',
            'method:Demo\\Storage\\StoragePolicy::accepts',
            'calc_direct',
        );
        self::assertNotSame($oldCandidate->origin_expression_fingerprint, $newCandidate->origin_expression_fingerprint);
        self::assertReconciledLiteralLink($import2, $kari, $file, 'Demo\\Storage\\StoragePolicy::accepts', 'METHOD');
    }

    public function test_class_constant_reconciliation_holds_for_missing_and_unknown_expression_fingerprints(): void
    {
        $file = 'app/ThresholdPolicy.php';
        $before = <<<'PHP'
<?php
namespace Demo\Storage;
final class StoragePolicy
{
    public const MAX_BYTES = 100 * 1024 * 1024;

    public function accepts(int $bytes): bool
    {
        return $bytes <= self::MAX_BYTES;
    }
}
PHP;
        $after = str_replace('100 * 1024 * 1024', '200 * 1024 * 1024', $before);

        foreach ([null, 'origin_expression_v9:'.str_repeat('a', 64)] as $index => $legacyFingerprint) {
            $member = User::factory()->create();
            $project = Project::factory()->create(['created_by' => $member->id]);
            $project->members()->attach($member->id);
            $oldImport = $this->runLiteralFixtureImport($project, $member, $file, $before, str_repeat((string) (1 + $index), 40));
            $oldCandidate = $this->classConstCandidate($oldImport, $file, 'MAX_BYTES', 'method:Demo\\Storage\\StoragePolicy::accepts');
            $this->actingAs($member);
            $kari = $this->adoptCandidate($project, $oldCandidate, '旧式指紋を保留');
            $sourceCandidateId = $kari->source_candidate_id;
            $oldCandidate->setAttribute('origin_expression_fingerprint', $legacyFingerprint);
            $oldCandidate->save();

            $newImport = $this->runLiteralFixtureImport($project, $member, $file, $after, str_repeat((string) (3 + $index), 40));
            $kari = $kari->refresh();
            self::assertSame('not_found_hold', $kari->reconcile_status);
            self::assertStringContainsString('指紋', (string) $kari->reconcile_note);
            self::assertSame($sourceCandidateId, $kari->source_candidate_id);
            self::assertSame(
                $oldCandidate->id,
                AdoptionEvidence::candidate($kari, $oldImport, GraphRun::latestPublished($oldImport->id))?->id,
            );
            self::assertSame(0, KariLocation::query()->where('import_id', $newImport->id)->where('kari_id', $kari->id)->count());
        }
    }

    public function test_class_constant_reconciliation_does_not_cross_scope_or_choose_multiple_uses(): void
    {
        $file = 'app/ThresholdPolicy.php';
        $cases = [
            'other_scope' => [
                <<<'PHP'
<?php
namespace Demo\Storage;
final class StoragePolicy
{
    public const MAX_BYTES = 100 * 1024 * 1024;

    public function accepts(int $bytes): bool
    {
        return $bytes > self::MAX_BYTES;
    }
}
PHP,
                <<<'PHP'
<?php
namespace Demo\Storage;
final class StoragePolicy
{
    public const MAX_BYTES = 100 * 1024 * 1024;
    public function accepts(int $bytes): bool { return true; }
}
final class OtherStoragePolicy
{
    public const MAX_BYTES = 100 * 1024 * 1024;
    public function accepts(int $bytes): bool
    {
        return $bytes > self::MAX_BYTES;
    }
}
PHP,
                'not_found_hold',
            ],
            'multiple_uses' => [
                <<<'PHP'
<?php
namespace Demo\Storage;
final class StoragePolicy
{
    public const MAX_BYTES = 100 * 1024 * 1024;

    public function accepts(int $bytes): bool
    {
        return $bytes > self::MAX_BYTES;
    }
}
PHP,
                <<<'PHP'
<?php
namespace Demo\Storage;
final class StoragePolicy
{
    public const MAX_BYTES = 100 * 1024 * 1024;

    public function accepts(int $bytes, int $other): bool
    {
        if ($bytes > self::MAX_BYTES) {
            return false;
        }
        return $other > self::MAX_BYTES;
    }
}
PHP,
                'ambiguous_hold',
            ],
        ];

        foreach (array_values($cases) as $index => [$before, $after, $expectedStatus]) {
            $member = User::factory()->create();
            $project = Project::factory()->create(['created_by' => $member->id]);
            $project->members()->attach($member->id);
            $oldImport = $this->runLiteralFixtureImport($project, $member, $file, $before, str_repeat((string) (5 + $index), 40));
            $oldCandidate = $this->classConstCandidate($oldImport, $file, 'MAX_BYTES', 'method:Demo\\Storage\\StoragePolicy::accepts');
            $this->actingAs($member);
            $kari = $this->adoptCandidate($project, $oldCandidate, 'scope一意性の照合');
            $newImport = $this->runLiteralFixtureImport($project, $member, $file, $after, str_repeat((string) (7 + $index), 40));

            $kari = $kari->refresh();
            self::assertSame($expectedStatus, $kari->reconcile_status);
            self::assertSame(0, KariLocation::query()->where('import_id', $newImport->id)->where('kari_id', $kari->id)->count());
            self::assertSame(
                $oldCandidate->id,
                AdoptionEvidence::candidate($kari, $oldImport, GraphRun::latestPublished($oldImport->id))?->id,
            );
        }
    }

    public function test_literal_guard_migration_preserves_existing_candidate_data_without_backfill(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $file = 'app/ThresholdPolicy.php';
        $source = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) {
        return false;
    }

    return true;
}
PHP;
        $import = $this->runLiteralFixtureImport($project, $member, $file, $source, str_repeat('4', 40));
        $candidate = $this->literalCandidate($import, $file, '14');
        self::assertTrue(Schema::hasColumn('graph_review_candidates', 'origin_expression_fingerprint'));
        $legacyValues = [
            'canonical_form' => $candidate->canonical_form,
            'comparison_expression' => $candidate->comparison_expression,
            'snippet' => $candidate->snippet,
            'structural_features_json' => $candidate->structural_features_json,
        ];
        $migration = require database_path('migrations/2027_01_01_000001_add_literal_guard_fingerprint_to_graph_review_candidates_table.php');

        $migration->down();
        $candidateAfterDown = GraphReviewCandidate::query()->findOrFail($candidate->id);
        foreach ($legacyValues as $column => $value) {
            self::assertEquals($value, $candidateAfterDown->getAttribute($column));
        }

        $migration->up();
        self::assertTrue(Schema::hasColumn('graph_review_candidates', 'origin_expression_fingerprint'));
        $candidateAfterUp = GraphReviewCandidate::query()->findOrFail($candidate->id);
        foreach ($legacyValues as $column => $value) {
            self::assertEquals($value, $candidateAfterUp->getAttribute($column));
        }
        self::assertNull($candidateAfterUp->literal_guard_fingerprint);
        self::assertNull($candidateAfterUp->origin_expression_fingerprint);
    }

    public function test_missing_and_unknown_literal_guard_fingerprints_hold_without_backfill(): void
    {
        $file = 'app/ThresholdPolicy.php';
        $before = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) {
        return false;
    }

    return true;
}
PHP;
        $after = str_replace('$days > 14', '$days > 30', $before);

        $legacyCases = [
            ['fingerprint' => null, 'preserve_fingerprint' => false, 'clear_features' => false],
            ['fingerprint' => 'literal_guard_v9:'.str_repeat('a', 64), 'preserve_fingerprint' => false, 'clear_features' => false],
            ['fingerprint' => null, 'preserve_fingerprint' => true, 'clear_features' => true],
        ];
        foreach ($legacyCases as $index => $legacyCase) {
            $member = User::factory()->create();
            $project = Project::factory()->create(['created_by' => $member->id]);
            $project->members()->attach($member->id);
            $oldImport = $this->runLiteralFixtureImport($project, $member, $file, $before, str_repeat((string) (5 + $index), 40));
            $oldCandidate = $this->literalCandidate($oldImport, $file, '14');
            $this->actingAs($member);
            $kari = $this->adoptCandidate($project, $oldCandidate, '旧指紋形式を保留');
            $sourceCandidateId = $kari->source_candidate_id;
            $legacyFingerprint = $legacyCase['preserve_fingerprint'] ? $oldCandidate->literal_guard_fingerprint : $legacyCase['fingerprint'];
            $legacyFeatures = $legacyCase['clear_features'] ? null : $oldCandidate->structural_features_json;
            $oldCandidate->update(['literal_guard_fingerprint' => $legacyFingerprint]);
            if ($legacyCase['clear_features']) {
                $oldCandidate->update(['structural_features_json' => null]);
            }

            $newImport = $this->runLiteralFixtureImport($project, $member, $file, $after, str_repeat((string) (7 + $index), 40));
            $kari = $kari->refresh();
            $currentRun = GraphRun::latestPublished($newImport->id);
            self::assertNotNull($currentRun);
            self::assertSame('not_found_hold', $kari->reconcile_status);
            self::assertStringContainsString('指紋', (string) $kari->reconcile_note);
            self::assertStringContainsString('欠落または未対応形式', (string) $kari->reconcile_note);
            self::assertSame($legacyFingerprint, $oldCandidate->refresh()->literal_guard_fingerprint);
            self::assertSame($legacyFeatures, $oldCandidate->structural_features_json);
            self::assertSame($sourceCandidateId, $kari->source_candidate_id);
            self::assertSame(
                $oldCandidate->id,
                AdoptionEvidence::candidate($kari, $oldImport, GraphRun::latestPublished($oldImport->id))?->id,
            );
            $locationIds = KariLocation::query()
                ->where('import_id', $newImport->id)
                ->where('kari_id', $kari->id)
                ->pluck('id');
            self::assertCount(0, $locationIds);
            self::assertSame(0, GraphKariLink::query()->whereIn('kari_location_id', $locationIds)->count());
        }
    }

    public function test_direct_literal_reconciliation_holds_for_same_scope_ambiguous_occurrences(): void
    {
        $source = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) {
        return false;
    }
    if ($days > 7) {
        return true;
    }

    return true;
}
PHP;
        $file = 'app/ThresholdPolicy.php';

        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $import1 = $this->runLiteralFixtureImport($project, $member, $file, $source, str_repeat('9', 40));
        $target = $this->literalCandidate($import1, $file, '14', '$days > 14', 'function:archive_allowed');
        $this->actingAs($member);
        $kari = $this->adoptCandidate($project, $target, '同scope複数条件');
        $changed = str_replace('$days > 14', '$days > 30', $source);
        $import2 = $this->runLiteralFixtureImport($project, $member, $file, $changed, str_repeat('a', 40));

        $kari = $kari->refresh();
        self::assertSame('ambiguous_hold', $kari->reconcile_status);
        self::assertSame(0, KariLocation::query()->where('import_id', $import2->id)->where('kari_id', $kari->id)->count());

        $member2 = User::factory()->create();
        $project2 = Project::factory()->create(['created_by' => $member2->id]);
        $project2->members()->attach($member2->id);
        $import3 = $this->runLiteralFixtureImport($project2, $member2, $file, $source, str_repeat('b', 40));
        $target2 = $this->literalCandidate($import3, $file, '14', '$days > 14', 'function:archive_allowed');
        $this->actingAs($member2);
        $kari2 = $this->adoptCandidate($project2, $target2, '対象削除時の兄弟条件');
        $onlySibling = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 7) {
        return true;
    }

    return true;
}
PHP;
        $import4 = $this->runLiteralFixtureImport($project2, $member2, $file, $onlySibling, str_repeat('c', 40));

        $kari2 = $kari2->refresh();
        self::assertSame('ambiguous_hold', $kari2->reconcile_status);
        self::assertSame(0, KariLocation::query()->where('import_id', $import4->id)->where('kari_id', $kari2->id)->count());
    }

    public function test_direct_literal_matching_uses_operand_and_function_scope_not_value_alone(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $file = 'app/ThresholdPolicy.php';
        $before = <<<'PHP'
<?php
function archive_allowed(int $days, int $quota): bool
{
    if ($days > 14) {
        return false;
    }
    if ($quota > 14) {
        return true;
    }

    return true;
}

function archive_allowed_other(int $days): bool
{
    if ($days > 14) {
        return false;
    }

    return true;
}
PHP;
        $after = <<<'PHP'
<?php
function archive_allowed(int $days, int $quota): bool
{
    if ($days > 30) {
        return false;
    }
    if ($quota > 14) {
        return true;
    }

    return true;
}

function archive_allowed_other(int $days): bool
{
    if ($days > 14) {
        return false;
    }

    return true;
}
PHP;

        $import1 = $this->runLiteralFixtureImport($project, $member, $file, $before, str_repeat('d', 40));
        $target = $this->literalCandidate($import1, $file, '14', '$days > 14', 'function:archive_allowed');
        $this->actingAs($member);
        $kari = $this->adoptCandidate($project, $target, 'scopeとoperandの識別');
        $import2 = $this->runLiteralFixtureImport($project, $member, $file, $after, str_repeat('e', 40));

        $kari = $kari->refresh();
        self::assertSame('changed_matched', $kari->reconcile_status);
        self::assertSame(1, KariLocation::query()->where('import_id', $import2->id)->where('kari_id', $kari->id)->count());
        $current = $this->literalCandidate($import2, $file, '30', '$days > 30', 'function:archive_allowed');
        self::assertSame($current->id, AdoptionEvidence::candidate($kari, $import2, GraphRun::latestPublished($import2->id))?->id);
        self::assertReconciledLiteralLink($import2, $kari, $file);
    }

    public function test_direct_literal_reconciliation_holds_when_branch_structure_changes_or_old_evidence_is_missing(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $file = 'app/ThresholdPolicy.php';
        $before = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) {
        return false;
    }

    return true;
}
PHP;
        $changedBranch = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 30) {
        throw new \RuntimeException('blocked');
    }

    return true;
}
PHP;

        $import1 = $this->runLiteralFixtureImport($project, $member, $file, $before, str_repeat('f', 40));
        $target = $this->literalCandidate($import1, $file, '14');
        $this->actingAs($member);
        $kari = $this->adoptCandidate($project, $target, '分岐変更は保留');
        $import2 = $this->runLiteralFixtureImport($project, $member, $file, $changedBranch, str_repeat('1', 40));
        $kari = $kari->refresh();
        self::assertSame('not_found_hold', $kari->reconcile_status);
        self::assertSame(0, KariLocation::query()->where('import_id', $import2->id)->where('kari_id', $kari->id)->count());

        $member2 = User::factory()->create();
        $project2 = Project::factory()->create(['created_by' => $member2->id]);
        $project2->members()->attach($member2->id);
        $import3 = $this->runLiteralFixtureImport($project2, $member2, $file, $before, str_repeat('2', 40));
        $target2 = $this->literalCandidate($import3, $file, '14');
        $this->actingAs($member2);
        $kari2 = $this->adoptCandidate($project2, $target2, '旧構造証拠不足は保留');
        $target2->update(['canonical_form' => null]);
        $import4 = $this->runLiteralFixtureImport($project2, $member2, $file, str_replace('$days > 14', '$days > 30', $before), str_repeat('3', 40));

        $kari2 = $kari2->refresh();
        self::assertSame('not_found_hold', $kari2->reconcile_status);
        self::assertSame(0, KariLocation::query()->where('import_id', $import4->id)->where('kari_id', $kari2->id)->count());
    }

    public function test_legacy_adoption_reconciles_exact_unchanged_sources_after_nullable_fingerprint_migration(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $file = 'app/ThresholdPolicy.php';
        $source = <<<'PHP'
<?php
function literal_return(int $days): bool { return $days > 14; }
function literal_ternary(int $days): bool { return $days > 14 ? false : true; }
function literal_while(int $days): bool { while ($days > 14) { return false; } return true; }
function literal_match(int $days): bool { return match (true) { $days > 14 => false, default => true }; }
function literal_elseif(string $kind, int $days): bool
{
    if ($kind === 'a') { return true; }
    elseif ($days > 14) { return false; }
    return true;
}
final class TimePolicy
{
    public const OPEN_TIME = '18:00';
    public const SUM_LIMIT = 60 + 30;
    public const POWER_LIMIT = 2 ** 10;
    public const SHIFT_LIMIT = 10 << 20;
    public const MAX_LIMIT = PHP_INT_MAX;

    public function isOpen(string $value): bool { return $value === self::OPEN_TIME; }
    public function acceptsSum(int $value): bool { return $value <= self::SUM_LIMIT; }
    public function acceptsPower(int $value): bool { return $value <= self::POWER_LIMIT; }
    public function acceptsShift(int $value): bool { return $value <= self::SHIFT_LIMIT; }
    public function acceptsMax(int $value): bool { return $value <= self::MAX_LIMIT; }
}
PHP;

        $oldImport = $this->runLiteralFixtureImport($project, $member, $file, $source, str_repeat('4', 40));
        $literalScopes = [
            'function:literal_return',
            'function:literal_ternary',
            'function:literal_while',
            'function:literal_match',
            'function:literal_elseif',
        ];
        $candidateByScope = [];
        $constantMethods = [
            'OPEN_TIME' => 'isOpen',
            'SUM_LIMIT' => 'acceptsSum',
            'POWER_LIMIT' => 'acceptsPower',
            'SHIFT_LIMIT' => 'acceptsShift',
            'MAX_LIMIT' => 'acceptsMax',
        ];
        $constantCandidates = [];
        foreach ($constantMethods as $constantName => $methodName) {
            $candidate = $this->classConstCandidate($oldImport, $file, $constantName, 'method:TimePolicy::'.$methodName);
            $constantCandidates[$constantName] = $candidate;
            self::assertTrue((bool) $candidate->g7_verified);
        }
        self::assertSame('18:00', $constantCandidates['OPEN_TIME']->origin_value);
        foreach (['SUM_LIMIT', 'POWER_LIMIT', 'SHIFT_LIMIT', 'MAX_LIMIT'] as $constantName) {
            self::assertNull($constantCandidates[$constantName]->origin_value);
        }

        $migration = require database_path('migrations/2027_01_01_000001_add_literal_guard_fingerprint_to_graph_review_candidates_table.php');
        $migration->down();
        self::assertFalse(Schema::hasColumn('graph_review_candidates', 'literal_guard_fingerprint'));
        self::assertFalse(Schema::hasColumn('graph_review_candidates', 'origin_expression_fingerprint'));

        $this->actingAs($member);
        $adoptedByScope = [];
        foreach ($literalScopes as $scope) {
            $candidate = $this->literalCandidate($oldImport, $file, '14', null, $scope);
            $candidateByScope[$scope] = $candidate;
            self::assertTrue((bool) $candidate->g7_verified);
            self::assertSame('candidate', $candidate->g7_outcome);
            $adoptedByScope[$scope] = $this->adoptCandidate($project, $candidate, '旧指紋列追加前の採用 '.$scope);
        }
        $adoptedConstants = [];
        foreach ($constantCandidates as $constantName => $candidate) {
            $adoptedConstants[$constantName] = $this->adoptCandidate($project, $candidate, '旧指紋列追加前の定数採用 '.$constantName);
        }

        $migration->up();
        self::assertTrue(Schema::hasColumn('graph_review_candidates', 'literal_guard_fingerprint'));
        self::assertTrue(Schema::hasColumn('graph_review_candidates', 'origin_expression_fingerprint'));
        foreach ($candidateByScope as $candidate) {
            self::assertNull($candidate->fresh()->literal_guard_fingerprint);
        }
        foreach ($constantCandidates as $candidate) {
            self::assertNull($candidate->fresh()->origin_expression_fingerprint);
        }

        foreach ([str_repeat('5', 40), str_repeat('6', 40)] as $commitSha) {
            $import = $this->runLiteralFixtureImport($project, $member, $file, $source, $commitSha);
            self::assertSame(ImportStatus::Succeeded, $import->status);
            foreach ($literalScopes as $scope) {
                $kari = $adoptedByScope[$scope]->fresh();
                $currentCandidate = $this->literalCandidate($import, $file, '14', null, $scope);
                foreach ([
                    'content_sha256', 'file_path', 'start_line', 'end_line', 'start_offset', 'end_offset', 'match_kind',
                    'origin_kind', 'origin_symbol', 'origin_value', 'origin_status', 'origin_file', 'origin_start_line',
                    'origin_end_line', 'origin_start_offset', 'origin_end_offset', 'origin_content_sha256', 'via_variable',
                    'via_start_line', 'via_end_line', 'via_start_offset', 'via_end_offset', 'operator', 'side',
                    'comparison_expression', 'enclosing_scope', 'constant_name',
                ] as $field) {
                    self::assertSame($candidateByScope[$scope]->getAttribute($field), $currentCandidate->getAttribute($field), $scope.' '.$field);
                }
                self::assertSame('matched', $kari->reconcile_status, (string) $kari->reconcile_note);
                self::assertSame(1, KariLocation::query()->where('import_id', $import->id)->where('kari_id', $kari->id)->count());
                self::assertSame(
                    $currentCandidate->id,
                    AdoptionEvidence::candidate($kari, $import, GraphRun::latestPublished($import->id))?->id,
                );
                $this->assertReconciledLiteralLink($import, $kari, $file, substr($scope, strlen('function:')));
            }

            foreach ($constantMethods as $constantName => $methodName) {
                $kari = $adoptedConstants[$constantName]->fresh();
                self::assertSame('matched', $kari->reconcile_status, $constantName.' '.(string) $kari->reconcile_note);
                self::assertSame(1, KariLocation::query()->where('import_id', $import->id)->where('kari_id', $kari->id)->count());
                $currentConstant = $this->classConstCandidate($import, $file, $constantName, 'method:TimePolicy::'.$methodName);
                self::assertSame($constantCandidates[$constantName]->origin_value, $currentConstant->origin_value);
                self::assertSame(
                    $currentConstant->id,
                    AdoptionEvidence::candidate($kari, $import, GraphRun::latestPublished($import->id))?->id,
                );
                $this->assertReconciledLiteralLink($import, $kari, $file, 'TimePolicy::'.$methodName, 'METHOD');
            }
        }

        self::assertSame(10, Kari::query()->where('project_id', $project->id)->count());
        foreach ($constantCandidates as $constantName => $candidate) {
            self::assertSame(
                $candidate->id,
                AdoptionEvidence::candidate($adoptedConstants[$constantName]->fresh(), $oldImport, GraphRun::latestPublished($oldImport->id))?->id,
            );
        }
    }

    public function test_exception_message_only_changes_reconcile_but_exception_or_return_changes_hold(): void
    {
        $messageBefore = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) { throw new \RuntimeException('blocked'); }
    return true;
}
PHP;
        $returnBefore = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) { return false; }
    return true;
}
PHP;
        $cases = [
            'message_only' => [$messageBefore, str_replace('blocked', 'closed', $messageBefore), 'matched'],
            'exception_class' => [$messageBefore, str_replace('RuntimeException', 'LogicException', $messageBefore), 'not_found_hold'],
            'return_value' => [$returnBefore, str_replace('return false', 'return true', $returnBefore), 'not_found_hold'],
        ];

        foreach (array_values($cases) as $index => [$before, $after, $expectedStatus]) {
            $member = User::factory()->create();
            $project = Project::factory()->create(['created_by' => $member->id]);
            $project->members()->attach($member->id);
            $this->actingAs($member);
            $file = 'app/ThresholdPolicy.php';
            $oldImport = $this->runLiteralFixtureImport($project, $member, $file, $before, str_repeat((string) (7 + $index), 40));
            $oldCandidate = $this->literalCandidate($oldImport, $file, '14');
            $kari = $this->adoptCandidate($project, $oldCandidate, '例外処理の差分確認 '.$index);
            $newImport = $this->runLiteralFixtureImport($project, $member, $file, $after, str_repeat((string) (1 + $index), 40));

            $kari = $kari->fresh();
            self::assertSame($expectedStatus, $kari->reconcile_status, 'case '.$index.': '.(string) $kari->reconcile_note);
            if ($expectedStatus === 'matched') {
                self::assertSame(1, KariLocation::query()->where('import_id', $newImport->id)->where('kari_id', $kari->id)->count());
                $this->assertReconciledLiteralLink($newImport, $kari, $file);
            } else {
                self::assertSame(0, KariLocation::query()->where('import_id', $newImport->id)->where('kari_id', $kari->id)->count());
            }
            self::assertSame(
                $oldCandidate->id,
                AdoptionEvidence::candidate($kari, $oldImport, GraphRun::latestPublished($oldImport->id))?->id,
            );
        }
    }

    public function test_literal_reconciliation_holds_when_outer_if_or_switch_case_changes(): void
    {
        $outerIfBefore = <<<'PHP'
<?php
function archive_allowed(string $kind, int $days): bool
{
    if ($kind === 'a') {
        if ($days > 14) { return false; }
    }
    return true;
}
PHP;
        $outerIfAfter = str_replace(['$kind === \'a\'', '$days > 14'], ['$kind === \'b\'', '$days > 30'], $outerIfBefore);
        $switchBefore = <<<'PHP'
<?php
function archive_allowed(string $kind, int $days): bool
{
    switch ($kind) {
        case 'a':
            if ($days > 14) { return false; }
            break;
        default:
            return true;
    }
    return true;
}
PHP;
        $switchAfter = <<<'PHP'
<?php
function archive_allowed(string $kind, int $days): bool
{
    switch ($kind) {
        case 'a':
            break;
        case 'b':
            if ($days > 30) { return false; }
            break;
        default:
            return true;
    }
    return true;
}
PHP;
        $cases = [
            'outer_if' => [$outerIfBefore, $outerIfAfter],
            'switch_case' => [$switchBefore, $switchAfter],
        ];

        foreach (array_values($cases) as $index => [$before, $after]) {
            $member = User::factory()->create();
            $project = Project::factory()->create(['created_by' => $member->id]);
            $project->members()->attach($member->id);
            $this->actingAs($member);
            $file = 'app/ThresholdPolicy.php';
            $oldImport = $this->runLiteralFixtureImport($project, $member, $file, $before, str_repeat((string) (3 + $index), 40));
            $oldCandidate = $this->literalCandidate($oldImport, $file, '14', '$days > 14', 'function:archive_allowed');
            $kari = $this->adoptCandidate($project, $oldCandidate, '外側分岐変更は保留 '.$index);
            $newImport = $this->runLiteralFixtureImport($project, $member, $file, $after, str_repeat((string) (5 + $index), 40));

            $kari = $kari->fresh();
            self::assertSame('not_found_hold', $kari->reconcile_status);
            self::assertSame(0, KariLocation::query()->where('import_id', $newImport->id)->where('kari_id', $kari->id)->count());
            self::assertSame(
                $oldCandidate->id,
                AdoptionEvidence::candidate($kari, $oldImport, GraphRun::latestPublished($oldImport->id))?->id,
            );
        }
    }

    public function test_unknown_fingerprint_versions_hold_even_when_source_is_unchanged(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $this->actingAs($member);
        $file = 'app/ThresholdPolicy.php';
        $source = <<<'PHP'
<?php
function archive_allowed(int $days): bool
{
    if ($days > 14) { return false; }
    return true;
}
final class SizePolicy
{
    public const MAX_BYTES = 100 * 1024 * 1024;
    public function accepts(int $size): bool { return $size <= self::MAX_BYTES; }
}
PHP;
        $oldImport = $this->runLiteralFixtureImport($project, $member, $file, $source, str_repeat('8', 40));
        $literalCandidate = $this->literalCandidate($oldImport, $file, '14');
        $constantCandidate = $this->classConstCandidate($oldImport, $file, 'MAX_BYTES', 'method:SizePolicy::accepts');
        $literalKari = $this->adoptCandidate($project, $literalCandidate, '未知リテラル版の保留確認');
        $constantKari = $this->adoptCandidate($project, $constantCandidate, '未知定数版の保留確認');
        $literalCandidate->setAttribute('literal_guard_fingerprint', 'literal_guard_v9:'.str_repeat('a', 64))->save();
        $constantCandidate->setAttribute('origin_expression_fingerprint', 'origin_expression_v9:'.str_repeat('b', 64))->save();

        $sameSourceImport = $this->runLiteralFixtureImport($project, $member, $file, $source, str_repeat('9', 40));
        foreach ([$literalKari, $constantKari] as $kari) {
            $kari = $kari->fresh();
            self::assertSame('not_found_hold', $kari->reconcile_status);
            self::assertSame(0, KariLocation::query()->where('import_id', $sameSourceImport->id)->where('kari_id', $kari->id)->count());
        }
    }

    public function test_adopt_answer_modify_reimport_reconcile_and_duplicate_or_stale_guards(): void
    {
        $unmarked = base_path('samples/reservation-app/unmarked');
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        // 1. Import #1 (C4 unmarked) — zero auto-created KARIs
        $import1 = $this->runFixtureImport($project, $member, $unmarked, str_repeat('1', 40));
        self::assertSame(ImportStatus::Succeeded, $import1->status);
        self::assertSame(0, Kari::query()->where('project_id', $project->id)->count());

        $map1 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $openCand = $this->findCandidate($map1['candidates'], 'app/ReservationRules.php', 'self::OPEN_HOUR', '<');
        $closeCand = $this->findCandidate($map1['candidates'], 'app/ReservationRules.php', 'self::CLOSE_HOUR', '>');
        self::assertNotNull($openCand);
        self::assertNotNull($closeCand);

        // 2. Adopt OPEN_HOUR -> C-001 (candidate_adopted, no false marker warning)
        $adopted = $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$openCand['db_id']}/adopt", [
                'description' => '受付開始時刻が未決のため、ひとまず 9 時としている',
                'reason' => '目印なし候補から採用',
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'C-001')
            ->assertJsonPath('data.source_type', Kari::SOURCE_CANDIDATE_ADOPTED)
            ->assertJsonPath('data.warnings', [])
            ->assertJsonPath('data.impact_guide.auto_code_modified', false)
            ->json('data');
        $kariId = (int) $adopted['id'];

        // Duplicate adoption is idempotent (200, same C-001)
        $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$openCand['db_id']}/adopt", [
                'description' => '重複採用テスト',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $kariId)
            ->assertJsonPath('data.code', 'C-001');
        self::assertSame(1, Kari::query()->where('project_id', $project->id)->count());

        // 3. Manual draft -> send locally -> customer answer
        $draft = $this->actingAs($member)
            ->postJson("/api/karis/{$kariId}/questions", [
                'body' => '受付の正式な開始時刻をご教示ください。',
                'options' => [['body' => '10 時から']],
            ])
            ->assertCreated()
            ->json('data');

        $questionId = $draft['id'];
        $this->postJson("/api/questions/{$questionId}/send", ['draft_version' => $draft['draft_version']])->assertOk();
        $token = (string) $project->refresh()->answer_token;
        $this->postAnswer($token, $questionId, ['body' => '正式な開始時刻は 10 時です。'])->assertCreated();

        $detailAnswered = $this->actingAs($member)->getJson("/api/karis/{$kariId}")->assertOk()->json('data');
        self::assertSame('answered', $detailAnswered['status']);
        self::assertSame('candidate_adopted', $detailAnswered['source_type']);
        self::assertSame([], $detailAnswered['warnings']);
        self::assertFalse($detailAnswered['impact_guide']['auto_code_modified']);
        self::assertStringContainsString('10 時', (string) $detailAnswered['impact_guide']['answer_summary']);

        // 4. Developer modifies OPEN_HOUR 9 -> 10 and re-imports (#2)
        $tmp2 = sys_get_temp_dir().'/emisys-prc-v2-'.uniqid();
        self::assertTrue(File::copyDirectory($unmarked, $tmp2));
        try {
            $rules = $tmp2.'/app/ReservationRules.php';
            File::put($rules, str_replace('public const OPEN_HOUR = 9;', 'public const OPEN_HOUR = 10;', (string) File::get($rules)));
            $import2 = $this->runFixtureImport($project, $member, $tmp2, str_repeat('2', 40));
            self::assertSame(ImportStatus::Succeeded, $import2->status);
        } finally {
            File::deleteDirectory($tmp2);
        }

        // Stale candidate from import #1 MUST be rejected with 409 version_mismatch
        $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$closeCand['db_id']}/adopt", [
                'description' => '古い版の候補採用試行',
            ])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'version_mismatch');

        // Reconciled C-001: NO duplicate KARI, changed_matched, still 'answered' (NOT auto-fixed!)
        self::assertSame(1, Kari::query()->where('project_id', $project->id)->count());
        $detailReconciled = $this->actingAs($member)->getJson("/api/karis/{$kariId}")->assertOk()->json('data');
        self::assertSame('changed_matched', $detailReconciled['reconcile_status']);
        self::assertSame('answered', $detailReconciled['status']);
        self::assertSame([], $detailReconciled['warnings']);

        // CLOSE_HOUR on same line remains independent in import #2
        $map2 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $openV2 = $this->findCandidate($map2['candidates'], 'app/ReservationRules.php', 'self::OPEN_HOUR', '<');
        $closeV2 = $this->findCandidate($map2['candidates'], 'app/ReservationRules.php', 'self::CLOSE_HOUR', '>');
        self::assertNotNull($openV2);
        self::assertNotNull($closeV2);
        self::assertSame($kariId, $openV2['adopted_kari_id']);
        self::assertFalse($openV2['counts_as_new']);
        self::assertNull($closeV2['adopted_kari_id']);
        self::assertTrue($closeV2['counts_as_new']);

        $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$openV2['db_id']}/adopt", ['description' => '再採用'])->assertOk()->assertJsonPath('data.id', $kariId);
        self::assertSame(1, Kari::count());
        $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$closeV2['db_id']}/adopt", ['description' => '別条件'])->assertCreated()->assertJsonPath('data.code', 'C-002');

        // Developer explicitly confirms code reflection -> fixed
        $this->actingAs($member)
            ->patchJson("/api/karis/{$kariId}/status", ['status' => KariStatus::Fixed->value])
            ->assertOk()
            ->assertJsonPath('data.status', 'fixed');

        // 5. Re-import with 2 identical OPEN_HOUR < comparisons -> ambiguous_hold
        $tmp3 = sys_get_temp_dir().'/emisys-prc-v3-'.uniqid();
        self::assertTrue(File::copyDirectory($unmarked, $tmp3));
        try {
            $rules = $tmp3.'/app/ReservationRules.php';
            $src = (string) File::get($rules);
            $src = str_replace(
                'return $errors;',
                "if (\$startHour < self::OPEN_HOUR) { \$errors[] = 'dup'; }\n        return \$errors;",
                $src,
            );
            File::put($rules, $src);
            $this->runFixtureImport($project, $member, $tmp3, str_repeat('3', 40));
        } finally {
            File::deleteDirectory($tmp3);
        }
        self::assertSame('ambiguous_hold', Kari::query()->findOrFail($kariId)->reconcile_status);

        // 6. Re-import with OPEN_HOUR < removed -> not_found_hold
        $tmp4 = sys_get_temp_dir().'/emisys-prc-v4-'.uniqid();
        self::assertTrue(File::copyDirectory($unmarked, $tmp4));
        try {
            $rules = $tmp4.'/app/ReservationRules.php';
            File::put($rules, str_replace('$startHour < self::OPEN_HOUR || ', '', (string) File::get($rules)));
            $this->runFixtureImport($project, $member, $tmp4, str_repeat('4', 40));
        } finally {
            File::deleteDirectory($tmp4);
        }
        self::assertSame('not_found_hold', Kari::query()->findOrFail($kariId)->reconcile_status);
        $restored = $this->runFixtureImport($project, $member, $unmarked, str_repeat('5', 40));
        $held = Kari::findOrFail($kariId);
        self::assertSame('not_found_hold', $held->reconcile_status);
        self::assertSame($restored->id, $held->reconcile_import_id);
        self::assertFalse($held->locations()->where('import_id', $restored->id)->exists());
        $this->getJson("/api/karis/{$kariId}")->assertOk()->assertJsonPath('data.impact_guide', null);

    }

    public function test_marked_kari_path_and_pr_b_defaults_remain_intact(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        $this->runFixtureImport($project, $member, base_path('samples/reservation-app/marked'), str_repeat('m', 40));
        $q001 = Kari::query()->where('project_id', $project->id)->where('code', 'Q-001')->firstOrFail();
        self::assertSame(Kari::SOURCE_MARKER, $q001->source_type);

        $map = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        self::assertSame('app/*.php', $map['coverage']['scope']);
        self::assertFalse($map['role_classifier_meta']['include_pretrained']);
        self::assertSame(0, $map['role_classifier_meta']['synthetic_training_count']);
    }

    public static function topLevelIndentations(): array
    {
        return ['without indentation' => [false], 'with indentation' => [true]];
    }

    #[DataProvider('topLevelIndentations')]
    public function test_adopted_top_level_candidate_reimport_keeps_all_graph_links(bool $indented): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $source = sys_get_temp_dir().'/prc-top-level-'.uniqid();
        self::assertTrue(File::copyDirectory(base_path('samples/reservation-app/marked'), $source));

        try {
            $indent = $indented ? '    ' : '';
            File::put($source.'/app/TopLevelGate.php', "<?php\nfunction canEnter(int \$hour): bool\n{\n{$indent}if (\$hour < 9) {\n        return false;\n    }\n\n    return true;\n}\n");
            $import1 = $this->runFixtureImport($project, $member, $source, str_repeat('6', 40));
            self::assertSame(ImportStatus::Succeeded, $import1->status);

            $map1 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
            $candidate = null;
            foreach ($map1['candidates'] as $row) {
                if (($row['file'] ?? '') === 'app/TopLevelGate.php' && (string) ($row['operator'] ?? '') === '<') {
                    $candidate = $row;
                    break;
                }
            }
            self::assertNotNull($candidate);
            $candidateId = (int) $candidate['db_id'];
            $adopted = $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidateId}/adopt", [
                'description' => 'トップレベル条件の再取込み照合',
                'reason' => '字下げ差分の回帰確認',
            ])->assertCreated()->json('data');
            $kari = Kari::query()->findOrFail((int) $adopted['id']);

            $import2 = $this->runFixtureImport($project, $member, $source, str_repeat('7', 40));
            self::assertSame(ImportStatus::Succeeded, $import2->status);
            $run = GraphRun::latestPublished($import2->id);
            self::assertNotNull($run);
            self::assertSame('succeeded', $run->status);

            $kari = $kari->fresh();
            self::assertSame('matched', $kari->reconcile_status);
            $location = $kari->locations()->where('import_id', $import2->id)->sole();
            self::assertSame('app/TopLevelGate.php', $location->file_path);
            self::assertSame(1, $kari->locations()->where('import_id', $import2->id)->count());

            $link = DB::table('graph_kari_links')->where('graph_run_id', $run->id)
                ->where('kari_location_id', $location->id)->sole();
            self::assertSame('linked', $link->status);
            self::assertSame('app/TopLevelGate.php', DB::table('graph_nodes')->where('id', $link->node_id)->value('path'));

            $map2 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
            $displayed = collect($map2['karis'])->firstWhere('location_id', $location->id);
            self::assertNotNull($displayed);
            self::assertSame('linked', $displayed['link_status']);
            self::assertSame('app/TopLevelGate.php', $displayed['file']);
            self::assertNotNull($displayed['node_id']);
            $displayedNode = collect($map2['nodes'])->firstWhere('id', $displayed['node_id']);
            self::assertNotNull($displayedNode);
            self::assertSame('app/TopLevelGate.php', $displayedNode['path']);

            $locationIds = DB::table('kari_locations')->where('import_id', $import2->id)->orderBy('id')->pluck('id')->all();
            $linkedLocationIds = DB::table('graph_kari_links')->where('graph_run_id', $run->id)
                ->orderBy('kari_location_id')->pluck('kari_location_id')->all();
            sort($locationIds);
            sort($linkedLocationIds);
            self::assertSame($locationIds, $linkedLocationIds);

            $markedLocationIds = DB::table('kari_locations')->join('karis', 'karis.id', '=', 'kari_locations.kari_id')
                ->where('kari_locations.import_id', $import2->id)->where('karis.source_type', Kari::SOURCE_MARKER)
                ->pluck('kari_locations.id')->all();
            self::assertNotEmpty($markedLocationIds);
            $markedLinks = DB::table('graph_kari_links')->where('graph_run_id', $run->id)->whereIn('kari_location_id', $markedLocationIds)->get();
            self::assertCount(count($markedLocationIds), $markedLinks);
        } finally {
            File::deleteDirectory($source);
        }
    }

    private function setupProject(): Project
    {
        $m = User::factory()->create();
        $p = Project::factory()->create(['created_by' => $m->id]);
        $p->members()->attach($m->id);
        $this->actingAs($m);

        return $p;
    }

    private function candidateId(Project $p, bool $open = true): int
    {
        $map = $this->getJson("/api/projects/{$p->id}/structure-map")->assertOk()->json('data');

        return $this->findCandidate($map['candidates'], 'app/ReservationRules.php', $open ? 'self::OPEN_HOUR' : 'self::CLOSE_HOUR', $open ? '<' : '>')['db_id'];
    }

    public function test_previous_version_is_the_baseline(): void
    {
        $p = $this->setupProject();
        $dir = sys_get_temp_dir().'/prc-'.uniqid();
        File::copyDirectory(base_path('samples/reservation-app/unmarked'), $dir);
        try {
            $path = $dir.'/app/ReservationRules.php';
            $src = File::get($path);
            $id = $original = null;
            foreach ([30, 60, 60, 90] as $i => $v) {
                File::put($path, str_replace('OPEN_HOUR = 9;', "OPEN_HOUR = {$v};", $src));
                $import = $this->runFixtureImport($p, User::sole(), $dir, str_repeat((string) ($i + 1), 40));
                self::assertSame(ImportStatus::Succeeded, $import->status);
                if (! $i) {
                    $id = $this->candidateId($p);
                    $this->postJson("/api/projects/{$p->id}/structure-map/candidates/{$id}/adopt", ['description' => '開始'])->assertCreated();
                    $original = $import->id;

                    continue;
                }
                $k = Kari::sole();
                $this->getJson("/api/karis/{$k->id}")->assertOk()->assertJsonPath('data.impact_guide.origin_value', (string) $v);
                self::assertSame($i === 2 ? 'matched' : 'changed_matched', $k->reconcile_status);
                self::assertSame([$id, $original, str_repeat('1', 40)], [$k->source_candidate_id, $k->source_import_id, $k->source_commit_sha]);
            }
            $current = $this->candidateId($p);
            Kari::sole()->update(['reconcile_commit_sha' => str_repeat('f', 40)]);
            $this->postJson("/api/projects/{$p->id}/structure-map/candidates/{$current}/adopt", ['description' => '証跡不一致'])->assertUnprocessable();
            self::assertSame(1, Kari::count());
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public static function races(): array
    {
        return ['same' => [true], 'different' => [false]];
    }

    #[DataProvider('races')]
    public function test_parallel_adoption(bool $same): void
    {
        if (DB::getDriverName() !== 'mysql') {
            self::markTestSkipped('MySQL row locks');
        }
        $p = $this->setupProject();
        $this->runFixtureImport($p, User::sole(), base_path('samples/reservation-app/unmarked'), str_repeat('a', 40));
        $ids = [$this->candidateId($p), $this->candidateId($p, $same)];
        $worker = self::workerCode();
        $workers = [];
        DB::beginTransaction();
        try {
            Project::query()->lockForUpdate()->findOrFail($p->id);
            foreach ($ids as $id) {
                $proc = new Process([PHP_BINARY, '-r', $worker, (string) $p->id, (string) $id], base_path(), ['APP_ENV' => 'testing', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => DB::getDatabaseName()]);
                $proc->start();
                $workers[] = $proc;
            }
            $until = microtime(true) + 6;
            do {
                usleep(20000);
                $n = DB::selectOne('SELECT COUNT(DISTINCT REQUESTING_THREAD_ID) AS n FROM performance_schema.data_lock_waits WHERE BLOCKING_THREAD_ID=PS_CURRENT_THREAD_ID()')->n;
            } while ($n < 2 && microtime(true) < $until);
        } finally {
            DB::rollBack();
            foreach ($workers as $proc) {
                $proc->wait();
            }
        }
        $s = array_map(fn (Process $proc) => trim($proc->getOutput().$proc->getErrorOutput()), $workers);
        sort($s);
        self::assertSame(2, (int) $n, implode(',', $s));
        self::assertSame($same ? ['200', '201'] : ['201', '201'], $s);
        self::assertSame($same ? ['C-001'] : ['C-001', 'C-002'], Kari::orderBy('code')->pluck('code')->all());
        foreach (Kari::all() as $k) {
            self::assertSame(1, $k->statusHistories()->count());
            $loc = $k->locations()->sole();
            self::assertSame(1, DB::table('graph_kari_links')->where('kari_location_id', $loc->id)->count());
            self::assertSame($k->code, DB::table('graph_review_candidates')->where('id', $k->source_candidate_id)->value('overlaps_kari_code'));
        }
    }

    private static function workerCode(): string
    {
        return <<<'PHP'
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$kernel=$app->make(Illuminate\Contracts\Http\Kernel::class);
$request=Illuminate\Http\Request::create("/api/projects/$argv[1]/structure-map/candidates/$argv[2]/adopt",'POST',['description'=>'race'],[],[],['HTTP_ACCEPT'=>'application/json']);
$app->instance('request',$request);
$kernel->bootstrap();
if (isset($argv[3])) {
    $db = Illuminate\Support\Facades\DB::connection();
    $db->beforeExecuting(static function ($sql) {
        if (str_contains($sql, 'from `imports`') && str_contains($sql, 'for update')) {
            echo "ready\n";
            fgets(STDIN);
        }
    });
    $db->listen(static function ($event) {
        if (str_contains($event->sql, 'from `imports`') && str_contains($event->sql, 'for update')) {
            echo "locked\n";
            fgets(STDIN);
        }
    });
    if ($argv[3] === 'publish') {
        echo (new App\MosaicCode\Graph\SampleGraphWriter)->run((int)$argv[4], base_path(), 'samples/reservation-app/unmarked')->status;
        exit;
    }
}
auth()->setUser(App\Models\User::sole());
echo $kernel->handle($request)->getStatusCode();
PHP;
    }

    public static function publicationOrders(): array
    {
        return ['adopt first' => ['adopt', 'publish'], 'publish first' => ['publish', 'adopt']];
    }

    #[DataProvider('publicationOrders')]
    public function test_adoption_against_publication(string $first, string $second): void
    {
        if (DB::getDriverName() !== 'mysql') {
            self::markTestSkipped('MySQL publication locks');
        }
        $project = $this->setupProject();
        $import = $this->runFixtureImport($project, User::sole(), base_path('samples/reservation-app/unmarked'), str_repeat('a', 40));
        $candidate = $this->candidateId($project);
        $old = GraphRun::latestPublished($import->id);
        self::assertNotNull($old);
        $inputs = $workers = [];
        try {
            // 公開側の processing 行も先に作り、両者を imports FOR UPDATE の直前で止める。
            foreach ([$first, $second] as $role) {
                $inputs[$role] = new InputStream;
                $proc = new Process([PHP_BINARY, '-r', self::workerCode(), (string) $project->id, (string) $candidate, $role, (string) $import->id], base_path(), ['APP_ENV' => 'testing', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => DB::getDatabaseName()], $inputs[$role], 15);
                $workers[$role] = $proc;
                $proc->start();
                self::assertTrue($proc->waitUntil(fn ($type, $data) => str_contains($data, 'ready')), $proc->getErrorOutput());
            }
            $inputs[$first]->write("go\n");
            self::assertTrue($workers[$first]->waitUntil(fn ($type, $data) => str_contains($data, 'locked')));
            $inputs[$second]->write("go\n");
            $until = microtime(true) + 5;
            do {
                $workers[$second]->isRunning();
                usleep(20000);
                $wait = DB::selectOne("SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID WHERE l.OBJECT_SCHEMA=DATABASE() AND l.OBJECT_NAME='imports' AND l.LOCK_TYPE='RECORD'")->n;
            } while (! $wait && microtime(true) < $until);
            self::assertGreaterThan(0, (int) $wait);
            foreach ([$first, $second] as $role) {
                $inputs[$role]->write("finish\n");
                $inputs[$role]->close();
                self::assertSame(0, $workers[$role]->wait(), $workers[$role]->getErrorOutput());
            }
            $adopted = $first === 'adopt';
            self::assertSame("ready\nlocked\nsucceeded", $workers['publish']->getOutput());
            self::assertSame("ready\nlocked\n".($adopted ? '201' : '409'), $workers['adopt']->getOutput());
            self::assertGreaterThan($old->id, GraphRun::latestPublished($import->id)?->id);
            $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate}/adopt", ['description' => '旧版'])->assertConflict()->assertJsonPath('reason', 'version_mismatch');
            foreach (['karis', 'kari_locations', 'kari_status_histories', 'graph_kari_links'] as $table) {
                $this->assertDatabaseCount($table, $adopted ? 1 : 0);
            }
            self::assertSame($adopted ? 'C-001' : null, DB::table('graph_review_candidates')->where('id', $candidate)->value('overlaps_kari_code'));
            if ($adopted) {
                self::assertSame($candidate, Kari::sole()->source_candidate_id);
                self::assertSame($old->id, DB::table('graph_kari_links')->sole()->graph_run_id);
            }
        } finally {
            foreach ($workers as $proc) {
                $proc->stop(0);
            }
        }
    }
}
