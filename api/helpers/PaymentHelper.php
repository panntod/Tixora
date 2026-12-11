<?php
declare(strict_types=1);

/**
 * PaymentHelper — logika pemesanan tiket berbayar.
 *
 * Alur status:
 *   tickets.status_tiket : MENUNGGU_PEMBAYARAN -> AKTIF (dibayar) | BATAL (kedaluwarsa / dibatalkan)
 *   payments.status      : MENUNGGU -> BERHASIL | KEDALUWARSA | DIBATALKAN
 *
 * Tiket yang menunggu pembayaran tetap menahan kursi (kuota menghitung semua status selain BATAL),
 * sehingga tiket yang kedaluwarsa dijadikan BATAL agar kursinya kembali tersedia.
 *
 * Simulasi hanya tersedia pada environment nonproduction yang diaktifkan secara eksplisit.
 * Belum ada payment gateway sungguhan; markPaid() hanya menerima simulasi lokal dan menolak
 * pemanggilan pada production. Integrasi gateway kelak harus memakai adapter/webhook terverifikasi
 * tersendiri, bukan memanggil jalur simulasi ini.
 */
require_once __DIR__ . "/ConfigHelper.php";

class PaymentHelper
{
    /**
     * Mode simulasi hanya boleh aktif bila environment secara eksplisit nonproduction
     * DAN TIXORA_PAYMENT_SANDBOX=true. Environment yang tidak dikenal/default dianggap production.
     */

    public static function isProduction(): bool
    {
        try { return ConfigHelper::environment() === 'production'; }
        catch (Throwable $e) { return true; }
    }

    public static function isSandbox(): bool
    {
        try { return ConfigHelper::sandbox(); }
        catch (Throwable $e) { return false; }
    }

    /**
     * Belum ada payment gateway sungguhan yang diintegrasikan.
     * Jangan tampilkan metode pembayaran tiruan sebagai jalur pembayaran live.
     */
    public static function isLiveGatewayConfigured(): bool
    {
        return false;
    }

    public const PAYMENT_WINDOW_HOURS = 24;

    /** kode => [label, prefix nomor, jenis] */
    public const METHODS = [
        'VA_BCA' => ['label' => 'BCA Virtual Account', 'prefix' => '80777', 'type' => 'Nomor Virtual Account'],
        'VA_BNI' => ['label' => 'BNI Virtual Account', 'prefix' => '8810', 'type' => 'Nomor Virtual Account'],
        'VA_MANDIRI' => ['label' => 'Mandiri Virtual Account', 'prefix' => '88608', 'type' => 'Nomor Virtual Account'],
        'EWALLET' => ['label' => 'E-Wallet', 'prefix' => '0812', 'type' => 'Nomor Tagihan E-Wallet'],
    ];

    public static function isUuid(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
    }

    public static function rupiah(float|int|string $amount): string
    {
        return 'Rp' . number_format((float) $amount, 0, ',', '.');
    }

    /**
     * Memastikan migration deployment telah diterapkan (baca-saja).
     * Hanya menambah struktur baru; tidak mengubah atau menghapus data yang sudah ada.
     */
    public static function ensureSchema(PDO $db): void
    {
        require_once __DIR__ . '/SchemaHelper.php';
        SchemaHelper::requireCurrent($db);
    }

