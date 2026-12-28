<?php

namespace Tests\Feature;

use App\Models\NetworkIncident;
use App\Models\Odp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncidentOverviewTest extends TestCase
{
    use RefreshDatabase;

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
