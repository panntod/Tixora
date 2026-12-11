<?php
declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
$db = ViewHelper::getDb();
PaymentHelper::ensureSchema($db);
require_once __DIR__ . '/../../api/helpers/EventHelper.php';
EventHelper::ensureSchema($db); // kolom mulai_dijual / berakhir_dijual

// Wajib login untuk mendaftar tiket (setelah login kembali ke halaman ini)
$currentUser = ViewHelper::requireLogin(AuthHelper::ROLE_USER);

const EVENT_OPEN_STATUSES = ['TERBIT'];

$eventId = trim($_GET['event_id'] ?? $_POST['event_id'] ?? '');
$categoryId = trim($_GET['category_id'] ?? $_POST['category_id'] ?? '');

if (!PaymentHelper::isUuid($eventId)) {
    header('Location: ' . BASE_URL . '/jelajah-acara');
    exit;
}

// Ambil info detail event
$stmtEvent = $db->prepare("
    SELECT e.*, COALESCE(NULLIF(e.nama_penyelenggara, ''), u.nama) AS owner_nama,
           COALESCE(tc.total_pendaftar, 0) AS total_pendaftar
    FROM events e
    JOIN users u ON e.owner_id = u.id
    LEFT JOIN (SELECT t.event_id, COUNT(*) AS total_pendaftar FROM tickets t JOIN events ev ON ev.id=t.event_id LEFT JOIN payments p ON p.ticket_id=t.id
                   WHERE t.event_id = :ticket_event_id AND " . PaymentHelper::OCCUPIED_SQL . " GROUP BY t.event_id) tc ON tc.event_id = e.id
    WHERE e.id = :id AND e.deleted_at IS NULL AND e.status_verifikasi='TERBIT'
");
$stmtEvent->execute(['id' => $eventId, 'ticket_event_id' => $eventId]);
$event = $stmtEvent->fetch();

if (!$event) {
    header('Location: ' . BASE_URL . '/jelajah-acara');
    exit;
}

// Hanya acara terbit dan belum selesai yang boleh didaftar
$eventTerbuka = in_array($event['status_verifikasi'], EVENT_OPEN_STATUSES, true)
    && strtotime($event['tanggal_mulai']) > time()
    && strtotime($event['tanggal_selesai']) > time();

// Ambil data user lengkap
$stmtUserData = $db->prepare("SELECT * FROM users WHERE id = :id");
$stmtUserData->execute(['id' => $currentUser['id']]);
$userData = $stmtUserData->fetch() ?: $currentUser;

// Kategori tiket beserta kursi yang sudah terpakai (tiket aktif + menunggu pembayaran)
$stmtCats = $db->prepare("
    SELECT c.*, COALESCE(tt.terpakai, 0) AS terpakai
    FROM ticket_categories c
    LEFT JOIN (
        SELECT t.ticket_category_id, COUNT(*) AS terpakai
        FROM tickets t JOIN events ev ON ev.id=t.event_id LEFT JOIN payments p ON p.ticket_id=t.id WHERE t.event_id=:ticket_event_id AND " . PaymentHelper::OCCUPIED_SQL . "
        GROUP BY t.ticket_category_id
    ) tt ON tt.ticket_category_id = c.id
    WHERE c.event_id = :event_id
    ORDER BY c.created_at ASC, c.id ASC
");
$stmtCats->execute(['event_id' => $eventId, 'ticket_event_id' => $eventId]);
$categories = $stmtCats->fetchAll();

// Tentukan kategori terpilih: harus milik acara ini; jika tidak valid pakai kategori pertama yang masih ada kursinya
$selectedCategory = null;
foreach ($categories as $cat) {
    if ($cat['id'] === $categoryId) {
        $selectedCategory = $cat;
        break;
    }
}
if ($selectedCategory === null && !empty($categories)) {
    foreach ($categories as $cat) {
        if ((int) $cat['kuota'] - (int) $cat['terpakai'] > 0) {
            $selectedCategory = $cat;
            break;
        }
    }
    $selectedCategory = $selectedCategory ?? $categories[0];
}
$categoryId = $selectedCategory['id'] ?? '';
$harga = $selectedCategory ? (float) $selectedCategory['harga'] : 0.0;
$berbayar = $harga > 0;

$errorMessage = '';
$sisaKuotaEvent = max(0, (int) $event['kuota'] - (int) $event['total_pendaftar']);
$sisaKuotaKategori = $selectedCategory
    ? max(0, (int) $selectedCategory['kuota'] - (int) $selectedCategory['terpakai'])
    : $sisaKuotaEvent;
$sisaKuota = min($sisaKuotaEvent, $sisaKuotaKategori);

/** Buat kode tiket unik: TXR-YYYYMMDD-XXXX */
function generateUniqueTicketCode(PDO $db): string
{
    $stmt = $db->prepare("SELECT 1 FROM tickets WHERE kode_tiket = :kode");
    for ($i = 0; $i < 10; $i++) {
        // 3 byte = 16.777.216 kombinasi (sebelumnya 2 byte = 65.536 → collision 15%+ untuk 150 tiket/hari)
        $kode = 'TXR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $stmt->execute(['kode' => $kode]);
        if (!$stmt->fetchColumn()) {
            return $kode;
        }
    }
    // Fallback 4 byte setelah 10 retry (probabilitas: 1/16M^10, praktis mustahil)
    return 'TXR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $noWhatsapp = trim($_POST['no_whatsapp'] ?? '');
    $institusi = trim($_POST['institusi'] ?? '');

    if (!ViewHelper::checkCsrf()) {
        $errorMessage = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } elseif (!$eventTerbuka) {
        $errorMessage = 'Pendaftaran untuk acara ini sudah ditutup.';
    } elseif (!preg_match('/^[0-9+\-\s]{8,20}$/', $noWhatsapp)) {
        $errorMessage = 'Nomor WhatsApp tidak valid. Gunakan angka, contoh: 081234567890.';
    } elseif (!empty($categories) && $selectedCategory === null) {
        $errorMessage = 'Pilih kategori tiket terlebih dahulu.';
    } else {
        try {
            $db->beginTransaction();

            // Kunci baris acara agar pemeriksaan kuota tidak balapan dengan pendaftar lain
            $stmtLock = $db->prepare("
                SELECT id, kuota, status_verifikasi, tanggal_mulai, tanggal_selesai
                FROM events WHERE id = :id AND deleted_at IS NULL FOR UPDATE
            ");
            $stmtLock->execute(['id' => $eventId]);
            $lockedEvent = $stmtLock->fetch();
            require_once __DIR__ . '/../../api/helpers/AccountLifecycleHelper.php';
            AccountLifecycleHelper::lockActor($db,(string)$currentUser['id'],AuthHelper::ROLE_USER,true);
            if ($lockedEvent) {
                $clock=$db->prepare('SELECT CASE WHEN tanggal_mulai<=clock_timestamp()::timestamp OR tanggal_selesai<=clock_timestamp()::timestamp THEN 1 ELSE 0 END FROM events WHERE id=:id');
                $clock->execute(['id'=>$eventId]);
                $lockedEvent['pendaftaran_ditutup']=(int)$clock->fetchColumn();
            }

            if (!$lockedEvent
                || $lockedEvent['status_verifikasi'] !== 'TERBIT'
                || (int) $lockedEvent['pendaftaran_ditutup'] === 1) {
                throw new DomainException('Pendaftaran untuk acara ini sudah ditutup.');
            }

            PaymentHelper::expireEventLocked($db,$eventId);

            // Sudah punya tiket (aktif atau menunggu pembayaran) untuk acara ini?
            $stmtCheck = $db->prepare("
                SELECT t.id, t.status_tiket,
                       (SELECT p.order_id FROM payments p WHERE p.ticket_id = t.id AND p.status = 'MENUNGGU'
                        ORDER BY p.created_at DESC LIMIT 1) AS order_id
                FROM tickets t
                WHERE t.event_id = :event_id AND t.user_id = :user_id
                  AND t.status_tiket IN ('AKTIF', 'MENUNGGU_PEMBAYARAN', 'SUDAH_PAKAI')
                LIMIT 1
            ");
            $stmtCheck->execute(['event_id' => $eventId, 'user_id' => $currentUser['id']]);
            $existing = $stmtCheck->fetch();

            if ($existing) {
                $db->rollBack();
                if ($existing['status_tiket'] === 'MENUNGGU_PEMBAYARAN' && !empty($existing['order_id'])) {
                    // Lanjutkan pesanan yang belum dibayar, bukan membuat yang baru
                    header('Location: ' . BASE_URL . '/pembayaran?order=' . urlencode($existing['order_id']));
                    exit;
                }
                $errorMessage = 'Anda sudah terdaftar dan memiliki tiket aktif untuk acara ini.';
            } else {
                $stmtCount = $db->prepare("SELECT COUNT(*) FROM tickets WHERE event_id = :id AND status_tiket != 'BATAL'");
                $stmtCount->execute(['id' => $eventId]);
                $terpakaiEvent = (int) $stmtCount->fetchColumn();

                $kategoriPenuh = false;
                $hargaFinal = 0.0;
                $jenisTiket = 'Umum';
                $ticketCatId = null;
                $penjualanError = null;

                $hasCategories = $db->prepare('SELECT EXISTS (SELECT 1 FROM ticket_categories WHERE event_id = :id)');
                $hasCategories->execute(['id' => $eventId]);
                if (!$selectedCategory && $hasCategories->fetchColumn()) {
                    throw new DomainException('Pilih kategori tiket terlebih dahulu. Muat ulang halaman.');
                }
                if ($selectedCategory) {
                    $stmtCat = $db->prepare("SELECT id, nama_kategori, kuota, harga, mulai_dijual, berakhir_dijual FROM ticket_categories WHERE id = :id AND event_id = :event_id FOR UPDATE");
                    $stmtCat->execute(['id' => $categoryId, 'event_id' => $eventId]);
                    $lockedCat = $stmtCat->fetch();
                    if (!$lockedCat) {
                        throw new RuntimeException('Kategori tiket tidak ditemukan.');
                    }
                    $stmtCatCount = $db->prepare("SELECT COUNT(*) FROM tickets WHERE ticket_category_id = :id AND status_tiket != 'BATAL'");
                    $stmtCatCount->execute(['id' => $lockedCat['id']]);
                    $kategoriPenuh = (int) $stmtCatCount->fetchColumn() >= (int) $lockedCat['kuota'];
                    // Harga selalu diambil ulang dari database, bukan dari input form
                    $hargaFinal = (float) $lockedCat['harga'];
                    $jenisTiket = $lockedCat['nama_kategori'];
                    $ticketCatId = $lockedCat['id'];

                    // Masa penjualan kategori (diatur owner di wizard Buat acara; kosong = tidak dibatasi).
                    $hariIni = (string) $db->query('SELECT clock_timestamp()::date')->fetchColumn();
                    if (!empty($lockedCat['mulai_dijual']) && $hariIni < $lockedCat['mulai_dijual']) {
                        $penjualanError = 'Penjualan tiket kategori ini baru dibuka pada ' . EventHelper::tgl((string) $lockedCat['mulai_dijual']) . '.';
                    } elseif (!empty($lockedCat['berakhir_dijual']) && $hariIni > $lockedCat['berakhir_dijual']) {
                        $penjualanError = 'Penjualan tiket kategori ini sudah ditutup.';
                    }
                }

                if ($hargaFinal > 0 && !PaymentHelper::isSandbox() && !PaymentHelper::isLiveGatewayConfigured()) {
                    throw new DomainException('Pembayaran tiket berbayar belum tersedia karena payment gateway resmi belum diintegrasikan. Silakan hubungi penyelenggara.');
                }

                if ($terpakaiEvent >= (int) $lockedEvent['kuota']) {
                    $db->rollBack();
                    $errorMessage = 'Maaf, kuota tiket untuk acara ini sudah penuh.';
                } elseif ($penjualanError) {
                    $db->rollBack();
                    $errorMessage = $penjualanError;
                } elseif ($kategoriPenuh) {
                    $db->rollBack();
                    $errorMessage = 'Maaf, kuota untuk kategori tiket ini sudah penuh. Pilih kategori lain.';
                } else {
                    // Perbarui data user jika diisi
                    $db->prepare("
                        UPDATE users
                        SET no_whatsapp = COALESCE(NULLIF(:no_whatsapp, ''), no_whatsapp),
                            institusi = COALESCE(NULLIF(:institusi, ''), institusi),
                            updated_at = CURRENT_TIMESTAMP
                        WHERE id = :id
                    ")->execute([
                                'no_whatsapp' => $noWhatsapp,
                                'institusi' => $institusi,
                                'id' => $currentUser['id'],
                            ]);

                    $clock->execute(['id'=>$eventId]);
                    if ((int)$clock->fetchColumn()===1) throw new DomainException('Pendaftaran sudah ditutup.');
                    $statusTiket = $hargaFinal > 0 ? 'MENUNGGU_PEMBAYARAN' : 'AKTIF';

                    $stmtInsertTicket = $db->prepare("
                        INSERT INTO tickets (event_id, ticket_category_id, user_id, kode_tiket, jenis_tiket, status_tiket, status_kehadiran)
                        VALUES (:event_id, :ticket_category_id, :user_id, :kode_tiket, :jenis_tiket, :status_tiket, FALSE)
                        RETURNING id
                    ");
                    $stmtInsertTicket->execute([
                        'event_id' => $eventId,
                        'ticket_category_id' => $ticketCatId,
                        'user_id' => $currentUser['id'],
                        'kode_tiket' => generateUniqueTicketCode($db),
                        'jenis_tiket' => $jenisTiket,
                        'status_tiket' => $statusTiket,
                    ]);
                    $newTicketId = $stmtInsertTicket->fetchColumn();

                    $orderId = null;
                    if ($hargaFinal > 0) {
                        $orderId = PaymentHelper::generateOrderId();
                        $insertPay=$db->prepare("
                            WITH ts AS MATERIALIZED (SELECT clock_timestamp()::timestamp AS now)
                            INSERT INTO payments (ticket_id, user_id, order_id, jumlah, status, batas_waktu,
                                                  snapshot_nama, snapshot_email, snapshot_kategori, snapshot_harga, created_at)
                            SELECT :ticket_id, u.id, :order_id, :jumlah, 'MENUNGGU',
                                   LEAST(ts.now + make_interval(hours => :jam), ev.tanggal_mulai),
                                   u.nama, u.email, :snapshot_kategori, :snapshot_harga, ts.now
                            FROM users u CROSS JOIN ts JOIN events ev ON ev.id=:payment_event WHERE u.id=:user_id AND ev.tanggal_mulai>ts.now
                        ");
                        $insertPay->execute([
                                    'ticket_id' => $newTicketId,
                                    'user_id' => $currentUser['id'],
                                    'order_id' => $orderId,
                                    'jumlah' => $hargaFinal,
                                    'jam' => PaymentHelper::PAYMENT_WINDOW_HOURS,
                                    'payment_event' => $eventId,
                                    'snapshot_kategori' => $jenisTiket,
                                    'snapshot_harga' => $hargaFinal,
                                ]);
                        if ($insertPay->rowCount()!==1) throw new DomainException('Pendaftaran sudah ditutup.');
                    }

                    $db->commit();

                    if ($orderId !== null) {
                        header('Location: ' . BASE_URL . '/pembayaran?order=' . urlencode($orderId));
                    } else {
                        header('Location: ' . BASE_URL . '/tiket-digital?id=' . $newTicketId . '&success=1');
                    }
                    exit;
                }
            }
        } catch (DomainException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errorMessage = $e->getMessage();
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $constraint = (string) ($e->errorInfo[2] ?? $e->getMessage());
            if ($e->getCode() === '23505' && str_contains($constraint, 'uq_tickets_one_per_user_event')) {
                $errorMessage = 'Anda sudah terdaftar dalam event ini.';
            } else {
                error_log('[TIXORA] Pendaftaran gagal: ' . ' SQLSTATE=' . $e->getCode());
                $errorMessage = 'Pendaftaran gagal diproses. Silakan coba lagi beberapa saat lagi.';
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('[TIXORA] Pendaftaran gagal: ' . ' SQLSTATE=' . $e->getCode());
            $errorMessage = 'Pendaftaran gagal diproses. Silakan coba lagi beberapa saat lagi.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Pendaftaran <?= htmlspecialchars($event['judul_event']) ?></title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/user/styles.css">
</head>

<body>
    <div class="frame tx-style-f60fce6ec7">
        <?php ViewHelper::renderNavbar('tiket'); ?>

        <main class="page-body tx-style-e5d5285078">
            <h1 class="page-title tx-style-49f14f8f83">Pendaftaran Acara</h1>

            <?php if ($errorMessage): ?>
                <div class="alert alert-error" style="margin-bottom:20px">
                    <?= htmlspecialchars($errorMessage) ?>
                    <?php if (str_contains($errorMessage, 'sudah terdaftar')): ?>
                        <div style="margin-top:8px">
                            <a href="<?= BASE_URL ?>/tiket-saya" class="button secondary-button small-button">Buka Tiket
                                Saya</a>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="two-col">
                <form method="POST" action="" class="col-main stack gap-24">
                    <?= ViewHelper::csrfField() ?>
                    <input type="hidden" name="event_id" value="<?= htmlspecialchars($event['id']) ?>">
                    <input type="hidden" name="category_id" value="<?= htmlspecialchars($categoryId) ?>">

                    <div class="card">
                        <h2 class="card-title">Data Peserta</h2>
                        <div class="stack gap-16">
                            <div class="two-fields">
                                <div>
                                    <label class="field-label">Nama lengkap</label>
                                    <input type="text" class="input"
                                        value="<?= htmlspecialchars($userData['nama'] ?? '') ?>" readonly
                                        style="background:#F8F8FC">
                                </div>
                                <div>
                                    <label class="field-label">Surel</label>
                                    <input type="email" class="input"
                                        value="<?= htmlspecialchars($userData['email'] ?? '') ?>" readonly
                                        style="background:#F8F8FC">
                                </div>
                            </div>
                            <div class="two-fields">
                                <div>
                                    <label class="field-label">Nomor WhatsApp</label>
                                    <input type="text" name="no_whatsapp" class="input" placeholder="081234567890"
                                        value="<?= htmlspecialchars($userData['no_whatsapp'] ?? '') ?>" required>
                                </div>
                                <div>
                                    <label class="field-label">Institusi / Instansi</label>
                                    <input type="text" name="institusi" class="input"
                                        placeholder="Nama kampus atau instansi"
                                        value="<?= htmlspecialchars($userData['institusi'] ?? '') ?>">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card">
                        <h2 class="card-title"><?= $berbayar ? 'Pembayaran' : 'Metode Registrasi' ?></h2>
                        <div class="stack gap-10">
                            <div class="option option-selected">
                                <?php if ($berbayar): ?>
                                    <b>Tiket Berbayar</b>
                                    <span class="badge badge-purple"><span
                                            class="badge-dot"></span><?= PaymentHelper::rupiah($harga) ?></span>
                                <?php else: ?>
                                    <b>Tiket Terbuka (Gratis)</b>
                                    <span class="badge badge-purple"><span class="badge-dot"></span>Tanpa Biaya</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($berbayar && !PaymentHelper::isSandbox() && !PaymentHelper::isLiveGatewayConfigured()): ?>
                            <p class="help" style="margin-top:8px">Pembayaran online belum tersedia. Tiket berbayar belum dapat dipesan sampai payment gateway resmi diintegrasikan.</p>
                        <?php elseif ($berbayar): ?>
                            <p class="help" style="margin-top:8px">Kursi Anda ditahan selama
                                <?= PaymentHelper::PAYMENT_WINDOW_HOURS ?> jam. Pilih metode dan selesaikan pembayaran di
                                langkah berikutnya; tiket QR aktif setelah pembayaran berhasil.</p>
                        <?php else: ?>
                            <p class="help" style="margin-top:8px">E-Ticket QR Code resmi langsung diterbitkan setelah Anda
                                menekan tombol di bawah.</p>
                        <?php endif; ?>
                        <?php if ($selectedCategory && $selectedCategory['wajib_ktm']): ?>
                            <p class="help" style="margin-top:8px">Kategori ini wajib membawa KTM aktif saat registrasi
                                ulang di lokasi.</p>
                        <?php endif; ?>
                    </div>

                    <div class="check-row">
                        <input type="checkbox" id="agree" required checked>
                        <label for="agree" style="font-size:14px;color:#4B5170">Data yang saya isi sudah benar dan saya
                            menyetujui Syarat &amp; Ketentuan kegiatan.</label>
                    </div>

                    <div class="row">
                        <a href="<?= BASE_URL ?>/detail-acara?id=<?= $event['id'] ?>"
                            class="button button-large secondary-button" style="text-decoration:none">Kembali</a>
                        <?php if ($eventTerbuka && $sisaKuota > 0 && (!$berbayar || PaymentHelper::isSandbox() || PaymentHelper::isLiveGatewayConfigured())): ?>
                            <button type="submit" class="button button-large primary-button" style="cursor:pointer">
                                <?= $berbayar ? 'Lanjut ke Pembayaran' : 'Konfirmasi &amp; Dapatkan Tiket' ?>
                            </button>
                        <?php else: ?>
                            <button type="button" disabled class="button button-large disabled-button">
                                <?= !$eventTerbuka ? 'Pendaftaran Ditutup' : ($sisaKuota <= 0 ? 'Tiket Habis' : 'Pembayaran Belum Tersedia') ?>
                            </button>
                        <?php endif; ?>
                    </div>
                </form>

                <aside class="col-side card">
                    <div class="poster poster-indigo tx-style-63c893b1c4">
                        <div class="poster-art"><span class="art-circle-cyan"></span><span class="art-ring-dark"></span>
                        </div>
                        <span
                            class="poster-title poster-title-card"><?= htmlspecialchars(mb_strimwidth($event['judul_event'], 0, 24, '...')) ?></span>
                    </div>
                    <h3 class="tx-style-e9c0b256f0" style="margin-top:12px">
                        <?= htmlspecialchars($event['judul_event']) ?></h3>
                    <p class="slate tx-style-95668ca799">
                        <?= date('d M Y', strtotime($event['tanggal_mulai'])) ?> ·
                        <?= htmlspecialchars($event['nama_tempat']) ?>, <?= htmlspecialchars($event['kota']) ?>
                    </p>
                    <div class="stack gap-10 tx-style-b8fb61d376"
                        style="margin-top:16px;border-top:1px solid #E4E4EE;padding-top:12px">
                        <div class="summary-row">
                            <span>Kategori</span>
                            <b><?= htmlspecialchars($selectedCategory['nama_kategori'] ?? 'Umum / Terbuka') ?></b>
                        </div>
                        <div class="summary-row">
                            <span>Harga</span>
                            <b><?= $berbayar ? PaymentHelper::rupiah($harga) : 'Gratis' ?></b>
                        </div>
                        <div class="summary-row">
                            <span>Jumlah</span>
                            <b>1 Tiket</b>
                        </div>
                        <div class="summary-row summary-total">
                            <span><?= $berbayar ? 'Total Bayar' : 'Total Biaya' ?></span>
                            <b style="color:#4B34DB"><?= $berbayar ? PaymentHelper::rupiah($harga) : 'Gratis' ?></b>
                        </div>
                    </div>
                </aside>
            </div>
        </main>

        <?php ViewHelper::renderFooter(); ?>
    </div>
</body>

</html>