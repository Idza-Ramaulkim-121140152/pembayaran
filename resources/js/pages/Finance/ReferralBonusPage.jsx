import { useEffect, useMemo, useState } from 'react';
import {
    Gift, Plus, Search, CheckCircle2, Clock, XCircle, Trash2,
    Users, Wallet, Banknote, ArrowRightLeft, RefreshCw, UserPlus, Send, Copy, Landmark
} from 'lucide-react';
import apiClient from '../../services/api';
import LoadingSpinner from '../../components/common/LoadingSpinner';
import Alert from '../../components/common/Alert';

const formatRupiah = (amount) =>
    'Rp ' + Number(amount || 0).toLocaleString('id-ID');

export default function ReferralBonusPage() {
    const [items, setItems] = useState([]);
    const [summary, setSummary] = useState({
        pending_count: 0,
        pending_amount: 0,
        paid_count: 0,
        paid_amount: 0,
        total_referrals: 0,
    });
    const [customers, setCustomers] = useState([]);
    const [eligibleReferredCustomers, setEligibleReferredCustomers] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [success, setSuccess] = useState('');
    const [statusFilter, setStatusFilter] = useState('all');
    const [searchQuery, setSearchQuery] = useState('');
    const [sendingWaId, setSendingWaId] = useState(null);

    // Form Modal Catat Referral
    const [showCreateModal, setShowCreateModal] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [form, setForm] = useState({
        referrer_customer_id: '',
        referrer_name: '',
        referrer_phone: '',
        referred_customer_id: '',
        referred_name: '',
        referred_phone: '',
        bonus_per_referral: 25000,
        referral_count: 1,
        reward_type: 'cash',
        confirm_now: false,
        payment_method: 'tunai',
        notes: '',
    });

    // Confirm Payout Modal
    const [confirmModal, setConfirmModal] = useState({
        open: false,
        item: null,
        payment_method: 'tunai',
        notes: '',
        saving: false,
    });

    const loadData = async (status = statusFilter, search = searchQuery) => {
        try {
            setLoading(true);
            setError('');
            const res = await apiClient.get('/referral-bonuses', {
                params: {
                    status: status !== 'all' ? status : undefined,
                    search: search.trim() || undefined,
                },
            });
            setItems(res.data?.data?.data || []);
            if (res.data?.summary) {
                setSummary(res.data.summary);
            }
            if (Array.isArray(res.data?.customers)) {
                setCustomers(res.data.customers);
            }
            if (Array.isArray(res.data?.eligible_referred_customers)) {
                setEligibleReferredCustomers(res.data.eligible_referred_customers);
            }
        } catch (err) {
            setError(err.response?.data?.message || 'Gagal memuat data bonus Ajak Teman.');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        loadData(statusFilter, searchQuery);
    }, [statusFilter]);

    const totalBonusPreview = useMemo(() => {
        const per = Number(form.bonus_per_referral || 0);
        const cnt = Math.max(1, Number(form.referral_count || 1));
        return per * cnt;
    }, [form.bonus_per_referral, form.referral_count]);

    const handleSelectCustomer = (fieldPrefix, customerId) => {
        const sourceList = fieldPrefix === 'referred' ? eligibleReferredCustomers : customers;
        const found = sourceList.find((c) => String(c.id) === String(customerId));
        if (found) {
            setForm((prev) => ({
                ...prev,
                [`${fieldPrefix}_customer_id`]: String(found.id),
                [`${fieldPrefix}_name`]: found.name || '',
                [`${fieldPrefix}_phone`]: found.phone || '',
            }));
        } else {
            setForm((prev) => ({
                ...prev,
                [`${fieldPrefix}_customer_id`]: '',
            }));
        }
    };

    const handleCreate = async (e) => {
        e.preventDefault();
        setError('');
        setSuccess('');
        try {
            setSubmitting(true);
            const payload = {
                ...form,
                referrer_customer_id: form.referrer_customer_id ? Number(form.referrer_customer_id) : null,
                referred_customer_id: form.referred_customer_id ? Number(form.referred_customer_id) : null,
                bonus_per_referral: Number(form.bonus_per_referral || 25000),
                referral_count: Math.max(1, Number(form.referral_count || 1)),
            };
            const res = await apiClient.post('/referral-bonuses', payload);
            setSuccess(res.data?.message || 'Catatan bonus berhasil disimpan.');
            setShowCreateModal(false);
            setForm({
                referrer_customer_id: '',
                referrer_name: '',
                referrer_phone: '',
                referred_customer_id: '',
                referred_name: '',
                referred_phone: '',
                bonus_per_referral: 25000,
                referral_count: 1,
                reward_type: 'cash',
                confirm_now: false,
                payment_method: 'tunai',
                notes: '',
            });
            loadData(statusFilter, searchQuery);
        } catch (err) {
            setError(err.response?.data?.message || 'Gagal menyimpan catatan bonus.');
        } finally {
            setSubmitting(false);
        }
    };

    const handleConfirmPayout = async (e) => {
        e.preventDefault();
        if (!confirmModal.item) return;
        setError('');
        setSuccess('');
        try {
            setConfirmModal((prev) => ({ ...prev, saving: true }));
            const res = await apiClient.post(`/referral-bonuses/${confirmModal.item.id}/confirm`, {
                payment_method: confirmModal.payment_method,
                notes: confirmModal.notes,
            });
            setSuccess(res.data?.message || 'Bonus berhasil dikonfirmasi & dipotong dari mutasi.');
            setConfirmModal({ open: false, item: null, payment_method: 'tunai', notes: '', saving: false });
            loadData(statusFilter, searchQuery);
        } catch (err) {
            setError(err.response?.data?.message || 'Gagal mengkonfirmasi pemberian bonus.');
            setConfirmModal((prev) => ({ ...prev, saving: false }));
        }
    };

    const handleToggleRewardType = async (item) => {
        const nextType = item.reward_type === 'bill_discount' ? 'cash' : 'bill_discount';
        setError('');
        setSuccess('');
        try {
            const res = await apiClient.post(`/referral-bonuses/${item.id}/reward-type`, {
                reward_type: nextType,
            });
            setSuccess(res.data?.message || 'Jenis bonus berhasil diperbarui.');
            loadData(statusFilter, searchQuery);
        } catch (err) {
            setError(err.response?.data?.message || 'Gagal mengubah jenis bonus.');
        }
    };

    const handleCancel = async (item) => {
        if (!window.confirm(`Batalkan bonus untuk ${item.referrer_name}? Jika sudah dipotong di mutasi, potongan akan dikembalikan.`)) {
            return;
        }
        try {
            setError('');
            const res = await apiClient.post(`/referral-bonuses/${item.id}/cancel`);
            setSuccess(res.data?.message || 'Bonus dibatalkan.');
            loadData(statusFilter, searchQuery);
        } catch (err) {
            setError(err.response?.data?.message || 'Gagal membatalkan bonus.');
        }
    };

    const handleDelete = async (item) => {
        if (!window.confirm(`Hapus catatan bonus untuk ${item.referrer_name}?`)) {
            return;
        }
        try {
            setError('');
            const res = await apiClient.delete(`/referral-bonuses/${item.id}`);
            setSuccess(res.data?.message || 'Catatan bonus dihapus.');
            loadData(statusFilter, searchQuery);
        } catch (err) {
            setError(err.response?.data?.message || 'Gagal menghapus catatan bonus.');
        }
    };

    const handleSendPaymentInfo = async (item) => {
        try {
            setSendingWaId(item.id);
            setError('');
            setSuccess('');
            const res = await apiClient.post(`/referral-bonuses/${item.id}/send-payment-info`);
            setSuccess(res.data?.message || 'Informasi pembayaran berhasil dikirim ke WhatsApp pengajak.');
            loadData(statusFilter, searchQuery);
        } catch (err) {
            setError(err.response?.data?.message || 'Gagal mengirim informasi pembayaran ke WhatsApp.');
        } finally {
            setSendingWaId(null);
        }
    };

    const handleCopyPortalLink = async (item) => {
        const url = item.portal_url || (item.referrer_token ? `${window.location.origin}/referral-klaim/${item.referrer_token}` : '');
        if (!url) return;
        try {
            await navigator.clipboard.writeText(url);
            setSuccess(`Link khusus pengajak (${item.referrer_name}) berhasil disalin: ${url}`);
        } catch {
            setError('Gagal menyalin link.');
        }
    };

    return (
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-extrabold text-gray-900 flex items-center gap-2.5">
                        <Gift className="text-amber-500" size={26} />
                        Program Ajak Teman Dapat Bonus
                    </h1>
                    <p className="text-sm text-gray-500 mt-1">
                        Catat pelanggan yang mengajak pelanggan baru (Rp 25.000/pelanggan, berlaku kelipatan) dan konfirmasi pemberian bonus untuk otomatis memotong saldo mutasi.
                    </p>
                </div>
                <button
                    type="button"
                    onClick={() => setShowCreateModal(true)}
                    className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-bold text-sm shadow-sm transition"
                >
                    <Plus size={18} />
                    Catat Bonus Ajak Teman
                </button>
            </div>

            {error && <Alert type="error" message={error} onClose={() => setError('')} />}
            {success && <Alert type="success" message={success} onClose={() => setSuccess('')} />}

            {/* Summary Cards */}
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div className="bg-white rounded-2xl border border-amber-200 p-4 shadow-xs">
                    <div className="flex items-center justify-between text-xs font-semibold text-amber-700">
                        <span>Menunggu Diberikan</span>
                        <Clock size={16} />
                    </div>
                    <p className="text-xl font-extrabold text-gray-900 mt-1">{formatRupiah(summary.pending_amount)}</p>
                    <p className="text-xs text-gray-500 mt-0.5">{summary.pending_count} klaim belum diberikan</p>
                </div>
                <div className="bg-white rounded-2xl border border-emerald-200 p-4 shadow-xs">
                    <div className="flex items-center justify-between text-xs font-semibold text-emerald-700">
                        <span>Sudah Diberikan (Potong Mutasi)</span>
                        <CheckCircle2 size={16} />
                    </div>
                    <p className="text-xl font-extrabold text-emerald-700 mt-1">{formatRupiah(summary.paid_amount)}</p>
                    <p className="text-xs text-gray-500 mt-0.5">{summary.paid_count} klaim terpotong di mutasi</p>
                </div>
                <div className="bg-white rounded-2xl border border-blue-200 p-4 shadow-xs">
                    <div className="flex items-center justify-between text-xs font-semibold text-blue-700">
                        <span>Total Pelanggan Baru Diajak</span>
                        <Users size={16} />
                    </div>
                    <p className="text-xl font-extrabold text-gray-900 mt-1">{summary.total_referrals} Orang</p>
                    <p className="text-xs text-gray-500 mt-0.5">Akumulasi promo aktif</p>
                </div>
                <div className="bg-white rounded-2xl border border-gray-200 p-4 shadow-xs">
                    <div className="flex items-center justify-between text-xs font-semibold text-gray-600">
                        <span>Nilai Bonus Standar</span>
                        <Banknote size={16} />
                    </div>
                    <p className="text-xl font-extrabold text-gray-900 mt-1">Rp 25.000</p>
                    <p className="text-xs text-gray-500 mt-0.5">Per 1 pelanggan baru (kelipatan)</p>
                </div>
            </div>

            {/* Filters */}
            <div className="bg-white rounded-2xl border border-gray-200 p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div className="flex flex-wrap gap-2">
                    {[
                        { key: 'all', label: 'Semua' },
                        { key: 'pending', label: 'Menunggu Diberikan' },
                        { key: 'paid', label: 'Sudah Diberikan' },
                        { key: 'cancelled', label: 'Dibatalkan' },
                    ].map((tab) => (
                        <button
                            key={tab.key}
                            type="button"
                            onClick={() => setStatusFilter(tab.key)}
                            className={`px-3 py-1.5 rounded-xl text-xs font-semibold transition ${
                                statusFilter === tab.key
                                    ? 'bg-gray-900 text-white'
                                    : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                            }`}
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        loadData(statusFilter, searchQuery);
                    }}
                    className="flex items-center gap-2"
                >
                    <div className="relative">
                        <Search size={15} className="absolute left-3 top-2.5 text-gray-400" />
                        <input
                            type="text"
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                            placeholder="Cari pengajak / pelanggan baru..."
                            className="pl-9 pr-3 py-2 text-xs rounded-xl border border-gray-200 focus:ring-2 focus:ring-amber-500 focus:outline-none w-60"
                        />
                    </div>
                    <button
                        type="submit"
                        className="px-3 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-xs font-semibold text-gray-700"
                    >
                        Cari
                    </button>
                    <button
                        type="button"
                        onClick={() => loadData(statusFilter, searchQuery)}
                        className="p-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-600"
                        title="Muat ulang"
                    >
                        <RefreshCw size={14} />
                    </button>
                </form>
            </div>

            {/* Table */}
            <div className="bg-white rounded-2xl border border-gray-200 overflow-hidden shadow-xs">
                {loading ? (
                    <div className="py-12">
                        <LoadingSpinner />
                    </div>
                ) : items.length === 0 ? (
                    <div className="py-12 text-center text-gray-500 text-sm">
                        <UserPlus size={36} className="mx-auto mb-2 text-gray-300" />
                        Belum ada catatan klaim bonus Ajak Teman.
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-gray-200 text-xs">
                            <thead className="bg-gray-50 text-gray-600 font-bold uppercase text-[11px]">
                                <tr>
                                    <th className="px-4 py-3 text-left">Pengajak (Penerima Bonus)</th>
                                    <th className="px-4 py-3 text-left">Pelanggan Baru Diajak</th>
                                    <th className="px-4 py-3 text-left">Rekening Bank / E-Wallet</th>
                                    <th className="px-4 py-3 text-right">Kelipatan &amp; Nominal</th>
                                    <th className="px-4 py-3 text-left">Status &amp; Mutasi</th>
                                    <th className="px-4 py-3 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {items.map((item) => (
                                    <tr key={item.id} className="hover:bg-gray-50/70">
                                        <td className="px-4 py-3">
                                            <div className="font-bold text-gray-900">{item.referrer_name}</div>
                                            <div className="text-gray-500">{item.referrer_phone || '-'}</div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="font-semibold text-gray-800">{item.referred_name}</div>
                                            <div className="text-gray-500">{item.referred_phone || '-'}</div>
                                            {item.notes && (
                                                <div className="text-[11px] text-gray-400 mt-0.5">{item.notes}</div>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            {item.account_number ? (
                                                <div className="space-y-0.5">
                                                    <div className="font-bold text-gray-900 flex items-center gap-1">
                                                        <Landmark size={12} className="text-emerald-600" />
                                                        {item.bank_name}
                                                    </div>
                                                    <div className="font-mono text-gray-700">{item.account_number}</div>
                                                    <div className="text-[11px] text-gray-500">a.n. {item.account_holder}</div>
                                                </div>
                                            ) : (
                                                <span className="text-[11px] text-amber-700 bg-amber-50 border border-amber-200 px-2 py-0.5 rounded-full font-medium">
                                                    Belum diisi pelanggan
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <div className="font-extrabold text-gray-900">{formatRupiah(item.total_bonus)}</div>
                                            <div className="text-[11px] text-gray-500">
                                                {item.referral_count}x × {formatRupiah(item.bonus_per_referral)}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            {item.status === 'paid' ? (
                                                item.reward_type === 'bill_discount' || item.payment_method === 'bill_discount' ? (
                                                    <div className="space-y-1">
                                                        <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-indigo-100 text-indigo-800 font-bold text-[11px]">
                                                            <CheckCircle2 size={12} />
                                                            Potongan Tagihan (Terpakai)
                                                        </span>
                                                        <div className="text-[11px] text-indigo-700 font-medium">
                                                            Dipotong di Tagihan #{item.applied_invoice?.invoice_link || item.applied_invoice_id || '-'}
                                                        </div>
                                                    </div>
                                                ) : (
                                                    <div className="space-y-1">
                                                        <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 font-bold text-[11px]">
                                                            <CheckCircle2 size={12} />
                                                            Sudah Diberikan ({item.payment_method || 'tunai'})
                                                        </span>
                                                        <div className="text-[11px] text-emerald-700 font-medium">
                                                            Terpotong di Mutasi #{item.financial_transaction_id || '-'}
                                                        </div>
                                                    </div>
                                                )
                                            ) : item.status === 'cancelled' ? (
                                                <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-gray-100 text-gray-600 font-semibold text-[11px]">
                                                    <XCircle size={12} />
                                                    Dibatalkan
                                                </span>
                                            ) : item.reward_type === 'bill_discount' ? (
                                                <div className="space-y-1">
                                                    <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-indigo-100 text-indigo-800 font-bold text-[11px]">
                                                        <Clock size={12} />
                                                        Potongan Tagihan Bulan Depan
                                                    </span>
                                                    <div className="text-[11px] text-indigo-600">
                                                        Otomatis potong tagihan berikutnya (1x pakai)
                                                    </div>
                                                </div>
                                            ) : (
                                                <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 font-bold text-[11px]">
                                                    <Clock size={12} />
                                                    Belum Diberikan
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <div className="inline-flex flex-wrap items-center justify-end gap-1.5">
                                                {item.status !== 'cancelled' && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            disabled={sendingWaId === item.id || !item.referrer_phone}
                                                            onClick={() => handleSendPaymentInfo(item)}
                                                            className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-white font-bold text-[11px] transition disabled:opacity-50"
                                                            title="Kirim link pengisian rekening & cek referral ke WhatsApp pengajak"
                                                        >
                                                            <Send size={12} />
                                                            {sendingWaId === item.id ? 'Mengirim...' : 'Kirim Info Pembayaran'}
                                                        </button>
                                                        {item.referrer_token && (
                                                            <button
                                                                type="button"
                                                                onClick={() => handleCopyPortalLink(item)}
                                                                className="p-1.5 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700"
                                                                title="Salin link khusus pengajak"
                                                            >
                                                                <Copy size={13} />
                                                            </button>
                                                        )}
                                                    </>
                                                )}
                                                {item.status === 'pending' && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() => handleToggleRewardType(item)}
                                                            className={`px-2.5 py-1.5 rounded-lg font-bold text-[11px] transition ${
                                                                item.reward_type === 'bill_discount'
                                                                    ? 'bg-amber-100 hover:bg-amber-200 text-amber-800'
                                                                    : 'bg-indigo-100 hover:bg-indigo-200 text-indigo-800'
                                                            }`}
                                                            title="Ubah opsi hadiah antara Tunai/Transfer atau Potongan Tagihan Bulan Depan"
                                                        >
                                                            {item.reward_type === 'bill_discount'
                                                                ? 'Ubah ke Tunai/Transfer'
                                                                : 'Jadikan Potongan Tagihan'}
                                                        </button>
                                                        {item.reward_type !== 'bill_discount' && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setConfirmModal({
                                                                        open: true,
                                                                        item,
                                                                        payment_method: item.account_number ? 'transfer' : 'tunai',
                                                                        notes: item.notes || '',
                                                                        saving: false,
                                                                    })
                                                                }
                                                                className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[11px] transition"
                                                            >
                                                                <Wallet size={12} />
                                                                Konfirmasi Diberikan &amp; Potong Mutasi
                                                            </button>
                                                        )}
                                                    </>
                                                )}
                                                {item.status !== 'cancelled' && (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleCancel(item)}
                                                        className="px-2.5 py-1.5 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-700 font-semibold text-[11px]"
                                                    >
                                                        Batalkan
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    onClick={() => handleDelete(item)}
                                                    className="p-1.5 rounded-lg bg-red-50 hover:bg-red-100 text-red-600"
                                                    title="Hapus"
                                                >
                                                    <Trash2 size={13} />
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            {/* Create Modal */}
            {showCreateModal && (
                <div className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4 overflow-y-auto">
                    <div className="bg-white rounded-2xl max-w-lg w-full p-6 space-y-4 shadow-2xl">
                        <div className="flex items-center justify-between">
                            <h2 className="text-lg font-extrabold text-gray-900 flex items-center gap-2">
                                <Gift className="text-amber-500" size={20} />
                                Catat Bonus Ajak Teman
                            </h2>
                            <button
                                type="button"
                                onClick={() => setShowCreateModal(false)}
                                className="text-gray-400 hover:text-gray-600 text-sm font-bold"
                            >
                                ✕
                            </button>
                        </div>

                        <form onSubmit={handleCreate} className="space-y-3 text-xs">
                            <div className="p-3 rounded-xl bg-amber-50/60 border border-amber-200 space-y-2">
                                <div className="font-bold text-amber-900">1. Pelanggan Pengajak (Penerima Bonus)</div>
                                <select
                                    value={form.referrer_customer_id}
                                    onChange={(e) => handleSelectCustomer('referrer', e.target.value)}
                                    className="w-full rounded-lg border border-gray-300 px-3 py-2 bg-white"
                                >
                                    <option value="">-- Pilih dari daftar pelanggan (atau isi manual di bawah) --</option>
                                    {customers.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name} ({c.phone || 'tanpa HP'})
                                        </option>
                                    ))}
                                </select>
                                <div className="grid grid-cols-2 gap-2">
                                    <input
                                        type="text"
                                        required
                                        value={form.referrer_name}
                                        onChange={(e) => setForm((p) => ({ ...p, referrer_name: e.target.value }))}
                                        placeholder="Nama pengajak *"
                                        className="rounded-lg border border-gray-300 px-3 py-2"
                                    />
                                    <input
                                        type="text"
                                        value={form.referrer_phone}
                                        onChange={(e) => setForm((p) => ({ ...p, referrer_phone: e.target.value }))}
                                        placeholder="No HP / WA pengajak"
                                        className="rounded-lg border border-gray-300 px-3 py-2"
                                    />
                                </div>
                            </div>

                            <div className="p-3 rounded-xl bg-blue-50/60 border border-blue-200 space-y-2">
                                <div className="font-bold text-blue-900">2. Pelanggan Baru yang Diajak (Maks. Aktivasi 60 Hari Terakhir)</div>
                                <select
                                    value={form.referred_customer_id}
                                    onChange={(e) => handleSelectCustomer('referred', e.target.value)}
                                    className="w-full rounded-lg border border-gray-300 px-3 py-2 bg-white"
                                >
                                    <option value="">-- Pilih pelanggan baru (atau isi manual di bawah) --</option>
                                    {eligibleReferredCustomers.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name} ({c.phone || 'tanpa HP'}){c.activation_date ? ` • Aktif ${c.activation_date}` : ''}
                                        </option>
                                    ))}
                                </select>
                                <div className="grid grid-cols-2 gap-2">
                                    <input
                                        type="text"
                                        required
                                        value={form.referred_name}
                                        onChange={(e) => setForm((p) => ({ ...p, referred_name: e.target.value }))}
                                        placeholder="Nama pelanggan baru *"
                                        className="rounded-lg border border-gray-300 px-3 py-2"
                                    />
                                    <input
                                        type="text"
                                        value={form.referred_phone}
                                        onChange={(e) => setForm((p) => ({ ...p, referred_phone: e.target.value }))}
                                        placeholder="No HP pelanggan baru"
                                        className="rounded-lg border border-gray-300 px-3 py-2"
                                    />
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block font-semibold text-gray-700 mb-1">Bonus / Pelanggan (Rp)</label>
                                    <input
                                        type="number"
                                        min="1000"
                                        step="1000"
                                        value={form.bonus_per_referral}
                                        onChange={(e) => setForm((p) => ({ ...p, bonus_per_referral: e.target.value }))}
                                        className="w-full rounded-lg border border-gray-300 px-3 py-2"
                                    />
                                </div>
                                <div>
                                    <label className="block font-semibold text-gray-700 mb-1">Jumlah Kelipatan (Orang)</label>
                                    <input
                                        type="number"
                                        min="1"
                                        max="100"
                                        value={form.referral_count}
                                        onChange={(e) => setForm((p) => ({ ...p, referral_count: e.target.value }))}
                                        className="w-full rounded-lg border border-gray-300 px-3 py-2"
                                    />
                                </div>
                            </div>

                            <div className="p-3 rounded-xl bg-gray-50 border border-gray-200 flex items-center justify-between">
                                <span className="font-semibold text-gray-700">Total Bonus Diberikan:</span>
                                <span className="text-base font-extrabold text-emerald-700">{formatRupiah(totalBonusPreview)}</span>
                            </div>

                            <div>
                                <label className="block font-semibold text-gray-700 mb-1.5">Opsi Bentuk Hadiah</label>
                                <div className="grid grid-cols-2 gap-2">
                                    <button
                                        type="button"
                                        onClick={() => setForm((p) => ({ ...p, reward_type: 'cash' }))}
                                        className={`p-2.5 rounded-xl border text-left transition ${
                                            form.reward_type === 'cash'
                                                ? 'border-emerald-500 bg-emerald-50 text-emerald-900'
                                                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                                        }`}
                                    >
                                        <div className="font-bold">Hadiah Tunai / Transfer</div>
                                        <div className="text-[11px] opacity-80">Dicairkan &amp; potong saldo mutasi</div>
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setForm((p) => ({ ...p, reward_type: 'bill_discount', confirm_now: false }))}
                                        className={`p-2.5 rounded-xl border text-left transition ${
                                            form.reward_type === 'bill_discount'
                                                ? 'border-indigo-500 bg-indigo-50 text-indigo-900'
                                                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                                        }`}
                                    >
                                        <div className="font-bold">Potongan Tagihan Bulan Depan</div>
                                        <div className="text-[11px] opacity-80">1x pakai di invoice bulan berikutnya</div>
                                    </button>
                                </div>
                            </div>

                            <div>
                                <label className="block font-semibold text-gray-700 mb-1">Catatan (Opsional)</label>
                                <input
                                    type="text"
                                    value={form.notes}
                                    onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))}
                                    placeholder="Misal: Diberikan tunai di kantor / transfer DANA"
                                    className="w-full rounded-lg border border-gray-300 px-3 py-2"
                                />
                            </div>

                            {form.reward_type === 'bill_discount' ? (
                                <div className="p-3 rounded-xl border border-indigo-200 bg-indigo-50 text-indigo-900 text-[11px] font-medium">
                                    Bonus ini akan otomatis mengurangi total tagihan bulan depan pengajak sebesar <b>{formatRupiah(totalBonusPreview)}</b> (hanya 1 kali pemakaian) dan <b>tidak</b> memotong saldo mutasi.
                                </div>
                            ) : (
                                <>
                                    <label className="flex items-center gap-2 p-3 rounded-xl border border-emerald-200 bg-emerald-50/50 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={form.confirm_now}
                                            onChange={(e) => setForm((p) => ({ ...p, confirm_now: e.target.checked }))}
                                            className="rounded text-emerald-600"
                                        />
                                        <span className="font-semibold text-emerald-900">
                                            Bonus sudah diberikan sekarang &amp; langsung potong saldo mutasi
                                        </span>
                                    </label>

                                    {form.confirm_now && (
                                        <div>
                                            <label className="block font-semibold text-gray-700 mb-1">Metode Pemberian Bonus</label>
                                            <select
                                                value={form.payment_method}
                                                onChange={(e) => setForm((p) => ({ ...p, payment_method: e.target.value }))}
                                                className="w-full rounded-lg border border-gray-300 px-3 py-2 bg-white"
                                            >
                                                <option value="tunai">Tunai (Cash)</option>
                                                <option value="transfer">Transfer / E-Wallet</option>
                                            </select>
                                        </div>
                                    )}
                                </>
                            )}

                            <div className="flex justify-end gap-2 pt-2">
                                <button
                                    type="button"
                                    onClick={() => setShowCreateModal(false)}
                                    className="px-4 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 font-semibold text-gray-700"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={submitting}
                                    className="px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-bold disabled:opacity-50"
                                >
                                    {submitting ? 'Menyimpan...' : 'Simpan Catatan'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Confirm Payout Modal */}
            {confirmModal.open && confirmModal.item && (
                <div className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
                    <div className="bg-white rounded-2xl max-w-md w-full p-6 space-y-4 shadow-2xl">
                        <h3 className="text-base font-extrabold text-gray-900 flex items-center gap-2">
                            <ArrowRightLeft className="text-emerald-600" size={18} />
                            Konfirmasi Bonus Sudah Diberikan
                        </h3>
                        <div className="p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-xs space-y-1">
                            <div>
                                Pengajak: <strong>{confirmModal.item.referrer_name}</strong>
                            </div>
                            <div>
                                Mengajak: <strong>{confirmModal.item.referred_name}</strong> ({confirmModal.item.referral_count}x)
                            </div>
                            {confirmModal.item.account_number && (
                                <div className="pt-1 text-emerald-900">
                                    Rekening Pengajak: <strong>{confirmModal.item.bank_name} • {confirmModal.item.account_number}</strong> (a.n. {confirmModal.item.account_holder})
                                </div>
                            )}
                            <div className="text-sm font-extrabold text-emerald-800 pt-1">
                                Nominal Potong Mutasi: {formatRupiah(confirmModal.item.total_bonus)}
                            </div>
                        </div>

                        <form onSubmit={handleConfirmPayout} className="space-y-3 text-xs">
                            <div>
                                <label className="block font-semibold text-gray-700 mb-1">Metode Pemberian</label>
                                <select
                                    value={confirmModal.payment_method}
                                    onChange={(e) => setConfirmModal((p) => ({ ...p, payment_method: e.target.value }))}
                                    className="w-full rounded-lg border border-gray-300 px-3 py-2 bg-white"
                                >
                                    <option value="tunai">Tunai (Cash)</option>
                                    <option value="transfer">Transfer / E-Wallet</option>
                                </select>
                            </div>
                            <div>
                                <label className="block font-semibold text-gray-700 mb-1">Catatan Pemberian</label>
                                <input
                                    type="text"
                                    value={confirmModal.notes}
                                    onChange={(e) => setConfirmModal((p) => ({ ...p, notes: e.target.value }))}
                                    placeholder="Opsional: bukti serah terima / no rekening..."
                                    className="w-full rounded-lg border border-gray-300 px-3 py-2"
                                />
                            </div>
                            <div className="flex justify-end gap-2 pt-2">
                                <button
                                    type="button"
                                    onClick={() => setConfirmModal({ open: false, item: null, payment_method: 'tunai', notes: '', saving: false })}
                                    className="px-4 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 font-semibold text-gray-700"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={confirmModal.saving}
                                    className="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold disabled:opacity-50"
                                >
                                    {confirmModal.saving ? 'Memproses...' : 'Konfirmasi & Potong Mutasi'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}
