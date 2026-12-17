<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('referral_bonuses', function (Blueprint $table) {
            $table->string('referrer_token', 64)->nullable()->after('referrer_phone')->index();
            $table->string('bank_name', 80)->nullable()->after('payment_method');
            $table->string('account_number', 60)->nullable()->after('bank_name');
            $table->string('account_holder', 150)->nullable()->after('account_number');
            $table->timestamp('bank_submitted_at')->nullable()->after('account_holder');
            $table->timestamp('wa_notified_at')->nullable()->after('bank_submitted_at');
        });
    }

    public function down(): void
    {
        Schema::table('referral_bonuses', function (Blueprint $table) {
            $table->dropColumn([
                'referrer_token',
                'bank_name',
                'account_number',
                'account_holder',
                'bank_submitted_at',
                'wa_notified_at',
            ]);
        });
    }
};
