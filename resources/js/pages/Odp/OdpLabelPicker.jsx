import { useState } from 'react';
import { Printer, Download } from 'lucide-react';
import Modal from '../../components/common/Modal';
import odpPortService from '../../services/odpPortService';

const action = 'inline-flex items-center justify-center gap-2 rounded-xl border px-3 py-2 text-sm font-semibold disabled:opacity-50';
const field = 'w-full min-w-0 rounded-xl border border-slate-300 p-2 text-sm';
const area = row => [row.desa?.name, row.kecamatan?.name].filter(Boolean).join(', ');

export default function OdpLabelPicker({odps, onRetry, onClose}) {
    const [query, setQuery] = useState('');
    const [district, setDistrict] = useState('');
    const [selected, setSelected] = useState(() => new Set());
    const [onlySelected, setOnlySelected] = useState(false);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const rows = odps.filter(row => row.device_type !== 'odc');
    const districts = [...new Set(rows.map(row => row.kecamatan?.name).filter(Boolean))].sort();
    const chosen = rows.filter(row => selected.has(String(row.id)));
    const visible = (onlySelected ? chosen : rows).filter(row =>
        (!district || row.kecamatan?.name === district) &&
        [row.nama, area(row), row.alamat_detail].join(' ').toLowerCase().includes(query.trim().toLowerCase()));

    function mark(items, checked) {
        setSelected(prev => {
            const next = new Set(prev);
            for (const item of items) {
                if (checked) next.add(String(item.id));
                else next.delete(String(item.id));
            }
            return next;
        });
        setMessage('');
    }

    async function download(items) {
        if (busy || !items.length) return;
        setBusy(true); setMessage('');
        try {
            const {data} = await odpPortService.labelsPdf(items.map(item => item.id));
            if (!data.type.startsWith('application/pdf')) throw new Error();
            const url = URL.createObjectURL(data);
            const link = document.createElement('a');
            link.href = url;
            link.download = 'label-odp-' + items.length + '-A4.pdf';
            document.body.appendChild(link);
            link.click();
            link.remove();
            window.setTimeout(() => URL.revokeObjectURL(url), 60000);
            setMessage('PDF siap. Buka hasil unduhan dan cetak pada skala 100%.');
        } catch (error) {
            setMessage(error.response?.status === 422 ? 'Daftar ODP berubah. Muat ulang halaman dan pilih kembali.'
                : 'PDF gagal dibuat. Periksa koneksi dan hak akses, lalu coba lagi.');
        } finally {
            setBusy(false);
        }
    }

    return <Modal isOpen title="Cetak label ODP · PDF A4" size="2xl" theme="dashboard" onClose={onClose} disableBackdropClose={busy}>
        <fieldset disabled={busy} className="min-w-0 space-y-4 text-slate-900">
            <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-blue-50 p-3">
                <div className="text-sm">
                    <strong>10 stiker per lembar A4</strong>
                    <p>94 × 54 mm · 2 kolom × 5 baris · skala 100%</p>
                </div>
                <button type="button" className={action + ' border-blue-200 bg-white text-blue-800'} disabled={!rows.length}
                    onClick={() => download(rows)}><Printer size={16}/>Cetak semua label ({rows.length})</button>
            </div>
            <div className="space-y-2">
                <strong>Atau pilih ODP tertentu</strong>
                <div className="grid gap-2 sm:grid-cols-[1fr_12rem]">
                    <input className={field} aria-label="Cari nama, desa atau alamat" placeholder="Cari nama ODP, desa atau alamat" value={query} onChange={e => setQuery(e.target.value)}/>
                    <select className={field} aria-label="Kecamatan" value={district} onChange={e => setDistrict(e.target.value)}>
                        <option value="">Semua kecamatan</option>
                        {districts.map(d => <option key={d}>{d}</option>)}
                    </select>
                </div>
                <div className="flex flex-wrap items-center gap-x-4 text-sm font-semibold text-blue-700">
                    <button type="button" disabled={!visible.length} onClick={() => mark(visible,true)}>Pilih hasil filter ({visible.length})</button>
                    <button type="button" aria-pressed={onlySelected} onClick={() => {setQuery(''); setDistrict(''); setOnlySelected(!onlySelected);}}>
                        {onlySelected ? 'Lihat semua ODP' : 'Lihat pilihan (' + chosen.length + ')'}
                    </button>
                    <button type="button" className="text-slate-600" onClick={() => {mark(chosen,false); setOnlySelected(false);}}>Kosongkan pilihan</button>
                </div>
                <div className="max-h-[34vh] divide-y overflow-y-auto rounded-xl border">
                    {visible.map(row => <label key={row.id} className={'flex cursor-pointer items-center gap-3 p-3 text-sm ' +
                        (selected.has(String(row.id)) ? 'bg-blue-50' : 'hover:bg-slate-50')}>
                        <input type="checkbox" className="h-5 w-5 rounded text-blue-700" checked={selected.has(String(row.id))}
                            onChange={e => mark([row],e.target.checked)}/>
                        <span className="min-w-0 break-words font-bold">{row.nama}</span>
                        <span className="ml-auto text-right text-slate-600">{area(row)}</span>
                    </label>)}
                    {!visible.length && <div className="p-4 text-sm">{!rows.length ? <button type="button" onClick={onRetry}>Daftar kosong. Muat ulang ODP</button>
                        : onlySelected && !chosen.length ? 'Belum ada pilihan. Klik Lihat semua ODP.' : 'Tidak ada ODP yang cocok.'}</div>}
                </div>
                <p className="text-xs text-slate-600">Pilihan tetap tersimpan saat filter berubah. Cetak semua label mencakup seluruh ODP.</p>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <strong aria-live="polite">{chosen.length} label dipilih · {Math.ceil(chosen.length/10)} lembar A4</strong>
                <button type="button" className={action + ' bg-blue-700 text-white'} disabled={!chosen.length} onClick={() => download(chosen)}>
                    <Download size={16}/>Cetak pilihan ({chosen.length})
                </button>
            </div>
            <p className="text-sm" role="status">{busy ? 'Menyiapkan PDF…' : message}</p>
        </fieldset>
    </Modal>;
}
