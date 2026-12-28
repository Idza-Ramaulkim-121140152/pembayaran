import { useEffect, useState } from 'react';
import {
    AlertCircle, Calendar, CheckCircle, ChevronDown, Clock, GripVertical, Inbox,
    MessageSquare, Phone, RefreshCw, Search, Send, Sparkles, User, Wifi, X, XCircle
} from 'lucide-react';
import apiClient from '../../services/api';
import LoadingSpinner from '../../components/common/LoadingSpinner';
import Alert from '../../components/common/Alert';

const lanes = [
    { key: 'pending', label: 'Menunggu', icon: Clock, tone: 'bg-amber-100 text-amber-800', border: 'border-t-amber-400' },
    { key: 'in_progress', label: 'Diproses', icon: RefreshCw, tone: 'bg-blue-100 text-blue-800', border: 'border-t-blue-500' },
    { key: 'resolved', label: 'Selesai', icon: CheckCircle, tone: 'bg-emerald-100 text-emerald-800', border: 'border-t-emerald-500' },
    { key: 'closed', label: 'Ditutup', icon: XCircle, tone: 'bg-slate-200 text-slate-700', border: 'border-t-slate-400' },
];
const categories = { gangguan: 'Gangguan jaringan', pembayaran: 'Pembayaran', tagihan: 'Tagihan', layanan: 'Layanan', lainnya: 'Lainnya' };
const priorities = { high: 'Tinggi', medium: 'Sedang', low: 'Rendah' };
const slaFilters = [
    ['active', 'Tiket aktif', 'open_total', 'text-blue-700'],
    ['breached', 'Lewat SLA', 'breached_total', 'text-red-700'],
    ['due_soon', 'Jatuh tempo ≤ 2 jam', 'due_soon_total', 'text-amber-700'],
    ['unassigned', 'Belum ditugaskan', 'unassigned_total', 'text-slate-700'],
];
const initialFilters = { search: '', category: '', priority: '', status: '', sla: '' };
const fieldStyle = 'min-w-0 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:ring-2 focus:ring-blue-400';
const shortDate = value => new Date(value).toLocaleString('id-ID', {
    day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Jakarta',
});

function Deadline({ ticket }) {
    if (['resolved', 'closed'].includes(ticket.status)) return null;
    const dates = [!ticket.first_response_at && ticket.sla_first_response_due_at, ticket.sla_resolution_due_at]
        .filter(Boolean).map(value => Date.parse(value)).filter(Number.isFinite);
    if (!dates.length) return null;
    const due = Math.min(...dates);
    const left = due - Date.now();
    const tone = left < 0 ? 'text-red-700' : left <= 7200000 ? 'text-amber-700' : 'text-slate-600';
    return (
        <span className={'flex items-center gap-1 text-xs font-medium ' + tone}>
            <Clock size={13} />{left < 0 ? 'Lewat SLA' : 'Batas SLA'} · {shortDate(due)} WIB
        </span>
    );
}

