import { useEffect, useMemo, useState } from 'react';
import apiClient from '../../services/api';

const NODE_COLORS = {
    OLT: '#0f766e',
    ODC: '#0369a1',
    ODP: '#7c3aed',
};

const CABLE_COLOR_HEX = {
    merah: '#dc2626',
    biru: '#2563eb',
    hijau: '#16a34a',
    kuning: '#ca8a04',
    hitam: '#1f2937',
    putih: '#e5e7eb',
    oranye: '#ea580c',
};

function toNumber(value) {
    const parsed = Number.parseFloat(value);
    return Number.isFinite(parsed) ? parsed : null;
}

function formatDb(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }
    return `${value} dB`;
}

function calculateLoss(inValue, outValue) {
    const inDb = toNumber(inValue);
    const outDb = toNumber(outValue);

    if (inDb === null || outDb === null) {
        return null;
    }

    return Number.parseFloat((outDb - inDb).toFixed(2));
}

function getCableStrokeColor(cableType, cableColor) {
    if (cableType === '1 core') {
        return '#6b7280';
    }

    if (!cableColor) {
        return '#0891b2';
    }

    return CABLE_COLOR_HEX[cableColor] || '#0891b2';
}

function buildMindmapLayout(nodes) {
    const childrenMap = new Map();

    nodes.forEach((node) => {
        if (!node.parentId) return;
        if (!childrenMap.has(node.parentId)) {
            childrenMap.set(node.parentId, []);
        }
        childrenMap.get(node.parentId).push(node.id);
    });

    const roots = nodes.filter((node) => !node.parentId).map((node) => node.id);
    const levelById = new Map();

    const visit = (nodeId, depth, visited = new Set()) => {
        if (visited.has(nodeId)) return;
        visited.add(nodeId);

        const currentDepth = levelById.get(nodeId);
        if (currentDepth === undefined || depth < currentDepth) {
            levelById.set(nodeId, depth);
        }

        const children = childrenMap.get(nodeId) || [];
        children.forEach((childId) => visit(childId, depth + 1, new Set(visited)));
    };

    roots.forEach((rootId) => visit(rootId, 0));

    const levels = new Map();
    nodes.forEach((node) => {
        const level = levelById.get(node.id) ?? 0;
        if (!levels.has(level)) {
            levels.set(level, []);
        }
        levels.get(level).push(node);
    });

    const levelKeys = [...levels.keys()].sort((a, b) => a - b);
    const positions = new Map();

    levelKeys.forEach((level) => {
        const items = levels.get(level);
        items.forEach((node, index) => {
            positions.set(node.id, {
                x: 140 + level * 290,
                y: 110 + index * 150,
            });
        });
    });

    return positions;
}

export default function DistributionRoutePage() {
    const [nodes, setNodes] = useState([]);
    const [message, setMessage] = useState('Memuat arsip…');
    useEffect(() => {
        apiClient.get('/distribution-routes/latest').then(({data}) => {
            const saved = data?.data?.nodes || [];
            setNodes(saved);
            setMessage(saved.length ? 'Arsip hanya baca. Periksa sambungan sebelum memakai data lama.' : 'Belum ada arsip.');
        }).catch(() => setMessage('Arsip gagal dimuat.'));
    }, []);
    const positions = useMemo(() => buildMindmapLayout(nodes), [nodes]);
    const edgeData = useMemo(() => {
        return nodes
            .filter((node) => node.parentId)
            .map((node) => {
                const from = positions.get(node.parentId);
                const to = positions.get(node.id);
                const lossDb = calculateLoss(node.attenuationIn, node.attenuationOut);

                return {
                    id: node.id,
                    from,
                    to,
                    cableType: node.cableType,
                    cableColor: node.cableColor,
                    attenuationIn: node.attenuationIn,
                    attenuationOut: node.attenuationOut,
                    lossDb,
                };
            })
            .filter((edge) => edge.from && edge.to);
    }, [nodes, positions]);

    const maxX = Math.max(...[...positions.values()].map((p) => p.x), 0) + 220;
    const maxY = Math.max(...[...positions.values()].map((p) => p.y), 0) + 120;

    const exportSvg = () => {
        const svgElement = document.getElementById('distribution-mindmap-svg');
        if (!svgElement) return;

        const serializer = new XMLSerializer();
        const source = serializer.serializeToString(svgElement);
        const blob = new Blob([source], { type: 'image/svg+xml;charset=utf-8' });
        const url = URL.createObjectURL(blob);

        const link = document.createElement('a');
        link.href = url;
        link.download = `jalur-distribusi-${new Date().toISOString().slice(0, 10)}.svg`;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
    };

    return <div className="space-y-4">
        <p>{message}</p>
        {!!nodes.length && <button className="rounded-lg bg-blue-700 p-3 text-white" onClick={exportSvg}>Unduh SVG</button>}
                    <div className="overflow-auto rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                        <svg
                            id="distribution-mindmap-svg"
                            xmlns="http://www.w3.org/2000/svg"
                            width={Math.max(maxX, 920)}
                            height={Math.max(maxY, 500)}
                            viewBox={`0 0 ${Math.max(maxX, 920)} ${Math.max(maxY, 500)}`}
                            className="h-auto"
                        >
                            <defs>
                                <marker id="arrow" markerWidth="8" markerHeight="8" refX="7" refY="4" orient="auto">
                                    <path d="M0,0 L8,4 L0,8 z" fill="#475569" />
                                </marker>
                            </defs>

                            {edgeData.map((edge) => {
                                const startX = edge.from.x + 95;
                                const startY = edge.from.y;
                                const endX = edge.to.x - 95;
                                const endY = edge.to.y;
                                const midX = (startX + endX) / 2;
                                const strokeColor = getCableStrokeColor(edge.cableType, edge.cableColor);

                                return (
                                    <g key={`edge-${edge.id}`}>
                                        <path
                                            d={`M ${startX} ${startY} C ${midX} ${startY}, ${midX} ${endY}, ${endX} ${endY}`}
                                            fill="none"
                                            stroke={strokeColor}
                                            strokeWidth="3"
                                            markerEnd="url(#arrow)"
                                        />
                                        <text x={midX} y={(startY + endY) / 2 - 10} textAnchor="middle" fontSize="11" fill="#334155">
                                            {edge.cableType || '-'}
                                            {edge.cableType === '1 core' ? ' / tanpa warna' : edge.cableColor ? ` / ${edge.cableColor}` : ''}
                                        </text>
                                        <text x={midX} y={(startY + endY) / 2 + 8} textAnchor="middle" fontSize="11" fill="#475569">
                                            in: {formatDb(edge.attenuationIn)} | out: {formatDb(edge.attenuationOut)} | loss:{' '}
                                            {edge.lossDb === null ? '-' : `${edge.lossDb} dB`}
                                        </text>
                                    </g>
                                );
                            })}

                            {nodes.map((node) => {
                                const position = positions.get(node.id);
                                if (!position) return null;

                                return (
                                    <g key={node.id} transform={`translate(${position.x - 95}, ${position.y - 32})`}>
                                        <rect width="190" height="64" rx="12" fill="#ffffff" stroke={NODE_COLORS[node.nodeType]} strokeWidth="2.5" />
                                        <text x="95" y="24" textAnchor="middle" fontSize="12" fontWeight="700" fill={NODE_COLORS[node.nodeType]}>
                                            {node.nodeType}
                                        </text>
                                        <text x="95" y="44" textAnchor="middle" fontSize="13" fill="#0f172a">
                                            {node.label}
                                        </text>
                                    </g>
                                );
                            })}
                        </svg>
                    </div>
    </div>;
}
