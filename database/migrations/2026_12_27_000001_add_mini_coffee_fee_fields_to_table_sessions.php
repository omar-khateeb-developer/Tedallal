<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->timestamp('billing_started_at')->nullable()->after('started_at');
            $table->unsignedSmallInteger('occupied_seats')->default(1)->after('billing_started_at');
            $table->decimal('seat_fee_rate', 12, 2)->default(0)->after('occupied_seats');
            $table->decimal('hourly_fee_rate', 12, 2)->default(0)->after('seat_fee_rate');
            $table->unsignedInteger('session_duration_minutes')->nullable()->after('hourly_fee_rate');
            $table->decimal('seat_fee_amount', 12, 2)->default(0)->after('session_duration_minutes');
            $table->decimal('hourly_fee_amount', 12, 2)->default(0)->after('seat_fee_amount');
            $table->decimal('session_fee_total', 12, 2)->default(0)->after('hourly_fee_amount');
            $table->timestamp('settled_at')->nullable()->after('closed_at');
        });
    }

    public function down(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->dropColumn([
                'billing_started_at',
                'occupied_seats',
                'seat_fee_rate',
                'hourly_fee_rate',
                'session_duration_minutes',
                'seat_fee_amount',
                'hourly_fee_amount',
                'session_fee_total',
                'settled_at',
            ]);
        });
    }
};
