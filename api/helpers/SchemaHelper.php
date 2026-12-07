<?php
declare(strict_types=1);

/** Pemeriksaan skema baca-saja; migrasi hanya dijalankan oleh CLI/deployment. */
final class SchemaHelper
{
    public const REQUIRED = '021_database_integrity_hardening.sql';

    public static function requireCurrent(PDO $db): void
    {
        static $checked;
        $checked ??= new WeakMap();
        if (isset($checked[$db])) {
            return;
        }
        try {
            $stmt = $db->prepare('SELECT 1 FROM public.schema_migrations WHERE filename = :filename');
            $stmt->execute(['filename' => self::REQUIRED]);
            if (!$stmt->fetchColumn()) {
                throw new RuntimeException('Migrasi database belum lengkap.');
            }
        } catch (Throwable $e) {
            error_log('[TIXORA] Skema belum siap; jalankan bin/migrate.php.');
            throw new RuntimeException('Layanan basis data belum siap. Silakan hubungi administrator.');
        }
        $checked[$db] = true;
    }
}
