<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 隔離試作: graph_review_candidates に 4 構造（直接／変数経由／設定経由／リテラル）共通の
 * 値の由来・経由変数・比較式・根拠状態メタデータを追加する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('graph_review_candidates', function (Blueprint $table) {
            $table->string('constant_name', 255)->nullable()->change();
            $table->string('match_kind', 32)->default('direct');
            $table->string('origin_kind', 48)->default('class_const');
            $table->string('origin_symbol', 512)->nullable();
            $table->string('origin_value', 255)->nullable();
            $table->string('origin_status', 32)->default('unresolved');
            $table->string('origin_file', 1024)->nullable();
            $table->unsignedInteger('origin_start_line')->nullable();
            $table->unsignedInteger('origin_end_line')->nullable();
            $table->unsignedInteger('origin_start_offset')->nullable();
            $table->unsignedInteger('origin_end_offset')->nullable();
            $table->char('origin_content_sha256', 64)->nullable();
            $table->string('via_variable', 128)->nullable();
            $table->unsignedInteger('via_start_line')->nullable();
            $table->unsignedInteger('via_end_line')->nullable();
            $table->unsignedInteger('via_start_offset')->nullable();
            $table->unsignedInteger('via_end_offset')->nullable();
            $table->text('comparison_expression')->nullable();
            $table->string('evidence_status', 32)->default('insufficient');
            $table->string('uncertainty_reason', 96)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('graph_review_candidates', function (Blueprint $table) {
            $table->dropColumn([
                'match_kind',
                'origin_kind',
                'origin_symbol',
                'origin_value',
                'origin_status',
                'origin_file',
                'origin_start_line',
                'origin_end_line',
                'origin_start_offset',
                'origin_end_offset',
                'origin_content_sha256',
                'via_variable',
                'via_start_line',
                'via_end_line',
                'via_start_offset',
                'via_end_offset',
                'comparison_expression',
                'evidence_status',
                'uncertainty_reason',
            ]);
        });
    }
};
