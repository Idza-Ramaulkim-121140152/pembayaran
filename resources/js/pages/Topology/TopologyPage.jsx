import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { Network, MapPin, LocateFixed, RefreshCw } from 'lucide-react';
import apiClient from '../../services/api';
import { bends, cableSource, distanceLabel, canLink, coordinates, network, outputs, trace } from './network';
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
    const [via, setVia] = useState([]);
    const [history, setHistory] = useState([]);
    const [link, setLink] = useState(null);
    const [connected, setConnected] = useState(null);
    const [creating, setCreating] = useState('');
    const [name, setName] = useState('');
    const [ratio, setRatio] = useState('1:8');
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
        setVia([]); setHistory([]); setLink(null); setConnected(null); setCreating(''); setName(''); setRatio('1:8');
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
    async function createBox() {
        if (busy || !draft || !name.trim()) return;
        setBusy(true); setError('');
        try {
            const result = await apiClient.post('/topology/boxes', {
                nama: name.trim(), device_type: creating, rasio_distribusi: ratio,
                latitude: draft[0], longitude: draft[1],
                ...(upstream ? {source: upstream.kind, id: upstream.row.id, port: port || null} : {}),
            });
            cancel(); setSearch(''); setFilter('');
            setParams({point:'box:' + result.data.id}, {replace:true});
            await load();
        } catch (e) {
            setError(Object.values(e.response?.data?.errors || {}).flat()[0] || 'Gagal menyimpan titik. Periksa data dan coba lagi.');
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
    const from = index.get(link?.from);
    const to = index.get(link?.to);
    const origin = cableSource(index, selected);
    const reshape = link?.reshape;
    const drawing = !!to;
    const changePath = next => {
        if (busy) return;
        if (next.length > 500) return setError('Maksimal 500 titik per jalur.');
        setError('');
        setHistory(prev => [...prev.slice(-499), via]);
        setVia(next);
    };
    const editPath = target => {
        const start = cableSource(index, target);
        if (!start?.xy || !target.xy) return;
        cancel();
        setLink({from:start.key, to:target.key, reshape:true});
        setVia(bends(start, target));
    };
    const choices = outputs(index, from, to);
    const choice = choices.find(c => String(c.id) === port);
    const visible = points.filter(p => (!link || canLink(index, from, p, data.edit.drop)) && (!filter || (filter === 'missing' ? !p.xy : filter === 'source'
        ? trace(index,p).issue : p.type === filter)) && p.name.toLowerCase().includes(search.trim().toLowerCase()));
    const upstream = index.get(source);
    const children = selected ? nodes.filter(n => n.parent === selected.key) : [];
    const ports = upstream?.kind === 'box' ? outputs(index, upstream, creating ? null : selected) : [];
    const select = p => {
        if (busy) return;
        if (link) {
            if (drawing || !canLink(index, from, p, data.edit.drop)) return;
            if (from) setVia(bends(from, p));
            setLink(from ? {from:from.key, to:p.key} : {from:p.key});
            setPort(''); setError(''); setFilter(''); setSearch('');
            return;
        }
        cancel();
        setParams(p ? {point:p.key} : {}, {replace:true});
    };
    async function connect() {
        if (!to || busy || (!reshape && (!choice || choice.used || choice.current))) return;
        setBusy(true); setError('');
        const body = reshape ? {from:from.key} : from.kind === 'olt' ? {source:'pon',id:choice.id}
            : {source:'box',id:from.row.id,port:choice.id};
        try {
            await apiClient.put('/topology/' + to.kind + '/' + to.row.id + (reshape ? '/path' : '/source'), {...body, points:via});
            cancel();
            setFilter(''); setSearch('');
            setConnected({from:from.key, to:to.key, label:choice?.label || 'Lintasan kabel'});
            await load();
        } catch (e) {
            setError(Object.values(e.response?.data?.errors || {}).flat()[0] || 'Jalur gagal disimpan. Muat ulang data dan coba lagi.');
            setBusy(false);
        }
    }
    const startLink = point => {
        cancel(); setSearch(''); setFilter('');
        setLink(point ? {from:point.key} : {});
    };
    const step = reshape ? 'Edit lintasan kabel' : !from ? '1. Pilih sumber di peta' : !to ? '2. Pilih tujuan di peta' : '3. Pilih port dan gambar lintasan';
    const sourceFields = <>
        <select className={field} aria-label="Sumber jalur" value={source} onChange={e => {setSource(e.target.value); setPort('');}}>
            <option value="">{creating ? 'Belum terhubung' : 'Pilih sumber'}</option>
            {nodes.filter(n => ['box','pon'].includes(n.kind) && (creating || n !== selected)).map(n =>
                <option key={n.key} value={n.key}>{n.kind === 'pon' ? index.get(n.parent)?.name : n.type} · {n.name}</option>)}
        </select>
        {upstream?.kind === 'box' && <select aria-label="Port keluaran" className={field} value={port} onChange={e => setPort(e.target.value)}>
            <option value="">Pilih port keluaran</option>
            {ports.map(n => <option key={n.id} value={n.id} disabled={n.used}>{n.label}{n.used && ' · terpakai'}</option>)}
        </select>}
    </>;
    const locationFields = <>
        <button disabled={busy} className={button + ' bg-white'} onClick={locate}><LocateFixed size={16}/>Gunakan GPS saya</button>
        <p>Ketuk peta atau tempel koordinat lintang, bujur.</p>
        <input className={field} aria-label="Lintang, bujur" placeholder="-5.63, 105.54" value={value} disabled={busy} onChange={e => {gps.current++; setMessage(''); setValue(e.target.value);}}/>
        {message && <p role="status">{message}</p>}
    </>;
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
            <button disabled={busy || editing || !!link} className={button + ' bg-white'} onClick={() => {cancel(); load();}}><RefreshCw size={16}/>Muat ulang</button>
            {data.edit.box && !diagram && <button className={button + ' bg-white text-blue-700'} disabled={busy || editing}
                aria-pressed={!!link} onClick={() => link ? cancel() : startLink(null)}><Network size={16}/>{link ? 'Batal hubungkan' : 'Hubungkan jalur'}</button>}
            {data.edit.box && !diagram && <button className={primary} disabled={busy || editing || !!link}
                onClick={() => {cancel(); setCreating('odp'); setEditing(true);}}>+ Tambah ODP / ODC</button>}
            {diagram && data.edit.box && <Link className={primary} to="/topologi">Tambah titik di peta</Link>}
            {diagram && <Link className={button} to="?arsip=1">Arsip diagram lama</Link>}
        </div>
        {link && <section className="rounded-2xl border border-blue-200 bg-blue-50 p-4 space-y-2">
            <div className="flex flex-wrap items-center gap-3 text-sm" aria-live="polite">
                <strong className="text-blue-900">{step}</strong>
                {from ? <span>{from.type} · {from.name} → {to ? to.name : from.type === 'ODP' && data.edit.drop ? 'ODC, ODP atau pelanggan' : 'ODC atau ODP'}</span>
                    : <span>Ketuk OLT, ODC atau ODP. Hanya titik yang bisa dipilih yang ditampilkan.</span>}
                {from && !reshape && <button disabled={busy} className="ml-auto font-semibold text-blue-800" onClick={() => startLink(null)}>Ganti sumber</button>}
            </div>
            {to && <>
                {!reshape && to.parent && <p className="text-sm text-amber-900">Sambungan lama akan diganti setelah disimpan. {route(to)}</p>}
                {!reshape && to.kind === 'box' && <p className="text-sm">OLT dan PON cabang di bawahnya ikut berubah. {trace(index,from).issue && 'Jalur sumber belum lengkap atau perlu diperiksa.'}</p>}
                <div className="flex flex-wrap items-center gap-2">
                    {!reshape && <select disabled={busy} className={field + ' sm:w-auto'} value={port} aria-label="Port sumber" onChange={e => {setPort(e.target.value); setError('');}}>
                        <option value="">{from.kind === 'olt' ? 'Pilih PON' : 'Pilih port keluaran'}</option>
                        {choices.map(c => <option key={c.id} value={c.id} disabled={c.used || c.current}>{c.label}{c.used ? ' · terpakai' : c.current ? ' · saat ini' : ' · tersedia'}</option>)}
                    </select>}
                    <button className={primary} disabled={busy || (!reshape && (!choice || choice.used || choice.current))} onClick={connect}>{busy ? 'Menyimpan…' : reshape ? 'Simpan lintasan' : to.parent ? 'Ganti jalur' : 'Simpan jalur'}</button>
                    {!reshape && <button className={button} disabled={busy} onClick={() => startLink(from)}>Ganti tujuan</button>}
                    <button className={button} disabled={busy} onClick={cancel}>Batal</button>
                    {!reshape && (!choices.length ? <span>Belum ada PON terdaftar di Master OLT.</span> : choices.every(c => c.used || c.current) && <span>Tidak ada port lain yang tersedia.</span>)}
                </div>
            </>}
            {error && <p role="alert" className="text-red-800">{error}</p>}
        </section>}
        {connected && !error && !busy && <div role="status" className="rounded-xl bg-emerald-50 p-3 text-emerald-900">
            Jalur tersimpan · {index.get(connected.from)?.name} · {connected.label} → {index.get(connected.to)?.name} · {distanceLabel(index.get(connected.from), index.get(connected.to))}
        </div>}
        <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_360px]">
            {!diagram && drawing && <div className="flex flex-wrap items-center gap-2 rounded-xl border bg-white p-2 lg:col-span-2">
                <strong className="mr-auto text-blue-800" aria-live="polite">{distanceLabel(from,to,via)} · {via.length} titik antara</strong>
                <button className={button} disabled={!history.length || busy} onClick={() => {
                    setVia(history.at(-1)); setHistory(history.slice(0,-1)); setError('');
                }}>Urungkan</button>
                <button className={button} disabled={!via.length || busy} onClick={() => changePath([])}>Luruskan</button>
            </div>}
            {diagram ? <div className={panel}>
                <h2 className="font-bold">Jalur dari sumber ke titik tujuan</h2>
                <p className="text-sm text-slate-600">Pilih titik untuk melihat sambungan. Diagram mengikuti data induk.</p>
                <div className="max-h-[65vh] overflow-auto divide-y">
                    {visible.map(p => <button key={p.key} onClick={() => select(p)} className={'block w-full p-3 text-left hover:bg-blue-50 ' + (p === selected ? 'bg-blue-50' : '')}>{route(p)}</button>)}
                    {!visible.length && 'Tidak ada titik yang cocok.'}
                </div>
            </div> : <TopologyMap {...{index,visible,selected,draft,link,connected,via,changePath,editPath,busy}}
                    canEdit={target => data.edit.box && (target.kind !== 'customer' || data.edit.drop)} onPick={editing && !busy ? pick : null} onSelect={select}/>}
            <aside className="min-w-0 space-y-3">
                {!link && error && <p role="alert" className="rounded-xl bg-red-50 p-3 text-red-800">{error}</p>}
                {creating && <fieldset disabled={busy} className={panel}>
                    <h2 className="text-lg font-bold">Tambah titik jaringan</h2>
                    <div className="grid grid-cols-2 gap-2">
                        {['odp','odc'].map(type => <button key={type} aria-pressed={creating === type}
                            className={creating === type ? primary : button} onClick={() => setCreating(type)}>
                            {type.toUpperCase()}
                        </button>)}
                    </div>
                    <p className="text-sm text-slate-700">{creating === 'odp' ? 'ODP melayani pelanggan dan meneruskan jalur.' : 'ODC hanya meneruskan jalur ke ODP atau ODC lain.'}</p>
                    <label className="block text-sm">Nama {creating.toUpperCase()}
                        <input className={field} value={name} maxLength={100} placeholder={creating === 'odp' ? 'KAL-TAM-001' : 'ODC-KAL-TAM'} onChange={e => setName(e.target.value)}/>
                    </label>
                    <label className="block text-sm">{creating === 'odp' ? 'Rasio distribusi ODP' : 'Rasio pembagi jalur ODC'}
                        <select className={field} value={ratio} onChange={e => setRatio(e.target.value)}>
                            {[2,4,8,16].map(n => <option key={n} value={'1:' + n}>1:{n} · {n} keluaran</option>)}
                        </select>
                    </label>
                    <div className="space-y-2 text-sm">Sumber jalur (opsional){sourceFields}</div>
                    <div className="space-y-2 rounded-xl bg-blue-50 p-3 text-sm">{locationFields}</div>
                    <div className="flex gap-2">
                        <button className={primary} disabled={!draft || !name.trim() || (upstream?.kind === 'box' && !port)} onClick={createBox}>
                            {busy ? 'Menyimpan…' : 'Simpan ' + creating.toUpperCase()}
                        </button>
                        <button className={button} onClick={cancel}>Batal</button>
                    </div>
                </fieldset>}
                {!link && !creating && !connected && selected && <div className={panel}>
                    <div className="flex items-center justify-between gap-2"><strong className="break-all">{selected.type} · {selected.name}</strong><button disabled={busy} onClick={() => select(null)} aria-label="Tutup detail">✕</button></div>
                    {route(selected)}
                    {origin?.xy && selected.xy && <div className="rounded-xl bg-slate-50 p-3 space-y-2 text-sm">
                        <p>{bends(origin,selected).length ? 'Estimasi panjang kabel' : 'Jarak lurus'} · <strong>{distanceLabel(origin,selected)}</strong></p>
                        {!diagram && !editing && data.edit.box && (selected.kind !== 'customer' || data.edit.drop) &&
                            <button className={button} onClick={() => editPath(selected)} disabled={busy}>Edit lintasan kabel</button>}
                    </div>}
                    {!editing && !diagram && data.edit.box && canLink(index, null, selected, false) &&
                        <button className={primary} disabled={busy} onClick={() => startLink(selected)}>Hubungkan dari sini</button>}
                    {selected.kind === 'box' && <p className="text-sm font-medium">{selected.type === 'ODC' ? 'Khusus jalur distribusi' : 'Pelanggan dan jalur distribusi'} {selected.row.rasio_distribusi}</p>}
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
                            {locationFields}
                            <button className={primary} disabled={!draft || busy} onClick={() => save('position',{latitude:draft[0],longitude:draft[1]})}>Simpan titik</button>
                            <button className={button} disabled={busy} onClick={cancel}>Batal</button>
                        </div>)}
                    {!editing && message && <p className="text-emerald-800" role="status">{message}</p>}
                    {!editing && selected.kind === 'box' && data.edit.box && <details key={selected.key}>
                        <summary className="cursor-pointer font-semibold text-blue-700">Atur sumber jalur</summary>
                        <div className="mt-2 space-y-2">
                            {sourceFields}
                            <p className="text-sm">OLT dan PON cabang di bawahnya akan mengikuti sumber baru. {upstream && trace(index,upstream).issue && 'Periksa jalur sumber terlebih dahulu.'}</p>
                            <button className={primary} disabled={!source || busy || (upstream.kind === 'box' && !port)} onClick={() => save('source',{source:upstream.kind,id:upstream.row.id,port:port || null})}>Simpan jalur</button>
                        </div>
                    </details>}
                    {selected.type === 'ODP' && <div className="flex flex-wrap gap-2 text-sm font-semibold text-blue-700">
                        {can('odp.view') && <Link to={'/odp?q=' + encodeURIComponent(selected.name)}>Detail ODP</Link>}
                        {can('odp.mapping.view') && <Link to={'/odp-mapping?odp_id=' + selected.row.id}>Petakan pelanggan</Link>}
                        {can('odp.view') && <Link to={'/odp-scanner/' + selected.row.id}>Kelola port</Link>}
                    </div>}
                </div>}
                {drawing && <div className={panel}>
                    <strong>Gambar dari sumber ke tujuan</strong>
                    <p className="text-sm">Ketuk tiang atau belokan secara berurutan. Geser titik bernomor untuk mengoreksi posisinya. Titik tujuan otomatis tersambung.</p>
                    <p className="text-sm text-slate-600">Estimasi mengikuti peta, belum termasuk cadangan, lendutan atau beda tinggi.</p>
                </div>}
                {!diagram && !creating && !drawing && <div className={panel}>
                    {link ? <strong>{visible.length} pilihan {from ? "tujuan" : "sumber"}</strong> : <strong>{points.length - missing} dari {points.length} titik di peta</strong>}
                    {!link && <button className="block text-sm font-semibold text-blue-700" onClick={() => {setFilter('missing'); setSearch('');}}>Lihat {missing} titik belum dipetakan</button>}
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
