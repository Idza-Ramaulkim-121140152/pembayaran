<?php

namespace App\Services;

use App\Models\Complaint;
use App\Models\OdpHealthSnapshot;
use Illuminate\Support\Facades\Cache;

class FieldBriefService
{
    public function __construct(private FieldWeatherService $weather) {}

    public function summary(bool $withMap = false): array
    {
        $checked = OdpHealthSnapshot::max('checked_at');
        $status = Cache::get('field:pppoe_warning');
        if (!$status && (!$checked || now()->subMinutes(15)->gt($checked))) {
            $status = 'Data ODP belum tersedia atau lebih dari 15 menit. Periksa scheduler dan koneksi MikroTik.';
        }
        $priorities = [];
        $totals = ['open' => 0, 'late' => 0, 'unassigned' => 0];
        $byOdp = [];
        $tickets = Complaint::with('customer:id,odp_id')->whereNotIn('status', ['closed', 'resolved'])
            ->get(['customer_id', 'assigned_to', 'first_response_at', 'sla_first_response_due_at', 'sla_resolution_due_at']);
        foreach ($tickets as $ticket) {
            $totals['open']++;
            $totals['unassigned'] += (int) !$ticket->assigned_to;
            $totals['late'] += (int) ((!$ticket->first_response_at && $ticket->sla_first_response_due_at?->isPast())
                || $ticket->sla_resolution_due_at?->isPast());
            if ($id = $ticket->customer?->odp_id) {
                $byOdp[$id] = ($byOdp[$id] ?? 0) + 1;
            }
        }

        if (!$status) {
            $samples = OdpHealthSnapshot::with('odp:id,nama,desa_id,olt_id,pon_port_id', 'odp.desa:id,name,kecamatan_id', 'odp.desa.kecamatan:id,name')
                ->where('checked_at', $checked)->get()->unique('odp_id')
                ->filter(fn ($s) => $s->odp && $s->customer_count > 0);
            if ($samples->isEmpty() || !$samples->sum('online_count')) {
                $status = 'Tidak ada sesi aktif yang terukur. Verifikasi sumber data, daya dan uplink sebelum menyimpulkan gangguan massal.';
            } else {
                $affected = $samples->filter(fn ($s) => $s->offline_count >= 2 && $s->offline_ratio >= 60);
                $sharedCounts = $affected->countBy(fn ($s) => $s->odp->olt_id.'-'.$s->odp->pon_port_id);
                foreach ($samples as $index => $s) {
                    $odp = $s->odp;
                    $reports = $byOdp[$s->odp_id] ?? 0;
                    $cluster = $affected->has($index);
                    if (!$cluster && $reports < 2) {
                        continue;
                    }
                    $shared = $cluster && $odp->pon_port_id
                        && $sharedCounts->get($odp->olt_id.'-'.$odp->pon_port_id, 0) > 1;
                    $priorities[] = [
                        'odp_id' => $odp->id,
                        'name' => $odp->nama,
                        'area' => implode(', ', array_filter([$odp->desa?->name, $odp->desa?->kecamatan?->name])),
                        'offline' => $s->offline_count,
                        'total' => $s->customer_count,
                        'reports' => $reports,
                        'shared' => (bool) $shared,
                        'action' => $shared
                            ? 'Beberapa ODP pada PON yang sama terdampak. Periksa alarm OLT dan jalur bersama lebih dahulu.'
                            : ($cluster ? 'Bandingkan ODP tetangga, status daya dan redaman ONT sebelum kunjungan.'
                                : 'Bandingkan waktu dan gejala keluhan. Periksa sesi PPPoE dan sinyal masing-masing ONT.'),
                    ];
                }
                usort($priorities, fn ($a, $b) => [$b['shared'], $b['reports'], $b['offline']] <=> [$a['shared'], $a['reports'], $a['offline']]);
            }
        }

        $data = [
            'checked_at' => $checked ? \Carbon\Carbon::parse($checked)->toIso8601String() : null,
            'warning' => $status,
            'priorities' => $priorities,
            'tickets' => $totals,
            'weather' => $this->weather->outlook($withMap),
        ];
        $data['advice'] = $status ? null : Cache::get($this->adviceKey($data));

        return $data;
    }

