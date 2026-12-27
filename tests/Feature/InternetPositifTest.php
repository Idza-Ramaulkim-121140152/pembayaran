<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InternetPositifTest extends TestCase
{
    use RefreshDatabase;

    public function test_notice_is_public_and_does_not_forward_browsing_data(): void
    {
        $response = $this->get('/internet-positif?url=private.example', ['Referer' => 'https://private.example/']);
        $response->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeaderMissing('Set-Cookie')
            ->assertSee('Rumah Kita Network')
            ->assertSee('Akses ke situs ini dibatasi')
            ->assertSee('https://wa.me/6285158025553')
            ->assertDontSee('private.example')
            ->assertDontSee('<script', false);

        $this->assertFileExists(public_path('logo_baru.png'));
    }

    public function test_only_authorized_admins_can_manage_or_download_domains(): void
    {
        $this->getJson('/api/internet-positif')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'teknisi']));
        $this->get('/settings/internet-positif')->assertForbidden();
        $this->getJson('/api/internet-positif/hosts')->assertForbidden();
        $this->putJson('/api/internet-positif/notice', [])->assertForbidden();
        $this->postJson('/api/internet-positif/domains', [])->assertForbidden();
    }

    public function test_domain_management_and_private_export(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $url = '/api/internet-positif/domains';
        $data = ['category' => 'Judi online', 'domains' => "A.test.\na.test\nb.test"];
        $this->postJson($url, $data)->assertOk()->assertJson(['added' => 2, 'skipped' => 1]);
        $result = $this->getJson('/api/internet-positif?q=a.test')->assertOk()->assertJsonPath('domains.total', 1);
        $id = $result->json('domains.data.0.id');
        $edit = ['category' => 'Malware', 'enabled' => false];
        $this->putJson("$url/$id", $edit + ['domain' => 'B.test'])->assertUnprocessable();
        $this->putJson("$url/$id", $edit + ['domain' => 'c.test'])->assertNoContent();
        $this->postJson($url, ['domains' => 'c.test'] + $data)->assertJsonPath('added', 0);
        $this->getJson('/api/internet-positif?status=disabled&category=Malware')->assertJsonPath('domains.total', 1);
        $this->assertSame("0.0.0.0 b.test\n", $this->get('/api/internet-positif/hosts')->assertOk()->streamedContent());
        $this->get('/internet-positif')->assertDontSee('b.test');
        $this->deleteJson("$url/$id")->assertNoContent();
        $this->assertDatabaseCount('internet_positif_domains', 1);
    }

    public function test_invalid_import_never_saves_a_partial_list(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'superadmin']));
        foreach (['*.test', 'https://a.test', '127.0.0.1', 'bad.test/path', 'wa.me', 'www.rumahkitanet.my.id'] as $bad) {
            $this->postJson('/api/internet-positif/domains', [
                'domains' => "valid.test\n".$bad, 'category' => 'Lainnya',
            ])->assertUnprocessable();
        }
        $this->assertDatabaseCount('internet_positif_domains', 0);
    }

    public function test_published_notice_is_escaped_and_contact_validated(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'superadmin']));
        $data = ['title' => 'Judul baru', 'message' => '<script>demo</script>', 'phone' => '081234567890'];
        $this->putJson('/api/internet-positif/notice', $data)->assertOk();
        $this->putJson('/api/internet-positif/notice', ['phone' => 'bad'] + $data)->assertUnprocessable();
        $this->get('/internet-positif')->assertSee('Judul baru')->assertSee($data['message'])
            ->assertDontSee('<script>', false)->assertSee('https://wa.me/6281234567890');
    }

    public function test_existing_billing_redirect_stays_separate(): void
    {
        $this->get('/blocked')->assertRedirect('/isolir');
    }
}
