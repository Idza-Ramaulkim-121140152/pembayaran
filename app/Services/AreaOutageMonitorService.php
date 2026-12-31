<?php

namespace App\Services;

use App\Models\AreaOutageIncident;
use App\Models\Customer;
use App\Models\MasterMikrotik;
use App\Models\NetworkNotice;
use App\Models\NotificationLog;
use App\Models\SiteSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AreaOutageMonitorService
{
    // Independent of the editable manual test destination.
    public const SETTING_AUTO_GROUP = 'area_outage_auto_group';

    public const SETTING_ENABLED = 'area_outage_alert_enabled';
    public const SETTING_GROUP_ID = 'area_outage_alert_group_id';
    public const SETTING_GROUP_NAME = 'area_outage_alert_group_name';
    public const SETTING_THRESHOLD_PERCENT = 'area_outage_alert_threshold_percent';
    public const SETTING_MIN_CUSTOMERS = 'area_outage_alert_min_customers';
    public const SETTING_COOLDOWN_MINUTES = 'area_outage_alert_cooldown_minutes';

    public const DEFAULT_ENABLED = true;
    public const DEFAULT_THRESHOLD = 50; // 50% nonaktif
    public const DEFAULT_MIN_CUSTOMERS = 3; // minimal 3 pelanggan dalam 1 area
    public const DEFAULT_COOLDOWN = 30; // 30 menit cooldown per area

    /**
     * Pastikan tabel area_outage_incidents tersedia.
     */
    public function ensureTableExists(): void
    {
        if (!Schema::hasTable('area_outage_incidents')) {
            try {
                Schema::create('area_outage_incidents', function (Blueprint $table) {
                    $table->id();
                    $table->string('token', 64)->unique();
                    $table->string('area_code', 30)->index();
                    $table->unsignedInteger('total_customers')->default(0);
                    $table->unsignedInteger('active_customers_count')->default(0);
                    $table->unsignedInteger('inactive_customers_count')->default(0);
                    $table->longText('inactive_customers_data')->nullable();
                    $table->string('status', 30)->default('detected')->index();
                    $table->string('incident_type', 50)->nullable();
                    $table->text('incident_notes')->nullable();
                    $table->json('ai_diagnostic')->nullable();
                    $table->foreignId('network_notice_id')->nullable()->constrained('network_notices')->onDelete('set null');
                    $table->text('alert_message_sent')->nullable();
                    $table->string('target_group_id', 100)->nullable();
                    $table->dateTime('alerted_at')->index();
                    $table->dateTime('action_taken_at')->nullable();
                    $table->foreignId('action_taken_by')->nullable()->constrained('users')->onDelete('set null');
                    $table->dateTime('resolved_at')->nullable();
                    $table->timestamps();
                });
            } catch (\Throwable $e) {
                Log::warning('Could not auto-create area_outage_incidents table: ' . $e->getMessage());
            }
        } elseif (!Schema::hasColumn('area_outage_incidents', 'ai_diagnostic')) {
            try {
                Schema::table('area_outage_incidents', function (Blueprint $table) {
                    $table->json('ai_diagnostic')->nullable()->after('incident_notes');
                });
            } catch (\Throwable $e) {
                Log::warning('Could not auto-add ai_diagnostic column: ' . $e->getMessage());
            }
        }
    }

    /**
     * Peta konversi kode lama (3 huruf dusun) ke kode baru (9 huruf wilayah).
     */
    public static function getWilayahCodeMap(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $map = [
            'CJA' => 'KALTAMCJA',
            'CNS' => 'KALTAMCNS',
            'KBS' => 'KALTAMKBS',
            'KBU' => 'KALTAMKBU',
            'MGS' => 'KALTAMMGS',
            'RJS' => 'KALTAMRJS',
            'SMD' => 'KALTAMSMD',
            'LBR' => 'KALMRKLBR',
            'MRK' => 'KALMRKMRK',
            'SRJ' => 'KALGTRSRJ',
        ];

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('master_wilayah_dusuns')) {
                $dusuns = \App\Models\MasterWilayahDusun::with('desa.kecamatan')->get();
                foreach ($dusuns as $dusun) {
                    $kec = strtoupper(trim((string) ($dusun->desa?->kecamatan?->code ?? '')));
                    $desa = strtoupper(trim((string) ($dusun->desa?->code ?? '')));
                    $dus = strtoupper(trim((string) ($dusun->code ?? '')));
                    if ($kec !== '' && $desa !== '' && $dus !== '') {
                        $map[$dus] = $kec . $desa . $dus;
                    }
                }
            }
        } catch (\Throwable $e) {
            // fallback ke daftar default
        }

        $cache = $map;
        return $cache;
    }

    /**
     * Ekstraksi kode area dari username PPPoE.
     * Menggabungkan kode lama (3 huruf dusun) ke kode baru (9 huruf wilayah).
     */
    public static function extractAreaCode(?string $pppoeUsername): ?string
    {
        if (!$pppoeUsername) {
            return null;
        }

        $trimmed = trim($pppoeUsername);
        if ($trimmed === '') {
            return null;
        }

        $map = self::getWilayahCodeMap();

        // 1. Format dengan tanda strip '-' (misal CJA-arif2, KALTAMCNS-budi, CNS-tono)
        if (str_contains($trimmed, '-')) {
            $prefix = strtoupper(trim(explode('-', $trimmed, 2)[0]));
            if (isset($map[$prefix])) {
                return $map[$prefix];
            }
            if (strlen($prefix) === 9) {
                return $prefix;
            }
            if (strlen($prefix) > 3) {
                $last3 = substr($prefix, -3);
                if (isset($map[$last3])) {
                    return $map[$last3];
                }
            }
            return $prefix;
        }

        $upper = strtoupper($trimmed);

        // 2. Jika kode persis ada di map (misal 'CNS' => 'KALTAMCNS')
        if (isset($map[$upper])) {
            return $map[$upper];
        }

        // 3. Jika sudah 9 karakter
        if (strlen($upper) === 9) {
            return $upper;
        }

        // 4. Cek awalan tanpa strip
        foreach ($map as $short => $full) {
            if (str_starts_with($upper, $full) || str_starts_with($upper, $short)) {
                return $full;
            }
        }

        // 5. Format huruf alfabet umum jika tanpa strip
        if (preg_match('/^([A-Za-z]+)/i', $upper, $matches)) {
            $alpha = strtoupper($matches[1]);
            return $map[$alpha] ?? $alpha;
        }

        return $upper;
    }

    /**
     * Ambil pengaturan global alert area.
     */
    public function getSettings(): array
    {
        $enabled = SiteSetting::get(self::SETTING_ENABLED, self::DEFAULT_ENABLED);
        $threshold = (int) SiteSetting::get(self::SETTING_THRESHOLD_PERCENT, self::DEFAULT_THRESHOLD);
        $minCust = (int) SiteSetting::get(self::SETTING_MIN_CUSTOMERS, self::DEFAULT_MIN_CUSTOMERS);
        $cooldown = (int) SiteSetting::get(self::SETTING_COOLDOWN_MINUTES, self::DEFAULT_COOLDOWN);
        $groupId = SiteSetting::get(self::SETTING_GROUP_ID, null);
        $groupName = SiteSetting::get(self::SETTING_GROUP_NAME, null);

        $auto = json_decode((string) SiteSetting::get(self::SETTING_AUTO_GROUP), true);
        $valid = self::validGroupId($auto['id'] ?? null) && is_string($auto['name'] ?? null);

        return [
            'auto_group_name' => $valid ? $auto['name'] : null,
            'auto_group_id' => $valid ? $auto['id'] : null,
            'enabled' => filter_var($enabled, FILTER_VALIDATE_BOOLEAN),
            'threshold_percent' => $threshold > 0 ? $threshold : self::DEFAULT_THRESHOLD,
            'min_customers' => $minCust > 0 ? $minCust : self::DEFAULT_MIN_CUSTOMERS,
            'cooldown_minutes' => $cooldown > 0 ? $cooldown : self::DEFAULT_COOLDOWN,
            'owner_configured' => app(NocOwnerChannel::class)->number() !== null,
            'target_group_id' => $groupId,
            'target_group_name' => $groupName,
        ];
    }

    /**
     * Simpan pengaturan alert area.
     */
    public function updateSettings(array $data): array
    {
        if (array_key_exists('enabled', $data)) {
            SiteSetting::set(self::SETTING_ENABLED, $data['enabled'] ? '1' : '0');
        }
        if (isset($data['threshold_percent'])) {
            $threshold = max(10, min(100, (int) $data['threshold_percent']));
            SiteSetting::set(self::SETTING_THRESHOLD_PERCENT, (string) $threshold);
        }
        if (isset($data['min_customers'])) {
            $minCust = max(1, (int) $data['min_customers']);
            SiteSetting::set(self::SETTING_MIN_CUSTOMERS, (string) $minCust);
        }
        if (isset($data['cooldown_minutes'])) {
            $cooldown = max(5, (int) $data['cooldown_minutes']);
            SiteSetting::set(self::SETTING_COOLDOWN_MINUTES, (string) $cooldown);
        }
        if (array_key_exists('target_group_id', $data)) {
            SiteSetting::set(self::SETTING_GROUP_ID, $data['target_group_id'] ? trim($data['target_group_id']) : '');
        }
        if (array_key_exists('target_group_name', $data)) {
            SiteSetting::set(self::SETTING_GROUP_NAME, $data['target_group_name'] ? trim($data['target_group_name']) : '');
        }

        return $this->getSettings();
    }

    /**
     * Pindai koneksi pelanggan PPPoE dan deteksi area yang mengalami gangguan masal (nonaktif >= 50%).
     */
    public function scanAreaOutages(bool $forceAlert = false): array
    {
        $this->ensureTableExists();

        $settings = $this->getSettings();
        if (!$settings['enabled'] && !$forceAlert) {
            return [
                'status' => 'disabled',
                'message' => 'Peringatan gangguan area otomatis sedang dinonaktifkan.',
                'areas' => [],
                'incidents' => [],
            ];
        }

        // 1. Ambil router MikroTik aktif
        /** @var MasterMikrotik|null $router */
        $router = MasterMikrotik::query()->where('is_active', true)->first();
        if (!$router) {
            return [
                'status' => 'no_router',
                'message' => 'Tidak ada router MikroTik aktif yang terkonfigurasi.',
                'areas' => [],
                'incidents' => [],
            ];
        }

        // 2. Ambil sesi PPPoE aktif dari MikroTik + daftar akun yang di-isolir
        $activeMap = [];
        $isolirMap = []; // username (lowercase) => true jika profil MikroTik = 'isolir'
        try {
            $mikrotik = new MikroTikService(
                $router->host,
                $router->username,
                $router->password_encrypted,
                $router->port,
                6
            );
            $activeConnections = $mikrotik->getActivePPPoEConnections(true) ?? [];
            foreach ($activeConnections as $conn) {
                $u = strtolower(trim((string) ($conn['name'] ?? $conn['user'] ?? '')));
                if ($u !== '') {
                    $activeMap[$u] = true;
                }
            }

            // Ambil daftar akun yang di-isolir di MikroTik (profil = 'isolir')
            try {
                $isolatedSecrets = $mikrotik->getIsolatedSecrets(true) ?? [];
                foreach ($isolatedSecrets as $secret) {
                    $u = strtolower(trim((string) ($secret['name'] ?? $secret['user'] ?? '')));
                    if ($u !== '') {
                        $isolirMap[$u] = true;
                    }
                }
                Log::info('AreaOutageMonitorService: Ditemukan ' . count($isolirMap) . ' akun isolir di MikroTik.');
            } catch (\Throwable $isolirErr) {
                Log::warning('AreaOutageMonitorService: Gagal ambil isolir secrets: ' . $isolirErr->getMessage());
            }
        } catch (\Throwable $e) {
            Log::error('AreaOutageMonitorService: Gagal mengambil sesi PPPoE aktif: ' . $e->getMessage());
            return [
                'status' => 'error',
                'message' => 'Gagal terkoneksi ke MikroTik: ' . $e->getMessage(),
                'areas' => [],
                'incidents' => [],
            ];
        }

        if (!$activeMap) {
            return [
                'status' => 'error',
                'message' => 'Tidak ada sesi PPPoE terukur. Periksa koneksi MikroTik dan uplink sebelum menyimpulkan gangguan.',
                'areas' => [],
                'incidents' => [],
            ];
        }

        // 3. Ambil seluruh pelanggan aktif (bukan isolir dari DB) yang memiliki pppoe_username
        $customers = Customer::query()
            ->where('is_active', true)
            ->where('is_service_isolated', false)
            ->whereNotNull('pppoe_username')
            ->where('pppoe_username', '!=', '')
            ->get(['id', 'name', 'phone', 'pppoe_username', 'odp', 'odp_id', 'address', 'latitude', 'longitude']);

        // 4. Kelompokkan pelanggan berdasarkan kode area
        // Skip pelanggan yang akun PPPoE-nya terdaftar sebagai isolir di MikroTik
        $areas = [];
        foreach ($customers as $c) {
            $uname = strtolower(trim($c->pppoe_username));

            // Skip jika akun ini di-isolir di MikroTik (meski DB belum diupdate)
            if (isset($isolirMap[$uname])) {
                continue;
            }

            $code = self::extractAreaCode($c->pppoe_username);
            if (!$code) {
                continue;
            }

            if (!isset($areas[$code])) {
                $areas[$code] = [
                    'area_code' => $code,
                    'total' => 0,
                    'active_count' => 0,
                    'inactive_count' => 0,
                    'active_customers' => [],
                    'inactive_customers' => [],
                ];
            }

            $uname = strtolower(trim($c->pppoe_username));
            $isOnline = isset($activeMap[$uname]);

            $customerData = [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'pppoe_username' => $c->pppoe_username,
                'odp' => $c->odp,
                'odp_id' => $c->odp_id,
                'address' => $c->address,
                'latitude' => $c->latitude !== null ? (float) $c->latitude : null,
                'longitude' => $c->longitude !== null ? (float) $c->longitude : null,
                'is_online' => $isOnline,
            ];

            $areas[$code]['total']++;
            if ($isOnline) {
                $areas[$code]['active_count']++;
                $areas[$code]['active_customers'][] = $customerData;
            } else {
                $areas[$code]['inactive_count']++;
                $areas[$code]['inactive_customers'][] = $customerData;
            }
        }

        return $this->processAreas($areas, $settings, $customers->count(), $forceAlert);
    }

    public static function validGroupId(mixed $id): bool
    {
        return is_string($id) && strlen($id) <= 100 && preg_match('/^[0-9]+(?:-[0-9]+)?@g\.us$/D', $id) === 1;
    }

    private function sendAreaGroup(string $id, string $message): bool
    {
        try {
            $response = app(WhatsAppGatewayService::class)->send($id, $message, null, 30);
            if ($response->successful() && $response->json('success') === true) {
                return true;
            }
        } catch (\Throwable) {
            // Do not log the gateway payload or recipient.
        }
        Log::warning('Gateway belum mengonfirmasi peringatan grup gangguan area.');

        return false;
    }

    protected function processAreas(array $areas, array $settings, int $customerCount, bool $forceAlert): array
    {
        $groupId = $settings['auto_group_id'];
        $groupSent = $groupFailed = 0;
        $thresholdPercent = $settings['threshold_percent'];
        $minCustomers = $settings['min_customers'];
        $cooldownMinutes = $settings['cooldown_minutes'];
        $channel = app(NocOwnerChannel::class);
        $sent = 0;

        $alertedIncidents = [];
        $outageAreas = [];

        foreach ($areas as $code => $data) {
            $total = $data['total'];
            $inactiveCount = $data['inactive_count'];
            $activeCount = $data['active_count'];

            if ($total < $minCustomers) {
                continue;
            }

            $inactiveRatio = $inactiveCount / $total;
            $inactivePercent = round($inactiveRatio * 100, 1);

            $data['inactive_percent'] = $inactivePercent;
            $data['is_outage'] = $inactivePercent >= $thresholdPercent;

            if ($data['is_outage']) {
                $outageAreas[$code] = $data;

                // Cek cooldown
                $recentIncident = AreaOutageIncident::query()
                    ->where('area_code', $code)
                    ->where('alerted_at', '>=', now()->subMinutes($cooldownMinutes))
                    ->latest('id')->first();

                $new = !$recentIncident || $forceAlert;
                $incident = $recentIncident;
                if (!$new && (!$groupId || $incident->target_group_id || $incident->status !== 'detected')) {
                    continue;
                }
                $now = now();
                $diagnostic = $this->analyzeIncidentDiagnostic($code, $data, $areas);
                if ($new) {
                    $token = Str::random(32);
                    /** @var AreaOutageIncident $incident */
                    $incident = AreaOutageIncident::create([
                        'token' => $token,
                        'area_code' => $code,
                        'total_customers' => $total,
                        'active_customers_count' => $activeCount,
                        'inactive_customers_count' => $inactiveCount,
                        'inactive_customers_data' => $data['inactive_customers'],
                        'ai_diagnostic' => $diagnostic,
                        'status' => 'detected',
                        'target_group_id' => null,
                        'alerted_at' => $now,
                    ]);

                }

                // Retry only unconfirmed group delivery while this area still exceeds the threshold.
                if ($groupId) {
                    $summary = $this->buildWhatsAppAlertMessage($code, $total, $activeCount, $inactiveCount, $inactivePercent, $now, null, $diagnostic);
                    if ($this->sendAreaGroup($groupId, $summary)) {
                        $incident->target_group_id = $groupId;
                        $incident->save();
                        $groupSent++;
                    } else {
                        $groupFailed++;
                    }
                }

                if ($new) {
                    if ($channel->number()) {
                        $message = $this->buildWhatsAppAlertMessage($code, $total, $activeCount, $inactiveCount, $inactivePercent, $now, $incident->action_url, $diagnostic);
                        $message .= "\n".NocMapLink::create('Gangguan wilayah '.$code, $data['inactive_customers']);
                        if ($channel->send($message)) {
                            $sent++;
                            $incident->alert_message_sent = $message;
                            $incident->save();
                        }
                    }

                    $alertedIncidents[] = $incident;
                }
            }
        }

        return [
            'status' => 'success',
            'scanned_at' => now()->toIso8601String(),
            'total_customers_checked' => $customerCount,
            'total_areas' => count($areas),
            'outage_areas_count' => count($outageAreas),
            'new_incidents_created' => count($alertedIncidents),
            'alerts_sent' => $sent + $groupSent,
            'owner_alerts_sent' => $sent,
            'group_alerts_sent' => $groupSent,
            'group_alerts_failed' => $groupFailed,
            'incidents' => $alertedIncidents,
            'areas' => array_values($areas),
        ];
    }

    /**
     * Analisis diagnostik cerdas: Membedakan Kabel Fiber Putus vs Pemadaman Listrik PLN.
     * Evaluasi sebaran pelanggan offline antar-ODP & korelasi antar-wilayah.
     */
    public function analyzeIncidentDiagnostic(string $areaCode, array $areaData, array $allAreas = []): array
    {
        $inactive = $areaData['inactive_customers'] ?? [];
        $active = $areaData['active_customers'] ?? [];
        $total = (int) ($areaData['total'] ?? (count($inactive) + count($active)));
        $inactiveCount = (int) ($areaData['inactive_count'] ?? count($inactive));
        $activeCount = (int) ($areaData['active_count'] ?? count($active));
        $inactivePercent = $total > 0 ? round(($inactiveCount / $total) * 100, 1) : 0.0;

        // Kelompokkan ODP offline & online
        $inactiveByOdp = collect($inactive)->groupBy(function ($c) {
            $odp = trim((string) ($c['odp'] ?? ''));
            return $odp !== '' ? $odp : 'ODP Belum Terdata';
        })->map(fn($group) => $group->count());

        $activeByOdp = collect($active)->groupBy(function ($c) {
            $odp = trim((string) ($c['odp'] ?? ''));
            return $odp !== '' ? $odp : 'ODP Belum Terdata';
        })->map(fn($group) => $group->count());

        $allOdps = $inactiveByOdp->keys()->merge($activeByOdp->keys())->unique()->values();
        $affectedOdpCount = $inactiveByOdp->count();
        $totalOdpCount = $allOdps->count();

        // Cek korelasi area tetangga yang juga outage
        $otherOutages = collect($allAreas)
            ->filter(function ($a, $k) use ($areaCode) {
                $code = (string) ($a['area_code'] ?? $k);
                return $code !== $areaCode && !empty($a['is_outage']);
            })
            ->map(fn($a, $k) => (string) ($a['area_code'] ?? $k))
            ->values()
            ->all();

        // Cari ODP dengan pelanggan offline terbanyak
        $topOdp = $inactiveByOdp->sortDesc()->keys()->first() ?? 'ODP Terkait';
        $topOdpCount = (int) ($inactiveByOdp->get($topOdp) ?? 0);
        $topOdpShare = $inactiveCount > 0 ? round(($topOdpCount / $inactiveCount) * 100, 1) : 0;

        // Evaluasi Indikasi Gangguan
        if (!empty($otherOutages)) {
            // Skenario 1: Multi-wilayah padam bersamaan -> Sangat kuat indikasi PLN
            $probableCause = 'pemadaman_listrik';
            $causeTitle = 'Pemadaman Listrik PLN (Skala Wilayah)';
            $confidence = 95;
            $recommendedTemplate = 'listrik';
            $otherList = implode(', ', $otherOutages);
            $summary = "Terdeteksi pemadaman serentak pada beberapa area ({$areaCode} dan {$otherList}). Indikasi kuat padamnya gardu distribusi / transmisi listrik PLN.";
            $reasons = [
                "Multi-wilayah mengalami gangguan bersamaan ({$otherList})",
                "{$inactiveCount} dari {$total} pelanggan offline di area {$areaCode} ({$inactivePercent}%)",
                "Pola pemadaman tidak terbatas pada satu jalur kabel optik",
            ];
            $actions = [
                "Konfirmasi status pemadaman PLN melalui PIC warga atau aparat desa setempat sebelum mengirim teknisi.",
                "Gunakan template WhatsApp 'Listrik Padam' jika pelanggan menanyakan koneksi.",
                "Perangkat akan otomatis aktif kembali begitu pasokan listrik PLN normal.",
            ];
        } elseif ($affectedOdpCount === 1 && $totalOdpCount > 1 && $topOdp !== 'ODP Belum Terdata') {
            // Skenario 2: Hanya 1 ODP yang padam, ODP lain di area sama 100% online -> Indikasi Kabel Putus
            $probableCause = 'kabel_putus';
            $causeTitle = 'Kabel Fiber Putus / Gangguan Jalur ODP Spesifik';
            $confidence = 90;
            $recommendedTemplate = 'maintenance';
            $summary = "Gangguan terisolir khusus pada {$topOdp} ({$topOdpCount} pelanggan offline), sedangkan ODP lain di Dusun {$areaCode} tetap normal ({$activeCount} pelanggan online). Indikasi kuat kabel fiber feeder/distribusi ODP ini putus atau redaman drop drastis.";
            $reasons = [
                "100% pelanggan offline berada pada satu jalur ({$topOdp})",
                "ODP lain di Dusun {$areaCode} beroperasi normal tanpa kendala",
                "Bukan karakteristik pemadaman trafo listrik PLN",
            ];
            $actions = [
                "Kirim tim teknisi langsung ke jalur {$topOdp} membawa Optical Fault Locator / VFL dan Fusion Splicer.",
                "Periksa bentangan kabel fiber di tiang menuju {$topOdp} (antisipasi pohon tumbang atau kabel tersangkut kendaraan).",
                "Gunakan template WhatsApp 'Maintenance / Perbaikan' untuk pelanggan di {$topOdp}.",
            ];
        } elseif ($topOdpShare >= 80 && $affectedOdpCount <= 2 && $totalOdpCount > 2) {
            // Skenario 3: Konsentrasi dominan pada 1 ODP
            $probableCause = 'kabel_putus';
            $causeTitle = 'Indikasi Kabel Fiber / ODP Bermasalah';
            $confidence = 82;
            $recommendedTemplate = 'maintenance';
            $summary = "Mayoritas pelanggan offline ({$topOdpShare}%) terkonsentrasi di {$topOdp}, mengindikasikan kendala transmisi optik pada cabang jalur tersebut.";
            $reasons = [
                "Dominan offline ({$topOdpCount} pelanggan) berpusat di {$topOdp}",
                "ODP tetangga di wilayah yang sama mayoritas tetap terhubung aktif",
            ];
            $actions = [
                "Lakukan pengecekan redaman optical (OPM) pada ODP {$topOdp}.",
                "Siapkan tim splicing perbaikan jika ditemukan kabel putus.",
            ];
        } elseif ($affectedOdpCount >= 2) {
            // Skenario 4: Tersebar merata di banyak ODP dalam 1 area -> Indikasi Trafo PLN Padam
            $probableCause = 'pemadaman_listrik';
            $causeTitle = 'Pemadaman Listrik PLN (Tingkat Dusun/Trafo)';
            $confidence = 85;
            $recommendedTemplate = 'listrik';
            $odpNames = $inactiveByOdp->keys()->take(3)->implode(', ');
            $summary = "Pelanggan offline tersebar di {$affectedOdpCount} ODP berbeda ({$odpNames}). Karakteristik sebaran merata ini adalah pola umum saat trafo listrik PLN padam.";
            $reasons = [
                "Pelanggan offline tersebar di {$affectedOdpCount} ODP berbeda",
                "Jalur kabel optik yang berbeda padam secara serentak",
                "Sangat khas kejadian pemadaman listrik trafo PLN lokal",
            ];
            $actions = [
                "Hubungi pelanggan atau PIC warga untuk konfirmasi apakah listrik di lokasi padam.",
                "Jika PLN padam, tidak perlu kirim teknisi ke lapangan karena perangkat otomatis tersambung saat listrik hidup.",
                "Gunakan template pesan cepat 'Listrik Padam' untuk notifikasi pelanggan.",
            ];
        } else {
            // Skenario 5: Fallback bila data ODP belum lengkap
            $probableCause = $inactivePercent >= 80 ? 'pemadaman_listrik' : 'investigasi_lapangan';
            $causeTitle = $inactivePercent >= 80 ? 'Dugaan Pemadaman Listrik' : 'Perlu Investigasi Cepat';
            $confidence = 70;
            $recommendedTemplate = $inactivePercent >= 80 ? 'listrik' : 'umum';
            $summary = "Terdeteksi {$inactiveCount} pelanggan offline ({$inactivePercent}%) di area {$areaCode}. Perlu konfirmasi cepat status listrik di sekitar lokasi.";
            $reasons = [
                "Tingkat offline mencapai {$inactivePercent}%",
                "Data sebaran ODP terbatas untuk klasifikasi otomatis",
            ];
            $actions = [
                "Tanyakan status listrik ke salah satu pelanggan offline.",
                "Pantau apakah ada laporan lampu LOS merah dari pelanggan.",
            ];
        }

        return [
            'probable_cause' => $probableCause,
            'cause_title' => $causeTitle,
            'confidence_score' => $confidence,
            'summary' => $summary,
            'reasons' => $reasons,
            'recommended_actions' => $actions,
            'recommended_template' => $recommendedTemplate,
            'odp_distribution' => [
                'affected_odp_count' => $affectedOdpCount,
                'total_odp_count' => $totalOdpCount,
                'inactive_by_odp' => $inactiveByOdp->toArray(),
                'active_by_odp' => $activeByOdp->toArray(),
            ],
            'cross_area_correlation' => [
                'other_outage_areas' => $otherOutages,
            ],
            'analyzed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Susun teks pesan alert untuk grup WhatsApp (termasuk rekomendasi cerdas Smart NOC Advisor).
     */
    private function buildWhatsAppAlertMessage(
        string $areaCode,
        int $total,
        int $activeCount,
        int $inactiveCount,
        float $inactivePercent,
        Carbon $time,
        ?string $actionUrl,
        ?array $diagnostic = null
    ): string {
        $formattedTime = $time->copy()->timezone('Asia/Jakarta')->translatedFormat('d M Y, H:i') . ' WIB';

        $msg = "⚠️ *PERINGATAN GANGGUAN AREA MASSAL* ⚠️\n\n"
            . "Ditemukan indikasi gangguan koneksi pada area pelanggan:\n"
            . "📍 *Area / Dusun:* {$areaCode}\n"
            . "👥 *Total Pelanggan:* {$total} Pelanggan\n"
            . "🔴 *Nonaktif (Offline):* {$inactiveCount} Pelanggan ({$inactivePercent}%)\n"
            . "🟢 *Aktif (Online):* {$activeCount} Pelanggan\n"
            . "⏰ *Waktu Deteksi:* {$formattedTime}\n";

        if (!empty($diagnostic)) {
            $causeIcon = match ($diagnostic['probable_cause'] ?? '') {
                'pemadaman_listrik' => '⚡',
                'kabel_putus' => '🔧',
                default => '🔍',
            };
            $causeTitle = $diagnostic['cause_title'] ?? 'Analisis Lapangan';
            $score = $diagnostic['confidence_score'] ?? 80;
            $summary = $diagnostic['summary'] ?? '';
            $firstAction = $diagnostic['recommended_actions'][0] ?? 'Lakukan konfirmasi lapangan.';

            $msg .= "\n🧠 *SMART NOC DIAGNOSTIC ADVISOR:*\n"
                . "🎯 *Indikasi:* {$causeIcon} {$causeTitle} (Keyakinan: {$score}%)\n"
                . "📋 *Analisa:* {$summary}\n"
                . "💡 *Saran Tindakan:* {$firstAction}\n";
        }

        if ($actionUrl === null) {
            return $msg . "\nPeta jaringan (perlu login): " . url('/monitoring-maps');
        }

        $msg .= "\nSilakan tentukan tindakan melalui link berikut:\n"
            . "👉 {$actionUrl}";

        return $msg;
    }

    /**
     * Ambil data insiden berdasarkan token.
     */
    public function getIncidentByToken(string $token, bool $withRealtimeStatus = true): ?AreaOutageIncident
    {
        $this->ensureTableExists();

        /** @var AreaOutageIncident|null $incident */
        $incident = AreaOutageIncident::with('networkNotice')
            ->where('token', $token)
            ->first();

        if (!$incident) {
            return null;
        }

        if ($withRealtimeStatus) {
            $this->enrichIncidentRealtimeStatus($incident);
        }

        return $incident;
    }

    /**
     * Memperkaya data insiden dengan status koneksi MikroTik realtime dan koordinat GPS pelanggan terdampak.
     */
    public function enrichIncidentRealtimeStatus(AreaOutageIncident $incident): void
    {
        $recordedInactives = $incident->inactive_customers_data ?? [];
        if (!is_array($recordedInactives)) {
            $recordedInactives = [];
        }

        $customerIds = collect($recordedInactives)->pluck('id')->filter()->values()->all();
        $usernames = collect($recordedInactives)->pluck('pppoe_username')->filter()->map(fn($u) => strtolower(trim((string) $u)))->values()->all();

        $query = Customer::query();
        if (!empty($customerIds)) {
            $query->whereIn('id', $customerIds);
        } elseif (!empty($usernames)) {
            $query->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(pppoe_username)'), $usernames);
        } else {
            // Fallback jika tidak ada data snapshot
            $query->where('is_active', true)
                ->whereNotNull('pppoe_username')
                ->where('pppoe_username', '!=', '');
        }

        $dbCustomers = $query->select(['id', 'name', 'phone', 'pppoe_username', 'odp', 'odp_id', 'address', 'latitude', 'longitude', 'is_active', 'is_service_isolated'])
            ->get();

        $dbCustomerById = $dbCustomers->keyBy('id');
        $dbCustomerByUsername = $dbCustomers->keyBy(fn($c) => strtolower(trim((string) $c->pppoe_username)));

        // Ambil sesi PPPoE aktif dari MikroTik
        $activeMap = [];
        try {
            $router = MasterMikrotik::query()->where('is_active', true)->first();
            if ($router) {
                $mikrotik = new MikroTikService(
                    $router->host,
                    $router->username,
                    $router->password_encrypted,
                    $router->port,
                    5
                );
                $activeConnections = $mikrotik->getActivePPPoEConnections(true) ?? [];
                foreach ($activeConnections as $conn) {
                    $u = strtolower(trim((string) ($conn['name'] ?? $conn['user'] ?? '')));
                    if ($u !== '') {
                        $activeMap[$u] = [
                            'ip' => $conn['address'] ?? null,
                            'uptime' => $conn['uptime'] ?? null,
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning("AreaOutageMonitorService enrich realtime check failed: " . $e->getMessage());
        }

        $realtimeCustomers = [];
        $currentOnlineCount = 0;
        $currentOfflineCount = 0;

        // Jika recorded inactives kosong, fallback ke list dari database yang cocok kode areanya
        $itemsToProcess = !empty($recordedInactives) ? $recordedInactives : $dbCustomers->toArray();

        foreach ($itemsToProcess as $item) {
            $id = $item['id'] ?? null;
            $unameRaw = $item['pppoe_username'] ?? '';
            $unameLower = strtolower(trim((string) $unameRaw));

            $dbCust = null;
            if ($id && isset($dbCustomerById[$id])) {
                $dbCust = $dbCustomerById[$id];
            } elseif ($unameLower && isset($dbCustomerByUsername[$unameLower])) {
                $dbCust = $dbCustomerByUsername[$unameLower];
            }

            $finalUsername = $dbCust?->pppoe_username ?? $unameRaw;
            $normUser = strtolower(trim((string) $finalUsername));
            $isOnline = ($normUser !== '' && isset($activeMap[$normUser]));

            $lat = $dbCust?->latitude !== null ? (float) $dbCust->latitude : (isset($item['latitude']) && $item['latitude'] !== null ? (float) $item['latitude'] : null);
            $lng = $dbCust?->longitude !== null ? (float) $dbCust->longitude : (isset($item['longitude']) && $item['longitude'] !== null ? (float) $item['longitude'] : null);

            $rawPhone = (string) ($dbCust?->phone ?? $item['phone'] ?? '');
            $maskedPhone = $rawPhone !== '' && strlen($rawPhone) > 6
                ? substr($rawPhone, 0, 4) . str_repeat('*', max(strlen($rawPhone) - 7, 2)) . substr($rawPhone, -3)
                : $rawPhone;

            $custData = [
                'id' => $dbCust?->id ?? $id,
                'name' => $dbCust?->name ?? $item['name'] ?? 'Pelanggan',
                'phone' => $maskedPhone,
                'pppoe_username' => $finalUsername,
                'odp' => $dbCust?->odp ?? $item['odp'] ?? '',
                'address' => $dbCust?->address ?? $item['address'] ?? '',
                'latitude' => $lat,
                'longitude' => $lng,
                'is_online' => $isOnline,
                'ip_address' => null,
                'uptime' => $isOnline ? ($activeMap[$normUser]['uptime'] ?? null) : null,
            ];

            if ($isOnline) {
                $currentOnlineCount++;
            } else {
                $currentOfflineCount++;
            }

            $realtimeCustomers[] = $custData;
        }

        $totalIncident = count($realtimeCustomers);
        $recoveryPercent = $totalIncident > 0 ? round(($currentOnlineCount / $totalIncident) * 100, 1) : 0;

        $realtimeSummary = [
            'total_incident_customers' => $totalIncident,
            'current_online_count' => $currentOnlineCount,
            'current_offline_count' => $currentOfflineCount,
            'recovery_rate_percent' => $recoveryPercent,
            'last_checked_at' => now()->toIso8601String(),
            'with_coordinates_count' => collect($realtimeCustomers)->filter(fn($c) => $c['latitude'] !== null && $c['longitude'] !== null)->count(),
        ];

        // Set dynamic attributes on incident
        $incident->setAttribute('realtime_customers', $realtimeCustomers);
        $incident->setAttribute('realtime_summary', $realtimeSummary);

        // Jika ai_diagnostic belum ada pada insiden ini, hitung dan simpan
        if (empty($incident->ai_diagnostic)) {
            $areaData = [
                'area_code' => $incident->area_code,
                'total' => $totalIncident,
                'inactive_count' => $currentOfflineCount,
                'active_count' => $currentOnlineCount,
                'inactive_customers' => collect($realtimeCustomers)->filter(fn($c) => !$c['is_online'])->values()->all(),
                'active_customers' => collect($realtimeCustomers)->filter(fn($c) => $c['is_online'])->values()->all(),
            ];
            $diagnostic = $this->analyzeIncidentDiagnostic($incident->area_code, $areaData);
            $incident->ai_diagnostic = $diagnostic;
            try {
                $incident->saveQuietly();
            } catch (\Throwable $e) {}
        }
    }

    /**
     * Pilihan 1: Tandai Gangguan (Pemadaman Listrik / Maintenance Jaringan).
     */
    public function markIncidentNotice(AreaOutageIncident $incident, string $type, ?string $notes = null, ?User $user = null): NetworkNotice
    {
        $typeLabel = match ($type) {
            'pemadaman_listrik' => 'Pemadaman Listrik',
            'maintenance_jaringan' => 'Maintenance Jaringan',
            default => 'Gangguan Massal',
        };

        $noticeType = $type === 'maintenance_jaringan' ? 'maintenance' : 'gangguan';
        $noticeTitle = "Gangguan Area {$incident->area_code}: {$typeLabel}";
        $noticeMessage = $notes && trim($notes) !== ''
            ? trim($notes)
            : "Saat ini sedang terjadi {$typeLabel} pada area {$incident->area_code} yang berdampak pada {$incident->inactive_customers_count} pelanggan. Tim teknisi sedang memantau kondisi jaringan.";

        // Buat atau update NetworkNotice
        if ($incident->network_notice_id && $incident->networkNotice) {
            $notice = $incident->networkNotice;
            $notice->update([
                'title' => $noticeTitle,
                'message' => $noticeMessage,
                'type' => $noticeType,
                'severity' => 'high',
                'is_mass' => true,
                'affected_area' => "Area {$incident->area_code}",
                'is_active' => true,
            ]);
        } else {
            $notice = NetworkNotice::create([
                'title' => $noticeTitle,
                'message' => $noticeMessage,
                'type' => $noticeType,
                'severity' => 'high',
                'is_mass' => true,
                'affected_area' => "Area {$incident->area_code}",
                'affected_odp' => null,
                'start_time' => now(),
                'end_time' => null,
                'is_active' => true,
                'created_by' => $user?->id,
            ]);
        }

        $incident->update([
            'incident_type' => $type,
            'incident_notes' => $notes,
            'network_notice_id' => $notice->id,
            'status' => 'marked_notice',
            'action_taken_at' => now(),
            'action_taken_by' => $user?->id,
        ]);

        return $notice;
    }

    /**
     * Pilihan 2: Kirim Pesan Gangguan ke Pelanggan yang Tidak Aktif.
     */
    public function notifyInactiveCustomers(
        AreaOutageIncident $incident,
        string $messageTemplate,
        ?array $selectedCustomerIds = null
    ): array {
        $inactiveCustomers = $incident->inactive_customers_data ?? [];
        if (!is_array($inactiveCustomers) || count($inactiveCustomers) === 0) {
            return [
                'success' => false,
                'message' => 'Tidak ada data pelanggan nonaktif pada insiden ini.',
                'sent_count' => 0,
                'failed_count' => 0,
            ];
        }

        // Filter pelanggan yang dipilih jika ada
        if ($selectedCustomerIds !== null && count($selectedCustomerIds) > 0) {
            $idMap = array_flip($selectedCustomerIds);
            $targets = array_filter($inactiveCustomers, fn($c) => isset($idMap[$c['id'] ?? null]));
        } else {
            $targets = $inactiveCustomers;
        }

        $recipients = [];
        foreach ($targets as $cust) {
            $phone = $cust['phone'] ?? '';
            if ($phone && $phone !== '0') {
                $recipients[] = [
                    'id' => $cust['id'],
                    'name' => $cust['name'] ?? 'Pelanggan',
                    'phone' => $phone,
                ];
            }
        }

        if (count($recipients) === 0) {
            return [
                'success' => false,
                'message' => 'Tidak ada nomor telepon valid pada pelanggan yang dipilih.',
                'sent_count' => 0,
                'failed_count' => 0,
            ];
        }

        $sentCount = 0;
        $failedCount = 0;

        try {
            $response = app(WhatsAppGatewayService::class)->sendBulk($recipients, $messageTemplate, 1500, 120);

            $json = $response->json();
            $results = $json['results'] ?? [];

            foreach ($results as $res) {
                $isOk = $res['success'] ?? false;
                if ($isOk) {
                    $sentCount++;
                } else {
                    $failedCount++;
                }

                NotificationLog::create([
                    'customer_id' => null,
                    'phone' => $res['phone'] ?? '',
                    'message' => $messageTemplate,
                    'notice_id' => $incident->network_notice_id,
                    'status' => $isOk ? 'sent' : 'failed',
                    'error' => $res['error'] ?? null,
                    'sent_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('AreaOutageMonitorService: Gagal kirim notifikasi broadcast: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Gagal menghubungi WhatsApp Gateway: ' . $e->getMessage(),
                'sent_count' => 0,
                'failed_count' => count($recipients),
            ];
        }

        $incident->update([
            'status' => 'notified_customers',
            'action_taken_at' => now(),
        ]);

        return [
            'success' => true,
            'message' => "Pesan berhasil diproses ke {$sentCount} pelanggan (" . ($failedCount > 0 ? "{$failedCount} gagal" : "semua sukses") . ").",
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
        ];
    }
}
