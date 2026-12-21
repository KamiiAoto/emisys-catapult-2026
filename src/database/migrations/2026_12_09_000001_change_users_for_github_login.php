<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ログインを GitHub だけにする（docs/db.md §7）。
 * パスワードの列と表を外し、GitHub の列を足す。
 */
return new class extends Migration
{
    public function up(): void
    {
        // github_id は空にできないので、前の形（パスワード）で作った人が残っていると足せない。
        // まだ本物の利用者はいないので、手元では作り直してもらう。
        if (DB::table('users')->exists()) {
            throw new RuntimeException(
                'users に前の形の行が残っています。手元では `php artisan migrate:fresh --seed` で作り直してください。'
            );
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['email_verified_at', 'password']);
        });

        Schema::table('users', function (Blueprint $table) {
            // 確かめ済みのメールがない GitHub アカウントは空になる（NULL は一意の比べる対象にならない）
            $table->string('email')->nullable()->change();
            $table->unsignedBigInteger('github_id')->unique()->after('email');
            $table->string('github_login')->index()->after('github_id');
            $table->text('github_token')->nullable()->after('github_login');
        });

        Schema::dropIfExists('password_reset_tokens');
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['github_id']);
            $table->dropIndex(['github_login']);
            $table->dropColumn(['github_id', 'github_login', 'github_token']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->default('');
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }
};
