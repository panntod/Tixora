# API reference

Base path: `/api`. Route source of truth: `api/index.php`. `{id}` berarti UUID resource yang sesuai. Request mutasi dari sesi login harus mengirim CSRF token melalui `X-CSRF-Token` atau field form `csrf_token`.

## Authentication dan response

| Kelompok | Authentication | Authorization |
|---|---|---|
| `/auth/*` | Login/register publik; logout memakai sesi | Tidak membuat role ADMIN dari registrasi publik |
| `GET /user/events` dan `/user/events/{id}` | Publik | Hanya event `TERBIT` |
| `/user/register-event`, `update-profile`, `change-password` | Sesi | USER; controller memeriksa role pada action |
| `/owner/*` | Sesi | EVENT_OWNER; resource event diverifikasi terhadap owner aktif |
| `/admin/*` | Sesi | ADMIN |
| `/scanner/scan` | Sesi | EVENT_OWNER pemilik event atau ADMIN |

### Response yang kompatibel

Sebagian besar controller saat ini mengembalikan envelope lama:

```json
{
  "success": true,
  "message": "Berhasil.",
  "data": {}
}
```

Endpoint yang telah diberi pagination menambahkan `meta`:

```json
{
  "success": true,
  "message": "Data berhasil diambil.",
  "data": [],
  "meta": { "page": 1, "per_page": 25, "total": 100, "total_pages": 4 }
}
```

`ApiResponse` mendukung bentuk error dengan `error.code` dan `error.details`. Bentuk tersebut dipakai oleh error router/CSRF dan uncaught exception; controller lama belum seluruhnya memakai helper ini. Frontend harus tetap membaca `success` dan `message`, dan tidak boleh menganggap `error` selalu tersedia.

### HTTP status yang ditemukan/dipakai

| Status | Makna umum |
|---|---|
| 200 | GET/aksi berhasil |
| 201 | Resource baru dibuat |
| 400 | Input tidak valid |
| 401 | Belum login |
| 403 | Role/CSRF ditolak |
| 404 | Resource/route tidak ditemukan |
| 405 | Method tidak didukung oleh route yang dikenal (P2 router) |
| 409 | Konflik state/kuota/duplikasi |
| 429 | Rate limit pada alur autentikasi tertentu |
| 500 | Kesalahan internal |

204, 422, dan 503 belum menjadi kontrak yang konsisten. Beberapa controller masih menggunakan 400 untuk validasi domain; jangan mengasumsikan seluruh validasi telah berpindah ke 422.

## Endpoint inventory

### Auth

| Method | Endpoint | Role | Request body / parameter | Deskripsi |
|---|---|---|---|---|
| POST | `/api/auth/register` | Public | `nama`, `email`, `password`, `role_id` opsional | Registrasi USER atau pengajuan EVENT_OWNER; ADMIN tidak dapat dibuat publik |
| POST | `/api/auth/login` | Public | `email`, `password` | Login, cek status akun/pengajuan, rate limit |
| POST | `/api/auth/logout` | Session | Tidak ada body wajib | Mengakhiri session |

### User

| Method | Endpoint | Role | Request body / parameter | Deskripsi |
|---|---|---|---|---|
| GET | `/api/user/events` | Public | Query: `search`, `kategori`, `sortBy=terbaru\|terdekat`, `page`, `per_page` | Event publik; default 24 per halaman, max 100 |
| GET | `/api/user/events/{id}` | Public | Path UUID | Detail event publik |
| POST | `/api/user/register-event` | USER | `event_id`, `ticket_category_id`, `no_whatsapp`, `institusi` | Pendaftaran tiket; validasi harga/kuota/status di server |
| POST | `/api/user/update-profile` | USER | `nama`, `no_whatsapp`, `institusi` | Perbarui profil |
| POST | `/api/user/change-password` | USER | `kata_sandi_lama`, `kata_sandi_baru` | Ganti password |

### Event Owner

