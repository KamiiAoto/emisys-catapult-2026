<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 事例再利用への評価履歴（役立った / 役立たなかった）と値の役割（value_role）を追加する。
 *
 * - 評価履歴は append-only とし、過去の判断・評価履歴を上書きしない。
 * - 候補採否・仕様決定・コード反映の 3 状態や正式値とは完全に独立させる。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_precedents', function (Blueprint $table) {
            $table->string('value_role', 40)->default('unknown')->after('usage_shape');
            $table->index(['value_role', 'usage_shape'], 'rp_role_usage_idx');
        });

        Schema::create('review_precedent_feedbacks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_precedent_id')->constrained('review_precedents')->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('source_candidate_id')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('verdict', 20); // helpful | not_helpful
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['review_precedent_id', 'verdict'], 'rpf_precedent_verdict_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_precedent_feedbacks');
        Schema::table('review_precedents', function (Blueprint $table) {
            $table->dropIndex('rp_role_usage_idx');
            $table->dropColumn('value_role');
        });
    }
};