    /**
     * Kedaluwarsakan pesanan yang melewati batas waktu dan lepaskan kursinya.
     * Dipanggil di halaman yang menampilkan kuota atau status pembayaran.
     */
    public static function expireOverdue(PDO $db, int $limit=20): int
    {
        if ($db->inTransaction()) throw new LogicException('Expiry batch membutuhkan transaksi sendiri.');
        $limit=max(1,min(500,$limit));
        // Only candidates; each event is locked first and rechecked in its own transaction.
        $ids=$db->query("SELECT t.event_id FROM payments p JOIN tickets t ON t.id=p.ticket_id JOIN events e ON e.id=t.event_id
          WHERE p.status='MENUNGGU' AND t.status_tiket='MENUNGGU_PEMBAYARAN'
            AND LEAST(p.batas_waktu,e.tanggal_mulai)<=clock_timestamp()::timestamp
          GROUP BY t.event_id ORDER BY MIN(LEAST(p.batas_waktu,e.tanggal_mulai)),t.event_id LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
        $count=0;
        foreach($ids as $id) {
            if ($count >= $limit) break;
            $db->beginTransaction();
            try {
                $lock=$db->prepare('SELECT id FROM events WHERE id=:id FOR UPDATE SKIP LOCKED');
                $lock->execute(['id'=>$id]);
                if ($lock->fetchColumn()) $count+=self::expireEventLocked($db,(string)$id,$limit-$count);
                $db->commit();
            } catch(Throwable $e) { if($db->inTransaction()) $db->rollBack(); throw $e; }
        }
        return $count;
    }

    /** Read-only seat predicate for public counts (alias t=tickets, ev=events, p=payments). */
    public const OCCUPIED_SQL = "(t.deleted_at IS NULL AND (t.status_tiket IN ('AKTIF','SUDAH_PAKAI') OR (t.status_tiket='MENUNGGU_PEMBAYARAN' AND p.status='MENUNGGU' AND LEAST(p.batas_waktu,ev.tanggal_mulai)>statement_timestamp()::timestamp)))";

    public static function expireForOrder(PDO $db,string $orderId,string $userId): void
    {
        $db->beginTransaction();
        try {
            $event=self::lockOrderEvent($db,$orderId,$userId);
            if ($event) self::expireEventLocked($db,(string)$event['id'],1,$orderId);
            $db->commit();
        } catch(Throwable $e) {if($db->inTransaction())$db->rollBack();throw $e;}
    }

    /** Caller MUST hold event row lock, transaction order event -> payment -> ticket. */
    public static function expireEventLocked(PDO $db,string $eventId, ?int $limit=null, ?string $orderId=null): int
    {
        if (!$db->inTransaction()) throw new LogicException('Expiry membutuhkan transaksi.');
        $cap=$limit===null?'':' LIMIT '.max(1,min(500,$limit));
        $filter=$orderId===null?'':' AND p.order_id=:order';
        $stmt=$db->prepare("SELECT p.id FROM payments p JOIN tickets t ON t.id=p.ticket_id JOIN events e ON e.id=t.event_id
          WHERE e.id=:event AND p.status='MENUNGGU' AND t.status_tiket='MENUNGGU_PEMBAYARAN'
            AND LEAST(p.batas_waktu,e.tanggal_mulai)<=clock_timestamp()::timestamp
           $filter ORDER BY p.id $cap FOR UPDATE OF p");
        $params=['event'=>$eventId]; if($orderId!==null)$params['order']=$orderId;
        $stmt->execute($params);
        $ids=$stmt->fetchAll(PDO::FETCH_COLUMN);
        $pay=$db->prepare("UPDATE payments SET status='KEDALUWARSA',updated_at=clock_timestamp() WHERE id=:id AND status='MENUNGGU' RETURNING ticket_id");
        $ticket=$db->prepare("UPDATE tickets SET status_tiket='BATAL',updated_at=clock_timestamp() WHERE id=:id AND status_tiket='MENUNGGU_PEMBAYARAN'");
        $count=0;
        foreach($ids as $id) {
            $pay->execute(['id'=>$id]); $tid=$pay->fetchColumn();
            if (!$tid) continue;
            $ticket->execute(['id'=>$tid]);
            if ($ticket->rowCount()!==1) throw new RuntimeException('Status reservasi tidak konsisten.');
            $count++;
        }
        return $count;
    }

    /** Lock official event before payment/ticket for settlement, method selection and cancellation. */
    private static function lockOrderEvent(PDO $db,string $orderId,string $userId): ?array
    {
        $stmt=$db->prepare('SELECT e.id,e.status_verifikasi,e.deleted_at,e.tanggal_mulai FROM events e JOIN tickets t ON t.event_id=e.id JOIN payments p ON p.ticket_id=t.id WHERE p.order_id=:order AND p.user_id=:uid FOR UPDATE OF e');
        $stmt->execute(['order'=>$orderId,'uid'=>$userId]);
        $event=$stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($event) {
            require_once __DIR__.'/AccountLifecycleHelper.php';
            try { AccountLifecycleHelper::lockRole($db,$userId,AuthHelper::ROLE_USER,false,PHP_SAPI==='cli'?null:(string)($_SESSION['auth_fingerprint']??'')); }
            catch(DomainException $e) { return null; }
        }
        return $event;
    }
    public static function chooseMethod(PDO $db,string $orderId,string $userId,string $method): bool
    {
        if (!self::isSandbox() || !isset(self::METHODS[$method])) return false;
        $db->beginTransaction();
        try {
            $event=self::lockOrderEvent($db,$orderId,$userId);
            if (!$event || $event['deleted_at']!==null || $event['status_verifikasi']!=='TERBIT') { $db->rollBack(); return false; }
            $stmt=$db->prepare("UPDATE payments p SET metode=:method,kode_pembayaran=:code,updated_at=clock_timestamp()
              FROM tickets t,events e WHERE p.ticket_id=t.id AND t.event_id=e.id AND t.deleted_at IS NULL
              AND t.status_tiket='MENUNGGU_PEMBAYARAN' AND p.status='MENUNGGU' AND p.order_id=:order AND p.user_id=:uid
              AND LEAST(p.batas_waktu,e.tanggal_mulai)>clock_timestamp()::timestamp");
            $stmt->execute(['method'=>$method,'code'=>self::generatePaymentCode($method),'order'=>$orderId,'uid'=>$userId]);
            $ok=$stmt->rowCount()===1; $db->commit(); return $ok;
        } catch(Throwable $e) { if($db->inTransaction()) $db->rollBack(); throw $e; }
    }

    public static function generateOrderId(): string
    {
        return 'ORD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(8)));
    }

    public static function generatePaymentCode(string $method): string
    {
        $prefix = self::METHODS[$method]['prefix'];
        $digits = '';
        for ($i = 0; $i < 10; $i++) {
            $digits .= (string) random_int(0, 9);
        }
        return $prefix . $digits;
    }

    /** Ambil pesanan milik user beserta data tiket dan acara. Mengembalikan null jika tidak ada. */
    public static function findOrderForUser(PDO $db, string $orderId, string $userId): ?array
    {
        $stmt = $db->prepare("
            SELECT p.*,
                   EXTRACT(EPOCH FROM (LEAST(p.batas_waktu,e.tanggal_mulai) - clock_timestamp()::timestamp))::int AS sisa_detik,
                   t.kode_tiket, t.jenis_tiket, t.status_tiket, t.event_id,
                   e.judul_event, e.tanggal_mulai, e.tanggal_selesai, e.nama_tempat, e.kota,
                   u.nama AS user_nama, u.email AS user_email
            FROM payments p
            JOIN tickets t ON t.id = p.ticket_id
            JOIN events e ON e.id = t.event_id
            JOIN users u ON u.id = p.user_id
            WHERE p.order_id = :order_id AND p.user_id = :user_id
        ");
        $stmt->execute(['order_id' => $orderId, 'user_id' => $userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Pesanan terbaru untuk sebuah tiket (dipakai halaman tiket). */
    public static function findOrderByTicket(PDO $db, string $ticketId, string $userId): ?array
    {
        $stmt = $db->prepare("
            SELECT order_id FROM payments
            WHERE ticket_id = :ticket_id AND user_id = :user_id
            ORDER BY created_at DESC LIMIT 1
        ");
        $stmt->execute(['ticket_id' => $ticketId, 'user_id' => $userId]);
        $orderId = $stmt->fetchColumn();
        return $orderId ? self::findOrderForUser($db, (string) $orderId, $userId) : null;
    }

    /**
     * Tandai pembayaran berhasil dan aktifkan tiket. Aman dipanggil berulang (idempoten).
     * Mengembalikan: 'PAID' (berhasil / sudah dibayar), 'EXPIRED', 'CANCELLED', atau 'NOT_FOUND'.
     */
    public static function markPaid(PDO $db, string $orderId, string $userId): string
    {
        // Method ini hanya untuk simulasi lokal; tidak menerima bukti pembayaran dari browser.
        if (!self::isSandbox()) {
            return 'SANDBOX_DISABLED';
        }

        $db->beginTransaction();
        try {
            $event=self::lockOrderEvent($db,$orderId,$userId);
            if (!$event) { $db->rollBack(); return 'NOT_FOUND'; }
            $stmt = $db->prepare("
                SELECT id, ticket_id, status, metode, batas_waktu
                FROM payments
                WHERE order_id = :order_id AND user_id = :user_id
                FOR UPDATE
            ");
            $stmt->execute(['order_id' => $orderId, 'user_id' => $userId]);
            $payment = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$payment) {
                $db->rollBack();
                return 'NOT_FOUND';
            }

            $ticketStmt = $db->prepare("SELECT status_tiket FROM tickets WHERE id = :id AND deleted_at IS NULL FOR UPDATE");
            $ticketStmt->execute(['id' => $payment['ticket_id']]);
            $ticketStatus = $ticketStmt->fetchColumn();

            if ($payment['status'] === 'BERHASIL') {
                $db->commit();
                return in_array($ticketStatus, ['AKTIF', 'SUDAH_PAKAI'], true) ? 'PAID' : ($ticketStatus==='BATAL'?'CANCELLED':'INCONSISTENT');
            }
            if ($payment['status'] === 'DIBATALKAN') {
                $db->rollBack();
                return $ticketStatus === 'BATAL' ? 'CANCELLED' : 'INCONSISTENT';
            }
            if ($event['deleted_at']!==null || $event['status_verifikasi']!=='TERBIT') { $db->rollBack(); return 'CANCELLED'; }
            $clock=$db->prepare('SELECT CASE WHEN LEAST(CAST(:deadline AS timestamp),CAST(:start AS timestamp)) <= clock_timestamp()::timestamp THEN 1 ELSE 0 END');
            $clock->execute(['deadline'=>$payment['batas_waktu'],'start'=>$event['tanggal_mulai']]);
            $overdue=(int)$clock->fetchColumn()===1;
            if ($payment['status'] === 'KEDALUWARSA' || $overdue) {
                if ($payment['status'] === 'KEDALUWARSA' && $ticketStatus === 'BATAL') {
                    $db->commit();
                    return 'EXPIRED';
                }
                if ($ticketStatus !== 'MENUNGGU_PEMBAYARAN') {
                    $db->rollBack();
                    return 'INCONSISTENT';
                }

                $db->prepare("
                    UPDATE payments SET status = 'KEDALUWARSA', updated_at = clock_timestamp()
                    WHERE id = :id AND status = 'MENUNGGU'
                ")->execute(['id' => $payment['id']]);
                $db->prepare("
                    UPDATE tickets SET status_tiket = 'BATAL', updated_at = clock_timestamp()
                    WHERE id = :id AND status_tiket = 'MENUNGGU_PEMBAYARAN'
                ")->execute(['id' => $payment['ticket_id']]);

                $db->commit();
                return 'EXPIRED';
            }
            if (!isset(self::METHODS[$payment['metode']??'']) || $ticketStatus !== 'MENUNGGU_PEMBAYARAN') {
                $db->rollBack();
                return 'INCONSISTENT';
            }

            $updatePayment = $db->prepare("
                WITH ts AS MATERIALIZED (SELECT clock_timestamp()::timestamp AS now)
                UPDATE payments SET status='BERHASIL',dibayar_pada=ts.now,updated_at=ts.now FROM ts
                WHERE id=:id AND status='MENUNGGU' AND LEAST(batas_waktu,CAST(:start AS timestamp))>ts.now
            ");
            $updatePayment->execute(['id' => $payment['id'],'start'=>$event['tanggal_mulai']]);
            if ($updatePayment->rowCount() !== 1) {
                self::expireEventLocked($db,(string)$event['id'],1,$orderId);
                $db->commit();
                return 'EXPIRED';
            }

            $updateTicket = $db->prepare("
                UPDATE tickets
                SET status_tiket = 'AKTIF', updated_at = clock_timestamp()
                WHERE id = :id AND status_tiket = 'MENUNGGU_PEMBAYARAN'
            ");
            $updateTicket->execute(['id' => $payment['ticket_id']]);
            if ($updateTicket->rowCount() !== 1) {
                throw new RuntimeException('Status tiket berubah saat aktivasi pembayaran.');
            }

            $db->commit();
            return 'PAID';
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /** Batalkan pesanan yang belum dibayar dan lepaskan kursinya. */
    public static function cancelOrder(PDO $db, string $orderId, string $userId): bool
    {
        $db->beginTransaction();
        try {
            $event=self::lockOrderEvent($db,$orderId,$userId);
            if (!$event) { $db->rollBack(); return false; }
            $stmt = $db->prepare("
                SELECT id, ticket_id, status, batas_waktu
                FROM payments
                WHERE order_id = :order_id AND user_id = :user_id
                FOR UPDATE
            ");
            $stmt->execute(['order_id' => $orderId, 'user_id' => $userId]);
            $payment = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$payment || $payment['status'] !== 'MENUNGGU') {
                $db->rollBack();
                return false;
            }

            $ticketStmt = $db->prepare("SELECT status_tiket FROM tickets WHERE id = :id AND deleted_at IS NULL FOR UPDATE");
            $ticketStmt->execute(['id' => $payment['ticket_id']]);
            if ($ticketStmt->fetchColumn() !== 'MENUNGGU_PEMBAYARAN') {
                $db->rollBack();
                return false;
            }

            $clock=$db->prepare('SELECT CASE WHEN LEAST(CAST(:deadline AS timestamp),CAST(:start AS timestamp))<=clock_timestamp()::timestamp THEN 1 ELSE 0 END');
            $clock->execute(['deadline'=>$payment['batas_waktu'],'start'=>$event['tanggal_mulai']]);
            $newStatus = (int)$clock->fetchColumn()===1 ? 'KEDALUWARSA' : 'DIBATALKAN';
            $db->prepare("
                UPDATE payments SET status = :status, updated_at = clock_timestamp()
                WHERE id = :id AND status = 'MENUNGGU'
            ")->execute(['status' => $newStatus, 'id' => $payment['id']]);

            $db->prepare("
                UPDATE tickets SET status_tiket = 'BATAL', updated_at = clock_timestamp()
                WHERE id = :id AND status_tiket = 'MENUNGGU_PEMBAYARAN'
            ")->execute(['id' => $payment['ticket_id']]);

            $db->commit();
            return $newStatus === 'DIBATALKAN';
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

}