# Database schema dan ERD

Dokumen ini merangkum schema yang didefinisikan pada migration repository. Database live tetap harus diverifikasi melalui `schema_migrations`, `information_schema`, `pg_constraint`, dan `pg_indexes` sebelum operasi produksi.

## ERD ringkas

```mermaid
erDiagram
    ROLES ||--o{ USERS : role_id
    USERS ||--o{ EVENTS : owner_id
    EVENTS ||--o{ TICKET_CATEGORIES : event_id
    EVENTS ||--o{ TICKETS : event_id
    USERS ||--o{ TICKETS : user_id
    TICKET_CATEGORIES o|--o{ TICKETS : ticket_category_id
    TICKETS ||--o| PAYMENTS : ticket_id
    EVENTS ||--o{ COMMITTEES : event_id
    EVENTS ||--o{ RUNDOWNS : event_id
    COMMITTEES o|--o{ RUNDOWNS : committee_id
    EVENTS ||--o{ RAB_DETAILS : event_id
    EVENTS ||--o{ EVENT_SUBMISSION_LOGS : event_id
    EVENTS ||--o{ MODERATION_LOGS : event_id
    USERS ||--o{ MODERATION_LOGS : admin_id
    USERS ||--o{ ACCOUNT_APPLICATION_LOGS : user_id
    USERS o|--o{ ACCOUNT_APPLICATION_LOGS : admin_id
    EVENTS ||--o{ EVENT_STATUS_AUDIT_LOGS : event_id
    USERS o|--o{ EVENT_STATUS_AUDIT_LOGS : actor_id
    TICKETS ||--o| TICKET_CHECKIN_LOGS : ticket_id
    EVENTS ||--o{ TICKET_CHECKIN_LOGS : event_id
    USERS ||--o{ TICKET_CHECKIN_LOGS : participant_id
    USERS ||--o{ TICKET_CHECKIN_LOGS : scanned_by
    USERS ||--o| ADMIN_NOTIFICATION_STATE : admin_id
    USERS o|--o{ ADMIN_ACTION_LOGS : admin_id
    USERS o|--o{ EVENT_OWNER_ACTION_LOGS : actor_id
```

`EVENT_OWNER_ACTION_LOGS.event_id` dan target id audit disimpan sebagai referensi historis tanpa FK ke event/target agar jejak tetap ada ketika draft dihapus. `ADMIN_ACTION_LOGS.target_id` juga merupakan referensi target, bukan FK polymorphic.

## Tabel inti

| Tabel | Tujuan dan kolom penting | Relasi / constraint |
|---|---|---|
| `roles` | Master role (`id`, `nama`, `description`) | PK; nama unik |
| `users` | Akun, password hash, kontak, institusi, `role_id`, `is_active`, `alasan_suspensi`; migration 012 menambah status pengajuan dan reviewer; P2 menambah indeks unique `LOWER(email)` | FK `role_id -> roles`; email unik case-sensitive dari 001 dan P2 menambah unique case-insensitive |
| `events` | Data event, owner, jadwal, kuota, status, poster, alasan penolakan/pembatalan | FK `owner_id -> users`; status, kuota, dan urutan tanggal diberi CHECK di 003 |
| `ticket_categories` | Kategori, kuota, harga, periode jual, persyaratan KTM | FK event; harga/kuota non-negatif |
| `tickets` | Tiket peserta, event, kategori snapshot/jenis, status, kode, attendance, waktu daftar | FK event/user; kategori `ON DELETE SET NULL`; status CHECK; P0 partial unique index membatasi satu tiket hidup per akun-event |
| `payments` | Order pembayaran, nominal, metode, status, batas waktu, waktu bayar, snapshot pembeli/harga | FK ticket/user; P0 unique order per ticket; status dan nominal CHECK |
| `committees` | Kontak panitia internal (bukan akun TIXORA) | FK event; nama, jabatan, divisi, kontak, surel, access token |
| `rundowns` | Sesi, waktu, judul, pembicara, keterangan, PIC | FK event; `committee_id ON DELETE SET NULL`; P2 menambah `pic_nama_snapshot` |
| `rab_details` | Item RAB: kategori, rencana, realisasi | FK event; `NUMERIC(12,2)`; nilai non-negatif |
| `event_submission_logs` | Riwayat pengajuan/revisi event | FK event; status, catatan, waktu |
| `moderation_logs` | Keputusan moderasi admin | FK admin; event FK dapat null sesuai migration 006/007 |
| `event_status_audit_logs` | Status event sebelum/sesudah, actor, role, note, waktu | P1 migration 016; FK event RESTRICT, actor SET NULL |
| `account_application_logs` | Riwayat append-only keputusan akun penyelenggara | P2 migration 017; previous/new status, admin, reason, timestamp; existing data hanya dapat di-backfill sebagai status terakhir yang diketahui |
| `admin_action_logs` | Aksi admin seperti suspend/activate dan keputusan administratif | Migration 006; actor, action, target, catatan, metadata JSONB |
| `admin_notification_state` | Waktu terakhir setiap admin menandai semua notifikasi dibaca | Migration 011; satu baris per admin |
| `ticket_checkin_logs` | Check-in sukses per tiket, event, peserta, scanner, timestamp | P1 migration 015; `ticket_id` unik, FK RESTRICT |
| `event_owner_action_logs` | Audit perubahan event, kategori tiket, panitia, rundown, dan RAB | P2 migration 019; actor, action, target, summary JSONB; event id disimpan tanpa FK |
| `password_resets` | Hash token reset, expiry, used_at | Migration 002; token hash unik |
| `rate_limits` | Percobaan login/reset/register dan metadata request | Migration 010; indeks identifier/type/time |
| `schema_migrations` | Nama migration yang sudah diaplikasikan | Dibuat oleh `bin/migrate.php`; PK filename |

