<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\MasterOlt;
use App\Models\Odp;
use App\Models\OltPonPort;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class TopologyController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('odp.view') || $user->hasPermission('odp.mapping.view'), 403);
        $canCustomers = $user->hasPermission('customer.view') || $user->hasPermission('odp.mapping.view');
        // Rolling deployments may have the new PHP code before both columns exist.
        $boxPaths = Schema::hasColumn('odps', 'cable_path');
        $customerPaths = Schema::hasColumn('customers', 'cable_path');
        $odps = Odp::query()->select('id', 'nama', 'device_type', 'latitude', 'longitude',
            'parent_type', 'parent_id', 'parent_port', 'olt_id', 'pon_port_id', 'rasio_distribusi', 'total_ports')
            ->when($boxPaths, fn ($query) => $query->addSelect('cable_path'))
            ->orderBy('nama')->toBase()->get();
        $customers = $canCustomers ? Customer::query()->select('id', 'name', 'latitude', 'longitude',
            'odp_id', 'odp', 'odp_port_number', 'olt_id', 'pon_port_id')
            ->when($customerPaths, fn ($query) => $query->addSelect('cable_path'))
            ->orderBy('name')->toBase()->get() : [];

        foreach ([$odps, $customers] as $rows) {
            foreach ($rows as $row) {
                $row->cable_path = json_decode($row->cable_path ?? 'null', true);
            }
        }

        return response()->json([
            'paths_ready' => $boxPaths && $customerPaths,
            'boxes' => $odps,
            'customers' => $customers,
            'olts' => MasterOlt::query()->select('id', 'name', 'latitude', 'longitude')->toBase()->get(),
            'pons' => OltPonPort::query()->select('id', 'olt_id', 'name', 'pon_index')->orderBy('pon_index')->toBase()->get(),
            'edit' => [
                'box' => $user->hasPermission('odp.manage'),
                'drop' => $canCustomers && $user->hasPermission('odp.manage') && $user->hasPermission('odp.mapping.assign'),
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

    public function store(Request $request, AuditLogService $audit)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('odp.view') || $user->hasPermission('odp.mapping.view'), 403);
        $input = $request->validate([
            'nama' => 'required|string|max:100|unique:odps,nama',
            'device_type' => 'required|in:odp,odc',
            'rasio_distribusi' => 'required|in:1:2,1:4,1:8,1:16',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'source' => 'nullable|in:box,pon',
            'id' => 'required_with:source|nullable|integer|min:1',
            'port' => 'nullable|integer|min:1|max:64',
        ], ['nama.unique' => 'Nama titik sudah dipakai. Cari titik yang sudah ada atau gunakan nama lain.']);
        if ((float) $input['latitude'] === 0.0 && (float) $input['longitude'] === 0.0) {
            throw ValidationException::withMessages(['latitude' => 'Pilih lokasi yang valid.']);
        }
        $id = DB::transaction(function () use ($input, $user, $audit) {
            $box = Odp::create([
                'nama' => $input['nama'], 'device_type' => $input['device_type'],
                'latitude' => $input['latitude'], 'longitude' => $input['longitude'],
                'rasio_distribusi' => $input['rasio_distribusi'],
                'total_ports' => (int) substr($input['rasio_distribusi'], 2),
            ]);
            $audit->log('topology.create', $box, $input, $user->id);
            if (!empty($input['source'])) {
                $this->applySource($box->id, $input, $audit, $user->id);
            }
            return $box->id;
        });
        return response()->json(['id' => $id], 201);
    }

    private const PATH_RULES = [
        'points' => 'sometimes|array|list|max:500',
        'points.*' => 'array|list|size:2',
        'points.*.0' => 'required|numeric|between:-90,90',
        'points.*.1' => 'required|numeric|between:-180,180',
    ];

    private function setPath(Odp|Customer $target, string $from, array $input): void
    {
        if (!array_key_exists('cable_path', $target->getAttributes())) {
            if (!empty($input['points'])) {
                throw ValidationException::withMessages(['points' => 'Penyimpanan lintasan belum tersedia. Jalankan migrasi jalur kabel di server.']);
            }
            return;
        }
        if (!isset($input['points']) && ($target->cable_path['from'] ?? null) === $from) {
            return;
        }
        $points = array_map(static fn ($p) => [(float) $p[0], (float) $p[1]], $input['points'] ?? []);
        $target->cable_path = $points ? ['from' => $from, 'points' => $points] : null;
    }

    // Editing cable geometry never reallocates a port or modifies child connections.
    public function path(Request $request, string $type, int $id, AuditLogService $audit)
    {
        $user = $request->user();
        $customer = $type === 'customer';
        abort_unless($user->hasPermission('odp.view') || $user->hasPermission('odp.mapping.view'), 403);
        if ($customer) {
            abort_unless($user->hasPermission('odp.mapping.assign') &&
                ($user->hasPermission('customer.view') || $user->hasPermission('odp.mapping.view')), 403);
        }
        $input = $request->validate([
            ...self::PATH_RULES,
            'points' => 'present|array|list|max:500',
            'from' => 'required|string|max:64',
        ]);
        DB::transaction(function () use ($user, $customer, $id, $input, $audit) {
            $target = $customer ? Customer::lockForUpdate()->findOrFail($id) : Odp::lockForUpdate()->findOrFail($id);
            if ($customer) {
                $parent = $target->odp_id ? Odp::find($target->odp_id) : Odp::where('nama', $target->odp)->first();
                $parent?->ensureCustomerAccess();
                $from = $parent ? 'box:'.$parent->id : null;
            } elseif (in_array($target->parent_type, ['odp', 'odc'], true)) {
                $from = $target->parent_id ? 'box:'.$target->parent_id : null;
            } else {
                $olt = $target->pon_port_id ? $target->ponPort?->olt_id : $target->olt_id;
                $from = $olt ? 'olt:'.$olt : null;
            }
            if ($from !== $input['from']) {
                throw ValidationException::withMessages(['from' => 'Sumber jalur berubah. Muat ulang peta.']);
            }
            if (!array_key_exists('cable_path', $target->getAttributes())) {
                throw ValidationException::withMessages(['points' => 'Penyimpanan lintasan belum tersedia. Jalankan migrasi jalur kabel di server.']);
            }
            $this->setPath($target, $from, $input);
            $target->save();
            $audit->log('topology.path', $target, ['from' => $from, 'count' => count($input['points'])], $user->id);
        });
        return response()->json(['saved' => true]);
    }

    public function connect(Request $request, int $id, AuditLogService $audit)
    {
        $input = $request->validate([
            ...self::PATH_RULES,
            'source' => 'required|in:box,pon',
            'id' => 'required|integer|min:1',
            'port' => 'nullable|integer|min:1|max:64',
        ]);
        DB::transaction(fn () => $this->applySource($id, $input, $audit, $request->user()->id));

        return response()->json(['saved' => true]);
    }

    public function connectCustomer(Request $request, int $id, AuditLogService $audit)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('odp.mapping.assign') && ($user->hasPermission('odp.mapping.view')
            || ($user->hasPermission('odp.view') && $user->hasPermission('customer.view'))), 403);
        $input = $request->validate([
            ...self::PATH_RULES,
            'source' => 'required|in:box',
            'id' => 'required|integer|min:1',
            'port' => 'required|integer|min:1|max:64',
        ]);
        DB::transaction(function () use ($input, $id, $audit, $user) {
            $parent = Odp::lockForUpdate()->findOrFail($input['id']);
            $parent->ensureCustomerAccess();
            $customer = Customer::lockForUpdate()->findOrFail($id);
            $port = (int) $input['port'];
            $this->checkOutput($parent, $port, exceptCustomer: $id);
            $old = $customer->only(['odp_id', 'odp_port_number']);
            $this->setPath($customer, 'box:'.$parent->id, $input);
            $customer->update(['odp_id' => $parent->id, 'odp' => $parent->nama, 'odp_port_number' => $port]);
            $audit->log('odp.port_assigned', $customer, [
                'odp_id' => $parent->id, 'port_number' => $port,
                'old_odp_id' => $old['odp_id'], 'old_port' => $old['odp_port_number'],
            ], $user->id);
        });
        return response()->json(['saved' => true]);
    }

    private function checkOutput(Odp $parent, int $port, ?int $exceptBox = null, ?int $exceptCustomer = null): void
    {
        if ($port < 1 || $port > $parent->port_capacity) {
            throw ValidationException::withMessages(['port' => 'Pilih port keluaran sesuai kapasitas sumber.']);
        }
        $line = Odp::where('parent_id', $parent->id)->whereIn('parent_type', ['odp', 'odc'])
            ->when($exceptBox, fn ($q) => $q->where('id', '!=', $exceptBox))
            ->where('parent_port', (string) $port)->exists();
        $drop = Customer::where(function ($q) use ($parent) {
            $q->where('odp_id', $parent->id)
                ->orWhere(fn ($legacy) => $legacy->whereNull('odp_id')->where('odp', $parent->nama));
        })->when($exceptCustomer, fn ($q) => $q->where('id', '!=', $exceptCustomer))
            ->where('odp_port_number', $port)->exists();
        if ($line || $drop) {
            throw ValidationException::withMessages(['port' => 'Port sumber sudah digunakan. Pilih port lain.']);
        }
    }

    private function applySource(int $id, array $input, AuditLogService $audit, int $actorId): void
    {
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
            if ($boxes->contains(fn ($other) => $other->id !== $id && $other->parent_type === 'pon'
                && $other->pon_port_id === $ponId)) {
                $invalid('PON ini sudah memiliki jalur langsung. Pilih port lain atau gunakan titik cabangnya.');
            }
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
            // Older ODC records may not have a numbered output yet.
            if ($type === 'odp' || isset($input['port'])) {
                $port = (int) ($input['port'] ?? 0);
                $this->checkOutput($parent, $port, exceptBox: $id);
            }
        }
        $this->setPath($box, $parent ? 'box:'.$parent->id : 'olt:'.$oltId, $input);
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
        $audit->log('topology.connect', $box, $input + ['downstream' => array_keys($visited)], $actorId);
    }
}
