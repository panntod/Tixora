# TIXORA — Struktur dan alur routing (PHP native)

## Struktur yang digunakan oleh `index.php`

```text
tixora/
├── index.php
├── .htaccess
├── api/
│   └── index.php
├── assets/
│   └── logo.png
├── pages/
│   ├── user/
│   ├── admin/
│   └── event-owner/
└── PROGRESS.md
```

Modul halaman (`user/`, `admin/`, dan `event-owner/`) kini berada di dalam folder `pages/` dan dimuat melalui konstanta `PAGES_DIR` yang didefinisikan di `index.php`. File static CSS (`styles.css`) pada masing-masing modul dilayani secara otomatis melalui Apache rewrite dan fallback static file handler di `index.php`.

## Alur request halaman

1. Browser meminta URL, misalnya `/tixora/jelajah-acara`.
2. Apache/Laragon meneruskan URL bersih ke `index.php` melalui `.htaccess`.
3. `index.php` menghapus prefix subfolder project dari URL.
4. Router mencocokkan path dengan `$routes`.
5. Router memuat satu file halaman yang sesuai. Route yang tidak terdaftar menghasilkan HTTP 404.

Request `/api/...` diteruskan ke `api/index.php`. Aset statis yang ditangani front controller hanya akan dibaca jika file berada di dalam direktori project.

## Aturan pengembangan

- Jangan mengubah skema database tanpa meninjau dependensi dan skema yang sedang digunakan.
- Jangan membuat halaman langsung meng-include `index.php`; `index.php` adalah front controller.
- Untuk menambahkan halaman, pastikan file benar-benar tersedia di lokasi yang sesuai, lalu daftarkan route di `$routes`.
- Gunakan `<?= BASE_URL ?>/nama-route` untuk tautan internal agar dapat berjalan di subfolder seperti `/tixora` maupun pada virtual host.
- Pastikan nama route dan path file sama dengan struktur folder sebenarnya.
- Jangan menganggap halaman atau aksi berfungsi hanya karena sintaks PHP lolos pemeriksaan; uji request HTTP dan alur database secara terpisah.

## Menjalankan di Laragon

1. Letakkan project di `D:\polinema\laragon\www\tixora` (sesuaikan dengan lokasi Laragon kamu).
2. Pastikan Apache dan `mod_rewrite` aktif.
3. Buka `http://localhost/tixora/`.

Contoh route: `/tixora/jelajah-acara`, `/tixora/login`, `/tixora/admin`, dan `/tixora/event-owner/acara-saya`.

## Status pengujian

- Pemeriksaan sintaks `index.php` dilakukan setelah perubahan.
- Pengujian HTTP, autentikasi, dan koneksi PostgreSQL harus dilakukan di lingkungan project yang menjalankan server dan database sebenarnya.

> CARA RUN : php -S 127.0.0.1:8000 -t /Users/pandhuarya/Projects/tixora /Users/pandhuarya/Projects/tixora/index.php
> CARA CEK ERROR : php -l index.php

## Alur login sampai pembayaran

```text
login -> jelajah-acara -> detail-acara -> pendaftaran -> pembayaran -> konfirmasi -> tiket-digital
```

| Route | Fungsi |
| --- | --- |
| `/login`, `/register` | Form dilindungi token CSRF; 5 kali gagal login mengunci 60 detik; setelah login peserta kembali ke halaman yang dituju; peran ADMIN tidak bisa didaftarkan dari form. |
| `/lupa-kata-sandi`, `/lupa-kata-sandi/terkirim`, `/atur-ulang-kata-sandi` | Reset kata sandi dengan token sekali pakai (hash SHA-256, berlaku 60 menit). Email transaksional dikirim melalui Brevo API menggunakan `BREVO_API_KEY`; URL reset dibentuk dari `TIXORA_PUBLIC_URL`. Pada pengembangan lokal tanpa konfigurasi Brevo, tautan uji ditampilkan pada halaman konfirmasi. |
| `/detail-acara` | Harga dan sisa kursi per kategori tiket dari database. |
| `/pendaftaran` | Kuota acara dan kategori dicek dengan row locking; harga selalu dibaca ulang dari database. Tiket gratis langsung `AKTIF`; tiket berbayar `MENUNGGU_PEMBAYARAN` dan membuat pesanan. |
| `/pembayaran?order=ORD-...` | Pilih metode, nomor VA/tagihan, hitung mundur, batalkan pesanan. |
| `/konfirmasi?order=...` / `?ticket=...` | Ringkasan setelah pembayaran berhasil / pendaftaran gratis. |
| `/tiket-digital/menunggu-pembayaran?id=...` | Tiket yang belum dibayar (QR belum aktif). |

### Pembayaran

