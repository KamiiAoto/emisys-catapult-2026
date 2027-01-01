<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 人が判断したレビュー事例（確認方法の再利用パターン）を保存するテーブル。
 *
 * - 過去の正式値・合意内容を新案件の事実として転用しないよう、共通構造・有効だった根拠種別・
 *   確認条件・質問形式のパターンを中心に保持する。
 * - 候補採否（candidate_disposition）・仕様決定（spec_decision_status）・コード反映（code_reflection_status）の
 *   3 状態は互いに独立した列として記録する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_precedents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('source_candidate_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 255);
            $table->boolean('is_shared_pattern')->default(false);
            $table->boolean('is_synthetic')->default(false);

            // 既存の共通構造（値の由来・使用形態・用途・対象版）から抽出した正規化シグネチャ
            $table->string('origin_kind', 32);
            $table->string('match_kind', 32);
            $table->string('operator_family', 32);
            $table->string('value_kind', 32);
            $table->string('usage_shape', 64);
            $table->string('evidence_pattern', 32);
            $table->string('version_relation', 32);
            $table->string('target_version', 64)->nullable();
            $table->string('target_scope', 128)->nullable();

            // 3 つの独立した判断状態
            $table->string('candidate_disposition', 32)->default('pending');
            $table->string('spec_decision_status', 32)->default('undecided');
            $table->string('code_reflection_status', 32)->default('not_reflected');

            // 再利用可能な確認方法（過去の具体値・合意内容は入れない）
            $table->json('effective_evidence_types');
            $table->json('conditions_to_verify');
            $table->text('question_pattern')->nullable();
            $table->text('developer_note')->nullable();

            $table->timestamps();

            $table->index(['match_kind', 'usage_shape', 'evidence_pattern'], 'rp_struct_idx');
            $table->index(['project_id', 'is_shared_pattern'], 'rp_visibility_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_precedents');
    }
};
