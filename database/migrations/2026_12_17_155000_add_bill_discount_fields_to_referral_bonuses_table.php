<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('referral_bonuses', function (Blueprint $table) {
            $table->string('reward_type', 30)->default('cash')->after('status')->index(); // cash | bill_discount
            $table->unsignedBigInteger('applied_invoice_id')->nullable()->after('financial_transaction_id')->index();
            $table->timestamp('applied_at')->nullable()->after('applied_invoice_id');
        });
    }

    public function down(): void
    {
        Schema::table('referral_bonuses', function (Blueprint $table) {
            $table->dropColumn([
                'reward_type',
                'applied_invoice_id',
                'applied_at',
            ]);
        });
    }
};
