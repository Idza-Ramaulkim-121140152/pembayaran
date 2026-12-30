import { useEffect, useRef } from 'react';
import L from 'leaflet';
import { bends, cableSource, distanceLabel } from './network';
import 'leaflet/dist/leaflet.css';
import { attachTopologyLayers } from '../../utils/leafletTileFallback';

const colors = { OLT: '#be123c', ODC: '#7c3aed', ODP: '#047857', Pelanggan: '#2563eb' };

export default function TopologyMap({ index, visible, selected, draft, link, connected, via, changePath, editPath, canEdit, busy, pathsReady, onPick, onSelect }) {
    const from = index.get((link || connected)?.from);
    const to = index.get((link || connected)?.to);
    const drawing = pathsReady && !!(link && from && to);
    const focus = p => p === from || p === to || (!link && !connected && p === selected);
    const element = useRef(null);
    const map = useRef(null);
    useEffect(() => {
        const m = map.current = L.map(element.current).setView([-5.63, 105.54], 12);
        attachTopologyLayers(L, m);
        const resize = new ResizeObserver(() => m.invalidateSize());
        resize.observe(element.current);
        return () => { resize.disconnect(); m.remove(); };
    }, []);

    useEffect(() => {
        const m = map.current;
        const layers = L.layerGroup().addTo(m);
        const points = [...new Set([...visible, from, to, ...(!link && !connected ? [selected] : [])])].filter(p => p?.xy);
        for (const p of points) {
            if (link) continue;
            const parent = cableSource(index,p);
            if (!parent?.xy) continue;
            const active = connected ? p === to && parent === from : selected === p || selected === parent;
            const path = bends(parent,p);
            const editable = !onPick && !busy && canEdit(p);
            const line = L.polyline([parent.xy, ...path, p.xy], {
                color: active ? '#ea580c' : path.length ? '#0369a1' : '#475569',
                weight: active ? 5 : path.length ? 3 : 2, opacity: active ? 1 : .65,
                interactive: !onPick, dashArray: path.length ? null : '5 5',
            }).addTo(layers);
            const hint = document.createElement('span');
            hint.textContent = parent.name + ' → ' + p.name + ' · ' + distanceLabel(parent,p)
                + (editable ? ' · Klik untuk edit' : '');
            line.bindTooltip(hint, {sticky:true});
            if (editable) line.on('click', () => editPath(p));
        }
        if (!pathsReady && link && from && to) {
            L.polyline([from.xy, to.xy], {color:'#1d4ed8', dashArray:'5 5', interactive:false}).addTo(layers);
        }
        if (drawing) {
            const path = [from.xy, ...via, to.xy];
            path.slice(1).forEach((end, i) => {
                L.polyline([path[i], end], {color:'#1d4ed8', weight:5, bubblingMouseEvents:false})
                    .addTo(layers).on('click', ({latlng}) => {
                        changePath([...via.slice(0,i), [latlng.lat, latlng.lng], ...via.slice(i)]);
                    });
            });
            via.forEach((pair,i) => {
                const icon = L.divIcon({className:'', iconSize:[26,26], iconAnchor:[13,13],
                    html:'<span style="display:grid;place-items:center;height:26px;border:2px solid white;background:#1d4ed8;color:white;border-radius:50%;font-weight:700;box-shadow:0 1px 4px #334155">' + (i+1) + '</span>'});
                const pin = L.marker(pair, {icon, draggable:!busy, title:'Geser titik ' + (i+1)}).addTo(layers);
                pin.on('dragend', () => {
                    const {lat,lng} = pin.getLatLng();
                    changePath(via.map((v,n) => i === n ? [lat,lng] : v));
                });
                pin.on('click', () => changePath(via.filter((_,n) => n !== i)));
            });
        }
        for (const p of points.sort((a,b) => Number(focus(a)) - Number(focus(b)))) {
            if (drawing && !focus(p)) continue;
            const label = document.createElement('span');
            label.textContent = (p === from ? 'Sumber · ' : p === to ? 'Tujuan · ' : '') + p.type + ' · ' + p.name;
            L.circleMarker(p.xy, { radius: focus(p) ? 11 : p.kind === 'customer' ? 5 : 8,
                fillColor: colors[p.type], fillOpacity: 1, color: focus(p) ? '#fbbf24' : 'white',
                weight: focus(p) ? 4 : 2, bubblingMouseEvents: false })
                .bindTooltip(label, { permanent: focus(p), direction: 'top', offset: [0,-10] })
                .on('click', () => onPick ? onPick(p.xy) : onSelect(p)).addTo(layers);
        }
        const click = e => {
            const pair = [e.latlng.lat, e.latlng.lng];
            if (drawing) changePath([...via,pair]);
            else onPick?.(pair);
        };
        if (drawing) m.doubleClickZoom.disable();
        else m.doubleClickZoom.enable();
        m.on('click', click);
        return () => { m.off('click', click); layers.remove(); };
    }, [index, visible, selected, onPick, onSelect, link, connected, via, busy]);

    useEffect(() => {
        if (from?.xy && to?.xy) {
            map.current.fitBounds([from.xy, ...bends(from,to), to.xy], {padding:[50,55], maxZoom:18});
            return;
        }
        if (link) return;
        const anchor = selected?.xy || index.get(selected?.parent)?.xy;
        if (anchor) map.current.setView(anchor, 18);
        else {
            const pts = [...index.values()].filter(p => p.xy).map(p => p.xy);
            if (pts.length) map.current.fitBounds(pts, { padding: [30,30], maxZoom: 17 });
        }
    }, [index, selected, link, connected]);

    useEffect(() => {
        if (!draft) return;
        const m = map.current;
        const pin = L.circleMarker(draft, { radius: 10, color: '#9a3412', fillColor: '#fb923c',
            fillOpacity: 1, interactive: false }).addTo(m).bindTooltip('Pratinjau', { permanent: true });
        m.setView(draft, Math.max(17, m.getZoom()));
        return () => pin.remove();
    }, [draft]);

    return <div className="overflow-hidden rounded-2xl border bg-white">
        <div ref={element} className="relative z-0 h-[48vh] min-h-80 lg:h-[65vh]" style={{ cursor: drawing || onPick ? 'crosshair' : '' }} />
        <div className="flex flex-wrap gap-3 p-3 text-sm">
            {Object.entries(colors).map(([type, color]) => <span key={type}><b style={{color}}>●</b> {type}</span>)}
            <span className="text-slate-600">{drawing ? 'Ketuk garis untuk menyisipkan titik. Ketuk nomor untuk menghapusnya.' : 'Garis putus-putus = jarak lurus. Garis utuh = lintasan bertitik.'}</span>
        </div>
    </div>;
}
