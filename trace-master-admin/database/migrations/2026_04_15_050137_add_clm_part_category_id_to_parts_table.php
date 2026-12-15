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
        Schema::table('parts', function (Blueprint $table) {
            $table->unsignedBigInteger('part_category_id')->nullable()->after('company_id');
            $table->foreign('part_category_id')
                ->references('id')
                ->on('part_categories')
                ->onDelete('set null');
            $table->string('master_string')->nullable();
            $table->string('erp_code')->nullable();
            $table->unsignedInteger('string_count')->default(0);
            $table->string('model_number')->nullable();
            $table->string('serial_no_logic')->nullable();
            $table->boolean('is_serialize_rm')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('parts', function (Blueprint $table) {
            //
        });
    }
};
