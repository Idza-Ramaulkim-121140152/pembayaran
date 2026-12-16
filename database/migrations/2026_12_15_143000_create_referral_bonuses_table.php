<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_bonuses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('referrer_customer_id')->nullable()->index();
            $table->string('referrer_name', 150);
            $table->string('referrer_phone', 40)->nullable();
            $table->unsignedBigInteger('referred_customer_id')->nullable()->index();
            $table->string('referred_name', 150);
            $table->string('referred_phone', 40)->nullable();
            $table->decimal('bonus_per_referral', 12, 2)->default(25000);
            $table->unsignedInteger('referral_count')->default(1);
            $table->decimal('total_bonus', 12, 2)->default(25000);
            $table->string('status', 20)->default('pending')->index(); // pending | paid | cancelled
            $table->timestamp('paid_at')->nullable();
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->string('payment_method', 30)->nullable(); // tunai | transfer
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('financial_transaction_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_bonuses');
    }
};
