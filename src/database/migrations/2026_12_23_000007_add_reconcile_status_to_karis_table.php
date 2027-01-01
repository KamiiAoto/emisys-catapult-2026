<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 再取込み時の新旧版照合結果（目印なし採用候補の重複防止・対応不明時の明示保留）を保存する列を追加する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('karis', function (Blueprint $table) {
            $table->string('reconcile_status', 32)->nullable()->after('adopted_at'); // matched | changed_matched | ambiguous_hold | not_found_hold
            $table->text('reconcile_note')->nullable()->after('reconcile_status');
            $table->unsignedBigInteger('reconcile_import_id')->nullable()->after('reconcile_note');
            $table->string('reconcile_commit_sha', 40)->nullable()->after('reconcile_import_id');
        });
    }

    public function down(): void
    {
        Schema::table('karis', function (Blueprint $table) {
            $table->dropColumn([
                'reconcile_status',
                'reconcile_note',
                'reconcile_import_id',
                'reconcile_commit_sha',
            ]);
        });
    }
};
