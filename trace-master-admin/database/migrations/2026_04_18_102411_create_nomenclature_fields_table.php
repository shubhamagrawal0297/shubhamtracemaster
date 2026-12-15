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
        Schema::create('nomenclature_fields', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();        // Year Alphabet
            $table->string('code')->nullable();        // YA
            $table->string('column_key')->nullable();  // year_alphabet
            $table->boolean('status')->default(1);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('nomenclature_fields');
    }
};
