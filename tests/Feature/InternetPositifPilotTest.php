<?php

namespace Tests\Feature;

use App\Services\InternetPositifPilot;
use App\Services\MikroTikService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class InternetPositifPilotTest extends TestCase
{
    use RefreshDatabase;

    private PilotRouter $router;
    private InternetPositifPilot $pilot;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mikrotik.pilot' => ['router' => '10.0.0.1', 'user' => 'test-only']]);
        $this->router = new PilotRouter();
        $this->pilot = new class($this->router) extends InternetPositifPilot {
            public function __construct(private PilotRouter $router) {}
            protected function connect(string $host): MikroTikService
            {
                return $this->router;
            }
        };
        $this->domain('example.com');
    }

    private function domain(string $domain): void
    {
        DB::table('internet_positif_domains')->insert(['domain' => $domain, 'category' => 'Lainnya']);
    }

    private function reject(string $mode, string $confirm = 'test-only'): void
    {
        try {
            $this->pilot->run($mode, $confirm);
            $this->fail('Uji semestinya ditolak');
        } catch (RuntimeException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_check_scheduler_and_incorrect_confirmation_cannot_write(): void
    {
        $this->pilot->run('check');
        $this->pilot->run('sync');
        $this->reject('start', 'different');
        $this->router->dynamic = true;
        $this->reject('start');
        $this->router->dynamic = false;
        $this->router->sessions[] = $this->router->sessions[0];
        $this->reject('start');
        $this->router->sessions = [];
        $this->reject('start');
        $this->assertSame([], $this->router->writes);
    }

    public function test_one_session_only_and_no_writes_for_identical_list(): void
    {
        $this->pilot->run('start', 'test-only');
        $this->assertTrue(InternetPositifPilot::pending());
        $this->assertTrue($this->router->matches('test-line', '10.8.0.2', 'example.com'));
        $this->assertFalse($this->router->matches('other-line', '10.8.0.2', 'example.com'));
        $this->assertFalse($this->router->matches('test-line', '10.8.0.3', 'example.com'));
        $this->assertFalse($this->router->matches('test-line', '10.8.0.2', 'other.test'));
        $this->pilot->run('sync');
        $this->assertCount(2, $this->router->writes);
        DB::table('internet_positif_domains')->update(['enabled' => false]);
        $this->domain('next.test');
        $this->pilot->run('sync');
        $this->assertFalse($this->router->matches('test-line', '10.8.0.2', 'example.com'));
        $this->assertTrue($this->router->matches('test-line', '10.8.0.2', 'next.test'));
        $this->assertSame('600s', array_values($this->router->lists)[0]['timeout']);
        $this->pilot->run('stop');
        $this->assertSame([], $this->router->lists);
        $this->assertSame(['*1'], array_keys($this->router->rules));
        $this->assertFalse(InternetPositifPilot::pending());
    }

    public function test_reconnect_stops_pilot_instead_of_following_the_old_address(): void
    {
        $this->pilot->run('start', 'test-only');
        $this->router->sessions[0]['session-id'] = 'different';
        $this->reject('sync');
        $this->assertSame([], $this->router->lists);
        $this->assertCount(1, $this->router->rules);
    }

    public function test_expiry_never_rearms_gate(): void
    {
        $this->pilot->run('start', 'test-only');
        $this->travel(11)->minutes();
        $this->pilot->run('sync');
        $this->pilot->run('sync');
        $this->assertSame([], $this->router->lists);
        $this->assertSame('off', InternetPositifPilot::status()['phase']);
    }

    public function test_router_expiry_or_missing_session_is_not_reactivated(): void
    {
        $this->pilot->run('start', 'test-only');
        $this->router->lists = [];
        $this->reject('sync');
        $this->assertSame(['*1'], array_keys($this->router->rules));
        $this->pilot->run('start', 'test-only');
        $this->router->sessions = [];
        $this->reject('sync');
        $this->assertSame([], $this->router->lists);
        $this->assertFalse(InternetPositifPilot::pending());
    }

    public function test_unrelated_entries_and_changed_target_are_never_modified(): void
    {
        $this->pilot->run('start', 'test-only');
        $this->router->lists['*FA'] = ['list' => 'other', 'address' => '10.8.0.2'];
        config(['mikrotik.pilot.user' => 'different']);
        $this->reject('sync');
        $this->assertCount(2, $this->router->writes);
        config(['mikrotik.pilot.user' => 'test-only']);
        $this->pilot->run('stop');
        $this->assertSame(['*FA'], array_keys($this->router->lists));
        $this->assertSame(['*1'], array_keys($this->router->rules));
    }

    public function test_partial_failure_cleans_staged_rules_before_activation(): void
    {
        $this->domain('next.test');
        $this->router->failAt = 2;
        $this->reject('start');
        $this->assertSame([], $this->router->lists);
        $this->assertSame(['*1'], array_keys($this->router->rules));
        $this->assertFalse(InternetPositifPilot::pending());
    }

    public function test_large_list_and_wildcards_fail_closed(): void
    {
        $this->domain('*.test');
        $this->reject('start');
        foreach (range(1, 10) as $n) {
            $this->domain("domain$n.test");
        }
        $this->reject('start');
        $this->assertSame([], $this->router->writes);
    }
}

class PilotRouter extends MikroTikService
{
    public array $sessions = [['name' => 'test-only', 'address' => '10.8.0.2', 'service' => 'pppoe',
        'caller-id' => '02:00:00:00:00:01', 'session-id' => 'a1']];
    public bool $dynamic = false;
    public array $rules = ['*1' => ['comment' => 'existing firewall rule']];
    public array $lists = [];
    public array $writes = [];
    public int $failAt = 0;

    public function __construct() {}
    public function disconnect() {}

    public function confirmedCommand(string $command, array $params = []): array
    {
        if ($command === '/ppp/active/print' && $params['?name'] === 'test-only') {
            return $this->sessions;
        }
        if ($command === '/interface/pppoe-server/print' && $params['?user'] === 'test-only') {
            return [['name' => 'test-line', 'user' => 'test-only', 'running' => 'true',
                'disabled' => 'false', 'dynamic' => $this->dynamic ? 'true' : 'false']];
        }

        $table = match (dirname($command)) {
            '/ip/firewall/filter' => 'rules',
            '/ip/firewall/address-list' => 'lists',
            default => throw new \LogicException($command),
        };
        if (basename($command) === 'print') {
            $key = $table === 'rules' ? 'comment' : 'list';
            return array_values(array_filter($this->$table, fn ($row) => $row[$key] === $params['?'.$key]));
        }
        $this->writes[] = $command;
        if (count($this->writes) === $this->failAt) {
            throw new RuntimeException('Simulasi gagal tulis');
        }
        if (basename($command) === 'add') {
            $id = '*'.dechex(count($this->writes) + 1);
            $this->{$table}[$id] = $params + ['.id' => $id, 'dynamic' => 'true', 'disabled' => 'false'];
        } elseif (basename($command) === 'remove') {
            unset($this->{$table}[$params['.id']]);
        } else {
            throw new \LogicException($command);
        }

        return [];
    }

    public function matches(string $line, string $address, string $domain): bool
    {
        foreach ($this->rules as $rule) {
            if (($rule['in-interface'] ?? '') !== $line || $rule['tls-host'] !== $domain
                || $rule['src-address'] !== $address || $rule['chain'] !== 'forward'
                || $rule['action'] !== 'drop' || $rule['protocol'] !== 'tcp' || $rule['dst-port'] !== '443') {
                continue;
            }
            foreach ($this->lists as $entry) {
                if ($entry['address'] === $address && $entry['list'] === $rule['src-address-list']) {
                    return true;
                }
            }
        }

        return false;
    }
}
