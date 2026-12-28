import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    Activity, AlertTriangle, CheckCircle, ChevronDown, ChevronLeft, ChevronRight,
    Clock, Layers, MapPin, RefreshCw, Search, ShieldAlert
} from 'lucide-react';
import apiClient from '../services/api';

const statuses = {
    open: ['Baru', 'bg-orange-100 text-orange-900'],
    acknowledged: ['Diterima', 'bg-blue-100 text-blue-800'],
    escalated: ['Dieskalasi', 'bg-violet-100 text-violet-800'],
    mitigated: ['Dimitigasi', 'bg-cyan-100 text-cyan-900'],
    resolved: ['Pulih', 'bg-emerald-100 text-emerald-800'],
};
const levels = {
    critical: ['Kritis', 'text-red-700'],
    high: ['Tinggi', 'text-orange-700'],
    medium: ['Sedang', 'text-amber-700'],
    low: ['Rendah', 'text-slate-600'],
};
const scopes = [
    ['all', 'Semua', Layers, 'bg-slate-100 text-slate-700'],
    ['active', 'Masih aktif', Activity, 'bg-blue-50 text-blue-700'],
    ['critical', 'Kritis aktif', AlertTriangle, 'bg-red-50 text-red-700'],
    ['resolved', 'Sudah pulih', CheckCircle, 'bg-emerald-50 text-emerald-700'],
];
const actions = {
    acknowledge: ['Terima laporan', ['open']],
    escalate: ['Eskalasi', ['open', 'acknowledged']],
    mitigate: ['Tandai dimitigasi', ['open', 'acknowledged', 'escalated']],
    resolve: ['Tandai pulih', ['open', 'acknowledged', 'escalated', 'mitigated']],
};
const initial = { scope: 'all', search: '', severity: '', page: 1 };
const row = 'grid-cols-2 items-center gap-3 px-4 lg:grid-cols-[minmax(0,2.3fr)_1fr_0.85fr_1.15fr_1fr_1.1fr_1.5rem]';
const control = 'rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-800 hover:border-blue-400 disabled:opacity-50';
const dateFormat = new Intl.DateTimeFormat('id-ID', {
    day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Jakarta',
});
const date = value => value && Number.isFinite(Date.parse(value)) ? dateFormat.format(new Date(value)) : 'Belum tercatat';

function duration(minutes) {
    if (minutes == null || !Number.isFinite(Number(minutes)) || minutes < 0) return 'Belum tercatat';
    if (minutes < 1) return '< 1 menit';
    const days = Math.floor(minutes / 1440);
    const hours = Math.floor(minutes / 60) % 24;
    const mins = Math.floor(minutes) % 60;
    return [days && days + ' hari', hours && hours + ' jam', mins && mins + ' menit'].filter(Boolean).join(' ');
}

