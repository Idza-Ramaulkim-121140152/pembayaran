<?php

namespace Tests\Feature;

use App\Models\MasterMikrotik;
use App\Services\InternetPositifDns;
use App\Services\MikroTikService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InternetPositifDnsTest extends TestCase
{
    use RefreshDatabase;

    private DnsRouter $router;
    private InternetPositifDns $dns;

    protected function setUp(): void
    {
        parent::setUp();
        MasterMikrotik::create([
            'name' => 'Test', 'host' => '10.0.0.1', 'username' => 'test', 'password_encrypted' => 'test',
            'port' => 8728, 'is_active' => true,
        ]);
        $this->router = new DnsRouter();
        $this->dns = new class($this->router) extends InternetPositifDns {
            public function __construct(private DnsRouter $api) {}
            protected function connect(MasterMikrotik $master): MikroTikService
            {
                return $this->api;
            }
        };
        $this->app->instance(InternetPositifDns::class, $this->dns);
        $this->add('example.test');
    }

    private function add(string $name): void
    {
        DB::table('internet_positif_domains')->insert(['domain' => $name, 'category' => 'Lainnya']);
    }

    public function test_explicit_activation_idempotence_reconciliation_and_cleanup(): void
    {
        $this->artisan('internet-positif:dns sync')->assertSuccessful();
        $this->artisan('internet-positif:dns check --router=10.0.0.1')->assertSuccessful();
        $this->artisan('internet-positif:dns enable --router=10.0.0.2')->assertFailed();
        $this->assertSame(0, $this->router->writes);
        $this->artisan('internet-positif:dns enable --router=10.0.0.1')->assertSuccessful();
        $this->assertSame('active', InternetPositifDns::status()['phase']);
        $this->artisan('internet-positif:dns disable --router=10.0.0.2')->assertFailed();
        $this->assertSame('active', InternetPositifDns::status()['phase']);
        $this->dns->run('sync');
        $this->assertSame(1, $this->router->writes);
        DB::table('internet_positif_domains')->update(['enabled' => false]);
        $this->add('second.test');
        $this->dns->run('sync');
        $this->assertSame(['portal.test', 'second.test'], array_column($this->router->rows, 'name'));
        $this->dns->run('disable', '10.0.0.1');
        $this->dns->run('sync');
        $this->assertSame(['portal.test'], array_column($this->router->rows, 'name'));
        $this->assertSame('off', InternetPositifDns::status()['phase']);
    }

    public function test_ownership_conflict_and_protected_domains_abort_before_writes(): void
    {
        $this->add('portal.test');
        $this->artisan('internet-positif:dns enable --router=10.0.0.1')->assertFailed();
        DB::table('internet_positif_domains')->delete();
        $this->add('rumahkitanet.my.id');
        $this->artisan('internet-positif:dns enable --router=10.0.0.1')->assertFailed();
        $this->assertSame(0, $this->router->writes);
    }

    public function test_more_than_ten_domains_continue_across_cycles_and_no_target_switch(): void
    {
        foreach (range(1, 102) as $i) {
            $this->add("website$i.test");
        }
        $this->dns->run('enable', '10.0.0.1');
        $this->assertSame(3, InternetPositifDns::status()['pending']);
        $this->travel(12)->minutes();
        $this->dns->run('sync');
        $this->assertSame(103, InternetPositifDns::status()['count']);
        MasterMikrotik::query()->update(['host' => '10.0.0.2']);
        $this->artisan('internet-positif:dns sync')->assertFailed();
        $this->assertSame('error', InternetPositifDns::status()['phase']);
        $this->assertSame(103, $this->router->writes);
    }
}

class DnsRouter extends MikroTikService
{
    public int $writes = 0;
    public array $rows = ['*0' => ['.id' => '*0', 'name' => 'portal.test', 'type' => 'A']];

    public function __construct() {}
    public function disconnect() {}

    public function confirmedCommand(string $command, array $params = []): array
    {
        if ($command === '/ip/dns/print') {
            return [['allow-remote-requests' => 'true']];
        }
        if ($command === '/ip/dns/static/print') {
            return array_values($this->rows);
        }
        $this->writes++;
        if ($command === '/ip/dns/static/add' && $params['type'] === 'NXDOMAIN' && $params['match-subdomain'] === 'no') {
            $id = '*'.dechex($this->writes);
            $this->rows[$id] = ['.id' => $id, 'match-subdomain' => 'false', 'disabled' => 'false'] + $params;
        } elseif ($command === '/ip/dns/static/remove' && $params['.id'] !== '*0') {
            unset($this->rows[$params['.id']]);
        } else {
            throw new \LogicException($command);
        }

        return [];
    }
}
