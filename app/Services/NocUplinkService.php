<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class NocUplinkService
{
    public function sample(bool $persist): array
    {
        $interface = trim((string) config('mikrotik.noc_interface'));
        $target = trim((string) config('mikrotik.noc_ping_ip'));
        $metrics = [];
        $warnings = [];
        $problems = [];
        $base = 'noc:wan:'.sha1($interface.'|'.$target);

        if ($interface !== '') {
            try {
                $port = collect(app(MikroTikService::class)->getInterfaces(true, true))->firstWhere('name', $interface);
                if (!$port) {
                    throw new \RuntimeException('Interface tidak ditemukan.');
                }
                if (($port['running'] ?? null) === false) {
                    $problems[] = 'Interface tidak aktif';
                }
                $current = ['at' => now()->timestamp, 'rx' => $port['rx_bytes'], 'tx' => $port['tx_bytes']];
                $previous = Cache::get("$base:bytes");
                $seconds = $current['at'] - ($previous['at'] ?? 0);
                foreach (['rx' => 'unduh', 'tx' => 'unggah'] as $key => $label) {
                    if ($seconds < 60 || $seconds > 900 || !isset($previous[$key], $current[$key])
                        || $current[$key] < $previous[$key]) {
                        continue;
                    }
                    $mbps = ($current[$key] - $previous[$key]) * 8 / $seconds / 1000000;
                    $capacity = (float) config("mikrotik.noc_{$key}_mbps");
                    $metrics[] = $label.' '.round($mbps, 1).' Mbps'.($capacity > 0 ? ' dari '.$capacity : '');
                    if ($capacity > 0 && $mbps >= 0.9 * $capacity) {
                        $problems[] = "Pemakaian $label mencapai 90% atau lebih";
                    }
                }
                if ($persist && $seconds >= 60) {
                    Cache::put("$base:bytes", $current, now()->addMinutes(16));
                }
            } catch (\Throwable $e) {
                Log::warning('NOC gagal membaca interface', ['error' => $e->getMessage()]);
                $warnings[] = 'Statistik interface tidak tersedia';
            }
        }

        if ($target !== '') {
            try {
                if (!filter_var($target, FILTER_VALIDATE_IP)) {
                    throw new \InvalidArgumentException('IP tidak valid.');
                }
                $rows = app(MikroTikService::class)->command('/ping', [
                    'address' => $target, 'count' => '5', 'interval' => '300ms',
                ]);
                $last = end($rows);
                if ((int) ($last['sent'] ?? 0) !== 5 || !is_numeric($last['received'] ?? null)
                    || $last['received'] < 0 || $last['received'] > 5) {
                    throw new \RuntimeException('Hasil ping tidak lengkap.');
                }
                $loss = (5 - (int) $last['received']) * 20;
                $ms = $this->milliseconds((string) ($last['avg-rtt'] ?? ''));
                $metrics[] = "Ping $target · loss $loss%".($ms !== null ? " · rata-rata $ms ms" : '');
                if ($loss >= 20 || $ms >= 100) {
                    $problems[] = 'Kualitas jalur ke target menurun';
                }
            } catch (\Throwable $e) {
                Log::warning('NOC gagal mengukur ping', ['error' => $e->getMessage()]);
                $warnings[] = 'Pengukuran ping tidak tersedia';
            }
        }

        $previous = Cache::get("$base:problems", []);
        $confirmed = array_intersect($problems, $previous['items'] ?? []);
        if ($persist && now()->timestamp - ($previous['at'] ?? 0) >= 60) {
            Cache::put("$base:problems", ['items' => $problems, 'at' => now()->timestamp], now()->addMinutes(12));
        }
        $immediate = in_array('Interface tidak aktif', $problems, true);
        $alert = null;
        if ($immediate || ($confirmed && now()->timestamp - $previous['at'] >= 60)) {
            $alert = [
                'key' => $base.':'.implode('|', $problems),
                'body' => "*Uplink · MikroTik utama* ".($interface ?: '(rute aktif)')."\n"
                    .implode('. ', $problems).'. '.implode(' · ', $metrics)."\n"
                    ."Dugaan: link lokal, kapasitas, jalur transit atau target ping.\n"
                    .'Periksa status WAN, grafik trafik dan bandingkan dengan target kedua sebelum eskalasi.',
            ];
        }

        return compact('metrics', 'warnings', 'problems', 'alert');
    }

    private function milliseconds(string $duration): ?float
    {
        if (preg_match('/^(\d+):(\d+):(\d+(?:\.\d+)?)$/', $duration, $m)) {
            return round(($m[1] * 3600 + $m[2] * 60 + $m[3]) * 1000, 2);
        }
        if ($duration !== '' && preg_match('/^(?:(\d+)s)?(?:(\d+(?:\.\d+)?)ms)?(?:(\d+)us)?$/', $duration, $m)) {
            return round((float) ($m[1] ?? 0) * 1000 + (float) ($m[2] ?? 0) + (float) ($m[3] ?? 0) / 1000, 2);
        }

        return null;
    }
}
