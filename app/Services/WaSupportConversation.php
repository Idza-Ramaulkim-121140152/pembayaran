<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\Cache;

final class WaSupportConversation
{
    private const SYMPTOM = '/\b(lemot+|lemotnya|lemood?|lelet|ngeload|lambat sekali|lambatnya|lambat banget|macet|tersendat|wifi bermasalah|tidak ada internet|gak? ada internet|wifi error|wifi eror|lambat|ngelag|lag|lama banget|muter\w*|mutar\w*|loading|buffer\w*|lola|putus\w*|patah.?patah|gangguan|bermasalah|los|merah|offline|down|mati|lamban|pelan|susah|lambret|tidak stabil|gak? stabil|gak? (?:bisa|jalan|konek|nyambung)|nggak? bisa|tidak bisa|tak bisa|tet[ae]p (?:aja|sama)|masih sama|speed turun|sinyal jelek)\b/iu';
    private const UPSET = '/\b(mksud\w*|maksud\w*|bercanda|kecewa|kesal|capek|parah|marah|gak? logika|udah (?:pake|pakai) yg|ganti bulanan)\b/iu';

    public static function wantsPackages(string $text): bool
    {
        return !preg_match(self::SYMPTOM, $text) && !preg_match(self::UPSET, $text)
            && preg_match('/\b(?:harga|daftar|info|pilihan|tanya|minta|rekomendasi|biaya)\s+(?:harga\s+)?paket\b|\bpaket (?:apa saja|apa aja|berapa|yang tersedia)\b|\bpasang baru\b/iu', $text);
    }

    private static function key(string $id): string
    {
        return 'wa_cs_support_'.hash('sha256', $id);
    }

    public static function forget(string $id): void
    {
        Cache::forget(self::key($id));
    }

    public static function save(array $ids, array $state): void
    {
        foreach (array_filter($ids) as $id) {
            Cache::put(self::key($id), $state, now()->addHours(2));
        }
    }