function IncidentRow({ item, now, refresh }) {
    const [expanded, setExpanded] = useState(false);
    const [type, setType] = useState('');
    const [note, setNote] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const meta = item.meta || {};
    const resolved = item.status === 'resolved';
    const [status, tone] = statuses[item.status] || [item.status, 'bg-slate-100'];
    const [level, color] = levels[item.severity] || [item.severity, 'text-slate-700'];
    const odps = (item.odps || []).map(odp => odp.nama).filter(Boolean).join(', ');
    const location = meta.affected_area || (odps && !item.title.includes(odps) ? odps : '');
    const elapsed = end => (end - Date.parse(item.started_at)) / 60000;
    const recovery = meta.mttr_minutes ?? elapsed(Date.parse(item.resolved_at));
    const response = meta.mtta_minutes ?? elapsed(Date.parse(meta.acknowledged_at));
    const details = [
        ['ODP', odps], ['Wilayah', meta.affected_area],
        ['Sumber', item.detected_by === 'auto' ? 'Deteksi otomatis' : item.creator?.name || 'Laporan manual'],
        ['Pelanggan di ODP', meta.customer_count],
        ['Mulai', date(item.started_at)], ['Waktu respons', duration(response)],
        ['Diterima', meta.acknowledged_at && date(meta.acknowledged_at)],
        ['Dieskalasi', meta.escalated_at && date(meta.escalated_at)],
        ['Dimitigasi', meta.mitigated_at && date(meta.mitigated_at)],
        ['Pulih', resolved && date(item.resolved_at)],
        ['Keterangan', meta.message !== item.title && meta.message],
        ['Catatan pemulihan', meta.resolve_reason], ['Penyebab', meta.postmortem?.root_cause],
        ['Dampak', meta.postmortem?.impact], ['Pencegahan', meta.postmortem?.prevention],
    ].filter(([, value]) => value || value === 0);

    const submit = async event => {
        event.preventDefault();
        if (!type || saving) return;
        setSaving(true);
        setError('');
        try {
            await apiClient.post('/network-incidents/' + item.id + '/' + type,
                type === 'resolve' ? { reason: note.trim() } : { note: note.trim() });
            setType('');
            setExpanded(false);
            refresh('Status ' + item.title + ' berhasil diperbarui.');
        } catch (err) {
            setError(err.response?.status === 403 ? 'Anda tidak memiliki izin mengubah status.'
                : 'Status gagal diperbarui. Perbarui daftar dan periksa kembali.');
        } finally {
            setSaving(false);
        }
    };

    return (
        <article className={'border-l-4 ' + (!resolved && item.severity === 'critical' ? 'border-l-red-500' : 'border-l-transparent')}>
            <div className={row + ' relative grid w-full py-4 text-left text-sm text-slate-700 hover:bg-blue-50/60 ' + (expanded ? 'bg-blue-50/60' : '')}>
                <span className="col-span-2 min-w-0 pr-6 lg:col-span-1 lg:pr-0">
                    <Link to={'/monitoring-maps?incident=' + item.id}
                        className="flex items-start gap-2 break-words text-base font-bold text-blue-800 after:absolute after:inset-0 hover:underline">
                        <MapPin className="mt-1 shrink-0" size={16} />{item.title}
                    </Link>
                    {location && <span className="mt-1 block truncate text-slate-600">{location}</span>}
                </span>
                <span className={'inline-flex w-fit items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ' + tone}>
                    {resolved ? <CheckCircle size={14} /> : <Activity size={14} />}{status}
                </span>
                <span className={'inline-flex items-center gap-2 font-semibold ' + color}>
                    <span className="h-2 w-2 rounded-full bg-current" />{level}
                </span>
                <span className="tabular-nums"><span className="block text-xs text-slate-500 lg:hidden">Mulai (WIB)</span>{date(item.started_at)}</span>
                <span className="tabular-nums"><span className="block text-xs text-slate-500 lg:hidden">Durasi</span>
                    {duration(resolved ? recovery : elapsed(now))}
                </span>
                <span className="tabular-nums">
                    <span className="block text-xs text-slate-500 lg:hidden">Pulih (WIB)</span>
                    {resolved ? date(item.resolved_at) : <span className="inline-flex items-center gap-1 text-blue-700"><Clock size={14} />Berlangsung</span>}
                </span>
                <button type="button" aria-expanded={expanded} aria-label={'Detail dan tindakan ' + item.title}
                    className="relative z-10 flex w-10 items-center justify-center justify-self-end rounded-lg bg-slate-100 hover:bg-slate-200"
                    onClick={() => setExpanded(!expanded)}>
                    <ChevronDown size={18} className={'transition ' + (expanded ? 'rotate-180' : '')} />
                </button>
            </div>
            {expanded && (
                <div className="space-y-4 bg-slate-50 px-5 py-4 text-sm">
                    <dl className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {details.map(([label, value]) => (
                            <div key={label}><dt className="text-slate-600">{label}</dt>
                                <dd className="mt-1 whitespace-pre-wrap break-words font-semibold text-slate-900">{value}</dd>
                            </div>
                        ))}
                    </dl>
                    {!resolved && !type && (
                        <div className="flex flex-wrap gap-2">
                            {Object.entries(actions).filter(([, [, allowed]]) => allowed.includes(item.status)).map(([key, [label]]) => (
                                <button key={key} className={control} onClick={() => {
                                    setType(key);
                                    setNote(key === 'resolve' ? 'Gangguan sudah pulih.' : '');
                                    setError('');
                                }}>{label}</button>
                            ))}
                        </div>
                    )}
                    {type && !resolved && (
                        <form onSubmit={submit} className="space-y-3 border-t border-slate-200 pt-3">
                            <label className="block font-semibold text-slate-900">
                                {type === 'resolve' ? 'Catatan pemulihan' : 'Catatan tindakan'}
                                <textarea value={note} disabled={saving} maxLength={type === 'resolve' ? 500 : 1000}
                                    onChange={e => setNote(e.target.value)} className={control + ' mt-2 block w-full'} />
                            </label>
                            {type === 'resolve' && <p>Status pemulihan akan dipublikasikan sesuai pengaturan sistem.</p>}
                            {error && <p role="alert" className="text-red-700">{error}</p>}
                            <div className="flex gap-2">
                                <button disabled={saving} className="rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white disabled:opacity-50">
                                    {saving ? 'Menyimpan…' : actions[type][0]}
                                </button>
                                <button type="button" className={control} disabled={saving} onClick={() => setType('')}>Batal</button>
                            </div>
                        </form>
                    )}
                </div>
            )}
        </article>
    );
}

