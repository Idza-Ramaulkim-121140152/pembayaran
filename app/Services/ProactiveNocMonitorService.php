<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProactiveNocMonitorService
{
    public const CRITICAL_RX_THRESHOLD = -27.5;

    public function __construct(
        protected GenieAcsService $genieAcsService,
        protected ExecutiveDailyReportService $executiveReportService,
        protected InternalAlertService $internalAlertService
    ) {}

    /**
     * Pindai perangkat GenieACS untuk mendeteksi redaman kritis & klaster gangguan ODP/wilayah secara proaktif.
     */
    public function scanAndAlert(bool $sendWa = true, bool $ignoreCooldown = false): array
    {
        $devices = [];
        try {
            $devices = $this->genieAcsService->getAllDevicesSummary();
        } catch (\Throwable $e) {
            Log::warning('ProactiveNocMonitor GenieACS error: ' . $e->getMessage());
            return [
                'status' => 'genieacs_unavailable',
                'error' => $e->getMessage(),
                'alerts_sent' => 0,
            ];
        }

        if (!is_array($devices) || empty($devices)) {
            return [
                'status' => 'no_devices',
                'scanned' => 0,
                'alerts_sent' => 0,
            ];
        }

        $pppoeList = collect($devices)
            ->pluck('pppoe_username')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $customersByPppoe = Customer::query()
            ->whereIn('pppoe_username', $pppoeList)
            ->get(['id', 'name', 'pppoe_username', 'area_code', 'odp', 'is_service_isolated'])
            ->keyBy(fn ($c) => strtolower((string) $c->pppoe_username));

        $criticalRxItems = [];
        $offlineByGroup = [];

        foreach ($devices as $dev) {
            $pppoe = strtolower(trim((string) ($dev['pppoe_username'] ?? '')));
            $customer = $pppoe !== '' ? $customersByPppoe->get($pppoe) : null;
            if ($customer && $customer->is_service_isolated) {
                continue;
            }

            $groupName = trim((string) ($customer?->odp ?: ($customer?->area_code ?: 'Umum')));
            $rx = is_numeric($dev['rx_power'] ?? null) ? (float) $dev['rx_power'] : null;
            $online = (bool) ($dev['online'] ?? false);

            if ($rx !== null && $rx <= self::CRITICAL_RX_THRESHOLD) {
                $criticalRxItems[] = [
                    'customer_id' => $customer?->id,
                    'name' => $customer?->name ?: ($dev['pppoe_username'] ?? $dev['device_id'] ?? 'Unknown'),
                    'pppoe' => $dev['pppoe_username'] ?? '-',
                    'group' => $groupName,
                    'rx_power' => $rx,
                ];
            }

            if (!$online) {
                $offlineByGroup[$groupName][] = [
                    'customer_id' => $customer?->id,
                    'name' => $customer?->name ?: ($dev['pppoe_username'] ?? $dev['device_id'] ?? 'Unknown'),
                    'pppoe' => $dev['pppoe_username'] ?? '-',
                ];
            }
        }

        $clusterAnomalies = collect($offlineByGroup)
            ->filter(fn ($items, $group) => $group !== 'Umum' && count($items) >= 2)
            ->map(fn ($items, $group) => [
                'group' => $group,
                'offline_count' => count($items),
                'samples' => collect($items)->pluck('name')->take(5)->all(),
            ])
            ->values()
            ->all();

        if (empty($criticalRxItems) && empty($clusterAnomalies)) {
            return [
                'status' => 'healthy',
                'scanned' => count($devices),
                'critical_rx_count' => 0,
                'cluster_anomalies_count' => 0,
                'alerts_sent' => 0,
            ];
        }

        $fingerprint = md5(json_encode([
            'rx' => collect($criticalRxItems)->pluck('pppoe')->sort()->values()->all(),
            'clusters' => collect($clusterAnomalies)->pluck('group')->sort()->values()->all(),
        ]));

        if (!$ignoreCooldown && !Cache::add("noc_proactive_alert_{$fingerprint}", true, now()->addHours(6))) {
            return [
                'status' => 'cooldown_active',
                'scanned' => count($devices),
                'critical_rx_count' => count($criticalRxItems),
                'cluster_anomalies_count' => count($clusterAnomalies),
                'alerts_sent' => 0,
            ];
        }

        $message = $this->composeAlertMessage($criticalRxItems, $clusterAnomalies);
        $alertsSent = 0;

        if ($sendWa) {
            $recipients = $this->executiveReportService->getRecipients();
            if (!empty($recipients)) {
                $this->internalAlertService->sendToRecipients($recipients, $message, 'noc_proactive_ai');
                $alertsSent = count($recipients);
            }
        }

        return [
            'status' => 'alert_generated',
            'scanned' => count($devices),
            'critical_rx_count' => count($criticalRxItems),
            'cluster_anomalies_count' => count($clusterAnomalies),
            'alerts_sent' => $alertsSent,
            'message' => $message,
        ];
    }

    protected function composeAlertMessage(array $criticalRxItems, array $clusterAnomalies): string
    {
        try {
            $openRouter = app(OpenRouterService::class);
            if ($openRouter->isConfigured()) {
                $prompt = "Anda adalah AI NOC Proaktif ISP Rumah Kita Net.\n"
                    . "Buat peringatan WhatsApp singkat & actionable untuk Owner/Teknisi berdasarkan anomali berikut.\n"
                    . "Kembalikan JSON: {\"message\":\"teks peringatan WA\"}\n"
                    . "Data: " . json_encode([
                        'critical_rx' => array_slice($criticalRxItems, 0, 10),
                        'cluster_offline_odp' => $clusterAnomalies,
                    ], JSON_UNESCAPED_UNICODE);

                $res = $openRouter->chatJson($prompt, 'noc_proactive_alert', ['timeout' => 14, 'max_tokens' => 450]);
                if ($res['ok'] && !empty($res['data']['message'])) {
                    return trim((string) $res['data']['message']);
                }
            }
        } catch (\Throwable) {
        }

        $lines = ["🚨 *PERINGATAN DINI NOC PROAKTIF (AI)*\n"];
        if (!empty($clusterAnomalies)) {
            $lines[] = "📡 *Indikasi Gangguan Klaster ODP/Area:*";
            foreach ($clusterAnomalies as $c) {
                $lines[] = "• *{$c['group']}*: {$c['offline_count']} router offline (" . implode(', ', $c['samples']) . ")";
            }
            $lines[] = '';
        }

        if (!empty($criticalRxItems)) {
            $lines[] = "📉 *Redaman Optik Kritis (<= " . self::CRITICAL_RX_THRESHOLD . " dBm):*";
            foreach (array_slice($criticalRxItems, 0, 8) as $item) {
                $lines[] = "• *{$item['name']}* ({$item['group']}): `{$item['rx_power']} dBm`";
            }
        }

        $lines[] = "\n💡 *Saran:* Segera cek splitter ODP / patchcord pada titik di atas sebelum pelanggan melapor massal.";

        return implode("\n", $lines);
    }
}
