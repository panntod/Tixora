<?php
declare(strict_types=1);
require_once __DIR__.'/PaymentHelper.php';

/** Read-only metrics. Live seats use the same predicate as public registration views. */
final class EventMetricsHelper
{
    public static function ownerSummary(PDO $db, string $id): array
    {
        $sql = "WITH owned AS (SELECT id,status_verifikasi,tanggal_mulai FROM events WHERE owner_id=:id AND deleted_at IS NULL),
          event_counts AS (SELECT COUNT(*) AS total_acara, COUNT(*) FILTER (WHERE status_verifikasi='TERBIT') AS acara_terbit,
              COUNT(*) FILTER (WHERE status_verifikasi='DRAF') AS draft_count,
              COUNT(*) FILTER (WHERE status_verifikasi='MENUNGGU_TINJAUAN') AS pending_count FROM owned),
          seats AS (SELECT COUNT(*) AS total_pendaftar FROM owned ev JOIN tickets t ON t.event_id=ev.id
              LEFT JOIN payments p ON p.ticket_id=t.id WHERE ".PaymentHelper::OCCUPIED_SQL.")
          SELECT * FROM event_counts CROSS JOIN seats";
        $stmt=$db->prepare($sql); $stmt->execute(['id'=>$id]);
        return array_map('intval',$stmt->fetch(PDO::FETCH_ASSOC) ?: []);
    }

    /** Correlated aggregation, scoped to the selected event (alias supplied internally only). */
    public static function seatCountSql(): string
    {
        return '(SELECT COUNT(*) FROM tickets t JOIN events ev ON ev.id=t.event_id LEFT JOIN payments p ON p.ticket_id=t.id WHERE t.event_id=e.id AND '.PaymentHelper::OCCUPIED_SQL.')';
    }

    public static function eventSummary(PDO $db, string $id): array
    {
        $occupied=PaymentHelper::OCCUPIED_SQL;
        $stmt=$db->prepare("SELECT COUNT(t.id) FILTER (WHERE $occupied) AS pendaftar,
             COUNT(t.id) FILTER (WHERE $occupied AND t.status_tiket='MENUNGGU_PEMBAYARAN') AS menunggu,
             COUNT(t.id) FILTER (WHERE t.status_tiket='SUDAH_PAKAI' AND t.status_kehadiran IS TRUE) AS hadir,
             COALESCE(SUM(p.jumlah) FILTER (WHERE p.status='BERHASIL'),0) AS pendapatan,
             COALESCE(SUM(p.jumlah) FILTER (WHERE $occupied AND p.status='MENUNGGU'),0) AS tertunda
           FROM events ev JOIN tickets t ON t.event_id=ev.id LEFT JOIN payments p ON p.ticket_id=t.id
           WHERE ev.id=:id AND ev.deleted_at IS NULL");
        $stmt->execute(['id'=>$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public static function categories(PDO $db, string $id): array
    {
        $occupied=PaymentHelper::OCCUPIED_SQL;
        $stmt=$db->prepare("SELECT tc.id, tc.nama_kategori, tc.kuota, tc.wajib_ktm, tc.harga,
             COUNT(t.id) FILTER (WHERE $occupied) AS terjual,
             COALESCE(SUM(p.jumlah) FILTER (WHERE p.status='BERHASIL'),0) AS pendapatan
           FROM ticket_categories tc JOIN events ev ON ev.id=tc.event_id
           LEFT JOIN tickets t ON t.event_id=tc.event_id AND (t.ticket_category_id=tc.id OR
             (t.ticket_category_id IS NULL AND t.jenis_tiket=tc.nama_kategori))
           LEFT JOIN payments p ON p.ticket_id=t.id
           WHERE tc.event_id=:id AND ev.deleted_at IS NULL
           GROUP BY tc.id ORDER BY tc.created_at ASC,tc.nama_kategori ASC,tc.id ASC");
        $stmt->execute(['id'=>$id]); return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function quotaRemaining(int $quota, int $occupied): int
    { return max(0,$quota-$occupied); }
}
