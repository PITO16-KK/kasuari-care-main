# Pembaruan Aplikasi cPanel Kasuari Care

Paket pembaruan:
1. **`kasuari-care-cpanel-update-2026-11-24.zip`** (±560 KB) — **Disarankan untuk update aplikasi yang sudah berjalan di cPanel.** Berisi file aplikasi, controller, views, routes, migrations, dan compiled assets terbaru tanpa menimpa folder `vendor/`.
2. **`kasuari-Care-updated.zip`** (±24.5 MB) — **Paket instalasi lengkap.** Menyertakan folder `vendor/` lengkap, siap pakai jika melakukan instalasi baru / fresh deployment.

---

### Pembaruan Utama Terbaru (24 November 2026):
10. **Pemisahan Hak Akses Menu & Formulir Pengeluaran vs Penggajian (`/finance/records`):**
    - **Front Office / Admin Kasir:** Hanya melihat dan mencatat pengeluaran operasional klinik (judul menu & halaman: **"Pengeluaran"**). Formulir penggajian terapis disembunyikan dan antarmuka otomatis menyesuaikan layout 1 kolom penuh yang rapi dan proporsional.
    - **Owner:** Memiliki akses lengkap terhadap pengeluaran operasional serta penggajian terapis (judul menu & halaman: **"Pengeluaran & gaji"**) dilengkapi ringkasan periode komprehensif.
11. **Penyempurnaan Navigasi Sidebar & Indikator Aktif (`MainLayout.vue`):**
    - Perapian menu sidebar: Akses produk telah terintegrasi di tab Produk & Buku pada menu Paket Terapi, serta assessment terhubung pada alur registrasi & penjadwalan.
    - Halaman terapis disederhanakan langsung ke data pasien binaan.
    - Tab menu aktif tetap tersorot akurat saat membuka sub-halaman terkait.
12. **Rekonsiliasi Otomatis Tagihan Assessment & POS Multi-Item (`SaleController.php`):**
    - Pembayaran assessment yang digabung dengan produk/layanan lain di kasir POS otomatis melunasi tagihan assessment terkait.
    - Sistem secara otomatis merekonsiliasi dan membatalkan tagihan pending ganda saat kasir membuka daftar tagihan (`/bills?type=assessment`).
    - Penanganan output buffering (`ob_clean`) saat mengunduh/melihat bukti pembayaran transfer/QRIS agar file gambar/PDF tidak corrupt di cPanel.

---

### Pembaruan Sebelumnya (23 November 2026):
7. **Perbaikan Query Relasi Pasien - Terapis pada Assessment & Laporan Sesi:**
   - Pasien yang dijadwalkan sesi assessment dengan Terapis A otomatis terhubung dan tampil di data pasien Terapis A (`/patients`).
   - Riwayat sesi assessment pasien muncul lengkap di modal rincian pasien (`/patients/{id}/details`).
   - Sesi assessment muncul di Laporan Sesi Terapis A (`/sessions`) dan saat Owner memfilter laporan per terapis (`/sessions?therapist_id=...`).
   - Assessment dihitung sebagai sesi yang diselesaikan oleh terapis pada statistik laporan sesi (`reports_count`), metrik dashboard (`completedSessions`), dan sesi bulanan klinik.
8. **Penyederhanaan UI/UX Daftar Pasien Jadwal Terapi & Pesan WhatsApp:**
   - Tampilan agenda daftar pasien kini disatukan menjadi **1 card per anak** (`patientAgendas`) sehingga tidak bertumpuk/bersarang.
   - Menghilangkan badge yang membuat teks saling timpa (*Assessment tertaut, Terapi, Terjadwal, Nomor telepon*).
   - Menghilangkan icon dekoratif agar antarmuka bersih dan minimalis.
   - Pesan pengingat jadwal langsung via WhatsApp diformat rapi dengan baris dan label tebal (*bold*) tanpa emoji.
9. **Opsi Hapus Item Berikon Tong Sampah pada Kasir & POS (`/sales/create`):**
   - Kasir dapat menghapus item yang sudah dimasukkan ke keranjang transaksi sebelum konfirmasi pembayaran lunas (*fix* pembayaran).
   - Dilengkapi icon tong sampah (`Trash2`) berwarna merah/rose di daftar item transaksi dan di panel ringkasan pembayaran samping.

---

Paket ini mencakup pembaruan operasional klinik sebelumnya:

1. **Pencarian Pasien pada Form Jadwal Terapi:**
   - Input nama/kode pasien mendukung pengetikan langsung dengan filter autocomplete responsif.
   - Dilengkapi debounce, penanganan blur yang aman (tidak tertutup saat diklik), tombol hapus cepat (X), dan dukungan tombol keyboard (Enter / Panah).
