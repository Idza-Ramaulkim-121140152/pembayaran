<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\InternetPositifDns;

Artisan::command('internet-positif:dns {mode=check} {--router=}', function (InternetPositifDns $dns) {
    try {
        $this->info($dns->run($this->argument('mode'), $this->option('router')));
        return 0;
    } catch (\Throwable $e) {
        $this->error(get_class($e) === \RuntimeException::class ? $e->getMessage() :
            'DNS belum terverifikasi. Periksa akses API Master MikroTik dan database.');
        return 1;
    }
})->purpose('Sinkronisasi DNS Internet Positif: check, enable, sync, disable');

Schedule::command('internet-positif:dns sync')
    ->everyMinute()
    ->withoutOverlapping(6)
    ->runInBackground();

Schedule::command('internet-positif:pilot sync')
    ->everyMinute()
    ->when(fn () => \App\Services\InternetPositifPilot::pending())
    ->withoutOverlapping(5)
    ->runInBackground();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('noc:weather', function (\App\Services\FieldWeatherService $weather) {
    $this->info('Desa yang diperiksa: '.$weather->refresh());
})->purpose('Perbarui prakiraan BMKG untuk titik Monitoring Maps');

Artisan::command('noc:field-brief', function (\App\Services\FieldBriefService $brief, \App\Services\OpenRouterService $ai) {
    $brief->prepareAdvice($ai);
})->purpose('Siapkan rekomendasi internal dari statistik ODP dan SLA');

Schedule::command('noc:field-brief')->everyFifteenMinutes()->withoutOverlapping(10)->runInBackground();

Schedule::command('noc:weather')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();

Schedule::command('finance:snapshot-balance')
    ->dailyAt('23:59')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('mikrotik:health-check')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('incident:run-odp-engine')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('billing:dunning-run')
    ->hourly()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('complaints:sla-watch')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('system:health-check')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('customer:usage-snapshot')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('dashboard:prediction-snapshot')
    ->hourlyAt(5)
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('dashboard:prediction-evaluate')
    ->dailyAt('00:15')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('dashboard:prediction-health --max-age-minutes=11000 --quiet-ok')
    ->dailyAt('06:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('network:check-area-outages')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('jobs:send-morning-reminders')
    ->dailyAt('08:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

// Executive WhatsApp Intelligence Suite for Owner
Schedule::command('executive:send-daily-report')
    ->dailyAt('21:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('finance:send-obligation-alert')
    ->dailyAt('08:30')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('finance:send-monthly-pnl')
    ->monthlyOn(1, '08:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('qris:reconcile-settlements')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

Schedule::command('noc:proactive-monitor')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping(15)
    ->runInBackground();

Schedule::command('wa:process-delayed-ai')
    ->everyMinute()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();



