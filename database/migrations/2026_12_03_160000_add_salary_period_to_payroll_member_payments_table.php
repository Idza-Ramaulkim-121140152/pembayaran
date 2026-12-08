<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_member_payments') && !Schema::hasColumn('payroll_member_payments', 'salary_period')) {
            Schema::table('payroll_member_payments', function (Blueprint $table) {
                $table->string('salary_period', 7)->nullable()->index()->after('catatan');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payroll_member_payments') && Schema::hasColumn('payroll_member_payments', 'salary_period')) {
            Schema::table('payroll_member_payments', function (Blueprint $table) {
                $table->dropIndex(['salary_period']);
                $table->dropColumn('salary_period');
            });
        }
    }
};
