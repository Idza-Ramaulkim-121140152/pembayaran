<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\Cache;

class ProactiveNocMonitorService
{
    public const CRITICAL_RX_THRESHOLD = -27.5;

    public function __construct(
        private NocCustomerSignals $signals,
        private NocUplinkService $uplink,
        private NocOwnerChannel $channel,
    ) {}

    public function scanAndAlert(bool $sendWa = true, bool $ignoreCooldown = false): array
    {
        $owner = $this->channel->number();
        $data = $this->signals->read($sendWa);
        $wan = $this->uplink->sample($sendWa);
        $groups = $data['groups'];
        unset($data['groups']);
        $alerts = [];
        $clusters = 0;
        $shared = [];
        foreach ($groups as $group) {
            $port = $group['point']->odpBox?->pon_port_id;
            if ($port && count($group['offline']) >= 2) {
                $shared[$port] = ($shared[$port] ?? 0) + 1;
            }
        }

        if (!$data['pppoe_available'] && !$data['acs_available']) {
            $alerts[] = [
                'key' => 'missing-sources',
                'body' => "*Data jaringan tidak tersedia · pusat monitoring*\nTidak ada sesi PPPoE dan data ONT yang cocok. "
                    ."Dugaan: pembacaan MikroTik atau GenieACS gagal, atau koneksi pusat terputus.\n"
                    .'Periksa daya, akses router dan status GenieACS. Dampak pelanggan belum terverifikasi.',
            ];
        } elseif (!$data['pppoe_available'] && ($data['pppoe_lost'] || Cache::has('field:pppoe_warning'))) {
            $alerts[] = [
                'key' => 'missing-pppoe',
                'body' => "*MikroTik utama · PPPoE kosong*\n".Cache::get('field:pppoe_warning', 'Semua sesi yang sebelumnya terukur menghilang. Periksa daya, akses MikroTik dan uplink.')
                    ."\nDugaan: akses router gagal atau sesi terputus. Bandingkan dengan status OLT.",
            ];
        }
        if ($wan['alert']) {
            $alerts[] = $wan['alert'];
        }
        foreach ($groups as $key => $group) {
            $count = count($group['offline']);
            $isCluster = $count >= 2;
            $clusters += (int) $isCluster;
            if (!$isCluster && !$group['weak'] && !$group['trends']) {
                continue;
            }
            $point = $group['point'];
            $port = $point->odpBox?->pon_port_id;
            $samePon = $isCluster && $port && ($shared[$port] ?? 0) > 1;
            $details = [];
            if ($isCluster) {
                $lost = count($group['lost']);
                $details[] = "$count dari {$group['total']} titik terindikasi offline. Sesi PPPoE baru terputus: $lost.";
                if (!$lost) {
                    $details[] = 'ONT tidak melapor ke GenieACS. Konfirmasi sesi dan daya sebelum kunjungan.';
                }
            }
            $identities = [];
            foreach (array_merge($group['weak'], $group['trends']) as $item) {
                $c = $item['customer'];
                $identities[] = $c->id.(isset($item['drop']) ? '-trend' : '-critical');
                $change = isset($item['drop']) ? "turun {$item['drop']} dB" : (($item['last'] ?? false) ? 'nilai terakhir' : 'kritis');
                $details[] = "• {$c->name} · RX {$item['rx']} dBm ($change)";
            }
            if ($isCluster) {
                foreach ($group['offline'] as $offline) {
                    $identities[] = $offline->id.'-offline';
                }
            }
            sort($identities);
            [$cause, $action] = match (true) {
                $samePon => ['Beberapa ODP pada PON yang sama terdampak. Kemungkinan gangguan pada jalur bersama.',
                    'Periksa alarm port OLT dan status ODP lain di PON ini. Bandingkan dengan PON sebelah.'],
                $isCluster && !$group['weak'] && !$group['trends'] => ['Daya lingkungan, jalur distribusi atau pelaporan ONT terganggu.',
                    'Bandingkan ODP tetangga, alarm LOS dan dying gasp serta ketersediaan daya di lokasi.'],
                $isCluster => ['Sinyal optik lemah pada area terdampak. Periksa kemungkinan kendala distribusi.',
                    'Bandingkan RX antar-ONT, alarm OLT dan kondisi splitter sebelum menentukan titik perbaikan.'],
                default => ['Pelemahan sinyal optik pada sambungan pelanggan, konektor atau splitter.',
                    'Bandingkan RX dengan ONT tetangga dan riwayat sebelumnya. Jadwalkan pemeriksaan jika penurunan berlanjut.'],
            };
            $reference = $isCluster ? $point : ($group['weak'][0]['customer'] ?? $group['trends'][0]['customer']);
            $location = $this->location($reference, $group['label'], $isCluster);
            $level = $samePon ? 'Jalur bersama' : ($isCluster ? 'Indikasi gangguan' : 'Peringatan optik');
            $alerts[] = [
                'key' => $key.'|'.$level.'|'.$count.'|'.implode(',', $identities),
                'map_title' => $level.' · '.$group['label'],
                'points' => array_merge(
                    $isCluster ? $group['offline'] : [],
                    array_column($group['weak'], 'customer'),
                    array_column($group['trends'], 'customer')
                ),
                'body' => "*$level* · $location\n".implode("\n", array_slice($details, 0, 8))
                    .(count($details) > 8 ? "\n+".(count($details) - 8).' temuan lain' : '')
                    ."\nDugaan: $cause\nRekomendasi: $action",
                'priority' => $samePon ? 1 : ($isCluster ? 2 : 3),
            ];
        }

        $data += [
            'cluster_anomalies_count' => $clusters, 'owner_configured' => $owner !== null,
            'alerts_sent' => 0, 'wan_metrics' => $wan['metrics'], 'wan_warnings' => $wan['warnings'],
            'wan_problems' => $wan['problems'],
        ];
        if (!$alerts) {
            return $data + ['status' => $data['pppoe_available'] && $data['acs_available'] ? 'healthy' : 'partial_data'];
        }

        usort($alerts, fn ($a, $b) => ($a['priority'] ?? 0) <=> ($b['priority'] ?? 0));
        $header = "*NOC · Peringatan internal pemilik*\n".now('Asia/Jakarta')->format('d/m/Y H:i')." WIB";
        if ($data['traffic_mbps'] !== null) {
            $header .= "\nTrafik gabungan dua arah: {$data['traffic_mbps']} Mbps dari {$data['traffic_sessions']} sesi terukur.";
        }
        $bodies = $keys = [];
        foreach ($alerts as $alert) {
            $key = 'noc:sent:'.hash('sha256', $owner.'|'.$alert['key']);
            if ($sendWa && !$ignoreCooldown && Cache::has($key)) {
                continue;
            }
            $body = $alert['body'];
            if ($sendWa && $owner && !empty($alert['points'])) {
                $body .= NocMapLink::create($alert['map_title'], $alert['points']);
            }
            if ($bodies && mb_strlen(implode("\n\n", $bodies).$body) > 3400) {
                break; // Unsent locations remain eligible on the next scan.
            }
            $bodies[] = $body;
            $keys[] = $key;
        }
        if (!$bodies) {
            return $data + ['status' => 'cooldown_active'];
        }
        $message = $header."\n\n".implode("\n\n", $bodies)."\n\n".url('/monitoring?tab=prioritas');
        if (!$sendWa) {
            return $data + ['status' => 'dry_run', 'message' => $message];
        }
        if (!$owner) {
            return $data + ['status' => 'owner_not_configured'];
        }
        if (!$this->channel->send($message)) {
            return $data + ['status' => 'send_failed'];
        }
        foreach ($keys as $key) {
            Cache::put($key, true, now()->addHours(3));
        }
        $data['alerts_sent'] = 1;

        return $data + ['status' => 'alert_generated', 'message' => $message];
    }

    private function location(Customer $customer, string $label, bool $cluster): string
    {
        $odp = $customer->odpBox;
        $area = implode(', ', array_filter([
            $odp?->desa?->name ?? $customer->desa?->name,
            $odp?->kecamatan?->name ?? $customer->kecamatan?->name,
        ]));
        $path = implode(' / ', array_filter([$odp?->olt?->name, $odp?->ponPort?->name]));
        $text = implode(' · ', array_filter([$label, $area, $path]));
        $pin = !$cluster && (float) $customer->latitude && (float) $customer->longitude ? $customer : $odp;
        if ($pin && (float) $pin->latitude && (float) $pin->longitude && abs($pin->latitude) <= 90 && abs($pin->longitude) <= 180) {
            $kind = $pin === $customer ? 'Pelanggan' : 'ODP';
            $text .= "\n$kind: https://maps.google.com/?q={$pin->latitude},{$pin->longitude}";
        } else {
            $text .= ' · GPS belum tersedia';
        }

        return $text;
    }
}