## Indeks penting

- `events(owner_id)`, `events(status_verifikasi, tanggal_mulai)`.
- `tickets(event_id)`, `tickets(user_id)`, `tickets(ticket_category_id)`.
- `uq_tickets_one_per_user_event`: partial unique untuk status `AKTIF`, `MENUNGGU_PEMBAYARAN`, `SUDAH_PAKAI`.
- `uq_payments_one_order_per_ticket`: satu payment order per ticket.
- P2 migration 017 menambah composite indexes pada daftar pengajuan, event submission, daftar tiket per event/status/waktu dan per user/created time, daftar event per owner/status, daftar user per role, serta account application history. Index unik P0 pada `payments(ticket_id)` sudah melayani lookup pembayaran per tiket; tidak ditambah indeks duplikat.
- P2 migration 019 menambah indeks event/time dan actor/time untuk audit operasional.

Indeks P2 adalah kandidat berdasarkan filter/order query yang ditemukan; belum ada klaim plan atau peningkatan execution time karena PostgreSQL testing database tidak tersedia pada sesi implementasi. Bandingkan `EXPLAIN (ANALYZE, BUFFERS)` pada dataset representatif sebelum menyimpulkan manfaatnya.

## Urutan migration

`bin/migrate.php` menjalankan file `NNN_*.sql` berurutan dan mencatat nama file di `schema_migrations`. Urutan repository saat ini:

`001` schema dasar → `002` pembayaran/reset password → `003` constraints/index/trigger → `004` hapus role legacy → `005` jadwal penjualan → `006` soft delete/snapshot/admin action log → `007` FK → `008` status legacy → `009` password changed → `010` rate limit → `011` admin notification state → `012` account application → `013` nama penyelenggara event → `014` P0 payment/ticket integrity → `015` P1 check-in audit → `016` P1 event status audit → `017` P2 account history/query indexes → `018` P2 PIC snapshot → `019` P2 event owner audit → `020` PostGIS/cache → `021` integrity hardening → `022` event location editing. Prioritas 1 dan 2 comprehensive hardening tidak menambah migration.

`000_reset_dev.sql` tidak dijalankan oleh migration runner. Jangan menjalankan file reset pada database nyata.

Tabel `spatial_geocode_cache`, `event_location_requests` dan `events.location_revision` berasal dari 020/022. Skema 021 melindungi relasi komposit tiket/kategori/event dan payment/user, snapshot harga, riwayat transaksi serta audit check-in. Lihat migration aktual dan `bin/sql/check_integrity.sql`.
