# Internet Positif Rumah Kita Network

Halaman informasi dan penyaringan DNS dapat diuji secara terpisah. Berkas di folder ini tidak dijalankan oleh aplikasi. Jangan impor panduan sebagai skrip.

## Hasil pemeriksaan WinBox

RouterOS 7.20.8 long-term memakai DNS 1.1.1.1 dan 8.8.8.8. DoH kosong, Allow Remote Requests aktif, Adlist kosong. Dua entri DNS Static mencakup server pembayaran lokal dan entri dinamis. Dua baris DHCP Networks tidak mencantumkan DNS eksplisit. Ada sesi PPPoE dan pengalihan DNS khusus Hotspot. NAT isolir memakai port 80 dan 443. Pertahankan urutan aturan dan DNS lokal pembayaran.

Belum diketahui DNS efektif tiap profil PPP, perubahan dari RADIUS atau modem, penyaringan di hulu, serta jangkauan IPv6 dan DNS dari WAN. Jangan menyimpulkan semua pelanggan memakai DNS router. File audit-dns.txt memuat pemeriksaan tambahan tanpa mengubah konfigurasi. Simpan hasil secara internal.

## Publikasi halaman

1. Sertakan pengontrol, rute, tampilan Blade, migrasi dan aset React baru dalam rilis proyek. Bangun aset dengan `npm run build`. Bila pernah menyalin public/internet-positif.html ke server, keluarkan salinan lama dari folder publik agar rute dinamis menangani alamat tersebut.
2. Cadangkan basis data, periksa migrasi tertunda, lalu jalankan hanya migrasi daftar dengan `php artisan migrate --path=database/migrations/2026_12_27_000000_create_internet_positif_domains_table.php` dalam proses rilis. Perbarui cache rute dan tampilan bila digunakan. Pertahankan tabel site_settings dan logo_baru.png.
3. Masuk sebagai admin atau superadmin dengan izin master.mikrotik.manage, lalu buka Master Data → Internet Positif di /settings/internet-positif. Pada Pesan pelanggan, periksa nomor CS publik (bawaan 0851 5802 5553), judul, dan penjelasan. Terbitkan setelah meninjau pratinjau. Perubahan pesan berlaku langsung pada pemuatan berikutnya.
4. Buka https://rumahkitanet.my.id/internet-positif tanpa login dari jaringan internal dan luar. Periksa sertifikat, logo, dan tujuan tombol tanpa mengirim pesan. Pastikan /blocked masih menuju /isolir.

## Pengelolaan domain

Di Daftar situs, pilih kategori dan tempel maksimal 500 nama domain, satu per baris. Gunakan nama ASCII atau Punycode tanpa protokol, jalur, port, IP atau wildcard. Masukkan subdomain secara terpisah. Satu baris tidak valid membatalkan seluruh impor. Entri duplikat mempertahankan kategori dan status sebelumnya.

Gunakan ikon pensil untuk menyunting atau mengecualikan domain sementara. Unduhan berformat hosts berisi semua domain yang disertakan di seluruh halaman dan kategori, termasuk yang tersembunyi oleh filter pencarian. Daftar hanya tersedia bagi admin berizin. Simpan hasil ekspor sebelumnya sebelum mengubah daftar.

Secara bawaan daftar hanya tersimpan di web. Unduhan tidak mengubah DNS. Selama uji PPPoE di bawah, perubahan domain yang masuk ekspor juga memengaruhi perangkat uji pada sinkronisasi berikutnya.

## Sinkronisasi DNS jaringan

Gunakan satu Master MikroTik aktif dengan IP privat yang sudah diverifikasi. API 8728 yang digunakan aplikasi tidak terenkripsi. Gunakan hanya pada jaringan manajemen terisolasi atau melalui terowongan aman. Jangan membuka akses API ke internet. Pastikan scheduler Laravel berjalan setiap menit, satu basis data dan satu cache persisten dipakai semua proses. Tidak ada migrasi tambahan setelah halaman admin tersedia.

1. Tinjau daftar ekspor di admin dan cadangkan konfigurasi router. Pastikan entri bertanda RKN-IP-V1 memang khusus daftar ini. Hindari pengeditan DNS bersamaan. Ganti IP_ROUTER dengan alamat Master yang sudah diperiksa.
2. Periksa rencana tanpa menulis menggunakan `php artisan internet-positif:dns check --router=IP_ROUTER`. Tinjau jumlah target, penambahan dan penghapusan.
3. Aktifkan menggunakan `php artisan internet-positif:dns enable --router=IP_ROUTER`. Perintah ini langsung menerapkan daftar. Scheduler menjalankan `php artisan internet-positif:dns sync` setiap menit. Pastikan waktu verifikasi di halaman admin bergerak maju setelah dua menit. Tinjau juga jumlah entri di IP → DNS → Static.
4. Untuk pemulihan gunakan `php artisan internet-positif:dns disable --router=IP_ROUTER`. Perintah membersihkan hanya entri NXDOMAIN dengan komentar khusus RKN-IP-V1. Jika tersisa lebih dari satu batch, scheduler meneruskan pembersihan. Pastikan status nonaktif sebelum mengubah Master. Jangan menghapus manual saat sinkronisasi masih aktif karena entri akan dibuat ulang.

