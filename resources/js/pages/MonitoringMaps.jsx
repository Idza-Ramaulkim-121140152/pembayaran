import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import L from 'leaflet';
import {
    AlertTriangle,
    Eye,
    EyeOff,
    Loader,
    MapPin,
    Network,
    RefreshCw,
    Users,
} from 'lucide-react';
import Alert from '../components/common/Alert';
import apiClient from '../services/api';
import { attachSatelliteLayerWithFallback } from '../utils/leafletTileFallback';

const DEFAULT_CENTER = [-5.632727646, 105.548014641];

function hasPoint(point) {
    if (point.latitude == null || point.longitude == null || !String(point.latitude).trim() || !String(point.longitude).trim()) return false;
    const lat = Number(point.latitude);
    const lng = Number(point.longitude);
    return Math.abs(lat) <= 90 && Math.abs(lng) <= 180 && (lat !== 0 || lng !== 0);
}

function escapeHtml(value) {
    const node = document.createElement('span');
    node.textContent = value || '-';
    return node.innerHTML;
}

function connection(customer) {
    if (customer.is_service_active === false) return ['Layanan tidak aktif', '#64748b'];
    if (customer.is_online == null) return ['Belum terverifikasi', '#64748b'];
    return customer.is_online ? ['Online', '#059669'] : ['Sesi tidak terdeteksi', '#dc2626'];
}