function ComplaintLane({ lane, filters, revision, drag, setDrag, move, busy, open }) {
    const [page, setPage] = useState(1);
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);
    const [over, setOver] = useState(false);
    const [retry, setRetry] = useState(0);
    useEffect(() => {
        let current = true;
        setLoading(true);
        setFailed(false);
        apiClient.get('/complaints', { params: { ...filters, status: lane.key, page } })
            .then(({ data }) => {
                if (!current) return;
                if (page > data.last_page) setPage(data.last_page);
                else setData(data);
            })
            .catch(() => { if (current) setFailed(true); })
            .finally(() => { if (current) setLoading(false); });
        return () => { current = false; };
    }, [filters, lane.key, page, revision, retry]);

    const eligible = drag && drag.status !== lane.key && !busy;
    const Icon = lane.icon;
    return (
        <section aria-label={lane.label}
            onDragOver={e => { if (eligible) { e.preventDefault(); setOver(true); } }}
            onDragLeave={e => { if (!e.currentTarget.contains(e.relatedTarget)) setOver(false); }}
            onDrop={e => {
                e.preventDefault();
                setOver(false);
                if (eligible) { setPage(1); move(drag, lane.key); }
                setDrag(null);
            }}
            className={'flex min-h-72 min-w-0 snap-start flex-col rounded-2xl border border-slate-200 border-t-4 p-3 transition ' +
                lane.border + (over && eligible ? ' bg-blue-50 ring-2 ring-inset ring-blue-400' : ' bg-slate-100/80')}>
            <header className="mb-3 flex items-center gap-2 px-1 py-1">
                <span className={'rounded-lg p-1.5 ' + lane.tone}><Icon size={17} /></span>
                <h2 className="font-semibold text-slate-900">{lane.label}</h2>
                <span className={'ml-auto rounded-full px-2.5 py-0.5 text-sm font-semibold ' + lane.tone}>{data?.total ?? '–'}</span>
            </header>
            {failed ? (
                <button onClick={() => setRetry(n => n + 1)} className="rounded-xl bg-white p-4 text-sm text-red-700">Gagal memuat. Coba lagi</button>
            ) : loading && !data ? <LoadingSpinner text="Memuat…" /> : (
                <div className={'space-y-3 overflow-y-auto pr-0.5 max-h-[max(24rem,calc(100dvh-21rem))]' + (loading ? ' opacity-50' : '')} aria-busy={loading}>
                    {!data?.data.length && (
                        <div className="flex flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">
                            <Inbox size={25} className="text-slate-400" />{eligible ? 'Lepaskan tiket di sini' : 'Tidak ada aduan'}
                        </div>
                    )}
                    {data?.data.map(ticket => (
                        <article key={ticket.id} draggable={!busy && !loading}
                            onDragStart={e => {
                                e.dataTransfer.effectAllowed = 'move';
                                e.dataTransfer.setData('text/plain', String(ticket.id));
                                setDrag(ticket);
                            }}
                            onDragEnd={() => setDrag(null)}
                            className={'rounded-xl border border-slate-200 bg-white shadow-sm transition hover:border-blue-300 hover:shadow-md ' +
                                (drag?.id === ticket.id ? 'opacity-40' : '')}>
                            <button type="button" disabled={busy || loading} onClick={() => open(ticket)}
                                className="block w-full cursor-grab space-y-2 rounded-t-xl p-3 text-left active:cursor-grabbing">
                                <span className="flex items-center gap-1 text-xs font-medium text-slate-500">
                                    <GripVertical size={15} className="shrink-0 text-slate-400" />
                                    <span className="truncate">{ticket.ticket_number || '#' + ticket.id}</span>
                                    <span className="ml-auto shrink-0">{getPriorityBadge(ticket.priority)}</span>
                                </span>
                                <strong className="block truncate text-base text-slate-900">{ticket.customer?.name || 'Pelanggan'}</strong>
                                <span className="block break-words text-sm font-medium text-slate-800 line-clamp-2">{ticket.subject}</span>
                                <span className="line-clamp-3 break-words text-sm leading-5 text-slate-600">{ticket.message}</span>
                                <span className="flex flex-wrap items-center justify-between gap-1 text-xs text-slate-500">
                                    {getCategoryBadge(ticket.category)}{shortDate(ticket.created_at)}
                                </span>
                                <Deadline ticket={ticket} />
                            </button>
                            <footer className="flex items-center gap-1 border-t border-slate-100 px-3 py-2 text-xs text-slate-500">
                                <User size={14} className="shrink-0" />
                                <span className="truncate">{ticket.assignee?.name || 'Belum ditugaskan'}</span>
                                <label className="relative ml-auto shrink-0 text-blue-700">
                                    <select aria-label={'Pindahkan tiket ' + (ticket.ticket_number || ticket.id)} disabled={busy || loading}
                                        className="cursor-pointer appearance-none rounded-lg bg-blue-50 py-1.5 pl-2 pr-6 font-semibold"
                                        value="" onChange={e => move(ticket, e.target.value)}>
                                        <option value="" disabled>Pindah</option>
                                        {lanes.filter(l => l.key !== lane.key).map(l => <option value={l.key} key={l.key}>{l.label}</option>)}
                                    </select>
                                    <ChevronDown className="pointer-events-none absolute right-1 top-2" size={13} />
                                </label>
                            </footer>
                        </article>
                    ))}
                </div>
            )}
            {data?.last_page > 1 && (
                <nav aria-label={'Halaman ' + lane.label} className="mt-3 flex items-center justify-between text-xs">
                    <button disabled={loading || page === 1} className="p-2 text-blue-700 disabled:text-slate-400" onClick={() => setPage(page - 1)}>Sebelumnya</button>
                    {page} / {data.last_page}
                    <button disabled={loading || page >= data.last_page} className="p-2 text-blue-700 disabled:text-slate-400" onClick={() => setPage(page + 1)}>Berikutnya</button>
                </nav>
            )}
        </section>
    );
}