    // Simpan hanya tahap percakapan, tanpa menyalin nama, isi chat atau data tagihan.
    public static function plan(array $ids, ?Customer $customer, string $text, array $context): ?array
    {
        $state = [];
        foreach (array_filter($ids) as $id) {
            $state = Cache::get(self::key($id), []);
            if ($state) {
                break;
            }
        }
        if (($state['customer'] ?? null) !== $customer?->id) {
            $state = [];
        }

        $step = $state['step'] ?? null;
        $symptom = (bool) preg_match(self::SYMPTOM, $text);
        $upset = (bool) preg_match(self::UPSET, $text);
        $greeting = preg_match('/^(?:halo+|hai|hi|min|admin|p|pagi|siang|sore|malam|assalam\w*|permisi|mau (?:lapor|komplain)|ada kendala|wifi|internet|tolong)(?:[\s,!?.]+(?:min|admin|kak|pak|bu|wifi|internet|saya))*[\s.!?]*$/iu', $text);
        if ((!$step && !$symptom && !$upset && !$greeting)
            || (empty($state['problem']) && self::wantsPackages($text))) {
            return null;
        }

        $title = $customer ? 'Kak '.trim($customer->name) : 'Kak';
        if (preg_match('/^(?:sudah normal|udah normal|sudah lancar|sudah bisa|udah bisa|terima kasih|makasih|thanks|ok(?:e)?)[\s,.!]*(?:min|kak)?[.!]*$/iu', $text)) {
            return ['reply' => "Sama-sama, {$title}. Kalau ada kendala lagi, silakan kabari kami ya.", 'state' => [], 'ticket' => false];
        }

        $state['customer'] = $customer?->id;
        $state['problem'] = ($state['problem'] ?? false) || $symptom;
        $state['scope'] = ($state['scope'] ?? false) || preg_match('/\b(semua|seluruh|satu hp|1 hp|hp saya saja|cuma (?:di )?(?:hp|satu)|hanya (?:di )?(?:hp|satu))\b/iu', $text);
        $state['time'] = ($state['time'] ?? false) || preg_match('/\b(sejak|dari tadi|dari kemarin|dari pagi|tadi (?:pagi|siang|sore|malam)|kemarin|baru saja|barusan|jam \d+|\d+ (?:menit|jam|hari))\b/iu', $text);
        $state['slow'] = ($state['slow'] ?? false) || preg_match('/lemot|lelet|muter|loading|buffer|lambat|ngelag/iu', $text);

        $lead = match (true) {
            $upset => "Maaf, {$title}, kalau jawaban kami tadi membingungkan. ",
            $symptom && $state['slow'] => "Maaf, {$title}. Kami paham koneksi yang lambat mengganggu aktivitas Kakak. ",
            $symptom => "Mohon maaf atas kendala koneksinya, {$title}. ",
            $step !== null => 'Terima kasih infonya, Kak. ',
            default => "Halo, {$title}. ",
        };
        if ($upset && $state['problem'] && preg_match('/bulanan|paket|bayar|pake|pakai/iu', $text)) {
            $lead .= 'Tidak perlu ganti paket untuk melaporkan kendala ini. ';
        }

        $nameProvided = preg_match('/\b(?:atas\s*nama|a\.?n\.?|nama saya)\s*[:\-]?\s+[\pL]{2,}/iu', $text)
            || ($step === 'name' && !$upset && !$symptom && !$greeting
                && preg_match('/^[\pL][\pL .\'-]{1,60}$/u', trim($text))
                && !preg_match('/\b(semua|hp|kenapa|gimana|gmn|saja|aja|wifi|internet|sudah|udah|masih|tadi|dari|belum|paket|tolong|admin)\b/iu', $text));
        $state['identified'] = $customer || $nameProvided || ($state['identified'] ?? false);
        $ticket = false;
        if (!$state['identified']) {
            $next = 'name';
            $body = $step === 'name'
                ? 'Agar admin bisa mencari sambungan yang tepat, boleh dibantu nama yang terdaftar di tagihan?'
                : 'Boleh tahu langganan internetnya atas nama siapa?';
        } elseif (!$state['problem']) {
            $next = 'issue';
            $body = 'Kendala internetnya seperti apa, Kak?';
        } elseif (!empty($context['is_service_isolated'])) {
            $next = 'review';
            $body = 'Saat ini layanan tercatat dibatasi. Admin perlu memeriksa status langganannya terlebih dahulu.';
        } elseif (!empty($context['area_outage'])) {
            $next = 'review';
            $body = 'Saat ini ada laporan gangguan di area Kakak. Waktu pemulihannya belum bisa kami pastikan.';
        } else {
            $ticket = (bool) $customer;
            $critical = ($context['live_diagnostics']['diagnosis_code'] ?? '') === 'optical_rx_critical';
            if ($critical) {
                $next = 'review';
                $body = 'Sinyal optik terdeteksi lemah. Jalur kabel perlu diperiksa oleh teknisi.';
            } elseif (!$state['scope'] && !in_array($step, ['scope', 'time', 'review'], true)) {
                $next = 'scope';
                $body = 'Kendalanya terasa di semua perangkat atau hanya di satu HP?';
            } elseif (!$state['time'] && !in_array($step, ['time', 'review'], true)) {
                $next = 'time';
                $body = 'Sejak kapan koneksinya mulai bermasalah, Kak?';
            } else {
                $next = 'review';
                $body = $customer ? 'Detailnya sudah cukup untuk pemeriksaan lebih lanjut oleh admin.'
                    : 'Admin perlu mencocokkan nama langganan dengan data pemasangan. Kakak tidak perlu mengulang keluhannya.';
            }
        }

        // Hindari mengulang pertanyaan atau penjelasan yang sudah terkirim.
        $fingerprint = hash('sha256', $body);
        $handoff = ($state['last_body'] ?? null) === $fingerprint;
        $state['last_body'] = $fingerprint;
        $state['step'] = $next;

        return ['reply' => $lead.$body, 'state' => $state, 'ticket' => $ticket, 'handoff' => $handoff];
    }
}
