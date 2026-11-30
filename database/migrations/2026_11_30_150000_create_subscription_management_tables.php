<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->boolean('is_trial')->default(false)->after('subscription_expires_at');
            $table->unsignedSmallInteger('grace_hours')->default(72)->after('is_trial');
            $table->decimal('agreed_price', 12, 2)->nullable()->after('grace_hours');
            $table->string('billing_currency', 3)->nullable()->after('agreed_price');
        });

        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('plan', 20);
            $table->string('billing_cycle', 20)->default('monthly');
            $table->unsignedInteger('days_added')->default(30);
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('currency', 3)->default('SYP');
            $table->string('payment_method', 30)->default('cash');
            $table->string('reference_note', 255)->nullable();
            $table->timestamp('period_starts_at')->nullable();
            $table->timestamp('period_ends_at')->nullable();
            $table->timestamps();

            $table->index(['restaurant_id', 'created_at']);
        });

        Schema::create('platform_notification_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('stage', 40);
            $table->string('cycle_key', 40)->default('default');
            $table->string('recipient_phone', 30)->nullable();
            $table->text('message_body');
            $table->string('status', 20)->default('sent');
            $table->text('error_message')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['restaurant_id', 'stage', 'cycle_key'], 'pnl_rest_stage_cycle_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_notification_logs');
        Schema::dropIfExists('subscription_payments');

        Schema::table('restaurants', function (Blueprint $table) {
            $table->dropColumn(['is_trial', 'grace_hours', 'agreed_price', 'billing_currency']);
        });
    }
};
