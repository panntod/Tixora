<?php
declare(strict_types=1);

/** Pemeriksaan skema baca-saja; migrasi hanya dijalankan oleh CLI/deployment. */
final class SchemaHelper
{
    public const REQUIRED = '022_event_location_editing.sql';

    public static function requireCurrent(PDO $db): void
    {
        static $checked;
        $checked ??= new WeakMap();
        if (isset($checked[$db])) {
            return;
        }
        try {
            $files = glob(__DIR__ . '/../migrations/[0-9][0-9][0-9]_*.sql') ?: [];
            $expected = array_values(array_filter(array_map('basename', $files), static fn($name) => !str_starts_with($name, '000_') && strcmp($name, self::REQUIRED) <= 0));
            sort($expected);
            $applied = $db->query('SELECT filename FROM public.schema_migrations ORDER BY filename')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array(self::REQUIRED, $expected, true) || $applied !== $expected) {
                throw new RuntimeException('Migrasi database belum lengkap.');
            }
        } catch (Throwable $e) {
            error_log('[TIXORA] Skema belum siap; jalankan bin/migrate.php.');
            throw new RuntimeException('Layanan basis data belum siap. Silakan hubungi administrator.');
        }
        $checked[$db] = true;
    }
}
