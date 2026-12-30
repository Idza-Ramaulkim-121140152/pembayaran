<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['odps', 'customers'] as $table) {
            if (Schema::hasColumn($table, 'cable_path')) {
                continue;
            }
            Schema::table($table, fn (Blueprint $schema) => $schema->json('cable_path')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['odps', 'customers'] as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->dropColumn('cable_path'));
        }
    }
};