const getStatusBadge = (status) => {
    const badges = {
        'pending': { color: 'bg-yellow-100 text-yellow-700', text: 'Menunggu', icon: Clock },
        'in_progress': { color: 'bg-blue-100 text-blue-700', text: 'Diproses', icon: RefreshCw },
        'resolved': { color: 'bg-green-100 text-green-700', text: 'Selesai', icon: CheckCircle },
        'closed': { color: 'bg-gray-100 text-gray-700', text: 'Ditutup', icon: XCircle },
    };
    const badge = badges[status] || badges['pending'];
    const Icon = badge.icon;
    return (
        <span className={`inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium ${badge.color}`}>
            <Icon size={12} />
            {badge.text}
        </span>
    );
};

const getCategoryBadge = (category) => {
    const badges = {
        'gangguan': { color: 'bg-red-100 text-red-700', text: 'Gangguan Jaringan' },
        'tagihan': { color: 'bg-purple-100 text-purple-700', text: 'Tagihan' },
        'pembayaran': { color: 'bg-purple-100 text-purple-700', text: 'Pembayaran' },
        'layanan': { color: 'bg-blue-100 text-blue-700', text: 'Layanan' },
        'lainnya': { color: 'bg-gray-100 text-gray-700', text: 'Lainnya' },
    };
    const badge = badges[category] || badges['lainnya'];
    return (
        <span className={`px-2 py-1 rounded-full text-xs font-medium ${badge.color}`}>
            {badge.text}
        </span>
    );
};

const getPriorityBadge = (priority) => {
    const badges = {
        'low': { color: 'bg-green-100 text-green-700', text: 'Rendah' },
        'medium': { color: 'bg-yellow-100 text-yellow-700', text: 'Sedang' },
        'high': { color: 'bg-red-100 text-red-700', text: 'Tinggi' },
    };
    const badge = badges[priority] || badges['medium'];
    return (
        <span className={`px-2 py-1 rounded-full text-xs font-medium ${badge.color}`}>
            {badge.text}
        </span>
    );
};