    private function signals(array $data): array
    {
        // Never pass addresses, chat content, ODP names or customer identifiers to the model.
        return [
            'tickets' => $data['tickets'],
            'areas_with_weather_risk' => collect($data['weather']['areas'])->filter(
                fn ($area) => collect($area['forecast'])->contains('attention', true)
            )->count(),
            'priority_points' => array_map(fn ($p) => [
                'offline' => $p['offline'], 'total' => $p['total'], 'reports' => $p['reports'], 'shared_pon' => $p['shared'],
            ], array_slice($data['priorities'], 0, 5)),
        ];
    }

    private function adviceKey(array $data): string
    {
        return 'field:advice:'.hash('sha256', json_encode($this->signals($data)));
    }

    public function prepareAdvice(OpenRouterService $ai): void
    {
        $data = $this->summary();
        if ($data['warning'] || $data['advice'] || (!$data['priorities'] && !$data['tickets']['late'])
            || !$ai->isConfigured() || !Cache::add('field:advice:limit', true, now()->addHour())) {
            return;
        }

        $prompt = 'Anda membantu tim internal ISP. Buat satu rekomendasi triase maksimal 3 kalimat bahasa Indonesia. '
            .'Gunakan urutan titik prioritas 1-5 bila tersedia. Utamakan pemeriksaan non-invasif dan keluhan lewat SLA. '
            .'Cuaca hanya konteks penjadwalan. Jangan menetapkan penyebab, meminta perubahan jaringan, menghubungi pelanggan, '
            .'atau memberi instruksi kerja fisik. Hanya JSON {"advice":"..."}. Data agregat: '.json_encode($this->signals($data));
        $result = $ai->chatJson($prompt, 'noc_field_brief', ['timeout' => 15, 'max_tokens' => 250]);
        $advice = $result['data']['advice'] ?? null;
        if (($result['ok'] ?? false) && is_string($advice) && trim($advice) !== '') {
            Cache::put($this->adviceKey($data), mb_substr(trim($advice), 0, 600), now()->addHours(2));
        }
    }

    public function text(array $data): string
    {
        $t = $data['tickets'];
        $lines = ['*Prioritas lapangan*', "{$t['open']} keluhan terbuka, {$t['late']} lewat SLA, {$t['unassigned']} belum ditugaskan."];
        if ($data['warning']) {
            $lines[] = $data['warning'];
        } elseif (!$data['priorities']) {
            $lines[] = 'Belum ada kelompok gangguan yang memenuhi ambang pemantauan.';
        }
        foreach (array_slice($data['priorities'], 0, 5) as $p) {
            $lines[] = "• {$p['name']} {$p['area']} · {$p['offline']}/{$p['total']} offline · {$p['reports']} keluhan. {$p['action']}";
        }
        if ($data['advice']) {
            $lines[] = 'Saran AI untuk ditinjau: '.$data['advice'];
        }
        $lines[] = '*Prakiraan BMKG 12 jam (WIB)*';
        $areas = $data['weather']['areas'];
        foreach (array_slice(collect($areas)->sortByDesc(fn ($area) => collect($area['forecast'])->contains('attention', true))->values()->all(), 0, 8) as $area) {
            $slot = collect($area['forecast'])->firstWhere('attention', true) ?? $area['forecast'][0] ?? null;
            $lines[] = $area['village'].' · '.($slot ? $slot['time'].' '.$slot['description'] : 'Belum tersedia');
        }
        if (!$areas) {
            $lines[] = 'Belum ada titik peta yang cocok dengan kode wilayah.';
        }
        $lines[] = 'Detail dan waktu pengukuran: '.url('/monitoring?tab=prioritas');

        return implode("\n", $lines);
    }
}
