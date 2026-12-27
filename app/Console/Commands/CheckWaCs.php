<?php

namespace App\Console\Commands;

use App\Services\WhatsAppGatewayService;
use App\Services\WhatsAppNightSupportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class CheckWaCs extends Command
{
    protected $signature = 'wa:cs-check';
    protected $description = 'Periksa antrean dan webhook dua arah tanpa mengirim WhatsApp';

    public function handle(WhatsAppNightSupportService $cs, WhatsAppGatewayService $gateway): int
    {
        $config = $cs->getConfig();
        $queue = $cs->queueHealth();
        $this->line("Mode {$config['mode']} · {$config['fallback_delay_minutes']} menit");
        $this->line(json_encode($queue, JSON_UNESCAPED_SLASHES));
        $checks = [
            'Mode admin lebih dulu, 5 menit' => $config['mode'] === 'delayed_fallback' && $config['fallback_delay_minutes'] === 5,
            'Kunci penyedia AI tersedia' => $queue['configured'],
            'Penjadwal terdeteksi dalam 3 menit' => $queue['worker_recent'],
            'Gateway siap' => false,
            'Penerusan chat aktif' => false,
            'Webhook kembali ke aplikasi ini' => false,
        ];
        try {
            $status = $gateway->get('/status', [], 5)->throw()->json();
            $checks['Gateway siap'] = $status['ready'] ?? false;
            $checks['Penerusan chat aktif'] = $status['cs_forward_enabled'] ?? false;
            $token = bin2hex(random_bytes(16));
            $probe = $gateway->post('/cs-check', ['message_id' => $token], 10);
            $checks['Webhook kembali ke aplikasi ini'] = $probe->successful()
                && $probe->json('ok') === true && Cache::pull('wa_cs_probe_'.$token) === true;
        } catch (\Throwable) {
            $this->warn('Periksa URL, secret, versi dan proses WA Gateway.');
        }
        foreach ($checks as $label => $ok) {
            $this->line(($ok ? '[OK] ' : '[PERIKSA] ').$label);
        }

        return in_array(false, $checks, true) || $queue['overdue'] ? self::FAILURE : self::SUCCESS;
    }
}
