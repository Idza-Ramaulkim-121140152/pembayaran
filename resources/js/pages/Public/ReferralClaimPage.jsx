import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import axios from 'axios';
import {
    Gift, CheckCircle2, Clock, Landmark, UserCheck, Users, RefreshCw, AlertTriangle
} from 'lucide-react';

const formatRupiah = (amount) =>
    'Rp ' + Number(amount || 0).toLocaleString('id-ID');

export default function ReferralClaimPage() {
    const { token } = useParams();
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [data, setData] = useState(null);

    const [bankName, setBankName] = useState('');
    const [accountNumber, setAccountNumber] = useState('');
    const [accountHolder, setAccountHolder] = useState('');
    const [saving, setSaving] = useState(false);
    const [saveSuccess, setSaveSuccess] = useState('');
    const [saveError, setSaveError] = useState('');
    const [switchingType, setSwitchingType] = useState(false);

    const loadData = async () => {
        if (!token) return;
        try {
            setError('');
            const res = await axios.get(`/api/public/referral-claim/${token}`);
            setData(res.data);
            if (res.data?.bank_info) {
                setBankName(res.data.bank_info.bank_name || '');
                setAccountNumber(res.data.bank_info.account_number || '');
                setAccountHolder(res.data.bank_info.account_holder || '');
            }
        } catch (err) {
            setError(err.response?.data?.message || 'Link klaim bonus Ajak Teman tidak valid atau tidak ditemukan.');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        loadData();
    }, [token]);

    const handleSubmitBank = async (e) => {
        e.preventDefault();
        setSaveError('');
        setSaveSuccess('');

        try {
            setSaving(true);
            const res = await axios.post(`/api/public/referral-claim/${token}/bank`, {
                bank_name: bankName.trim(),
                account_number: accountNumber.trim(),
                account_holder: accountHolder.trim(),
            });
            setSaveSuccess(res.data?.message || 'Informasi rekening berhasil disimpan!');
            await loadData();
        } catch (err) {
            setSaveError(err.response?.data?.message || 'Gagal menyimpan informasi rekening.');
        } finally {
            setSaving(false);
        }
    };

    const handleSwitchRewardType = async (nextType) => {
        setSaveError('');
        setSaveSuccess('');
        try {
            setSwitchingType(true);
            const res = await axios.post(`/api/public/referral-claim/${token}/reward-type`, {
                reward_type: nextType,
            });
            setSaveSuccess(res.data?.message || 'Pilihan metode penerimaan bonus berhasil diperbarui!');
            await loadData();
        } catch (err) {
            setSaveError(err.response?.data?.message || 'Gagal mengubah metode penerimaan bonus.');
        } finally {
            setSwitchingType(false);
        }
    };

    if (loading) {
        return (
            <div className="min-h-screen bg-slate-950 flex items-center justify-center p-4 text-slate-300 text-sm">
                <div className="flex items-center gap-2">
                    <RefreshCw size={18} className="animate-spin text-amber-400" />
                    <span>Memuat halaman Bonus Ajak Teman...</span>
                </div>
            </div>
        );
    }

    if (error || !data) {
        return (
            <div className="min-h-screen bg-slate-950 flex items-center justify-center p-4">
                <div className="max-w-md w-full rounded-3xl bg-slate-900 border border-rose-500/30 p-6 text-center space-y-3">
                    <AlertTriangle size={32} className="mx-auto text-rose-400" />
                    <h1 className="text-lg font-bold text-white">Tautan Tidak Ditemukan</h1>
                    <p className="text-xs text-slate-400">{error}</p>
                </div>
            </div>
        );
    }

    const { referrer, bank_info, summary, referrals } = data;
    const pendingReferrals = (referrals || []).filter((r) => r.status === 'pending');
    const hasPending = pendingReferrals.length > 0;
    const currentPendingMode = pendingReferrals.some((r) => r.reward_type === 'bill_discount') ? 'bill_discount' : 'cash';

    return (
        <div className="min-h-screen bg-slate-950 text-slate-100 pb-14">
            <header className="bg-slate-900/90 border-b border-slate-800 px-4 py-4">
                <div className="max-w-2xl mx-auto flex items-center justify-between gap-3">
                    <div className="flex items-center gap-2.5">
                        <div className="p-2 rounded-xl bg-amber-500/15 text-amber-400 border border-amber-500/30">
                            <Gift size={20} />
                        </div>
                        <div>
                            <h1 className="text-sm font-extrabold text-white">RUMAH KITA NETWORK</h1>
                            <p className="text-[11px] text-amber-300 font-semibold">Program Ajak Teman Dapat Bonus</p>
                        </div>
                    </div>
                    <span className="text-[11px] px-2.5 py-1 rounded-full bg-emerald-500/15 text-emerald-300 border border-emerald-500/30 font-bold">
                        {summary.total_referrals} Teman Diajak
                    </span>
                </div>
            </header>

            <main className="max-w-2xl mx-auto px-4 pt-6 space-y-5">
                {/* Greeting & Summary */}
                <div className="rounded-3xl bg-slate-900 border border-slate-800 p-5 space-y-4">
                    <div>
                        <p className="text-xs text-amber-400 font-semibold">Halo, Pelanggan Setia</p>
                        <h2 className="text-xl font-extrabold text-white mt-0.5">{referrer.name}</h2>
                        {referrer.phone && <p className="text-xs text-slate-400 mt-0.5">WA: {referrer.phone}</p>}
                    </div>

                    <div className="grid grid-cols-3 gap-2.5 text-xs">
                        <div className="p-3 rounded-2xl bg-slate-800/80 border border-slate-700/70">
                            <div className="text-[10px] text-slate-400">Menunggu Transfer</div>
                            <div className="text-sm font-extrabold text-amber-300 mt-0.5">{formatRupiah(summary.pending_amount)}</div>
                        </div>
                        <div className="p-3 rounded-2xl bg-slate-800/80 border border-slate-700/70">
                            <div className="text-[10px] text-slate-400">Sudah Diterima</div>
                            <div className="text-sm font-extrabold text-emerald-300 mt-0.5">{formatRupiah(summary.paid_amount)}</div>
                        </div>
                        <div className="p-3 rounded-2xl bg-slate-800/80 border border-slate-700/70">
                            <div className="text-[10px] text-slate-400">Total Pelanggan</div>
                            <div className="text-sm font-extrabold text-white mt-0.5">{summary.total_referrals} Orang</div>
                        </div>
                    </div>
                </div>

                {/* Pilihan Metode Penerimaan Bonus (jika masih ada bonus pending) */}
                {hasPending && (
                    <div className="rounded-3xl bg-slate-900 border border-slate-800 p-5 space-y-3">
                        <div>
                            <h3 className="text-sm font-bold text-white">Pilih Cara Penerimaan Bonus</h3>
                            <p className="text-[11px] text-slate-400 mt-0.5">
                                Anda bisa mencairkan bonus ke rekening, atau menjadikannya potongan tagihan bulan depan (1x pakai).
                            </p>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs">
                            <button
                                type="button"
                                disabled={switchingType}
                                onClick={() => handleSwitchRewardType('cash')}
                                className={`p-3.5 rounded-2xl border text-left transition disabled:opacity-60 ${
                                    currentPendingMode === 'cash'
                                        ? 'border-emerald-500 bg-emerald-500/15 text-white'
                                        : 'border-slate-700 bg-slate-800/60 text-slate-300 hover:bg-slate-800'
                                }`}
                            >
                                <div className="font-bold flex items-center justify-between">
                                    <span>Transfer Bank / E-Wallet</span>
                                    {currentPendingMode === 'cash' && <CheckCircle2 size={15} className="text-emerald-400" />}
                                </div>
                                <div className="text-[11px] text-slate-400 mt-1">
                                    Bonus ditransfer ke rekening atau e-wallet Anda.
                                </div>
                            </button>

                            {referrer.has_customer_account && (
                                <button
                                    type="button"
                                    disabled={switchingType}
                                    onClick={() => handleSwitchRewardType('bill_discount')}
                                    className={`p-3.5 rounded-2xl border text-left transition disabled:opacity-60 ${
                                        currentPendingMode === 'bill_discount'
                                            ? 'border-indigo-500 bg-indigo-500/15 text-white'
                                            : 'border-slate-700 bg-slate-800/60 text-slate-300 hover:bg-slate-800'
                                    }`}
                                >
                                    <div className="font-bold flex items-center justify-between">
                                        <span>Potongan Tagihan Bulan Depan</span>
                                        {currentPendingMode === 'bill_discount' && <CheckCircle2 size={15} className="text-indigo-400" />}
                                    </div>
                                    <div className="text-[11px] text-slate-400 mt-1">
                                        Otomatis memotong tagihan WiFi bulan berikutnya (1x pakai).
                                    </div>
                                </button>
                            )}
                        </div>
                    </div>
                )}

                {/* Form Rekening Bank / E-Wallet */}
                <div className="rounded-3xl bg-slate-900 border border-slate-800 p-5 space-y-4">
                    <div className="flex items-center gap-2.5">
                        <div className="p-2 rounded-xl bg-emerald-500/15 text-emerald-400 border border-emerald-500/30">
                            <Landmark size={18} />
                        </div>
                        <div>
                            <h3 className="text-sm font-bold text-white">Lengkapi Informasi Bank / E-Wallet</h3>
                            <p className="text-[11px] text-slate-400">
                                Isi data rekening tujuan agar tim kami dapat mentransfer bonus Ajak Teman Anda.
                            </p>
                        </div>
                    </div>

                    {saveSuccess && (
                        <div className="p-3 rounded-xl bg-emerald-500/15 border border-emerald-500/30 text-xs text-emerald-200 flex items-start gap-2">
                            <CheckCircle2 size={15} className="text-emerald-400 shrink-0 mt-0.5" />
                            <span>{saveSuccess}</span>
                        </div>
                    )}
                    {saveError && (
                        <div className="p-3 rounded-xl bg-rose-500/15 border border-rose-500/30 text-xs text-rose-200">
                            {saveError}
                        </div>
                    )}

                    <form onSubmit={handleSubmitBank} className="space-y-3 text-xs">
                        <div>
                            <label className="block text-[11px] font-semibold text-slate-300 mb-1">
                                Nama Bank / E-Wallet *
                            </label>
                            <input
                                type="text"
                                required
                                value={bankName}
                                onChange={(e) => setBankName(e.target.value)}
                                placeholder="Contoh: BCA, BRI, Mandiri, DANA, GoPay, OVO"
                                className="w-full rounded-xl bg-slate-800 border border-slate-700 px-3.5 py-2.5 text-white focus:border-emerald-500 focus:outline-none"
                            />
                        </div>
                        <div>
                            <label className="block text-[11px] font-semibold text-slate-300 mb-1">
                                Nomor Rekening / Nomor E-Wallet *
                            </label>
                            <input
                                type="text"
                                required
                                value={accountNumber}
                                onChange={(e) => setAccountNumber(e.target.value)}
                                placeholder="Contoh: 081234567890 atau 1234567890"
                                className="w-full rounded-xl bg-slate-800 border border-slate-700 px-3.5 py-2.5 text-white font-mono focus:border-emerald-500 focus:outline-none"
                            />
                        </div>
                        <div>
                            <label className="block text-[11px] font-semibold text-slate-300 mb-1">
                                Nama Pemilik Rekening (a.n.) *
                            </label>
                            <input
                                type="text"
                                required
                                value={accountHolder}
                                onChange={(e) => setAccountHolder(e.target.value)}
                                placeholder="Nama sesuai rekening/akun"
                                className="w-full rounded-xl bg-slate-800 border border-slate-700 px-3.5 py-2.5 text-white focus:border-emerald-500 focus:outline-none"
                            />
                        </div>

                        {bank_info?.submitted_at && (
                            <p className="text-[11px] text-emerald-300/80">
                                Terakhir diperbarui: {bank_info.submitted_at}
                            </p>
                        )}

                        <button
                            type="submit"
                            disabled={saving}
                            className="w-full py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-xs transition disabled:opacity-50"
                        >
                            {saving ? 'Menyimpan...' : 'Simpan Informasi Bank'}
                        </button>
                    </form>
                </div>

                {/* Daftar Pelanggan yang Berhasil Diajak */}
                <div className="rounded-3xl bg-slate-900 border border-slate-800 p-5 space-y-3">
                    <div className="flex items-center justify-between">
                        <h3 className="text-sm font-bold text-white flex items-center gap-2">
                            <Users size={16} className="text-amber-400" />
                            Pelanggan yang Berhasil Anda Ajak
                        </h3>
                        <span className="text-[11px] text-slate-400">{referrals.length} catatan</span>
                    </div>

                    <div className="divide-y divide-slate-800 rounded-2xl border border-slate-800 bg-slate-950/50 overflow-hidden">
                        {referrals.map((r) => (
                            <div key={r.id} className="p-3.5 flex items-center justify-between gap-3 text-xs">
                                <div className="flex items-start gap-2.5">
                                    <UserCheck size={16} className="text-emerald-400 shrink-0 mt-0.5" />
                                    <div>
                                        <p className="font-bold text-white">{r.referred_name}</p>
                                        <p className="text-[11px] text-slate-400">
                                            Dicatat: {r.created_at || '-'} • {r.referral_count}x
                                        </p>
                                    </div>
                                </div>
                                <div className="text-right">
                                    <p className="font-extrabold text-emerald-300">{formatRupiah(r.total_bonus)}</p>
                                    {r.status === 'paid' ? (
                                        r.reward_type === 'bill_discount' || r.payment_method === 'bill_discount' ? (
                                            <span className="inline-flex items-center gap-1 text-[10px] font-bold text-indigo-300">
                                                <CheckCircle2 size={11} />
                                                Potongan Tagihan #{r.applied_invoice?.invoice_link || r.applied_invoice_id}
                                            </span>
                                        ) : (
                                            <span className="inline-flex items-center gap-1 text-[10px] font-bold text-emerald-400">
                                                <CheckCircle2 size={11} />
                                                Sudah Diberikan
                                            </span>
                                        )
                                    ) : r.reward_type === 'bill_discount' ? (
                                        <span className="inline-flex items-center gap-1 text-[10px] font-bold text-indigo-300">
                                            <Clock size={11} />
                                            Potongan Tagihan Bulan Depan
                                        </span>
                                    ) : (
                                        <span className="inline-flex items-center gap-1 text-[10px] font-bold text-amber-300">
                                            <Clock size={11} />
                                            Menunggu Pencairan
                                        </span>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </main>
        </div>
    );
}
