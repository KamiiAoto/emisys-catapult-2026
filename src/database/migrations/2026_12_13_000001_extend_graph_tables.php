<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits DDL implicitly. Stop before the first ALTER if history conflicts.
        if (DB::table('graph_kari_links')->whereNotNull('node_id')
            ->select('graph_run_id', 'kari_location_id', 'node_id')
            ->groupBy('graph_run_id', 'kari_location_id', 'node_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Duplicate graph link candidates. Review history before migrating.');
        }

        // Legacy rows have no verifiable payload. Keep keys, IDs, status and relationships intact.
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
