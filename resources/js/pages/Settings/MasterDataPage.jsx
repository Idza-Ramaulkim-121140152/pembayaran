import { CreditCard, MapPin, Network, Package, Shield, Megaphone, Target, FileText, Wallet, QrCode, Sparkles } from 'lucide-react';
import { Link } from 'react-router-dom';

const role = window.appUserRole || 'admin';

const MASTER_MENU = [
    {
        title: 'Master Wilayah',
        description: 'Kelola kecamatan, desa, dan dusun.',
        icon: MapPin,
        path: '/settings/master-wilayah',
        roles: ['superadmin', 'admin'],
    },
    {
        title: 'Jenis Pengeluaran',
        description: 'Kelola master jenis pengeluaran untuk tim finance.',
        icon: Wallet,
        path: '/settings/expense-categories',
        roles: ['superadmin'],
    },
    {
        title: 'Master MikroTik',
        description: 'Kelola router aktif dan penerima alert WA.',
        icon: Network,
        path: '/settings/master-mikrotik',
        roles: ['superadmin', 'admin'],
    },
    {
        title: 'Internet Positif',
        description: 'Kelola daftar blokir dan pesan yang tampil kepada pelanggan.',
        icon: Shield,
        path: '/settings/internet-positif',
        roles: ['superadmin', 'admin'],
    },
    {
        title: 'Paket Layanan',
        description: 'Kelola paket internet, profil MikroTik, dan visibilitas di form registrasi publik.',
        icon: Package,
        path: '/settings/packages',
        roles: ['superadmin', 'admin'],
    },
    {
        title: 'Manajemen Paket Pelanggan',
        description: 'Audit kesesuaian paket sistem dengan profile PPPoE MikroTik.',
        icon: Package,
        path: '/settings/customer-package-management',
        roles: ['superadmin', 'admin', 'teknisi', 'finance'],
    },
    {
        title: 'Harga Instalasi',
        description: 'Kelola harga kabel, connector, dan router untuk laporan income pelanggan.',
        icon: Package,
        path: '/settings/installation-pricing',
        roles: ['superadmin'],
    },
    {
        title: 'Master Inventori',
        description: 'Kelola jenis barang dan master item inventori.',
        icon: Shield,
        path: '/inventori/master',
        roles: ['superadmin'],
    },
    {
        title: 'Metode Pembayaran',
        description: 'Kelola rekening dan metode pembayaran aktif.',
        icon: CreditCard,
        path: '/settings/payment-methods',
        roles: ['superadmin', 'admin', 'finance'],
    },
    {
        title: 'QRIS Dinamis & GoBiz Listener',
        description: 'Otomasi verifikasi QRIS via push notifikasi GoBiz HP Android (MacroDroid).',
        icon: QrCode,
        path: '/settings/qris',
        roles: ['superadmin', 'admin', 'finance'],
    },
    {
        title: 'Laporan Eksekutif WhatsApp',
        description: 'Ringkasan harian 21:00, kewajiban kas (H-3/H-1), dan tutup buku bulanan ke WA Owner.',
        icon: Sparkles,
        path: '/settings/executive-reports',
        roles: ['superadmin', 'admin', 'finance'],
    },
    {
        title: 'Penerimaan Pembayaran',
        description: 'Kelola opsi penerimaan pembayaran invoice.',
        icon: FileText,
        path: '/settings/payment-receipts',
        roles: ['superadmin', 'admin', 'finance'],
    },
    {
        title: 'Akun Keuangan Perusahaan',
        description: 'Kelola akun staff yang mewakili penerimaan uang perusahaan.',
        icon: CreditCard,
        path: '/settings/company-finance-receivers',
        roles: ['superadmin', 'admin', 'finance'],
    },
    {
        title: 'Daftar Peminjam',
        description: 'Kelola master peminjam dan mapping ke akun user.',
        icon: FileText,
        path: '/settings/borrowers',
        roles: ['superadmin', 'admin', 'finance'],
    },
    {
        title: 'Mapping Penerima Pembayaran',
        description: 'Atur akun penerima pembayaran yang diizinkan per user.',
        icon: Shield,
        path: '/settings/payment-receiver-mappings',
        roles: ['superadmin', 'admin', 'finance'],
    },
    {
        title: 'Promo & Landing',
        description: 'Kelola promo, banner, dan pengaturan landing page.',
        icon: Megaphone,
        path: '/settings/promo',
        roles: ['superadmin', 'admin'],
    },
    {
        title: 'Master Target Keuangan',
        description: 'Kelola target dan baseline proyeksi keuangan.',
        icon: Target,
        path: '/settings/financial-targets',
        roles: ['superadmin'],
    },
    {
        title: 'Akses & Policy',
        description: 'Kelola permission role, grup, dan override akun.',
        icon: Shield,
        path: '/settings/access-policy',
        roles: ['superadmin'],
    },
    {
        title: 'Mapping Akun Pelanggan',
        description: 'Kelola login pelanggan: PPPoE/No HP, status login, dan reset password.',
        icon: Shield,
        path: '/settings/customer-accounts',
        roles: ['superadmin'],
    },
];

function MasterDataPage() {
    const allowed = MASTER_MENU.filter((item) => item.roles.includes(role));

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-bold text-gray-900">Master Data</h1>
                <p className="text-gray-600">Pusat menu untuk pengaturan data master aplikasi.</p>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                {allowed.map((item) => {
                    const Icon = item.icon;
                    return (
                        <Link
                            key={item.path}
                            to={item.path}
                            className="rounded-xl border border-gray-200 bg-white p-4 shadow-sm hover:shadow-md hover:border-blue-200 transition"
                        >
                            <div className="flex items-start gap-3">
                                <div className="rounded-lg bg-blue-50 p-2 text-blue-600">
                                    <Icon size={20} />
                                </div>
                                <div>
                                    <h2 className="font-semibold text-gray-900">{item.title}</h2>
                                    <p className="text-sm text-gray-600 mt-1">{item.description}</p>
                                </div>
                            </div>
                        </Link>
                    );
                })}
            </div>

            {allowed.length === 0 && (
                <div className="rounded-xl border border-gray-200 bg-white p-5 text-sm text-gray-600">
                    Anda belum memiliki akses ke menu master data.
                </div>
            )}
        </div>
    );
}

export default MasterDataPage;
