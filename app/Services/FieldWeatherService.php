<?php

namespace App\Services;

use App\Support\HttpTrust;
use App\Models\Customer;
use App\Models\MasterWilayahDesa;
use App\Models\Odp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FieldWeatherService
{
    private function key(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($name));
    }

    // Match map points locally. Only a public administrative code goes to BMKG.
    public function coverage(): array
    {
        $catalog = [];
        foreach (file(resource_path('lampung-selatan.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $row) {
            [$code, $district, $village] = explode('|', $row);
            $catalog[$this->key($district).'/'.$this->key($village)] = compact('code', 'district', 'village');
        }

        $villages = MasterWilayahDesa::with('kecamatan:id,name')->get()->keyBy('id');
        $areas = [];
        $unmatched = 0;
        foreach (['odps' => Odp::query(), 'customers' => Customer::query()] as $kind => $query) {
            $points = $query->whereNotNull('latitude')->whereNotNull('longitude')
                ->selectRaw('desa_id, COUNT(*) as points')->groupBy('desa_id')->get();
            foreach ($points as $point) {
                $desa = $villages->get($point->desa_id);
                $key = $this->key((string) $desa?->kecamatan?->name).'/'.$this->key((string) $desa?->name);
                $match = $catalog[$key] ?? null;
                if (!$match) {
                    $unmatched += $point->points;
                    continue;
                }
                $code = $match['code'];
                $areas[$code] ??= $match + ['odps' => 0, 'customers' => 0];
                $areas[$code][$kind] += $point->points;
            }
        }
        ksort($areas);

        return ['areas' => array_values($areas), 'unmatched' => $unmatched];
    }

    public function refresh(): int
    {
        $attempts = 0;
        foreach ($this->coverage()['areas'] as $area) {
            $code = $area['code'];
            $key = "field-weather:$code";
            if (Cache::has("$key:next") || !Cache::add("$key:next", true, now()->addMinutes(20))) {
                continue;
            }
            try {
                $json = Http::acceptJson()->withOptions(HttpTrust::options())->timeout(5)
                    ->get("https://www.bmkg.go.id/publik/cuaca/$code")->throw()->json();
                if (($json['lokasi']['adm4'] ?? '') !== $code) {
                    throw new \UnexpectedValueException('Kode desa tidak cocok.');
                }
                $slots = [];
                foreach (data_get($json, 'data.0.cuaca', []) as $day) {
                    foreach ($day as $slot) {
                        if (empty($slot['utc_datetime']) || empty($slot['weather_desc'])) {
                            continue;
                        }
                        $time = CarbonImmutable::parse($slot['utc_datetime'], 'UTC');
                        if ($time->isFuture()) {
                            $slots[$time->timestamp] = $slot['weather_desc'];
                        }
                    }
                }
                if (!$slots) {
                    throw new \UnexpectedValueException('Tidak ada prakiraan mendatang.');
                }
                ksort($slots);
                Cache::put($key, ['slots' => $slots, 'fetched_at' => now()->toIso8601String()], now()->addHours(12));
                Cache::put("$key:next", true, now()->addHours(3));
            } catch (\Throwable $error) {
                Log::warning("Prakiraan BMKG $code tidak tersedia", ['reason' => $error->getMessage()]);
            }
            if (++$attempts >= 10) {
                break;
            }
        }

        return $attempts;
    }

    public function outlook(): array
    {
        $coverage = $this->coverage();
        $now = now()->timestamp;
        foreach ($coverage['areas'] as &$area) {
            $cache = Cache::get('field-weather:'.$area['code']);
            $area['fetched_at'] = $cache['fetched_at'] ?? null;
            $area['forecast'] = [];
            foreach ($cache['slots'] ?? [] as $time => $description) {
                if ($time >= $now && $time <= $now + 12 * 3600) {
                    $area['forecast'][] = [
                        'time' => CarbonImmutable::createFromTimestamp($time, 'Asia/Jakarta')->format('d/m H:i'),
                        'description' => $description,
                        'attention' => (bool) preg_match('/petir|lebat|badai|kilat/i', $description),
                    ];
                }
            }
        }

        return $coverage;
    }
}