| Method | Endpoint | Role | Request body / parameter | Deskripsi |
|---|---|---|---|---|
| GET | `/api/owner/dashboard` atau `/api/owner/summary` | EVENT_OWNER | — | Ringkasan dashboard |
| GET | `/api/owner/events` | EVENT_OWNER | Query `status`, `search`, `page`, `per_page` | Daftar event milik owner; default 25, max 100; response memiliki `meta` pagination |
| POST | `/api/owner/events` | EVENT_OWNER | `judul_event`, `deskripsi`, `kategori`, `kuota`, `tanggal_mulai`, `tanggal_selesai`, `nama_tempat`, `kota`, `banner_url` | Buat draft event |
| PATCH | `/api/owner/submit-event/{id}` | EVENT_OWNER | — | Ajukan event untuk review |
| GET | `/api/owner/event-detail/{id}` | EVENT_OWNER | Path UUID | Ringkasan event |
| GET | `/api/owner/event-tickets/{id}` | EVENT_OWNER | Path UUID | Kategori tiket/event tickets |
| GET | `/api/owner/event-rundowns/{id}` | EVENT_OWNER | Path UUID | Daftar rundown |
| GET | `/api/owner/event-rab/{id}` | EVENT_OWNER | Path UUID | Daftar dan total RAB |
| GET | `/api/owner/event-committees/{id}` | EVENT_OWNER | Path UUID | Daftar panitia |
| GET | `/api/owner/event-logs/{id}` | EVENT_OWNER | Path UUID | Riwayat pengajuan event |
| GET | `/api/owner/analytics/{id}` | EVENT_OWNER | Path UUID | Analitik event |
| PUT/PATCH | `/api/owner/update-event/{id}` | EVENT_OWNER | Field event yang diubah | Update event |
| POST | `/api/owner/ticket-category/{id}` | EVENT_OWNER | `nama_kategori`, `harga`, `kuota`, `mulai_jual`, `berakhir`, `wajib_ktm` | Tambah kategori tiket |
| POST | `/api/owner/rundown/{id}` | EVENT_OWNER | `waktu_mulai`, `waktu_selesai`, `judul_sesi`, `committee_id`, `pembicara`, `keterangan` | Tambah rundown; waktu harus valid dan tidak overlap |
| POST | `/api/owner/committee/{id}` | EVENT_OWNER | `nama_panitia`, `posisi_jabatan`, `divisi`, `kontak`, `surel` | Tambah panitia |
| PATCH | `/api/owner/committee-update/{id}` | EVENT_OWNER | Field panitia di atas | Update panitia |
| POST/DELETE | `/api/owner/committee-delete/{id}` | EVENT_OWNER | Path UUID | Hapus panitia; snapshot PIC rundown dipertahankan |
| POST/DELETE | `/api/owner/delete-event/{id}` | EVENT_OWNER | Path UUID | Hapus draft event |
| POST | `/api/owner/rab/{id}` | EVENT_OWNER | `kategori`, `rencana`, `realisasi` | Tambah item RAB; nominal non-negatif, maksimal 2 desimal |
| PATCH | `/api/owner/cancel-ticket/{id}` | EVENT_OWNER | Path ticket UUID | Batalkan tiket peserta sesuai aturan |
| PATCH | `/api/owner/withdraw-event/{id}` | EVENT_OWNER | Path UUID | Tarik pengajuan event |
| PATCH | `/api/owner/publish-event/{id}` | EVENT_OWNER | Path UUID | Terbitkan event yang disetujui |
| PATCH | `/api/owner/cancel-event/{id}` | EVENT_OWNER | `alasan_pembatalan` | Batalkan event |
| GET | `/api/owner/participants/{id}` | EVENT_OWNER | Query `page`, `per_page` | Daftar peserta dengan payment/check-in status; default 25, max 100 |

### Admin dan scanner

