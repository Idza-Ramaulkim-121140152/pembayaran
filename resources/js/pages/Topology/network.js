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
        if (r.nama) names.set(r.nama, names.has(r.nama) ? null : r.id);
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
    const issue = point ? 'Jalur berputar' : path[0]?.kind !== 'olt' ? 'Sumber belum lengkap'
        : path[1]?.kind === 'box' ? 'PON belum dipilih' : '';
    if (!issue && path.some(({row,kind}) => ['customer','box'].includes(kind) &&
        ((row.olt_id && Number(row.olt_id) !== Number(path[0].row.id)) ||
        (row.pon_port_id && Number(row.pon_port_id) !== Number(path[1]?.row.id))))) {
        return { path, issue: 'Data OLT/PON berbeda' };
    }
    return { path, issue };
}
