<?php

namespace App\Services;

use App\Models\MasterMikrotik;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class InternetPositifPilot
{
    private const KEY = 'internet-positif:pilot:v1';
    private const FILTER = '/ip/firewall/filter';
    private const LIST = '/ip/firewall/address-list';
    private const LIMIT = 10;

    public static function pending(): bool
    {
        return filled(config('mikrotik.pilot.router')) && Cache::has(self::KEY);
    }

    public static function status(): array
    {
        $state = Cache::get(self::KEY);

        return [
            'target' => $state['user'] ?? config('mikrotik.pilot.user'),
            'phase' => !$state ? 'off' : ($state['until'] <= now()->timestamp ? 'cleanup' : $state['phase']),
            'until' => $state['until'] ?? null,
            'last' => $state['last'] ?? null,
            'count' => $state['count'] ?? 0,
            'limit' => self::LIMIT,
        ];
    }

    private function ensure(bool $ok, string $reason): void
    {
        if (!$ok) {
            throw new RuntimeException($reason);
        }
    }

    protected function connect(string $host): MikroTikService
    {
        $routers = MasterMikrotik::where('is_active', true)->limit(2)->get();
        $router = $routers->first();
        $this->ensure($routers->count() === 1 && $router->host === $host && (int) $router->port === 8728
            && filled($router->username) && filled($router->password_encrypted), 'Master MikroTik internal tidak cocok.');

        return new MikroTikService($host, $router->username, $router->password_encrypted, 8728, 3);
    }

    private function identify(MikroTikService $api, string $user): array
    {
        $sessions = $api->confirmedCommand('/ppp/active/print', [
            '?name' => $user, '.proplist' => 'name,address,service,caller-id,session-id',
        ]);
        $s = $sessions[0] ?? [];
        $ip = $s['address'] ?? '';
        $this->ensure(count($sessions) === 1 && ($s['name'] ?? '') === $user && ($s['service'] ?? '') === 'pppoe'
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !empty($s['session-id'])
            && filter_var($s['caller-id'] ?? '', FILTER_VALIDATE_MAC), 'Sesi PPPoE tidak unik, terputus, atau tidak lengkap.');

        $bindings = $api->confirmedCommand('/interface/pppoe-server/print', [
            '?user' => $user, '.proplist' => 'name,user,running,dynamic,disabled',
        ]);
        $b = $bindings[0] ?? [];
        $this->ensure(count($bindings) === 1 && ($b['user'] ?? '') === $user
            && ($b['running'] ?? '') === 'true' && ($b['dynamic'] ?? '') === 'false'
            && ($b['disabled'] ?? '') === 'false' && preg_match('/^[a-zA-Z0-9_.-]{1,63}$/D', $b['name'] ?? ''),
            'Perlu satu PPPoE Server Binding statis aktif khusus akun uji. Tidak ada perubahan otomatis.');

        return ['ip' => $ip, 'interface' => $b['name'], 'session' => $s['session-id'], 'caller' => $s['caller-id']];
    }

    private function domains(): array
    {
        $domains = DB::table('internet_positif_domains')->where('enabled', true)
            ->orderBy('domain')->limit(self::LIMIT + 1)->pluck('domain')->all();
        $this->ensure(count($domains) <= self::LIMIT, 'Batas uji 10 domain. Tidak ada pemotongan daftar.');
        foreach ($domains as $domain) {
            $this->ensure(filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                && preg_match('/^[a-z0-9.-]+\.[a-z][a-z0-9-]+$/D', $domain)
                && strlen($domain) <= 253, 'Domain uji tidak valid.');
        }

        return $domains;
    }

    private function rules(MikroTikService $api, array $state): array
    {
        $rows = $api->confirmedCommand(self::FILTER.'/print', ['?comment' => $state['tag']]);
        $indexed = [];
        foreach ($rows as $row) {
            if (($row['src-address'] ?? '') === $state['identity']['ip'].'/32') {
                $row['src-address'] = $state['identity']['ip'];
            }
            $domain = $row['tls-host'] ?? '';
            $this->ensure($domain !== '' && !isset($indexed[$domain]) && preg_match('/^\*[A-Fa-f0-9]+$/D', $row['.id'] ?? '')
                && !array_diff_assoc($this->rule($state, $domain), $row)
                && ($row['disabled'] ?? '') === 'false' && ($row['invalid'] ?? 'false') === 'false',
                'Aturan uji berbeda dari rencana. Periksa tag di WinBox.');
            $indexed[$domain] = $row['.id'];
        }

        return $indexed;
    }

    private function rule(array $state, string $domain): array
    {
        return [
            'chain' => 'forward', 'action' => 'drop', 'in-interface' => $state['identity']['interface'],
            'src-address' => $state['identity']['ip'],
            'src-address-list' => $state['tag'], 'protocol' => 'tcp', 'dst-port' => '443',
            'tls-host' => $domain, 'comment' => $state['tag'],
        ];
    }

    private function gate(MikroTikService $api, array $state): ?string
    {
        $entries = $api->confirmedCommand(self::LIST.'/print', ['?list' => $state['tag']]);
        if (!$entries) {
            return null;
        }
        $row = $entries[0];
        $this->ensure(count($entries) === 1 && ($row['address'] ?? '') === $state['identity']['ip']
            && ($row['list'] ?? '') === $state['tag'] && ($row['comment'] ?? '') === $state['tag']
            && ($row['dynamic'] ?? '') === 'true' && preg_match('/^\*[A-Fa-f0-9]+$/D', $row['.id'] ?? ''),
            'Entri waktu uji berbeda. Periksa WinBox.');

        return $row['.id'];
    }

    private function stop(MikroTikService $api, array $state): void
    {
        $state['phase'] = 'cleanup';
        Cache::forever(self::KEY, $state);
        if ($id = $this->gate($api, $state)) {
            $api->confirmedCommand(self::LIST.'/remove', ['.id' => $id]);
        }
        foreach ($this->rules($api, $state) as $id) {
            $api->confirmedCommand(self::FILTER.'/remove', ['.id' => $id]);
        }
        $this->ensure(!$this->gate($api, $state) && !$this->rules($api, $state), 'Pembersihan belum terverifikasi.');
        Cache::forget(self::KEY);
    }

    public function run(string $mode, ?string $confirmation = null): string
    {
        return Cache::lock(self::KEY.':lock', 240)->block(2, function () use ($mode, $confirmation) {
            $state = Cache::get(self::KEY);
            if (!$state && in_array($mode, ['sync', 'stop'], true)) {
                return 'Tidak ada uji terjadwal.';
            }
            $host = config('mikrotik.pilot.router');
            $user = config('mikrotik.pilot.user');
            $this->ensure(filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                && preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $host)
                && preg_match('/^[a-zA-Z0-9_.-]{1,64}$/D', (string) $user), 'Target uji belum dikonfigurasi.');
            $this->ensure(!$state || ($state['host'] === $host && $state['user'] === $user), 'Target berubah. Pulihkan konfigurasi uji sebelumnya.');
            $this->ensure(in_array($mode, ['check', 'start', 'sync', 'stop'], true), 'Mode tidak dikenal.');
            if ($mode === 'start') {
                $this->ensure(InternetPositifDns::status()['phase'] === 'off', 'Sinkronisasi DNS seluruh jaringan sedang aktif.');
                $this->ensure(app()->environment('testing') || !in_array(config('cache.default'), ['array', 'null'], true),
                    'Status uji memerlukan cache persisten.');
                $this->ensure(!$state && $confirmation === $user, 'Uji sudah berjalan atau konfirmasi akun tidak cocok.');
            }
            if ($mode === 'stop') {
                $state['phase'] = 'cleanup';
                Cache::forever(self::KEY, $state);
            }
            $api = $this->connect($host);
            try {
                if ($mode === 'stop' || ($mode === 'sync' && ($state['until'] <= now()->timestamp || $state['phase'] !== 'running'))) {
                    $this->stop($api, $state);
                    return 'Aturan uji telah dibersihkan.';
                }
                $identity = $this->identify($api, $user);
                $domains = $this->domains();
                if ($mode === 'check') {
                    return "Baca saja. PPPoE $user, antarmuka ".$identity['interface'].', '.count($domains).' domain.';
                }
                if ($mode === 'start') {
                    $this->ensure((bool) $domains, 'Daftar uji kosong.');
                    $state = [
                        'user' => $user, 'host' => $host, 'identity' => $identity, 'phase' => 'preparing',
                        'tag' => 'RKN-PILOT-'.Str::random(16), 'until' => now()->timestamp + 600,
                    ];
                    $this->ensure(!$this->gate($api, $state) && !$this->rules($api, $state), 'Tag sudah digunakan.');
                    $this->ensure(Cache::forever(self::KEY, $state), 'Gagal menyimpan status uji.');
                } else {
                    $this->ensure($identity === $state['identity'] && $this->gate($api, $state) !== null, 'Sesi berubah atau waktu uji habis.');
                }

                $current = $this->rules($api, $state);
                foreach (array_diff(array_keys($current), $domains) as $domain) {
                    $api->confirmedCommand(self::FILTER.'/remove', ['.id' => $current[$domain]]);
                }
                foreach (array_diff($domains, array_keys($current)) as $domain) {
                    $api->confirmedCommand(self::FILTER.'/add', $this->rule($state, $domain));
                }
                $actual = array_keys($this->rules($api, $state));
                sort($actual, SORT_STRING);
                sort($domains, SORT_STRING);
                $this->ensure($actual === $domains && $this->identify($api, $user) === $identity, 'Verifikasi daftar atau sesi gagal.');
                if ($mode === 'start') {
                    $remaining = $state['until'] - now()->timestamp;
                    $this->ensure($remaining > 0, 'Waktu persiapan habis.');
                    $api->confirmedCommand(self::LIST.'/add', [
                        'list' => $state['tag'], 'address' => $identity['ip'],
                        'timeout' => $remaining.'s', 'comment' => $state['tag'],
                    ]);
                }
                $this->ensure($this->gate($api, $state) !== null, 'Masa uji berakhir.');
                $state['phase'] = 'running';
                $state['last'] = now()->timestamp;
                $state['count'] = count($domains);
                $this->ensure(Cache::forever(self::KEY, $state), 'Status sinkronisasi tidak tersimpan.');

                return 'Daftar uji terverifikasi pada router. Tag '.$state['tag'];
            } catch (Throwable $e) {
                if ($mode !== 'check' && $state && Cache::has(self::KEY) && $mode !== 'stop') {
                    $this->stop($api, $state);
                }
                throw $e;
            } finally {
                $api->disconnect();
            }
        });
    }
}
