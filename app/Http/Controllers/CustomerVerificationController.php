<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InventoryItem;
use App\Models\MasterWilayahDesa;
use App\Models\MasterWilayahDusun;
use App\Models\MasterWilayahKecamatan;
use App\Models\Odp;
use App\Models\Package;
use App\Models\PayrollProject;
use App\Models\PayrollProjectDetail;
use App\Models\NotificationLog;
use App\Models\PaymentReceiptOption;
use App\Models\SiteSetting;
use App\Models\SystemAuditLog;
use App\Models\User;
use App\Models\FinancialTransaction;
use App\Services\BillingMessageTemplateService;
use App\Services\BorrowerLoanService;
use App\Services\CustomerAgreementService;
use App\Services\CustomerAgreementWhatsAppService;
use App\Services\CustomerInstallationCostSnapshotService;
use App\Services\DynamicQrisService;
use App\Services\FinancialLedgerService;
use App\Services\GoogleSheetsService;
use App\Services\InstallationPricingService;
use App\Services\InventoryService;
use App\Services\MacAddressScannerService;
use App\Services\MikroTikService;
use App\Services\PaymentReceiverService;
use App\Services\WhatsAppGatewayService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Exception;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerVerificationController extends Controller
{
    private const SETTING_DEFAULT_INSTALLATION_LABOR_FEE = 'default_installation_labor_fee_payroll';
    private const SETTING_DEFAULT_INSTALLATION_CABLE_RATE = 'default_installation_cable_rate_payroll';
    private const DEFAULT_MOBILE_PASSWORD = 'user123';

    protected $sheetsService;
    protected $sheetsError;

    public function __construct(
        private FinancialLedgerService $financialLedgerService,
        private PaymentReceiverService $paymentReceiverService,
        private BorrowerLoanService $borrowerLoanService,
        private CustomerInstallationCostSnapshotService $installationCostSnapshotService,
        private InstallationPricingService $installationPricingService,
    )
    {
        try {
            $this->sheetsService = new GoogleSheetsService();
            $this->sheetsError = null;
        } catch (Exception $e) {
            \Log::error('Failed to initialize GoogleSheetsService: ' . $e->getMessage());
            $this->sheetsService = null;
            $this->sheetsError = $e->getMessage();
        }
    }

    /**
     * Get Google Form registration URL
     * 
     * @return \Illuminate\Http\JsonResponse
     */
    public function getFormUrl()
    {
        return response()->json([
            'form_url' => config('google.form_url', 'https://forms.gle/D7e6D1W5nJHsRiBC7')
        ]);
    }

    /**
     * Analyze modem photo to extract MAC address and device info
     */
    public function analyzeMacPhoto(Request $request)
    {
        $request->validate([
            'photo' => 'required|image|max:10240',
        ]);

        $file = $request->file('photo');
        $result = app(MacAddressScannerService::class)->analyzePhoto($file);

        return response()->json($result);
    }

    /**
     * Analyze KTP photo using OpenRouter Vision to extract NIK, name, gender, and address
     */
    public function scanKtpPhoto(Request $request)
    {
        $request->validate([
            'photo' => 'required|image|max:10240',
        ]);

        $file = $request->file('photo');
        $result = app(\App\Services\KtpOcrService::class)->analyzePhoto($file);

        return response()->json($result);
    }

    /**
     * Register a new customer in-app and sync to Google Sheets
     */
    public function registerCustomer(Request $request)
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:255',
            'tanggal_aktivasi' => 'required|date',
            'no_telp' => 'required|string|max:20',
            'nik' => 'required|string|max:32',
            'jenis_kelamin' => 'required|string|in:Laki-laki,Perempuan,male,female',
            'kecamatan_id' => 'required|integer|exists:master_wilayah_kecamatans,id',
            'desa_id' => 'required|integer|exists:master_wilayah_desas,id',
            'dusun_id' => 'required|integer|exists:master_wilayah_dusuns,id',
            'alamat' => 'nullable|string',
            'paket' => 'required|string|max:100',
            'paket_custom' => 'nullable|string|max:100',
            'biaya_pemasangan' => 'required|numeric|min:0',
            'odp' => 'nullable|string|max:64',
            'mac_address' => 'required|string|max:64',
            'foto_depan_rumah' => 'nullable|file|image|max:10240',
            'foto_ktp' => 'nullable|file|image|max:10240',
            'foto_modem' => 'nullable|file|image|max:10240',
            'foto_opm' => 'nullable|file|image|max:10240',
            'foto_depan_rumah_url' => 'nullable|string',
            'foto_ktp_url' => 'nullable|string',
            'foto_modem_url' => 'nullable|string',
            'foto_opm_url' => 'nullable|string',
        ]);

        $timestamp = now()->format('d/m/Y H:i:s');
        $slug = Str::slug($validated['nama'] . '-' . time());

        $photoUrls = [];
        $photoFields = ['foto_depan_rumah', 'foto_ktp', 'foto_modem', 'foto_opm'];
        foreach ($photoFields as $field) {
            if ($request->hasFile($field) && $request->file($field)->isValid()) {
                $path = $request->file($field)->store('customer-registrations/' . $slug, 'public');
                $photoUrls[$field] = url(Storage::url($path));
            } elseif ($request->filled($field . '_url')) {
                $photoUrls[$field] = (string) $request->input($field . '_url');
            } else {
                $photoUrls[$field] = '';
            }
        }

        $kecamatan = MasterWilayahKecamatan::find($validated['kecamatan_id']);
        $desa = MasterWilayahDesa::find($validated['desa_id']);
        $dusun = MasterWilayahDusun::find($validated['dusun_id']);

        $address = $validated['alamat'] ?? '';
        if (empty($address)) {
            $address = trim(($dusun?->name ?? '') . ', ' . ($desa?->name ?? '') . ', ' . ($kecamatan?->name ?? ''), ', ');
        }

        $normalizedMac = app(MacAddressScannerService::class)->normalizeMac($validated['mac_address']) ?: strtoupper(trim($validated['mac_address']));

        $registrationPayload = [
            'timestamp' => $timestamp,
            'google_sheets_timestamp' => $timestamp,
            'nama' => $validated['nama'],
            'name' => $validated['nama'],
            'tanggal_aktivasi' => $validated['tanggal_aktivasi'],
            'activation_date' => $validated['tanggal_aktivasi'],
            'no_telp' => $validated['no_telp'],
            'phone' => $validated['no_telp'],
            'nik' => $validated['nik'],
            'contract_ktp_number' => $validated['nik'],
            'jenis_kelamin' => in_array($validated['jenis_kelamin'], ['Perempuan', 'female']) ? 'Perempuan' : 'Laki-laki',
            'gender' => in_array($validated['jenis_kelamin'], ['Perempuan', 'female']) ? 'female' : 'male',
            'paket' => $validated['paket'],
            'package_type' => $validated['paket'],
            'paket_custom' => $validated['paket_custom'] ?? '',
            'custom_package' => $validated['paket_custom'] ?? '',
            'alamat' => $address,
            'address' => $address,
            'desa' => $desa?->name ?? '',
            'dusun' => $dusun?->name ?? '',
            'kecamatan_id' => (int) $validated['kecamatan_id'],
            'desa_id' => (int) $validated['desa_id'],
            'dusun_id' => (int) $validated['dusun_id'],
            'foto_depan_rumah' => $photoUrls['foto_depan_rumah'],
            'foto_ktp' => $photoUrls['foto_ktp'],
            'foto_modem' => $photoUrls['foto_modem'],
            'foto_opm' => $photoUrls['foto_opm'],
            'photo_front_url' => $photoUrls['foto_depan_rumah'],
            'photo_ktp_url' => $photoUrls['foto_ktp'],
            'photo_modem_url' => $photoUrls['foto_modem'],
            'photo_opm_url' => $photoUrls['foto_opm'],
            'harga' => (string) $validated['biaya_pemasangan'],
            'biaya_pemasangan' => (string) $validated['biaya_pemasangan'],
            'installation_fee' => (int) $validated['biaya_pemasangan'],
            'odp' => $validated['odp'] ?? '',
            'mac_address' => $normalizedMac,
            'contract_router_mac' => $normalizedMac,
        ];

        // 1. Simpan di local pending registry agar verifikasi bisa langsung membacanya
        $allLocalRegs = Cache::get('customer_registrations_pending', []);
        $allLocalRegs[$timestamp] = $registrationPayload;
        Cache::put('customer_registrations_pending', $allLocalRegs, now()->addDays(30));

        // 2. Sinkronkan ke Google Sheets via REST API
        $sheetsSynced = false;
        if ($this->sheetsService) {
            try {
                $sheetsSynced = $this->sheetsService->appendCustomerRow($registrationPayload);
            } catch (\Throwable $e) {
                Log::warning('Failed appending customer registration to Google Sheets', ['error' => $e->getMessage()]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Pelanggan berhasil didaftarkan' . ($sheetsSynced ? ' dan disinkronkan ke Google Sheets.' : '.'),
            'timestamp' => $timestamp,
            'encoded_timestamp' => base64_encode($timestamp),
            'sheets_synced' => $sheetsSynced,
            'data' => $registrationPayload,
        ]);
    }

    /**
     * Fetch pending customers from Google Sheets & Local in-app registrations
     * 
     * @return \Illuminate\Http\JsonResponse
     */
    public function fetchPendingCustomers()
    {
        $verifiedTimestamps = Customer::whereNotNull('google_sheets_timestamp')
            ->pluck('google_sheets_timestamp')
            ->map(fn($t) => trim((string)$t))
            ->toArray();

        $deletedTimestamps = Cache::get('customer_registrations_deleted', []);
        $excludedTimestamps = array_unique(array_merge($verifiedTimestamps, $deletedTimestamps));

        $pendingCustomers = [];
        $seenTimestamps = [];

        // 1. Ambil pendaftaran in-app lokal
        $localRegistrations = Cache::get('customer_registrations_pending', []);
        foreach ($localRegistrations as $timestamp => $regData) {
            $normalizedTime = trim((string)$timestamp);
            if (!in_array($normalizedTime, $excludedTimestamps, true) && !isset($seenTimestamps[$normalizedTime])) {
                $pendingCustomers[] = $regData;
                $seenTimestamps[$normalizedTime] = true;
            }
        }

        // 2. Ambil pendaftaran dari Google Sheets jika aktif
        if ($this->sheetsService) {
            try {
                $sheetsPending = $this->sheetsService->fetchPendingCustomers();
                foreach ($sheetsPending as $cust) {
                    $normalizedTime = trim((string)($cust['timestamp'] ?? ''));
                    if ($normalizedTime !== '' && !isset($seenTimestamps[$normalizedTime]) && !in_array($normalizedTime, $excludedTimestamps, true)) {
                        $pendingCustomers[] = $cust;
                        $seenTimestamps[$normalizedTime] = true;
                    }
                }
            } catch (Exception $e) {
                \Log::warning('Failed to fetch pending customers from Google Sheets: ' . $e->getMessage());
            }
        }

        // Urutkan dari yang terbaru
        usort($pendingCustomers, function ($a, $b) {
            return strcmp((string)($b['timestamp'] ?? ''), (string)($a['timestamp'] ?? ''));
        });

        return response()->json([
            'success' => true,
            'data' => $pendingCustomers,
            'count' => count($pendingCustomers)
        ]);
    }

    /**
     * Delete a pending customer registration (Super Admin & Admin only)
     * 
     * @param Request $request
     * @param string|null $timestamp (base64 encoded or plain)
     * @return \Illuminate\Http\JsonResponse
     */
    public function deletePendingCustomer(Request $request, $timestamp = null)
    {
        $user = $request->user();
        if (!$user || !in_array($user->role, [User::ROLE_SUPERADMIN, User::ROLE_ADMIN], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Super Admin atau Administrator yang diizinkan menghapus data ini.'
            ], 403);
        }

        $rawTimestamp = $timestamp ?? $request->input('timestamp');
        if (empty($rawTimestamp)) {
            return response()->json([
                'success' => false,
                'message' => 'Timestamp pendaftaran tidak ditemukan.'
            ], 400);
        }

        $decodedTimestamp = base64_decode($rawTimestamp, true);
        if ($decodedTimestamp === false || !preg_match('/[0-9]/', $decodedTimestamp)) {
            $decodedTimestamp = $rawTimestamp;
        }
        $decodedTimestamp = trim((string)$decodedTimestamp);

        // 1. Hapus dari local registry pending jika ada
        $localRegistrations = Cache::get('customer_registrations_pending', []);
        $deletedFromLocal = false;
        $customerInfo = null;

        if (isset($localRegistrations[$decodedTimestamp])) {
            $customerInfo = $localRegistrations[$decodedTimestamp];
            unset($localRegistrations[$decodedTimestamp]);
            $deletedFromLocal = true;
        }

        foreach ($localRegistrations as $k => $v) {
            if (trim((string)$k) === $decodedTimestamp || trim((string)($v['timestamp'] ?? '')) === $decodedTimestamp) {
                if (!$customerInfo) {
                    $customerInfo = $v;
                }
                unset($localRegistrations[$k]);
                $deletedFromLocal = true;
            }
        }

        if ($deletedFromLocal) {
            Cache::put('customer_registrations_pending', $localRegistrations, now()->addDays(30));
        }

        // 2. Tambahkan ke blacklist deleted registrations (supaya dari Google Sheets atau sumber lain tidak muncul lagi)
        $deletedTimestamps = Cache::get('customer_registrations_deleted', []);
        if (!in_array($decodedTimestamp, $deletedTimestamps, true)) {
            $deletedTimestamps[] = $decodedTimestamp;
            Cache::put('customer_registrations_deleted', array_values(array_unique($deletedTimestamps)), now()->addYears(1));
        }

        // 3. Jika sheetsService aktif, coba hapus/clear baris di Google Sheets
        $sheetsCleared = false;
        if ($this->sheetsService) {
            try {
                $sheetsCleared = $this->sheetsService->deleteCustomerByTimestamp($decodedTimestamp);
            } catch (\Throwable $e) {
                \Log::warning('Failed deleting row in Google Sheets for timestamp: ' . $decodedTimestamp . ' - ' . $e->getMessage());
            }
        }

        // 4. Jika ada CustomerProspect yang berelasi, tandai status rejected
        try {
            $prospect = \App\Models\CustomerProspect::where('registration_no', $decodedTimestamp)
                ->orWhere('nik', $decodedTimestamp)
                ->orWhere('id', is_numeric($decodedTimestamp) ? (int)$decodedTimestamp : 0)
                ->first();

            if ($prospect && $prospect->status !== 'installed') {
                $prospect->status = 'rejected';
                $prospect->rejection_reason = 'Dihapus dari pendaftaran pending oleh ' . $user->name;
                $prospect->save();
            }
        } catch (\Throwable $e) {
            \Log::warning('Error updating related prospect on pending customer delete: ' . $e->getMessage());
        }

        // 5. Catat audit log
        try {
            SystemAuditLog::create([
                'event_type' => 'customer_pending_deleted',
                'subject_type' => 'pending_customer',
                'subject_id' => 0,
                'actor_id' => $user->id,
                'payload' => [
                    'timestamp' => $decodedTimestamp,
                    'customer_name' => $customerInfo['nama'] ?? ($customerInfo['name'] ?? null),
                    'deleted_by' => $user->name,
                    'deleted_by_role' => $user->role,
                    'sheets_cleared' => $sheetsCleared,
                    'deleted_from_local' => $deletedFromLocal,
                ],
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Failed creating audit log for pending customer deletion: ' . $e->getMessage());
        }

        \Log::info("Pending customer registration deleted: {$decodedTimestamp} by user {$user->name} ({$user->role})");

        return response()->json([
            'success' => true,
            'message' => 'Data pendaftaran pending berhasil dihapus.',
            'timestamp' => $decodedTimestamp,
            'sheets_cleared' => $sheetsCleared,
        ]);
    }

    /**
     * Get customer detail by timestamp for verification with auto-populated relations
     * 
     * @param string $timestamp (base64 encoded)
     * @return \Illuminate\Http\JsonResponse
     */
    public function getCustomerForVerification($timestamp)
    {
        try {
            $decodedTimestamp = base64_decode($timestamp, true);
            if ($decodedTimestamp === false || !preg_match('/[0-9]/', $decodedTimestamp)) {
                $decodedTimestamp = $timestamp;
            }
            
            if (!$decodedTimestamp) {
                return response()->json([
                    'error' => 'Invalid timestamp format'
                ], 400);
            }

            $deletedTimestamps = Cache::get('customer_registrations_deleted', []);
            if (in_array($decodedTimestamp, $deletedTimestamps, true)) {
                return response()->json([
                    'error' => 'Data pendaftaran pelanggan sudah dihapus'
                ], 404);
            }

            $sheetsData = null;

            // 1. Cek registry in-app lokal terlebih dahulu
            $localRegistrations = Cache::get('customer_registrations_pending', []);
            if (isset($localRegistrations[$decodedTimestamp])) {
                $sheetsData = $localRegistrations[$decodedTimestamp];
            }

            // 2. Jika tidak ada di lokal, cari di Google Sheets
            if (!$sheetsData && $this->sheetsService) {
                $sheetsData = $this->sheetsService->getCustomerByTimestamp($decodedTimestamp);
            }

            // 3. Jika tidak ada di lokal maupun sheets, cari di CustomerProspect
            if (!$sheetsData) {
                $prospect = \App\Models\CustomerProspect::where('registration_no', $decodedTimestamp)
                    ->orWhere('nik', $decodedTimestamp)
                    ->orWhere('id', is_numeric($decodedTimestamp) ? (int)$decodedTimestamp : 0)
                    ->first();
                if ($prospect) {
                    $sheetsData = [
                        'timestamp' => $prospect->created_at?->format('d/m/Y H:i:s') ?? now()->format('d/m/Y H:i:s'),
                        'nama' => $prospect->nama,
                        'no_telp' => $prospect->no_telp,
                        'nik' => $prospect->nik ?? '',
                        'jenis_kelamin' => $prospect->jenis_kelamin,
                        'kecamatan_id' => $prospect->kecamatan_id,
                        'desa_id' => $prospect->desa_id,
                        'dusun_id' => $prospect->dusun_id,
                        'alamat' => $prospect->alamat ?? '',
                        'paket' => $prospect->paket ?? '',
                        'paket_custom' => $prospect->paket_custom ?? '',
                        'foto_depan_rumah' => $prospect->foto_depan_rumah ?? '',
                        'foto_ktp' => $prospect->foto_ktp ?? '',
                        'biaya_pemasangan' => 250000,
                        'harga' => '250000',
                    ];
                }
            }
            
            if (!$sheetsData) {
                return response()->json([
                    'error' => 'Data pendaftaran pelanggan tidak ditemukan'
                ], 404);
            }

            // Konversi data ke format form pelanggan
            $customerData = $this->sheetsService ? $this->sheetsService->convertToCustomerData($sheetsData) : $sheetsData;

            // Resolusi Wilayah (Kecamatan, Desa, Dusun) secara otomatis jika belum terisi ID
            $kecamatanId = $sheetsData['kecamatan_id'] ?? ($customerData['kecamatan_id'] ?? null);
            $desaId = $sheetsData['desa_id'] ?? ($customerData['desa_id'] ?? null);
            $dusunId = $sheetsData['dusun_id'] ?? ($customerData['dusun_id'] ?? null);

            if (!$desaId && !empty($sheetsData['desa'])) {
                $desaMatch = MasterWilayahDesa::whereRaw('LOWER(name) = ?', [strtolower(trim((string)$sheetsData['desa']))])->first();
                if ($desaMatch) {
                    $desaId = $desaMatch->id;
                    $kecamatanId = $desaMatch->kecamatan_id;

                    if (!$dusunId && !empty($sheetsData['dusun'])) {
                        $dusunMatch = MasterWilayahDusun::where('desa_id', $desaId)
                            ->whereRaw('LOWER(name) LIKE ?', ['%' . strtolower(trim((string)$sheetsData['dusun'])) . '%'])
                            ->first();
                        if ($dusunMatch) {
                            $dusunId = $dusunMatch->id;
                        }
                    }
                }
            }

            // Pastikan seluruh field terisi lengkap dalam format form frontend:
            $customerData['google_sheets_timestamp'] = $decodedTimestamp;
            $customerData['name'] = $customerData['name'] ?? ($sheetsData['nama'] ?? ($sheetsData['name'] ?? ''));
            $customerData['phone'] = $customerData['phone'] ?? ($sheetsData['no_telp'] ?? ($sheetsData['phone'] ?? ''));
            $customerData['package_type'] = $customerData['package_type'] ?? ($sheetsData['paket'] ?? ($sheetsData['package_type'] ?? ''));
            $customerData['custom_package'] = $customerData['custom_package'] ?? ($sheetsData['paket_custom'] ?? '');
            $customerData['address'] = $customerData['address'] ?? ($sheetsData['alamat'] ?? ($sheetsData['address'] ?? ''));
            $customerData['odp'] = $customerData['odp'] ?? ($sheetsData['odp'] ?? '');
            
            $fee = $customerData['installation_fee'] ?? ($sheetsData['biaya_pemasangan'] ?? ($sheetsData['harga'] ?? 0));
            if (is_string($fee)) {
                $fee = (int) str_replace(['Rp', '.', ',', ' '], '', $fee);
            }
            $customerData['installation_fee'] = $fee;

            // Normalisasi Tanggal Aktivasi & Due Date
            $rawActivationDate = $sheetsData['activation_date'] ?? ($sheetsData['tanggal_aktivasi'] ?? ($customerData['activation_date'] ?? ($customerData['tanggal_aktivasi'] ?? null)));
            $activationDate = null;
            if ($rawActivationDate) {
                if (is_numeric($rawActivationDate) || ctype_digit(trim((string)$rawActivationDate))) {
                    $day = (int) $rawActivationDate;
                    $activationDate = now()->year . '-' . str_pad(now()->month, 2, '0', STR_PAD_LEFT) . '-' . str_pad($day, 2, '0', STR_PAD_LEFT);
                } else {
                    try {
                        $parsedDate = \Carbon\Carbon::parse($rawActivationDate);
                        $activationDate = $parsedDate->format('Y-m-d');
                    } catch (\Exception $e) {
                        $activationDate = now()->format('Y-m-d');
                    }
                }
            } else {
                $activationDate = now()->format('Y-m-d');
            }

            try {
                $calculatedDueDate = \Carbon\Carbon::parse($activationDate)->addDays(30)->format('Y-m-d');
            } catch (\Exception $e) {
                $calculatedDueDate = now()->addDays(30)->format('Y-m-d');
            }

            $customerData['activation_date'] = $activationDate;
            $customerData['tanggal_aktivasi'] = $activationDate;
            $customerData['due_date'] = $sheetsData['due_date'] ?? ($customerData['due_date'] ?? $calculatedDueDate);

            // Normalisasi Gender
            $rawGender = strtolower((string)($sheetsData['gender'] ?? ($sheetsData['jenis_kelamin'] ?? ($customerData['gender'] ?? ($customerData['jenis_kelamin'] ?? '')))));
            $gender = '';
            if (stripos($rawGender, 'laki') !== false || stripos($rawGender, 'pria') !== false || $rawGender === 'male') {
                $gender = 'male';
            } elseif (stripos($rawGender, 'perempuan') !== false || stripos($rawGender, 'wanita') !== false || $rawGender === 'female') {
                $gender = 'female';
            }
            $customerData['gender'] = $gender;
            $customerData['jenis_kelamin'] = $gender === 'female' ? 'Perempuan' : ($gender === 'male' ? 'Laki-laki' : '');

            // Normalisasi Koordinat
            $customerData['latitude'] = (string)($sheetsData['latitude'] ?? ($customerData['latitude'] ?? ''));
            $customerData['longitude'] = (string)($sheetsData['longitude'] ?? ($customerData['longitude'] ?? ''));

            $customerData['kecamatan_id'] = $kecamatanId ? (string)$kecamatanId : '';
            $customerData['desa_id'] = $desaId ? (string)$desaId : '';
            $customerData['dusun_id'] = $dusunId ? (string)$dusunId : '';
            $customerData['contract_router_mac'] = $sheetsData['mac_address'] ?? ($sheetsData['contract_router_mac'] ?? ($sheetsData['mac'] ?? ($customerData['contract_router_mac'] ?? '')));
            $customerData['contract_ktp_number'] = $sheetsData['nik'] ?? ($sheetsData['contract_ktp_number'] ?? ($customerData['contract_ktp_number'] ?? ''));

            $photoFront = $sheetsData['foto_depan_rumah'] ?? ($sheetsData['photo_front_url'] ?? ($customerData['photo_front_url'] ?? ''));
            $photoModem = $sheetsData['foto_modem'] ?? ($sheetsData['photo_modem_url'] ?? ($customerData['photo_modem_url'] ?? ''));
            $photoKtp = $sheetsData['foto_ktp'] ?? ($sheetsData['photo_ktp_url'] ?? ($customerData['photo_ktp_url'] ?? ''));
            $photoOpm = $sheetsData['foto_opm'] ?? ($sheetsData['photo_opm_url'] ?? ($customerData['photo_opm_url'] ?? ''));

            $customerData['contract_photo_front_url'] = $photoFront;
            $customerData['contract_photo_modem_url'] = $photoModem;
            $customerData['contract_photo_ktp_url'] = $photoKtp;
            $customerData['contract_photo_opm_url'] = $photoOpm;
            $customerData['photo_front_url'] = $photoFront;
            $customerData['photo_modem_url'] = $photoModem;
            $customerData['photo_ktp_url'] = $photoKtp;
            $customerData['photo_opm_url'] = $photoOpm;
            
            $response = [
                'success' => true,
                'customer_data' => $customerData,
                'sheets_reference' => [
                    'nik' => $sheetsData['nik'] ?? '',
                    'photo_front_url' => $photoFront,
                    'photo_modem_url' => $photoModem,
                    'photo_ktp_url' => $photoKtp,
                    'photo_opm_url' => $photoOpm,
                    'mac_address' => $customerData['contract_router_mac'],
                ]
            ];

            return response()->json($response);
        } catch (Exception $e) {
            \Log::error('Failed to get customer for verification: ' . $e->getMessage());
            
            return response()->json([
                'error' => 'Failed to fetch customer data',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Verify and save customer to database
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function verifyCustomer(Request $request)
    {
        if (!$request->filled('google_sheets_timestamp')) {
            $ts = $request->input('timestamp') ?: $request->input('encoded_timestamp');
            if ($ts) {
                $decoded = base64_decode($ts, true);
                $request->merge([
                    'google_sheets_timestamp' => ($decoded !== false && preg_match('/[0-9]/', $decoded)) ? $decoded : $ts,
                ]);
            } else {
                $referer = (string) $request->header('referer');
                if (preg_match('#/customer-verification/verify/([A-Za-z0-9+/=]+)#', $referer, $matches)) {
                    $decoded = base64_decode($matches[1], true);
                    if ($decoded) {
                        $request->merge(['google_sheets_timestamp' => $decoded]);
                    }
                }
            }
        }

        if (!$request->filled('activation_date') && $request->filled('tanggal_aktivasi')) {
            $request->merge(['activation_date' => $request->input('tanggal_aktivasi')]);
        }
        if (!$request->filled('gender') && $request->filled('jenis_kelamin')) {
            $jk = strtolower((string)$request->input('jenis_kelamin'));
            $mappedGender = (stripos($jk, 'perempuan') !== false || stripos($jk, 'wanita') !== false || $jk === 'female') ? 'female' : 'male';
            $request->merge(['gender' => $mappedGender]);
        }

        $validated = $request->validate($this->verificationValidationRules());
        $agreementInput = $request->only([
            'contract_ktp_number',
            'contract_router_mac',
            'contract_device_serial',
            'contract_device_notes',
            'contract_photo_front_url',
            'contract_photo_modem_url',
            'contract_photo_ktp_url',
        ]);
        $validated = $this->normalizeHomeRouterInput($validated);
        $validated = $this->normalizeVerificationToggleInput($validated);
        $this->validateInstallationCableUsage($validated);
        $secretInfo = null;
        $createdSecretUsername = null;
        $currentUser = $request->user();
        $installationFee = (int) round((float) ($validated['installation_fee'] ?? 0));
        $installationPaymentFlow = [
            'enabled' => false,
            'selected_receiver' => null,
            'selected_receiver_is_company_finance' => false,
            'receipt_option' => null,
            'mutation_status' => null,
            'borrower' => null,
            'should_create_pending_approval' => false,
            'should_create_direct_debt' => false,
            'non_company_self_confirm_debt' => false,
            'message' => null,
            'response' => null,
        ];

        if (($validated['enable_installation_team'] ?? false)
            && $this->hasInstallationPayrollInput($validated)
            && empty($validated['installer_member_ids'])) {
            throw ValidationException::withMessages([
                'installer_member_ids' => 'Pilih minimal 1 pelaksana agar detail pemasangan bisa masuk ke payroll.',
            ]);
        }

        if ($installationFee > 0) {
            $installationPaymentFlow = $this->resolveInstallationPaymentFlow($validated, $currentUser, $installationFee);
            if ($installationPaymentFlow['response']) {
                return $installationPaymentFlow['response'];
            }
        }

        try {
            // Check if already verified
            $existingCustomer = Customer::where('google_sheets_timestamp', $validated['google_sheets_timestamp'])->first();
            
            if ($existingCustomer) {
                return response()->json([
                    'error' => 'Customer already verified',
                    'customer' => $existingCustomer
                ], 409);
            }

            [$kecamatan, $desa, $dusun, $areaPrefix] = $this->resolveMasterWilayah($validated);
            $validated['kecamatan_id'] = $kecamatan->id;
            $validated['desa_id'] = $desa->id;
            $validated['dusun_id'] = $dusun->id;
            $validated['area_code'] = $areaPrefix;
            if (empty($validated['address'])) {
                $validated['address'] = $dusun->name . ', ' . $desa->name . ', ' . $kecamatan->name;
            }

            // Auto-calculate due_date if not provided
            if (empty($validated['due_date']) && !empty($validated['activation_date'])) {
                $validated['due_date'] = \Carbon\Carbon::parse($validated['activation_date'])
                    ->addDays(30)
                    ->format('Y-m-d');
            }

            $validated['is_active'] = $validated['is_active'] ?? true;
            if ($validated['is_active']) {
                $validated['mobile_password'] = Hash::make(self::DEFAULT_MOBILE_PASSWORD);
                $validated['mobile_force_password_change'] = true;
                $validated['mobile_password_changed_at'] = null;
                $validated['mobile_password_reset_at'] = now();
                $validated['mobile_password_reset_meta'] = [
                    'reason' => 'verified_customer_default_password',
                ];
            }
            $mikrotik = app(MikroTikService::class);
            $serviceLabel = $this->resolveServiceLabelForSecret($validated);
            $profileName = $this->resolveStrictProfileName($mikrotik, $serviceLabel);
            $secretInfo = $this->createSecretWithUsernameRetry($mikrotik, $validated, $areaPrefix, $profileName);
            $createdSecretUsername = $secretInfo['name'] ?? null;
            $validated['pppoe_username'] = $secretInfo['name'] ?? null;
            $validated['pppoe_password'] = $secretInfo['password'] ?? ($validated['pppoe_password'] ?? 'admin');
            $validated['mikrotik_profile'] = $profileName;

            DB::beginTransaction();
            $frontPhoto = $validated['contract_photo_front_url'] 
                ?? ($validated['photo_front_url'] 
                ?? ($validated['foto_depan_rumah'] ?? null));

            $customerPayload = Arr::except($validated, [
                'contract_ktp_number',
                'contract_router_mac',
                'contract_device_serial',
                'contract_device_notes',
                'contract_photo_front_url',
                'contract_photo_modem_url',
                'contract_photo_ktp_url',
                'contract_installation_photos',
            ]);
            if (!empty($frontPhoto)) {
                $customerPayload['foto_depan_rumah'] = $frontPhoto;
            }
            if (isset($validated['installation_cable_used']) && (float) $validated['installation_cable_used'] > 0) {
                $customerPayload['dropcore_cable_length_meters'] = (int) round((float) $validated['installation_cable_used']);
            }

            $customer = Customer::create($customerPayload);

            $installationMutation = null;
            if ($installationPaymentFlow['enabled']) {
                try {
                    $installationMutation = $this->financialLedgerService->syncCustomerInstallationIncome(
                        $customer,
                        auth()->id(),
                        $installationPaymentFlow['mutation_status'],
                        $installationPaymentFlow['receipt_option'],
                        $installationPaymentFlow['selected_receiver'],
                    );
                } catch (Exception $ledgerException) {
                    \Log::warning('Failed to sync installation income on customer verification', [
                        'customer_id' => $customer->id,
                        'error' => $ledgerException->getMessage(),
                    ]);
                }

                if ($installationPaymentFlow['should_create_direct_debt'] && $installationPaymentFlow['borrower']) {
                    $this->borrowerLoanService->createInstallationFeeDebt(
                        $installationPaymentFlow['borrower'],
                        $customer,
                        $installationFee,
                        $currentUser,
                        $installationPaymentFlow['selected_receiver'],
                        $installationPaymentFlow['selected_receiver'],
                        $installationPaymentFlow['non_company_self_confirm_debt']
                            ? 'Biaya pemasangan self-confirm oleh akun non-keuangan perusahaan otomatis dimasukkan ke hutang.'
                            : 'Biaya pemasangan diarahkan langsung menjadi hutang tanpa menunggu approval penerima.'
                    );
                } elseif (
                    $installationPaymentFlow['should_create_pending_approval']
                    && $installationPaymentFlow['borrower']
                    && $installationPaymentFlow['selected_receiver']
                    && $installationMutation
                ) {
                    $this->borrowerLoanService->createApprovalRequest(
                        $installationPaymentFlow['borrower'],
                        null,
                        $currentUser,
                        $installationPaymentFlow['selected_receiver'],
                        $installationMutation,
                        [
                            'customer' => $customer,
                            'source_type' => 'installation_income',
                            'source_id' => $customer->id,
                            'meta' => [
                                'customer_name' => $customer->name,
                                'installation_fee' => $installationFee,
                            ],
                        ]
                    );
                }
            }

            $payrollProject = null;
            if ($validated['enable_installation_team'] ?? false) {
                $payrollProject = $this->createInstallationPayrollProject($customer, $validated);

                if ($this->shouldRecordInstallationOutflow($validated)) {
                    app(InventoryService::class)->recordInstallationOutgoing(
                        $customer,
                        [
                            'router_item_id' => $validated['installation_router_item_id'] ?? null,
                            'cable_item_id' => $validated['installation_cable_item_id'] ?? null,
                            'cable_used' => $validated['installation_cable_used'] ?? 0,
                            'notes' => $validated['installation_notes'] ?? null,
                            'payroll_project_id' => $payrollProject?->id,
                        ],
                        (int) auth()->id()
                    );
                }
            }

            $resolvedLaborFee = $this->resolveInstallationLaborFee($validated);
            $resolvedCablePayrollRate = $this->resolveInstallationCableRate($validated);
            $activePricing = $this->installationPricingService->resolveForDate($customer->activation_date);
            $this->installationCostSnapshotService->captureForVerification($customer, [
                'installation_date' => $customer->activation_date?->toDateString(),
                'cable_used_meter' => (float) ($validated['installation_cable_used'] ?? 0),
                'cable_material_price_per_meter' => (float) ($activePricing?->cable_price_per_meter ?? InstallationPricingService::DEFAULT_CABLE_PRICE_PER_METER),
                'cable_payroll_price_per_meter' => $resolvedCablePayrollRate,
                'connector_quantity' => (int) ($activePricing?->connector_quantity_default ?? InstallationPricingService::DEFAULT_CONNECTOR_QUANTITY),
                'connector_unit_price' => (float) ($activePricing?->connector_unit_price ?? InstallationPricingService::DEFAULT_CONNECTOR_UNIT_PRICE),
                'router_used' => !empty($validated['installation_router_item_id']),
                'router_unit_price' => (float) ($activePricing?->router_unit_price ?? InstallationPricingService::DEFAULT_ROUTER_UNIT_PRICE),
                'labor_fee' => $resolvedLaborFee,
                'source' => 'verification',
                'meta' => [
                    'installation_router_item_id' => $validated['installation_router_item_id'] ?? null,
                    'installation_cable_item_id' => $validated['installation_cable_item_id'] ?? null,
                    'installation_notes' => $validated['installation_notes'] ?? null,
                    'payroll_project_id' => $payrollProject?->id,
                ],
            ], auth()->id());

            DB::commit();

            $agreement = null;
            try {
                $agreement = app(CustomerAgreementService::class)->generate(
                    $customer,
                    $agreementInput,
                    $request->file('contract_installation_photos', []),
                    auth()->id()
                );

                if ($agreement && empty($customer->foto_depan_rumah)) {
                    $photoLinks = $agreement->customer_data['photo_links'] ?? [];
                    if (is_array($photoLinks)) {
                        foreach ($photoLinks as $link) {
                            $label = strtolower(trim((string) ($link['label'] ?? '')));
                            $key = strtolower(trim((string) ($link['key'] ?? '')));
                            if ((str_contains($label, 'depan') || str_contains($key, 'front')) && !empty($link['url'])) {
                                $customer->update(['foto_depan_rumah' => $link['url']]);
                                break;
                            }
                        }
                    }
                }
            } catch (\Throwable $agreementException) {
                Log::warning('Failed to generate customer agreement after verification', [
                    'customer_id' => $customer->id,
                    'error' => $agreementException->getMessage(),
                ]);
            }

            $this->sendVerificationWelcomeMessage($customer, $agreement);

            $installationPaymentQris = null;
            $isTransferInstallation = $installationFee > 0 && (
                ($validated['payment_method_type'] ?? null) === 'transfer'
                || (
                    ($validated['payment_method_type'] ?? null) !== 'tunai'
                    && $installationPaymentFlow['receipt_option']
                    && (
                        stripos((string) $installationPaymentFlow['receipt_option']->name, 'transfer') !== false
                        || stripos((string) $installationPaymentFlow['receipt_option']->name, 'qris') !== false
                        || stripos((string) $installationPaymentFlow['receipt_option']->name, 'bank') !== false
                    )
                )
            );

            if ($isTransferInstallation) {
                try {
                    $qrisService = app(DynamicQrisService::class);
                    $preferredCode = isset($validated['installation_qris_unique_code'])
                        ? (int) $validated['installation_qris_unique_code']
                        : null;
                    $uniqueCode = ($preferredCode && $preferredCode >= 1 && $preferredCode <= 999)
                        ? $preferredCode
                        : $qrisService->generateUniqueCode($installationFee);

                    $installationInvoice = Invoice::create([
                        'customer_id' => $customer->id,
                        'invoice_link' => 'inv_inst_' . Str::lower(Str::random(10)),
                        'invoice_date' => now('Asia/Jakarta')->toDateString(),
                        'due_date' => now('Asia/Jakarta')->addDays(1)->toDateString(),
                        'amount' => $installationFee,
                        'status' => 'unpaid',
                        'qris_unique_code' => $uniqueCode,
                    ]);

                    $qrisData = $qrisService->generateForInvoice($installationInvoice);

                    if ($installationMutation) {
                        $mutMeta = is_array($installationMutation->meta) ? $installationMutation->meta : [];
                        $mutMeta['installation_invoice_id'] = $installationInvoice->id;
                        $mutMeta['installation_invoice_link'] = $installationInvoice->invoice_link;
                        $mutMeta['qris_unique_code'] = $qrisData['unique_code'];
                        $mutMeta['qris_expected_amount'] = $qrisData['expected_amount'];
                        $installationMutation->update(['meta' => $mutMeta]);
                    }

                    $waSent = $this->sendInstallationTransferWhatsApp(
                        $customer,
                        $installationInvoice,
                        $qrisData,
                        $installationPaymentFlow['receipt_option'] ?? null
                    );

                    $installationPaymentQris = [
                        'invoice_id' => $installationInvoice->id,
                        'invoice_link' => $installationInvoice->invoice_link,
                        'payment_url' => url('/invoice/' . $installationInvoice->invoice_link),
                        'base_amount' => $qrisData['base_amount'],
                        'unique_code' => $qrisData['unique_code'],
                        'expected_amount' => $qrisData['expected_amount'],
                        'qr_data_uri' => $qrisData['qr_data_uri'],
                        'whatsapp_sent' => $waSent,
                    ];
                } catch (\Throwable $qrisEx) {
                    Log::warning('Failed to generate installation transfer unique code / WA notification', [
                        'customer_id' => $customer->id,
                        'error' => $qrisEx->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Customer verified and saved successfully',
                'customer' => $customer,
                'secret' => $secretInfo,
                'payroll_project' => $payrollProject,
                'agreement' => $agreement ? app(CustomerAgreementService::class)->toPayload($agreement) : null,
                'installation_income_flow' => $installationPaymentFlow['enabled'] ? [
                    'status' => $installationPaymentFlow['mutation_status'],
                    'message' => $installationPaymentFlow['message'],
                ] : null,
                'installation_payment_qris' => $installationPaymentQris,
            ]);

        } catch (ValidationException $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->cleanupCreatedSecret($createdSecretUsername);

            return response()->json([
                'error' => 'Validation failed',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->cleanupCreatedSecret($createdSecretUsername);
            Log::error('Failed to verify customer: ' . $e->getMessage());

            return response()->json([
                'error' => 'Failed to verify customer',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate preview kode unik & QRIS dinamis untuk pembayaran pemasangan via transfer sebelum submit verifikasi.
     * POST /api/customer-verification/installation-qris-preview
     */
    public function previewInstallationQris(Request $request)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:1000',
            'preferred_code' => 'nullable|integer|min:1|max:999',
        ]);

        $preview = app(DynamicQrisService::class)->generatePreviewForAmount(
            (float) $validated['amount'],
            isset($validated['preferred_code']) ? (int) $validated['preferred_code'] : null
        );

        return response()->json([
            'success' => true,
            'data' => $preview,
        ]);
    }

    /**
     * Kirim pesan WhatsApp tagihan biaya pemasangan ber-kode unik ke pelanggan.
     */
    private function sendInstallationTransferWhatsApp(
        Customer $customer,
        Invoice $invoice,
        array $qrisData,
        ?PaymentReceiptOption $receiptOption = null
    ): bool {
        $phone = trim((string) ($customer->phone ?? ''));
        if ($phone === '') {
            return false;
        }

        $baseFormatted = 'Rp ' . number_format((float) ($qrisData['base_amount'] ?? $invoice->amount), 0, ',', '.');
        $codeFormatted = 'Rp ' . number_format((int) ($qrisData['unique_code'] ?? 0), 0, ',', '.');
        $expectedFormatted = 'Rp ' . number_format((float) ($qrisData['expected_amount'] ?? $invoice->amount), 0, ',', '.');
        $paymentUrl = url('/invoice/' . $invoice->invoice_link);
        $channelLabel = $receiptOption?->name ?: 'Transfer / QRIS Rumah Kita Net';

        $message = "Halo Bapak/Ibu *{$customer->name}*,\n\n"
            . "Terima kasih telah melakukan pemasangan layanan internet *Rumah Kita Net*.\n\n"
            . "Berikut rincian pembayaran *Biaya Pemasangan* via Transfer / QRIS:\n"
            . "• Biaya Pemasangan: {$baseFormatted}\n"
            . "• Kode Unik Otomatis: {$codeFormatted}\n"
            . "• *Nominal Pas Transfer: {$expectedFormatted}*\n"
            . "• Tujuan: {$channelLabel}\n\n"
            . "⚠️ Mohon transfer sesuai *nominal pas hingga 3 digit terakhir* ({$expectedFormatted}) agar pembayaran Anda terverifikasi otomatis oleh sistem.\n\n"
            . "Silakan scan QRIS atau lihat detail rekening pada tautan berikut:\n"
            . "{$paymentUrl}\n\n"
            . "Terima kasih telah bergabung bersama *Rumah Kita Net*.";

        try {
            $response = app(WhatsAppGatewayService::class)->sendBulk([[
                'phone' => $phone,
                'name' => (string) ($customer->name ?? 'Pelanggan'),
            ]], $message, 0, 25);

            $json = $response->json();
            $success = (bool) ($json['success'] ?? false);

            NotificationLog::create([
                'customer_id' => $customer->id,
                'phone' => $phone,
                'message' => $message,
                'notice_id' => null,
                'status' => $success ? 'sent' : 'failed',
            ]);

            return $success;
        } catch (\Throwable $e) {
            Log::warning('Failed to send installation transfer WhatsApp message', [
                'customer_id' => $customer->id,
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Get all verified customers (for checking duplicates)
     * 
     * @return \Illuminate\Http\JsonResponse
     */
    public function getVerifiedTimestamps()
    {
        $timestamps = Customer::whereNotNull('google_sheets_timestamp')
            ->pluck('google_sheets_timestamp')
            ->toArray();

        return response()->json([
            'success' => true,
            'timestamps' => $timestamps,
            'count' => count($timestamps)
        ]);
    }

    public function odpOptions(Request $request)
    {
        $validated = $request->validate([
            'desa_id' => 'required|integer|exists:master_wilayah_desas,id',
            'dusun_id' => 'required|integer|exists:master_wilayah_dusuns,id',
            'scope' => 'nullable|in:dusun,desa',
        ]);

        $scope = (string) ($validated['scope'] ?? 'dusun');
        $desaId = (int) $validated['desa_id'];
        $dusunId = (int) $validated['dusun_id'];

        $query = Odp::query()
            ->whereNotNull('desa_id')
            ->whereNotNull('dusun_id')
            ->where('desa_id', $desaId);

        if ($scope === 'dusun') {
            $query->where('dusun_id', $dusunId);
        }

        $items = $query
            ->with(['desa:id,name,code', 'dusun:id,name,code'])
            ->orderBy('nama')
            ->get([
                'id',
                'nama',
                'rasio_distribusi',
                'alamat_detail',
                'desa_id',
                'dusun_id',
            ]);

        return response()->json([
            'data' => $items,
            'meta' => [
                'scope' => $scope,
                'count' => $items->count(),
            ],
        ]);
    }

    private function verificationValidationRules(): array
    {
        return [
            'google_sheets_timestamp' => 'required|string',
            'name' => 'required|string|max:255',
            'area_code' => 'nullable|string|max:10',
            'phone' => 'required|string|max:20',
            'email' => 'nullable|email',
            'address' => 'nullable|string',
            'gender' => 'nullable|in:male,female',
            'package_type' => 'required|string',
            'custom_package' => 'nullable|string',
            'activation_date' => 'required|date',
            'due_date' => 'nullable|date',
            'pppoe_username' => 'nullable|string|max:64',
            'pppoe_password' => 'nullable|string|max:64',
            'odp' => 'nullable|string|max:64',
            'installation_fee' => 'nullable|numeric',
            'installation_qris_unique_code' => 'nullable|integer|min:1|max:999',
            'payment_method_type' => 'nullable|string|in:tunai,transfer',
            'payment_receipt_option_id' => 'nullable|integer',
            'payment_receiver_user_id' => 'nullable|integer|exists:users,id',
            'other_receiver_confirmed' => 'nullable|boolean',
            'receiver_conflict_resolution' => 'nullable|in:debt,approval',
            'latitude' => 'nullable|numeric',
            'longitude' => 'nullable|numeric',
            'is_active' => 'nullable|boolean',
            'kecamatan_id' => 'required|integer|exists:master_wilayah_kecamatans,id',
            'desa_id' => 'required|integer|exists:master_wilayah_desas,id',
            'dusun_id' => 'required|integer|exists:master_wilayah_dusuns,id',
            'enable_home_router' => 'nullable|boolean',
            'enable_installation_team' => 'nullable|boolean',
            'home_router_type' => 'nullable|in:mikrotik,vsol_v2801rgw,global_gl01,cdata',
            'home_router_host' => 'nullable|string|max:255',
            'home_router_port' => 'nullable|integer|min:1|max:65535',
            'home_router_username' => 'nullable|string|max:255',
            'home_router_password' => 'nullable|string|max:255',
            'home_router_wan_interface' => 'nullable|string|max:64',
            'home_router_monitoring_enabled' => 'nullable|boolean',
            'installer_member_ids' => 'nullable|array',
            'installer_member_ids.*' => 'integer|exists:payroll_members,id',
            'installation_router_item_id' => 'nullable|integer|exists:inventory_items,id',
            'installation_cable_item_id' => 'nullable|integer|exists:inventory_items,id',
            'installation_cable_used' => 'nullable|numeric|min:0',
            'installation_labor_fee' => 'nullable|numeric|min:0',
            'installation_cable_rate' => 'nullable|numeric|min:0',
            'installation_notes' => 'nullable|string|max:500',
            'contract_ktp_number' => 'nullable|string|max:32',
            'contract_router_mac' => 'required|string|max:64',
            'contract_device_serial' => 'nullable|string|max:128',
            'contract_device_notes' => 'nullable|string|max:1000',
            'contract_photo_front_url' => 'nullable|string|max:1000',
            'contract_photo_modem_url' => 'nullable|string|max:1000',
            'contract_photo_ktp_url' => 'nullable|string|max:1000',
            'contract_installation_photos' => 'nullable|array|max:8',
            'contract_installation_photos.*' => 'file|image|max:4096',
        ];
    }

    private function validateInstallationCableUsage(array $validated): void
    {
        $cableUsed = $validated['installation_cable_used'] ?? null;

        if ($cableUsed === null || $cableUsed === '' || (float) $cableUsed <= 0) {
            throw ValidationException::withMessages([
                'installation_cable_used' => 'Panjang Kabel yang digunakan wajib diisi.',
            ]);
        }
    }

    private function createInstallationPayrollProject(Customer $customer, array $validated): ?PayrollProject
    {
        $memberIds = collect($validated['installer_member_ids'] ?? [])
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($memberIds->isEmpty()) {
            return null;
        }

        $projectDate = !empty($validated['activation_date'])
            ? \Carbon\Carbon::parse($validated['activation_date'])->toDateString()
            : now()->toDateString();

        $project = PayrollProject::create([
            'tanggal' => $projectDate,
            'catatan' => $this->buildInstallationProjectNotes($customer, $validated['installation_notes'] ?? null),
            'total' => 0,
            'status' => 'unpaid',
        ]);

        foreach ($memberIds as $memberId) {
            $project->members()->attach($memberId, ['bagian' => 0]);
        }

        $laborFee = $this->resolveInstallationLaborFee($validated);

        PayrollProjectDetail::create([
            'payroll_project_id' => $project->id,
            'tipe' => 'pemasangan',
            'deskripsi' => 'Pemasangan pelanggan ' . $customer->name,
            'inventory_item_id' => null,
            'jumlah' => 1,
            'harga_satuan' => $laborFee,
            'subtotal' => $laborFee,
        ]);

        $cableUsed = (float) ($validated['installation_cable_used'] ?? 0);
        if ($cableUsed > 0) {
            $cableRate = $this->resolveInstallationCableRate($validated);
            $cableItemId = !empty($validated['installation_cable_item_id'])
                ? (int) $validated['installation_cable_item_id']
                : null;

            $cableItemName = null;
            if ($cableItemId) {
                $cableItemName = InventoryItem::query()->where('id', $cableItemId)->value('name');
            }

            $cableDescription = 'Pemakaian kabel pelanggan ' . $customer->name;
            if ($cableItemName) {
                $cableDescription = $cableItemName . ' - ' . $cableDescription;
            }

            PayrollProjectDetail::create([
                'payroll_project_id' => $project->id,
                'tipe' => 'kabel',
                'deskripsi' => $cableDescription,
                'inventory_item_id' => null,
                'jumlah' => $cableUsed,
                'harga_satuan' => $cableRate,
                'subtotal' => $cableUsed * $cableRate,
            ]);
        }

        $project->recalculate();

        $project->load(['members', 'details.inventoryItem']);

        return $project;
    }

    private function resolveInstallationLaborFee(array $validated): float
    {
        if (array_key_exists('installation_labor_fee', $validated)
            && $validated['installation_labor_fee'] !== null
            && $validated['installation_labor_fee'] !== '') {
            return (float) $validated['installation_labor_fee'];
        }

        return (float) SiteSetting::get(self::SETTING_DEFAULT_INSTALLATION_LABOR_FEE, 0);
    }

    private function resolveInstallationCableRate(array $validated): float
    {
        if (array_key_exists('installation_cable_rate', $validated)
            && $validated['installation_cable_rate'] !== null
            && $validated['installation_cable_rate'] !== '') {
            return (float) $validated['installation_cable_rate'];
        }

        return (float) SiteSetting::get(self::SETTING_DEFAULT_INSTALLATION_CABLE_RATE, 0);
    }

    private function hasInstallationPayrollInput(array $validated): bool
    {
        return (float) ($validated['installation_labor_fee'] ?? 0) > 0
            || (float) ($validated['installation_cable_used'] ?? 0) > 0
            || !empty($validated['installation_notes']);
    }

    private function shouldRecordInstallationOutflow(array $validated): bool
    {
        $hasRouter = !empty($validated['installation_router_item_id']);
        $hasCable = !empty($validated['installation_cable_item_id'])
            && (float) ($validated['installation_cable_used'] ?? 0) > 0;

        return $hasRouter || $hasCable;
    }

    private function buildInstallationProjectNotes(Customer $customer, ?string $installationNotes): string
    {
        $base = 'Proyek pemasangan pelanggan ' . $customer->name;

        if (!$installationNotes) {
            return $base;
        }

        return $base . ' | Catatan: ' . $installationNotes;
    }

    private function normalizeHomeRouterInput(array $validated): array
    {
        $nullableFields = [
            'home_router_type',
            'home_router_host',
            'home_router_port',
            'home_router_username',
            'home_router_wan_interface',
            'installation_router_item_id',
            'installation_cable_item_id',
            'installation_cable_used',
            'installation_labor_fee',
            'installation_cable_rate',
            'installation_notes',
        ];

        foreach ($nullableFields as $field) {
            if (array_key_exists($field, $validated) && $validated[$field] === '') {
                $validated[$field] = null;
            }
        }

        if (isset($validated['home_router_type'])) {
            $validated['home_router_type'] = strtolower((string) $validated['home_router_type']);
        }

        if (($validated['home_router_monitoring_enabled'] ?? false) && empty($validated['home_router_type'])) {
            $validated['home_router_type'] = 'mikrotik';
        }

        if (($validated['home_router_monitoring_enabled'] ?? false) && empty($validated['home_router_port'])) {
            $validated['home_router_port'] = 8728;
        }

        if (array_key_exists('home_router_password', $validated) && ($validated['home_router_password'] === '' || $validated['home_router_password'] === null)) {
            unset($validated['home_router_password']);
        }

        return $validated;
    }

    private function normalizeVerificationToggleInput(array $validated): array
    {
        $validated['enable_home_router'] = (bool) ($validated['enable_home_router'] ?? false);
        $validated['enable_installation_team'] = (bool) ($validated['enable_installation_team'] ?? false);

        if (!$validated['enable_home_router']) {
            $validated['home_router_monitoring_enabled'] = false;
            $validated['home_router_type'] = null;
            $validated['home_router_host'] = null;
            $validated['home_router_port'] = null;
            $validated['home_router_username'] = null;
            unset($validated['home_router_password']);
            $validated['home_router_wan_interface'] = null;
        }

        if (!$validated['enable_installation_team']) {
            $validated['installer_member_ids'] = [];
            $validated['installation_router_item_id'] = null;
            $validated['installation_cable_item_id'] = null;
            $validated['installation_labor_fee'] = null;
            $validated['installation_cable_rate'] = null;
        }

        return $validated;
    }

    private function resolveMasterWilayah(array $validated): array
    {
        $kecamatan = MasterWilayahKecamatan::query()->findOrFail((int) $validated['kecamatan_id']);
        $desa = MasterWilayahDesa::query()->findOrFail((int) $validated['desa_id']);
        $dusun = MasterWilayahDusun::query()->findOrFail((int) $validated['dusun_id']);

        if ((int) $desa->kecamatan_id !== (int) $kecamatan->id) {
            throw ValidationException::withMessages([
                'desa_id' => 'Desa tidak sesuai dengan kecamatan yang dipilih.',
            ]);
        }

        if ((int) $dusun->desa_id !== (int) $desa->id) {
            throw ValidationException::withMessages([
                'dusun_id' => 'Dusun tidak sesuai dengan desa yang dipilih.',
            ]);
        }

        $prefix = strtoupper($kecamatan->code . $desa->code . $dusun->code);

        return [$kecamatan, $desa, $dusun, $prefix];
    }

    private function resolveServiceLabelForSecret(array $validated): string
    {
        $packageType = trim((string) ($validated['package_type'] ?? ''));
        $customPackage = trim((string) ($validated['custom_package'] ?? ''));

        if (in_array(strtolower($packageType), ['custom', 'paket custom'], true)) {
            if ($customPackage === '') {
                throw ValidationException::withMessages([
                    'custom_package' => 'Nama paket custom wajib diisi agar profile MikroTik bisa dipetakan.',
                ]);
            }

            return $customPackage;
        }

        if ($packageType === '') {
            throw ValidationException::withMessages([
                'package_type' => 'Paket pelanggan wajib dipilih.',
            ]);
        }

        return $packageType;
    }

    private function resolveStrictProfileName(MikroTikService $mikrotik, string $serviceLabel): string
    {
        $dbPackage = Package::where('name', $serviceLabel)->first();
        if ($dbPackage && !empty($dbPackage->mikrotik_profile)) {
            return (string) $dbPackage->mikrotik_profile;
        }

        $profiles = $mikrotik->command('/ppp/profile/print');
        $availableProfiles = array_values(array_filter(array_map(
            fn ($profile) => (string) ($profile['name'] ?? ''),
            $profiles
        )));

        if (empty($availableProfiles)) {
            throw new Exception('Tidak ada profile MikroTik yang tersedia.');
        }

        foreach ($availableProfiles as $profileName) {
            if ($profileName === $serviceLabel) {
                return $profileName;
            }
        }

        foreach ($availableProfiles as $profileName) {
            if (strtolower($profileName) === strtolower($serviceLabel)) {
                return $profileName;
            }
        }

        $speedHint = preg_replace('/[^0-9]/', '', $serviceLabel);
        if ($speedHint !== '') {
            foreach ($availableProfiles as $profileName) {
                if (strpos(strtolower($profileName), strtolower($speedHint)) !== false
                    && strtolower($profileName) !== 'isolir') {
                    return $profileName;
                }
            }
        }

        throw ValidationException::withMessages([
            'package_type' => 'Profile MikroTik untuk paket "' . $serviceLabel . '" tidak ditemukan.',
        ]);
    }

    private function createSecretWithUsernameRetry(MikroTikService $mikrotik, array $validated, string $areaPrefix, string $profileName): array
    {
        $baseName = explode(' ', trim((string) ($validated['name'] ?? '')))[0] ?? 'user';
        $sanitizedName = strtolower((string) Str::of($baseName)->replaceMatches('/[^a-zA-Z0-9]/', '')->value());
        $sanitizedName = $sanitizedName !== '' ? $sanitizedName : 'user';

        $password = (string) ($validated['pppoe_password'] ?? 'admin');
        $maxAttempts = 12;
        $lastError = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $suffix = str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);
            $username = $areaPrefix . '-' . $sanitizedName . $suffix;

            try {
                $remoteAddress = $mikrotik->getNextIpAddress();
                $secret = $mikrotik->createPPPoESecret(
                    $username,
                    $password,
                    'pppoe',
                    $profileName,
                    $remoteAddress
                );

                return $secret;
            } catch (Exception $e) {
                $lastError = $e;
                $message = strtolower($e->getMessage());
                $isRetryable = str_contains($message, 'sudah digunakan')
                    || str_contains($message, 'already in use')
                    || str_contains($message, 'ip address');

                if (!$isRetryable || $attempt === $maxAttempts) {
                    break;
                }
            }
        }

        throw new Exception('Gagal membuat secret PPPoE: ' . ($lastError?->getMessage() ?? 'unknown error'));
    }

    private function resolveInstallationPaymentFlow(array $validated, ?User $currentUser, int $installationFee): array
    {
        $isTeknisi = $currentUser?->isTeknisi() ?? false;
        $paymentMethodType = strtolower((string) ($validated['payment_method_type'] ?? ''));
        $paymentReceiptOptionId = $validated['payment_receipt_option_id'] ?? null;

        $receiptOption = null;
        if ($paymentReceiptOptionId) {
            $receiptOption = PaymentReceiptOption::query()
                ->where('id', $paymentReceiptOptionId)
                ->where('is_active', true)
                ->first();
        }

        // Special streamlined flow for role 'teknisi':
        // Both Tunai and Transfer are recorded as PENDING financial transactions awaiting office/finance confirmation.
        if ($isTeknisi && (empty($validated['payment_receiver_user_id']) || !empty($validated['payment_method_type']))) {
            $methodLabel = $paymentMethodType === 'transfer' ? 'Transfer Bank' : 'Tunai';
            $receiptName = $receiptOption?->name ?? $methodLabel;
            $message = "Biaya pemasangan ({$receiptName}) dicatat sebagai pending keuangan dan menunggu konfirmasi penerimaan oleh kantor/finance.";

            return [
                'response' => null,
                'enabled' => true,
                'selected_receiver' => $currentUser,
                'selected_receiver_is_company_finance' => false,
                'receipt_option' => $receiptOption,
                'mutation_status' => FinancialTransaction::STATUS_PENDING,
                'borrower' => null,
                'should_create_pending_approval' => false,
                'should_create_direct_debt' => false,
                'non_company_self_confirm_debt' => false,
                'message' => $message,
                'installation_fee' => $installationFee,
            ];
        }

        $paymentReceiverUserId = $currentUser?->canChoosePaymentReceiver()
            ? (int) ($validated['payment_receiver_user_id'] ?? $currentUser?->id)
            : $currentUser?->id;
        $selectedReceiver = $paymentReceiverUserId ? User::query()->find($paymentReceiverUserId) : null;
        $actorIsCompanyFinance = $this->paymentReceiverService->isCompanyFinanceReceiver($currentUser?->id);
        $selectedReceiverIsCompanyFinance = $selectedReceiver
            ? $this->paymentReceiverService->isCompanyFinanceReceiver($selectedReceiver->id)
            : false;
        $selfReceiver = $selectedReceiver && $currentUser && $selectedReceiver->id === $currentUser->id;
        $nonCompanySelfConfirmDebt = $selfReceiver && !$actorIsCompanyFinance;
        $selectingAnotherReceiver = $selectedReceiver && $currentUser && $selectedReceiver->id !== $currentUser->id;
        $otherReceiverConfirmed = (bool) ($validated['other_receiver_confirmed'] ?? false);
        $receiverConflictResolution = $validated['receiver_conflict_resolution'] ?? null;

        if ($selectingAnotherReceiver && !$otherReceiverConfirmed) {
            return [
                'response' => response()->json([
                    'message' => 'Anda memilih akun penerima selain akun sendiri. Konfirmasi ulang untuk melanjutkan.',
                    'action_required' => 'confirm_other_receiver',
                ], 422),
            ];
        }

        $isAllowedReceiver = $this->paymentReceiverService->isAllowedReceiver($currentUser, $paymentReceiverUserId);
        $shouldCreatePendingApproval = $selectingAnotherReceiver && $isAllowedReceiver;
        $borrower = null;

        if ($nonCompanySelfConfirmDebt && $currentUser) {
            $borrower = $this->borrowerLoanService->getOrCreateBorrowerForUser($currentUser);
        } elseif (($shouldCreatePendingApproval || !$isAllowedReceiver) && $currentUser) {
            $borrower = $this->borrowerLoanService->getOrCreateBorrowerForUser($currentUser);
        }

        if (!$isAllowedReceiver && !$receiverConflictResolution) {
            return [
                'response' => response()->json([
                    'message' => 'Akun penerima yang dipilih tidak termasuk mapping yang diizinkan. Pilih masukkan ke hutang atau kirim approval ke akun penerima.',
                    'action_required' => 'resolve_invalid_receiver',
                ], 422),
            ];
        }

        $mutationStatus = FinancialTransaction::STATUS_CONFIRMED;
        $shouldCreateDirectDebt = false;

        if ($nonCompanySelfConfirmDebt) {
            $shouldCreateDirectDebt = true;
        } elseif ($shouldCreatePendingApproval && $receiverConflictResolution !== 'debt') {
            $mutationStatus = FinancialTransaction::STATUS_PENDING;
        } elseif (!$isAllowedReceiver && $receiverConflictResolution === 'approval') {
            $mutationStatus = FinancialTransaction::STATUS_PENDING;
        } elseif (($shouldCreatePendingApproval && $receiverConflictResolution === 'debt') || (!$isAllowedReceiver && $receiverConflictResolution === 'debt')) {
            $mutationStatus = FinancialTransaction::STATUS_REJECTED;
            $shouldCreateDirectDebt = true;
        }

        $message = null;
        if ($nonCompanySelfConfirmDebt) {
            $message = 'Biaya pemasangan tercatat, mutasi tetap masuk, dan otomatis dimasukkan ke hutang akun pengkonfirmasi.';
        } elseif ($shouldCreatePendingApproval && $receiverConflictResolution !== 'debt') {
            $message = $selectedReceiverIsCompanyFinance
                ? 'Biaya pemasangan tercatat dan mutasi menunggu persetujuan akun keuangan perusahaan.'
                : 'Biaya pemasangan tercatat dan mutasi menunggu persetujuan akun penerima.';
        } elseif (($shouldCreatePendingApproval || !$isAllowedReceiver) && $receiverConflictResolution === 'debt') {
            $message = 'Biaya pemasangan tercatat dan langsung dimasukkan ke hutang akun pengkonfirmasi.';
        }

        return [
            'response' => null,
            'enabled' => true,
            'selected_receiver' => $selectedReceiver,
            'selected_receiver_is_company_finance' => $selectedReceiverIsCompanyFinance,
            'receipt_option' => $receiptOption,
            'mutation_status' => $mutationStatus,
            'borrower' => $borrower,
            'should_create_pending_approval' => $mutationStatus === FinancialTransaction::STATUS_PENDING,
            'should_create_direct_debt' => $shouldCreateDirectDebt,
            'non_company_self_confirm_debt' => $nonCompanySelfConfirmDebt,
            'message' => $message,
            'installation_fee' => $installationFee,
        ];
    }

    private function cleanupCreatedSecret(?string $username): void
    {
        if (!$username) {
            return;
        }

        try {
            $mikrotik = app(MikroTikService::class);
            $mikrotik->removePPPoESecret($username);
        } catch (Exception $exception) {
            Log::warning('Failed to cleanup MikroTik secret after verification failure', [
                'username' => $username,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function sendVerificationWelcomeMessage(Customer $customer, $agreement = null): void
    {
        $phone = (string) ($customer->phone ?? '');
        if (!$this->isValidPhone($phone)) {
            $this->logVerificationNotification(
                $customer,
                $phone,
                '',
                'skipped',
                'no_valid_whatsapp',
                ['type' => 'customer_verification_welcome', 'is_auto' => true]
            );
            return;
        }

        $portalToken = app(\App\Services\GenieAcsService::class)->generateCustomerPortalToken($customer);
        $portalUrl = rtrim((string) config('app.url'), '/') . '/portal-pelanggan/' . $portalToken;
        $message = app(BillingMessageTemplateService::class)->buildVerificationWelcomeMessage(
            $customer,
            $portalUrl,
            self::DEFAULT_MOBILE_PASSWORD,
            false
        );

        if ($agreement) {
            $contractUrl = route('contracts.public.download', ['token' => $agreement->public_token], true);
            $verifyUrl = route('contracts.public.verify', ['token' => $agreement->public_token], true);
            $message .= "\n\nKontrak perjanjian pelanggan:\n"
                . "Nomor kontrak: {$agreement->agreement_number}\n"
                . "Download PDF: {$contractUrl}\n"
                . "Verifikasi QR: {$verifyUrl}";

            $message = app(BillingMessageTemplateService::class)->appendAutoLabel($message);
            app(CustomerAgreementWhatsAppService::class)->send($agreement, $message);
            return;
        }

        $message = app(BillingMessageTemplateService::class)->appendAutoLabel($message);
        [$success, $error] = $this->sendWhatsAppMessage($phone, $message, (string) ($customer->name ?? 'Pelanggan'));

        $this->logVerificationNotification(
            $customer,
            $phone,
            $message,
            $success ? 'sent' : 'failed',
            $error,
            ['type' => 'customer_verification_welcome', 'is_auto' => true]
        );
    }

    private function isValidPhone(?string $phone): bool
    {
        if (!$phone || $phone === '0') {
            return false;
        }

        $cleaned = preg_replace('/\D/', '', $phone);
        return strlen((string) $cleaned) >= 10 && strlen((string) $cleaned) <= 15;
    }

    /**
     * @return array{0: bool, 1: ?string}
     */
    private function sendWhatsAppMessage(string $phone, string $message, string $name): array
    {
        try {
            $response = app(\App\Services\WhatsAppGatewayService::class)->send($phone, $message, $name, 30);

            if ($response->successful()) {
                $payload = $response->json();
                if (is_array($payload) && array_key_exists('success', $payload) && !$payload['success']) {
                    return [false, (string) ($payload['message'] ?? 'gateway_rejected')];
                }

                return [true, null];
            }

            return [false, 'gateway_http_' . $response->status()];
        } catch (\Throwable $exception) {
            return [false, 'Gateway error: ' . $exception->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function logVerificationNotification(
        Customer $customer,
        ?string $phone,
        string $message,
        string $status,
        ?string $error = null,
        array $meta = []
    ): void {
        try {
            NotificationLog::create([
                'customer_id' => $customer->id,
                'phone' => $phone,
                'message' => mb_substr($message, 0, 2000),
                'notice_id' => null,
                'status' => in_array($status, ['sent', 'failed', 'skipped'], true) ? $status : 'failed',
                'error' => $error,
                'meta' => array_merge(['channel' => 'whatsapp'], $meta),
                'sent_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Failed to log verification welcome notification', [
                'customer_id' => $customer->id,
                'status' => $status,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
