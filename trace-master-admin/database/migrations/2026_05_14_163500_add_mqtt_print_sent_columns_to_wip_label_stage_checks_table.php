<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            if (! Schema::hasColumn('wip_label_stage_checks', 'mqtt_print_sent')) {
                $table->boolean('mqtt_print_sent')
                    ->default(false)
                    ->after('validated_at');
            }

            if (! Schema::hasColumn('wip_label_stage_checks', 'mqtt_print_sent_at')) {
                $table->timestamp('mqtt_print_sent_at')
                    ->nullable()
                    ->after('mqtt_print_sent');
            }
        });
    }

    public function down(): void
    {
        Schema::table('wip_label_stage_checks', function (Blueprint $table) {
            if (Schema::hasColumn('wip_label_stage_checks', 'mqtt_print_sent_at')) {
                $table->dropColumn('mqtt_print_sent_at');
            }

            if (Schema::hasColumn('wip_label_stage_checks', 'mqtt_print_sent')) {
                $table->dropColumn('mqtt_print_sent');
            }
        });
    }
};
