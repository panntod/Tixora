# Team guide — project kelompok lima orang

Dokumen ini memberi peta modul dan contoh pembagian koordinasi. Tidak menetapkan nama anggota atau penanggung jawab individu karena informasi tersebut belum tersedia.

## Peta modul dan entry points

| Area | File utama | Ketergantungan |
|---|---|---|
| Routing & shared auth | `index.php`, `api/index.php`, `api/helpers/AuthHelper.php`, `ViewHelper.php` | Semua modul |
| USER & ticketing | `pages/user/`, `api/controllers/UserController.php`, `api/models/Ticket.php`, `PaymentHelper.php` | Events, categories, tickets, payments |
| Event Owner operations | `pages/event-owner/`, `api/controllers/OwnerController.php`, `EventWorkflowHelper.php`, `EventOperationsHelper.php` | Events, committees, rundowns, RAB, tickets |
| ADMIN & moderation | `pages/admin/`, `api/controllers/AdminController.php`, `AdminNotificationHelper.php` | Users, event logs, moderation, reports |
| Scanner & audit | `pages/event-owner/scan-tiket*`, `ScannerController.php`, `Ticket.php`, `TicketLinkHelper.php` | Tickets, event ownership, check-in logs |
| Database & deployment | `api/migrations/`, `bin/migrate.php`, `Database.php`, `Dockerfile`, `docker/`, `DEPLOY.md` | Semua modul |
| Documentation & QA | `docs/`, `tests/` | Semua modul |

## Contoh pembagian area (bukan assignment nama)

1. Area peserta, autentikasi, ticketing, dan pembayaran.
2. Area Event Owner: event creation, kategori tiket, panitia, rundown, RAB.
3. Area Admin: onboarding akun, moderasi, dashboard, laporan, notifikasi.
4. Area database, API contract, security, performance, dan deployment.
5. Area integrasi UI, QA, regression, dokumentasi, dan release coordination.

Setiap anggota tetap perlu review silang pada boundary modul; satu fitur dapat menyentuh lebih dari satu area.

## Standar kode

- Nama class `PascalCase`; method/variable `camelCase`; migration `NNN_snake_case.sql`.
- SQL menggunakan prepared statement PDO; jangan menggabungkan input user ke SQL string selain angka pagination yang sudah di-clamp.
- Validasi domain dilakukan server-side.
- Mutasi multi-tabel harus memakai transaction dengan urutan lock konsisten.
- Resource Event Owner selalu dicek berdasarkan `owner_id`, bukan hanya UUID yang dikirim browser.
- Jangan mengirim password hash, token, secret, session ID, atau data pribadi yang tidak diperlukan ke response/log.
- Perubahan schema wajib disertai migration, dokumentasi, dan bukti pengujian.

## Git dan code review checklist

- [ ] Branch terpisah dan commit Conventional Commit.
- [ ] Tidak ada `.env`, credential, QR/payment secret, dump, cache, atau log.
- [ ] Business rule (satu akun satu tiket per event, kuota, status event/payment, RBAC) tidak berubah tanpa keputusan.
- [ ] Ownership, auth, CSRF, validation, dan HTTP status diperiksa.
- [ ] Transaksi rollback pada error dan audit log dibuat secara konsisten.
- [ ] Query punya batas/pagination jika list dapat tumbuh.
- [ ] Frontend kompatibel dengan response contract.
- [ ] Migration additive/idempotent atau memiliki prosedur recovery yang jelas.
- [ ] Unit, integration, dan regression test dijalankan; NOT RUN ditulis jujur.
- [ ] Dokumentasi API, schema, business process, dan deployment diperbarui.

## Koordinasi perubahan database

- Satu migration per perubahan logis.
- Nomor migration ditetapkan bersama sebelum merge.
- Jangan membuat dua branch dengan nomor migration sama tanpa koordinasi.
- Rebase/merge migration dengan memeriksa urutan, FK, index, dan nama constraint.
- Perubahan produksi harus punya backup dan rencana recovery.


## Catatan comprehensive hardening final

Lihat [laporan Prioritas 2](priority-2-system-optimization.md) dan [environment final](environment.md). Migration terakhir 022, tanpa migration baru pada kedua prioritas. Gunakan `bin/health.php`, `bin/storage-audit.php`, `bin/maintenance-cleanup.php` untuk operasi, dan jalankan test murni `php bin/test-system-optimization.php` sebelum deploy. Aturan check-in tetap 60 menit sebelum mulai sampai sebelum selesai; pembayaran sandbox hanya opt-in nonproduction. Lokasi pengajuan tidak menjadi lokasi resmi sebelum approval. Media pada `assets/uploads` memerlukan volume persisten.