function ComplaintsPage() {
    const [filters, setFilters] = useState(initialFilters);
    const [query, setQuery] = useState('');
    const [revision, setRevision] = useState(0);
    const [drag, setDrag] = useState(null);
    const [summary, setSummary] = useState(null);
    const [error, setError] = useState(null);
    const [success, setSuccess] = useState(null);
    const refresh = () => setRevision(value => value + 1);

    useEffect(() => {
        let current = true;
        apiClient.get('/complaints/sla-live')
            .then(({ data }) => { if (current) setSummary(data.data?.summary); })
            .catch(() => { if (current) setSummary(null); });
        return () => { current = false; };
    }, [revision]);

    useEffect(() => {
        const timer = setTimeout(() => setFilters(old => old.search === query.trim() ? old : { ...old, search: query.trim() }), 350);
        return () => clearTimeout(timer);
    }, [query]);

    useEffect(() => {
        if (!success) return;
        const timer = setTimeout(() => setSuccess(null), 3500);
        return () => clearTimeout(timer);
    }, [success]);

    const move = async (ticket, status) => {
        if (submitting || status === ticket.status) return;
        setSubmitting(true);
        setError(null);
        setSuccess(null);
        try {
            await apiClient.put('/complaints/' + ticket.id, { status });
            setSuccess((ticket.ticket_number || '#' + ticket.id) + ' dipindahkan ke ' + lanes.find(l => l.key === status).label);
            refresh();
        } catch (err) {
            setError(err.response?.status === 403 ? 'Anda tidak memiliki izin mengubah status.' : 'Tiket gagal dipindahkan. Periksa kembali statusnya.');
            refresh();
        } finally {
            setSubmitting(false);
        }
    };
    const [selectedComplaint, setSelectedComplaint] = useState(null);
    const [showModal, setShowModal] = useState(false);
    const [responseForm, setResponseForm] = useState({
        status: '',
        admin_response: '',
        priority: '',
    });
    const [submitting, setSubmitting] = useState(false);
    const [generatingAiDraft, setGeneratingAiDraft] = useState(false);
    const [aiDraftMeta, setAiDraftMeta] = useState(null);

    const openModal = (complaint) => {
        setSelectedComplaint(complaint);
        setResponseForm({
            status: complaint.status,
            admin_response: complaint.admin_response || '',
            priority: complaint.priority,
        });
        setShowModal(true);
    };

    const closeModal = () => {
        setShowModal(false);
        setSelectedComplaint(null);
        setResponseForm({ status: '', admin_response: '', priority: '' });
        setAiDraftMeta(null);
    };

    const handleGenerateAiDraft = async () => {
        if (!selectedComplaint) return;
        setGeneratingAiDraft(true);
        setAiDraftMeta(null);
        try {
            const res = await apiClient.post(`/complaints/${selectedComplaint.id}/ai-draft`);
            const draft = res.data?.data;
            if (draft) {
                setResponseForm((prev) => ({
                    ...prev,
                    priority: draft.priority || prev.priority,
                    admin_response: draft.draft_reply || prev.admin_response,
                }));
                setAiDraftMeta(draft);
            }
        } catch (err) {
            setError('Gagal membuat draf balasan AI');
            console.error(err);
        } finally {
            setGeneratingAiDraft(false);
        }
    };

    const handleUpdate = async (e) => {
        e.preventDefault();
        setSubmitting(true);
        
        try {
            await apiClient.put(`/complaints/${selectedComplaint.id}`, responseForm);
            setSuccess('Aduan berhasil diperbarui');
            closeModal();
            refresh();
        } catch (err) {
            setError('Gagal memperbarui aduan');
            console.error(err);
        } finally {
            setSubmitting(false);
        }
    };

    const formatDate = (date) => {
        if (!date) return '-';
        return new Date(date).toLocaleDateString('id-ID', {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
    };

    const visible = lanes.filter(l => (!filters.status || filters.status === l.key)
        && (!filters.sla || ['pending', 'in_progress'].includes(l.key)));
    const widths = { 1: 'grid-cols-1 max-w-lg', 2: 'grid-cols-2 min-w-[35rem] max-w-4xl', 4: 'grid-cols-4 min-w-[70rem]' };
    return (
        <div className="min-w-0 space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="flex items-center gap-3 text-2xl font-bold text-slate-900 md:text-3xl">
                        <MessageSquare className="text-pink-500" />Aduan Pelanggan
                    </h1>
                    <p className="mt-1 text-sm text-slate-500">Klik kartu untuk menanggapi. Seret antar kolom atau pilih Pindah untuk mengubah status.</p>
                </div>
                <button onClick={refresh} className={fieldStyle + ' flex items-center gap-2 shadow-sm hover:bg-blue-50'}>
                    <RefreshCw size={16} /> Perbarui
                </button>
            </div>
            {error && <Alert type="error" title="Aduan" message={error} onClose={() => setError(null)} />}
            {success && <div role="status" className="fixed bottom-5 left-1/2 z-50 -translate-x-1/2 rounded-xl bg-slate-900 px-4 py-3 text-sm text-white shadow-lg">{success}</div>}
            <div className="rounded-2xl border border-slate-200 bg-white p-3 shadow-sm">
                <div className="flex flex-wrap items-center gap-2">
                    <label className="relative min-w-52 flex-1">
                        <Search size={17} className="absolute left-3 top-3 text-slate-400" />
                        <input type="search" aria-label="Cari tiket" placeholder="Cari tiket, pelanggan, atau isi aduan" value={query}
                            onChange={e => setQuery(e.target.value)} className={fieldStyle + ' w-full !pl-9'} />
                    </label>
                    {[
                        ['status', 'Semua status', Object.fromEntries(lanes.map(l => [l.key, l.label]))],
                        ['priority', 'Semua prioritas', priorities],
                        ['category', 'Semua kategori', categories],
                    ].map(([key, label, options]) => (
                        <select key={key} aria-label={label} className={fieldStyle + ' grow sm:grow-0'} value={filters[key]}
                            onChange={e => setFilters({ ...filters, [key]: e.target.value, sla: key === 'status' ? '' : filters.sla })}>
                            <option value="">{label}</option>
                            {Object.entries(options).map(([value, text]) => <option key={value} value={value}>{text}</option>)}
                        </select>
                    ))}
                    {Object.values(filters).some(Boolean) && (
                        <button onClick={() => { setQuery(''); setFilters(initialFilters); }} className="px-2 text-sm font-semibold text-blue-700">Reset</button>
                    )}
                </div>
                {summary && (
                    <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3">
                        <span className="pr-1 text-xs font-semibold text-slate-500">SLA semua aduan</span>
                        {slaFilters.map(([key, label, metric, color]) => (
                            <button key={key} aria-pressed={filters.sla === key}
                                onClick={() => setFilters({ ...filters, status: '', sla: filters.sla === key ? '' : key })}
                                className={'rounded-full border px-3 py-1 text-xs font-medium transition ' + color +
                                    (filters.sla === key ? ' border-blue-400 bg-blue-50 ring-1 ring-blue-300' : ' border-slate-200 hover:bg-slate-50')}>
                                {label} <strong className="ml-1">{summary[metric]}</strong>
                            </button>
                        ))}
                        {summary.generated_at && <span className="ml-auto text-xs text-slate-500">{shortDate(summary.generated_at)} WIB</span>}
                    </div>
                )}
            </div>
            <div className="max-w-full snap-x overflow-x-auto pb-3">
                <div className={'grid gap-4 ' + widths[visible.length]}>
                    {visible.map(lane => (
                        <ComplaintLane key={lane.key + JSON.stringify(filters)} lane={lane} revision={revision}
                            filters={filters} drag={drag} setDrag={setDrag} move={move} busy={submitting} open={openModal} />
                    ))}
                </div>
            </div>

            {/* Detail Modal */}
            {showModal && selectedComplaint && (
                <div className="fixed inset-0 z-50 overflow-y-auto">
                    <div className="flex items-center justify-center min-h-screen px-4 pt-4 pb-20 text-center sm:p-0">
                        <div className="fixed inset-0 bg-gray-900/50 transition-opacity" onClick={closeModal}></div>
                        
                        <div className="relative bg-white rounded-2xl shadow-2xl max-w-2xl w-full mx-auto overflow-hidden">
                            {/* Modal Header */}
                            <div className="bg-gradient-to-r from-pink-500 to-rose-500 px-6 py-4 text-white">
                                <div className="flex items-center justify-between">
                                    <h3 className="text-lg font-bold">Detail Aduan</h3>
                                    <button onClick={closeModal} className="p-1 hover:bg-white/20 rounded-lg transition">
                                        <X size={20} />
                                    </button>
                                </div>
                            </div>

                            {/* Modal Body */}
                            <div className="p-6 max-h-[70vh] overflow-y-auto">
                                {/* Customer Info */}
                                <div className="bg-gray-50 rounded-xl p-4 mb-6">
                                    <h4 className="text-sm font-medium text-gray-500 mb-3">Informasi Pelanggan</h4>
                                    <div className="grid grid-cols-2 gap-4">
                                        <div className="flex items-center gap-2">
                                            <User size={16} className="text-gray-400" />
                                            <span className="text-sm text-gray-900">{selectedComplaint.customer?.name || '-'}</span>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <Phone size={16} className="text-gray-400" />
                                            <span className="text-sm text-gray-900">{selectedComplaint.customer?.phone || '-'}</span>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <Wifi size={16} className="text-gray-400" />
                                            <span className="text-sm text-gray-900">{selectedComplaint.customer?.pppoe_username || '-'}</span>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <Calendar size={16} className="text-gray-400" />
                                            <span className="text-sm text-gray-900">{formatDate(selectedComplaint.created_at)}</span>
                                        </div>
                                    </div>
                                </div>

                                {/* Complaint Content */}
                                <div className="mb-6">
                                    <div className="flex items-center gap-2 mb-3">
                                        {getStatusBadge(selectedComplaint.status)}
                                        {getCategoryBadge(selectedComplaint.category)}
                                        {getPriorityBadge(selectedComplaint.priority)}
                                    </div>
                                    <h4 className="text-lg font-semibold text-gray-900 mb-2">{selectedComplaint.subject}</h4>
                                    <p className="text-gray-600 whitespace-pre-wrap">{selectedComplaint.message}</p>
                                </div>

                                {/* Response Form */}
                                <form onSubmit={handleUpdate} className="space-y-4 border-t border-gray-100 pt-6">
                                    <h4 className="font-medium text-gray-900">Tanggapi Aduan</h4>
                                    
                                    <div className="grid grid-cols-2 gap-4">
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-1">Status</label>
                                            <select
                                                value={responseForm.status}
                                                onChange={(e) => setResponseForm(prev => ({ ...prev, status: e.target.value }))}
                                                className="w-full px-3 py-2 border border-gray-200 rounded-lg focus:ring-2 focus:ring-pink-500"
                                            >
                                                <option value="pending">Menunggu</option>
                                                <option value="in_progress">Diproses</option>
                                                <option value="resolved">Selesai</option>
                                                <option value="closed">Ditutup</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-1">Prioritas</label>
                                            <select
                                                value={responseForm.priority}
                                                onChange={(e) => setResponseForm(prev => ({ ...prev, priority: e.target.value }))}
                                                className="w-full px-3 py-2 border border-gray-200 rounded-lg focus:ring-2 focus:ring-pink-500"
                                            >
                                                <option value="low">Rendah</option>
                                                <option value="medium">Sedang</option>
                                                <option value="high">Tinggi</option>
                                            </select>
                                        </div>
                                    </div>

                                    <div>
                                        <div className="flex items-center justify-between mb-1">
                                            <label className="block text-sm font-medium text-gray-700">Balasan untuk Pelanggan</label>
                                            <button
                                                type="button"
                                                onClick={handleGenerateAiDraft}
                                                disabled={generatingAiDraft}
                                                className="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-indigo-50 text-indigo-700 hover:bg-indigo-100 text-xs font-semibold transition disabled:opacity-50"
                                            >
                                                <Sparkles size={14} />
                                                {generatingAiDraft ? 'Menyusun Draf...' : 'Buat Draf Balasan AI'}
                                            </button>
                                        </div>
                                        {aiDraftMeta && (
                                            <div className="mb-2 px-3 py-2 rounded-lg bg-indigo-50/70 border border-indigo-200 text-xs text-indigo-900">
                                                <span className="font-semibold">Klasifikasi AI:</span> {aiDraftMeta.topic} • Prioritas {aiDraftMeta.priority?.toUpperCase()} — {aiDraftMeta.summary}
                                            </div>
                                        )}
                                        <textarea
                                            value={responseForm.admin_response}
                                            onChange={(e) => setResponseForm(prev => ({ ...prev, admin_response: e.target.value }))}
                                            rows={4}
                                            placeholder="Tulis balasan untuk pelanggan..."
                                            className="w-full px-3 py-2 border border-gray-200 rounded-lg focus:ring-2 focus:ring-pink-500"
                                        />
                                    </div>

                                    <div className="flex justify-end gap-3">
                                        <button
                                            type="button"
                                            onClick={closeModal}
                                            className="px-4 py-2 border border-gray-200 rounded-lg hover:bg-gray-50 transition"
                                        >
                                            Batal
                                        </button>
                                        <button
                                            type="submit"
                                            disabled={submitting}
                                            className="flex items-center gap-2 px-4 py-2 bg-pink-500 hover:bg-pink-600 text-white rounded-lg transition disabled:opacity-50"
                                        >
                                            {submitting ? (
                                                <>
                                                    <div className="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin"></div>
                                                    <span>Menyimpan...</span>
                                                </>
                                            ) : (
                                                <>
                                                    <Send size={16} />
                                                    <span>Simpan</span>
                                                </>
                                            )}
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

export default ComplaintsPage;
