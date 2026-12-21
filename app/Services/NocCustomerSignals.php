<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class NocCustomerSignals
{
    public function __construct(private GenieAcsService $acs, private MikroTikService $router) {}

    public function read(bool $persist): array
    {
        try {
            $summary = $this->acs->getAllDevicesSummary();
        } catch (\Throwable $e) {
            Log::warning('NOC: GenieACS tidak dapat dibaca', ['error' => $e->getMessage()]);
            $summary = [];
        }
        try {
            $sessions = collect($this->router->getActivePPPoEConnections())
                ->filter(fn ($row) => !empty($row['name']) && in_array(strtolower($row['service'] ?? 'pppoe'), ['pppoe', ''], true))
                ->keyBy(fn ($row) => strtolower(trim($row['name'])));
        } catch (\Throwable $e) {
            Log::warning('NOC: PPPoE tidak dapat dibaca', ['error' => $e->getMessage()]);
            $sessions = collect();
        }
        // Some RouterOS versions only expose byte counters on dynamic PPPoE interfaces.
        $interfaces = [];
        if ($sessions->contains(fn ($s) => !isset($s['total_bytes']) && !isset($s['bytes_in'], $s['bytes_out']))) {
            try {
                foreach ($this->router->getInterfaces(true) as $port) {
                    if (($port['running'] ?? false) && isset($port['rx_bytes'], $port['tx_bytes'])
                        && preg_match('/^<pppoe-(.+)>$/i', $port['name'] ?? '', $m)) {
                        $interfaces[strtolower($m[1])] = $port['rx_bytes'] + $port['tx_bytes'];
                    }
                }
            } catch (\Throwable) {
                Log::warning('NOC: statistik interface PPPoE tidak tersedia.');
            }
        }
        $byId = $byUser = [];
        foreach ($summary['devices'] ?? $summary as $device) {
            if (!is_array($device) || !($device['has_genieacs'] ?? true) || ($device['is_unassigned'] ?? false)) {
                continue;
            }
            if (!empty($device['customer']['id'])) {
                $byId[$device['customer']['id']] = $device;
            } elseif (!empty($device['pppoe_username'])) {
                $byUser[strtolower(trim($device['pppoe_username']))] = $device;
            }
        }

        $customers = Customer::query()->where('is_active', true)->where('is_service_isolated', false)
            ->with(['odpBox:id,nama,latitude,longitude,desa_id,kecamatan_id,olt_id,pon_port_id',
                'odpBox.desa:id,name', 'odpBox.kecamatan:id,name', 'odpBox.olt:id,name', 'odpBox.ponPort:id,name',
                'desa:id,name', 'kecamatan:id,name'])
            ->get(['id', 'name', 'area_code', 'odp', 'odp_id', 'pppoe_username', 'latitude', 'longitude', 'desa_id', 'kecamatan_id']);
        $legacy = $customers->filter(fn ($c) => !$c->odp_id)->map(fn ($c) => $c->getRawOriginal('odp'))->filter()->unique();
        if ($legacy->isNotEmpty()) {
            $boxes = \App\Models\Odp::with(['desa:id,name', 'kecamatan:id,name', 'olt:id,name', 'ponPort:id,name'])
                ->whereIn('nama', $legacy)->get()->groupBy('nama');
            foreach ($customers as $customer) {
                $matches = $boxes->get($customer->getRawOriginal('odp'));
                if (!$customer->odp_id && $matches?->count() === 1) {
                    $customer->setRelation('odpBox', $matches->first());
                }
            }
        }
        $validPppoe = $customers->contains(fn ($c) => $sessions->has(strtolower(trim((string) $c->pppoe_username))));
        $history = Cache::get('noc:customer:history', []);
        $next = [];
        $groups = [];
        $now = now()->timestamp;
        $scanned = $rxCount = $trends = $sessionsMeasured = 0;
        $traffic = 0;

        foreach ($customers as $c) {
            $login = strtolower(trim((string) $c->pppoe_username));
            $session = $sessions->get($login);
            $device = $byId[$c->id] ?? $byUser[$login] ?? null;
            $online = $device['is_online'] ?? $device['online'] ?? null;
            $last = !empty($device['last_inform_at']) ? strtotime($device['last_inform_at']) : null;
            if ($device && array_key_exists('last_inform_at', $device) && (!$last || $last < $now - 86400)) {
                $online = null;
            }
            $prev = $history[$c->id] ?? [];
            $recent = $now - ($prev['at'] ?? 0) <= 900;
            $ppp = $validPppoe && $login !== '' ? (bool) $session : null;
            $rx = is_numeric($device['rx_power'] ?? null) && $online !== null ? (float) $device['rx_power'] : null;
            if ($rx !== null && ($rx < -50 || $rx >= 0)) {
                $rx = null;
            }
            $readings = $prev['readings'] ?? [];
            if (($prev['device'] ?? null) !== ($device['device_id'] ?? null)) {
                $readings = [];
            }
            $readings = array_filter($readings, fn ($v, $t) => $t >= $now - 86400, ARRAY_FILTER_USE_BOTH);
            if ($online === true && $rx !== null) {
                $readings[$last ?: $now] = $rx;
            }
            $readings = array_slice($readings, -24, null, true);
            $values = array_values($readings);
            $drop = count($values) >= 3 && $online === true && $rx !== null && $rx <= -24
                && $values[count($values) - 2] <= $values[0] - 2 && $rx <= $values[0] - 3
                ? round($values[0] - $rx, 1) : 0;

            $counter = $session['total_bytes'] ?? null;
            if ($counter === null && isset($session['bytes_in'], $session['bytes_out'])) {
                $counter = $session['bytes_in'] + $session['bytes_out'];
            }
            $source = 'active';
            if ($session && $counter === null && isset($interfaces[$login])) {
                $counter = $interfaces[$login];
                $source = 'interface';
            }
            $elapsed = $now - ($prev['at'] ?? 0);
            if ($recent && $elapsed >= 60 && ($prev['source'] ?? null) === $source && isset($prev['bytes'], $counter) && $counter >= $prev['bytes']
                && ($prev['session'] ?? null) === ($session['session_id'] ?? null)) {
                $traffic += ($counter - $prev['bytes']) * 8 / $elapsed / 1000000;
                $sessionsMeasured++;
            }

            $lostAt = $ppp === false && $recent ? (($prev['ppp'] ?? null) === true ? $now : ($prev['lost_at'] ?? null)) : null;
            $next[$c->id] = ['source' => $source, 'lost_at' => $lostAt, 'at' => $now, 'ppp' => $ppp, 'bytes' => $counter, 'session' => $session['session_id'] ?? null,
                'device' => $device['device_id'] ?? null, 'readings' => $readings];
            if ($ppp === null && $online === null) {
                continue;
            }
            $scanned++;
            $odp = $c->odpBox;
            $label = trim((string) ($odp?->nama ?: $c->getRawOriginal('odp') ?: $c->area_code));
            $key = $odp ? 'odp-'.$odp->id : ($label !== '' ? 'area-'.$label : 'customer-'.$c->id);
            $groups[$key] ??= ['label' => $label ?: 'ODP belum dipetakan', 'point' => $c, 'total' => 0,
                'offline' => [], 'weak' => [], 'trends' => [], 'lost' => []];
            $g = &$groups[$key];
            $g['total']++;
            // A live PPPoE session outweighs a missing ACS inform. Detect fresh drops immediately.
            $lost = $lostAt && $now - $lostAt <= 1800;
            if ($lost || ($ppp !== true && $online === false)) {
                $g['offline'][] = $c;
            }
            if ($lost) {
                $g['lost'][] = $c;
            }
            if ($rx !== null && $rx <= ProactiveNocMonitorService::CRITICAL_RX_THRESHOLD) {
                $g['weak'][] = ['customer' => $c, 'rx' => $rx, 'last' => $online !== true];
                $rxCount++;
            } elseif ($drop > 0) {
                $g['trends'][] = ['customer' => $c, 'rx' => $rx, 'drop' => $drop];
                $trends++;
            }
            unset($g);
        }
        $lostVisibility = !$validPppoe && Cache::has('noc:pppoe:recent');
        if ($persist && $validPppoe) {
            Cache::put('noc:pppoe:recent', true, now()->addMinutes(30));
        }
        if ($persist && $scanned > 0) {
            Cache::put('noc:customer:history', $next, now()->addDay());
        }

        return [
            'groups' => $groups, 'scanned' => $scanned, 'critical_rx_count' => $rxCount,
            'declining_rx_count' => $trends, 'pppoe_available' => $validPppoe,
            'pppoe_lost' => $lostVisibility, 'acs_available' => (bool) ($byId || $byUser),
            'traffic_mbps' => $sessionsMeasured ? round($traffic, 2) : null, 'traffic_sessions' => $sessionsMeasured,
        ];
    }
}
