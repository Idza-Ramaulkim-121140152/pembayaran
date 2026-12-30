<?php

namespace Tests\Feature;

use App\Models\Customer;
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
        $this->postJson('/api/topology/boxes', [])->assertForbidden();
        $this->putJson('/api/topology/box/1/position', ['latitude' => -5, 'longitude' => 105])->assertForbidden();
        $this->putJson('/api/topology/box/1/source', ['source' => 'box', 'id' => 2])->assertForbidden();
    }

    public function test_only_odp_can_connect_customers_but_both_can_feed_lines(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $point = ['latitude' => -5.61, 'longitude' => 105.52, 'rasio_distribusi' => '1:8'];
        $url = '/api/topology/boxes';
        $odc = $this->postJson($url, $point + ['nama' => 'ODC-A', 'device_type' => 'odc'])
            ->assertCreated()->json('id');
        $odp = $this->postJson($url, $point + ['nama' => 'ODP-B', 'device_type' => 'odp',
            'source' => 'box', 'id' => $odc])->assertCreated()->json('id');
        $this->assertDatabaseHas('odps', ['id' => $odp, 'parent_type' => 'odc', 'parent_id' => $odc]);
        $this->getJson('/api/odp')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $odp);
        $this->getJson('/api/topology')->assertOk()->assertJsonCount(2, 'boxes');
        $customer = Customer::create(['name' => 'Test', 'phone' => '081234567890', 'due_date' => now()]);
        $body = ['customer_id' => $customer->id];
        $this->postJson("/api/odp/{$odc}/customers", $body)->assertUnprocessable();
        $this->assertNull($customer->refresh()->odp_id);
        $this->postJson("/api/odp/{$odp}/customers", $body)->assertOk();
        $this->assertEquals($odp, $customer->refresh()->odp_id);
        $child = $point + ['nama' => 'ODC-C', 'device_type' => 'odc', 'source' => 'box', 'id' => $odp];
        $this->postJson($url, $child + ['port' => 1])->assertUnprocessable();
        $this->assertDatabaseMissing('odps', ['nama' => 'ODC-C']);
        $this->postJson($url, $child + ['port' => 2])->assertCreated();
        $this->postJson($url, $child + ['port' => 3])->assertUnprocessable();
        $this->assertDatabaseHas('odps', ['nama' => 'ODC-C', 'parent_type' => 'odp', 'parent_port' => 2]);
    }

    public function test_map_connections_respect_odc_outputs_and_protect_customer_ports(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $odc = Odp::create(['nama' => 'Cabinet', 'device_type' => 'odc', 'rasio_distribusi' => '1:4', 'total_ports' => 4]);
        $a = Odp::create(['nama' => 'A', 'rasio_distribusi' => '1:8']);
        $b = Odp::create(['nama' => 'B', 'rasio_distribusi' => '1:8']);
        $line = ['source' => 'box', 'id' => $odc->id, 'port' => 4];
        $this->putJson("/api/topology/box/{$a->id}/source", $line)->assertOk();
        $this->assertEquals(4, $a->refresh()->parent_port);
        $this->putJson("/api/topology/box/{$b->id}/source", $line)->assertUnprocessable();
        $this->putJson("/api/topology/box/{$b->id}/source", [...$line, 'port' => 5])->assertUnprocessable();
        $drop = ['source' => 'box', 'id' => $a->id, 'port' => 1];
        $this->putJson("/api/topology/box/{$b->id}/source", $drop)->assertOk();
        $customer = Customer::create(['name' => 'Map', 'phone' => '081234567890', 'due_date' => now()]);
        $other = Customer::create(['name' => 'Other', 'phone' => '081234567891', 'due_date' => now()]);
        $url = "/api/topology/customer/{$customer->id}/source";
        $this->putJson($url, $line)->assertUnprocessable();
        $this->putJson($url, $drop)->assertUnprocessable();
        $drop['port'] = 2;
        $drop['points'] = [[-5.6, 105.5]];
        $this->putJson($url, $drop)->assertOk();
        $this->putJson("/api/topology/customer/{$other->id}/source", $drop)->assertUnprocessable();
        $this->assertNull($other->refresh()->odp_id);
        $this->assertEquals(2, $customer->refresh()->odp_port_number);
        $this->assertEquals($drop['points'], $customer->cable_path['points']);
        $this->putJson("/api/topology/customer/{$customer->id}/path", ['from' => 'box:'.$a->id, 'points' => []])->assertOk();
        $this->assertNull($customer->refresh()->cable_path);
        $this->assertEquals(2, $customer->odp_port_number);
        $this->assertEquals($a->id, $customer->odp_id);
    }

    public function test_cable_bends_round_trip_and_edit_without_reconnecting(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $a = Odp::create(['nama' => 'A', 'rasio_distribusi' => '1:8']);
        $b = Odp::create(['nama' => 'B', 'rasio_distribusi' => '1:8']);
        $c = Odp::create(['nama' => 'C', 'rasio_distribusi' => '1:8']);
        $url = "/api/topology/box/{$b->id}";
        $points = [[-5.62, 105.551], [-5.625, 105.559]];
        $this->putJson($url.'/source', ['source' => 'box', 'id' => $a->id, 'port' => 3, 'points' => $points])->assertOk();
        $this->getJson('/api/topology')->assertOk()->assertJsonPath('boxes.1.cable_path.points', $points);
        $from = 'box:'.$a->id;
        foreach ([[[91, 105]], [[-5, 181]], [[1]], ['bad'], array_fill(0,501,[1,2])] as $bad) {
            $this->putJson($url.'/path', ['from' => $from, 'points' => $bad])->assertUnprocessable();
        }
        $this->putJson($url.'/path', ['from' => 'box:'.$c->id, 'points' => []])->assertUnprocessable();
        $this->assertEquals($points, $b->refresh()->cable_path['points']);
        $this->putJson($url.'/path', ['from' => $from, 'points' => [$points[1]]])->assertOk();
        $this->assertEquals([$points[1]], $b->refresh()->cable_path['points']);
        $this->assertEquals(3, $b->parent_port);
        $this->putJson($url.'/source', ['source' => 'box', 'id' => $c->id, 'port' => 2])->assertOk();
        $this->assertNull($b->refresh()->cable_path);
    }

    public function test_map_survives_missing_or_partial_cable_migration(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $a = Odp::create(['nama' => 'A', 'rasio_distribusi' => '1:8']);
        $b = Odp::create(['nama' => 'B', 'rasio_distribusi' => '1:8']);
        $migration = require database_path('migrations/2026_12_30_000001_add_topology_cable_paths.php');
        $migration->down();
        $this->getJson('/api/topology')->assertOk()->assertJsonCount(2, 'boxes')
            ->assertJsonPath('paths_ready', false);
        $url = "/api/topology/box/{$b->id}";
        $body = ['source' => 'box', 'id' => $a->id, 'port' => 1];
        $this->putJson($url.'/source', $body + ['points' => [[-5,105]]])->assertUnprocessable();
        $this->assertNull($b->refresh()->parent_id);
        $this->putJson($url.'/source', $body)->assertOk();
        $this->putJson($url.'/path', ['from' => 'box:'.$a->id, 'points' => []])->assertUnprocessable();
        \Illuminate\Support\Facades\Schema::table('odps', fn ($table) => $table->json('cable_path')->nullable());
        $this->getJson('/api/topology')->assertOk()->assertJsonPath('paths_ready', false);
        $migration->up();
        $this->getJson('/api/topology')->assertOk()->assertJsonPath('paths_ready', true);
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
        $this->putJson("/api/topology/box/{$c->id}/source", ['source' => 'pon', 'id' => $pon->id])->assertUnprocessable();
        $this->assertEquals($pon->id, $b->refresh()->pon_port_id);
        $this->assertEquals($olt->id, $b->olt_id);
    }
}
