<?php

namespace App\Console\Commands;

use App\Models\SiteSetting;
use App\Services\AreaOutageMonitorService;
use App\Services\WhatsAppGatewayService;
use Illuminate\Console\Command;

class CheckAreaOutagesCommand extends Command
{
    protected $signature = 'network:check-area-outages {--force : Abaikan jeda cooldown saat scan}
        {--enable-group= : Verifikasi nama dan ID grup tersimpan lalu aktifkan tanpa mengirim pesan}
        {--disable-group : Hentikan peringatan grup tanpa mengubah peringatan pribadi}';

    protected $description = 'Scan pelanggan PPPoE per area/dusun untuk mendeteksi gangguan massal dan mengirim peringatan ke tujuan yang diaktifkan.';

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        try {
            $service = app(AreaOutageMonitorService::class);
            if ($this->option('disable-group')) {
                SiteSetting::set(AreaOutageMonitorService::SETTING_AUTO_GROUP, '');
                $this->info('Peringatan grup dinonaktifkan.');
                return self::SUCCESS;
            }
            if ($this->option('enable-group') !== null) {
                $settings = $service->getSettings();
                $name = trim($this->option('enable-group'));
                $id = $settings['target_group_id'];
                if (!$settings['enabled'] || !$name || $name !== trim((string) $settings['target_group_name'])
                    || !AreaOutageMonitorService::validGroupId($id)) {
                    $this->error('Periksa pengaturan pemantauan, nama dan ID grup tersimpan.');
                    return self::FAILURE;
                }
                try {
                    $response = app(WhatsAppGatewayService::class)->get('/groups', [], 20);
                    $verified = $response->successful() && $response->json('success') === true
                        && collect($response->json('groups'))->contains(fn ($group) =>
                            ($group['id'] ?? null) === $id && trim($group['name'] ?? '') === $name);
                } catch (\Throwable) {
                    $verified = false;
                }
                if (!$verified) {
                    $this->error('Gateway belum memverifikasi nama dan ID grup. Pengaturan tidak berubah.');
                    return self::FAILURE;
                }
                SiteSetting::set(AreaOutageMonitorService::SETTING_AUTO_GROUP, json_encode(compact('id', 'name'), JSON_THROW_ON_ERROR));
                $this->info("Peringatan area aktif untuk grup {$name}. Tidak ada pesan uji yang dikirim.");
                return self::SUCCESS;
            }

            $result = $service->scanAreaOutages($force);

            if (($result['status'] ?? '') === 'error' || ($result['status'] ?? '') === 'no_router') {
                $this->error('Gagal scan: ' . ($result['message'] ?? 'Unknown error'));
                return self::FAILURE;
            }

            if (($result['status'] ?? '') === 'disabled') {
                $this->warn('Scan dilewati: ' . ($result['message'] ?? 'Fitur dinonaktifkan'));
                return self::SUCCESS;
            }

            $this->info(sprintf(
                'Scan selesai: Total area: %d, Area mengalami gangguan: %d, Alert terkirim: %d',
                $result['total_areas'] ?? 0,
                $result['outage_areas_count'] ?? 0,
                $result['alerts_sent'] ?? 0
            ));

            $this->line('Grup dikonfirmasi gateway: '.$result['group_alerts_sent'].', pribadi: '.$result['owner_alerts_sent']);
            if ($result['group_alerts_failed']) {
                $this->error('Pesan grup belum terkonfirmasi: '.$result['group_alerts_failed']);
                return self::FAILURE;
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Terjadi kesalahan: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}

