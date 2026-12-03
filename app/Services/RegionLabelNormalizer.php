<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\MasterWilayahDesa;
use App\Models\MasterWilayahDusun;
use App\Models\MasterWilayahKecamatan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class RegionLabelNormalizer
{
    /**
     * Fallback nama dusun resmi untuk kode area legacy ketika master_wilayah_dusuns
     * belum memiliki baris atau belum terhubung ke data pelanggan lama.
     *
     * @var array<string, string>
     */
    private const LEGACY_CODE_FALLBACK_NAMES = [
        'CJA' => 'Cinta Jaya',
        'KALTAMCJA' => 'Cinta Jaya',
        'CNS' => 'Cintasari',
        'KALTAMCNS' => 'Cintasari',
        'KBS' => 'Kebun Agung Selatan',
        'KALTAMKBS' => 'Kebun Agung Selatan',
        'KBU' => 'Kebun Agung Utara',
        'KALTAMKBU' => 'Kebun Agung Utara',
        'MGS' => 'Margasari',
        'KALTAMMGS' => 'Margasari',
        'RJS' => 'Rejosari',
        'KALTAMRJS' => 'Rejosari',
        'SMD' => 'Sumedang',
        'KALTAMSMD' => 'Sumedang',
    ];

    private bool $catalogLoaded = false;

    /** @var array<string, string> */
    private array $dusunsByCollapsed = [];

    /** @var array<string, string> */
    private array $desasByCollapsed = [];

    /** @var array<string, string> */
    private array $kecamatansByCollapsed = [];

    /** @var array<string, string> */
    private array $dusunByCompositeCode = [];

    /** @var array<string, string> */
    private array $dusunByShortCode = [];

    /** @var array<int, array{collapsed: string, label: string}> */
    private array $dusunSearchEntries = [];

    /** @var array<int, array{collapsed: string, label: string}> */
    private array $desaSearchEntries = [];

    /**
     * @return array{label: string, key: string, from_master: bool}
     */
    public function resolveCustomerRegion(?Customer $customer): array
    {
        if (!$customer) {
            return ['label' => 'Tidak Terdata', 'key' => 'tidakterdata', 'from_master' => false];
        }

        $this->ensureCatalogLoaded();

        // 1. Relasi Dusun eksplisit dari master wilayah
        if ($customer->dusun?->name) {
            $cleanDusun = $this->cleanRegionSegment($customer->dusun->name, $customer->desa?->name);
            if ($cleanDusun !== '') {
                return $this->makeMasterResult($cleanDusun, $this->dusunsByCollapsed);
            }
        }

        // 2. Kode area / prefix PPPoE pelanggan lama (misal CNS, KALTAMCNS, LBR, KALMRKLBR)
        $fromCode = $this->resolveFromCodes($customer);
        if ($fromCode !== null) {
            return ['label' => $fromCode, 'key' => $this->collapseKey($fromCode), 'from_master' => true];
        }

        // 3. Cocokkan alamat ke master dusun (menangani "Cintasari, Taman Agung", "Cinta Sari", dll.)
        $rawAddress = trim((string) ($customer->address ?? ''));
        if ($rawAddress !== '') {
            $fromAddressDusun = $this->matchAddressAgainstEntries($rawAddress, $this->dusunsByCollapsed, $this->dusunSearchEntries);
            if ($fromAddressDusun !== null) {
                return ['label' => $fromAddressDusun, 'key' => $this->collapseKey($fromAddressDusun), 'from_master' => true];
            }
        }

        // 4. Relasi Desa eksplisit
        if ($customer->desa?->name) {
            $cleanDesa = $this->cleanRegionSegment($customer->desa->name);
            if ($cleanDesa !== '') {
                return $this->makeMasterResult($cleanDesa, $this->desasByCollapsed);
            }
        }

        // 5. Cocokkan alamat ke master desa (menangani "taman agung" -> "Taman Agung")
        if ($rawAddress !== '') {
            $fromAddressDesa = $this->matchAddressAgainstEntries($rawAddress, $this->desasByCollapsed, $this->desaSearchEntries);
            if ($fromAddressDesa !== null) {
                return ['label' => $fromAddressDesa, 'key' => $this->collapseKey($fromAddressDesa), 'from_master' => true];
            }
        }

        // 6. Relasi Kecamatan eksplisit atau kecocokan alamat ke kecamatan
        if ($customer->kecamatan?->name) {
            $cleanKec = $this->cleanRegionSegment($customer->kecamatan->name);
            if ($cleanKec !== '') {
                return $this->makeMasterResult($cleanKec, $this->kecamatansByCollapsed);
            }
        }

        if ($rawAddress !== '') {
            $fromAddressKec = $this->matchAddressAgainstEntries($rawAddress, $this->kecamatansByCollapsed, []);
            if ($fromAddressKec !== null) {
                return ['label' => $fromAddressKec, 'key' => $this->collapseKey($fromAddressKec), 'from_master' => true];
            }
        }

        // 7. Fallback bersih untuk data legacy tanpa master wilayah (misal kode area atau alamat)
        $areaCode = trim((string) ($customer->area_code ?? ''));
        if ($areaCode !== '') {
            return [
                'label' => strtoupper($areaCode),
                'key' => $this->collapseKey($areaCode),
                'from_master' => false,
            ];
        }

        if ($rawAddress !== '') {
            $cleanedFallback = $this->normalizeFallbackAddress($rawAddress);
            $collapsed = $this->collapseKey($cleanedFallback);
            if ($cleanedFallback !== '' && $collapsed !== '') {
                return [
                    'label' => $cleanedFallback,
                    'key' => $collapsed,
                    'from_master' => false,
                ];
            }
        }

        return ['label' => 'Tidak Terdata', 'key' => 'tidakterdata', 'from_master' => false];
    }

    public function resolveLabel(?Customer $customer): string
    {
        return $this->resolveCustomerRegion($customer)['label'];
    }

    /**
     * Kelompokkan item laporan berdasarkan key wilayah terkanonisasi sehingga variasi penulisan
     * (spasi, huruf besar/kecil, "X, Desa", maupun kode area) tergabung menjadi 1 wilayah.
     *
     * @template T
     * @param Collection<int, T> $items
     * @param callable(T): ?Customer $customerResolver
     * @param callable(Collection<int, T>, string): array<string, mixed> $rowBuilder
     * @return array<int, array<string, mixed>>
     */
    public function groupByCanonicalRegion(Collection $items, callable $customerResolver, callable $rowBuilder): array
    {
        $this->ensureCatalogLoaded();

        $resolvedItems = $items->map(function ($item) use ($customerResolver): array {
            $customer = $customerResolver($item);
            $region = $this->resolveCustomerRegion($customer);

            return [
                'item' => $item,
                'region' => $region,
            ];
        });

        // Kumpulkan nama wilayah tunggal untuk mendeteksi suffix ", <Desa>" pada fallback non-master
        $knownDesaCollapsed = array_keys($this->desasByCollapsed);
        foreach ($resolvedItems as $entry) {
            $label = $entry['region']['label'];
            if (!str_contains($label, ',') && !$entry['region']['from_master']) {
                $key = $this->collapseKey($label);
                if (strlen($key) >= 4) {
                    $knownDesaCollapsed[] = $key;
                }
            }
        }
        $knownDesaSet = array_flip(array_unique($knownDesaCollapsed));

        $buckets = [];
        foreach ($resolvedItems as $entry) {
            $region = $entry['region'];
            $label = $region['label'];

            // Jika format fallback masih "Subwilayah, Desa" dan bagian ke-2 dikenal sebagai desa/wilayah, ambil bagian utama
            if (!$region['from_master'] && str_contains($label, ',')) {
                $parts = array_values(array_filter(array_map('trim', explode(',', $label)), fn (string $p) => $p !== ''));
                if (count($parts) >= 2) {
                    $lastKey = $this->collapseKey((string) end($parts));
                    if (isset($knownDesaSet[$lastKey]) || isset($this->kecamatansByCollapsed[$lastKey])) {
                        $label = $this->normalizeDisplayCasing($this->stripAdminPrefix($parts[0]));
                        $region['label'] = $label;
                        $region['key'] = $this->collapseKey($label);
                    }
                }
            }

            $key = $region['key'] !== '' ? $region['key'] : 'tidakterdata';
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'items' => collect(),
                    'candidates' => [],
                ];
            }

            $buckets[$key]['items']->push($entry['item']);
            $buckets[$key]['candidates'][] = [
                'label' => $label,
                'from_master' => $region['from_master'],
            ];
        }

        $rows = [];
        foreach ($buckets as $bucket) {
            $displayLabel = $this->pickPreferredLabel($bucket['candidates']);
            $rows[] = $rowBuilder($bucket['items'], $displayLabel);
        }

        return $rows;
    }

    public function collapseKey(string $value): string
    {
        $stripped = $this->stripAdminPrefix($value);
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($stripped, 'UTF-8'));
    }

    private function ensureCatalogLoaded(): void
    {
        if ($this->catalogLoaded) {
            return;
        }
        $this->catalogLoaded = true;

        try {
            if (Schema::hasTable('master_wilayah_kecamatans')) {
                foreach (MasterWilayahKecamatan::query()->get(['id', 'name', 'code']) as $kec) {
                    $clean = $this->cleanRegionSegment((string) $kec->name);
                    if ($clean === '') {
                        continue;
                    }
                    $key = $this->collapseKey($clean);
                    if ($key !== '' && !isset($this->kecamatansByCollapsed[$key])) {
                        $this->kecamatansByCollapsed[$key] = $clean;
                    }
                }
            }

            if (Schema::hasTable('master_wilayah_desas')) {
                foreach (MasterWilayahDesa::with('kecamatan:id,name,code')->get(['id', 'kecamatan_id', 'name', 'code']) as $desa) {
                    $clean = $this->cleanRegionSegment((string) $desa->name);
                    if ($clean === '') {
                        continue;
                    }
                    $key = $this->collapseKey($clean);
                    if ($key !== '' && !isset($this->desasByCollapsed[$key])) {
                        $this->desasByCollapsed[$key] = $clean;
                    }
                }
            }

            if (Schema::hasTable('master_wilayah_dusuns')) {
                $dusuns = MasterWilayahDusun::with('desa.kecamatan')->get();
                $shortCodeCounts = [];
                foreach ($dusuns as $dusun) {
                    $shortCode = strtoupper(trim((string) ($dusun->code ?? '')));
                    if ($shortCode !== '') {
                        $shortCodeCounts[$shortCode] = ($shortCodeCounts[$shortCode] ?? 0) + 1;
                    }
                }

                foreach ($dusuns as $dusun) {
                    $desaName = $dusun->desa?->name;
                    $clean = $this->cleanRegionSegment((string) $dusun->name, $desaName);
                    if ($clean === '') {
                        continue;
                    }

                    $collapsed = $this->collapseKey($clean);
                    if ($collapsed !== '') {
                        if (!isset($this->dusunsByCollapsed[$collapsed]) || $this->scoreDisplayLabel($clean) > $this->scoreDisplayLabel($this->dusunsByCollapsed[$collapsed])) {
                            $this->dusunsByCollapsed[$collapsed] = $clean;
                        }
                    }

                    $canonical = $this->dusunsByCollapsed[$collapsed] ?? $clean;
                    $kecCode = strtoupper(trim((string) ($dusun->desa?->kecamatan?->code ?? '')));
                    $desaCode = strtoupper(trim((string) ($dusun->desa?->code ?? '')));
                    $dusunCode = strtoupper(trim((string) ($dusun->code ?? '')));

                    if ($kecCode !== '' && $desaCode !== '' && $dusunCode !== '') {
                        $this->dusunByCompositeCode[$kecCode . $desaCode . $dusunCode] = $canonical;
                    }
                    if ($dusunCode !== '' && (($shortCodeCounts[$dusunCode] ?? 0) === 1 || !isset($this->dusunByShortCode[$dusunCode]))) {
                        $this->dusunByShortCode[$dusunCode] = $canonical;
                    }
                }
            }
        } catch (\Throwable) {
            // Tetap aman jika tabel belum tersedia pada pengujian parsial
        }

        $this->dusunSearchEntries = $this->buildSearchEntries($this->dusunsByCollapsed);
        $this->desaSearchEntries = $this->buildSearchEntries($this->desasByCollapsed);
    }

    /**
     * @param array<string, string> $byCollapsed
     * @return array<int, array{collapsed: string, label: string}>
     */
    private function buildSearchEntries(array $byCollapsed): array
    {
        $entries = [];
        foreach ($byCollapsed as $collapsed => $label) {
            if (strlen($collapsed) >= 5) {
                $entries[] = [
                    'collapsed' => $collapsed,
                    'label' => $label,
                ];
            }
        }

        usort($entries, fn (array $a, array $b) => strlen($b['collapsed']) <=> strlen($a['collapsed']));

        return $entries;
    }

    private function resolveFromCodes(Customer $customer): ?string
    {
        $candidates = [];

        $areaCode = strtoupper(trim((string) ($customer->area_code ?? '')));
        if ($areaCode !== '') {
            $candidates[] = $areaCode;
        }

        $pppoe = trim((string) ($customer->pppoe_username ?? ''));
        if ($pppoe !== '') {
            $extracted = AreaOutageMonitorService::extractAreaCode($pppoe);
            if ($extracted) {
                $candidates[] = strtoupper($extracted);
            }
            if (str_contains($pppoe, '-')) {
                $candidates[] = strtoupper(trim(explode('-', $pppoe, 2)[0]));
            }
        }

        $legacyMap = AreaOutageMonitorService::getWilayahCodeMap();

        foreach (array_values(array_unique(array_filter($candidates))) as $code) {
            if (isset($this->dusunByCompositeCode[$code])) {
                return $this->dusunByCompositeCode[$code];
            }

            if (isset($legacyMap[$code]) && isset($this->dusunByCompositeCode[$legacyMap[$code]])) {
                return $this->dusunByCompositeCode[$legacyMap[$code]];
            }

            if (isset($this->dusunByShortCode[$code])) {
                return $this->dusunByShortCode[$code];
            }

            if (strlen($code) === 9) {
                $short3 = substr($code, -3);
                if (isset($this->dusunByShortCode[$short3])) {
                    return $this->dusunByShortCode[$short3];
                }
            }

            if (isset(self::LEGACY_CODE_FALLBACK_NAMES[$code])) {
                $fallback = self::LEGACY_CODE_FALLBACK_NAMES[$code];
                return $this->dusunsByCollapsed[$this->collapseKey($fallback)] ?? $fallback;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $byCollapsed
     * @param array<int, array{collapsed: string, label: string}> $searchEntries
     */
    private function matchAddressAgainstEntries(string $rawAddress, array $byCollapsed, array $searchEntries): ?string
    {
        $segments = preg_split('/[,;\/\n|]+/', $rawAddress) ?: [];
        foreach ($segments as $segment) {
            $cleaned = $this->cleanRegionSegment($segment);
            if ($cleaned === '') {
                continue;
            }

            $key = $this->collapseKey($cleaned);
            if ($key !== '' && isset($byCollapsed[$key])) {
                return $byCollapsed[$key];
            }
        }

        $fullCollapsed = $this->collapseKey($this->cleanRegionSegment($rawAddress));
        if ($fullCollapsed !== '') {
            foreach ($searchEntries as $entry) {
                if (str_contains($fullCollapsed, $entry['collapsed'])) {
                    return $entry['label'];
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $byCollapsed
     * @return array{label: string, key: string, from_master: bool}
     */
    private function makeMasterResult(string $cleanLabel, array $byCollapsed): array
    {
        $collapsed = $this->collapseKey($cleanLabel);
        $canonical = ($collapsed !== '' && isset($byCollapsed[$collapsed]))
            ? $byCollapsed[$collapsed]
            : $cleanLabel;

        return [
            'label' => $canonical,
            'key' => $this->collapseKey($canonical),
            'from_master' => true,
        ];
    }

    private function cleanRegionSegment(string $value, ?string $parentDesaName = null): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        if ($text === '') {
            return '';
        }

        if ($parentDesaName !== null && str_contains($text, ',')) {
            $parentKey = $this->collapseKey($parentDesaName);
            $parts = array_values(array_filter(array_map('trim', explode(',', $text)), fn (string $p) => $p !== ''));
            if (count($parts) >= 2 && $parentKey !== '' && $this->collapseKey((string) end($parts)) === $parentKey) {
                $text = $parts[0];
            }
        }

        // Buang penanda RT/RW jika menyatu di dalam segmen alamat
        $text = trim((string) preg_replace('/\b(?:rt|rw)\s*[:.]?\s*\d+(?:\s*[\/\-]\s*(?:rt|rw)?\s*[:.]?\s*\d+)?/i', '', $text));
        $text = $this->stripAdminPrefix($text);
        $text = trim($text, " \t\n\r\0\x0B,.-");

        return $this->normalizeDisplayCasing($text);
    }

    private function stripAdminPrefix(string $value): string
    {
        $cleaned = trim($value);
        $cleaned = (string) preg_replace('/^(?:dusun|dsn\.?|desa|ds\.?|kelurahan|kel\.?|kecamatan|kec\.?)\s+/i', '', $cleaned);

        return trim($cleaned);
    }

    private function normalizeFallbackAddress(string $address): string
    {
        $parts = preg_split('/[,;\n]+/', $address) ?: [];
        $cleanedParts = [];

        foreach ($parts as $part) {
            $clean = $this->cleanRegionSegment($part);
            if ($clean === '') {
                continue;
            }
            $partKey = $this->collapseKey($clean);
            if (isset($this->kecamatansByCollapsed[$partKey]) && !empty($cleanedParts)) {
                continue;
            }
            $cleanedParts[] = $clean;
        }

        if (empty($cleanedParts)) {
            return $this->normalizeDisplayCasing(trim($address));
        }

        if (count($cleanedParts) >= 2 && isset($this->desasByCollapsed[$this->collapseKey((string) end($cleanedParts))])) {
            return $cleanedParts[0];
        }

        return implode(', ', $cleanedParts);
    }

    private function normalizeDisplayCasing(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $lower = mb_strtolower($text, 'UTF-8');
        $upper = mb_strtoupper($text, 'UTF-8');

        // Pertahankan akronim pendek (misal LBR), rapikan teks yang seluruhnya huruf kecil atau huruf besar panjang
        if ($text === $lower || ($text === $upper && mb_strlen($text, 'UTF-8') > 4)) {
            return mb_convert_case($lower, MB_CASE_TITLE, 'UTF-8');
        }

        return $text;
    }

    /**
     * @param array<int, array{label: string, from_master: bool}> $candidates
     */
    private function pickPreferredLabel(array $candidates): string
    {
        if (empty($candidates)) {
            return 'Tidak Terdata';
        }

        $stats = [];
        foreach ($candidates as $candidate) {
            $label = $candidate['label'];
            if (!isset($stats[$label])) {
                $stats[$label] = [
                    'label' => $label,
                    'count' => 0,
                    'from_master' => false,
                    'score' => $this->scoreDisplayLabel($label),
                ];
            }
            $stats[$label]['count']++;
            if ($candidate['from_master']) {
                $stats[$label]['from_master'] = true;
            }
        }

        usort($stats, function (array $a, array $b): int {
            if ($a['from_master'] !== $b['from_master']) {
                return $b['from_master'] <=> $a['from_master'];
            }
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            return $b['count'] <=> $a['count'];
        });

        return $stats[0]['label'];
    }

    private function scoreDisplayLabel(string $label): int
    {
        $score = 0;
        if (!str_contains($label, ',')) {
            $score += 20;
        }
        if ($label !== mb_strtolower($label, 'UTF-8') && $label !== mb_strtoupper($label, 'UTF-8')) {
            $score += 10;
        }
        // Lebih pilih nama gabungan rapi seperti "Cintasari" dibanding "Cinta Sari" bila bukan dari master berbeda
        if (!str_contains($label, ' ')) {
            $score += 2;
        }

        return $score;
    }
}
