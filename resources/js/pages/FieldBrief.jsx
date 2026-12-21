import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, CloudSun, RefreshCw, MapPin } from 'lucide-react';
import api from '../services/api';

const time = value => value && new Date(value).toLocaleString('id-ID', {
    timeZone: 'Asia/Jakarta', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
});

export default function FieldBrief() {
    const [data, setData] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [district, setDistrict] = useState('');
    const load = useCallback(async () => {
        setBusy(true);
        try {
            const response = await api.get('/monitoring/field-brief');
            setData(response.data);
            setError('');
        } catch (e) {
            setData(null);
            setError(e.response?.status === 403 ? 'Akses monitoring dan aduan diperlukan.' : 'Data lapangan gagal dimuat. Coba lagi.');
        } finally {
            setBusy(false);
        }
    }, []);
    useEffect(() => {
        load();
        const timer = setInterval(load, 300000);
        return () => clearInterval(timer);
    }, [load]);

    const areas = data?.weather?.areas || [];
    const districts = [...new Set(areas.map(a => a.district))].sort();
    const rows = areas.filter(a => !district || a.district === district);
    const risk = a => a.forecast.some(slot => slot.attention);

    return (
        <section className="space-y-4 text-sm text-slate-800">
            <header className="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-slate-900 p-5 text-white">
                <div>
                    <h2 className="text-lg font-bold">Prioritas lapangan</h2>
                    <p className="mt-1 text-xs text-slate-300">Pemantauan internal · Pemeriksaan ODP {data?.checked_at ? time(data.checked_at) + ' WIB' : 'belum tersedia'}</p>
                </div>
                <button onClick={load} disabled={busy} className="flex items-center gap-2 rounded-lg bg-white/10 px-3 py-2 hover:bg-white/20">
                    <RefreshCw size={15} className={busy ? 'animate-spin' : ''} /> {busy ? 'Memuat…' : 'Perbarui'}
                </button>
            </header>
            {error && <p role="alert" className="rounded-xl bg-red-50 p-4 text-red-800">{error}</p>}
            {data && <>
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    {[
                        ['ODP prioritas', data.warning ? '—' : data.priorities.length, '/monitoring-maps'],
                        ['Aduan terbuka', data.tickets.open, '/aduan'],
                        ['Lewat batas SLA', data.tickets.late, '/aduan'],
                        ['Belum ditugaskan', data.tickets.unassigned, '/aduan'],
                    ].map(([label, count, to]) => <Link to={to} key={label} className="rounded-xl border bg-white p-4 hover:border-indigo-400">
                        <p className="text-xs text-slate-600">{label}</p>
                        <p className="mt-1 text-2xl font-bold">{count}</p>
                    </Link>)}
                </div>
                {data.advice && <div className="rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-indigo-950">
                    <h3 className="mb-1 font-bold">Saran AI untuk ditinjau admin</h3><p>{data.advice}</p>
                </div>}
                <div className="rounded-2xl border bg-white p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h3 className="font-bold">Urutan pemeriksaan teknisi</h3>
                        <Link className="flex items-center gap-1 font-semibold text-indigo-700" to="/monitoring-maps"><MapPin size={16} /> Buka peta</Link>
                    </div>
                    <p className="mt-1 text-xs text-slate-500">Minimal 2 pelanggan offline dan 60% dari ODP, atau minimal 2 aduan terbuka pada ODP yang sama. Periksa jalur bersama lebih dahulu.</p>
                    {data.warning ? <div role="alert" className="mt-4 flex gap-2 rounded-lg bg-amber-50 p-3 text-amber-900"><AlertTriangle className="shrink-0" size={18} />{data.warning}</div>
                        : !data.priorities.length && <p className="mt-4">Belum ada ODP yang memenuhi ambang prioritas.</p>}
                    <ol className="mt-3 divide-y">
                        {data.priorities.map((p, i) => <li key={i} className="flex gap-3 py-3">
                            <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-indigo-100 font-bold text-indigo-800">{i + 1}</span>
                            <div>
                                <strong>{p.name}</strong> <span className="text-slate-500">{p.area}</span>
                                <p className="my-1 text-xs font-semibold text-amber-800">{p.offline}/{p.total} offline · {p.reports} aduan terbuka {p.shared && '· PON bersama'}</p>
                                <p>{p.action}</p>
                            </div>
                        </li>)}
                    </ol>
                </div>
                <div className="rounded-2xl border bg-white p-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h3 className="flex items-center gap-2 font-bold"><CloudSun size={19} /> Prakiraan 12 jam · WIB</h3>
                        <select aria-label="Filter kecamatan" className="rounded-lg border-gray-300 text-sm" value={district} onChange={e => setDistrict(e.target.value)}>
                            <option value="">Semua kecamatan ({districts.length})</option>
                            {districts.map(d => <option key={d}>{d}</option>)}
                        </select>
                    </div>
                    <p className="mt-2 text-xs text-slate-600">Sumber <a className="underline" href="https://www.bmkg.go.id/data/prakiraan-cuaca">BMKG</a> · Untuk perencanaan kunjungan. Penyebab gangguan perlu diverifikasi terpisah.</p>
                    {data.weather.unmatched > 0 && <p className="mt-2 text-xs text-amber-800">{data.weather.unmatched} titik belum cocok. Periksa nama desa dan kecamatan pada data pelanggan dan ODP.</p>}
                    {!rows.length && <p className="mt-4">Belum ada desa yang cocok dengan titik peta.</p>}
                    <div className="mt-3 grid gap-3 lg:grid-cols-2">
                        {rows.sort((a,b) => Number(risk(b)) - Number(risk(a))).map(a => <article key={a.code} className="rounded-xl border p-3">
                            <h4 className="font-semibold">{a.village}, {a.district}</h4>
                            <p className="mb-2 text-xs text-slate-500">{a.odps} ODP · {a.customers} pelanggan di peta {a.fetched_at && '· Diambil ' + time(a.fetched_at)}</p>
                            {!a.forecast.length && <p className="text-slate-500">Prakiraan belum tersedia.</p>}
                            {a.forecast.map(s => <div key={s.time} className={'flex justify-between gap-2 py-1 ' + (s.attention ? 'font-bold text-amber-800' : '')}>
                                <span>{s.time}</span><span>{s.description}</span>
                            </div>)}
                        </article>)}
                    </div>
                </div>
                <p className="text-xs text-slate-600">WhatsApp staf · Ketik <strong>/ai prioritas</strong> untuk ringkasan. Semua tindakan ke pelanggan dan jaringan memerlukan keputusan admin.</p>
            </>}
        </section>
    );
}
