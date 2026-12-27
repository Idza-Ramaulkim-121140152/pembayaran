import { useEffect, useMemo, useRef, useState } from 'react';
import L from 'leaflet';
import { AlertTriangle, CloudSun, Crosshair, ExternalLink, Search, X } from 'lucide-react';

const colors = { online: '#059669', offline: '#dc2626', unknown: '#64748b', odp: '#2563eb', priority: '#ea580c' };
const status = p => p.online === true ? 'online' : p.online === false ? 'offline' : 'unknown';
const labels = { online: 'Online', offline: 'Offline', unknown: 'Status belum diketahui' };
const coords = p => [p.lat, p.lng];
const risk = area => area.forecast.some(s => s.attention);
const focusSlot = area => area.forecast.find(s => s.attention) || area.forecast[0];
const keyOf = p => p.type + '-' + p.id;
const pointName = p => [p.village, p.district].filter(Boolean).join(', ') || 'Wilayah belum dipetakan';

function badge(text, background, square = false) {
    const node = document.createElement('span');
    node.textContent = text;
    Object.assign(node.style, {
        display: 'block', whiteSpace: 'nowrap', width: 'max-content', transform: square ? 'translate(-50%, -50%)' : 'translate(-50%, -165%)',
        border: '2px solid white', background, color: 'white', borderRadius: square ? '6px' : '16px',
        font: 'bold 11px/18px system-ui', padding: square ? '1px 5px' : '3px 9px',
        boxShadow: '0 2px 6px #0f172a55', minWidth: '22px', textAlign: 'center',
    });
    return L.divIcon({ className: '', iconSize: [0, 0], html: node });
}

function fit(map, points) {
    if (map && points.length) map.fitBounds(points.map(coords), { padding: [45, 45], maxZoom: 17, animate: false });
}

function Forecast({ area }) {
    if (!area) return null;
    return <div className="mt-3 border-t pt-2">
        <strong className="text-xs text-slate-600">Prakiraan 12 jam · WIB</strong>
        {!area.forecast.length && <p className="mt-1 text-xs">Prakiraan belum tersedia.</p>}
        {area.forecast.map(slot => <div key={slot.time} className={'flex justify-between gap-2 py-1 text-xs ' + (slot.attention ? 'font-bold text-amber-800' : '')}>
            <span>{slot.time}</span><span>{slot.description}</span>
        </div>)}
        {area.fetched_at && <p className="mt-1 text-[11px] text-slate-500">Diambil {new Date(area.fetched_at).toLocaleString('id-ID', {
            timeZone: 'Asia/Jakarta', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
        })} WIB</p>}
    </div>;
}

