<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 質問・選択肢・回答と、AI の呼び出し記録（docs/db.md §1・§3）。
 * questions と ai_requests はお互いをさすので、questions.ai_request_id は最後に足す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kari_id')->constrained()->restrictOnDelete();
            $table->text('ai_body')->nullable();          // AI の案（そのまま残す）
            $table->text('body')->nullable();             // 下書きの間は直せる
            $table->text('dev_note')->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->char('answer_token_hash', 64)->nullable()->unique();
            $table->timestamp('answer_token_expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('question_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_id')->constrained()->restrictOnDelete();
            $table->string('label', 4);                   // A／B／C（B4 が振る）
            $table->text('body');                         // 選択肢の文（AI の label）
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('answers', function (Blueprint $table) {
            $table->id();
            // 質問は 1 往復なので 1 つの質問に 1 行
            $table->foreignId('question_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('question_option_id')->nullable()->constrained()->restrictOnDelete();
            $table->text('body')->nullable();
            $table->string('respondent_name')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kari_id')->constrained()->restrictOnDelete();
            $table->foreignId('question_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 30);
            $table->string('provider', 50)->nullable();
            $table->string('model', 100)->nullable();
            $table->string('prompt_version', 50)->nullable();
            $table->char('input_hash', 64)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->json('response')->nullable();
            $table->timestamps();
        });

        Schema::table('questions', function (Blueprint $table) {
            // 今の下書きに使っている AI 案（手で書いたら空）。ai_stale はこの input_hash と比べる
            $table->foreignId('ai_request_id')->nullable()->after('kari_id')
                ->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_request_id');
        });
        Schema::dropIfExists('ai_requests');
        Schema::dropIfExists('answers');
        Schema::dropIfExists('question_options');
        Schema::dropIfExists('questions');
    }
};
