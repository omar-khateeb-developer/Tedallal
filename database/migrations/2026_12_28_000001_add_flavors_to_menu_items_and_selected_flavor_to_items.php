<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            if (! Schema::hasColumn('menu_items', 'flavors')) {
                $table->json('flavors')->nullable()->after('description');
            }
        });

        Schema::table('cart_items', function (Blueprint $table) {
            if (! Schema::hasColumn('cart_items', 'selected_flavor')) {
                $table->string('selected_flavor', 80)->nullable()->after('menu_item_id');
            }
        });

        // Add standalone index on table_session_id before dropping the composite unique index (required by MySQL FK)
        Schema::table('cart_items', function (Blueprint $table) {
            $table->index('table_session_id', 'cart_items_table_session_id_idx');
            $table->dropUnique('cart_items_table_session_id_menu_item_id_unique');
        });

        Schema::table('order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('order_items', 'selected_flavor')) {
                $table->string('selected_flavor', 80)->nullable()->after('item_name_snapshot');
            }
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            if (Schema::hasColumn('order_items', 'selected_flavor')) {
                $table->dropColumn('selected_flavor');
            }
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->unique(['table_session_id', 'menu_item_id']);
            $table->dropIndex('cart_items_table_session_id_idx');
            if (Schema::hasColumn('cart_items', 'selected_flavor')) {
                $table->dropColumn('selected_flavor');
            }
        });

        Schema::table('menu_items', function (Blueprint $table) {
            if (Schema::hasColumn('menu_items', 'flavors')) {
                $table->dropColumn('flavors');
            }
        });
    }
};
