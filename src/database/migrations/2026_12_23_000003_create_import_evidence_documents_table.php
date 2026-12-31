<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 取込み版ごとの仕様書・README・PR/Issue/議事メモ等の根拠文書を保存するテーブル。
 * 表示ごとの再スキャンや版混在を防ぎ、A1 入力の出典追跡に用いる。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->string('declared_version', 64)->nullable();
            $table->string('declared_scope', 128)->nullable();
        });

        Schema::create('import_evidence_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained()->restrictOnDelete();
            $table->string('path', 1024);
            $table->char('path_sha256', 64);
            $table->string('doc_kind', 32); // readme / pr / issue / meeting / spec
            $table->string('title', 255);
            $table->longText('content');
            $table->char('content_sha256', 64);
            $table->string('declared_version', 64)->nullable();
            $table->string('declared_scope', 128)->nullable();
            $table->json('metadata_json')->nullable();
            $table->timestamps();

            $table->unique(['import_id', 'path_sha256'], 'ied_import_path_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_evidence_documents');
        Schema::table('imports', function (Blueprint $table) {
            $table->dropColumn(['declared_version', 'declared_scope']);
        });
    }
};
