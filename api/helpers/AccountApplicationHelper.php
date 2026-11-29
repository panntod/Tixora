<?php
declare(strict_types=1);

require_once __DIR__ . '/AuthHelper.php';

/**
 * Pengajuan akun penyelenggara (migrasi 012).
 *
 * Penyelenggara yang mendaftar lewat form publik berstatus MENUNGGU sampai admin menyetujui.
 * Akun tanpa status (admin, peserta, akun lama) tidak terpengaruh.
 */
final class AccountApplicationHelper
{
    public const MENUNGGU  = 'MENUNGGU';
    public const DISETUJUI = 'DISETUJUI';
    public const DITOLAK   = 'DITOLAK';

    public const STATUSES = [self::MENUNGGU, self::DISETUJUI, self::DITOLAK];

    /** Menjalankan migrasi 012 bila kolom belum ada, sekali per request. */
    public static function ensureSchema(PDO $db): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $exists = $db->query("
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'status_pengajuan'
        ")->fetchColumn();

        if (!$exists) {
            $sql = file_get_contents(__DIR__ . '/../migrations/012_pengajuan_akun_penyelenggara.sql');
            if ($sql === false) {
                throw new RuntimeException('File migrasi 012_pengajuan_akun_penyelenggara.sql tidak ditemukan.');
            }
            $db->exec($sql);
        }
    }


    /** Allowed decisions; rejected applications may be approved again by an admin. */
    public static function canDecide(?string $current, string $target): bool
    {
        return match ($target) {
            self::DISETUJUI => in_array($current, [self::MENUNGGU, self::DITOLAK], true),
            self::DITOLAK => $current === self::MENUNGGU,
            default => false,
        };
    }

    /**
     * Apply an admin decision with row locking and append-only history.
     * Returns the previous and new state; caller must not send email before commit.
     * @return array{previous_status:string,new_status:string}
     */
    public static function decide(PDO $db, string $userId, string $adminId, string $target, ?string $reason = null): array
    {
        if (!in_array($target, [self::DISETUJUI, self::DITOLAK], true)) {
            throw new InvalidArgumentException('Keputusan pengajuan tidak valid.');
        }
        $reason = $reason !== null ? trim($reason) : null;
        if ($target === self::DITOLAK && ($reason === null || (function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason)) < 1 || (function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason)) > 2000)) {
            throw new InvalidArgumentException('Alasan penolakan wajib diisi (maksimal 2000 karakter).');
        }

        $db->beginTransaction();
        try {
            $lock = $db->prepare("SELECT id, status_pengajuan FROM users WHERE id = :id AND role_id = :role FOR UPDATE");
            $lock->execute(['id' => $userId, 'role' => AuthHelper::ROLE_EVENT_OWNER]);
            $user = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$user) {
                throw new RuntimeException('Pengajuan akun tidak ditemukan.');
            }
            $previous = (string) $user['status_pengajuan'];
            if (!self::canDecide($previous, $target)) {
                throw new DomainException('Status pengajuan sudah berubah atau keputusan tidak diizinkan.');
            }

            $update = $db->prepare("UPDATE users SET status_pengajuan = :next, ditinjau_oleh = :admin,
                ditinjau_pada = LOCALTIMESTAMP, alasan_penolakan_akun = :reason, updated_at = CURRENT_TIMESTAMP
                WHERE id = :id AND status_pengajuan = :previous");
            $update->execute([
                'next' => $target,
                'admin' => $adminId,
                'reason' => $target === self::DITOLAK ? $reason : null,
                'id' => $userId,
                'previous' => $previous,
            ]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Status pengajuan berubah. Muat ulang halaman lalu coba lagi.');
            }

            $db->prepare("INSERT INTO account_application_logs
                (user_id, previous_status, new_status, admin_id, reason)
                VALUES (:user, :previous, :next, :admin, :reason)")->execute([
                    'user' => $userId,
                    'previous' => $previous,
                    'next' => $target,
                    'admin' => $adminId,
                    'reason' => $target === self::DITOLAK ? $reason : null,
                ]);
            $db->commit();
            return ['previous_status' => $previous, 'new_status' => $target];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /** @return array{0: string, 1: string} [kelas badge, label] */
    public static function badge(?string $status): array
    {
        return match ($status) {
            self::DISETUJUI => ['badge-success', 'Disetujui'],
            self::DITOLAK   => ['badge-error', 'Ditolak'],
            self::MENUNGGU  => ['badge-warning', 'Menunggu'],
            default         => ['badge-neutral', '—'],
        };
    }
}