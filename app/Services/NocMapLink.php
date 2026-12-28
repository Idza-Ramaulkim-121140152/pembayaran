<?php

namespace App\Services;

use App\Models\Odp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class NocMapLink
{
    // Only store point identifiers, never the diagnostic payload or phone numbers.
    public static function create(string $title, array $points): string
    {
        if (!$points) {
            return '';
        }

        try {
            $points = collect($points)->unique('id');
            $odpIds = $points->pluck('odp_id')->filter();
            $legacy = $points->whereNull('odp_id')->pluck('odp')->filter()->unique();
            if ($legacy->isNotEmpty()) {
                $matches = Odp::whereIn('nama', $legacy)->get(['id', 'nama'])->groupBy('nama');
                $odpIds = $odpIds->concat($matches->filter(fn ($group) => $group->count() === 1)
                    ->map(fn ($group) => $group->first()->id));
            }
            $token = Str::random(32);
            $saved = Cache::put('noc:map:'.$token, [
                'title' => $title,
                'at' => now('Asia/Jakarta')->format('d/m/Y H:i').' WIB',
                'customer_ids' => $points->pluck('id')->values()->all(),
                'odp_ids' => $odpIds->unique()->values()->all(),
            ], now()->addDays(30));
            if ($saved) {
                return "\n📍 *Peta ODP dan pelanggan*\n".url('/monitoring-maps').'?alert='.$token;
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // A failed map lookup must not suppress an outage warning.
        return '';
    }
}
