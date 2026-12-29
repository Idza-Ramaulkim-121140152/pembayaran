import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { Network, MapPin, LocateFixed, RefreshCw } from 'lucide-react';
import apiClient from '../../services/api';
import { coordinates, network, trace } from './network';
import TopologyMap from './TopologyMap';

const button = 'inline-flex items-center justify-center gap-2 rounded-xl border px-3 py-2 text-sm font-semibold disabled:opacity-50';
const primary = button + ' bg-blue-700 text-white';
const field = 'w-full rounded-xl border bg-white px-3 py-2 text-sm';
const panel = 'rounded-2xl border border-slate-200 bg-white p-4 space-y-3';

export default function TopologyPage({ section = 'map', can, children }) {
    const [params] = useSearchParams();
    const point = params.get('point');
    const query = point ? '?point=' + encodeURIComponent(point) : '';
    const tabs = [
        ['map','Peta & GPS','/topologi' + query,can('odp.view') || can('odp.mapping.view')],
        ['diagram','Jalur distribusi','/jalur-distribusi' + query,can('odp.mapping.view')],
        ['odp','ODP & pelanggan',can('odp.view') ? '/odp' : '/odp-mapping',can('odp.view') || can('odp.mapping.view')],
        ['monitor','Monitoring','/super-panel',can('monitoring.view')],
    ];
    const archive = section === 'diagram' && params.has('arsip');
    return <div className="space-y-4 text-slate-900">
        <header className="flex flex-wrap items-center justify-between gap-3">
            <h1 className="flex items-center gap-3 text-2xl font-bold"><Network className="text-blue-600"/>Topologi jaringan</h1>
            <nav className="flex flex-wrap gap-1 rounded-2xl bg-white p-1 shadow-sm">
                {tabs.filter(t => t[3]).map(([id,label,url]) =>
                    <Link key={id} to={url} className={section === id ? primary : button + ' border-transparent hover:bg-blue-50'}>{label}</Link>)}
            </nav>
        </header>
        {archive && <Link className={button} to="/jalur-distribusi">Kembali ke jalur terkini</Link>}
        {section === 'map' || (section === 'diagram' && !archive)
            ? <Workspace diagram={section === 'diagram'} can={can}/> : children}
    </div>;
}

