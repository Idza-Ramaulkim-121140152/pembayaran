<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\NetworkIncident;
use App\Models\Odp;
use App\Services\MikroTikService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MonitoringMapsController extends Controller
{
    public function getMapData(Request $request)
    {
        $incident = null;
        $alert = null;
        if ($request->has('alert')) {
            $request->validate(['alert' => 'required|string|alpha_num:ascii|size:32', 'incident' => 'prohibited']);
            $alert = Cache::get('noc:map:'.$request->input('alert'));
            abort_unless($alert, 404);
        } elseif ($request->has('incident')) {
            abort_unless($request->user()?->hasPermission('incident.view'), 403);
            $request->validate(['incident' => 'required|integer|min:1']);
            $incident = NetworkIncident::with('odps')->findOrFail($request->integer('incident'));
        }
        $focused = $incident || $alert;
        try {
            $customerQuery = Customer::query()->select([
                    'id',
                    'name',
                    'address',
                    'phone',
                    'pppoe_username',
                    'package_type',
                    'odp',
                    'odp_id',
                    'due_date',
                    'latitude',
                    'longitude'
                ]);
            if ($alert) {
                $odps = Odp::whereKey($alert['odp_ids'])->withCount('customers')->get();
                $customerQuery->whereKey($alert['customer_ids']);
            } elseif ($incident) {
                $odps = $incident->odps->loadCount('customers');
                $names = $odps->pluck('nama')->filter()->values();
                $customerQuery->where(function ($query) use ($odps, $names) {
                    $query->whereIn('odp_id', $odps->modelKeys())
                        ->orWhere(fn ($legacy) => $legacy->whereNull('odp_id')
                            ->whereIn(DB::raw('TRIM(odp)'), $names));
                });
            } else {
                $customerQuery->whereNotNull('latitude')->whereNotNull('longitude');
                $odps = Odp::whereNotNull('latitude')->whereNotNull('longitude')->withCount('customers')->get();
            }
            $customers = $customerQuery->get();
            $odpNameById = $focused ? $odps->pluck('nama', 'id') : Odp::pluck('nama', 'id');
            $snapshot = $incident?->events()->where('event_type', 'opened')->first()?->meta['missing_pppoe_customer_ids'] ?? null;
            $missing = array_fill_keys($snapshot ?? [], true);
            $sessionsKnown = false;

            $isolatedUsernameMap = [];
            $today = Carbon::today()->startOfDay();

            // Check online and isolated status from MikroTik (cached for 30s)
            try {
                $activeUsers = Cache::remember('mikrotik:maps_active_pppoe_connections', 30, function () {
                    $mikrotik = new MikroTikService();
                    return $mikrotik->getActivePPPoEConnections();
                });

                $isolatedSecrets = Cache::remember('mikrotik:maps_isolated_secrets', 60, function () {
                    $mikrotik = new MikroTikService();
                    return $mikrotik->getIsolatedSecrets();
                });

                // Map active users by username
                $activeUsernames = [];
                $activeUsersData = [];
                foreach ($activeUsers as $user) {
                    $username = strtolower(trim((string) ($user['name'] ?? '')));
                    if ($username === '') {
                        continue;
                    }
                    $activeUsernames[] = $username;
                    $activeUsersData[$username] = [
                        'ip' => $user['address'] ?? null,
                        'uptime' => $user['uptime'] ?? null,
                    ];
                }

                foreach ($isolatedSecrets as $secret) {
                    $username = strtolower(trim((string) ($secret['name'] ?? '')));
                    if ($username !== '') {
                        $isolatedUsernameMap[$username] = true;
                    }
                }

                $sessionsKnown = count($activeUsernames) > 0;
                $customers = $customers->map(function ($customer) use ($activeUsernames, $activeUsersData) {
                    $normalizedUsername = strtolower(trim((string) ($customer->pppoe_username ?? '')));
                    $isOnline = in_array($normalizedUsername, $activeUsernames);
                    $customer->is_online = $isOnline;
                    
                    if ($isOnline && isset($activeUsersData[$normalizedUsername])) {
                        $customer->ip_address = $activeUsersData[$normalizedUsername]['ip'];
                        $customer->uptime = $activeUsersData[$normalizedUsername]['uptime'];
                    } else {
                        $customer->ip_address = null;
                        $customer->uptime = null;
                    }

                    return $customer;
                });
            } catch (\Exception $e) {
                $sessionsKnown = false;
                \Log::warning('MikroTik connection failed in MonitoringMaps: ' . $e->getMessage());
                $customers = $customers->map(function ($customer) {
                    $customer->is_online = false;
                    $customer->ip_address = null;
                    $customer->uptime = null;
                    return $customer;
                });
            }

            $customers = $customers->map(function ($customer) use ($odpNameById, $focused, $missing, $sessionsKnown) {
                if ($focused) {
                    $customer->missing_at_start = isset($missing[$customer->id]);
                    if (!$sessionsKnown || !trim((string) $customer->pppoe_username)) {
                        $customer->is_online = null;
                    }
                }
                if (($focused || empty($customer->odp)) && !empty($customer->odp_id)) {
                    $customer->odp = $odpNameById[$customer->odp_id] ?? null;
                }

                return $customer;
            });

            // Apply customer service activity rule
            $customers = $customers
                ->map(function ($customer) use ($today, $isolatedUsernameMap) {
                    $normalizedUsername = strtolower(trim((string) ($customer->pppoe_username ?? '')));
                    $isOverdue = $customer->due_date
                        ? Carbon::parse($customer->due_date)->startOfDay()->lt($today)
                        : false;
                    $isIsolated = $normalizedUsername !== '' && isset($isolatedUsernameMap[$normalizedUsername]);
                    $isServiceInactive = $isOverdue || $isIsolated;

                    $customer->is_service_overdue = $isOverdue;
                    $customer->is_service_isolated = $isIsolated;
                    $customer->is_service_active = !$isServiceInactive;

                    return $customer;
                })
                ->filter(function ($customer) use ($focused) {
                    return $focused || $customer->is_service_active;
                })
                ->values();

            return response()->json([
                'success' => true,
                'data' => [
                    'customers' => $customers,
                    'odps' => $odps,
                    'incident' => $alert ? [
                        'title' => $alert['title'],
                        'alert_at' => $alert['at'],
                        'customer_count' => count($alert['customer_ids']),
                        'sessions_known' => $sessionsKnown,
                    ] : ($incident ? [
                        'title' => $incident->title,
                        'resolved' => $incident->status === 'resolved',
                        'sessions_known' => $sessionsKnown,
                        'missing_at_start_count' => is_array($snapshot) ? count($snapshot) : null,
                    ] : null),
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('MonitoringMaps error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memuat data peta'
            ], 500);
        }
    }
}
