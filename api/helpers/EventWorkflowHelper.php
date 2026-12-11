<?php
declare(strict_types=1);

require_once __DIR__ . '/AuthHelper.php';
require_once __DIR__ . '/AccountLifecycleHelper.php';
require_once __DIR__ . '/../domain/statuses/EventStatus.php';

/**
 * Centralized event state transitions. All state changes are guarded by a row lock,
 * a current-state check and a conditional UPDATE; audit rows are committed atomically.
 */
final class EventWorkflowException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $httpStatus = 409
    ) {
        parent::__construct($message);
    }
}

final class EventWorkflowHelper
{
    private const TRANSITIONS = [
        AuthHelper::ROLE_EVENT_OWNER => [
            EventStatus::DRAFT => [EventStatus::PENDING_REVIEW],
            EventStatus::REJECTED => [EventStatus::PENDING_REVIEW],
            EventStatus::PENDING_REVIEW => [EventStatus::DRAFT],
            // Preserve the existing pre-publication withdrawal behavior.
            EventStatus::APPROVED => [EventStatus::DRAFT, EventStatus::PUBLISHED],
        ],
        AuthHelper::ROLE_ADMIN => [
            EventStatus::PENDING_REVIEW => [EventStatus::APPROVED, EventStatus::REJECTED],
        ],
        'SYSTEM' => [
            EventStatus::PUBLISHED => [EventStatus::COMPLETED],
        ],
    ];

    public static function canTransition(string $from, string $to, string $actorRole): bool
    {
        return in_array($to, self::TRANSITIONS[$actorRole][$from] ?? [], true);
    }

