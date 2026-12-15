<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('model_stages')) {
            return;
        }

        Schema::table('model_stages', function (Blueprint $table) {
            if (! Schema::hasColumn('model_stages', 'printing_master_id')) {
                return;
            }
            $table->dropForeign(['printing_master_id']);
            $table->dropColumn('printing_master_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('model_stages')) {
            return;
        }

        Schema::table('model_stages', function (Blueprint $table) {
            if (Schema::hasColumn('model_stages', 'printing_master_id')) {
                return;
            }
            $table->unsignedBigInteger('printing_master_id')->nullable();
            $table->foreign('printing_master_id')
                ->references('id')
                ->on('printing_masters')
                ->onDelete('set null');
        });
    }
};
