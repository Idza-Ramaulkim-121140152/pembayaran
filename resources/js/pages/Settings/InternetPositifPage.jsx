import { useEffect, useState } from 'react';
import { Download, ExternalLink, Pencil, Shield, Trash2 } from 'lucide-react';
import api from '../../services/api';

const base = '/internet-positif';
const field = 'mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900';
const button = 'inline-flex items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-semibold hover:bg-slate-50 disabled:opacity-50';
const primary = 'rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800 disabled:opacity-50';
const card = 'rounded-2xl border border-slate-200 bg-white p-5 shadow-sm';
const emptyForm = { domains: '', category: 'Judi online', enabled: true };
const initialFilters = { q: '', status: '', category: '', page: 1 };

function errorText(error) {
    const data = error.response?.data;
    return Object.values(data?.errors || {}).flat()[0] || (error.response?.status === 403
        ? 'Anda tidak memiliki akses untuk mengelola daftar ini.'
        : 'Permintaan gagal. Periksa koneksi dan muat ulang data.');
}

export default function InternetPositifPage() {
    const [data, setData] = useState(null);
    const [notice, setNotice] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [filters, setFilters] = useState(initialFilters);
    const [editor, setEditor] = useState(false);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState('');
    const [error, setError] = useState('');
    const [reload, setReload] = useState(0);

    useEffect(() => {
        const timer = setInterval(() => setReload(n => n + 1), 60000);
        return () => clearInterval(timer);
    }, []);

    useEffect(() => {
        let current = true;
        setLoading(true);
        const timer = setTimeout(async () => {
            try {
                const { data: result } = await api.get(base, { params: filters });
                if (!current) return;
                if (filters.page > result.domains.last_page) {
                    setFilters({ ...filters, page: result.domains.last_page });
                    return;
                }
                setData(result);
                setNotice(old => old ?? result.notice);
            } catch (err) {
                if (current) setError(errorText(err));
            } finally {
                if (current) setLoading(false);
            }
        }, 250);
        return () => { current = false; clearTimeout(timer); };
    }, [filters, reload]);

    function changeFilter(values) {
        setError('');
        setFilters({ ...filters, page: 1, ...values });
    }

    async function save(action) {
        setBusy(true);
        setError('');
        setFeedback('');
        try {
            setFeedback(await action());
            setReload(n => n + 1);
        } catch (err) {
            setError(errorText(err));
        } finally {
            setBusy(false);
        }
    }

    function saveDomains(event) {
        event.preventDefault();
        save(async () => {
            let message = 'Perubahan domain disimpan.';
            if (form.id) {
                await api.put(base + '/domains/' + form.id, {
                    domain: form.domains, category: form.category, enabled: form.enabled,
                });
            } else {
                const result = await api.post(base + '/domains', { domains: form.domains, category: form.category });
                message = result.data.added + ' domain ditambahkan. ' + result.data.skipped + ' duplikat dilewati.';
                setFilters(initialFilters);
            }
            setForm({ ...emptyForm, category: form.category });
            return message;
        });
    }

    function saveNotice(event) {
        event.preventDefault();
        if (!window.confirm('Terbitkan perubahan pada halaman Internet Positif untuk pelanggan?')) return;
        save(async () => {
            const result = await api.put(base + '/notice', notice);
            setNotice(result.data);
            return 'Pesan pelanggan sudah diterbitkan.';
        });
    }

    function remove(row) {
        if (!window.confirm('Hapus ' + row.domain + ' dari daftar web?')) return;
        save(async () => {
            await api.delete(base + '/domains/' + row.id);
            if (form.id === row.id) setForm(emptyForm);
            return 'Domain dihapus dari daftar web.';
        });
    }

    const categories = data?.categories.map(item => <option key={item}>{item}</option>);
    const page = data?.domains;
    return (
        <div className="space-y-5 text-slate-800">
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="flex items-center gap-2 text-2xl font-bold"><Shield className="text-blue-700" /> Internet Positif</h1>
                    <p className="mt-1 text-sm text-slate-600">Kelola daftar blokir dan pemberitahuan untuk pelanggan.</p>
                </div>
                <a className={button} href="/internet-positif" target="_blank" rel="noreferrer">Lihat halaman publik <ExternalLink size={16} /></a>
            </header>
            <div className="flex gap-2 border-b border-slate-200">
                {['Daftar situs', 'Pesan pelanggan'].map((label, i) =>
                    <button key={label} disabled={busy} aria-pressed={editor === Boolean(i)}
                        className={'border-b-2 px-3 py-3 text-sm font-semibold ' + (editor === Boolean(i) ? 'border-blue-700 text-blue-700' : 'border-transparent text-slate-600')}
                        onClick={() => { setEditor(Boolean(i)); setFeedback(''); setError(''); }}>{label}</button>)}
            </div>
            {error && <div role="alert" className="rounded-lg bg-red-50 p-3 text-red-800">{error} <button className="underline" onClick={() => { setError(''); setReload(n => n + 1); }}>Muat ulang data</button></div>}
            {feedback && <p role="status" className="rounded-lg bg-emerald-50 p-3 text-emerald-800">{feedback}</p>}
            {!data && loading && <p>Memuat pengaturan…</p>}
            {data && (editor ? (
                <div className="grid gap-5 lg:grid-cols-2">
                    <form className={card} onSubmit={saveNotice}>
                        <fieldset disabled={busy} className="space-y-4 text-sm font-medium">
                            <legend className="font-bold">Isi halaman publik</legend>
                            <label className="block">Judul<input className={field} required maxLength={90} value={notice.title} onChange={e => setNotice({ ...notice, title: e.target.value })} /></label>
                            <label className="block">Penjelasan<textarea className={field} required rows={6} maxLength={600} value={notice.message} onChange={e => setNotice({ ...notice, message: e.target.value })} /></label>
                            <label className="block">WhatsApp CS publik<input className={field} required type="tel" placeholder="6281234567890" value={notice.phone} onChange={e => setNotice({ ...notice, phone: e.target.value })} /></label>
                            <button className={primary}>Terbitkan perubahan</button>
                        </fieldset>
                    </form>
                    <div className={card + ' min-w-0 self-start'}>
                        <p className="text-sm font-semibold text-slate-500">Pratinjau isi</p>
                        <img src="/logo_baru.png" alt="Rumah Kita Network" className="my-6 w-32" />
                        <h2 className="break-words text-2xl font-bold">{notice.title}</h2>
                        <p className="my-4 whitespace-pre-line break-words text-slate-600">{notice.message}</p>
                        <p className="break-words border-t pt-4 text-sm">WhatsApp layanan pelanggan · {notice.phone}</p>
                    </div>
                </div>
            ) : (
                <>
                    <div className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                        {data.dns && data.dns.phase !== 'off' ? (
                            <>
                                <strong>DNS seluruh jaringan · {({
                                    active: 'Sinkronisasi aktif',
                                    syncing: 'Menyinkronkan daftar',
                                    cleanup: 'Menghapus entri terkelola',
                                    error: 'Gagal memverifikasi router',
                                })[data.dns.phase]}</strong>
                                <p>{data.dns.count} domain terakhir diverifikasi di MikroTik. {data.dns.pending} perubahan tersisa.
                                    {data.dns.last && ' Terakhir diperiksa ' + new Date(data.dns.last * 1000).toLocaleString('id-ID') + '.'}</p>
                                {(!data.dns.last || Date.now() / 1000 - data.dns.last > 180) && <p>Belum ada verifikasi dalam 3 menit terakhir. Periksa scheduler dan akses router.</p>}
                                <p>Setiap menit, daftar aktif diterapkan ke semua perangkat yang menggunakan DNS MikroTik. DNS privat dapat melewati filter ini.</p>
                            </>
                        ) : data.pilot?.phase === 'running' ? (
                            <>
                                <strong>Uji PPPoE {data.pilot.target}</strong> · {data.pilot.count} domain terakhir diverifikasi pada router pukul {new Date(data.pilot.last * 1000).toLocaleTimeString('id-ID')}.
                                <p>Sinkronisasi tiap menit sampai pukul {new Date(data.pilot.until * 1000).toLocaleTimeString('id-ID')} waktu perangkat. Lebih dari {data.pilot.limit} domain akan menghentikan uji.</p>
                            </>
                        ) : data.pilot?.phase === 'cleanup' ? (
                            <strong>Penghentian uji menunggu verifikasi pembersihan di MikroTik.</strong>
                        ) : data.pilot?.phase === 'preparing' ? (
                            <strong>Menyiapkan uji terbatas. Menunggu verifikasi router.</strong>
                        ) : (
                            <><strong>Daftar lokal.</strong> Sinkronisasi DNS jaringan belum diaktifkan di server.</>
                        )}
                    </div>
                    <div className="grid items-start gap-5 xl:grid-cols-[320px_minmax(0,1fr)]">
                        <form id="domain-form" className={card + ' scroll-mt-24'} onSubmit={saveDomains}>
                            <fieldset className="space-y-4 text-sm font-medium" disabled={busy}>
                                <legend className="text-lg font-bold">{form.id ? 'Edit domain' : 'Tambah situs'}</legend>
                                <label className="block">Kategori<select className={field} value={form.category} onChange={e => setForm({ ...form, category: e.target.value })}>{categories}</select></label>
                                <label className="block">Nama domain
                                    <textarea required rows={form.id ? 2 : 7} spellCheck={false} autoCapitalize="none" className={field + ' font-mono'} placeholder={'contoh.test\nwww.contoh.test'} value={form.domains} onChange={e => setForm({ ...form, domains: e.target.value })} />
                                </label>
                                <p className="text-xs font-normal leading-5 text-slate-600">{form.id ? 'Satu domain tanpa https:// atau jalur.' : 'Satu domain per baris, maksimal 500. Masukkan subdomain secara terpisah. Duplikat dilewati.'}</p>
                                {form.id && <label className="flex items-center gap-2"><input type="checkbox" checked={form.enabled} onChange={e => setForm({ ...form, enabled: e.target.checked })} /> Sertakan dalam blokir dan ekspor</label>}
                                <div className="flex flex-wrap gap-2">
                                    <button className={primary}>{form.id ? 'Simpan' : 'Tambahkan ke daftar'}</button>
                                    {form.id && <button type="button" className={button} onClick={() => setForm(emptyForm)}>Batal</button>}
                                </div>
                            </fieldset>
                        </form>
                        <section className={card + ' min-w-0 space-y-4'} aria-busy={loading}>
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h2 className="text-lg font-bold">{data.total} domain</h2>
                                    <p className="text-sm text-slate-600">{data.enabled} masuk ekspor · {data.total - data.enabled} dikecualikan</p>
                                </div>
                                {data.enabled > 0 && <a href="/api/internet-positif/hosts" download className={button}><Download size={16} /> Unduh semua ({data.enabled})</a>}
                            </div>
                            <div className="grid gap-2 sm:grid-cols-3">
                                <input className={field} type="search" placeholder="Cari domain" aria-label="Cari domain" maxLength={253} value={filters.q} onChange={e => changeFilter({ q: e.target.value })} />
                                <select className={field} aria-label="Filter kategori" value={filters.category} onChange={e => changeFilter({ category: e.target.value })}><option value="">Semua kategori</option>{categories}</select>
                                <select className={field} aria-label="Filter status" value={filters.status} onChange={e => changeFilter({ status: e.target.value })}><option value="">Semua status</option><option value="enabled">Masuk ekspor</option><option value="disabled">Dikecualikan</option></select>
                            </div>
                            {loading ? <p>Memuat daftar…</p> : !page.data.length ? (
                                <p className="rounded-lg bg-slate-50 p-8 text-center text-sm text-slate-600">{data.total ? 'Tidak ada domain yang cocok.' : 'Daftar masih kosong. Masukkan nama domain di formulir Tambah situs.'}</p>
                            ) : (
                                <ul className="divide-y divide-slate-100">
                                    {page.data.map(row => (
                                        <li key={row.id} className="flex flex-wrap items-center gap-3 py-3">
                                            <div className="min-w-0 flex-1 basis-40">
                                                <strong className="break-all text-sm">{row.domain}</strong>
                                                <p className="text-xs text-slate-500">{row.category}</p>
                                            </div>
                                            <span className={'rounded-full px-2 py-1 text-xs font-medium ' + (row.enabled ? 'bg-blue-50 text-blue-800' : 'bg-slate-100 text-slate-600')}>{row.enabled ? 'Masuk ekspor' : 'Dikecualikan'}</span>
                                            <div className="flex gap-1">
                                                <button className={button} disabled={busy} aria-label={'Edit ' + row.domain} onClick={() => {
                                                    setForm({ id: row.id, domains: row.domain, category: row.category, enabled: Boolean(row.enabled) });
                                                    setFeedback('');
                                                    setError('');
                                                    document.getElementById('domain-form')?.scrollIntoView({ block: 'nearest' });
                                                }}><Pencil size={16} /></button>
                                                <button className={button + ' text-red-700'} disabled={busy} aria-label={'Hapus ' + row.domain} onClick={() => remove(row)}><Trash2 size={16} /></button>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {page.last_page > 1 && <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                                <button className={button} disabled={loading || filters.page <= 1} onClick={() => changeFilter({ page: filters.page - 1 })}>Sebelumnya</button>
                                <span>{page.current_page} / {page.last_page}</span>
                                <button className={button} disabled={loading || filters.page >= page.last_page} onClick={() => changeFilter({ page: filters.page + 1 })}>Berikutnya</button>
                            </div>}
                        </section>
                    </div>
                </>
            ))}
        </div>
    );
}
