<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * どの取込みで状態が変わったかを、履歴に残す（docs/db.md §3、#282）。
 * 今ある履歴は空のままにする（日時からの推測では埋めない）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL は ALTER を取り消せないので、途中で落ちても打ち直せるように、まだ無いものだけを足す
        if (! Schema::hasColumn('kari_status_histories', 'import_id')) {
            Schema::table('kari_status_histories', fn (Blueprint $table) => $table->foreignId('import_id')->nullable());
        }
        if (! $this->hasForeign()) {
            Schema::table('kari_status_histories', fn (Blueprint $table) => $table->foreign('import_id')->references('id')->on('imports')->restrictOnDelete());
        }
    }

    public function down(): void
    {
        // up() と同じ理由で、まだ残っているものだけを消す
        if ($this->hasForeign()) {
            Schema::table('kari_status_histories', fn (Blueprint $table) => $table->dropForeign(['import_id']));
        }
        if (Schema::hasColumn('kari_status_histories', 'import_id')) {
            Schema::table('kari_status_histories', fn (Blueprint $table) => $table->dropColumn('import_id'));
        }
    }

    private function hasForeign(): bool
    {
        return collect(Schema::getForeignKeys('kari_status_histories'))->contains(fn (array $key) => $key['columns'] === ['import_id']);
    }
};
