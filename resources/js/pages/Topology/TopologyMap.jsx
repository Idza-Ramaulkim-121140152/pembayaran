import { useEffect, useRef } from 'react';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { attachTopologyLayers } from '../../utils/leafletTileFallback';

const colors = { OLT: '#be123c', ODC: '#7c3aed', ODP: '#047857', Pelanggan: '#2563eb' };

export default function TopologyMap({ index, visible, selected, draft, onPick, onSelect }) {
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
        const points = [...new Set([...visible, selected])].filter(p => p?.xy);
        for (const p of points) {
            let parent = index.get(p.parent);
            if (parent?.kind === 'pon') parent = index.get(parent.parent);
            if (!parent?.xy) continue;
            const active = selected === p || selected === parent;
            L.polyline([parent.xy, p.xy], { color: active ? '#ea580c' : '#475569',
                weight: active ? 3 : 1.5, opacity: active ? 1 : .45, interactive: false,
                dashArray: p.kind === 'customer' ? '4 5' : null }).addTo(layers);
        }
        for (const p of points.sort((a,b) => Number(a === selected) - Number(b === selected))) {
            const label = document.createElement('span');
            label.textContent = p.type + ' · ' + p.name;
            L.circleMarker(p.xy, { radius: selected === p ? 11 : p.kind === 'customer' ? 5 : 8,
                fillColor: colors[p.type], fillOpacity: 1, color: selected === p ? '#fbbf24' : 'white',
                weight: selected === p ? 4 : 2, bubblingMouseEvents: false })
                .bindTooltip(label, { permanent: selected === p, direction: 'top', offset: [0,-10] })
                .on('click', () => onPick ? onPick(p.xy) : onSelect(p)).addTo(layers);
        }
        const click = e => onPick?.([e.latlng.lat, e.latlng.lng]);
        m.on('click', click);
        return () => { m.off('click', click); layers.remove(); };
    }, [index, visible, selected, onPick, onSelect]);

    useEffect(() => {
        const anchor = selected?.xy || index.get(selected?.parent)?.xy;
        if (anchor) map.current.setView(anchor, 18);
        else {
            const pts = [...index.values()].filter(p => p.xy).map(p => p.xy);
            if (pts.length) map.current.fitBounds(pts, { padding: [30,30], maxZoom: 17 });
        }
    }, [index, selected]);

    useEffect(() => {
        if (!draft) return;
        const m = map.current;
        const pin = L.circleMarker(draft, { radius: 10, color: '#9a3412', fillColor: '#fb923c',
            fillOpacity: 1, interactive: false }).addTo(m).bindTooltip('Pratinjau', { permanent: true });
        m.setView(draft, Math.max(17, m.getZoom()));
        return () => pin.remove();
    }, [draft]);

    return <div className="overflow-hidden rounded-2xl border bg-white">
        <div ref={element} className="relative z-0 h-[48vh] min-h-80 lg:h-[65vh]" style={{ cursor: onPick ? 'crosshair' : '' }} />
        <div className="flex flex-wrap gap-3 p-3 text-sm">
            {Object.entries(colors).map(([type, color]) => <span key={type}><b style={{color}}>●</b> {type}</span>)}
            <span className="text-slate-600">Garis menunjukkan sambungan, bukan lintasan kabel.</span>
        </div>
    </div>;
}
