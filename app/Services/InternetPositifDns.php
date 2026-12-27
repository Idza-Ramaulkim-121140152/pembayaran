<?php

namespace App\Services;

use App\Models\MasterMikrotik;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class InternetPositifDns
{
    private const KEY = 'internet_positif_dns_v1';
    private const TAG = 'RKN-IP-V1';
    private const MENU = '/ip/dns/static';
    private const BATCH = 100;

    public static function status(): array
    {
        $state = json_decode(SiteSetting::get(self::KEY, '{}'), true);

        return (is_array($state) ? $state : []) + [
            'phase' => 'off', 'last' => null, 'count' => 0, 'pending' => 0,
        ];
    }

    private function save(array $state): void
    {
        SiteSetting::set(self::KEY, json_encode($state, JSON_THROW_ON_ERROR));
    }

    private function requireSafe(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new RuntimeException($message);
        }
    }

    protected function connect(MasterMikrotik $master): MikroTikService
    {
        $this->requireSafe(filled($master->username) && filled($master->password_encrypted), 'Akses API belum lengkap.');

        return new MikroTikService($master->host, $master->username, $master->password_encrypted, 8728, 4);
    }

    private function desired(): array
    {
        $domains = DB::table('internet_positif_domains')->where('enabled', true)->orderBy('domain')->pluck('domain')->all();
        $protected = ['rumahkitanet.my.id', 'rumahkita.id', 'wa.me', strtolower((string) parse_url(config('app.url'), PHP_URL_HOST))];
        foreach ($domains as $name) {
            $this->requireSafe(strlen($name) <= 253 && filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                && preg_match('/^[a-z0-9.-]+\.[a-z][a-z0-9-]+$/D', $name), 'Domain tidak valid.');
            foreach ($protected as $host) {
                $this->requireSafe($host !== $name && !str_ends_with($name, '.'.$host) && !str_ends_with($host, '.'.$name),
                    'Domain layanan dilindungi.');
            }
        }

        return array_fill_keys($domains, true);
    }

    private function inventory(MikroTikService $api, array $wanted): array
    {
        $owned = [];
        $rows = $api->confirmedCommand(self::MENU.'/print', [
            '.proplist' => '.id,name,type,comment,dynamic,disabled,regexp,match-subdomain',
        ]);
        foreach ($rows as $row) {
            $name = strtolower(rtrim($row['name'] ?? '', '.'));
            if (($row['comment'] ?? '') !== self::TAG) {
                $this->requireSafe(!isset($wanted[$name]), "Konflik dengan DNS lain untuk $name. Periksa WinBox.");
                continue;
            }
            $this->requireSafe($name !== '' && !isset($owned[$name]) && ($row['type'] ?? '') === 'NXDOMAIN'
                && ($row['disabled'] ?? '') === 'false' && ($row['dynamic'] ?? 'false') === 'false'
                && empty($row['regexp']) && ($row['match-subdomain'] ?? 'false') === 'false'
                && preg_match('/^\*[A-Fa-f0-9]+$/D', $row['.id'] ?? ''), 'Entri bertanda RKN-IP-V1 tidak sesuai. Periksa WinBox.');
            $owned[$name] = $row['.id'];
        }

        return $owned;
    }

    public function run(string $mode, ?string $host = null): string
    {
        return Cache::lock(self::KEY.':lock', 300)->block(2, function () use ($mode, $host) {
            $state = self::status();
            $this->requireSafe(in_array($mode, ['check', 'enable', 'sync', 'disable'], true), 'Mode tidak dikenal.');
            if ($mode === 'sync' && $state['phase'] === 'off') {
                return 'Sinkronisasi DNS nonaktif.';
            }
            $api = null;
            $authorized = false;
            $cleanup = $mode === 'disable' || ($mode === 'sync' && $state['phase'] === 'cleanup');
            $check = $mode === 'check';

            try {
                $masters = MasterMikrotik::where('is_active', true)->limit(2)->get();
                $master = $masters->first();
                $this->requireSafe($masters->count() === 1 && (int) $master->port === 8728
                    && filter_var($master->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    && preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $master->host),
                    'Harus ada tepat satu Master MikroTik aktif dengan IP privat pada API 8728.');
                $pin = hash('sha256', $master->id.'@'.$master->host);
                $this->requireSafe(($state['pin'] ?? $pin) === $pin && ($mode === 'sync' ? isset($state['pin']) : $master->host === $host),
                    'Target berbeda dari Master MikroTik yang disetujui.');
                $authorized = true;
                $this->requireSafe($cleanup || !InternetPositifPilot::pending(), 'Hentikan uji PPPoE terlebih dahulu.');
                $wanted = $cleanup ? [] : $this->desired();
                $api = $this->connect($master);
                $this->requireSafe($cleanup || ($api->confirmedCommand('/ip/dns/print')[0]['allow-remote-requests'] ?? '') === 'true',
                    'Resolver pelanggan tidak aktif. Pengaturan DNS tidak diubah.');
                $before = $this->inventory($api, $wanted);
                $add = array_diff_key($wanted, $before);
                $remove = array_diff_key($before, $wanted);
                if ($check) {
                    return sprintf('Baca saja. Target %d, tambah %d, hapus %d entri bertanda.', count($wanted), count($add), count($remove));
                }

                $state['pin'] = $pin;
                $state['phase'] = $cleanup ? 'cleanup' : 'syncing';
                $this->save($state);
                $budget = self::BATCH;
                foreach ($remove as $name => $id) {
                    if ($budget <= 0) {
                        break;
                    }
                    $api->confirmedCommand(self::MENU.'/remove', ['.id' => $id]);
                    unset($before[$name]);
                    $budget--;
                }
                foreach ($add as $name => $_) {
                    if ($budget <= 0) {
                        break;
                    }
                    $api->confirmedCommand(self::MENU.'/add', [
                        'name' => $name, 'type' => 'NXDOMAIN', 'comment' => self::TAG,
                        'match-subdomain' => 'no', 'ttl' => '1m',
                    ]);
                    $before[$name] = true;
                    $budget--;
                }
                $after = ($add || $remove) ? $this->inventory($api, $wanted) : $before;
                $this->requireSafe(!array_diff_key($after, $before) && !array_diff_key($before, $after),
                    'Pembacaan ulang DNS tidak cocok.');
                $remaining = count(array_diff_key($after, $wanted)) + count(array_diff_key($wanted, $after));
                $state['phase'] = $cleanup ? ($remaining ? 'cleanup' : 'off') : ($remaining ? 'syncing' : 'active');
                if ($state['phase'] === 'off') {
                    unset($state['pin']);
                }
                $state['last'] = now()->timestamp;
                $state['count'] = count($after);
                $state['pending'] = $remaining;
                $this->save($state);

                return sprintf('DNS %s. %d entri terverifikasi, %d perubahan tersisa.', $state['phase'], count($after), $remaining);
            } catch (Throwable $e) {
                if (($mode === 'sync' || ($authorized && !$check)) && isset($state['pin'])) {
                    $state['phase'] = $cleanup ? 'cleanup' : 'error';
                    $this->save($state);
                }
                throw $e;
            } finally {
                $api?->disconnect();
            }
        });
    }
}
