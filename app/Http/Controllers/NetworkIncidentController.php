<?php

namespace App\Http\Controllers;

use App\Models\NetworkIncident;
use App\Services\AuditLogService;
use App\Services\FeatureService;
use App\Services\IncidentPublisherService;
use App\Services\OdpIncidentEngineService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NetworkIncidentController extends Controller
{
    public function __construct(
        private FeatureService $featureService,
        private IncidentPublisherService $publisherService,
        private AuditLogService $auditLogService,
        private OdpIncidentEngineService $engineService,
    ) {
    }

    public function index(Request $request)
    {
        $this->ensureEnabled();

        $request->validate([
            'search' => 'nullable|string|max:120',
            'scope' => 'nullable|in:all,active,critical,resolved',
        ]);
        $query = NetworkIncident::query()->with(['odps:id,nama', 'creator:id,name']);
        if ($request->filled('search')) {
            $term = '%'.trim($request->input('search')).'%';
            $query->where(fn ($q) => $q->where('title', 'like', $term)
                ->orWhere('meta->affected_area', 'like', $term)
                ->orWhereHas('odps', fn ($odp) => $odp->where('nama', 'like', $term)));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('severity')) {
            $query->where('severity', $request->severity);
        }

        $result = [];
        if ($request->filled('scope')) {
            $result['summary'] = (clone $query)->toBase()->selectRaw("
                COUNT(*) AS total,
                COUNT(CASE WHEN status <> 'resolved' THEN 1 END) AS active,
                COUNT(CASE WHEN status <> 'resolved' AND severity = 'critical' THEN 1 END) AS critical,
                COUNT(CASE WHEN status = 'resolved' THEN 1 END) AS resolved
            ")->first();

            if (in_array($request->scope, ['active', 'critical'], true)) {
                $query->where('status', '<>', 'resolved');
                if ($request->scope === 'critical') {
                    $query->where('severity', 'critical');
                }
            } elseif ($request->scope === 'resolved') {
                $query->where('status', 'resolved');
            }

            $query->orderByRaw("CASE WHEN status = 'resolved' THEN 4
                WHEN severity = 'critical' THEN 0 WHEN severity = 'high' THEN 1
                WHEN severity = 'medium' THEN 2 ELSE 3 END");
        }
        $result['data'] = $query->orderByDesc('started_at')->orderByDesc('id')
            ->paginate((int) $request->input('per_page', 20));

        return response()->json($result);
    }

    public function store(Request $request)
    {
        $this->ensureEnabled();

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'severity' => 'required|in:low,medium,high,critical',
            'odp_ids' => 'required|array|min:1',
            'odp_ids.*' => 'integer|exists:odps,id',
            'message' => 'nullable|string',
            'affected_area' => 'nullable|string|max:255',
        ]);

        $incident = DB::transaction(function () use ($validated) {
            $incident = NetworkIncident::create([
                'title' => $validated['title'],
                'severity' => $validated['severity'],
                'status' => 'open',
                'started_at' => now(),
                'detected_by' => 'manual',
                'meta' => [
                    'message' => $validated['message'] ?? $validated['title'],
                    'affected_area' => $validated['affected_area'] ?? null,
                ],
                'created_by' => auth()->id(),
            ]);

            $incident->odps()->sync($validated['odp_ids']);

            return $incident;
        });

        $this->publisherService->publish($incident, auth()->id());
        $this->auditLogService->log('incident.manual_opened', $incident, ['odp_ids' => $validated['odp_ids']], auth()->id());

        return response()->json([
            'message' => 'Incident berhasil dibuat.',
            'data' => $incident->load('odps:id,nama'),
        ], 201);
    }

    public function resolve(Request $request, NetworkIncident $incident)
    {
        $this->ensureEnabled();

        if ($incident->status === 'resolved') {
            return response()->json(['message' => 'Incident sudah resolved.'], 422);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $incident->status = 'resolved';
        $incident->resolved_at = now();
        $incident->meta = array_merge($incident->meta ?? [], [
            'resolve_reason' => $validated['reason'] ?? null,
            'mttr_minutes' => $incident->started_at ? $incident->started_at->diffInMinutes(now()) : null,
        ]);
        $incident->save();

        $this->publisherService->publish($incident, auth()->id());
        $this->auditLogService->log('incident.manual_resolved', $incident, [
            'reason' => $validated['reason'] ?? null,
        ], auth()->id());

        return response()->json([
            'message' => 'Incident berhasil ditutup.',
            'data' => $incident->fresh('odps:id,nama'),
        ]);
    }

    public function runEngine()
    {
        $this->ensureEnabled();

        $summary = $this->engineService->run(auth()->id());

        return response()->json([
            'message' => 'Incident engine dijalankan.',
            'data' => $summary,
        ]);
    }

    public function acknowledge(Request $request, NetworkIncident $incident)
    {
        return $this->transition($request, $incident, 'acknowledged', ['open'], 'Incident berhasil di-acknowledge.');
    }

    public function escalate(Request $request, NetworkIncident $incident)
    {
        return $this->transition($request, $incident, 'escalated', ['open', 'acknowledged'], 'Incident berhasil dieskalasi.');
    }

    public function mitigate(Request $request, NetworkIncident $incident)
    {
        return $this->transition($request, $incident, 'mitigated', ['open', 'acknowledged', 'escalated'], 'Incident ditandai mitigated.');
    }

    public function postmortem(Request $request, NetworkIncident $incident)
    {
        $this->ensureEnabled();

        if ($incident->status !== 'resolved') {
            return response()->json(['message' => 'Postmortem hanya bisa ditambahkan setelah incident resolved.'], 422);
        }

        $validated = $request->validate([
            'root_cause' => 'required|string|max:1000',
            'impact' => 'required|string|max:1000',
            'prevention' => 'required|string|max:1000',
        ]);

        $incident->meta = array_merge($incident->meta ?? [], [
            'postmortem' => [
                'root_cause' => $validated['root_cause'],
                'impact' => $validated['impact'],
                'prevention' => $validated['prevention'],
                'created_at' => now()->toIso8601String(),
                'created_by' => auth()->id(),
            ],
        ]);
        $incident->save();

        $incident->events()->create([
            'event_type' => 'postmortem_added',
            'message' => 'Postmortem incident ditambahkan.',
            'created_by' => auth()->id(),
            'meta' => $validated,
        ]);

        $this->auditLogService->log('incident.postmortem_added', $incident, $validated, auth()->id());

        return response()->json([
            'message' => 'Postmortem berhasil disimpan.',
            'data' => $incident->fresh(['odps:id,nama', 'events.creator']),
        ]);
    }

    private function transition(Request $request, NetworkIncident $incident, string $nextStatus, array $allowedFrom, string $message)
    {
        $this->ensureEnabled();

        if (!in_array($incident->status, $allowedFrom, true)) {
            return response()->json(['message' => 'Transisi status incident tidak valid.'], 422);
        }

        $validated = $request->validate([
            'note' => 'nullable|string|max:1000',
        ]);

        $now = now();
        $metaKey = $nextStatus . '_at';
        $actorKey = $nextStatus . '_by';
        $meta = $incident->meta ?? [];
        $meta[$metaKey] = $now->toIso8601String();
        $meta[$actorKey] = auth()->id();
        $meta['mtta_minutes'] = $nextStatus === 'acknowledged' && $incident->started_at
            ? $incident->started_at->diffInMinutes($now)
            : ($meta['mtta_minutes'] ?? null);

        $incident->status = $nextStatus;
        $incident->meta = $meta;
        $incident->save();

        $incident->events()->create([
            'event_type' => $nextStatus,
            'message' => $validated['note'] ?? $message,
            'created_by' => auth()->id(),
            'meta' => ['status' => $nextStatus],
        ]);

        $this->auditLogService->log('incident.' . $nextStatus, $incident, ['note' => $validated['note'] ?? null], auth()->id());

        return response()->json([
            'message' => $message,
            'data' => $incident->fresh(['odps:id,nama', 'events.creator']),
        ]);
    }

    private function ensureEnabled(): void
    {
        if (!$this->featureService->enabled('incident_engine_v1')) {
            abort(response()->json(['message' => 'Feature nonaktif.'], 404));
        }
    }
}
