<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 目印なし G3 候補を開発者が採用して既存の仮置き管理へ引き渡すための由来列を追加する。
 * 既存の目印付き仮置き（default 'marker'）とは互換性を完全に保つ。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('karis', function (Blueprint $table) {
            $table->string('source_type', 32)->default('marker')->after('first_import_id'); // marker | candidate_adopted
            $table->unsignedBigInteger('source_candidate_id')->nullable()->after('source_type');
            $table->unsignedBigInteger('source_import_id')->nullable()->after('source_candidate_id');
            $table->string('source_commit_sha', 40)->nullable()->after('source_import_id');
            $table->foreignId('adopted_by')->nullable()->after('source_commit_sha')->constrained('users')->nullOnDelete();
            $table->timestamp('adopted_at')->nullable()->after('adopted_by');

            $table->index(['project_id', 'source_type'], 'karis_project_source_idx');
            $table->index('source_candidate_id', 'karis_source_candidate_idx');
        });
    }

    public function down(): void
    {
        Schema::table('karis', function (Blueprint $table) {
            $table->dropIndex('karis_project_source_idx');
            $table->dropIndex('karis_source_candidate_idx');
            $table->dropConstrainedForeignId('adopted_by');
            $table->dropColumn([
                'source_type',
                'source_candidate_id',
                'source_import_id',
                'source_commit_sha',
                'adopted_at',
            ]);
        });
    }
};