- Kursi ditahan 24 jam (`PaymentHelper::PAYMENT_WINDOW_HOURS`). Pesanan yang lewat batas otomatis `KEDALUWARSA` dan tiketnya `BATAL` sehingga kursi kembali tersedia.
- `PaymentHelper::SANDBOX = true`: pembayaran **disimulasikan** lewat tombol "Simulasikan pembayaran berhasil". Untuk gateway sungguhan (Midtrans/Xendit), panggil `PaymentHelper::markPaid()` dari endpoint webhook setelah memverifikasi tanda tangan notifikasi, lalu set `SANDBOX` ke `false`.
- Tiket berbayar tidak bisa dipesan lewat `POST /api/user/register-event` (endpoint itu hanya untuk tiket gratis).

### Perubahan database (hanya menambah)

`api/migrations/002_payment.sql` menambah kolom `ticket_categories.harga`, tabel `payments`, dan tabel `password_resets`, serta memberi harga contoh pada kategori seed. Aplikasi menjalankannya otomatis satu kali bila kolom `harga` belum ada (`PaymentHelper::ensureSchema`); file ini juga aman dijalankan manual berulang kali. Tabel dan data yang sudah ada tidak diubah atau dihapus.

## Scan tiket (Event Owner)

Route: `/event-owner/scan-tiket?id=<UUID acara>` (juga tab **Scan tiket** di setiap halaman acara, serta tombol di *Acara saya* dan *Ringkasan*). Hanya acara berstatus `TERBIT` yang bisa dipindai.

```text
EO buka Scan tiket -> scan QR e-ticket mahasiswa -> POST /api/scanner/scan
  -> identitas peserta + notifikasi "TERDAFTAR" -> tiket menjadi SUDAH_PAKAI
```

| Berkas | Peran |
| --- | --- |
| `pages/event-owner/scan-tiket.php` | Halaman (statistik hadir, kartu hasil, check-in terbaru) |
| `pages/event-owner/scan-tiket.js` | Kamera, foto QR, input kode/scanner USB, tampilan hasil |
| `api/controllers/ScannerController.php` | Validasi: tanda tangan QR, milik EO, acara sama, sekali pakai, status tiket |

Hasil yang mungkin: **Terdaftar** (hijau), **Sudah check-in** (kuning), serta penolakan (merah): QR tidak valid, tiket tidak ditemukan, acara berbeda, belum bayar / batal, bukan acara Anda.

Catatan penggunaan:

- Kamera browser hanya jalan di **HTTPS atau `http://localhost`**. Di HP lewat IP LAN (http) pakai *Unggah foto QR* atau kolom kode.
- Browser tanpa `BarcodeDetector` (mis. Chrome desktop Windows/Linux) memuat pustaka jsQR dari CDN. Untuk **presentasi offline**, unduh `jsQR.min.js` (jsQR 1.4.0) dan simpan sebagai `assets/jsQR.min.js`.
- Tidak ada perubahan skema database.

## Notifikasi Admin

Route: `/admin/notifikasi` (menu **Notifikasi** di sidebar admin). API: `GET /api/admin/notifications?filter=semua|perlu-tindakan|sistem` dan `POST /api/admin/notifications-read`.

Daftar notifikasi **tidak disimpan**; ia diturunkan dari data yang sudah ada sehingga selalu sinkron dan tidak perlu "hook" di setiap tempat kejadian:

| Kategori | Sumber | Tautan |
| --- | --- | --- |
| Perlu tindakan | Ringkasan antrean (jumlah acara `MENUNGGU_TINJAUAN`, titik jingga bila pengajuan terlama >= 3 hari) dan tiap pengajuan / pengajuan ulang di `event_submission_logs` (30 hari terakhir). Filter **Perlu tindakan** hanya menampilkan yang masih menunggu tinjauan. | Tinjauan acara / Antrean acara |
| Sistem | Penyelenggara baru bergabung (30 hari terakhir) dan laporan mingguan (terbit Senin 06.00, periode Senin-Minggu sebelumnya). | Penyelenggara / Laporan |

Status baca disimpan per admin di tabel `admin_notification_state` (satu baris per admin: kapan terakhir menekan **Tandai semua dibaca**). Notifikasi yang waktunya lebih baru dari penanda itu dihitung belum dibaca. Logika ada di `api/helpers/AdminNotificationHelper.php` dan dipakai bersama oleh halaman dan API.

`api/migrations/011_admin_notification_state.sql` hanya menambah tabel (idempotent). `AdminNotificationHelper::ensureSchema` hanya memverifikasi schema/ledger. Terapkan migration melalui CLI atau wrapper DBeaver sebelum web start. Tabel dan data lain tidak diubah.

## Pengajuan Akun Penyelenggara

Route: `/admin/permohonan-akun` (diakses dari notifikasi "N pengajuan akun penyelenggara menunggu" di `/admin/notifikasi`).

