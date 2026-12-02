<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            if (! Schema::hasColumn('restaurants', 'whatsapp_driver')) {
                $table->string('whatsapp_driver', 30)->default('qr')->after('whatsapp_status');
            }
            if (! Schema::hasColumn('restaurants', 'whatsapp_cloud_config')) {
                $table->text('whatsapp_cloud_config')->nullable()->after('whatsapp_driver');
            }
        });

        Schema::table('restaurant_customers', function (Blueprint $table) {
            if (! Schema::hasColumn('restaurant_customers', 'is_valid_whatsapp')) {
                $table->boolean('is_valid_whatsapp')->nullable()->after('phone');
            }
            if (! Schema::hasColumn('restaurant_customers', 'whatsapp_checked_at')) {
                $table->timestamp('whatsapp_checked_at')->nullable()->after('is_valid_whatsapp');
            }
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_customers', function (Blueprint $table) {
            $cols = array_values(array_filter([
                Schema::hasColumn('restaurant_customers', 'is_valid_whatsapp') ? 'is_valid_whatsapp' : null,
                Schema::hasColumn('restaurant_customers', 'whatsapp_checked_at') ? 'whatsapp_checked_at' : null,
            ]));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('restaurants', function (Blueprint $table) {
            $cols = array_values(array_filter([
                Schema::hasColumn('restaurants', 'whatsapp_driver') ? 'whatsapp_driver' : null,
                Schema::hasColumn('restaurants', 'whatsapp_cloud_config') ? 'whatsapp_cloud_config' : null,
            ]));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
