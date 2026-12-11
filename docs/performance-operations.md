# Performance, notifications, observability, dan logging

## Database/query changes — comprehensive Prioritas 2

`EventMetricsHelper` menggunakan predicate kursi berlaku yang sama dengan halaman publik: tiket aktif/dipakai, atau pending dengan payment MENUNGGU dan deadline efektif belum berlalu. Soft-deleted tidak dihitung. `ownerSummary` mengagregasi status event dan kursi; `eventSummary` memakai FILTER aggregate; `categories` memakai grouped join (satu payment per ticket dijamin constraint existing). Pendapatan merupakan gross pembayaran BERHASIL, termasuk histori tiket dibatalkan; bukan refund atau pendapatan bersih. Kategori historis tanpa FK memakai nama; jika nama ganda, total event merupakan rujukan yang lebih aman.

Daftar Owner/Admin memakai count terkorlasi yang dibatasi event terpilih, bukan agregasi seluruh ticket; ini belum tentu lebih cepat pada setiap distribusi data. Tidak ada klaim peningkatan kecepatan. Dashboard Admin membatasi antrean ke lima row, menghitung user dalam satu query, dan memakai rentang waktu half-open untuk chart/CSV. Pagination existing tetap. Ringkasan API dan UI memakai helper yang sama; response keys dipertahankan.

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
- Nama file upload acak membuat URL gambar berubah ketika file baru diunggah. Tidak ada image transcoding WebP otomatis; format JPEG/PNG/WebP yang diterima tetap disimpan sesuai MIME.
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
| USER/EVENT_OWNER | Email | `MailHelper` hanya mengirim bila Brevo API dan sender dikonfigurasi | Email belum menjadi delivery guarantee/outbox |

Tidak ada klaim bahwa email keputusan akun/event, payment, atau pembatalan event terkirim otomatis pada semua kondisi. Brevo API failure dicatat tanpa menyertakan alamat email penerima ke log.

## Audit log dan operational log

| Aktivitas | Sumber log |
|---|---|
| Moderasi dan perubahan lifecycle event | `event_submission_logs`, `moderation_logs`, `event_status_audit_logs` |
| Keputusan akun penyelenggara | `account_application_logs` (P2) |
| Suspend/activate user | `admin_action_logs` |
| Check-in sukses | `ticket_checkin_logs` (P1) |
| Update event, create kategori tiket, create/update/delete panitia, create/update/delete/reorder rundown, create RAB | `event_owner_action_logs` (P2; ringkasan tanpa kontak pribadi) |
| Request API lambat/error | Structured server log dengan request ID, route key, method, status, durasi |
| Brevo API failure | Structured log tanpa alamat penerima |

Audit log tidak menyimpan password, session ID, QR secret, payment secret, atau token autentikasi. `event_owner_action_logs` menyimpan ringkasan bisnis, bukan kontak pribadi anggota panitia. Retensi audit log belum ditetapkan dan tidak ada job purge otomatis; jangan menghapus audit yang dibutuhkan untuk rekonsiliasi.

## Monitoring dan verifikasi

- API mengirim header `X-Request-ID`.
- Request API dicatat ketika status >=500 atau durasi >=1000 ms; log mencakup route key, method, status, durasi, dan request ID.
- Query-level timing belum diinstrumentasi secara individual.
- Ukur TTFB/response time, payload bytes, query plans, dan aset melalui browser/network + server/DB tooling pada environment testing yang representatif.

## CLI operasi final

`php bin/health.php` membaca backlog dan konfigurasi; `php bin/storage-audit.php` memeriksa media; `php bin/maintenance-cleanup.php --dry-run --limit=1000` baca saja, `--apply` menghapus batch cache/rate-limit lama saja. Retensi audit dan media tidak diotomatisasi. Jadwalkan dengan runtime credentials, tanpa DDL. Lihat DEPLOY dan laporan Prioritas 2.
