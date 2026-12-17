<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\ReferralBonus;
use App\Services\AuditLogService;
use App\Services\FinancialLedgerService;
use App\Services\WhatsAppGatewayService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReferralBonusController extends Controller
{
    public function __construct(
        private FinancialLedgerService $ledgerService,
        private AuditLogService $auditLogService
    ) {}

    public function index(Request $request)
    {
        $status = trim((string) $request->query('status', ''));
        $search = trim((string) $request->query('search', ''));

        $query = ReferralBonus::query()
            ->with(['paidByUser:id,name', 'financialTransaction:id,transaction_date,amount,status', 'appliedInvoice:id,invoice_link,amount,invoice_date'])
            ->latest('id');

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('referrer_name', 'like', "%{$search}%")
                    ->orWhere('referrer_phone', 'like', "%{$search}%")
                    ->orWhere('referred_name', 'like', "%{$search}%")
                    ->orWhere('referred_phone', 'like', "%{$search}%");
            });
        }

        $items = $query->paginate(20);
        $items->getCollection()->transform(function (ReferralBonus $item) {
            if (empty($item->referrer_token)) {
                $item->referrer_token = ReferralBonus::generateReferrerToken(
                    $item->referrer_customer_id,
                    $item->referrer_phone,
                    $item->referrer_name
                );
                $item->saveQuietly();
            }
            $item->setAttribute('portal_url', url('/referral-klaim/' . $item->referrer_token));
            return $item;
        });

        $summary = [
            'pending_count' => ReferralBonus::where('status', ReferralBonus::STATUS_PENDING)->count(),
            'pending_amount' => (float) ReferralBonus::where('status', ReferralBonus::STATUS_PENDING)->sum('total_bonus'),
            'bill_discount_pending_amount' => (float) ReferralBonus::where('status', ReferralBonus::STATUS_PENDING)
                ->where('reward_type', ReferralBonus::REWARD_BILL_DISCOUNT)
                ->sum('total_bonus'),
            'paid_count' => ReferralBonus::where('status', ReferralBonus::STATUS_PAID)->count(),
            'paid_amount' => (float) ReferralBonus::where('status', ReferralBonus::STATUS_PAID)->sum('total_bonus'),
            'total_referrals' => (int) ReferralBonus::where('status', '!=', ReferralBonus::STATUS_CANCELLED)->sum('referral_count'),
        ];

        $customers = Customer::query()
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'area_code'])
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'area_code' => $c->area_code,
            ]);

        $claimedReferredIds = ReferralBonus::query()
            ->where('status', '!=', ReferralBonus::STATUS_CANCELLED)
            ->whereNotNull('referred_customer_id')
            ->pluck('referred_customer_id')
            ->all();

        $cutoffDate = now('Asia/Jakarta')->subDays(60)->startOfDay();

        $eligibleReferredCustomers = Customer::query()
            ->when(!empty($claimedReferredIds), fn ($q) => $q->whereNotIn('id', $claimedReferredIds))
            ->where(function ($q) use ($cutoffDate) {
                $q->where(function ($sub) use ($cutoffDate) {
                    $sub->whereNotNull('activation_date')
                        ->whereDate('activation_date', '>=', $cutoffDate->toDateString());
                })->orWhere(function ($sub) use ($cutoffDate) {
                    $sub->whereNull('activation_date')
                        ->where('created_at', '>=', $cutoffDate);
                });
            })
            ->orderByRaw('COALESCE(activation_date, created_at) DESC')
            ->orderByDesc('id')
            ->get(['id', 'name', 'phone', 'area_code', 'activation_date', 'created_at'])
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'area_code' => $c->area_code,
                'activation_date' => $c->activation_date?->format('Y-m-d') ?? $c->created_at?->timezone('Asia/Jakarta')->format('Y-m-d'),
            ]);

        return response()->json([
            'data' => $items,
            'summary' => $summary,
            'customers' => $customers,
            'eligible_referred_customers' => $eligibleReferredCustomers,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'referrer_customer_id' => 'nullable|integer|exists:customers,id',
            'referrer_name' => 'required_without:referrer_customer_id|nullable|string|max:150',
            'referrer_phone' => 'nullable|string|max:40',
            'referred_customer_id' => 'nullable|integer|exists:customers,id',
            'referred_name' => 'required_without:referred_customer_id|nullable|string|max:150',
            'referred_phone' => 'nullable|string|max:40',
            'bonus_per_referral' => 'nullable|numeric|min:1000',
            'referral_count' => 'nullable|integer|min:1|max:100',
            'reward_type' => 'nullable|string|in:cash,bill_discount',
            'confirm_now' => 'nullable|boolean',
            'payment_method' => 'nullable|string|in:tunai,transfer',
            'notes' => 'nullable|string|max:1000',
        ]);

        if (
            !empty($validated['referrer_customer_id'])
            && !empty($validated['referred_customer_id'])
            && (int) $validated['referrer_customer_id'] === (int) $validated['referred_customer_id']
        ) {
            return response()->json([
                'message' => 'Pelanggan pengajak dan pelanggan baru yang diajak tidak boleh sama.',
            ], 422);
        }

        if (!empty($validated['referred_customer_id'])) {
            $alreadyClaimed = ReferralBonus::query()
                ->where('referred_customer_id', (int) $validated['referred_customer_id'])
                ->where('status', '!=', ReferralBonus::STATUS_CANCELLED)
                ->exists();

            if ($alreadyClaimed) {
                return response()->json([
                    'message' => 'Pelanggan baru ini sudah pernah dicatat dalam program Ajak Teman.',
                ], 422);
            }
        }

        $referrerCustomer = !empty($validated['referrer_customer_id'])
            ? Customer::find($validated['referrer_customer_id'])
            : null;
        $referredCustomer = !empty($validated['referred_customer_id'])
            ? Customer::find($validated['referred_customer_id'])
            : null;

        if ($referredCustomer) {
            $cutoffDate = now('Asia/Jakarta')->subDays(60)->startOfDay();
            $effectiveActivation = $referredCustomer->activation_date
                ? \Carbon\Carbon::parse($referredCustomer->activation_date, 'Asia/Jakarta')->startOfDay()
                : $referredCustomer->created_at?->copy()->timezone('Asia/Jakarta')->startOfDay();

            if ($effectiveActivation && $effectiveActivation->lt($cutoffDate)) {
                return response()->json([
                    'message' => 'Pelanggan yang diajak melewati batas maksimal aktivasi 60 hari kebelakang.',
                ], 422);
            }
        }

        $bonusPerReferral = (float) ($validated['bonus_per_referral'] ?? 25000);
        $referralCount = (int) ($validated['referral_count'] ?? 1);
        $totalBonus = $bonusPerReferral * $referralCount;
        $rewardType = $validated['reward_type'] ?? ReferralBonus::REWARD_CASH;

        if ($rewardType === ReferralBonus::REWARD_BILL_DISCOUNT && !$referrerCustomer) {
            return response()->json([
                'message' => 'Untuk opsi Potongan Tagihan Bulan Depan, pengajak harus dipilih dari daftar pelanggan aktif.',
            ], 422);
        }

        $confirmNow = $rewardType === ReferralBonus::REWARD_BILL_DISCOUNT
            ? false
            : (bool) ($validated['confirm_now'] ?? false);

        $bonus = DB::transaction(function () use (
            $validated,
            $referrerCustomer,
            $referredCustomer,
            $bonusPerReferral,
            $referralCount,
            $totalBonus,
            $rewardType,
            $confirmNow
        ) {
            $referrerName = trim((string) ($referrerCustomer?->name ?: $validated['referrer_name']));
            $referrerPhone = trim((string) ($referrerCustomer?->phone ?: ($validated['referrer_phone'] ?? ''))) ?: null;
            $referrerToken = ReferralBonus::generateReferrerToken(
                $referrerCustomer?->id,
                $referrerPhone,
                $referrerName
            );

            // Warisi info bank terakhir jika pengajak ini sudah pernah mengisi rekening sebelumnya
            $existingBank = ReferralBonus::query()
                ->where('referrer_token', $referrerToken)
                ->whereNotNull('account_number')
                ->latest('bank_submitted_at')
                ->first();

            $bonus = ReferralBonus::create([
                'referrer_customer_id' => $referrerCustomer?->id,
                'referrer_name' => $referrerName,
                'referrer_phone' => $referrerPhone,
                'referrer_token' => $referrerToken,
                'referred_customer_id' => $referredCustomer?->id,
                'referred_name' => trim((string) ($referredCustomer?->name ?: $validated['referred_name'])),
                'referred_phone' => trim((string) ($referredCustomer?->phone ?: ($validated['referred_phone'] ?? ''))) ?: null,
                'bonus_per_referral' => $bonusPerReferral,
                'referral_count' => $referralCount,
                'total_bonus' => $totalBonus,
                'reward_type' => $rewardType,
                'status' => $confirmNow ? ReferralBonus::STATUS_PAID : ReferralBonus::STATUS_PENDING,
                'paid_at' => $confirmNow ? now() : null,
                'paid_by' => $confirmNow ? auth()->id() : null,
                'payment_method' => $confirmNow ? ($validated['payment_method'] ?? 'tunai') : null,
                'bank_name' => $existingBank?->bank_name,
                'account_number' => $existingBank?->account_number,
                'account_holder' => $existingBank?->account_holder,
                'bank_submitted_at' => $existingBank?->bank_submitted_at,
                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            if ($confirmNow) {
                $this->ledgerService->syncReferralBonus($bonus, auth()->id());
            }

            return $bonus;
        });

        $this->auditLogService->log('referral_bonus.created', $bonus, [
            'status' => $bonus->status,
            'total_bonus' => $bonus->total_bonus,
        ], auth()->id());

        return response()->json([
            'message' => $confirmNow
                ? 'Bonus Ajak Teman berhasil dicatat, dikonfirmasi diberikan, dan dipotong dari mutasi.'
                : ($rewardType === ReferralBonus::REWARD_BILL_DISCOUNT
                    ? 'Bonus Ajak Teman berhasil disimpan sebagai Potongan Tagihan Bulan Depan (otomatis memotong invoice berikutnya).'
                    : 'Catatan Bonus Ajak Teman berhasil disimpan (menunggu konfirmasi pemberian).'),
            'data' => $bonus->fresh(['paidByUser:id,name', 'financialTransaction:id,transaction_date,amount,status', 'appliedInvoice:id,invoice_link,amount,invoice_date']),
        ], 201);
    }

    public function confirm(Request $request, ReferralBonus $referralBonus)
    {
        if ($referralBonus->status === ReferralBonus::STATUS_PAID) {
            return response()->json([
                'message' => 'Bonus ini sudah dikonfirmasi diberikan sebelumnya.',
            ], 422);
        }

        if ($referralBonus->status === ReferralBonus::STATUS_CANCELLED) {
            return response()->json([
                'message' => 'Bonus yang sudah dibatalkan tidak dapat dikonfirmasi.',
            ], 422);
        }

        if ($referralBonus->reward_type === ReferralBonus::REWARD_BILL_DISCOUNT) {
            return response()->json([
                'message' => 'Bonus ini diset sebagai Potongan Tagihan Bulan Depan dan akan otomatis memotong tagihan bulan berikutnya (tidak memotong mutasi). Ubah ke Tunai/Transfer terlebih dahulu jika ingin dicairkan manual.',
            ], 422);
        }

        $validated = $request->validate([
            'payment_method' => 'nullable|string|in:tunai,transfer',
            'paid_at' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        DB::transaction(function () use ($referralBonus, $validated) {
            $referralBonus->status = ReferralBonus::STATUS_PAID;
            $referralBonus->payment_method = $validated['payment_method'] ?? ($referralBonus->payment_method ?: 'tunai');
            $referralBonus->paid_at = !empty($validated['paid_at']) ? $validated['paid_at'] : now();
            $referralBonus->paid_by = auth()->id();
            if (array_key_exists('notes', $validated) && $validated['notes'] !== null) {
                $referralBonus->notes = $validated['notes'];
            }
            $referralBonus->save();

            $this->ledgerService->syncReferralBonus($referralBonus, auth()->id());
        });

        $this->auditLogService->log('referral_bonus.confirmed', $referralBonus, [
            'total_bonus' => $referralBonus->total_bonus,
            'payment_method' => $referralBonus->payment_method,
            'financial_transaction_id' => $referralBonus->financial_transaction_id,
        ], auth()->id());

        return response()->json([
            'message' => 'Bonus berhasil dikonfirmasi sudah diberikan dan saldo mutasi telah dipotong.',
            'data' => $referralBonus->fresh(['paidByUser:id,name', 'financialTransaction:id,transaction_date,amount,status', 'appliedInvoice:id,invoice_link,amount,invoice_date']),
        ]);
    }

    public function updateRewardType(Request $request, ReferralBonus $referralBonus)
    {
        if ($referralBonus->status !== ReferralBonus::STATUS_PENDING) {
            return response()->json([
                'message' => 'Hanya bonus yang masih menunggu pemberian yang bisa diubah jenis hadiahnya.',
            ], 422);
        }

        $validated = $request->validate([
            'reward_type' => 'required|string|in:cash,bill_discount',
        ]);

        if ($validated['reward_type'] === ReferralBonus::REWARD_BILL_DISCOUNT && !$referralBonus->referrer_customer_id) {
            return response()->json([
                'message' => 'Pengajak tidak terhubung ke data pelanggan sehingga tidak bisa dijadikan potongan tagihan.',
            ], 422);
        }

        $referralBonus->reward_type = $validated['reward_type'];
        $referralBonus->save();

        $this->auditLogService->log('referral_bonus.reward_type_updated', $referralBonus, [
            'reward_type' => $referralBonus->reward_type,
        ], auth()->id());

        return response()->json([
            'message' => $referralBonus->reward_type === ReferralBonus::REWARD_BILL_DISCOUNT
                ? 'Bonus berhasil diubah menjadi Potongan Tagihan Bulan Depan (1x pakai, tidak memotong mutasi).'
                : 'Bonus berhasil diubah menjadi Hadiah Tunai / Transfer.',
            'data' => $referralBonus->fresh(['paidByUser:id,name', 'financialTransaction:id,transaction_date,amount,status', 'appliedInvoice:id,invoice_link,amount,invoice_date']),
        ]);
    }

    public function cancel(ReferralBonus $referralBonus)
    {
        DB::transaction(function () use ($referralBonus) {
            $referralBonus->status = ReferralBonus::STATUS_CANCELLED;
            $referralBonus->save();
            $this->ledgerService->syncReferralBonus($referralBonus, auth()->id());
        });

        $this->auditLogService->log('referral_bonus.cancelled', $referralBonus, [], auth()->id());

        return response()->json([
            'message' => 'Catatan bonus dibatalkan' . ($referralBonus->wasChanged() ? ' dan potongan mutasi (jika ada) telah dikembalikan.' : '.'),
            'data' => $referralBonus->fresh(['paidByUser:id,name', 'financialTransaction:id,transaction_date,amount,status']),
        ]);
    }

    public function destroy(ReferralBonus $referralBonus)
    {
        DB::transaction(function () use ($referralBonus) {
            $referralBonus->status = ReferralBonus::STATUS_CANCELLED;
            $this->ledgerService->syncReferralBonus($referralBonus, auth()->id());
            $referralBonus->delete();
        });

        return response()->json([
            'message' => 'Data bonus ajak teman berhasil dihapus.',
        ]);
    }

    public function sendPaymentInfo(ReferralBonus $referralBonus)
    {
        $phone = trim((string) ($referralBonus->referrer_phone ?? ''));
        if ($phone === '' || $phone === '0') {
            return response()->json([
                'message' => 'Nomor WhatsApp pengajak belum tersedia.',
            ], 422);
        }

        if (empty($referralBonus->referrer_token)) {
            $referralBonus->referrer_token = ReferralBonus::generateReferrerToken(
                $referralBonus->referrer_customer_id,
                $referralBonus->referrer_phone,
                $referralBonus->referrer_name
            );
            $referralBonus->save();
        }

        $portalUrl = url('/referral-klaim/' . $referralBonus->referrer_token);
        $allReferrals = ReferralBonus::query()
            ->where('referrer_token', $referralBonus->referrer_token)
            ->where('status', '!=', ReferralBonus::STATUS_CANCELLED)
            ->orderByDesc('id')
            ->get();

        $pendingAmount = (float) $allReferrals->where('status', ReferralBonus::STATUS_PENDING)->sum('total_bonus');
        $totalReferralsCount = (int) $allReferrals->sum('referral_count');
        $referredNames = $allReferrals->pluck('referred_name')->filter()->unique()->take(5)->implode(', ');

        $bonusFormatted = 'Rp ' . number_format($pendingAmount > 0 ? $pendingAmount : (float) $referralBonus->total_bonus, 0, ',', '.');

        $message = "🎁 *PROGRAM AJAK TEMAN DAPAT BONUS - RUMAH KITA NETWORK*\n\n"
            . "Halo Kak *{$referralBonus->referrer_name}*,\n"
            . "Terima kasih telah mengajak teman bergabung bersama Rumah Kita Network! 🎉\n\n"
            . "👥 *Pelanggan yang berhasil Anda ajak ({$totalReferralsCount} orang):*\n"
            . "{$referredNames}\n"
            . "💰 *Total Bonus Menunggu Pencairan:* *{$bonusFormatted}*\n\n"
            . "Silakan buka link khusus Anda di bawah ini untuk memilih metode penerimaan bonus (*Transfer Bank / E-Wallet* atau *Potongan Tagihan Bulan Depan*), sekaligus memantau daftar pelanggan yang sudah Anda ajak:\n"
            . "🔗 {$portalUrl}\n\n"
            . "Terima kasih banyak! 🙏\n"
            . "[Pesan Ini Dikirim Automatis oleh sistem]";

        try {
            $response = app(WhatsAppGatewayService::class)->send($phone, $message, $referralBonus->referrer_name, 30);
            $json = $response->json();
            $success = (bool) ($json['success'] ?? false);

            NotificationLog::create([
                'customer_id' => $referralBonus->referrer_customer_id,
                'phone' => $phone,
                'message' => $message,
                'notice_id' => null,
                'status' => $success ? 'sent' : 'failed',
                'error' => $success ? null : ($json['error'] ?? 'Gagal mengirim WA via gateway'),
            ]);

            if (!$success) {
                return response()->json([
                    'message' => 'Gagal mengirim informasi pembayaran ke WhatsApp: ' . ($json['error'] ?? 'Gateway tidak merespons.'),
                ], 502);
            }
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Gagal terhubung ke WhatsApp Gateway: ' . $e->getMessage(),
            ], 502);
        }

        $referralBonus->wa_notified_at = now();
        $referralBonus->save();

        return response()->json([
            'message' => "Informasi pembayaran & link khusus berhasil dikirim ke WhatsApp {$referralBonus->referrer_name} ({$phone}).",
            'portal_url' => $portalUrl,
            'data' => $referralBonus->fresh(['paidByUser:id,name', 'financialTransaction:id,transaction_date,amount,status']),
        ]);
    }

    public function publicShow(string $token)
    {
        $records = ReferralBonus::query()
            ->with('appliedInvoice:id,invoice_link,amount,invoice_date')
            ->where('referrer_token', $token)
            ->where('status', '!=', ReferralBonus::STATUS_CANCELLED)
            ->orderByDesc('id')
            ->get();

        if ($records->isEmpty()) {
            return response()->json([
                'message' => 'Link klaim bonus Ajak Teman tidak ditemukan atau sudah tidak aktif.',
            ], 404);
        }

        $first = $records->first();
        $bankRecord = $records->first(fn ($r) => !empty($r->account_number));

        return response()->json([
            'referrer' => [
                'name' => $first->referrer_name,
                'phone' => $first->referrer_phone,
                'token' => $token,
                'has_customer_account' => !empty($first->referrer_customer_id),
            ],
            'bank_info' => [
                'bank_name' => $bankRecord?->bank_name ?? '',
                'account_number' => $bankRecord?->account_number ?? '',
                'account_holder' => $bankRecord?->account_holder ?? '',
                'submitted_at' => $bankRecord?->bank_submitted_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') . ($bankRecord?->bank_submitted_at ? ' WIB' : ''),
            ],
            'summary' => [
                'total_referrals' => (int) $records->sum('referral_count'),
                'pending_amount' => (float) $records->where('status', ReferralBonus::STATUS_PENDING)->sum('total_bonus'),
                'bill_discount_pending_amount' => (float) $records->where('status', ReferralBonus::STATUS_PENDING)
                    ->where('reward_type', ReferralBonus::REWARD_BILL_DISCOUNT)
                    ->sum('total_bonus'),
                'paid_amount' => (float) $records->where('status', ReferralBonus::STATUS_PAID)->sum('total_bonus'),
                'total_amount' => (float) $records->sum('total_bonus'),
            ],
            'referrals' => $records->map(fn (ReferralBonus $r) => [
                'id' => $r->id,
                'referred_name' => $r->referred_name,
                'referred_phone' => $r->referred_phone,
                'referral_count' => (int) $r->referral_count,
                'total_bonus' => (float) $r->total_bonus,
                'reward_type' => $r->reward_type ?: ReferralBonus::REWARD_CASH,
                'status' => $r->status,
                'payment_method' => $r->payment_method,
                'paid_at' => $r->paid_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
                'applied_invoice_id' => $r->applied_invoice_id,
                'applied_at' => $r->applied_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i'),
                'applied_invoice' => $r->appliedInvoice ? [
                    'id' => $r->appliedInvoice->id,
                    'invoice_link' => $r->appliedInvoice->invoice_link,
                    'amount' => (float) $r->appliedInvoice->amount,
                    'invoice_date' => $r->appliedInvoice->invoice_date?->format('d/m/Y'),
                ] : null,
                'created_at' => $r->created_at?->timezone('Asia/Jakarta')->format('d/m/Y'),
            ])->values()->all(),
        ]);
    }

    public function publicSubmitBank(Request $request, string $token)
    {
        $records = ReferralBonus::query()
            ->where('referrer_token', $token)
            ->where('status', '!=', ReferralBonus::STATUS_CANCELLED)
            ->get();

        if ($records->isEmpty()) {
            return response()->json([
                'message' => 'Link klaim bonus Ajak Teman tidak ditemukan.',
            ], 404);
        }

        $validated = $request->validate([
            'bank_name' => 'required|string|max:80',
            'account_number' => 'required|string|max:60',
            'account_holder' => 'required|string|max:150',
        ], [
            'bank_name.required' => 'Nama Bank atau E-Wallet wajib diisi.',
            'account_number.required' => 'Nomor Rekening / E-Wallet wajib diisi.',
            'account_holder.required' => 'Nama Pemilik Rekening wajib diisi.',
        ]);

        $now = now();
        ReferralBonus::query()
            ->where('referrer_token', $token)
            ->where('status', '!=', ReferralBonus::STATUS_CANCELLED)
            ->update([
                'bank_name' => trim($validated['bank_name']),
                'account_number' => trim($validated['account_number']),
                'account_holder' => trim($validated['account_holder']),
                'bank_submitted_at' => $now,
            ]);

        return response()->json([
            'message' => 'Informasi rekening bank/e-wallet berhasil disimpan! Tim kami akan segera memproses transfer bonus Anda.',
            'bank_info' => [
                'bank_name' => trim($validated['bank_name']),
                'account_number' => trim($validated['account_number']),
                'account_holder' => trim($validated['account_holder']),
                'submitted_at' => $now->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i') . ' WIB',
            ],
        ]);
    }

    public function publicUpdateRewardType(Request $request, string $token)
    {
        $validated = $request->validate([
            'reward_type' => 'required|string|in:cash,bill_discount',
            'referral_id' => 'nullable|integer',
        ]);

        $pendingQuery = ReferralBonus::query()
            ->where('referrer_token', $token)
            ->where('status', ReferralBonus::STATUS_PENDING);

        if (!empty($validated['referral_id'])) {
            $pendingQuery->where('id', (int) $validated['referral_id']);
        }

        $pendingRecords = $pendingQuery->get();

        if ($pendingRecords->isEmpty()) {
            return response()->json([
                'message' => 'Tidak ada bonus yang masih menunggu untuk diubah.',
            ], 422);
        }

        if (
            $validated['reward_type'] === ReferralBonus::REWARD_BILL_DISCOUNT
            && $pendingRecords->contains(fn ($r) => empty($r->referrer_customer_id))
        ) {
            return response()->json([
                'message' => 'Akun pelanggan Anda belum tertaut untuk potongan tagihan otomatis. Silakan pilih Transfer Bank / E-Wallet atau hubungi admin.',
            ], 422);
        }

        ReferralBonus::query()
            ->whereIn('id', $pendingRecords->pluck('id')->all())
            ->update([
                'reward_type' => $validated['reward_type'],
            ]);

        return response()->json([
            'message' => $validated['reward_type'] === ReferralBonus::REWARD_BILL_DISCOUNT
                ? 'Berhasil! Bonus Anda akan otomatis memotong tagihan bulan berikutnya (1x pakai).'
                : 'Berhasil! Bonus Anda diatur ke pencairan Transfer Bank / E-Wallet.',
        ]);
    }
}
