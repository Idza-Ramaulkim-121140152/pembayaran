<?php

namespace App\Services;

use App\Models\AreaOutageIncident;
use App\Models\Customer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class AiLiveDiagnosticsService
{
    public const REBOOT_COOLDOWN_MINUTES = 30;

    public function __construct(
        protected GenieAcsService $genieAcsService,
        protected MikroTikService $mikroTikService,
        protected AuditLogService $auditLogService
    ) {}

    /**
     * Kumpulkan diagnosa live dari GenieACS, MikroTik, dan status gangguan area.
     */
    public function diagnoseCustomer(Customer $customer, bool $fresh = false): array
    {
        $cacheKey = "ai_live_diag_customer_{$customer->id}";
        if (!$fresh && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $pppoe = trim((string) ($customer->pppoe_username ?? ''));
        $acsData = [
            'available' => false,
            'device_id' => null,
            'online' => null,
            'rx_power' => null,
            'wan_connected' => null,
            'ip_address' => null,
            'uptime' => null,
            'ssid' => null,
            'connected_clients_count' => null,
            'product_class' => null,
        ];

        $mikrotikData = [
            'available' => false,
            'pppoe_active' => null,
            'ip_address' => null,
            'uptime' => null,
            'secret_profile' => null,
            'is_isolated_profile' => false,
        ];

        if ($pppoe !== '') {
            try {
                $device = $this->genieAcsService->findDeviceByPppoe($pppoe);
                if ($device) {
                    $summary = $this->genieAcsService->summarizeDevice($device);
                    $telemetry = $this->genieAcsService->summarizePortalTelemetry($device);
                    $acsData = [
                        'available' => true,
                        'device_id' => $summary['device_id'] ?? ($telemetry['device_id'] ?? null),
                        'online' => (bool) ($telemetry['last_inform_recent'] ?? ($summary['online'] ?? false)),
                        'rx_power' => $summary['rx_power'] ?? null,
                        'wan_connected' => $telemetry['wan_connected'] ?? null,
                        'ip_address' => $telemetry['ip_address'] ?? ($summary['ip_address'] ?? null),
                        'uptime' => $telemetry['uptime'] ?? null,
                        'ssid' => $summary['ssid'] ?? null,
                        'connected_clients_count' => $telemetry['connected_devices']['count']
                            ?? ($telemetry['hosts']['count'] ?? ($summary['connected_clients'] ?? null)),
                        'product_class' => $summary['product_class'] ?? null,
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning('AiLiveDiagnostics GenieACS error: ' . $e->getMessage(), [
                    'customer_id' => $customer->id,
                    'pppoe' => $pppoe,
                ]);
            }

            try {
                $activeSessions = $this->mikroTikService->getActivePPPoEConnections();
                if (is_array($activeSessions)) {
                    $mikrotikData['available'] = true;
                    $matched = collect($activeSessions)->first(function ($row) use ($pppoe) {
                        return strcasecmp((string) ($row['name'] ?? ''), $pppoe) === 0;
                    });

                    if ($matched) {
                        $mikrotikData['pppoe_active'] = true;
                        $mikrotikData['ip_address'] = $matched['address'] ?? null;
                        $mikrotikData['uptime'] = $matched['uptime'] ?? null;
                    } else {
                        $mikrotikData['pppoe_active'] = false;
                    }
                }

                $secret = $this->mikroTikService->getPPPoESecret($pppoe);
                if (is_array($secret)) {
                    $mikrotikData['available'] = true;
                    $profile = (string) ($secret['profile'] ?? '');
                    $mikrotikData['secret_profile'] = $profile;
                    $mikrotikData['is_isolated_profile'] = str_contains(strtolower($profile), 'isolir');
                }
            } catch (\Throwable $e) {
                Log::warning('AiLiveDiagnostics MikroTik error: ' . $e->getMessage(), [
                    'customer_id' => $customer->id,
                    'pppoe' => $pppoe,
                ]);
            }
        }

        $areaOutage = null;
        if (!empty($customer->area_code)) {
            $areaOutage = AreaOutageIncident::query()
                ->where('area_code', $customer->area_code)
                ->whereNull('resolved_at')
                ->whereIn('status', ['alerted', 'in_progress', 'investigating', 'open'])
                ->latest('id')
                ->first();
        }

        $assessment = $this->buildAssessment($customer, $acsData, $mikrotikData, $areaOutage);

        $result = [
            'pppoe_username' => $pppoe !== '' ? $pppoe : null,
            'genieacs' => $acsData,
            'mikrotik' => $mikrotikData,
            'diagnosis_code' => $assessment['code'],
            'diagnosis_summary' => $assessment['summary'],
            'recommended_action' => $assessment['action'],
            'can_remote_reboot' => (bool) ($acsData['available'] && !empty($acsData['device_id']) && ($acsData['online'] === true)),
            'can_change_wifi' => (bool) ($acsData['available'] && !empty($acsData['device_id'])),
            'checked_at' => now('Asia/Jakarta')->toIso8601String(),
        ];

        Cache::put($cacheKey, $result, now()->addSeconds(60));

        return $result;
    }

    /**
     * Eksekusi reboot ONT jarak jauh via GenieACS dengan cooldown pengaman.
     */
    public function rebootCustomerOnt(Customer $customer, string $triggeredBy = 'whatsapp_ai'): array
    {
        $pppoe = trim((string) ($customer->pppoe_username ?? ''));
        if ($pppoe === '') {
            return [
                'ok' => false,
                'reason' => 'no_pppoe',
                'message' => 'Akun PPPoE pelanggan belum tertaut untuk remote restart.',
            ];
        }

        $cooldownKey = "ai_ont_reboot_cooldown_{$customer->id}";
        if (!Cache::add($cooldownKey, true, now()->addMinutes(self::REBOOT_COOLDOWN_MINUTES))) {
            return [
                'ok' => false,
                'reason' => 'cooldown',
                'message' => 'Router baru saja direstart dalam 30 menit terakhir. Mohon tunggu 2-3 menit hingga koneksi kembali stabil.',
            ];
        }

        try {
            $device = $this->genieAcsService->findDeviceByPppoe($pppoe);
            if (!$device) {
                Cache::forget($cooldownKey);
                return [
                    'ok' => false,
                    'reason' => 'device_not_found',
                    'message' => 'Perangkat router belum ditemukan di sistem TR-069 GenieACS.',
                ];
            }

            $summary = $this->genieAcsService->summarizeDevice($device);
            $deviceId = (string) ($summary['device_id'] ?? '');
            if ($deviceId === '') {
                Cache::forget($cooldownKey);
                return [
                    'ok' => false,
                    'reason' => 'missing_device_id',
                    'message' => 'ID perangkat GenieACS tidak valid.',
                ];
            }

            $this->genieAcsService->rebootDevice($deviceId);

            $this->auditLogService->log('ai.remote_reboot_ont', $customer, [
                'device_id' => $deviceId,
                'pppoe_username' => $pppoe,
                'triggered_by' => $triggeredBy,
            ]);

            Cache::forget("ai_live_diag_customer_{$customer->id}");

            return [
                'ok' => true,
                'device_id' => $deviceId,
                'message' => 'Perintah restart router berhasil dikirim. Mohon tunggu sekitar 2-3 menit sampai lampu indikator stabil kembali.',
            ];
        } catch (\Throwable $e) {
            Cache::forget($cooldownKey);
            Log::error('AiLiveDiagnostics rebootCustomerOnt failed: ' . $e->getMessage(), [
                'customer_id' => $customer->id,
            ]);
            return [
                'ok' => false,
                'reason' => 'acs_error',
                'message' => 'Gagal mengirim perintah restart ke router: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Eksekusi ganti password WiFi pelanggan via GenieACS TR-069.
     */
    public function changeCustomerWifiPassword(Customer $customer, string $newPassword, string $triggeredBy = 'whatsapp_ai'): array
    {
        $pppoe = trim((string) ($customer->pppoe_username ?? ''));
        if ($pppoe === '') {
            return [
                'ok' => false,
                'message' => 'Akun PPPoE pelanggan belum tertaut di sistem sehingga ganti sandi otomatis tidak tersedia.',
            ];
        }

        $trimmed = trim($newPassword);
        if (strlen($trimmed) < 8 || strlen($trimmed) > 63) {
            return [
                'ok' => false,
                'message' => 'Password WiFi baru harus terdiri dari 8 sampai 63 karakter.',
            ];
        }

        try {
            $result = $this->genieAcsService->changeWifiPasswordByPppoe($pppoe, $trimmed);

            $this->auditLogService->log('ai.remote_change_wifi_password', $customer, [
                'pppoe_username' => $pppoe,
                'triggered_by' => $triggeredBy,
                'password_length' => strlen($trimmed),
            ]);

            Cache::forget("ai_live_diag_customer_{$customer->id}");

            return [
                'ok' => true,
                'message' => 'Password WiFi berhasil diperbarui! Silakan sambungkan ulang perangkat Anda menggunakan sandi baru.',
                'details' => $result,
            ];
        } catch (\Throwable $e) {
            Log::error('AiLiveDiagnostics changeCustomerWifiPassword failed: ' . $e->getMessage(), [
                'customer_id' => $customer->id,
            ]);
            return [
                'ok' => false,
                'message' => 'Gagal mengubah password WiFi melalui GenieACS: ' . $e->getMessage(),
            ];
        }
    }

    protected function buildAssessment(
        Customer $customer,
        array $acs,
        array $mikrotik,
        ?AreaOutageIncident $areaOutage
    ): array {
        if ($customer->is_service_isolated || ($mikrotik['is_isolated_profile'] ?? false)) {
            return [
                'code' => 'isolated',
                'summary' => 'Layanan pelanggan sedang dalam status ISOLIR.',
                'action' => 'inform_billing_and_payment_link',
            ];
        }

        if ($areaOutage) {
            return [
                'code' => 'area_outage',
                'summary' => "Sedang ada gangguan massal aktif di wilayah {$customer->area_code}.",
                'action' => 'inform_area_outage',
            ];
        }

        $rxPower = is_numeric($acs['rx_power']) ? (float) $acs['rx_power'] : null;
        if ($rxPower !== null && $rxPower <= -28.0) {
            return [
                'code' => 'optical_rx_critical',
                'summary' => "Redaman optik kritis ({$rxPower} dBm). Indikasi kabel fiber putus/tertekuk atau konektor kotor.",
                'action' => 'create_high_priority_ticket',
            ];
        }

        if ($acs['available'] && $acs['online'] === false && ($mikrotik['pppoe_active'] === false || !$mikrotik['available'])) {
            return [
                'code' => 'ont_offline',
                'summary' => 'Router/ONT offline dari GenieACS dan sesi PPPoE tidak aktif di MikroTik.',
                'action' => 'check_power_or_los_and_create_ticket',
            ];
        }

        if ($acs['available'] && $acs['online'] === true && $mikrotik['available'] && $mikrotik['pppoe_active'] === false) {
            return [
                'code' => 'pppoe_down_ont_online',
                'summary' => 'ONT online di GenieACS namun sesi PPPoE di MikroTik terputus.',
                'action' => 'offer_remote_reboot',
            ];
        }

        $connectedClients = is_numeric($acs['connected_clients_count']) ? (int) $acs['connected_clients_count'] : null;
        if ($connectedClients !== null && $connectedClients >= 8) {
            return [
                'code' => 'high_connected_devices',
                'summary' => "Koneksi online, terdeteksi {$connectedClients} perangkat terhubung ke WiFi.",
                'action' => 'advise_device_check_or_offer_reboot',
            ];
        }

        if (($acs['online'] === true) || ($mikrotik['pppoe_active'] === true)) {
            return [
                'code' => 'healthy_online',
                'summary' => 'Router dan sesi PPPoE terpantau online normal'
                    . ($rxPower !== null ? " (RX Power {$rxPower} dBm)" : '') . '.',
                'action' => 'offer_remote_reboot_or_ticket',
            ];
        }

        return [
            'code' => 'telemetry_unavailable',
            'summary' => 'Data telemetri live belum tersedia atau perangkat belum tertaut ke GenieACS.',
            'action' => 'create_ticket_for_cs',
        ];
    }
}
