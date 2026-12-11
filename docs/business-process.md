# Business process dan business rules

## Aktor

- **USER**: peserta yang mendaftar event dan memiliki e-ticket.
- **EVENT_OWNER**: akun penyelenggara yang harus disetujui Admin dan hanya mengelola event miliknya.
- **ADMIN**: mengelola pengguna, menyetujui akun penyelenggara, dan memoderasi event.

## USER flow

```mermaid
flowchart TD
    A[Register / Login] --> B[Jelajah event TERBIT]
    B --> C[Detail event]
    C --> D[Pilih kategori dan daftar]
    D --> E{Tiket gratis?}
    E -->|Ya| F[Tiket AKTIF]
    E -->|Tidak| G[Payment MENUNGGU]
    G --> H{Pembayaran berhasil sebelum expiry?}
    H -->|Ya| I[Tiket AKTIF]
    H -->|Tidak| J[Payment KEDALUWARSA / tiket BATAL]
    F --> K[E-ticket / QR]
    I --> K
    K --> L[Scanner check-in]
    L --> M[SUDAH_PAKAI / attendance]
```

- Form register membuat akun peserta USER; Event Owner menggunakan alur pengajuan akun tersendiri.
- Jelajah publik hanya menampilkan event `TERBIT`.
- Pendaftaran mengambil harga dari database, mengunci row event/kategori, dan memeriksa kuota serta status tiket hidup.
- Tiket berbayar menahan kuota selama jendela pembayaran yang ditetapkan `PaymentHelper`; sandbox bukan bukti pembayaran live.

## Event Owner flow

1. Mengajukan akun melalui `/ajukan-akun` dengan nama, WhatsApp, email, dan password.
2. Status akun `MENUNGGU`; belum dapat login sebagai Event Owner.
3. Admin menyetujui atau menolak. Penolakan menyimpan alasan; pengajuan ditolak dapat disetujui kembali.
4. Setelah disetujui dan akun aktif, Event Owner membuat event DRAF.
5. Mengisi kategori tiket, panitia internal, rundown, RAB, dan informasi acara.
6. Mengajukan event untuk moderasi.
7. Admin menyetujui/menolak; event yang disetujui dapat diterbitkan oleh owner.
8. Owner memantau peserta, pembayaran, check-in, dan analitik; owner dapat membatalkan event sesuai status dan workflow.

Event Owner tidak boleh mengakses resource event milik owner lain. `assertOwnsEvent()`/ownership query harus dipakai untuk endpoint resource event.

## Admin flow

- Memantau dashboard dan antrean event.
- Meninjau pengajuan akun Event Owner, menyetujui/menolak, dan melihat histori keputusan.
- Menangguhkan/mengaktifkan akun secara terpisah dari status pengajuan.
- Memoderasi event dan meninjau log.
- Melihat feed notifikasi admin turunan dari event submission, pengajuan akun, penyelenggara baru, dan laporan mingguan.

## Aturan bisnis terimplementasi

### BR-TKT-001 — Satu akun peserta satu tiket per event

P0 migration 014 menambahkan partial unique index pada `(event_id, user_id)` untuk status `AKTIF`, `MENUNGGU_PEMBAYARAN`, dan `SUDAH_PAKAI`. Status `BATAL` tidak memblokir pendaftaran ulang. Jangan mengubah aturan menjadi pembelian multi-peserta.

### BR-TKT-002 — Kuota

Kuota event dan alokasi kategori divalidasi server-side. Pendaftaran dan alokasi kategori menggunakan row locking/transaction di backend. Perubahan frontend tidak boleh dianggap sebagai sumber harga atau kuota yang otoritatif.

### BR-EVT-001 — Event lifecycle

Status: `DRAF`, `MENUNGGU_TINJAUAN`, `DISETUJUI`, `TERBIT`, `DITOLAK`, `SELESAI`, `BATAL`. `PUBLISHED` adalah nilai legacy yang dinormalisasi ke `TERBIT` pada kode yang memakai `EventStatus`. Event yang dibatalkan/selesai adalah terminal menurut workflow.

### BR-PAY-001 — Pembayaran

Status payment: `MENUNGGU`, `BERHASIL`, `KEDALUWARSA`, `DIBATALKAN`. Status tiket: `AKTIF`, `MENUNGGU_PEMBAYARAN`, `SUDAH_PAKAI`, `BATAL`. P0 menjaga satu order per ticket. Pembatalan event tidak boleh berpura-pura melakukan refund gateway; payment `BERHASIL` dipertahankan sampai proses refund nyata tersedia.

### BR-ROLE-001 — Hak akses

Role `USER`, `EVENT_OWNER`, `ADMIN` tetap berlaku. Owner hanya dapat mengelola event sendiri. Suspend account menggunakan `users.is_active` dan `alasan_suspensi`, tidak mengubah `status_pengajuan`.

### Onboarding Event Owner

Status pengajuan `MENUNGGU`, `DISETUJUI`, `DITOLAK`. Status pengajuan tidak menggantikan status aktif/suspend. Keputusan terbaru dapat mengubah status login; histori keputusan disimpan di `account_application_logs` sejak migration 017. Data sebelum migration hanya di-backfill sebagai status terakhir yang tersedia, bukan rekonstruksi histori lengkap.

### Rundown dan PIC

UI wizard saat ini menolak jadwal yang tumpang tindih; endpoint API P2 juga menolak overlap dan memvalidasi waktu `HH.MM`. Nama PIC disalin ke `pic_nama_snapshot` agar rundown tetap memiliki konteks ketika record panitia dihapus.

### Check-in

Scanner memvalidasi QR, status tiket, event, dan ownership. Check-in sukses dicatat satu kali per ticket pada `ticket_checkin_logs`; data historis check-in sebelum migration 015 tidak otomatis direkonstruksi.

## Pending decisions / gaps

- Refund payment gateway dan notifikasi refund belum tersedia.
- Email notifikasi keputusan akun/event dan notifikasi peserta belum menjadi layanan delivery terjamin; Brevo API yang belum dikonfigurasi berarti email tidak terkirim.
- Scheduler yang mengubah event `TERBIT` menjadi `SELESAI` belum tersedia walaupun status transition system mendefinisikan status selesai.
- Retensi dan masa arsip audit log belum ditetapkan.
- Penghapusan event DRAF saat ini menghapus data turunannya melalui FK cascade; kebijakan retensi draft perlu disepakati bila histori draft harus dipertahankan.
- Apakah event multi-hari perlu menerima rundown lintas tanggal belum dinyatakan oleh schema rundown yang menyimpan jam sebagai string; saat ini hanya validasi rentang jam per hari yang ada.


## Catatan comprehensive hardening final

Lihat [laporan Prioritas 2](priority-2-system-optimization.md) dan [environment final](environment.md). Migration terakhir 022, tanpa migration baru pada kedua prioritas. Gunakan `bin/health.php`, `bin/storage-audit.php`, `bin/maintenance-cleanup.php` untuk operasi, dan jalankan test murni `php bin/test-system-optimization.php` sebelum deploy. Aturan check-in tetap 60 menit sebelum mulai sampai sebelum selesai; pembayaran sandbox hanya opt-in nonproduction. Lokasi pengajuan tidak menjadi lokasi resmi sebelum approval. Media pada `assets/uploads` memerlukan volume persisten.
