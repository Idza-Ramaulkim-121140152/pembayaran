<?php

namespace Tests\Feature;

use App\Models\Odp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OdpLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_pdf_only_contains_requested_odps(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $ids = [];
        foreach (range(1, 12) as $n) {
            $box = Odp::create(['nama' => sprintf('DEMO-ODP-%03d', $n), 'rasio_distribusi' => '1:8',
                'latitude' => -5.64898227, 'longitude' => 105.54316183, 'alamat_detail' => 'Jalan Melati RT 03 dekat jembatan dan balai desa']);
            if ($n !== 2) $ids[] = $box->id;
        }
        $res = $this->postJson('/api/odp/labels.pdf', ['ids' => $ids])->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $res->getContent());
        $this->assertSame(2, preg_match_all('~/Type\s*/Page\b~', $res->getContent()));
        $this->postJson('/api/odp/labels.pdf', ['ids' => [$ids[0]]])
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_no_fallback_to_all_for_invalid_selection(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPERADMIN]));
        $odc = Odp::create(['nama' => 'Cabinet', 'device_type' => 'odc', 'rasio_distribusi' => '1:8']);
        foreach ([[], [$odc->id], [999], [1,1]] as $ids) {
            $this->postJson('/api/odp/labels.pdf', compact('ids'))->assertUnprocessable();
        }
        $this->actingAs(User::factory()->create(['role' => User::ROLE_FINANCE]));
        $this->postJson('/api/odp/labels.pdf', ['ids' => [1]])->assertForbidden();
    }
}