Tiap siklus melakukan hingga 100 perubahan, kemudian membaca ulang daftar. Status gagal bisa berarti sebagian perubahan sudah tertulis. Periksa router dan selesaikan konflik sebelum melanjutkan. Entri yang tidak bertanda tidak diambil alih. Tidak ada perubahan NAT, profil PPPoE, firewall, DNS hulu atau penghapusan cache global. Daftar berlaku untuk nama persis dan semua perangkat yang menggunakan resolver router. Daftarkan subdomain secara terpisah. DNS privat, resolver luar, cache dan VPN dapat memberikan hasil berbeda.

Bandingkan jawaban A dan AAAA di router serta DNS bawaan laptop sebelum dan sesudah penerapan. Nama terdaftar seharusnya memberi NXDOMAIN. Periksa juga domain normal dan portal lokal. Timeout bukan bukti pemblokiran. Kondisi ini tidak menampilkan halaman bermerek otomatis.

## Sinkronisasi otomatis untuk satu PPPoE (opsional, terpisah)

Gunakan hanya untuk satu perangkat khusus. Jangan memakai akun modem bersama. Uji tidak mengubah DNS, NAT, profil PPP, sesi aktif atau urutan aturan yang sudah ada. Aturan baru ditambahkan di akhir filter IPv4. Uji memakai nama host TLS yang terlihat di TCP 443. QUIC, IPv6, ECH, koneksi lama, fragmentasi TLS, FastTrack, atau aturan accept yang lebih awal bisa melewati uji. Halaman informasi tidak otomatis muncul untuk HTTPS.

### Sebelum aktivasi

1. Di WinBox lihat Interfaces. Tanda DR berarti antarmuka dinamis yang sedang berjalan. Jangan menargetkan IP saja. Jika masih dinamis, hentikan persiapan sampai pemilik menyetujui pembuatan PPPoE Server Binding statis khusus akun uji. Catat keadaan awal dan buat cadangan terenkripsi. Perubahan binding mungkin memerlukan sambung ulang perangkat uji. Jangan mengubah profil bersama atau menutup semua sesi. Gunakan nama antarmuka unik berisi huruf, angka, titik, garis bawah atau tanda hubung. Pastikan hanya ada satu binding aktif untuk akun tersebut.
2. Di server aplikasi pastikan tepat satu Master MikroTik aktif. Jalur API 8728 yang dipakai aplikasi tidak mengenkripsi lalu lintas. Gunakan hanya melalui jaringan manajemen yang terisolasi atau terowongan aman. Jangan membuka port ke internet atau memperluas izin API. Pastikan scheduler Laravel berjalan setiap menit dan server web serta scheduler memakai cache persisten yang sama. Jangan membersihkan cache atau mengubah master dan konfigurasi selama uji.
3. Isi RKN_PILOT_ROUTER_IP dengan IP privat Master yang telah dicocokkan dan RKN_PILOT_PPPOE dengan nama akun persis di .env server. Segarkan konfigurasi sesuai prosedur rilis. Tidak ada fallback ke kredensial .env lain. Batasi hak edit daftar selama uji. Mulai dengan satu domain netral seperti example.com, pastikan daftar ekspor tidak memuat domain lain tanpa persetujuan.
4. Jalankan `php artisan internet-positif:pilot check`. Pemeriksaan hanya membaca. Bila gagal, jangan lanjutkan. Pastikan situs uji dan satu situs pembanding bisa diakses di perangkat sebelum pengujian. Periksa juga dari perangkat kontrol dengan akun berbeda tanpa mengubah konfigurasinya.

### Uji terbatas setelah persetujuan

- Ganti NAMA_AKUN dengan akun yang sudah dicocokkan. Jalankan `php artisan internet-positif:pilot start --confirm=NAMA_AKUN` satu kali di server. Catat tag acak RKN-PILOT- yang ditampilkan.
- Aturan setiap domain memerlukan antarmuka statis, IP sumber yang sama dan keanggotaan address list dengan tag unik. Entri address list berakhir sendiri dalam maksimal 10 menit dan tidak diperpanjang scheduler. Jumlah domain maksimal 10. Sesi berubah, daftar terlalu besar atau verifikasi gagal akan memicu upaya pembersihan. Gangguan koneksi dapat menunda pembersihan sampai router terhubung kembali.
- Periksa WinBox → IP → Firewall → Filter Rules. Pastikan hanya aturan bertag uji bertambah. Coba koneksi baru dengan `curl -4 --http1.1 --max-time 8 https://example.com/` dari perangkat uji. Cocokkan kenaikan penghitung aturan. Situs pembanding, pembayaran dan perangkat kontrol harus tetap normal. Keluarkan domain dari ekspor, tunggu satu siklus, periksa bahwa akses kembali. Jangan mengubah FastTrack atau firewall global agar tes berhasil.
- Hentikan lebih awal dengan `php artisan internet-positif:pilot stop`. Verifikasi tag sudah hilang dari Address Lists dan Filter Rules. Bila server gagal, hapus hanya entri Address Lists dengan tag uji yang tepat terlebih dahulu, lalu periksa dan hapus aturan Filter Rules dengan tag yang sama. Jangan menghapus daftar lain. Jika binding dibuat untuk uji, pemulihannya memerlukan persetujuan terpisah. Tidak ada peningkatan otomatis ke pelanggan lain.