export default function FieldMap({ data }) {
    const host = useRef(null);
    const map = useRef(null);
    const lastFit = useRef(null);
    const [district, setDistrict] = useState('');
    const [query, setQuery] = useState('');
    const [layers, setLayers] = useState({ customer: true, odp: true, weather: true });
    const [selection, setSelection] = useState('');
    const [satellite, setSatellite] = useState(false);
    const [tileError, setTileError] = useState(false);
    const { areas, points, unmatched } = data.weather;
    const hasMap = Array.isArray(points);
    const model = useMemo(() => {
        const all = points || [];
        const boxes = all.filter(p => p.type === 'odp');
        const byName = new Map();
        boxes.forEach(p => byName.set(p.name, byName.has(p.name) ? null : p.id));
        const rank = new Map(data.priorities.map((p, i) => [p.odp_id, { ...p, order: i + 1 }]));
        const entries = all.map(p => ({
            ...p, key: keyOf(p), box: p.odp_id || byName.get(p.odp_name),
            priority: p.type === 'odp' ? rank.get(p.id) : null,
        }));
        const byKey = new Map(entries.map(p => [p.key, p]));
        const byCode = new Map();
        for (const p of entries) {
            if (!p.code) continue;
            if (!byCode.has(p.code)) byCode.set(p.code, []);
            byCode.get(p.code).push(p);
        }
        const weather = areas.map(a => ({ ...a, key: 'area-' + a.code, members: byCode.get(a.code) || [] }))
            .sort((a, b) => Number(risk(b)) - Number(risk(a)) || a.village.localeCompare(b.village));
        const districts = [...new Set([...entries, ...areas].map(p => p.district).filter(Boolean))].sort();
        return { entries, districts, weather, byKey };
    }, [points, areas, data.priorities]);
    const visible = useMemo(() => model.entries.filter(p => layers[p.type] &&
        (!district || (district === '?' ? !p.code : p.district === district))), [model, layers, district]);
    const rows = useMemo(() => model.weather.filter(a => !district || a.district === district), [model, district]);
    const priorities = data.priorities.map((p, index) => ({
        ...p, order: index + 1, point: model.byKey.get('odp-' + p.odp_id),
    })).filter(p => !district || (district === '?' ? p.point && !p.point.code : p.point?.district === district));
    const current = model.byKey.get(selection);
    const area = model.weather.find(a => a.key === selection || (current && a.code === current.code));
    const box = current?.type === 'odp' ? current : model.byKey.get('odp-' + current?.box);
    const linked = box ? model.entries.filter(p => p.type === 'customer' && p.box === box.id) : [];
    const results = query.trim() ? model.entries.filter(p => [p.name, p.village, p.district].join(' ').toLowerCase().includes(query.trim().toLowerCase())).slice(0, 8) : [];

    useEffect(() => {
        if (!host.current) return;
        lastFit.current = null;
        const instance = L.map(host.current, { preferCanvas: true, minZoom: 5, maxZoom: 20, scrollWheelZoom: false })
            .setView([-5.6327, 105.548], 13);
        map.current = instance;
        const observer = new ResizeObserver(() => instance.invalidateSize());
        observer.observe(host.current);
        return () => { observer.disconnect(); instance.remove(); map.current = null; };
    }, [hasMap]);

    useEffect(() => {
        if (!map.current) return;
        const instance = map.current;
        let errors = 0;
        let loaded = false;
        setTileError(false);
        const tiles = L.tileLayer(satellite
            ? 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}'
            : 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: satellite ? 'Tiles &copy; Esri' : '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
            maxNativeZoom: 19, maxZoom: 20,
        }).on('tileload', () => { loaded = true; setTileError(false); })
            .on('tileerror', () => { if (!loaded && ++errors >= 5) setTileError(true); }).addTo(instance);
        return () => { tiles.off(); instance.removeLayer(tiles); };
    }, [satellite, hasMap]);

    useEffect(() => {
        const instance = map.current;
        if (!instance) return;
        const group = L.layerGroup().addTo(instance);
        const bounds = [...visible];
        if (layers.weather) for (const a of rows) {
            if (!a.members.length || a.code === current?.code) continue;
            const center = L.latLngBounds(a.members.map(coords)).getCenter();
            bounds.push(center);
            const slot = focusSlot(a);
            const title = a.village + (slot ? ' · ' + slot.description : '');
            L.marker(center, {
                icon: badge(title, risk(a) ? '#9a3412' : '#0f172a'), title, zIndexOffset: 2000,
            }).on('click', () => setSelection(a.key)).addTo(group);
        }
        if (lastFit.current !== district && bounds.length) {
            fit(instance, bounds);
            lastFit.current = district;
        }
        if (box && layers.odp && layers.customer) {
            for (const p of visible) {
                if (p.type === 'customer' && p.box === box.id && (current === box || current === p)) {
                    L.polyline([coords(box), coords(p)], { color: '#4f46e5', weight: 2, dashArray: '5 5', interactive: false }).addTo(group);
                }
            }
        }
        for (const p of visible) {
            const point = coords(p);
            const active = p === current;
            if (active) L.circleMarker(point, { radius: 18, color: '#312e81', weight: 3, fillOpacity: 0.12, interactive: false }).addTo(group);
            const marker = p.type === 'customer'
                ? L.circleMarker(point, { radius: active ? 9 : 6, color: '#fff', weight: 1.7, fillColor: colors[status(p)], fillOpacity: 1 })
                : L.marker(point, { title: p.name, icon: badge(p.priority?.order || 'ODP', p.priority ? colors.priority : colors.odp, true), zIndexOffset: p.priority ? 1000 : 0 });
            const tip = document.createElement('span');
            tip.textContent = p.name + (p.type === 'customer' ? ' · ' + labels[status(p)] : '');
            marker.bindTooltip(tip, { direction: 'top', offset: [0, -10] }).on('click', () => setSelection(p.key)).addTo(group);
        }
        return () => group.remove();
    }, [visible, rows, layers, box, current, district]);

    function go(point) {
        setQuery('');
        setDistrict('');
        lastFit.current = '';
        setLayers(prev => ({ ...prev, [point.type]: true }));
        setSelection(point.key);
        const children = point.type === 'odp'
            ? model.entries.filter(p => p.type === 'customer' && p.box === point.id)
            : [];
        fit(map.current, [point, ...children]);
    }

    const focusArea = a => {
        setSelection(a.key);
        fit(map.current, a.members);
    };
    const showList = !current && !area;
    return <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" id="peta-prioritas">
        {hasMap && <div className="flex flex-wrap items-center gap-2 border-b p-3">
            <div className="relative min-w-0 basis-full sm:basis-auto sm:flex-1">
                <Search className="absolute left-3 top-3 text-slate-400" size={16} />
                <input value={query} onChange={e => setQuery(e.target.value)} placeholder="Cari pelanggan, ODP, atau desa" aria-label="Cari titik peta"
                    onKeyDown={e => { if (e.key === 'Enter' && results.length) go(results[0]); if (e.key === 'Escape') setQuery(''); }}
                    className="h-10 w-full rounded-lg border-slate-300 pl-9 pr-8 text-sm" />
                {query && <button aria-label="Hapus pencarian" className="absolute right-3 top-3" onClick={() => setQuery('')}><X size={16} /></button>}
                {query.trim() && <div className="absolute inset-x-0 top-full z-20 mt-1 max-h-64 overflow-y-auto rounded-lg border bg-white shadow-lg">
                    {!results.length && <p className="p-3">Titik tidak ditemukan.</p>}
                    {results.map(p => <button key={p.key} onClick={() => go(p)} className="block w-full px-3 py-2 text-left hover:bg-indigo-50">
                        <strong>{p.name}</strong> · {p.type === 'odp' ? 'ODP' : 'Pelanggan'}<p className="text-xs text-slate-500">{pointName(p)}</p>
                    </button>)}
                </div>}
            </div>
            <select aria-label="Filter kecamatan" className="h-10 min-w-0 flex-1 rounded-lg border-slate-300 text-sm sm:flex-none" value={district}
                onChange={e => { setSelection(''); setDistrict(e.target.value); lastFit.current = null; }}>
                <option value="">Semua kecamatan ({model.districts.length})</option>
                {model.districts.map(d => <option key={d}>{d}</option>)}
                {unmatched > 0 && <option value="?">Belum cocok BMKG ({unmatched})</option>}
            </select>
            <button className="h-10 rounded-lg border px-3 font-semibold text-indigo-700" onClick={() => setSatellite(!satellite)}>{satellite ? 'Peta jalan' : 'Satelit'}</button>
            <button className="rounded-lg border p-2.5" title="Tampilkan semua titik" aria-label="Tampilkan semua titik" onClick={() => {
                setDistrict(''); setSelection(''); setQuery(''); setLayers({ customer: true, odp: true, weather: true }); fit(map.current, model.entries);
            }}><Crosshair size={18} /></button>
        </div>}
        <div className="grid lg:grid-cols-[minmax(0,1fr)_340px]">
            {hasMap ? <div className="relative isolate h-[48vh] min-h-[320px] min-w-0 lg:h-[560px]">
                <div ref={host} aria-label="Peta pelanggan, ODP, dan prakiraan desa" className="h-full bg-slate-100 [&_canvas]:max-w-none" />
                {(!visible.length || tileError) && <div role="status" className="absolute inset-x-4 bottom-7 z-[500] rounded-lg bg-white p-2 text-center text-xs shadow">
                    {tileError ? 'Peta dasar gagal dimuat. Coba ganti tampilan jalan atau satelit.' : 'Tidak ada titik yang terlihat. Periksa filter dan lapisan.'}
                </div>}
            </div> : <p className="p-5">Akses Monitoring Maps diperlukan untuk melihat posisi pelanggan dan ODP.</p>}
            <aside className="max-h-[460px] space-y-3 overflow-y-auto border-t p-4 lg:h-[560px] lg:max-h-none lg:border-l lg:border-t-0" key={selection}>
                {!showList && <button onClick={() => setSelection('')} className="flex items-center gap-1 text-xs font-semibold text-indigo-700"><X size={15} /> Kembali ke daftar</button>}
                {current && <>
                    <div><p className="text-xs font-bold uppercase tracking-wide text-indigo-600">{current.type === 'odp' ? 'ODP' : 'Pelanggan · ' + labels[status(current)]}</p>
                        <h3 className="mt-1 break-words text-lg font-bold">{current.name}</h3><p>{pointName(current)}</p></div>
                    {current.type === 'customer' && (box ? <button onClick={() => go(box)} className="font-semibold text-indigo-700">Lihat ODP · {box.name}</button>
                        : <p className="text-xs">{current.odp_name || 'ODP'} belum memiliki titik yang cocok.</p>)}
                    {box?.priority && <p className="rounded-lg bg-orange-50 p-3 text-orange-900"><b>Prioritas #{box.priority.order} · {box.priority.offline}/{box.priority.total} offline · {box.priority.reports} aduan</b><br />{box.priority.action}</p>}
                    <a className="flex items-center gap-1 text-xs font-semibold text-indigo-700" target="_blank" rel="noreferrer" href={'https://maps.google.com/?q=' + coords(current).join(',')}>Buka Google Maps <ExternalLink size={13} /></a>
                    {!area && <p className="text-xs text-amber-800">Belum terhubung dengan wilayah BMKG.</p>}
                </>}
                {area && !current && <div><h3 className="text-lg font-bold">{area.village}</h3><p>{area.district} · {area.odps} ODP · {area.customers} pelanggan</p></div>}
                <Forecast area={area} />
                {current?.type === 'odp' && <div className="border-t pt-3">
                    <h4 className="font-bold">{linked.length} pelanggan di peta</h4>
                    <p className="my-1 text-xs text-slate-500">Garis putus-putus menunjukkan hubungan data, bukan rute kabel.</p>
                    {linked.map(p => <button key={p.key} onClick={() => go(p)} className="flex w-full items-center gap-2 py-1 text-left text-indigo-700">
                        <span className="h-2 w-2 shrink-0 rounded-full" style={{ background: colors[status(p)] }} />{p.name}
                    </button>)}
                </div>}
                {showList && <>
                    <h3 className="flex items-center gap-2 font-bold"><AlertTriangle size={17} className="text-orange-600" /> Prioritas pemeriksaan</h3>
                    {data.warning ? <p className="rounded-lg bg-amber-50 p-3 text-xs text-amber-900">{data.warning}</p>
                        : !priorities.length && <p className="text-xs text-slate-500">Belum ada ODP yang memenuhi ambang prioritas.</p>}
                    {priorities.map(p => {
                        const point = p.point;
                        return <button key={p.odp_id} disabled={!point} onClick={() => go(point)} className="block w-full rounded-xl border border-orange-200 bg-orange-50 p-3 text-left text-xs">
                            <strong className="text-sm text-orange-900">#{p.order} · {p.name}</strong>
                            <p className="my-1">{p.area} · {p.offline}/{p.total} offline · {p.reports} aduan</p>
                            {p.action}{!point && <p className="mt-1 font-semibold">Titik peta tidak tersedia.</p>}
                        </button>;
                    })}
                    <h3 className="flex items-center gap-2 border-t pt-3 font-bold"><CloudSun size={18} className="text-sky-600" /> Prakiraan desa · 12 jam</h3>
                    {rows.map(a => <button key={a.code} onClick={() => focusArea(a)} className="flex w-full justify-between gap-2 rounded-lg bg-slate-50 p-3 text-left text-xs hover:bg-indigo-50">
                        <span><b className="text-sm">{a.village}</b><br />{a.district} · {a.odps} ODP</span>
                        <span className={'text-right font-medium ' + (risk(a) ? 'text-orange-700' : 'text-sky-800')}>{focusSlot(a)?.description || 'Belum tersedia'}<br />{focusSlot(a)?.time}</span>
                    </button>)}
                    {!rows.length && <p className="text-xs text-slate-500">Tidak ada prakiraan untuk pilihan ini.</p>}
                </>}
            </aside>
        </div>
        {hasMap && <div className="flex flex-wrap items-center gap-x-4 gap-y-2 border-t px-4 py-3 text-xs">
            {Object.entries({ customer: 'Pelanggan', odp: 'ODP', weather: 'Cuaca' }).map(([id, title]) =>
                <label key={id} className="flex cursor-pointer items-center gap-1.5 font-semibold"><input type="checkbox" checked={layers[id]} className="rounded text-indigo-600"
                    onChange={() => { setLayers({ ...layers, [id]: !layers[id] }); setSelection(''); }} />{title}</label>)}
            {Object.entries({ ...labels, odp: 'ODP', priority: 'Prioritas' }).map(([key, title]) =>
                <span key={key} className="flex items-center gap-1.5"><span style={{ background: colors[key] }} className={'h-2.5 w-2.5 ' + (labels[key] ? 'rounded-full' : 'rounded-sm')} />{title}</span>)}
        </div>}
        <div className="border-t bg-slate-50 px-4 py-3 text-xs text-slate-600">
            <p>Prakiraan <a className="underline" href="https://www.bmkg.go.id/data/prakiraan-cuaca">BMKG</a> dalam WIB. Label berada di tengah sebaran titik tiap desa. Pilih desa untuk melihat semua jam prakiraan.</p>
            {unmatched > 0 && <p className="mt-1 text-amber-800">{unmatched} titik belum cocok dengan wilayah BMKG{hasMap && ' dan tetap tersedia di peta'}.</p>}
        </div>
    </div>;
}
