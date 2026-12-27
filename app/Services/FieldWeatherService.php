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
    private function villageCatalog(): array
    {
        $catalog = [];
        foreach (file(resource_path('lampung-selatan.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $row) {
            [$code, $district, $village] = explode('|', $row);
            $catalog[$this->key($district).'/'.$this->key($village)] = compact('code', 'district', 'village');
        }

        $matches = [];
        foreach (MasterWilayahDesa::with('kecamatan:id,name')->get() as $desa) {
            $key = $this->key((string) $desa->kecamatan?->name).'/'.$this->key($desa->name);
            $matches[$desa->id] = $catalog[$key] ?? [
                'village' => $desa->name, 'district' => $desa->kecamatan?->name, 'code' => null,
            ];
        }

        return $matches;
    }

    public function coverage(bool $withMap = false): array
    {
        $villages = $this->villageCatalog();
        $map = [];
        $active = $withMap && !Cache::has('field:pppoe_warning') ? Cache::get('field:active_sessions', []) : [];
        $areas = [];
        $unmatched = 0;
        foreach (['odps' => Odp::query(), 'customers' => Customer::query()] as $kind => $query) {
            $query->whereBetween('latitude', [-90, 90])->whereBetween('longitude', [-180, 180])
                ->where('latitude', '!=', 0)->where('longitude', '!=', 0);
            $columns = $kind === 'odps' ? ['nama'] : ['name', 'odp_id', 'odp', 'pppoe_username', 'is_active', 'is_service_isolated'];
            $points = $withMap
                ? $query->get(array_merge(['id', 'desa_id', 'latitude', 'longitude'], $columns))
                : $query->selectRaw('desa_id, COUNT(*) as points')->groupBy('desa_id')->get();
            foreach ($points as $point) {
                $match = $villages[$point->desa_id] ?? null;
                $count = $withMap ? 1 : $point->points;
                if ($withMap) {
                    $customer = $kind === 'customers';
                    $login = $customer ? strtolower(trim((string) $point->pppoe_username)) : '';
                    $map[] = [
                        'id' => $point->id,
                        'type' => $customer ? 'customer' : 'odp',
                        'name' => $customer ? $point->name : $point->nama,
                        'lat' => (float) $point->latitude,
                        'lng' => (float) $point->longitude,
                        'odp_id' => $customer ? $point->odp_id : null,
                        'odp_name' => $customer ? $point->getRawOriginal('odp') : null,
                        'online' => $login && $active && $point->is_active && !$point->is_service_isolated
                            ? isset($active[$login]) : null,
                        'village' => $match['village'] ?? null,
                        'district' => $match['district'] ?? null,
                        'code' => $match['code'] ?? null,
                    ];
                }
                if (empty($match['code'])) {
                    $unmatched += $count;
                    continue;
                }
                $code = $match['code'];
                $areas[$code] ??= $match + ['odps' => 0, 'customers' => 0];
                $areas[$code][$kind] += $count;
            }
        }
        ksort($areas);

        return ['areas' => array_values($areas), 'unmatched' => $unmatched] + ($withMap ? ['points' => $map] : []);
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

    public function outlook(bool $withMap = false): array
    {
        $coverage = $this->coverage($withMap);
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
