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
        Schema::create('stages', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('label_option')->nullable(); //Label Priting , Pallet Label
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->tinyInteger('status')->default(1)->comment('1  : Active , 0 : Inactive');
            $table->string('dependency_type')->nullable(); //"no_dependency","previous_stage","all_stage"
            $table->string('validation_type')->nullable(); //"manual","mqtt","external_validation"
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stages');
    }
};
