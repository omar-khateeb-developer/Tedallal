<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            if (! Schema::hasColumn('promo_codes', 'max_discount_amount')) {
                $table->decimal('max_discount_amount', 12, 2)
                    ->nullable()
                    ->after('min_order_value');
            }
        });
    }

    public function down(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            if (Schema::hasColumn('promo_codes', 'max_discount_amount')) {
                $table->dropColumn('max_discount_amount');
            }
        });
    }
};
