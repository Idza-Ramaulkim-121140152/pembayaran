<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SETTINGS = [
        'wa_ai_cs_mode' => 'delayed_fallback',
        'wa_ai_cs_fallback_delay_minutes' => '10',
    ];

    private const BACKUP = 'wa_ai_cs_before_20261221';

    public function up(): void
    {
        DB::transaction(function () {
            $previous = DB::table('site_settings')->whereIn('key', array_keys(self::SETTINGS))
                ->pluck('value', 'key')->all();

            // Fresh installs use the service defaults. Preserve an explicit opt-out.
            if (!$previous || ($previous['wa_ai_cs_mode'] ?? null) === 'off'
                || DB::table('site_settings')->where('key', 'wa_night_support_enabled')->value('value') === '0') {
                return;
            }

            DB::table('site_settings')->insert([
                'key' => self::BACKUP, 'value' => json_encode($previous, JSON_THROW_ON_ERROR),
            ]);
            foreach ($previous as $key => $value) {
                DB::table('site_settings')->where('key', $key)->update(['value' => self::SETTINGS[$key]]);
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $backup = DB::table('site_settings')->where('key', self::BACKUP);
            $previous = $backup->value('value');
            if ($previous === null) {
                return;
            }
            foreach (json_decode($previous, true, 512, JSON_THROW_ON_ERROR) as $key => $value) {
                DB::table('site_settings')->where('key', $key)->where('value', self::SETTINGS[$key])
                    ->update(['value' => $value]);
            }
            $backup->delete();
        });
    }
};
