<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 取込みと仮置き（docs/db.md §1・§3・§4）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            // この人の GitHub のトークンで読む
            $table->foreignId('imported_by')->constrained('users')->restrictOnDelete();
            $table->string('source_type', 10);           // git（zip は予備）
            $table->string('source', 1024);               // URL かファイル名
            $table->string('commit_sha', 40)->nullable();
            $table->char('manifest_sha256', 64)->nullable(); // 失敗したときは空
            $table->string('status', 20)->default('processing');
            $table->json('warnings')->nullable();         // K1 の warnings と K2 が足す removal_unclear
            $table->text('error_message')->nullable();
            $table->timestamps();
        });

        Schema::create('karis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->string('code', 32);                   // Q-001
            $table->text('description')->nullable();      // 最新の取込みで上書き
            $table->text('reason')->nullable();
            $table->text('alternatives')->nullable();
            $table->string('status', 20)->default('unasked');
            // 仮置きは必ず取込みから生まれる
            $table->foreignId('first_import_id')->constrained('imports')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['project_id', 'code']);
            $table->index(['project_id', 'status']);
        });

        Schema::create('kari_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained()->restrictOnDelete();
            $table->foreignId('kari_id')->constrained()->restrictOnDelete();
            $table->string('file_path', 1024);
            $table->unsignedInteger('line');              // 拾ったコード行（目印の下の行）
            $table->text('snippet');
            $table->char('snippet_hash', 64);
            $table->text('description')->nullable();
            $table->boolean('marker_present')->default(true); // false は目印だけ消えた
            $table->timestamps();

            // 一意にはしない（同じ番号が 2 か所＝duplicate_code のとき 2 行）
            $table->index(['import_id', 'kari_id']);
        });

        Schema::create('kari_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kari_id')->constrained()->restrictOnDelete();
            $table->string('from_status', 20)->nullable(); // 最初は空
            $table->string('to_status', 20);
            $table->string('cause', 30);
            $table->foreignId('changed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['kari_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kari_status_histories');
        Schema::dropIfExists('kari_locations');
        Schema::dropIfExists('karis');
        Schema::dropIfExists('imports');
    }
};
