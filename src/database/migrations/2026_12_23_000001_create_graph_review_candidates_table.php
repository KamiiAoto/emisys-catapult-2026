<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 未確認 G3 候補を confirmed な graph_nodes / graph_edges と分離して保存するテーブル。
 * 同一箇所の重複・既知 KARI 重複を overlaps_kari_code / overlap_reason / counts_as_new で区別する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('graph_runs', function (Blueprint $table) {
            $table->string('candidate_scan_status', 20)->default('not_analyzed');
        });

        Schema::create('graph_review_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('graph_run_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('node_id')->nullable();
            $table->string('file_path', 1024);
            $table->char('file_path_sha256', 64);
            $table->unsignedInteger('start_line');
            $table->unsignedInteger('end_line');
            $table->unsignedInteger('start_offset');
            $table->unsignedInteger('end_offset');
            $table->string('constant_name', 255);
            $table->string('operator', 16);
            $table->string('side', 8);
            $table->string('enclosing_scope', 512)->nullable();
            $table->text('snippet');
            $table->char('content_sha256', 64);
            $table->string('status', 32)->default('review_candidate');
            $table->boolean('is_candidate_only')->default(true);
            $table->boolean('confirmed_kari')->default(false);
            $table->boolean('g7_verified')->default(false);
            $table->string('g7_outcome', 32)->default('unverified');
            $table->string('g7_classification', 64)->nullable();
            $table->char('g7_request_binding', 64)->nullable();
            $table->string('overlaps_kari_code', 32)->nullable();
            $table->string('overlap_reason', 64)->nullable();
            $table->boolean('counts_as_new')->default(true);
            $table->string('origin', 64)->default('g3-self-const-extractor-pr201');
            $table->timestamps();

            $table->unique(['graph_run_id', 'file_path_sha256', 'start_offset', 'end_offset'], 'grc_run_span_unique');
            $table->foreign(['graph_run_id', 'node_id'])
                ->references(['graph_run_id', 'id'])->on('graph_nodes')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('graph_review_candidates');
        Schema::table('graph_runs', function (Blueprint $table) {
            $table->dropColumn('candidate_scan_status');
        });
    }
};
