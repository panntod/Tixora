# Performance, notifications, observability, dan logging

## Database/query changes P2

Perubahan query yang dilakukan pada P2:

### Contoh query sebelum/sesudah

**Daftar event dan jumlah pendaftar**

Sebelum (correlated subquery per event):

```sql
SELECT e.*,
       (SELECT COUNT(*) FROM tickets t
        WHERE t.event_id = e.id AND t.status_tiket <> 'BATAL') AS total_pendaftar
FROM events e
WHERE e.owner_id = :owner_id
ORDER BY e.created_at DESC;
```

Sesudah (aggregate join, lalu pagination):

```sql
SELECT e.*, COALESCE(tc.total_pendaftar, 0) AS total_pendaftar
FROM events e
LEFT JOIN (
    SELECT event_id, COUNT(*) AS total_pendaftar
    FROM tickets
    WHERE status_tiket <> 'BATAL'
    GROUP BY event_id
) tc ON tc.event_id = e.id
WHERE e.owner_id = :owner_id
ORDER BY e.created_at DESC, e.id DESC
LIMIT :limit OFFSET :offset;
```

**Event discovery** menerapkan pola serupa untuk `total_pendaftar` dan `MIN(ticket_categories.harga)` melalui dua grouped subquery yang digabung berdasarkan `event_id`. Penghitungan total records untuk pagination dipisah dari query halaman agar hasil tidak terduplikasi oleh JOIN.

**Catatan akurasi:** agregasi ticket dan payment tidak digabung ke satu JOIN datar apabila dapat menggandakan baris ticket/payment. `EventLayout::stats()` menggunakan CTE terpisah untuk mencegah fan-out; query kategori menghitung tiket dan pembayaran pada agregasi terpisah.

- Event discovery API, halaman jelajah, dan landing page memakai agregasi grouped untuk total pendaftar dan harga minimum, bukan dua correlated subquery per event.
- `AdminController::getEventQueue()` memakai grouped ticket count, count query untuk pagination, dan `LIMIT/OFFSET` yang dibatasi.
- `AdminController::getAllUsers()` memakai explicit column projection (tidak mengambil `password` hash), pencarian, pagination, dan metadata.
- Halaman Admin Pengguna, Antrean Acara, Penyelenggara, dan Permohonan Akun diberi pagination.
- Halaman Penyelenggara memakai aggregate join untuk jumlah event/pendaftar per owner, bukan correlated subquery per owner.
- `OwnerController::getMyEvents()` memakai aggregate join.
- `EventLayout::stats()` menggabungkan ringkasan tiket dan payment dalam satu query CTE; `categories()` memakai grouped CTE.
- `OwnerController::getEventAnalytics()` menggabungkan agregasi tiket dan RAB dalam satu query dan mengganti correlated category count dengan grouped join.
- `AdminNotificationHelper` memakai window functions untuk urutan dan latest submission, bukan correlated count/max untuk setiap feed row.
- Endpoint peserta Event Owner mendapat pagination dan field operasional yang dibutuhkan saja.
- Laporan CSV Admin mengagregasi tiket/kehadiran dan RAB per event melalui CTE terpisah, menghindari correlated aggregate per event serta mencegah fan-out antar tabel.
- Riwayat pendaftaran dan daftar tiket peserta menggunakan filter/status counts di SQL, `LATERAL` untuk payment terakhir, dan pagination; tidak lagi mengambil seluruh histori untuk mengelompokkan di PHP.
- Halaman detail dan pendaftaran event membatasi aggregate ticket pada event yang sedang dibuka.

### Batas bukti performa

Tidak tersedia PostgreSQL testing database/`psql` saat implementasi. Oleh karena itu:

- `EXPLAIN ANALYZE`, `BUFFERS`, row estimate, execution time, cache hit, dan perbandingan sebelum/sesudah **NOT RUN**.
- Tidak ada angka peningkatan performa yang diklaim.
- Migration 017 menambahkan index partial untuk antrean akun, composite index untuk event submission, ticket event/status/waktu, ticket user/created time, event owner/status/created time, user role/created time, dan account history. Index duplikat pada `payments(ticket_id,status)` sengaja tidak dibuat karena unique index P0 `payments(ticket_id)` sudah menjadi access path untuk lookup satu payment per ticket.
- Index P2 dipetakan ke filter/order/query yang ditemukan; periksa selektivitas, ukuran index, write overhead, dan manfaat aktual pada database sebelum menyatakan optimal.
- Untuk benchmark, gunakan snapshot dataset yang sama, warm/cold cache dicatat, jalankan minimal beberapa kali, simpan median dan `EXPLAIN (ANALYZE, BUFFERS, VERBOSE)`.

## Pagination

