<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class KtpOcrService
{
    public function __construct(
        private OpenRouterService $openRouterService
    ) {}

    public function analyzePhoto(UploadedFile|string $file): array
    {
        $empty = [
            'success' => false,
            'nik' => null,
            'nama' => null,
            'jenis_kelamin' => null,
            'alamat' => null,
            'confidence' => 0,
            'source' => 'none',
            'error' => null,
        ];

        if (!$this->openRouterService->isConfigured()) {
            $empty['error'] = 'OpenRouter API key belum dikonfigurasi.';
            return $empty;
        }

        try {
            $path = $file instanceof UploadedFile ? $file->getRealPath() : $file;
            if (!$path || !file_exists($path)) {
                $empty['error'] = 'File foto KTP tidak ditemukan.';
                return $empty;
            }

            $mimeType = $file instanceof UploadedFile
                ? ($file->getMimeType() ?: 'image/jpeg')
                : (mime_content_type($path) ?: 'image/jpeg');
            $base64 = base64_encode(file_get_contents($path));

            $prompt = 'Anda adalah sistem OCR KTP Indonesia (e-KTP). Baca foto KTP ini dengan teliti dan kembalikan JSON valid saja tanpa markdown: '
                . '{"nik":"16 digit angka atau null","nama":"NAMA LENGKAP atau null","jenis_kelamin":"male atau female atau null","alamat":"alamat lengkap gabungan jalan/dusun/RT/RW/desa/kecamatan atau null","confidence":0-100}. '
                . 'Aturan: nik wajib 16 digit angka saja tanpa spasi/tanda baca; jenis_kelamin "male" untuk LAKI-LAKI dan "female" untuk PEREMPUAN.';

            $res = $this->openRouterService->visionJson($prompt, $base64, $mimeType, 'ktp_ocr', [
                'timeout' => 30,
                'max_tokens' => 450,
            ]);

            if (!$res['ok'] || !is_array($res['data'])) {
                $empty['error'] = $res['error'] ?: 'Gagal membaca KTP dengan AI.';
                return $empty;
            }

            $data = $res['data'];
            $nikRaw = preg_replace('/\D/', '', (string) ($data['nik'] ?? ''));
            $nik = strlen($nikRaw) === 16 ? $nikRaw : (strlen($nikRaw) >= 12 ? $nikRaw : null);
            $nama = trim((string) ($data['nama'] ?? ''));
            $alamat = trim((string) ($data['alamat'] ?? ''));

            $genderRaw = strtolower(trim((string) ($data['jenis_kelamin'] ?? '')));
            $gender = match (true) {
                in_array($genderRaw, ['male', 'laki-laki', 'laki', 'l', 'pria'], true) => 'male',
                in_array($genderRaw, ['female', 'perempuan', 'wanita', 'p'], true) => 'female',
                default => null,
            };

            return [
                'success' => (bool) ($nik || $nama !== '' || $alamat !== ''),
                'nik' => $nik,
                'nama' => $nama !== '' ? $nama : null,
                'jenis_kelamin' => $gender,
                'alamat' => $alamat !== '' ? $alamat : null,
                'confidence' => (int) ($data['confidence'] ?? ($nik ? 90 : 65)),
                'source' => 'openrouter_vision',
                'model' => $res['model'],
                'error' => null,
            ];
        } catch (\Throwable $e) {
            Log::warning('KTP OCR failed: ' . $e->getMessage());
            $empty['error'] = 'Terjadi kesalahan saat memindai KTP.';
            return $empty;
        }
    }
}