function Workspace({ diagram, can }) {
    const [params, setParams] = useSearchParams();
    const [data, setData] = useState(null);
    const [error, setError] = useState('');
    const [search, setSearch] = useState('');
    const [filter, setFilter] = useState('');
    const [busy, setBusy] = useState(false);
    const [editing, setEditing] = useState(false);
    const [value, setValue] = useState('');
    const [message, setMessage] = useState('');
    const [source, setSource] = useState('');
    const [port, setPort] = useState('');
    const gps = useRef(0);
    const index = useMemo(() => data && network(data), [data]);
    const selected = index?.get(params.get('point'));
    const draft = useMemo(() => {
        const pair = value.trim().split(/(?:\s*,\s*|\s+)/);
        return pair.length === 2 ? coordinates(...pair) : null;
    }, [value]);
    function cancel() {
        gps.current++;
        setEditing(false); setValue(''); setMessage(''); setSource(''); setPort(''); setError('');
    }
    useEffect(() => { cancel(); return () => { gps.current++; }; }, [selected?.key, diagram]);
    async function load() {
        setBusy(true);
        try {
            setError('');
            setData((await apiClient.get('/topology')).data);
        } catch { setError('Data gagal dimuat. Muat ulang untuk melihat perubahan terakhir.'); }
        finally { setBusy(false); }
    }
    useEffect(() => { load(); }, []);
    async function save(action, body) {
        setBusy(true); setError('');
        try {
            await apiClient.put('/topology/' + selected.kind + '/' + selected.row.id + '/' + action, body);
            cancel();
            setMessage('Tersimpan di data induk.');
            await load();
        } catch (e) {
            const result = e.response?.data;
            setError(Object.values(result?.errors || {}).flat()[0] || 'Gagal menyimpan. Periksa data dan hak akses.');
            setBusy(false);
        }
    }
    function pick(pair, note = '') {
        gps.current++;
        setValue(pair.map(n => Number(n).toFixed(7)).join(', '));
        setMessage(note); setError('');
    }
    function locate() {
        if (!navigator.geolocation) return setError('GPS tidak tersedia. Buka melalui HTTPS atau ketuk peta.');
        const request = ++gps.current;
        setMessage('Mencari posisi perangkat…');
        navigator.geolocation.getCurrentPosition(({coords}) => {
            if (request === gps.current) pick([coords.latitude, coords.longitude], 'Akurasi ±' + Math.ceil(coords.accuracy) + ' m. Periksa titik oranye sebelum menyimpan.');
        }, () => {
            if (request === gps.current) setMessage('Posisi tidak ditemukan. Izinkan akses lokasi atau ketuk peta.');
        }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
    }
    if (!data) return <div className={panel}>{error || 'Memuat topologi…'} {error && <button onClick={load}>Coba lagi</button>}</div>;
    const nodes = [...index.values()];
    const points = nodes.filter(p => p.kind !== 'pon');
    const missing = points.filter(p => !p.xy).length;
    const visible = points.filter(p => (!filter || (filter === 'missing' ? !p.xy : filter === 'source'
        ? trace(index,p).issue : p.type === filter)) && p.name.toLowerCase().includes(search.trim().toLowerCase()));
    const upstream = index.get(source);
    const children = selected ? nodes.filter(n => n.parent === selected.key) : [];
    const ports = upstream?.type === 'ODP' ? Array.from({length: Number(upstream.row.total_ports) ||
        Number(upstream.row.rasio_distribusi?.split(':')[1]) || 8}, (_,i) => i + 1) : [];
    const used = new Set(points.filter(p => p !== selected && p.parent === source).map(p => Number(p.port)));
    const select = p => { if (!busy) { cancel(); setParams(p ? {point:p.key} : {}, {replace:true}); } };
    const route = p => {
        const {path,issue} = trace(index,p);
        return <span className="flex flex-wrap items-center gap-1 text-sm">
            {issue && <span className="text-amber-800">{issue} · </span>}
            {path.map((n,i) => <span key={n.key} className={n === p ? 'font-bold text-blue-800' : 'text-slate-600'}>
                {i > 0 && ' → '}{n.name}{n.port && ' (port ' + n.port + ')'}
            </span>)}
        </span>;
    };
    return <>
        <div className="flex flex-wrap items-center gap-2">
            <input aria-label="Cari titik" placeholder="Cari ODP, ODC, OLT atau pelanggan" className={field + ' min-w-0 flex-1 basis-64'} value={search} onChange={e => setSearch(e.target.value)}/>
            <select aria-label="Filter titik" className={field + ' sm:w-auto'} value={filter} onChange={e => setFilter(e.target.value)}>
                <option value="">Semua titik ({points.length})</option>
                <option value="missing">Belum dipetakan ({missing})</option>
                <option value="source">Jalur perlu diperiksa</option>
                {['OLT','ODC','ODP','Pelanggan'].map(t => <option key={t}>{t}</option>)}
            </select>
            <button disabled={busy || editing} className={button + ' bg-white'} onClick={() => {cancel(); load();}}><RefreshCw size={16}/>Muat ulang</button>
            {data.edit.box && can('odp.view') && <Link className={primary} to="/odp?tambah=1">+ Tambah ODP</Link>}
            {diagram && <Link className={button} to="?arsip=1">Arsip diagram lama</Link>}
        </div>
        <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_360px]">
            {diagram ? <div className={panel}>
                <h2 className="font-bold">Jalur dari sumber ke titik tujuan</h2>
                <p className="text-sm text-slate-600">Pilih titik untuk melihat sambungan. Diagram mengikuti data induk.</p>
                <div className="max-h-[65vh] overflow-auto divide-y">
                    {visible.map(p => <button key={p.key} onClick={() => select(p)} className={'block w-full p-3 text-left hover:bg-blue-50 ' + (p === selected ? 'bg-blue-50' : '')}>{route(p)}</button>)}
                    {!visible.length && 'Tidak ada titik yang cocok.'}
                </div>
            </div> : <TopologyMap {...{index,visible,selected,draft}} onPick={editing && !busy ? pick : null} onSelect={select}/>}
            <aside className="min-w-0 space-y-3">
                {error && <p role="alert" className="rounded-xl bg-red-50 p-3 text-red-800">{error}</p>}
                {selected && <div className={panel}>
                    <div className="flex items-center justify-between gap-2"><strong className="break-all">{selected.type} · {selected.name}</strong><button disabled={busy} onClick={() => select(null)} aria-label="Tutup detail">✕</button></div>
                    {route(selected)}
                    <p className="text-sm">{selected.xy?.join(', ') || 'Belum dipetakan'} · {children.length} sambungan langsung</p>
                    {!editing && children.length > 0 && <details key={'children' + selected.key}>
                        <summary className="cursor-pointer text-sm text-blue-700">Lihat sambungan</summary>
                        <div className="max-h-48 overflow-auto">
                            {children.map(n => n.kind === 'pon' ? <p key={n.key}>{n.name} · {points.filter(p => p.parent === n.key).length} titik</p>
                            : <button key={n.key} className="block p-1 text-sm hover:underline" onClick={() => select(n)}>{n.name} {n.port ? '· Port ' + n.port : ''}</button>)}
                        </div>
                    </details>}
                    {diagram ? <Link className={primary} to={'/topologi?point=' + selected.key}><MapPin size={16}/>Buka peta & GPS</Link>
                    : data.edit[selected.kind] && (!editing ? <button className={primary} onClick={() => {cancel(); setEditing(true);}}>Tentukan lokasi</button> :
                        <div className="space-y-2 rounded-xl bg-blue-50 p-3 text-sm">
                            <button disabled={busy} className={button + ' bg-white'} onClick={locate}><LocateFixed size={16}/>Gunakan GPS saya</button>
                            <p>Atau ketuk peta maupun tempel koordinat lintang, bujur.</p>
                            <input className={field} aria-label="Lintang, bujur" placeholder="-5.63, 105.54" value={value} disabled={busy} onChange={e => {gps.current++; setMessage(''); setValue(e.target.value);}}/>
                            {message && <p role="status">{message}</p>}
                            <button className={primary} disabled={!draft || busy} onClick={() => save('position',{latitude:draft[0],longitude:draft[1]})}>Simpan titik</button>
                            <button className={button} disabled={busy} onClick={cancel}>Batal</button>
                        </div>)}
                    {!editing && message && <p className="text-emerald-800" role="status">{message}</p>}
                    {!editing && selected.kind === 'box' && data.edit.box && <details key={selected.key}>
                        <summary className="cursor-pointer font-semibold text-blue-700">Atur sumber jalur</summary>
                        <div className="mt-2 space-y-2">
                            <select className={field} aria-label="Sumber jalur" value={source} onChange={e => {setSource(e.target.value); setPort('');}}>
                                <option value="">Pilih sumber</option>
                                {nodes.filter(n => ['box','pon'].includes(n.kind) && n !== selected).map(n =>
                                    <option key={n.key} value={n.key}>{n.kind === 'pon' ? index.get(n.parent)?.name : n.type} · {n.name}</option>)}
                            </select>
                            {upstream?.type === 'ODP' && <select aria-label="Port keluaran ODP" className={field} value={port} onChange={e => setPort(e.target.value)}>
                                <option value="">Pilih port keluaran</option>
                                {ports.map(n => <option key={n} value={n} disabled={used.has(n)}>Port {n}{used.has(n) && ' · terpakai'}</option>)}
                            </select>}
                            <p className="text-sm">OLT dan PON cabang di bawahnya akan mengikuti sumber baru. {upstream && trace(index,upstream).issue && 'Periksa jalur sumber terlebih dahulu.'}</p>
                            <button className={primary} disabled={!source || busy || (upstream.type === 'ODP' && !port)} onClick={() => save('source',{source:upstream.kind,id:upstream.row.id,port:port || null})}>Simpan jalur</button>
                        </div>
                    </details>}
                    {selected.type === 'ODP' && <div className="flex flex-wrap gap-2 text-sm font-semibold text-blue-700">
                        {can('odp.view') && <Link to={'/odp?q=' + encodeURIComponent(selected.name)}>Detail ODP</Link>}
                        {can('odp.mapping.view') && <Link to={'/odp-mapping?odp_id=' + selected.row.id}>Petakan pelanggan</Link>}
                        {can('odp.view') && <Link to={'/odp-scanner/' + selected.row.id}>Kelola port</Link>}
                    </div>}
                </div>}
                {!diagram && <div className={panel}>
                    <strong>{points.length - missing} dari {points.length} titik di peta</strong>
                    <button className="block text-sm font-semibold text-blue-700" onClick={() => {setFilter('missing'); setSearch('');}}>Lihat {missing} titik belum dipetakan</button>
                    <div className="max-h-[42vh] divide-y overflow-auto">
                        {visible.map(p => <button key={p.key} disabled={busy} className={'flex w-full items-center gap-2 p-2 text-left text-sm hover:bg-blue-50 ' + (selected === p ? 'bg-blue-50' : '')} onClick={() => select(p)}>
                            <MapPin className={p.xy ? 'shrink-0 text-emerald-700' : 'shrink-0 text-amber-600'} size={16}/>
                            <span>{p.name}<small className="block">{p.type}{!p.xy && ' · Belum dipetakan'}</small></span>
                        </button>)}
                        {!visible.length && 'Tidak ada titik yang cocok.'}
                    </div>
                </div>}
            </aside>
        </div>
    </>;
}
