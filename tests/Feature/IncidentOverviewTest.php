<?php

namespace Tests\Feature;

use App\Models\NetworkIncident;
use App\Models\Customer;
use App\Services\IncidentPublisherService;
use App\Services\MikroTikService;
use App\Services\OdpIncidentEngineService;
use Illuminate\Support\Facades\Cache;
use App\Models\Odp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncidentOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_map_distinguishes_missing_sessions_at_detection_from_current_status(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $odp = Odp::create(['nama' => 'KAL-005', 'rasio_distribusi' => '1:8', 'latitude' => -5.6, 'longitude' => 105.5]);
        $other = Odp::create(['nama' => 'KAL-006', 'rasio_distribusi' => '1:8']);
        foreach (range(0, 5) as $i) {
            Customer::create([
                'name' => 'Pelanggan '.$i, 'phone' => '0812345678'.$i, 'pppoe_username' => 'user'.$i,
                'odp_id' => $i === 0 ? null : ($i === 5 ? $other->id : $odp->id),
                'odp' => 'KAL-005', 'latitude' => $i === 4 ? null : -5.61, 'longitude' => 105.51,
                'due_date' => now()->addMonth(),
            ]);
        }
        $this->mock(MikroTikService::class)->shouldReceive('getActivePPPoEConnections')->andReturn([['name' => 'user1']]);
        $this->mock(IncidentPublisherService::class)->shouldReceive('publish')->once();
        app(OdpIncidentEngineService::class)->run();
        $incident = NetworkIncident::sole();
        $url = '/api/monitoring-maps?incident='.$incident->id;
        Cache::put('mikrotik:maps_active_pppoe_connections', [['name' => 'user0']], 60);
        Cache::put('mikrotik:maps_isolated_secrets', [], 60);
        $data = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.odps')
            ->assertJsonCount(5, 'data.customers')->assertJsonPath('data.incident.missing_at_start_count', 4)
            ->json('data.customers');
        $customers = collect($data)->keyBy('pppoe_username');
        $this->assertTrue($customers['user0']['missing_at_start']);
        $this->assertTrue($customers['user0']['is_online']);
        $this->assertFalse($customers['user1']['missing_at_start']);
        $this->assertFalse($customers['user1']['is_online']);
        $this->assertNull($customers['user4']['latitude']);
        $this->assertFalse($customers->has('user5'));
        $this->getJson('/api/monitoring-maps')->assertOk()->assertJsonPath('data.incident', null)
            ->assertJsonCount(5, 'data.customers');
        $incident->odps()->attach($other->id);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.odps')->assertJsonCount(6, 'data.customers');
        $incident->events()->delete();
        $incident->update(['status' => 'resolved']);
        Cache::put('mikrotik:maps_active_pppoe_connections', [], 60);
        $this->getJson($url)->assertOk()->assertJsonPath('data.incident.missing_at_start_count', null)
            ->assertJsonPath('data.incident.sessions_known', false)->assertJsonPath('data.customers.0.is_online', null);
        $this->getJson('/api/monitoring-maps?incident=9999')->assertNotFound();
        $incident->odps()->detach();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.customers');
    }

    public function test_incident_overview_searches_all_pages_and_prioritizes_active_incidents(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $odp = Odp::create(['nama' => 'KAL-005', 'rasio_distribusi' => '1:8']);
        foreach ([['open', 'critical'], ['open', 'medium'], ['resolved', 'critical']] as $i => [$status, $severity]) {
            $item = NetworkIncident::create([
                'title' => 'Gangguan '.$i, 'status' => $status, 'severity' => $severity,
                'detected_by' => 'manual', 'started_at' => now()->subHours(3 - $i),
                'meta' => ['affected_area' => $i === 1 ? 'Kalianda' : null],
            ]);
            if ($i === 0) $item->odps()->sync([$odp->id]);
        }

        $url = '/api/network-incidents?per_page=1';
        $this->getJson($url.'&scope=all')->assertOk()->assertJsonPath('data.data.0.title', 'Gangguan 0')
            ->assertJsonPath('summary.total', 3)->assertJsonPath('summary.active', 2)
            ->assertJsonPath('summary.critical', 1)->assertJsonPath('summary.resolved', 1);
        $this->getJson($url.'&scope=critical')->assertJsonPath('data.total', 1);
        $this->getJson($url.'&scope=active&page=2')->assertJsonPath('data.data.0.title', 'Gangguan 1');
        $this->getJson($url.'&scope=all&search=KAL-005')->assertJsonPath('data.total', 1);
        $this->getJson($url.'&scope=all&search=Kalianda')->assertJsonPath('summary.total', 1);
        $this->getJson($url.'&scope=resolved&severity=critical')->assertJsonPath('data.total', 1);
        $this->getJson($url)->assertJsonPath('data.data.0.title', 'Gangguan 2');
    }
}
