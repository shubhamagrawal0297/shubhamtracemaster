<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-06-25
// Description : Creates the menus master table that stores all
// available sidebar navigation menu items for user-wise assignment.
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menus', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique()->comment('Unique slug used by frontend to filter sidebar items');
            $table->string('label')->comment('Display name shown in sidebar');
            $table->string('path')->comment('Frontend route path');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->tinyInteger('status')->default(1)->comment('1 = Active, 0 = Inactive');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menus');
    }
};
