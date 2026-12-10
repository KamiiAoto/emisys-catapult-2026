<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * コード構造グラフの 4 表（docs/db.md §1・§3、docs/graph.md §4.1）。
 * 名前とつながりに要る列だけ。ほかの列は G1（#29）で足す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('graph_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);                 // 値は G1 で決める（作成中／完了／失敗）
            $table->timestamps();
        });

        Schema::create('graph_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('graph_run_id')->constrained()->restrictOnDelete();
            $table->string('node_key');
            $table->timestamps();

            $table->unique(['graph_run_id', 'node_key']);
            // 辺とリンクから (graph_run_id, id) の組で参照し、別の地図の点と結べないようにする
            $table->unique(['graph_run_id', 'id']);
        });

        Schema::create('graph_edges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('graph_run_id')->constrained()->restrictOnDelete();
            $table->string('edge_key');
            $table->unsignedBigInteger('source_node_id');
            $table->unsignedBigInteger('target_node_id');
            $table->timestamps();

            $table->unique(['graph_run_id', 'edge_key']);
            $table->foreign(['graph_run_id', 'source_node_id'])
                ->references(['graph_run_id', 'id'])->on('graph_nodes')->restrictOnDelete();
            $table->foreign(['graph_run_id', 'target_node_id'])
                ->references(['graph_run_id', 'id'])->on('graph_nodes')->restrictOnDelete();
        });

        Schema::create('graph_kari_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('graph_run_id')->constrained()->restrictOnDelete();
            $table->foreignId('kari_location_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('node_id')->nullable(); // 結び付かなかったときは空
            $table->string('status', 20);
            $table->timestamps();

            // 「同じ取込みの目印とだけ結ぶ」は外部キーで守れないので G6 で確かめる
            $table->foreign(['graph_run_id', 'node_id'])
                ->references(['graph_run_id', 'id'])->on('graph_nodes')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('graph_kari_links');
        Schema::dropIfExists('graph_edges');
        Schema::dropIfExists('graph_nodes');
        Schema::dropIfExists('graph_runs');
    }
};
