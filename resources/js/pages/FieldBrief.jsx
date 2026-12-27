import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { RefreshCw } from 'lucide-react';
import FieldMap from './FieldMap';
import api from '../services/api';

const time = value => value && new Date(value).toLocaleString('id-ID', {
    timeZone: 'Asia/Jakarta', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
});

export default function FieldBrief() {
    const [data, setData] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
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
                        ['ODP prioritas', data.warning ? '—' : data.priorities.length, '#peta-prioritas'],
                        ['Aduan terbuka', data.tickets.open, '/aduan'],
                        ['Lewat batas SLA', data.tickets.late, '/aduan'],
                        ['Belum ditugaskan', data.tickets.unassigned, '/aduan'],
                    ].map(([label, count, to]) => <Link to={to} key={label} className="flex flex-wrap items-center justify-between gap-1 rounded-xl border bg-white px-4 py-2 hover:border-indigo-400">
                        <p className="text-xs text-slate-600">{label}</p>
                        <p className="mt-1 text-2xl font-bold">{count}</p>
                    </Link>)}
                </div>
                {data.advice && <div className="rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-indigo-950">
                    <h3 className="mb-1 font-bold">Saran AI untuk ditinjau admin</h3><p>{data.advice}</p>
                </div>}
                <FieldMap data={data} />
                <p className="text-xs text-slate-600">ODP diprioritaskan jika minimal dua pelanggan dan 60% koneksi offline, atau ada minimal dua aduan terbuka. Periksa jalur bersama lebih dahulu.</p>
                <p className="text-xs text-slate-600">WhatsApp staf · Ketik <strong>/ai prioritas</strong> untuk ringkasan. Semua tindakan ke pelanggan dan jaringan memerlukan keputusan admin.</p>
            </>}
        </section>
    );
}