| Method | Endpoint | Role | Request body / parameter | Deskripsi |
|---|---|---|---|---|
| GET | `/api/admin/stats` | ADMIN | — | Statistik dashboard |
| GET | `/api/admin/event-queue` | ADMIN | Query `status`, `kategori`, `search`, `page`, `per_page` | Antrean event; default 25, max 100 |
| GET | `/api/admin/event-detail/{id}` | ADMIN | Path UUID | Detail event dan data moderasi |
| POST/PATCH | `/api/admin/verify-event/{id}` | ADMIN | `status`, `catatan` atau `alasan_penolakan` | Moderasi event |
| GET | `/api/admin/users` | ADMIN | Query `search`, `page`, `per_page` | Daftar pengguna; default 25, max 100; response tidak menyertakan password hash |
| POST/PATCH | `/api/admin/suspend-user/{id}` | ADMIN | `is_active`, `alasan` | Suspend/activate akun dan tulis audit log |
| GET | `/api/admin/notifications` | ADMIN | Query `filter=semua\|perlu-tindakan\|sistem` | Feed notifikasi admin |
| POST/PATCH | `/api/admin/notifications-read` | ADMIN | — | Tandai semua notifikasi dibaca untuk admin aktif |
| POST | `/api/scanner/scan` | EVENT_OWNER pemilik event / ADMIN | `kode_tiket`, `event_id` opsional | Validasi QR dan check-in |

## Error handling dan kompatibilitas

- Route yang dikenal tetapi method salah mengembalikan 405; path tidak dikenal mengembalikan 404.
- CSRF invalid menghasilkan 403 dan `error.code=CSRF_INVALID`.
- Uncaught exception pada router menghasilkan 500 dengan pesan publik generik; detail exception tidak dikirim ke browser.
- Error yang ditangani di dalam controller masih memiliki format/status beragam. Integrasi frontend perlu memeriksa HTTP status dan `success`, serta fallback ke `message`.
- API pembayaran live/webhook belum terdaftar di router. Alur pembayaran saat ini dikelola oleh halaman dan `PaymentHelper`; jangan mendokumentasikan webhook yang tidak ada.


## Catatan comprehensive hardening final

Lihat [laporan Prioritas 2](priority-2-system-optimization.md) dan [environment final](environment.md). Migration terakhir 022, tanpa migration baru pada kedua prioritas. Gunakan `bin/health.php`, `bin/storage-audit.php`, `bin/maintenance-cleanup.php` untuk operasi, dan jalankan test murni `php bin/test-system-optimization.php` sebelum deploy. Aturan check-in tetap 60 menit sebelum mulai sampai sebelum selesai; pembayaran sandbox hanya opt-in nonproduction. Lokasi pengajuan tidak menjadi lokasi resmi sebelum approval. Media pada `assets/uploads` memerlukan volume persisten.


## Geospatial analytics Admin (v22 + heatmap)

`GET /api/spatial/admin-analytics` — live Admin session required. Parameter `mode` (`events`, `participants`, `occupancy`, `attendance`), `from`, `to` (tanggal mulai, YYYY-MM-DD inklusif), `status` atau `statuses` (CSV status sah; string kosong berarti tidak ada status terpilih), `category`, `city`, `owner_id` (UUID), `organizer`, `search`. Semua opsional. Unknown keys ditolak. Endpoint mengembalikan semua empat indikator sekaligus agar pergantian mode tidak perlu query ulang. `summary` mencakup seluruh hasil filter termasuk lokasi tidak valid; `mapped_summary`, `locations`, `items`, `cities`, `status_counts`, `unmapped_pending` (maks. 50) dan `unmapped_pending_total` tersedia. Batas 2.000 acara: 422 bila melebihi batas. 401 tanpa sesi sah, 403 bukan Admin, 405 metode lain, 422 filter salah, 429 rate limit per sesi, 503 query gagal. Response `Cache-Control: private, no-store`; read-only database, tanpa identitas peserta. Endpoint publik existing dan radius tidak berubah kontraknya. Detail dan contoh lihat [laporan heatmap](heatmap-enhancement.md).
