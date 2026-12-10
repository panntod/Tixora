<?php
declare(strict_types=1);

/**
 * Model Ticket untuk operasi validasi dan pemindaian tiket (Scanner / Check-in)
 */
class Ticket {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /**
     * Mencari tiket berdasarkan kode tiket unik
     * (menyertakan pemilik acara agar scanner bisa diperiksa hak aksesnya)
     */
    public function findByCode(string $code): ?array {
        $stmt = $this->db->prepare("
            SELECT t.*, u.nama AS user_nama,
                   e.judul_event, e.owner_id AS event_owner_id, e.status_verifikasi AS event_status
            FROM tickets t
            JOIN users u ON t.user_id = u.id
            JOIN events e ON t.event_id = e.id
            WHERE t.kode_tiket = :code AND t.deleted_at IS NULL AND e.deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->execute([':code' => $code]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Menandai peserta hadir secara ATOMIK.
     * Kondisi di WHERE memastikan hanya satu scan yang berhasil, walaupun dua petugas
     * memindai tiket yang sama pada detik yang sama. Mengembalikan false bila tiket
     * ternyata sudah dipakai / tidak aktif.
     */
    public function markAsPresent(string $ticketId): bool {
        $stmt = $this->db->prepare("
            UPDATE tickets
            SET status_kehadiran = TRUE, status_tiket = 'SUDAH_PAKAI', updated_at = clock_timestamp()
            WHERE id = :id AND status_tiket = 'AKTIF' AND status_kehadiran = FALSE AND deleted_at IS NULL
              AND EXISTS (SELECT 1 FROM events e WHERE e.id=tickets.event_id AND e.deleted_at IS NULL AND e.status_verifikasi='TERBIT'
                 AND clock_timestamp()::timestamp >= e.tanggal_mulai - interval '60 minutes' AND clock_timestamp()::timestamp < e.tanggal_selesai)
        ");
        $stmt->execute([':id' => $ticketId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Waktu check-in dari audit; updated_at hanya fallback tiket lama tanpa log.
     * Dibaca dari database agar zona waktunya sama dengan data lain di sistem.
     */
    public function getCheckInTime(string $ticketId): ?string {
        $stmt = $this->db->prepare("SELECT COALESCE(l.checked_in_at, t.updated_at) FROM tickets t LEFT JOIN ticket_checkin_logs l ON l.ticket_id = t.id WHERE t.id = :id");
        $stmt->execute([':id' => $ticketId]);
        $value = $stmt->fetchColumn();
        return $value === false || $value === null ? null : (string)$value;
    }
}