    /**
     * @return array{previous_status:string,status:string}
     */
    public static function transition(
        PDO $db,
        string $eventId,
        string $actorId,
        string $actorRole,
        string $targetStatus,
        ?string $note = null
    ): array {
        $ownsTransaction = !$db->inTransaction();
        if ($ownsTransaction) {
            $db->beginTransaction();
        }

        try {
            $stmt = $db->prepare(
                'SELECT id, owner_id, status_verifikasi FROM events WHERE id = :id AND deleted_at IS NULL FOR UPDATE'
            );
            $stmt->execute(['id' => $eventId]);
            $event = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$event) {
                throw new EventWorkflowException('NOT_FOUND', 'Acara tidak ditemukan.', 404);
            }

            if ($actorRole === AuthHelper::ROLE_EVENT_OWNER
                && !hash_equals((string) $event['owner_id'], $actorId)) {
                throw new EventWorkflowException('FORBIDDEN', 'Acara tidak ditemukan atau akses ditolak.', 404);
            }
            if (!in_array($actorRole, [AuthHelper::ROLE_EVENT_OWNER, AuthHelper::ROLE_ADMIN, 'SYSTEM'], true)) {
                throw new EventWorkflowException('FORBIDDEN', 'Aktor tidak memiliki hak mengubah status acara.', 403);
            }

            if ($actorRole!=='SYSTEM') {
                try {
                    AccountLifecycleHelper::lockRole($db,$actorId,$actorRole,false,PHP_SAPI==='cli'?null:(string)($_SESSION['auth_fingerprint']??''));
                } catch(DomainException $e) { throw new EventWorkflowException('FORBIDDEN',$e->getMessage(),403); }
            }
            $previous = (string) $event['status_verifikasi'];
            if (!self::canTransition($previous, $targetStatus, $actorRole)) {
                throw new EventWorkflowException(
                    'INVALID_TRANSITION',
                    "Transisi status acara dari {$previous} ke {$targetStatus} tidak diizinkan."
                );
            }

            // The separate statement runs after acquiring the event lock.
            $clock=$db->prepare('SELECT CASE WHEN tanggal_mulai>clock_timestamp()::timestamp THEN 1 ELSE 0 END AS future_start,
                CASE WHEN tanggal_selesai<=clock_timestamp()::timestamp THEN 1 ELSE 0 END AS ended FROM events WHERE id=:id');
            $clock->execute(['id'=>$eventId]); $times=$clock->fetch(PDO::FETCH_ASSOC);
            if (in_array($targetStatus,['MENUNGGU_TINJAUAN','DISETUJUI','TERBIT'],true) && (int)$times['future_start']!==1) {
                throw new EventWorkflowException('EVENT_STARTED','Jadwal acara sudah dimulai; perbaiki jadwal melalui workflow yang sah.');
            }
            if ($targetStatus==='SELESAI') {
                if ((int)$times['ended']!==1) throw new EventWorkflowException('EVENT_NOT_ENDED','Acara belum berakhir.');
                $pending=$db->prepare("SELECT 1 FROM tickets WHERE event_id=:id AND status_tiket='MENUNGGU_PEMBAYARAN' LIMIT 1");
                $pending->execute(['id'=>$eventId]);
                if ($pending->fetchColumn()) throw new EventWorkflowException('PENDING_PAYMENT','Reservasi acara belum diselesaikan.');
            }

            $params = [
                'target' => $targetStatus,
                'id' => $eventId,
                'previous' => $previous,
            ];
            $set = "status_verifikasi = :target, updated_at = clock_timestamp()";
            if ($targetStatus === 'DITOLAK') {
                $set .= ', alasan_penolakan = :reason';
                $params['reason'] = $note;
            } elseif (in_array($targetStatus, ['MENUNGGU_TINJAUAN', 'DISETUJUI', 'TERBIT'], true)) {
                $set .= ', alasan_penolakan = NULL';
            }

            $update = $db->prepare(
                "UPDATE events SET {$set} WHERE id = :id AND status_verifikasi = :previous"
            );
            $update->execute($params);
            if ($update->rowCount() !== 1) {
                throw new EventWorkflowException('STATE_CONFLICT', 'Status acara berubah. Muat ulang lalu coba lagi.');
            }

            $logNote = $note;
            if ($logNote === null || trim($logNote) === '') {
                $logNote = match ($targetStatus) {
                    'MENUNGGU_TINJAUAN' => 'Acara diajukan untuk peninjauan admin.',
                    'DISETUJUI' => 'Acara disetujui oleh admin.',
                    'DITOLAK' => 'Acara ditolak oleh admin.',
                    'DRAF' => 'Pengajuan acara ditarik kembali ke draf.',
                    'TERBIT' => 'Acara diterbitkan oleh penyelenggara.',
                    'SELESAI' => 'Acara ditandai selesai.',
                    default => 'Status acara diperbarui.',
                };
            }

            $db->prepare(
                'INSERT INTO event_submission_logs (event_id, status, catatan) VALUES (:id, :status, :note)'
            )->execute(['id' => $eventId, 'status' => $targetStatus, 'note' => $logNote]);

            $db->prepare(
                'INSERT INTO event_status_audit_logs
                 (event_id, previous_status, new_status, actor_id, actor_role, note)
                 VALUES (:event, :previous, :next, :actor, :role, :note)'
            )->execute([
                'event' => $eventId,
                'previous' => $previous,
                'next' => $targetStatus,
                'actor' => $actorId !== '' ? $actorId : null,
                'role' => $actorRole === 'SYSTEM' ? 'SYSTEM' : ($actorRole === AuthHelper::ROLE_ADMIN ? 'ADMIN' : 'EVENT_OWNER'),
                'note' => $logNote,
            ]);

            if ($actorRole === AuthHelper::ROLE_ADMIN) {
                $db->prepare(
                    'INSERT INTO moderation_logs (admin_id, event_id, keputusan, catatan)
                     VALUES (:admin, :event, :decision, :note)'
                )->execute([
                    'admin' => $actorId,
                    'event' => $eventId,
                    'decision' => $targetStatus,
                    'note' => $logNote,
                ]);
            }

            if ($ownsTransaction) {
                $db->commit();
            }
            return ['previous_status' => $previous, 'status' => $targetStatus];
        } catch (Throwable $e) {
            if ($ownsTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Cancels only approved/published events. Used tickets and successful payments
     * are deliberately retained as financial/attendance history.
     */
    public static function cancel(
        PDO $db,
        string $eventId,
        string $ownerId,
        string $reason
    ): void {
        $reason = trim($reason);
        if (mb_strlen($reason) < 20 || mb_strlen($reason) > 2000) {
            throw new EventWorkflowException('INVALID_REASON', 'Alasan pembatalan wajib 20–2000 karakter.', 400);
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'SELECT id, owner_id, status_verifikasi FROM events WHERE id = :id AND deleted_at IS NULL FOR UPDATE'
            );
            $stmt->execute(['id' => $eventId]);
            $event = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$event || !hash_equals((string) $event['owner_id'], $ownerId)) {
                throw new EventWorkflowException('NOT_FOUND', 'Acara tidak ditemukan atau akses ditolak.', 404);
            }

            try { AccountLifecycleHelper::lockRole($db,$ownerId,AuthHelper::ROLE_EVENT_OWNER,false,PHP_SAPI==='cli'?null:(string)($_SESSION['auth_fingerprint']??'')); }
            catch(DomainException $e) { throw new EventWorkflowException('FORBIDDEN',$e->getMessage(),403); }
            $current = (string) $event['status_verifikasi'];
            if (!in_array($current, ['DISETUJUI', 'TERBIT'], true)) {
                throw new EventWorkflowException(
                    'INVALID_TRANSITION',
                    "Acara berstatus {$current}; hanya acara DISETUJUI atau TERBIT yang dapat dibatalkan."
                );
            }

            $clock=$db->prepare('SELECT CASE WHEN tanggal_selesai<=clock_timestamp()::timestamp THEN 1 ELSE 0 END FROM events WHERE id=:id');
            $clock->execute(['id'=>$eventId]);
            if ($current==='TERBIT' && (int)$clock->fetchColumn()===1) throw new EventWorkflowException('EVENT_ENDED','Acara telah berakhir; gunakan penyelesaian melalui maintenance.');
            $update = $db->prepare(
                "UPDATE events SET status_verifikasi = 'BATAL', alasan_pembatalan = :reason,
                 updated_at = clock_timestamp() WHERE id = :id AND status_verifikasi = :previous"
            );
            $update->execute(['reason' => $reason, 'id' => $eventId, 'previous' => $current]);
            if ($update->rowCount() !== 1) {
                throw new EventWorkflowException('STATE_CONFLICT', 'Status acara berubah. Muat ulang lalu coba lagi.');
            }

            // Lock/update pending payment rows before ticket rows, matching PaymentHelper's
            // payment -> ticket lock order and reducing deadlock risk with concurrent settlement.
            // Successful payments are never rewritten as a refund.
            $db->prepare(
                "UPDATE payments p SET status = CASE WHEN p.batas_waktu<=clock_timestamp()::timestamp THEN 'KEDALUWARSA' ELSE 'DIBATALKAN' END, updated_at = clock_timestamp()
                 WHERE p.status = 'MENUNGGU'
                   AND EXISTS (
                       SELECT 1 FROM tickets t
                       WHERE t.id = p.ticket_id AND t.event_id = :event
                         AND t.status_tiket = 'MENUNGGU_PEMBAYARAN'
                   )"
            )->execute(['event' => $eventId]);

            // Preserve SUDAH_PAKAI attendance history; cancel only tickets still usable/reserved.
            $db->prepare(
                "UPDATE tickets SET status_tiket = 'BATAL', updated_at = clock_timestamp()
                 WHERE event_id = :event AND status_tiket IN ('AKTIF', 'MENUNGGU_PEMBAYARAN')"
            )->execute(['event' => $eventId]);

            $auditNote = 'Acara dibatalkan oleh penyelenggara. Alasan: ' . $reason;
            $db->prepare(
                "INSERT INTO event_submission_logs (event_id, status, catatan)
                 VALUES (:event, 'BATAL', :note)"
            )->execute(['event' => $eventId, 'note' => $auditNote]);
            $db->prepare(
                'INSERT INTO event_status_audit_logs
                 (event_id, previous_status, new_status, actor_id, actor_role, note)
                 VALUES (:event, :previous, :next, :actor, :role, :note)'
            )->execute([
                'event' => $eventId,
                'previous' => $current,
                'next' => EventStatus::CANCELLED,
                'actor' => $ownerId,
                'role' => 'EVENT_OWNER',
                'note' => $auditNote,
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
