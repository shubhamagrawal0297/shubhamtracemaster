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
        Schema::create('printing_masters', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('brand_id');
            $table->string('name');

            // Codes
            $table->string('factory_code')->nullable();   // F
            $table->string('location_code')->nullable();  // L

            // Date fields
            $table->string('year')->nullable();           
            $table->string('year_alphabet')->nullable();  

            $table->string('month')->nullable();          
            $table->string('month_alphabet')->nullable(); 

            $table->string('week')->nullable();           
            $table->string('week_alphabet')->nullable();  

            $table->string('day')->nullable();            

            // Serial logic
            $table->integer('serial_limit')->nullable();  
            $table->string('reset_serial')->nullable();   // daily, monthly, yearly

            // Format
            $table->string('special_character')->nullable();
            $table->text('nomenclature')->nullable()->comment('Nomenclature Formula'); // e.g. F-L-Y-M-SRL

            $table->tinyInteger('status')->default(1);

            $table->timestamps();
            $table->softDeletes();

            $table->foreign('company_id')
                ->references('id')
                ->on('companies')
                ->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('printing_masters');
    }
};