Penyelenggara yang mendaftar lewat form publik kini berstatus **MENUNGGU** dan baru bisa masuk setelah admin menyetujui. Admin memutuskan lewat tombol **Tindak** (setujui, atau tolak dengan alasan wajib; pengajuan yang ditolak boleh disetujui ulang). Login mengembalikan pesan 403 yang jelas untuk status MENUNGGU dan DITOLAK.

Migrasi `api/migrations/012_pengajuan_akun_penyelenggara.sql` hanya **menambah** kolom di `users`: `status_pengajuan`, `diajukan_pada`, `ditinjau_oleh`, `ditinjau_pada`, `alasan_penolakan_akun`. Akun tanpa status (admin, peserta) tidak terpengaruh, dan penyelenggara yang sudah ada otomatis ditandai DISETUJUI sehingga tetap bisa masuk. `AccountApplicationHelper::ensureSchema` hanya memverifikasi schema/ledger; tidak ada DDL dari request.

## Pengiriman email pemulihan kata sandi (Brevo)

TIXORA menggunakan Brevo Transactional Email API (`POST https://api.brevo.com/v3/smtp/email`), bukan SMTP atau `mail()` PHP. Atur `BREVO_API_KEY`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, dan `TIXORA_PUBLIC_URL` pada environment server. Sender harus sudah diverifikasi di akun Brevo. `TIXORA_PUBLIC_URL` harus menggunakan HTTPS di staging dan production. Jangan pernah menyimpan API key ke repository atau frontend.

Uji satu alamat email yang Anda kuasai dengan `php bin/test-email.php alamat-tujuan@example.com` (atau jalankan melalui container). Pengujian eksternal membutuhkan API key valid, sender terverifikasi, ekstensi PHP cURL, dan akses jaringan.

## Data spasial event (PostGIS + Leaflet)

Fitur lokasi event menyimpan titik WGS84 opsional pada `events.location` dengan tipe `GEOGRAPHY(POINT,4326)` dan partial GiST index. Event lama tetap valid dengan `location = NULL`. Event Owner dapat memilih titik pada peta, mencari alamat melalui pencarian eksplisit (bukan autocomplete), menggeser marker, atau memasukkan latitude/longitude secara manual. Peserta melihat peta di detail event, membuka navigasi Google Maps, menjelajah marker event terbit, serta mencari event di sekitar perangkat dalam radius 1–50 km. Posisi perangkat hanya dikirim melalui POST untuk pencarian saat itu dan tidak disimpan.

Migration spasial baru adalah `api/migrations/020_spatial_event_locations.sql`. Periksa ketersediaan PostGIS pada target database sebelum menjalankan `php bin/migrate.php`:

```sql
SHOW server_version;
SELECT name, default_version, installed_version
FROM pg_available_extensions WHERE name = 'postgis';
-- Setelah extension diaktifkan:
SELECT PostGIS_Full_Version();
```

Konfigurasi peta opsional: `TIXORA_MAP_TILE_URL` (template HTTPS berisi `{z}/{x}/{y}`) dan `TIXORA_MAP_ATTRIBUTION`. Default development menggunakan tile standar OpenStreetMap dengan atribusi yang terlihat. Tile publik OpenStreetMap bersifat best-effort, tidak memiliki SLA, dan memiliki kebijakan caching, identifikasi, atribusi, serta larangan bulk download; pilih provider tile berkontrak untuk produksi atau volume yang meningkat. Lihat [kebijakan tile OSM](https://operations.osmfoundation.org/policies/tiles/).

API spasial: `GET /api/spatial/events` (GeoJSON event terbit dalam viewport), `POST /api/spatial/nearby` (pencarian radius; koordinat dikirim dalam JSON body), dan `POST /api/spatial/geocode` (khusus EVENT_OWNER; pencarian alamat eksplisit menggunakan Nominatim, hasil di-cache 30 hari dan request global dibatasi maksimal satu per detik). Pencarian Nominatim bukan autocomplete. Heatmap Admin adalah visualisasi kepadatan titik event, bukan analisis statistik peserta atau wilayah.

Dokumentasi lengkap: [`docs/SPATIAL_FEATURES.md`](docs/SPATIAL_FEATURES.md).


## Catatan comprehensive hardening final

Lihat [laporan Prioritas 2](docs/priority-2-system-optimization.md) dan [environment final](docs/environment.md). Migration terakhir 022, tanpa migration baru pada kedua prioritas. Gunakan `bin/health.php`, `bin/storage-audit.php`, `bin/maintenance-cleanup.php` untuk operasi, dan jalankan test murni `php bin/test-system-optimization.php` sebelum deploy. Aturan check-in tetap 60 menit sebelum mulai sampai sebelum selesai; pembayaran sandbox hanya opt-in nonproduction. Lokasi pengajuan tidak menjadi lokasi resmi sebelum approval. Media pada `assets/uploads` memerlukan volume persisten.
