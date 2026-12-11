<?php
declare(strict_types=1);
require_once __DIR__.'/AuthHelper.php';

/** Account creation/retirement coordination. No physical deletion of historical data. */
final class AccountLifecycleHelper
{
    public static function lockActor(PDO $db, string $id, string $role, bool $writeAccount=false): void
    {
        self::lockRole($db,$id,$role,$writeAccount,(string)($_SESSION['auth_fingerprint'] ?? ''));
    }

    public static function lockRole(PDO $db, string $id, string $role, bool $writeAccount=false, ?string $fingerprint=null): void
    {
        if (!$db->inTransaction()) throw new LogicException('Validasi aktor membutuhkan transaksi.');
        // FOR SHARE conflicts with account update/delete; hold until business transaction commits.
        $q=$db->prepare('SELECT role_id,is_active,deleted_at,status_pengajuan,password FROM users WHERE id=:id'.($writeAccount?' FOR UPDATE':' FOR SHARE'));
        $q->execute(['id'=>$id]); $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['role_id']!==$role || !AuthHelper::accountAllowed($row)
            || ($fingerprint!==null && !hash_equals(hash('sha256',(string)$row['password']),$fingerprint))) {
            throw new DomainException('Akun atau sesi tidak lagi berwenang. Silakan login kembali.');
        }
    }

    public static function lockOwnedEvent(PDO $db, string $eventId, string $ownerId): void
    {
        if (!$db->inTransaction()) throw new LogicException('Operasi acara membutuhkan transaksi.');
        $q=$db->prepare('SELECT id FROM events WHERE id=:event AND owner_id=:owner AND deleted_at IS NULL FOR UPDATE');
        $q->execute(['event'=>$eventId,'owner'=>$ownerId]);
        if (!$q->fetchColumn()) throw new DomainException('Acara tidak ditemukan atau akses ditolak.');
        self::lockActor($db,$ownerId,AuthHelper::ROLE_EVENT_OWNER);
    }

    public static function retire(PDO $db, string $id, string $role): void
    {
        if ($role===AuthHelper::ROLE_ADMIN) throw new DomainException('Akun admin tidak dapat dihapus dari halaman ini.');
        if ($db->inTransaction()) throw new LogicException('Retirement membutuhkan transaksi sendiri.');
        $db->beginTransaction();
        try {
            // Exclusive account lock first. Do not lock existing event rows here: event operations may lock event then actor.
            $q=$db->prepare('SELECT role_id,is_active,deleted_at,status_pengajuan,password FROM users WHERE id=:id FOR UPDATE');
            $q->execute(['id'=>$id]); $row=$q->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['role_id']!==$role || !AuthHelper::accountAllowed($row)
                || !isset($_SESSION['auth_fingerprint']) || !hash_equals(hash('sha256',(string)$row['password']),(string)$_SESSION['auth_fingerprint'])) {
                throw new DomainException('Akun atau sesi tidak lagi berwenang.');
            }
            if ($role===AuthHelper::ROLE_EVENT_OWNER) {
                $q=$db->prepare("SELECT COUNT(*) FROM events WHERE owner_id=:id AND deleted_at IS NULL AND status_verifikasi IN ('DRAF','MENUNGGU_TINJAUAN','DISETUJUI','TERBIT')");
                $q->execute(['id'=>$id]); $n=(int)$q->fetchColumn();
                if ($n>0) throw new DomainException("Akun masih memiliki $n acara yang belum final. Selesaikan, hapus draf, atau batalkan melalui workflow terlebih dahulu.");
            }
            $q=$db->prepare('UPDATE users SET deleted_at=clock_timestamp(),is_active=FALSE,updated_at=clock_timestamp() WHERE id=:id AND deleted_at IS NULL');
            $q->execute(['id'=>$id]);
            if ($q->rowCount()!==1) throw new DomainException('Akun telah berubah.');
            $db->prepare('UPDATE password_resets SET used_at=clock_timestamp() WHERE user_id=:id AND used_at IS NULL')->execute(['id'=>$id]);
            $db->commit();
        } catch(Throwable $e) { if($db->inTransaction())$db->rollBack(); throw $e; }
    }
}
