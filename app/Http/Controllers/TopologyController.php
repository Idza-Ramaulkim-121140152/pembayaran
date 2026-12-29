<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\MasterOlt;
use App\Models\Odp;
use App\Models\OltPonPort;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TopologyController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('odp.view') || $user->hasPermission('odp.mapping.view'), 403);
        $canCustomers = $user->hasPermission('customer.view') || $user->hasPermission('odp.mapping.view');
        $odps = Odp::query()->select('id', 'nama', 'device_type', 'latitude', 'longitude',
            'parent_type', 'parent_id', 'parent_port', 'olt_id', 'pon_port_id', 'rasio_distribusi', 'total_ports')
            ->orderBy('nama')->toBase()->get();
        $customers = $canCustomers ? Customer::query()->select('id', 'name', 'latitude', 'longitude',
            'odp_id', 'odp', 'odp_port_number', 'olt_id', 'pon_port_id')->orderBy('name')->toBase()->get() : [];

        return response()->json([
            'boxes' => $odps,
            'customers' => $customers,
            'olts' => MasterOlt::query()->select('id', 'name', 'latitude', 'longitude')->toBase()->get(),
            'pons' => OltPonPort::query()->select('id', 'olt_id', 'name', 'pon_index')->orderBy('pon_index')->toBase()->get(),
            'edit' => [
                'box' => $user->hasPermission('odp.manage'),
                'customer' => $canCustomers && $user->hasPermission('customer.update'),
                'olt' => $user->hasPermission('odp.manage') && $user->hasPermission('monitoring.view'),
            ],
        ]);
    }

    public function position(Request $request, string $type, int $id, AuditLogService $audit)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('odp.view') || $user->hasPermission('odp.mapping.view'), 403);
        abort_unless($user->hasPermission($type === 'customer' ? 'customer.update' : 'odp.manage'), 403);
        if ($type === 'olt') abort_unless($user->hasPermission('monitoring.view'), 403);
        if ($type === 'customer') abort_unless($user->hasPermission('customer.view') || $user->hasPermission('odp.mapping.view'), 403);
        $coords = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);
        if ((float) $coords['latitude'] === 0.0 && (float) $coords['longitude'] === 0.0) {
            throw ValidationException::withMessages(['latitude' => 'Pilih lokasi yang valid.']);
        }
        $model = match ($type) {
            'box' => Odp::class, 'customer' => Customer::class, 'olt' => MasterOlt::class,
            default => abort(404),
        };
        $point = $model::findOrFail($id);
        $point->update($coords);
        $audit->log('topology.position', $point, $coords, $user->id);

        return response()->json(['saved' => true]);
    }

    public function connect(Request $request, int $id, AuditLogService $audit)
    {
        $input = $request->validate([
            'source' => 'required|in:box,pon',
            'id' => 'required|integer|min:1',
            'port' => 'nullable|integer|min:1|max:64',
        ]);
        DB::transaction(function () use ($id, $input, $audit, $request) {
            $boxes = Odp::orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $box = $boxes->get($id);
            abort_unless($box, 404);
            $invalid = static fn ($message) => throw ValidationException::withMessages(['source' => $message]);
            $port = null;
            $parent = null;
            if ($input['source'] === 'pon') {
                $pon = OltPonPort::findOrFail($input['id']);
                $type = 'pon';
                $oltId = $pon->olt_id;
                $ponId = $pon->id;
            } else {
                $parent = $boxes->get($input['id']);
                if (!$parent) $invalid('Titik sumber tidak ditemukan.');
                $seen = [$id => true];
                $cursor = $parent;
                while ($cursor) {
                    if (isset($seen[$cursor->id])) $invalid('Jalur ini membentuk putaran. Pilih sumber lain.');
                    $seen[$cursor->id] = true;
                    $cursor = in_array($cursor->parent_type, ['odp', 'odc'], true)
                        ? $boxes->get($cursor->parent_id) : null;
                }
                $type = $parent->device_type === 'odc' ? 'odc' : 'odp';
                $oltId = $parent->olt_id;
                $ponId = $parent->pon_port_id;
                if ($type === 'odp') {
                    $port = (int) ($input['port'] ?? 0);
                    $capacity = $parent->port_capacity;
                    if (!$port || $port > $capacity) $invalid('Pilih port keluaran sesuai kapasitas sumber.');
                    $occupied = $boxes->contains(fn ($child) => $child->id !== $id && $child->parent_type === 'odp'
                        && $child->parent_id === $parent->id && (int) $child->parent_port === $port);
                    if ($occupied || Customer::where('odp_id', $parent->id)->where('odp_port_number', $port)->exists()) {
                        $invalid('Port sumber sudah digunakan. Pilih port lain.');
                    }
                }
            }
            $box->fill(['parent_type' => $type, 'parent_id' => $parent?->id, 'parent_port' => $port,
                'olt_id' => $oltId, 'pon_port_id' => $ponId]);
            if ($box->schematic_data) {
                $box->schematic_data = array_replace($box->schematic_data, ['input_source' => [
                    'type' => $type, 'id' => $parent?->id ?? $ponId, 'port' => $port,
                    'label' => $parent ? $parent->nama : $pon->name,
                ]]);
            }
            $box->save();
            // Keep the inherited OLT/PON consistent for all downstream boxes.
            $queue = [$id];
            $visited = [];
            $children = $boxes->whereIn('parent_type', ['odp', 'odc'])->groupBy('parent_id');
            while ($queue) {
                $next = array_pop($queue);
                if (isset($visited[$next])) $invalid('Ada putaran pada jalur hilir.');
                $visited[$next] = true;
                foreach ($children->get($next, []) as $child) {
                    $child->update(['olt_id' => $oltId, 'pon_port_id' => $ponId]);
                    $queue[] = $child->id;
                }
            }
            $audit->log('topology.connect', $box, $input + ['downstream' => array_keys($visited)], $request->user()->id);
        });

        return response()->json(['saved' => true]);
    }
}
