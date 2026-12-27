<?php

namespace App\Http\Controllers;

use App\Models\SiteSetting;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InternetPositifController extends Controller
{
    private const TABLE = 'internet_positif_domains';
    private const KEY = 'internet_positif_notice';
    private const CATEGORIES = ['Judi online', 'Pornografi', 'Penipuan', 'Malware', 'Lainnya'];
    private const DEFAULTS = [
        'title' => 'Akses ke situs ini dibatasi',
        'message' => 'Situs yang Anda tuju masuk dalam daftar blokir Rumah Kita Network. Penyaringan ini mencakup judi online, pornografi, dan konten terlarang lainnya.',
        'phone' => '6285158025553',
    ];

    private function settings(): array
    {
        $values = json_decode(SiteSetting::get(self::KEY, '{}'), true);

        return array_intersect_key(array_filter((array) $values, 'is_string'), self::DEFAULTS) + self::DEFAULTS;
    }

    public function notice()
    {
        try {
            $settings = $this->settings();
        } catch (QueryException $e) {
            report($e);
            $settings = self::DEFAULTS;
        }

        return response()->view('internet-positif', $settings, 200, [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function saveNotice(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:90'],
            'message' => ['required', 'string', 'max:600'],
            'phone' => ['required', 'string', 'regex:/^(?:62|0)8[0-9]{8,11}$/D'],
        ], ['phone.regex' => 'Gunakan nomor WhatsApp Indonesia, misalnya 6281234567890.']);
        $data['phone'] = preg_replace('/^0/', '62', $data['phone']);
        SiteSetting::set(self::KEY, json_encode($data, JSON_THROW_ON_ERROR));

        return response()->json($data);
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:253'],
            'category' => ['nullable', Rule::in(self::CATEGORIES)],
            'status' => ['nullable', 'in:enabled,disabled'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);
        $query = DB::table(self::TABLE);
        if (($data['q'] ?? '') !== '') {
            $query->where('domain', 'like', '%'.$data['q'].'%');
        }
        if (!empty($data['category'])) {
            $query->where('category', $data['category']);
        }
        if (!empty($data['status'])) {
            $query->where('enabled', $data['status'] === 'enabled');
        }

        return response()->json([
            'domains' => $query->orderByDesc('id')->paginate(25),
            'enabled' => DB::table(self::TABLE)->where('enabled', true)->count(),
            'total' => DB::table(self::TABLE)->count(),
            'categories' => self::CATEGORIES,
            'pilot' => \App\Services\InternetPositifPilot::status(),
            'dns' => array_diff_key(\App\Services\InternetPositifDns::status(), ['pin' => true]),
            'notice' => $this->settings(),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function domain(string $input, int $line = 1): string
    {
        $domain = strtolower(trim($input));
        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }
        if (!filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z][a-z0-9-]+$/D', $domain)
            || strlen($domain) > 253) {
            throw ValidationException::withMessages([
                'domain' => "Baris $line tidak valid. Masukkan nama domain saja, tanpa https://, jalur, IP atau wildcard.",
            ]);
        }

        $portal = strtolower((string) parse_url(config('app.url'), PHP_URL_HOST));
        foreach (['rumahkitanet.my.id', 'rumahkita.id', 'wa.me', $portal] as $protected) {
            if ($domain === $protected || str_ends_with($domain, '.'.$protected)
                || str_ends_with($protected, '.'.$domain)) {
                throw ValidationException::withMessages(['domain' => "Baris $line termasuk domain layanan yang dilindungi."]);
            }
        }

        return $domain;
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'domains' => ['required', 'string', 'max:127000'],
            'category' => ['required', Rule::in(self::CATEGORIES)],
        ]);
        $lines = preg_split('/\R/u', $data['domains']);
        if (count($lines) > 500) {
            throw ValidationException::withMessages(['domains' => 'Maksimal 500 baris sekali simpan.']);
        }
        $rows = [];
        $count = 0;
        $now = now();
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $domain = $this->domain($line, $index + 1);
            $rows[$domain] = [
                'domain' => $domain, 'category' => $data['category'],
                'created_at' => $now, 'updated_at' => $now,
            ];
            $count++;
        }

        $added = DB::table(self::TABLE)->insertOrIgnore(array_values($rows));

        return response()->json(['added' => $added, 'skipped' => $count - $added]);
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'domain' => ['required', 'string', 'max:254'],
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'enabled' => ['required', 'boolean'],
        ]);
        $data['domain'] = $this->domain($data['domain']);
        $query = DB::table(self::TABLE)->where('id', $id);
        abort_unless($query->exists(), 404);
        try {
            $query->update($data + ['updated_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['domain' => 'Domain sudah terdaftar.']);
        }

        return response()->noContent();
    }

    public function destroy(int $id)
    {
        abort_unless(DB::table(self::TABLE)->where('id', $id)->delete(), 404);

        return response()->noContent();
    }

    public function hosts()
    {
        return response()->streamDownload(function () {
            foreach (DB::table(self::TABLE)->where('enabled', true)->orderBy('domain')->cursor() as $row) {
                echo '0.0.0.0 '.$row->domain."\n";
            }
        }, 'internet-positif-hosts.txt', ['Content-Type' => 'text/plain', 'Cache-Control' => 'private, no-store']);
    }
}