function MonitoringMaps({ incidentId = null, alertId = null }) {
    const focused = incidentId !== null || alertId !== null;
    const mapRef = useRef(null);
    const didFocus = useRef(false);
    const mapInstanceRef = useRef(null);
    const markersRef = useRef({ customers: [], odps: [] });
    const resizeObserverRef = useRef(null);
    const tileFallbackRef = useRef(null);

    const [loadingData, setLoadingData] = useState(true);
    const [dataError, setDataError] = useState(null);
    const [mapInitError, setMapInitError] = useState(null);
    const [mapReady, setMapReady] = useState(false);
    const [mapResetKey, setMapResetKey] = useState(0);
    const [tileLayerMode, setTileLayerMode] = useState('satellite');

    const [data, setData] = useState({ customers: [], odps: [] });
    const incident = data.incident;
    const historical = incident?.missing_at_start_count != null;
    const [onlyAffected, setOnlyAffected] = useState(false);
    const affected = useCallback(customer => historical ? customer.missing_at_start
        : customer.is_service_active && customer.is_online === false, [historical]);

    const [filters, setFilters] = useState({
        showCustomers: true,
        showOdps: true,
        showOnlineOnly: false,
    });

    const fetchMapData = useCallback(async () => {
        try {
            setLoadingData(true);
            setDataError(null);

            const response = await apiClient.get('/monitoring-maps', { params: { incident: incidentId, alert: alertId } });
            const payload = response?.data;

            if (payload?.success && payload?.data) {
                if (focused && !payload.data.incident) {
                    setDataError('Peta gangguan belum tersedia. Periksa versi server.');
                    return;
                }
                setOnlyAffected(false);
                setData({
                    incident: payload.data.incident,
                    customers: payload.data.customers || [],
                    odps: payload.data.odps || [],
                });
                return;
            }

            setDataError(payload?.message || 'Data peta tidak valid.');
        } catch (err) {
            const status = err?.response?.status;
            if (status === 404 || status === 422) {
                setDataError(alertId ? 'Tautan peringatan tidak ditemukan atau sudah kedaluwarsa.' : 'Gangguan tidak ditemukan.');
            } else if (status === 403) {
                setDataError('Akses monitoring maps ditolak oleh policy.');
            } else if (status === 401) {
                setDataError('Sesi login berakhir. Silakan login ulang.');
            } else if (status >= 500) {
                setDataError('Server sedang bermasalah. Silakan coba lagi.');
            } else {
                setDataError('Gagal memuat data peta.');
            }
        } finally {
            setLoadingData(false);
        }
    }, [incidentId, alertId, focused]);

    useEffect(() => {
        fetchMapData();
    }, [fetchMapData]);

    useEffect(() => {
        if (!mapRef.current) {
            return undefined;
        }

        setMapReady(false);
        setMapInitError(null);
        setTileLayerMode('satellite');

        try {
            if (mapInstanceRef.current) {
                mapInstanceRef.current.remove();
                mapInstanceRef.current = null;
            }

            const map = L.map(mapRef.current, {
                center: DEFAULT_CENTER,
                zoom: 14,
                zoomControl: true,
                dragging: true,
                scrollWheelZoom: true,
            });

            tileFallbackRef.current = attachSatelliteLayerWithFallback(L, map, {
                onFallback: () => setTileLayerMode('osm'),
            });

            mapInstanceRef.current = map;
            setMapReady(true);

            requestAnimationFrame(() => {
                map.invalidateSize();
            });

            const timers = [120, 350, 700].map((delay) =>
                window.setTimeout(() => {
                    map.invalidateSize();
                }, delay)
            );

            if (window.ResizeObserver) {
                resizeObserverRef.current = new ResizeObserver(() => {
                    if (mapInstanceRef.current) {
                        mapInstanceRef.current.invalidateSize();
                    }
                });
                resizeObserverRef.current.observe(mapRef.current);
            }

            return () => {
                timers.forEach((id) => window.clearTimeout(id));

                if (resizeObserverRef.current) {
                    resizeObserverRef.current.disconnect();
                    resizeObserverRef.current = null;
                }

                if (tileFallbackRef.current) {
                    tileFallbackRef.current.cleanup();
                    tileFallbackRef.current = null;
                }

                markersRef.current.customers = [];
                markersRef.current.odps = [];

                if (mapInstanceRef.current) {
                    mapInstanceRef.current.remove();
                    mapInstanceRef.current = null;
                }
            };
        } catch (error) {
            setMapInitError('Mesin peta gagal diinisialisasi.');
            return undefined;
        }
    }, [mapResetKey]);

    useEffect(() => {
        if (!mapInstanceRef.current || !mapReady) {
            return;
        }

        const map = mapInstanceRef.current;
        markersRef.current.customers.forEach((marker) => map.removeLayer(marker));
        markersRef.current.odps.forEach((marker) => map.removeLayer(marker));
        markersRef.current.customers = [];
        markersRef.current.odps = [];

        if (filters.showOdps) {
            data.odps.forEach((odp) => {
                if (!hasPoint(odp)) return;

                const marker = L.marker([parseFloat(odp.latitude), parseFloat(odp.longitude)], {
                    zIndexOffset: 500,
                    icon: L.divIcon({
                        className: 'custom-div-icon',
                        html: `<div style="background-color:#2563eb;width:30px;height:30px;border-radius:9999px;display:flex;align-items:center;justify-content:center;border:3px solid #fff;box-shadow:0 2px 5px rgba(0,0,0,.3);">
                            <svg width="16" height="16" fill="white" viewBox="0 0 24 24"><path d="M12 2L2 7L12 12L22 7L12 2Z"></path><path d="M2 17L12 22L22 17"></path><path d="M2 12L12 17L22 12"></path></svg>
                        </div>`,
                        iconSize: [30, 30],
                        iconAnchor: [15, 15],
                    }),
                }).addTo(map);

                marker.bindPopup(`
                    <div style="min-width:200px;">
                        <h3 style="font-weight:700;margin-bottom:8px;color:#2563eb;">${escapeHtml(odp.nama)}</h3>
                        <div style="font-size:12px;color:#4b5563;">
                            <p><strong>Rasio:</strong> ${escapeHtml(odp.rasio_distribusi)}</p>
                            <p><strong>Pelanggan:</strong> ${odp.customers_count || 0}</p>
                            <p style="margin-top:8px;padding-top:8px;border-top:1px solid #e5e7eb;">
                                <strong>Koordinat:</strong><br/>
                                ${parseFloat(odp.latitude).toFixed(6)}, ${parseFloat(odp.longitude).toFixed(6)}
                            </p>
                        </div>
                    </div>
                `);

                if (focused) {
                    marker.bindTooltip(escapeHtml(odp.nama), { permanent: true, direction: 'top', offset: [0, -14] });
                }
                markersRef.current.odps.push(marker);
            });
        }

        if (filters.showCustomers) {
            data.customers.forEach((customer) => {
                if (!hasPoint(customer) || (onlyAffected && !affected(customer))) return;
                if (filters.showOnlineOnly && !customer.is_online) return;

                const [label, color] = connection(customer);
                const ring = historical && customer.missing_at_start ? 'outline:4px solid #f59e0b;' : '';

                const marker = L.marker([parseFloat(customer.latitude), parseFloat(customer.longitude)], {
                    icon: L.divIcon({
                        className: 'custom-div-icon',
                        html: `<div style="${ring}background-color:${color};width:24px;height:24px;border-radius:9999px;display:flex;align-items:center;justify-content:center;border:2px solid #fff;box-shadow:0 2px 5px rgba(0,0,0,.3);">
                            <svg width="12" height="12" fill="white" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7z"></path></svg>
                        </div>`,
                        iconSize: [24, 24],
                        iconAnchor: [12, 12],
                    }),
                }).addTo(map);

                marker.bindPopup(`
                    <div style="min-width:220px;">
                        <h3 style="font-weight:700;margin-bottom:8px;color:${color};">${escapeHtml(customer.name)}</h3>
                        <div style="font-size:12px;color:#4b5563;">
                            <p><strong>PPPoE:</strong> ${escapeHtml(customer.pppoe_username)}</p>
                            <p><strong>Paket:</strong> ${escapeHtml(customer.package_type)}</p>
                            <p><strong>ODP:</strong> ${escapeHtml(customer.odp)}</p>
                            <p><strong>Alamat:</strong> ${escapeHtml(customer.address)}</p>
                            <p><strong>Status:</strong> ${label}</p>
                            ${historical && customer.missing_at_start ? '<p>Sesi tidak terdeteksi saat gangguan mulai.</p>' : ''}
                        </div>
                    </div>
                `);

                markersRef.current.customers.push(marker);
            });
        }
        if (focused) {
            const points = [...markersRef.current.odps, ...markersRef.current.customers].map(marker => marker.getLatLng());
            if (points.length) {
                map.invalidateSize();
                map.fitBounds(points, { padding: [42, 55], maxZoom: 18, animate: false });
                if (!didFocus.current) {
                    didFocus.current = true;
                    mapRef.current?.scrollIntoView({ block: 'nearest' });
                }
            }
        }
    }, [data, filters, mapReady, focused, onlyAffected, affected, historical]);

    const handleRetryData = () => {
        fetchMapData();
    };

    const handleRetryMap = () => {
        setMapInitError(null);
        setMapResetKey((prev) => prev + 1);
    };

    const toggleFilter = (key) => {
        setFilters((prev) => ({ ...prev, [key]: !prev[key] }));
    };

    const customersWithCoords = useMemo(
        () => data.customers.filter(hasPoint),
        [data.customers]
    );
    const onlineCustomers = useMemo(
        () => customersWithCoords.filter((c) => c.is_online),
        [customersWithCoords]
    );
    const odpsWithCoords = useMemo(
        () => data.odps.filter(hasPoint),
        [data.odps]
    );

    const affectedCount = customersWithCoords.filter(affected).length;
    const missingPoints = data.odps.length + data.customers.length - odpsWithCoords.length - customersWithCoords.length;
    const noLocations = focused && !loadingData && !customersWithCoords.length && !odpsWithCoords.length;

    return (
        <div className="space-y-4">
            {focused ? (
                <div className="space-y-2">
                    <div className="flex flex-wrap items-center gap-3 text-sm font-semibold text-blue-700">
                        <Link to="/incidents">← Daftar gangguan</Link>
                        <Link className="ml-auto" to="/monitoring-maps">Tampilkan seluruh jaringan</Link>
                    </div>
                    <h1 className="text-2xl font-bold text-slate-950">{incident?.title || 'Peta gangguan'}</h1>
                    {incident && (
                        <div className="space-y-1 text-sm text-slate-700">
                            <p><strong>{incident.alert_at ? 'Peringatan ' + incident.alert_at : incident.resolved ? 'Sudah pulih' : 'Gangguan aktif'}</strong> · {data.odps.map(o => o.nama).join(', ') || 'ODP belum ditautkan'}</p>
                            {incident.alert_at ? (
                                <p>{customersWithCoords.length} dari {incident.customer_count} pelanggan dalam peringatan ditampilkan. Warna titik menunjukkan status koneksi saat ini.</p>
                            ) : historical ? (
                                <p>Saat gangguan mulai, {incident.missing_at_start_count} sesi pelanggan tidak terdeteksi. {affectedCount} titik terkait dapat ditampilkan dengan lingkaran jingga.</p>
                            ) : (
                                <p>Riwayat per pelanggan tidak tersedia. Titik menunjukkan pelanggan yang saat ini terhubung ke ODP terkait.</p>
                            )}
                            {!incident.sessions_known && <p className="font-medium text-amber-800">Data sesi MikroTik belum tersedia. Status koneksi belum dapat dipastikan.</p>}
                            {missingPoints > 0 && <p className="font-medium text-amber-800">Koordinat belum lengkap atau tidak valid untuk {data.odps.length - odpsWithCoords.length} ODP dan {data.customers.length - customersWithCoords.length} pelanggan.</p>}
                        </div>
                    )}
                </div>
            ) : (
            <div>
                <h1 className="text-2xl sm:text-3xl font-bold text-gray-900">Monitoring Maps</h1>
                <p className="text-gray-600 mt-1">Pemetaan lokasi pelanggan dan ODP real-time.</p>
            </div>
            )}

            {mapInitError && (
                <Alert
                    type="error"
                    message={`${mapInitError} Klik "Muat ulang peta" untuk mencoba ulang.`}
                    onClose={() => setMapInitError(null)}
                />
            )}
            {dataError && (
                <Alert
                    type="error"
                    message={dataError}
                    onClose={() => setDataError(null)}
                />
            )}

            {!focused && <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div className="bg-white rounded-xl shadow-sm border border-gray-100 p-4">
                    <p className="text-sm text-gray-500">Total ODP</p>
                    <p className="text-2xl font-bold text-blue-600">{odpsWithCoords.length}</p>
                    <Network className="w-10 h-10 text-blue-300 mt-2" />
                </div>
                <div className="bg-white rounded-xl shadow-sm border border-gray-100 p-4">
                    <p className="text-sm text-gray-500">Total Pelanggan</p>
                    <p className="text-2xl font-bold text-slate-800">{customersWithCoords.length}</p>
                    <Users className="w-10 h-10 text-slate-300 mt-2" />
                </div>
                <div className="bg-white rounded-xl shadow-sm border border-gray-100 p-4">
                    <p className="text-sm text-gray-500">Pelanggan Online</p>
                    <p className="text-2xl font-bold text-emerald-600">{onlineCustomers.length}</p>
                    <MapPin className="w-10 h-10 text-emerald-300 mt-2" />
                </div>
            </div>}

            <div className="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden">
                <div className="p-4 border-b border-gray-200 bg-slate-50 space-y-3">
                    <div className="flex flex-wrap items-center gap-2">
                        <h3 className="font-semibold text-slate-800 mr-2">Filter:</h3>

                        <button
                            onClick={() => toggleFilter('showOdps')}
                            className={`px-3 py-1.5 rounded-lg text-sm font-medium flex items-center gap-2 transition ${
                                filters.showOdps ? 'bg-blue-600 text-white' : 'bg-slate-200 text-slate-700'
                            }`}
                        >
                            {filters.showOdps ? <Eye size={16} /> : <EyeOff size={16} />}
                            ODP ({odpsWithCoords.length})
                        </button>

                        <button
                            onClick={() => { setOnlyAffected(false); toggleFilter('showCustomers'); }}
                            className={`px-3 py-1.5 rounded-lg text-sm font-medium flex items-center gap-2 transition ${
                                filters.showCustomers ? 'bg-slate-800 text-white' : 'bg-slate-200 text-slate-700'
                            }`}
                        >
                            {filters.showCustomers ? <Eye size={16} /> : <EyeOff size={16} />}
                            Pelanggan ({customersWithCoords.length})
                        </button>

                        {focused ? (
                            <button disabled={!affectedCount} aria-pressed={onlyAffected}
                                onClick={() => {
                                    setOnlyAffected(value => !value);
                                    setFilters(old => ({ ...old, showCustomers: true }));
                                }}
                                className={'rounded-lg px-3 py-1.5 text-sm font-semibold disabled:opacity-50 ' +
                                    (onlyAffected ? 'bg-amber-600 text-white' : 'bg-amber-100 text-amber-900')}>
                                {historical ? 'Terdampak saat awal' : 'Tanpa sesi saat ini'} ({affectedCount})
                            </button>
                        ) : <button
                            onClick={() => toggleFilter('showOnlineOnly')}
                            className={`px-3 py-1.5 rounded-lg text-sm font-medium flex items-center gap-2 transition ${
                                filters.showOnlineOnly ? 'bg-emerald-600 text-white' : 'bg-slate-200 text-slate-700'
                            }`}
                        >
                            {filters.showOnlineOnly ? <Eye size={16} /> : <EyeOff size={16} />}
                            Online saja
                        </button>}

                        <div className="ml-auto flex flex-wrap items-center gap-2">
                            <button
                                onClick={handleRetryData}
                                className="px-3 py-1.5 rounded-lg text-sm font-medium bg-blue-600 text-white hover:bg-blue-700 transition flex items-center gap-2"
                            >
                                <RefreshCw size={14} />
                                Perbarui data
                            </button>
                            <button
                                onClick={handleRetryMap}
                                className="px-3 py-1.5 rounded-lg text-sm font-medium bg-slate-700 text-white hover:bg-slate-800 transition flex items-center gap-2"
                            >
                                <RefreshCw size={14} />
                                Muat ulang peta
                            </button>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-3 text-xs">
                        {focused && <>
                            <span className="font-semibold text-slate-800">Status saat ini</span>
                            <span className="text-blue-700">● ODP</span>
                            <span className="text-emerald-700">● Online</span>
                            <span className="text-red-700">● Sesi tidak terdeteksi</span>
                            <span className="text-slate-600">● Belum diketahui / layanan tidak aktif</span>
                        </>}
                        <span className="inline-flex items-center gap-2 px-2 py-1 rounded bg-white border border-slate-200 text-slate-600">
                            Mode Tile:
                            <strong className={tileLayerMode === 'satellite' ? 'text-blue-700' : 'text-amber-700'}>
                                {tileLayerMode === 'satellite' ? 'Satelit (Esri)' : 'Fallback OSM'}
                            </strong>
                        </span>
                        {tileLayerMode !== 'satellite' && (
                            <span className="inline-flex items-center gap-1 text-amber-700">
                                <AlertTriangle size={14} />
                                Sinyal tile satelit terganggu, sistem pindah otomatis ke OSM.
                            </span>
                        )}
                    </div>
                </div>

                <div className={'relative w-full bg-slate-100 ' + (focused ? 'h-[clamp(320px,58dvh,700px)]' : 'h-[600px]')}>
                    <div
                        ref={mapRef}
                        className="absolute inset-0 z-0"
                    />

                    {noLocations && (
                        <div className="absolute inset-0 z-10 flex items-center justify-center bg-slate-50 p-4 text-center text-slate-700">
                            Tidak ada titik yang dapat dipetakan untuk gangguan ini.
                        </div>
                    )}
                    {loadingData && (
                        <div className="absolute inset-0 z-20 bg-white/70 backdrop-blur-[1px] flex items-center justify-center">
                            <div className="flex items-center gap-2 text-slate-700 font-medium">
                                <Loader className="w-5 h-5 animate-spin" />
                                Memuat data peta...
                            </div>
                        </div>
                    )}

                    {!mapReady && !mapInitError && (
                        <div className="absolute inset-0 z-10 flex items-center justify-center text-slate-600">
                            <div className="text-center">
                                <Loader className="w-8 h-8 animate-spin mx-auto mb-2" />
                                Menyiapkan mesin peta...
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}

export default MonitoringMaps;
