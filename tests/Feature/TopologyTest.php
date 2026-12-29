<?php

namespace Tests\Feature;

use App\Models\MasterOlt;
use App\Models\Odp;
use App\Models\OltPonPort;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TopologyTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_cannot_change_topology(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_FINANCE]));
        $this->getJson('/api/topology')->assertForbidden();
        $this->putJson('/api/topology/box/1/position', ['latitude' => -5, 'longitude' => 105])->assertForbidden();
        $this->putJson('/api/topology/box/1/source', ['source' => 'box', 'id' => 2])->assertForbidden();
    }

    public function test_position_is_shared_without_guessing_missing_coordinates(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $box = Odp::create(['nama' => 'A', 'rasio_distribusi' => '1:8']);
        $this->getJson('/api/topology')->assertOk()->assertJsonPath('boxes.0.latitude', null);
        $url = "/api/topology/box/{$box->id}/position";
        $this->putJson($url, ['latitude' => 0, 'longitude' => 0])->assertUnprocessable();
        $this->putJson($url, ['latitude' => 91, 'longitude' => 105])->assertUnprocessable();
        $this->putJson($url, ['latitude' => -5.6, 'longitude' => 105.5])->assertOk();
        $this->assertEquals(-5.6, $box->refresh()->latitude);
        $this->assertEquals(105.5, $this->getJson('/api/topology')->json('boxes.0.longitude'));
    }

    public function test_connection_updates_descendants_and_rejects_cycles_and_busy_ports(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $olt = MasterOlt::create(['name' => 'OLT Core', 'host' => '192.0.2.1', 'brand' => 'Hioso', 'total_pon_ports' => 4]);
        $pon = OltPonPort::create(['olt_id' => $olt->id, 'pon_index' => 1, 'name' => 'PON 1']);
        foreach (['A','B','C'] as $name) {
            $boxes[] = Odp::create(['nama' => $name, 'rasio_distribusi' => '1:8', 'total_ports' => 8]);
        }
        [$a,$b,$c] = $boxes;
        $source = ['source' => 'box', 'id' => $a->id, 'port' => 1];
        $this->putJson("/api/topology/box/{$b->id}/source", $source)->assertOk();
        $this->putJson("/api/topology/box/{$c->id}/source", $source)->assertUnprocessable();
        $this->putJson("/api/topology/box/{$a->id}/source", ['source' => 'box', 'id' => $b->id, 'port' => 2])->assertUnprocessable();
        $this->putJson("/api/topology/box/{$a->id}/source", ['source' => 'pon', 'id' => $pon->id])->assertOk();
        $this->assertEquals($pon->id, $b->refresh()->pon_port_id);
        $this->assertEquals($olt->id, $b->olt_id);
    }
}
