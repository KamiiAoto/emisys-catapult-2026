<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_precedents', function (Blueprint $table): void {
            $table->json('structural_features_json')->nullable()->after('value_role');
            $table->string('role_source', 32)->default('human')->after('structural_features_json');
            $table->json('role_correction_history')->nullable()->after('role_source');
        });
    }

    public function down(): void
    {
        Schema::table('review_precedents', function (Blueprint $table): void {
            $table->dropColumn([
                'structural_features_json',
                'role_source',
                'role_correction_history',
            ]);
        });
    }
};
