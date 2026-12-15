<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            $table->unsignedBigInteger('cloned_from_production_model_id')
                ->nullable()
                ->after('status');
            $table->timestamp('cloned_at')->nullable()->after('cloned_from_production_model_id');

            $table->foreign('cloned_from_production_model_id', 'pm_cloned_from_fk')
                ->references('id')
                ->on('production_models')
                ->nullOnDelete();

            $table->index('cloned_from_production_model_id', 'pm_cloned_from_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_models', function (Blueprint $table) {
            $table->dropForeign('pm_cloned_from_fk');
            $table->dropIndex('pm_cloned_from_idx');
            $table->dropColumn(['cloned_from_production_model_id', 'cloned_at']);
        });
    }
};
