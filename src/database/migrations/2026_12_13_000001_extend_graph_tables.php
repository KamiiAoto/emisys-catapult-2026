<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * グラフの 4 表に列を足す（docs/db.md §3、G1 #29）。
 * 既定値（legacy・空文字・0）は、列を足す前からある行のためのもの。新しく保存するときは必ず値を入れる。
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL は ALTER を取り消せないので、重複があれば 1 つ目の ALTER の前に止める
        if (DB::table('graph_kari_links')->whereNotNull('node_id')
            ->select('graph_run_id', 'kari_location_id', 'node_id')
            ->groupBy('graph_run_id', 'kari_location_id', 'node_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('graph_kari_links に同じ候補の行が重複しています。中身を確かめてから migrate してください。');
        }

        Schema::table('graph_runs', function (Blueprint $table) {
            $table->string('extractor_version', 50)->default('legacy');
            $table->string('coverage_status', 40)->nullable();
            $table->json('coverage_detail')->nullable();
        });
        Schema::table('graph_nodes', function (Blueprint $table) {
            $table->string('type', 20)->default('legacy');
            $table->string('name', 1024)->default('');
            $table->string('path', 1024)->default('');
            $table->unsignedInteger('start_line')->default(0);
            $table->unsignedInteger('end_line')->default(0);
        });
        Schema::table('graph_edges', function (Blueprint $table) {
            $table->string('type', 20)->default('legacy');
            $table->string('status', 20)->default('legacy');
            $table->string('origin', 20)->default('legacy');
            $table->string('site_path', 1024)->nullable();
            $table->unsignedInteger('site_line')->nullable();
        });
        Schema::table('graph_kari_links', function (Blueprint $table) {
            $table->string('match_level', 20)->nullable();
            $table->string('precision', 20)->nullable();
            $table->string('basis', 64)->default('legacy');
            $table->string('reason', 64)->nullable();
            $table->unique(['graph_run_id', 'kari_location_id', 'node_id'], 'graph_link_candidate_unique');
        });
    }

    public function down(): void
    {
        Schema::table('graph_kari_links', function (Blueprint $table) {
            $table->dropUnique('graph_link_candidate_unique');
            $table->dropColumn(['match_level', 'precision', 'basis', 'reason']);
        });
        Schema::table('graph_edges', fn (Blueprint $table) => $table->dropColumn(['type', 'status', 'origin', 'site_path', 'site_line']));
        Schema::table('graph_nodes', fn (Blueprint $table) => $table->dropColumn(['type', 'name', 'path', 'start_line', 'end_line']));
        Schema::table('graph_runs', fn (Blueprint $table) => $table->dropColumn(['extractor_version', 'coverage_status', 'coverage_detail']));
    }
};