export default function IncidentCommandPage() {
    const [filters, setFilters] = useState(initial);
    const [search, setSearch] = useState('');
    const [result, setResult] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [version, setVersion] = useState(0);
    const [now, setNow] = useState(Date.now);
    const refresh = message => {
        setNotice(message);
        setVersion(n => n + 1);
    };

    useEffect(() => {
        const interval = setInterval(() => setNow(Date.now()), 60000);
        return () => clearInterval(interval);
    }, []);

    useEffect(() => {
        const timer = setTimeout(() => setFilters(old => old.search === search.trim()
            ? old : { ...old, search: search.trim(), page: 1 }), 350);
        return () => clearTimeout(timer);
    }, [search]);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        setError('');
        apiClient.get('/network-incidents', { params: { ...filters, per_page: 15 }, signal: controller.signal })
            .then(({ data }) => {
                if (controller.signal.aborted) return;
                if (filters.page > data.data.last_page) {
                    setFilters(old => ({ ...old, page: data.data.last_page }));
                    return;
                }
                setResult(data);
                setNow(Date.now());
            })
            .catch(() => {
                if (!controller.signal.aborted) setError('Data gangguan gagal dimuat. Pilih Perbarui untuk mencoba lagi.');
            })
            .finally(() => { if (!controller.signal.aborted) setLoading(false); });
        return () => controller.abort();
    }, [filters, version]);

    const page = result?.data;
    const reset = () => { setSearch(''); setFilters(initial); };
    return (
        <div className="space-y-5">
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="flex items-center gap-3 text-2xl font-bold text-slate-950 md:text-3xl">
                        <ShieldAlert className="shrink-0 text-blue-600" /> Gangguan Jaringan
                    </h1>
                    <p className="mt-1 text-sm text-slate-600">Klik gangguan untuk melihat peta ODP dan pelanggan. Pilih panah untuk detail dan tindakan.</p>
                </div>
                <button className={control + ' inline-flex items-center gap-2'} disabled={loading} onClick={() => refresh('')}>
                    <RefreshCw size={16} className={loading ? 'animate-spin' : ''} /> Perbarui
                </button>
            </header>
            {notice && <div role="status" className="rounded-xl bg-emerald-50 p-3 text-emerald-800">{notice}</div>}
            <nav aria-label="Kelompok gangguan" className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {scopes.map(([key, label, Icon, tone]) => (
                    <button key={key} aria-pressed={filters.scope === key}
                        onClick={() => setFilters({ ...filters, scope: key, page: 1 })}
                        className={'flex flex-wrap items-center gap-2 rounded-xl border bg-white p-3 text-left shadow-sm transition sm:gap-3 sm:p-4 ' +
                            (filters.scope === key ? 'border-blue-500 ring-2 ring-blue-500' : 'border-slate-200 hover:border-blue-400')}>
                        <span className={'rounded-lg p-2 ' + tone}><Icon size={20} /></span>
                        <span className="text-sm font-semibold text-slate-700">{label}</span>
                        <strong className="ml-auto text-2xl tabular-nums text-slate-950">{error ? '–' : result?.summary?.[key === 'all' ? 'total' : key] ?? '–'}</strong>
                    </button>
                ))}
            </nav>
            <section aria-label="Daftar gangguan" aria-busy={loading} className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div className="flex flex-wrap items-center gap-3 p-4">
                    <label className="relative min-w-0 flex-auto sm:max-w-md">
                        <Search size={17} className="absolute left-3 top-3 text-slate-500" />
                        <input type="search" aria-label="Cari gangguan" placeholder="Cari gangguan, ODP, atau wilayah"
                            maxLength={120} value={search} onChange={e => setSearch(e.target.value)} className={control + ' w-full !pl-9'} />
                    </label>
                    <select aria-label="Tingkat gangguan" value={filters.severity} className={control}
                        onChange={e => setFilters({ ...filters, severity: e.target.value, scope: 'all', page: 1 })}>
                        <option value="">Semua tingkat</option>
                        {Object.entries(levels).map(([key, [label]]) => <option key={key} value={key}>{label}</option>)}
                    </select>
                    {(search || filters.scope !== 'all' || filters.severity) && (
                        <button className="text-sm font-semibold text-blue-700" onClick={reset}>Hapus filter</button>
                    )}
                    <span className="ml-auto text-xs text-slate-500">Semua waktu dalam WIB</span>
                </div>
                <div className={row + ' hidden border-y border-slate-200 bg-slate-50 py-3 text-sm font-semibold text-slate-600 lg:grid'}>
                    <span>Gangguan / ODP</span><span>Status</span><span>Tingkat</span>
                    <span>Mulai</span><span>Durasi</span><span>Pulih</span>
                </div>
                {error ? <p role="alert" className="p-6 text-center text-red-700">{error}</p>
                    : loading ? <p role="status" className="p-8 text-center text-slate-600">Memuat gangguan…</p>
                    : !page?.total ? <p className="border-t p-8 text-center text-slate-600">Tidak ada gangguan yang sesuai.</p>
                    : <>
                        <div className="divide-y divide-slate-200">
                            {page.data.map(item => <IncidentRow key={item.id} item={item} now={now} refresh={refresh} />)}
                        </div>
                        <footer className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 p-4 text-sm text-slate-600">
                            <span>{page.from}–{page.to} dari {page.total} gangguan</span>
                            <div className="flex items-center gap-3">
                                <button aria-label="Sebelumnya" disabled={filters.page <= 1} className={control}
                                    onClick={() => setFilters({ ...filters, page: filters.page - 1 })}><ChevronLeft size={16} /></button>
                                {filters.page} / {page.last_page}
                                <button aria-label="Berikutnya" disabled={filters.page >= page.last_page} className={control}
                                    onClick={() => setFilters({ ...filters, page: filters.page + 1 })}><ChevronRight size={16} /></button>
                            </div>
                        </footer>
                    </>}
            </section>
        </div>
    );
}
