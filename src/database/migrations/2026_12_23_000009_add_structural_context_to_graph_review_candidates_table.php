<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('graph_review_candidates', function (Blueprint $table): void {
            $table->json('structural_features_json')->nullable()->after('uncertainty_reason');
            $table->json('unresolved_relations_json')->nullable()->after('structural_features_json');
            $table->string('canonical_form', 255)->nullable()->after('unresolved_relations_json');
        });
    }

    public function down(): void
    {
        Schema::table('graph_review_candidates', function (Blueprint $table): void {
            $table->dropColumn([
                'structural_features_json',
                'unresolved_relations_json',
                'canonical_form',
            ]);
        });
    }
};
