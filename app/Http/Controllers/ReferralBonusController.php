<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\ReferralBonus;
use App\Services\AuditLogService;
use App\Services\FinancialLedgerService;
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
            ->with(['paidByUser:id,name', 'financialTransaction:id,transaction_date,amount,status'])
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

        $summary = [
            'pending_count' => ReferralBonus::where('status', ReferralBonus::STATUS_PENDING)->count(),
            'pending_amount' => (float) ReferralBonus::where('status', ReferralBonus::STATUS_PENDING)->sum('total_bonus'),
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
        $confirmNow = (bool) ($validated['confirm_now'] ?? false);

        $bonus = DB::transaction(function () use (
            $validated,
            $referrerCustomer,
            $referredCustomer,
            $bonusPerReferral,
            $referralCount,
            $totalBonus,
            $confirmNow
        ) {
            $bonus = ReferralBonus::create([
                'referrer_customer_id' => $referrerCustomer?->id,
                'referrer_name' => trim((string) ($referrerCustomer?->name ?: $validated['referrer_name'])),
                'referrer_phone' => trim((string) ($referrerCustomer?->phone ?: ($validated['referrer_phone'] ?? ''))) ?: null,
                'referred_customer_id' => $referredCustomer?->id,
                'referred_name' => trim((string) ($referredCustomer?->name ?: $validated['referred_name'])),
                'referred_phone' => trim((string) ($referredCustomer?->phone ?: ($validated['referred_phone'] ?? ''))) ?: null,
                'bonus_per_referral' => $bonusPerReferral,
                'referral_count' => $referralCount,
                'total_bonus' => $totalBonus,
                'status' => $confirmNow ? ReferralBonus::STATUS_PAID : ReferralBonus::STATUS_PENDING,
                'paid_at' => $confirmNow ? now() : null,
                'paid_by' => $confirmNow ? auth()->id() : null,
                'payment_method' => $confirmNow ? ($validated['payment_method'] ?? 'tunai') : null,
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
                : 'Catatan Bonus Ajak Teman berhasil disimpan (menunggu konfirmasi pemberian).',
            'data' => $bonus->fresh(['paidByUser:id,name', 'financialTransaction:id,transaction_date,amount,status']),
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
            'data' => $referralBonus->fresh(['paidByUser:id,name', 'financialTransaction:id,transaction_date,amount,status']),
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
}
