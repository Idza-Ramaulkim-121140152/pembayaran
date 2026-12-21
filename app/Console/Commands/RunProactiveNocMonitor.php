<?php

namespace App\Console\Commands;

use App\Services\ProactiveNocMonitorService;
use Illuminate\Console\Command;

class RunProactiveNocMonitor extends Command
{
    protected $signature = 'noc:proactive-monitor {--dry-run : Pindai tanpa mengirim pesan WhatsApp}';

    protected $description = 'Pantau PPPoE, GenieACS dan kualitas jalur untuk pemilik';

    public function handle(ProactiveNocMonitorService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $service->scanAndAlert(!$dryRun);

        $this->info('Proactive NOC scan status: ' . ($result['status'] ?? 'unknown'));
        if (!$dryRun) {
            unset($result['message']);
        }
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        if (!($result['owner_configured'] ?? false)) {
            $this->warn('NOC_OWNER_WHATSAPP belum berisi satu nomor pemilik yang valid. Pengiriman dinonaktifkan.');
        }

        return $result['status'] === 'send_failed' ? self::FAILURE : self::SUCCESS;
    }
}