| Modul | Default | Batas maksimum | Catatan |
|---|---:|---:|---|
| Public event API | 24 | 100 | `page`, `per_page` |
| Admin event queue API | 25 | 100 | Filter status/kategori/search |
| Admin user API | 25 | 100 | Search nama/email |
| Owner participant API | 25 | 100 | Event ownership diverifikasi |
| Admin page: users, event queue, organizers | 25 | 25 | Navigasi halaman server-rendered |
| Event Owner page: acara saya | 12 | 12 | Filter status/search dan pagination server-rendered |
| Admin page: account applications | 20 | 20 | Filter status/role/search dan navigasi server-rendered |
| Owner participant page | 8 | 8 | Filter/search dan export CSV; pagination server-rendered |
| User ticket history (`riwayat-pendaftaran`) | 20 | 20 | Filter group dihitung di SQL; latest payment via LATERAL |
| User ticket list (`tiket-saya`) | 12 | 12 | Filter group dan pagination server-rendered |

Pagination memakai `LIMIT/OFFSET`. Keyset pagination belum diterapkan karena belum ada pengukuran yang menunjukkan kebutuhan. Untuk dataset sangat besar, evaluasi cursor pagination berdasarkan key stabil (`created_at`, `id`).

## Asset dan cache

- `.htaccess` memberi cache 1 jam pada CSS/JS dan 30 hari pada image/font publik.
- `assets/uploads/.htaccess` memberi cache 30 hari dan melarang eksekusi script.
- `BannerHelper` menggunakan `loading="lazy"` dan `decoding="async"` pada banner layout card/thumb; banner detail/hero tidak ditunda.
- Upload dibatasi 2 MB (existing), MIME/header divalidasi, dan P2 membatasi dimensi maksimal 6000×6000 serta 20 megapiksel.
- Nama file upload acak membuat URL gambar tidak berubah ketika file baru diunggah. Tidak ada image transcoding WebP otomatis; format JPEG/PNG/WebP yang diterima tetap disimpan sesuai MIME.
- Tidak ada shared cache aplikasi untuk data event/session/payment. Redis belum diperlukan; data privat dan dashboard tidak dimasukkan ke shared cache.

## Notification inventory

| Aktor | Peristiwa | Mekanisme aktual | Catatan |
|---|---|---|---|
| ADMIN | Event menunggu review/revisi | Feed turunan dari `event_submission_logs` dan event state | Feed tidak menggandakan event notification rows |
| ADMIN | Pengajuan akun penyelenggara baru | Feed turunan dari users berstatus MENUNGGU | Tidak membuat row notifikasi duplikat |
| ADMIN | Penyelenggara baru dan laporan mingguan | Feed turunan oleh `AdminNotificationHelper` | Window waktu dibatasi helper |
| ADMIN | Mark all read | `admin_notification_state.last_read_at` per admin | Filter feed tidak mengubah status baca |
| EVENT_OWNER | Status pengajuan akun/event | Halaman status dan login response | In-app inbox terpisah belum tersedia |
| USER | Status tiket/pembayaran | Halaman pendaftaran, pembayaran, tiket digital, riwayat | In-app inbox terpisah belum tersedia |
| USER/EVENT_OWNER | Email | `MailHelper` hanya mengirim bila SMTP dikonfigurasi | Email belum menjadi delivery guarantee/outbox |

Tidak ada klaim bahwa email keputusan akun/event, payment, atau pembatalan event terkirim otomatis pada semua kondisi. SMTP failure dicatat tanpa menyertakan alamat email penerima ke log.

## Audit log dan operational log

| Aktivitas | Sumber log |
|---|---|
| Moderasi dan perubahan lifecycle event | `event_submission_logs`, `moderation_logs`, `event_status_audit_logs` |
| Keputusan akun penyelenggara | `account_application_logs` (P2) |
| Suspend/activate user | `admin_action_logs` |
| Check-in sukses | `ticket_checkin_logs` (P1) |
| Update event, create kategori tiket, create/update/delete panitia, create/update/delete/reorder rundown, create RAB | `event_owner_action_logs` (P2; ringkasan tanpa kontak pribadi) |
| Request API lambat/error | Structured server log dengan request ID, route key, method, status, durasi |
| SMTP failure | Structured log tanpa alamat penerima |

Audit log tidak menyimpan password, session ID, QR secret, payment secret, atau token autentikasi. `event_owner_action_logs` menyimpan ringkasan bisnis, bukan kontak pribadi anggota panitia. Retensi audit log belum ditetapkan dan tidak ada job purge otomatis; jangan menghapus audit yang dibutuhkan untuk rekonsiliasi.

## Monitoring dan verifikasi

- API mengirim header `X-Request-ID`.
- Request API dicatat ketika status >=500 atau durasi >=1000 ms; log mencakup route key, method, status, durasi, dan request ID.
- Query-level timing belum diinstrumentasi secara individual.
- Ukur TTFB/response time, payload bytes, query plans, dan aset melalui browser/network + server/DB tooling pada environment testing yang representatif.
