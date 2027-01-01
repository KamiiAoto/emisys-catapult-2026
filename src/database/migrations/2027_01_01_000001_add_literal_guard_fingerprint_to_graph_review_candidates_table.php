<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('graph_review_candidates', function (Blueprint $table): void {
            $table->string('literal_guard_fingerprint', 96)->nullable()->after('canonical_form');
        });
    }

    public function down(): void
    {
        Schema::table('graph_review_candidates', function (Blueprint $table): void {
            $table->dropColumn('literal_guard_fingerprint');
        });
    }
};
