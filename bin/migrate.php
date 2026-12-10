<?php
declare(strict_types=1);

/** Migrasi CLI berurutan; gunakan koneksi PostgreSQL direct, bukan transaction pooler. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../api/config/Database.php';

// Advisory lock bersifat session-level; endpoint Neon -pooler tidak menjamin sesi tetap.
$url = ConfigHelper::raw('DATABASE_URL');
$host = $url ? (string) parse_url($url, PHP_URL_HOST) : (string) ConfigHelper::raw('DB_HOST');
if (str_contains(strtolower($host), '-pooler.')) {
    fwrite(STDERR, "[ERROR] Gunakan DATABASE_URL direct Neon untuk migration.\n");
    exit(1);
}
$through = $argv[1] ?? '';
if ($through !== '' && $through !== '--through=020') {
    fwrite(STDERR, "Pemakaian: php bin/migrate.php [--through=020 untuk database referensi terisolasi]\n"); exit(1);
}
$pdo = Database::getInstance()->getConnection();
$locked = false;
$exitCode = 0;
try {
    $pdo->exec('SET search_path TO public, pg_catalog');
    $pdo->exec('SELECT pg_advisory_lock(727274)');
    $locked = true;
    $files = glob(__DIR__ . '/../api/migrations/[0-9][0-9][0-9]_*.sql') ?: [];
    sort($files);
    $files = array_values(array_filter($files, static fn($f) => !str_starts_with(basename($f), '000_')));
    $names = array_map('basename', $files);
    // Jangan menjalankan 001–020 ulang pada skema lama yang ledger-nya hilang/kosong.
    $pdo->beginTransaction();
    $pdo->exec('CREATE TABLE IF NOT EXISTS public.schema_migrations (filename VARCHAR(255) PRIMARY KEY, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
    $applied = $pdo->query('SELECT filename FROM public.schema_migrations ORDER BY filename')->fetchAll(PDO::FETCH_COLUMN);
    if ($applied !== array_slice($names, 0, count($applied))) {
        throw new RuntimeException('Riwayat migration tidak berurutan atau tidak dikenal. Verifikasi baseline; jangan menjalankan ulang migration historis.');
    }
    if (!$applied && $pdo->query("SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema='public' AND table_name IN ('roles','users','events','tickets','payments'))")->fetchColumn()) {
        throw new RuntimeException('Skema TIXORA sudah ada tetapi ledger kosong. Verifikasi baseline 001–020 terlebih dahulu; jangan reset database.');
    }
    if ($applied && !in_array('022_event_location_editing.sql',$applied,true) && $pdo->query("SELECT to_regclass('public.event_location_requests') IS NOT NULL")->fetchColumn()) throw new RuntimeException('Skema 022 ada tanpa ledger; audit baseline sebelum melanjutkan.');
    if ($applied && !in_array('021_database_integrity_hardening.sql',$applied,true) && $pdo->query("SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema='public' AND table_name='tickets' AND column_name='harga_saat_daftar')")->fetchColumn()) throw new RuntimeException('Skema 021 ada tanpa ledger; audit baseline sebelum melanjutkan.');
    // Sinyal baseline 020 telah terbentuk tetapi riwayatnya hilang sebagian.
    if ($applied && !in_array('020_spatial_event_locations.sql', $applied, true)
        && $pdo->query("SELECT to_regclass('public.spatial_geocode_cache') IS NOT NULL")->fetchColumn()) {
        throw new RuntimeException('Skema spasial sudah ada tetapi migration 020 tidak tercatat. Audit ledger sebelum melanjutkan.');
    }
    if ($through === '--through=020' && in_array('021_database_integrity_hardening.sql', $applied, true)) {
        throw new RuntimeException('Database sudah versi 021; opsi referensi tidak berlaku.');
    }
    $pdo->commit();
    foreach ($files as $file) {
        $name = basename($file);
        if ($through === '--through=020' && substr($name,0,3) > '020') { break; }
        if (in_array($name, $applied, true)) {
            echo "[SKIP] $name sudah diaplikasikan.\n";
            continue;
        }
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException("Tidak bisa membaca $name");
        }
        if ($name === '001_database.sql') {
            // Pertahankan file historis byte-for-byte, tetapi provisioning baru hanya skema + roles.
            $marker = '-- SEED DATA AWAL (AKUN DEMO & SAMPLE EVENT SIAP PAKAI)';
            if (substr_count($sql, $marker) !== 1) {
                throw new RuntimeException('Penanda seed migration 001 berubah; provisioning dihentikan.');
            }
            $sql = substr($sql, 0, strpos($sql, $marker));
        }
        $pdo->beginTransaction();
        try {
            $pdo->exec($sql);
            $ins = $pdo->prepare('INSERT INTO public.schema_migrations (filename) VALUES (?)');
            $ins->execute([$name]);
            $pdo->commit();
            echo "[OK] $name diaplikasikan.\n";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw new RuntimeException("$name gagal: " . $e->getMessage(), 0, $e);
        }
    }
    echo "=== Semua migrasi berhasil diaplikasikan! ===\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    if ($locked) {
        try { $pdo->exec('SELECT pg_advisory_unlock(727274)'); }
        catch (Throwable $e) { $exitCode = 1; }
    }
}
exit($exitCode);
