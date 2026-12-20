<?php

namespace App\Console\Commands;

use App\Services\ProactiveNocMonitorService;
use Illuminate\Console\Command;

class RunProactiveNocMonitor extends Command
{
    protected $signature = 'noc:proactive-monitor {--dry-run : Pindai tanpa mengirim pesan WhatsApp}';

    protected $description = 'Pindai redaman kritis & klaster router offline GenieACS secara proaktif menggunakan AI NOC';

    public function handle(ProactiveNocMonitorService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $service->scanAndAlert(!$dryRun);

        $this->info('Proactive NOC scan status: ' . ($result['status'] ?? 'unknown'));
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
