<?php
// ============================================================
// Author : Kiran-Designx
// Date : 2026-08-31
// Description : Pivot table mapping Operator users to allowed
// sub-menu tabs under a parent sidebar menu (e.g. Quality tabs).
// ============================================================

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_submenu_tab_permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('parent_menu_key')->comment('Parent sidebar menu key, e.g. quality');
            $table->string('tab_key')->comment('Sub-tab slug, e.g. quality_oqc');
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->unique(['user_id', 'parent_menu_key', 'tab_key'], 'user_submenu_tab_unique');
            $table->index(['user_id', 'parent_menu_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_submenu_tab_permissions');
    }
};
