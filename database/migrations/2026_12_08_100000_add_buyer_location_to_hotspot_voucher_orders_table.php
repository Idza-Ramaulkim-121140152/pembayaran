<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('hotspot_voucher_orders')) {
            return;
        }

        Schema::table('hotspot_voucher_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('hotspot_voucher_orders', 'buyer_latitude')) {
                $table->decimal('buyer_latitude', 10, 7)->nullable()->after('login_url');
            }
            if (!Schema::hasColumn('hotspot_voucher_orders', 'buyer_longitude')) {
                $table->decimal('buyer_longitude', 10, 7)->nullable()->after('buyer_latitude');
            }
            if (!Schema::hasColumn('hotspot_voucher_orders', 'buyer_location_accuracy')) {
                $table->unsignedInteger('buyer_location_accuracy')->nullable()->after('buyer_longitude');
            }
            if (!Schema::hasColumn('hotspot_voucher_orders', 'buyer_location_label')) {
                $table->string('buyer_location_label', 255)->nullable()->after('buyer_location_accuracy');
            }
            if (!Schema::hasColumn('hotspot_voucher_orders', 'nearest_hotspot_location_id')) {
                $table->unsignedBigInteger('nearest_hotspot_location_id')->nullable()->index()->after('buyer_location_label');
            }
            if (!Schema::hasColumn('hotspot_voucher_orders', 'nearest_hotspot_distance_meters')) {
                $table->unsignedInteger('nearest_hotspot_distance_meters')->nullable()->after('nearest_hotspot_location_id');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('hotspot_voucher_orders')) {
            return;
        }

        Schema::table('hotspot_voucher_orders', function (Blueprint $table) {
            foreach ([
                'nearest_hotspot_distance_meters',
                'nearest_hotspot_location_id',
                'buyer_location_label',
                'buyer_location_accuracy',
                'buyer_longitude',
                'buyer_latitude',
            ] as $col) {
                if (Schema::hasColumn('hotspot_voucher_orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