Lihat [PPPoE RouterOS](https://help.mikrotik.com/docs/spaces/ROS/pages/2031625/PPPoE) dan [filter RouterOS](https://manual.mikrotik.com/docs/cli-reference/ip/firewall/filter/).

## Uji sebelum penerapan

- Gunakan perangkat lab terpisah dahulu. Catat hasil DNS untuk portal pembayaran, domain normal dan domain uji. Periksa DNS yang diterima modem PPPoE dan perangkat di belakangnya. Pastikan firewall input dan proteksi hulu membatasi TCP serta UDP 53 ke jaringan tepercaya pada IPv4 dan IPv6. Jangan membuka akses WAN untuk pengujian.
- Bila memakai router produksi, minta persetujuan pemilik untuk perubahan spesifik, siapkan akses pemulihan dan cadangan terenkripsi di luar router. Koordinasikan dengan admin lain sebelum Safe Mode karena perubahan sesi lain dapat ikut dibatalkan. Jangan memutus sesi pelanggan.
- Untuk simulasi di MikroTik **lab**, buka IP → DNS → Static. Pastikan nama uji belum digunakan. Pilih New, isi Name dengan rkn-uji.test, Type A, Address 192.0.2.1, TTL 00:00:30 dan Comment RKN-LAB-01. Simpan. Alamat dokumentasi ini hanya untuk uji jawaban DNS. Jangan mengunjunginya.
- Dari PC lab jalankan `nslookup -type=A rkn-uji.test IP_ROUTER_LAB` dengan alamat router lab yang sebenarnya. Harus muncul 192.0.2.1. Ubah **hanya entri RKN-LAB-01** ke Type NXDOMAIN, tunggu TTL habis dan ulangi. Harus muncul nama tidak ditemukan. Timeout berarti uji gagal. Kembalikan ke A dan pastikan jawaban pulih, lalu hapus hanya entri uji. Tanpa pembanding A, nama .test memang bisa gagal sejak awal.
- Entri DNS Static dan Adlist berlaku untuk semua pemakai resolver itu. Untuk uji kategori pada satu modem, gunakan resolver penyaring terpisah yang hanya melayani perangkat uji. Sediakan jawaban lokal pembayaran yang sama, hindari loop penerusan. Pastikan sumber daftar disetujui untuk penggunaan ISP, mencakup judi dan pornografi, memiliki pembaruan, pengecualian dan versi sebelumnya untuk pemulihan. Gunakan domain uji resmi sumber tersebut. Jangan memakai DNS tanpa filter sebagai cadangan uji.
- Uji A dan AAAA, akses pembayaran, login Hotspot, isolir, pesan WhatsApp dan situs normal. Periksa DNS terenkripsi di perangkat uji karena bisa memakai resolver berbeda. Bila ada salah blokir, timeout, atau portal gagal, segera pulihkan DNS awal perangkat uji dan tunggu TTL. Jangan flush cache seluruh router.

## Menampilkan halaman

NXDOMAIN menghentikan pencarian nama. Pelanggan dapat membuka halaman penjelasan melalui tautan portal. Untuk HTTP biasa, internet-positif.conf.example memberi contoh pengalihan tetap tanpa meneruskan host, path, atau parameter asli. Contoh hanya mendengarkan loopback di port 18081. Uji pada Nginx lab dengan nginx -t sebelum memuat konfigurasi lab. Setelah aktif di lab, periksa dengan `curl -I http://127.0.0.1:18081/uji`. Harus ada status 303 dan Location menuju halaman resmi.

Penggunaan otomatis memerlukan IP layanan HTTP khusus yang terpisah dari server pembayaran dan aturan selektif untuk trafik uji yang terblokir. Jangan memasang pengalihan global, memetakan semua domain ke IP pembayaran atau mengalihkan HTTPS ke server lain. Untuk HTTPS, pilih penolakan DNS dan sediakan tautan informasi terpisah. Jangan meminta pelanggan melewati peringatan sertifikat.

Rujukan teknis tersedia di [DNS RouterOS](https://manual.mikrotik.com/docs/network-management/dns/), [Safe Mode](https://help.mikrotik.com/docs/spaces/ROS/pages/328155/Configuration+Management) dan [HotSpot](https://help.mikrotik.com/docs/spaces/ROS/pages/56459266/HotSpot+-+Captive+portal).
