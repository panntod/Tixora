# Dokumentasi TIXORA

Dokumentasi ini mengikuti implementasi source code dan migration yang ada di repository. Jika perilaku UI dan endpoint berbeda, catat sebagai gap dan periksa implementasi terbaru sebelum mengubah aturan bisnis.

| Dokumen | Isi |
|---|---|
| [Arsitektur](architecture.md) | Front controller, API, controller/helper/model, autentikasi, pembayaran, upload, deployment |
| [Database & ERD](database.md) | Tabel, relasi, constraint, indeks penting, urutan migration |
| [Business process & rules](business-process.md) | Alur USER, EVENT_OWNER, ADMIN, status dan aturan bisnis |
| [API reference](api.md) | Endpoint yang benar-benar terdaftar di `api/index.php`, method, role, body dan response |
| [Environment](environment.md) | Environment variable, default, kebutuhan production |
| [Performance, notifications & logging](performance-operations.md) | Pagination, query patterns, cache aset, feed admin dan audit log |
| [Development & migration guide](development.md) | Cara menambah route/fitur, menjalankan test dan migration |
| [Team guide](team-guide.md) | Peta modul, pola kolaborasi tim lima orang dan checklist review |

## Aturan dokumentasi

- Migration adalah sumber utama untuk struktur database; jangan mengasumsikan schema live sama dengan file lokal sebelum memeriksa `schema_migrations`.
- Endpoint harus terdaftar di `api/index.php` sebelum didokumentasikan sebagai endpoint aktif.
- Tidak ada nama anggota atau pembagian tugas individu yang diasumsikan di dokumen tim.
- Status pembayaran live belum tersedia sebagai integrasi payment gateway; mode sandbox hanya untuk development/testing.
- Keputusan bisnis yang belum memiliki implementasi atau persetujuan ditandai sebagai *pending decision*.