2. **Transaksi Kasir Multi-Item Sekaligus:**
   - Kasir dapat memasukkan beberapa item sekaligus dalam 1 transaksi (kombinasi Paket Terapi, Sesi Lepas/Assessment, dan Produk/Buku).
   - Subtotal dan diskon otomatis terkalkulasi dalam 1 struk & pembayaran.
   - Tampilan dropdown menyertakan stok barang dan konfirmasi kuota paket.
3. **Kop Surat Resmi (Logo & Alamat) pada Struk & PDF Laporan:**
   - PDF Assessment / Evaluasi Hasil memiliki format Kop Surat formal lengkap dengan logo klinik, nama klinik, tagline, alamat, kontak WhatsApp, dan garis batas ganda (double-rule).
   - Struk cetak & web kasir (Receipt) memuat identitas klinik, logo, dan alamat lengkap.
   - Konfigurasi klinik tersentralisasi di `config/clinic.php`.
4. **Validasi Jadwal Terapis Fleksibel namun Aman:**
   - Seorang terapis dapat menangani lebih dari 1 pasien / direkomendasikan ke banyak pasien.
   - Sistem secara otomatis memblokir bentrok jam terapi (sesi terapi dan assessment) untuk terapis yang sama jika rentang waktunya bertumpang tindih. Peringatan bentrok tampil baik di antarmuka (frontend) maupun divalidasi ketat di sisi backend.
5. **Perbaikan Alur Pengisian Data Pasien (Cegah Duplikasi):**
   - Validasi deteksi pasien ganda berdasarkan kesamaan nama dan tanggal lahir / nomor WhatsApp.
   - Peringatan banner interaktif muncul saat pengisian nama mirip, dengan opsi konfirmasi jika memang anak berbeda.
   - Konversi pendaftaran online (Registrasi Publik) dilengkapi fitur *Tautkan ke Pasien Terdaftar* secara otomatis agar tidak menduplikasi rekam medis pasien lama.
   - Generator nomor rekam medis (`KL-YYYY-XXX`) terlindung dari duplikasi kode.
6. **Manajemen Produk Fisik (Buku, Alat Terapi, Sensory Toys, dll.):**
   - Penambahan menu baru **Produk & Buku** di navigasi utama dan tab Paket.
   - Fitur lengkap kelola produk: SKU, Nama Produk, Harga, Jumlah Stok, dan Status Aktif.
   - Terintegrasi langsung dengan modul kasir (stok otomatis berkurang saat transaksi selesai).

---

## File yang Disertakan dalam Paket v6

- `config/clinic.php`
- `database/migrations/` (migrasi attendance_status pada asesmen & penghapusan unique terapis)
- `app/Http/Middleware/HandleInertiaRequests.php`
- `app/Http/Controllers/DashboardController.php`
- `app/Http/Controllers/ProductController.php`
- `app/Http/Controllers/PatientController.php`
- `app/Http/Controllers/RegistrationController.php`
- `app/Http/Controllers/AppointmentController.php`
- `app/Http/Controllers/AssessmentController.php`
- `app/Http/Controllers/SaleController.php`
- `app/Models/Product.php`
- `app/Models/Patient.php`
- `routes/web.php`
- `resources/js/Layouts/MainLayout.vue`
- `resources/js/Pages/Dashboard.vue`
- `resources/js/Pages/Scheduling/Index.vue`
- `resources/js/Pages/Sales/Create.vue`
- `resources/js/Pages/Sales/Receipt.vue`
- `resources/js/Pages/Patients/Index.vue`
- `resources/js/Pages/Registrations/Index.vue`
- `resources/js/Pages/Products/Index.vue`
- `resources/js/Pages/Packages/Index.vue`
- `resources/js/Pages/Assessments/Create.vue`
- `resources/views/pdf/assessment.blade.php`
- `resources/views/pdf/receipt.blade.php`
- `public/build/manifest.json`
- `public/build/assets/`
- `README_PERUBAHAN_CPANEL.md`

---

## Cara Menerapkan di cPanel

1. Buat salinan cadangan (*backup*) file aplikasi dan database production di cPanel.
2. Unggah file update ke direktori root aplikasi Laravel Anda di File Manager cPanel.
3. Ekstrak ZIP tersebut di folder aplikasi (pilih *Extract* dan izinkan menimpa / *overwrite* file lama).
4. Pastikan logo klinik sudah tersedia di direktori `public/logo-klinik.png`.
5. Buka Terminal cPanel / SSH di root direktori aplikasi dan jalankan perintah:
   ```bash
   php artisan migrate --force
   php artisan optimize:clear
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
6. Bersihkan cache browser (`Ctrl + F5`) atau buka mode Incognito. Jika server cPanel menggunakan OPcache, lakukan *Restart PHP-FPM* atau *Reset OPcache* dari menu cPanel agar PHP langsung memuat kode terbaru.
