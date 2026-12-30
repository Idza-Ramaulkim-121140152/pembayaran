export function coordinates(lat, lng) {
    if ([lat, lng].some(v => v == null || !String(v).trim())) return null;
    const a = Number(lat), b = Number(lng);
    return Math.abs(a) <= 90 && Math.abs(b) <= 180 && (a || b) ? [a, b] : null;
}

export function network(data) {
    const index = new Map();
    function add(kind, type, row, parent, port) {
        const key = kind + ':' + row.id;
        index.set(key, { key, kind, type, name: row.nama || row.name || type + ' ' + row.pon_index,
            parent, port, xy: coordinates(row.latitude, row.longitude), row });
    }
    data.olts.forEach(r => add('olt', 'OLT', r));
    data.pons.forEach(r => add('pon', 'PON', r, 'olt:' + r.olt_id));
    const names = new Map();
    data.boxes.forEach(r => {
        const parent = ['odp', 'odc'].includes(r.parent_type) ? 'box:' + r.parent_id
            : r.pon_port_id ? 'pon:' + r.pon_port_id : r.olt_id ? 'olt:' + r.olt_id : null;
        add('box', r.device_type === 'odc' ? 'ODC' : 'ODP', r, parent, r.parent_port);
        if (r.nama && r.device_type !== 'odc') names.set(r.nama, names.has(r.nama) ? null : r.id);
    });
    data.customers.forEach(r => {
        const id = r.odp_id || names.get(r.odp);
        add('customer', 'Pelanggan', r, id ? 'box:' + id : null, r.odp_port_number);
    });
    return index;
}

export function trace(index, point) {
    const path = [];
    const seen = new Set();
    while (point && !seen.has(point.key)) {
        path.unshift(point);
        seen.add(point.key);
        point = index.get(point.parent);
    }
    if (path.at(-1)?.kind === 'customer' && path.at(-2)?.type === 'ODC') {
        return { path, issue: 'Pelanggan perlu dipindahkan ke ODP' };
    }
    const issue = point ? 'Jalur berputar' : path[0]?.kind !== 'olt' ? 'Sumber belum lengkap'
        : path[1]?.kind === 'box' ? 'PON belum dipilih' : '';
    if (!issue && path.some(({row,kind}) => ['customer','box'].includes(kind) &&
        ((row.olt_id && Number(row.olt_id) !== Number(path[0].row.id)) ||
        (row.pon_port_id && Number(row.pon_port_id) !== Number(path[1]?.row.id))))) {
        return { path, issue: 'Data OLT/PON berbeda' };
    }
    return { path, issue };
}

export function canLink(index, from, to, allowDrop) {
    if (!to?.xy) return false;
    if (!from) return ['box', 'olt'].includes(to.kind);
    if (to.kind === 'customer') return allowDrop && from.type === 'ODP';
    return to.kind === 'box' && !trace(index, from).path.includes(to);
}

export function outputs(index, from, target) {
    if (!from) return [];
    const nodes = [...index.values()];
    const connections = nodes.filter(n => n !== target);
    if (from.kind === 'olt') {
        return nodes.filter(n => n.kind === 'pon' && n.parent === from.key).map(pon => ({
            id: pon.row.id, label: pon.name, used: connections.some(n => n.parent === pon.key),
            current: target?.parent === pon.key,
        }));
    }
    const count = Number(from.row.total_ports) || Number(from.row.rasio_distribusi?.split(':')[1]) || 8;
    const used = new Set(connections.filter(n => n.parent === from.key).map(n => Number(n.port)));
    return Array.from({length: count}, (_,i) => ({
        id: i + 1, label: 'Port ' + (i + 1), used: used.has(i + 1),
        current: target?.parent === from.key && Number(target.port) === i + 1,
    }));
}

export function cableSource(index, target) {
    const parent = index.get(target?.parent);
    return parent?.kind === 'pon' ? index.get(parent.parent) : parent;
}

export function bends(from, to) {
    const path = to?.row.cable_path;
    return from && path?.from === from.key ? path.points : [];
}

export function cableMeters(points) {
    const rad = Math.PI / 180;
    let length = 0;
    for (let i = 1; i < points.length; i++) {
        const [a,b] = points[i-1], [c,d] = points[i];
        const h = Math.sin((c-a)*rad/2)**2 + Math.cos(a*rad)*Math.cos(c*rad)*Math.sin((d-b)*rad/2)**2;
        length += 12742000 * Math.asin(Math.min(1, Math.sqrt(h)));
    }
    return length;
}

export function distanceLabel(from, to, via = bends(from, to)) {
    if (!from?.xy || !to?.xy) return '';
    const length = cableMeters([from.xy, ...via, to.xy]);
    return length.toLocaleString('id-ID', {maximumFractionDigits:1}) + ' m';
}
