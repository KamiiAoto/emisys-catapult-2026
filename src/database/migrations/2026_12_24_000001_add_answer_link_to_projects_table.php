<?php

use App\Support\AnswerLink;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * お客様用の回答 URL を、プロジェクトに 1 つ持つ（docs/db.md §6、#231）。今あるプロジェクトの分もここで作る。
 * 質問ごとの URL（questions.answer_token_hash）は使わなくなるが、列は残す。
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL は ALTER を取り消せないので、途中で落ちても打ち直せるように、まだ無いものだけを足し、まだ無い行だけを埋める
        if (! Schema::hasColumn('projects', 'answer_token')) {
            Schema::table('projects', fn (Blueprint $table) => $table->text('answer_token')->nullable());
        }
        if (! Schema::hasColumn('projects', 'answer_token_hash')) {
            Schema::table('projects', fn (Blueprint $table) => $table->char('answer_token_hash', 64)->nullable());
        }
        if (! Schema::hasIndex('projects', ['answer_token_hash'], 'unique')) {
            Schema::table('projects', fn (Blueprint $table) => $table->unique('answer_token_hash'));
        }

        foreach (DB::table('projects')->whereNull('answer_token_hash')->orderBy('id')->pluck('id') as $id) {
            $link = AnswerLink::issue();
            DB::table('projects')->where('id', $id)->update([
                'answer_token' => Crypt::encryptString($link->token),
                'answer_token_hash' => $link->hash,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropUnique(['answer_token_hash']);
            $table->dropColumn(['answer_token', 'answer_token_hash']);
        });
    }
};
