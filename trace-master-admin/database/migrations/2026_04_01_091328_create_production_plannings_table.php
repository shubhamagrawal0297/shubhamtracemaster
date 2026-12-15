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
        Schema::create('production_plannings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('line_id')->constrained()->onDelete('cascade');
            $table->foreignId('production_model_id')->constrained()->onDelete('cascade');
            $table->integer('quantity');
            $table->string('starting_sequence')->nullable()->default(null);
            $table->tinyInteger('status')->default(1)->comment('1  : Active , 0 : Inactive , 2 : Completed');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('production_plannings');
    }
};
