# Setup lokal (Laragon / XAMPP) — untuk anggota tim

## Prasyarat
- PHP **8.2 atau lebih baru** (versi yang dipakai Apache *dan* terminal harus sama).
- Ekstensi PHP aktif: `pdo_pgsql`, `mbstring`, `openssl`, `fileinfo`, `ctype` (`curl` opsional: email & geocoding).
- PostgreSQL **dengan ekstensi PostGIS** (migrasi 020 membutuhkannya).
- Apache dengan `mod_rewrite` dan `mod_headers`.

## Langkah
1. Taruh folder project di `C:\laragon\www\` (nama folder bebas; alamatnya jadi `http://localhost/NAMA_FOLDER/`).
2. Jalankan PostgreSQL dan Apache (Laragon: **Start All**).
3. Di terminal Laragon, dari folder project:
   ```bash
   php bin/setup-local.php
   ```
   Tekan Enter untuk nilai bawaan; isi `DB_PASSWORD` sesuai PostgreSQL Anda. Skrip akan:
   - membuat/merapikan `.env` (QR secret acak, `TIXORA_PUBLIC_URL`, kredensial DB),
   - membuat database bila belum ada dan menjalankan migrasi 001–022,
   - menjalankan `php bin/check-config.php --database`.
   Tanpa pertanyaan: `php bin/setup-local.php --yes --db-pass=PASSWORD_ANDA`.
4. **Restart Apache**, lalu buka alamat di `TIXORA_PUBLIC_URL`.

## Jika terjadi error
- Saat `APP_ENV=development`, penyebab error 500 **tampil langsung di browser** (kotak merah). Di production pesan ini disembunyikan.
- "TIXORA belum bisa berjalan di server ini" → versi PHP Apache < 8.2 atau ekstensi belum aktif (ikuti pesannya).
- "Origin request tidak diizinkan" → `TIXORA_PUBLIC_URL` tidak cocok dengan alamat browser. Perbaiki di `.env`, restart Apache.
- Perubahan `.env` tidak berpengaruh → ada variabel environment sistem dengan nama sama yang mengalahkan `.env` (skrip setup memperingatkan ini). Hapus variabelnya lalu restart Apache.
- "TIXORA_QR_SECRET belum valid" → jalankan ulang `php bin/setup-local.php`.
