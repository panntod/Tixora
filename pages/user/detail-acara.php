<?php

declare(strict_types=1);

require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/ViewHelper.php' : __DIR__ . '/../../../api/helpers/ViewHelper.php';
require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/BannerHelper.php' : __DIR__ . '/../../../api/helpers/BannerHelper.php';
require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/SpatialHelper.php' : __DIR__ . '/../../../api/helpers/SpatialHelper.php';
require_once __DIR__ . '/../../api/helpers/EventLocationHelper.php';
$db = ViewHelper::getDb();
$locationApprovalSql=EventLocationHelper::approvedAtSql($db);
PaymentHelper::ensureSchema($db);

$eventId = trim($_GET['id'] ?? '');

$event = null;
if (!empty($eventId)) {
    $locationSelect = SpatialHelper::hasLocationColumn($db)
        ? 'ST_Y(e.location::geometry) AS location_latitude, ST_X(e.location::geometry) AS location_longitude,'
        : 'NULL AS location_latitude, NULL AS location_longitude,';
    $stmt = $db->prepare("
        SELECT e.*, " . $locationSelect . " {$locationApprovalSql},
               COALESCE(NULLIF(e.nama_penyelenggara, ''), u.nama) AS owner_nama,
               COALESCE(tc.total_pendaftar, 0) AS total_pendaftar
        FROM events e
        JOIN users u ON e.owner_id = u.id
        LEFT JOIN (SELECT t.event_id, COUNT(*) AS total_pendaftar FROM tickets t JOIN events ev ON ev.id=t.event_id LEFT JOIN payments p ON p.ticket_id=t.id
                   WHERE t.event_id = :ticket_event_id AND " . PaymentHelper::OCCUPIED_SQL . " GROUP BY t.event_id) tc ON tc.event_id = e.id
        WHERE e.id = :id AND e.status_verifikasi = 'TERBIT' AND e.deleted_at IS NULL
    ");
    $stmt->execute(['id' => $eventId, 'ticket_event_id' => $eventId]);
    $event = $stmt->fetch();
}

if (!$event) {
    header('Location: ' . BASE_URL . '/jelajah-acara?notfound=1');
    exit;
}

$locationChangedAt=$event['location_changed_at'] ?? null;
header('Cache-Control: no-store');

$stmtCategories = $db->prepare("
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
$stmtCategories->execute(['event_id' => $event['id'], 'ticket_event_id' => $event['id']]);
$ticketCategories = $stmtCategories->fetchAll();

$stmtRundowns = $db->prepare("SELECT * FROM rundowns WHERE event_id = :event_id ORDER BY waktu_mulai ASC");
$stmtRundowns->execute(['event_id' => $event['id']]);
$rundowns = $stmtRundowns->fetchAll();

// Pengunjung belum login: simpan halaman ini agar setelah login langsung kembali ke sini.
$currentUser = ViewHelper::getCurrentUser();
$isGuest = $currentUser === null;
if ($isGuest && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $_SESSION['after_login'] = BASE_URL . '/detail-acara?id=' . rawurlencode((string) $event['id']);
}

$sisaKuota = max(0, (int) $event['kuota'] - (int) $event['total_pendaftar']);
$eventTerbuka = $event['status_verifikasi'] === 'TERBIT'
    && strtotime($event['tanggal_mulai']) > time() && strtotime($event['tanggal_selesai']) > time();

// Kategori yang masih punya kursi; kategori pertama yang tersedia dipilih secara bawaan
$sisaKategori = [];
$defaultCatId = null;
foreach ($ticketCategories as $c) {
    $sisaKategori[$c['id']] = max(0, (int) $c['kuota'] - (int) $c['terpakai']);
    if ($defaultCatId === null && $sisaKategori[$c['id']] > 0 && $sisaKuota > 0) {
        $defaultCatId = $c['id'];
    }
}
$hargaDefault = 0.0;
foreach ($ticketCategories as $c) {
    if ($c['id'] === $defaultCatId) {
        $hargaDefault = (float) $c['harga'];
    }
}
$dateFormatted = date('d M Y · H:i', strtotime($event['tanggal_mulai'])) . '–' . date('H:i', strtotime($event['tanggal_selesai'])) . ' WIB';
$kickerDate = strtoupper(date('d M Y', strtotime($event['tanggal_mulai'])));

// Tautan bagikan, meta Open Graph (pratinjau di WhatsApp/media sosial), dan pengingat kalender
$shareUrl = ViewHelper::absoluteUrl('/detail-acara?id=' . rawurlencode((string) $event['id']));
$shareText = $event['judul_event'] . ' - ' . date('d M Y', strtotime($event['tanggal_mulai']))
    . ' di ' . $event['nama_tempat'] . ', ' . $event['kota'] . '. Daftar di Tixora:';
$ogDesc = mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', (string) $event['deskripsi'])), 0, 160, '...');
$ogImage = null;
if (BannerHelper::variant($event) === null) {
    $bannerPath = trim((string) $event['banner_url']);
    $ogImage = preg_match('#^https?://#i', $bannerPath) ? $bannerPath : ViewHelper::absoluteUrl('/' . ltrim($bannerPath, '/'));
}
$waUrl = 'https://wa.me/?text=' . rawurlencode($shareText . ' ' . $shareUrl);
$fbUrl = 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode($shareUrl);
$xUrl = 'https://twitter.com/intent/tweet?text=' . rawurlencode($shareText) . '&url=' . rawurlencode($shareUrl);
$gcalUrl = 'https://calendar.google.com/calendar/render?action=TEMPLATE'
    . '&text=' . rawurlencode((string) $event['judul_event'])
    . '&dates=' . ViewHelper::toCalendarUtc((string) $event['tanggal_mulai']) . '/' . ViewHelper::toCalendarUtc((string) $event['tanggal_selesai'])
    . '&details=' . rawurlencode('Info dan tiket: ' . $shareUrl)
    . '&location=' . rawurlencode($event['nama_tempat'] . ', ' . $event['kota']);
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — <?= htmlspecialchars($event['judul_event']) ?></title>
    <meta name="description" content="<?= htmlspecialchars($ogDesc) ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="TIXORA">
    <meta property="og:title" content="<?= htmlspecialchars($event['judul_event']) ?>">
    <meta property="og:description" content="<?= htmlspecialchars($ogDesc) ?>">
    <meta property="og:url" content="<?= htmlspecialchars($shareUrl) ?>">
    <?php if ($ogImage): ?><meta property="og:image" content="<?= htmlspecialchars($ogImage) ?>"><?php endif; ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>/user/styles.css">
    <?php require PAGES_DIR . '_spatial-assets.php'; ?>
    <script>
        function formatRupiah(n) {
            return n > 0 ? 'Rp' + Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.') : 'Gratis (Rp0)';
        }

        function switchTab(evt, tabName) {
            document.querySelectorAll('.tab').forEach(t => t.classList.remove('tab-active'));
            evt.target.classList.add('tab-active');
            document.querySelectorAll('.tab-content').forEach(c => c.style.display = 'none');
            const target = document.getElementById('tab-' + tabName);
            if (target) target.style.display = 'block';
        }
    </script>
</head>

<body>
    <div class="frame tx-style-ec8b1bf3f3">
        <?php ViewHelper::renderNavbar('jelajah'); ?>

        <main class="page-body tx-style-3ed493afbb">
            <p class="breadcrumb"><a href="<?= BASE_URL ?>/jelajah-acara"
                    style="color:inherit;text-decoration:none">Jelajahi acara</a> /
                <?= htmlspecialchars($event['kategori']) ?>
            </p>

            <!-- Banner acara -->
            <div style="border-radius:16px;overflow:hidden;margin-bottom:24px;line-height:0;background:#F1F1F7">
                <?= BannerHelper::render($event, 'wide', ['kicker' => strtoupper((string) $event['kategori']) . ' · ' . $kickerDate]) ?>
            </div>

            <div class="two-col tx-style-c2f8546b67">
                <div class="col-main">
                    <?php if (ViewHelper::isEventClosed($event)): ?>
                        <span class="badge badge-neutral"><span class="badge-dot"></span>Sudah ditutup</span>
                    <?php else: ?>
                        <span class="badge badge-purple"><span
                                class="badge-dot"></span><?= htmlspecialchars($event['status_verifikasi'] === 'TERBIT' ? 'Akan datang' : $event['status_verifikasi']) ?></span>
                    <?php endif; ?>
                    <h1 class="page-title tx-style-d60550f657"><?= htmlspecialchars($event['judul_event']) ?></h1>
                    <div class="meta-row">
                        <span><?= $dateFormatted ?></span>
                        <span><?= htmlspecialchars($event['nama_tempat']) ?>,
                            <?= htmlspecialchars($event['kota']) ?><?php if ($locationChangedAt): ?> · Lokasi diperbarui<?php endif; ?></span>
                        <span>Oleh <?= htmlspecialchars($event['owner_nama']) ?></span>
                    </div>

                    <div class="tabs tx-style-583f758bc5">
                        <span class="tab tab-active" onclick="switchTab(event, 'tentang')">Tentang</span>
                        <span class="tab" onclick="switchTab(event, 'rundown')">Rundown</span>
                        <span class="tab" onclick="switchTab(event, 'lokasi')">Lokasi</span>
                    </div>

                    <div id="tab-tentang" class="tab-content">
                        <?php foreach (preg_split('/(?:\R[ \t]*){2,}/', trim((string) $event['deskripsi'])) as $para): ?>
                            <?php if (trim($para) === '') { continue; } ?>
                            <p class="tx-style-251e645222 desc-para"><?= nl2br(htmlspecialchars(trim($para))) ?></p>
                        <?php endforeach; ?>
                    </div>

                    <div id="tab-rundown" class="tab-content" style="display:none">
                        <h2 class="tx-style-050fbb4f52">Rundown Acara</h2>
                        <?php if (!empty($rundowns)): ?>
                            <?php foreach ($rundowns as $rd): ?>
                                <div class="rundown-row">
                                    <span class="rundown-time"><?= htmlspecialchars($rd['waktu_mulai']) ?></span>
                                    <div>
                                        <b><?= htmlspecialchars($rd['judul_sesi']) ?></b>
                                        <?php if (!empty($rd['pembicara'])): ?>
                                            · <?= htmlspecialchars($rd['pembicara']) ?>
                                        <?php endif; ?>
                                        <?php if (!empty($rd['keterangan'])): ?>
                                            <p class="slate" style="font-size:13px;margin:4px 0 0">
                                                <?= htmlspecialchars($rd['keterangan']) ?>
                                            </p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p class="slate">Rundown detail akan diumumkan oleh penyelenggara menjelang acara.</p>
                        <?php endif; ?>
                    </div>

                    <div id="tab-lokasi" class="tab-content" style="display:none">
                        <h2 class="tx-style-050fbb4f52">Lokasi Penyelenggaraan</h2>
                        <?php if ($locationChangedAt): ?><div class="alert alert-info" role="status">Lokasi resmi diperbarui <?= htmlspecialchars(date('d/m/Y H:i',strtotime($locationChangedAt))) ?> WIB. Gunakan lokasi terbaru di bawah.</div><?php endif; ?>
                        <p class="tx-style-251e645222">
                            <b><?= htmlspecialchars($event['nama_tempat']) ?></b><br>
                            <?= htmlspecialchars($event['kota']) ?>, Indonesia.
                        </p>
                        <?php if ($event['location_latitude'] !== null && $event['location_longitude'] !== null): ?>
                            <?php $mapDestination = (float) $event['location_latitude'] . ',' . (float) $event['location_longitude']; ?>
                            <div class="tixora-map tixora-map--detail" data-spatial-location-map
                                data-latitude="<?= htmlspecialchars((string) $event['location_latitude'], ENT_QUOTES) ?>"
                                data-longitude="<?= htmlspecialchars((string) $event['location_longitude'], ENT_QUOTES) ?>"
                                data-title="<?= htmlspecialchars($event['nama_tempat'], ENT_QUOTES) ?>"
                                data-tile-url="<?= htmlspecialchars(SpatialHelper::tileUrl(), ENT_QUOTES) ?>"
                                data-tile-attribution="<?= htmlspecialchars(SpatialHelper::tileAttribution(), ENT_QUOTES) ?>"
                                aria-label="Peta lokasi event"></div>
                            <p style="margin-top:12px"><a class="button secondary-button" target="_blank" rel="noopener noreferrer"
                                href="https://www.google.com/maps/dir/?api=1&amp;destination=<?= rawurlencode($mapDestination) ?>">Buka navigasi Google Maps</a></p>
                        <?php else: ?>
                            <div class="alert alert-info" style="margin-top:12px">Penyelenggara belum menambahkan titik koordinat untuk lokasi acara ini.</div>
                        <?php endif; ?>
                    </div>
                </div>

                <aside class="col-side card card-raised">
                    <h2 class="card-title">Pilih tiket</h2>
                    <form method="GET" action="<?= BASE_URL ?>/pendaftaran">
                        <input type="hidden" name="event_id" value="<?= htmlspecialchars($event['id']) ?>">
                        <div class="stack gap-10">
                            <?php if (!empty($ticketCategories)): ?>
                                <?php foreach ($ticketCategories as $idx => $cat): ?>
                                    <?php
                                    $sisaCat = $sisaKategori[$cat['id']];
                                    $habis = $sisaCat <= 0 || $sisaKuota <= 0;
                                    $dipilih = $cat['id'] === $defaultCatId;
                                    $hargaCat = (float) $cat['harga'];
                                    ?>
                                    <label class="option <?= $dipilih ? 'option-selected' : '' ?>"
                                        style="cursor:<?= $habis ? 'not-allowed' : 'pointer' ?>;display:flex;align-items:center;justify-content:space-between;<?= $habis ? 'opacity:.55' : '' ?>">
                                        <div style="display:flex;align-items:center;gap:10px">
                                            <input type="radio" name="category_id" value="<?= htmlspecialchars($cat['id']) ?>"
                                                data-harga="<?= $hargaCat ?>" <?= $dipilih ? 'checked' : '' ?> <?= $habis ? 'disabled' : '' ?>
                                                onchange="document.querySelectorAll('.col-side .option').forEach(el=>el.classList.remove('option-selected'));this.closest('.option').classList.add('option-selected');document.getElementById('total-biaya').textContent=formatRupiah(parseFloat(this.dataset.harga))">
                                            <div>
                                                <b><?= htmlspecialchars($cat['nama_kategori']) ?></b>
                                                <div class="slate"><?= $habis ? 'Habis' : 'Sisa ' . $sisaCat . ' kursi' ?>
                                                    <?= $cat['wajib_ktm'] ? '· Wajib KTM' : '' ?>
                                                </div>
                                            </div>
                                        </div>
                                        <b
                                            class="option-price"><?= $hargaCat > 0 ? PaymentHelper::rupiah($hargaCat) : 'Gratis' ?></b>
                                    </label>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <label class="option option-selected"
                                    style="cursor:pointer;display:flex;align-items:center;justify-content:space-between">
                                    <div style="display:flex;align-items:center;gap:10px">
                                        <input type="radio" name="category_id" value="" checked>
                                        <div>
                                            <b>Tiket Reguler</b>
                                            <div class="slate">Tersisa <?= $sisaKuota ?> kursi</div>
                                        </div>
                                    </div>
                                    <b class="option-price">Gratis</b>
                                </label>
                            <?php endif; ?>
                        </div>

                        <div class="row-between tx-style-bf720c4bb6" style="margin-top:16px">
                            <b>Sisa Kuota</b>
                            <span class="badge badge-purple"><?= $sisaKuota ?> kursi</span>
                        </div>

                        <div class="total-row" style="margin-top:16px">
                            <span>Biaya</span>
                            <b class="total-value"
                                id="total-biaya"><?= $hargaDefault > 0 ? PaymentHelper::rupiah($hargaDefault) : 'Gratis (Rp0)' ?></b>
                        </div>

                        <?php if (!$eventTerbuka): ?>
                            <button type="button" disabled class="button button-large closed-button full-width"
                                style="margin-top:16px">
                                Pendaftaran Ditutup
                            </button>
                        <?php elseif ($sisaKuota <= 0 || (!empty($ticketCategories) && $defaultCatId === null)): ?>
                            <button type="button" disabled class="button button-large disabled-button full-width"
                                style="margin-top:16px">
                                Tiket Habis
                            </button>
                        <?php elseif ($isGuest): ?>
                            <a href="<?= BASE_URL ?>/login?info=wajib-login"
                                class="button button-large primary-button full-width"
                                style="margin-top:16px;text-align:center">
                                Silakan login dahulu
                            </a>
                            <p class="help" style="margin-top:8px;text-align:center">
                                Belum punya akun? <a href="<?= BASE_URL ?>/register" class="link-text"
                                    style="color:#4B34DB;font-weight:700">Daftar akun</a>
                            </p>
                        <?php else: ?>
                            <button type="submit" class="button button-large primary-button full-width tx-style-1b0f4999d2"
                                style="margin-top:16px;cursor:pointer">
                                Daftar Sekarang
                            </button>
                        <?php endif; ?>
                    </form>
                    <p class="help tx-style-91a87015f4" style="margin-top:12px">Tiket gratis langsung aktif. Tiket
                        berbayar aktif setelah pembayaran berhasil; kursi ditahan
                        <?= PaymentHelper::PAYMENT_WINDOW_HOURS ?> jam selama menunggu pembayaran.
                    </p>

                    <div class="share-box">
                        <h3 class="share-title">Bagikan acara</h3>
                        <div class="share-row">
                            <a href="<?= htmlspecialchars($waUrl) ?>" target="_blank" rel="noopener" class="icon-btn" title="Bagikan ke WhatsApp" aria-label="Bagikan ke WhatsApp">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12.04 2a9.9 9.9 0 0 0-8.5 14.9L2 22l5.25-1.38A9.9 9.9 0 1 0 12.04 2zm0 1.8a8.1 8.1 0 1 1-4.13 15.07l-.3-.18-3.1.82.83-3.02-.2-.31A8.1 8.1 0 0 1 12.04 3.8zM8.6 7.6c-.16 0-.42.06-.64.3-.22.25-.84.82-.84 2s.86 2.32.98 2.48c.12.16 1.67 2.66 4.12 3.62 2.04.8 2.45.64 2.9.6.44-.04 1.42-.58 1.62-1.14.2-.56.2-1.04.14-1.14-.06-.1-.22-.16-.46-.28-.24-.12-1.42-.7-1.64-.78-.22-.08-.38-.12-.54.12-.16.24-.62.78-.76.94-.14.16-.28.18-.52.06-.24-.12-1.02-.38-1.94-1.2-.72-.64-1.2-1.42-1.34-1.66-.14-.24-.02-.37.1-.49.1-.1.24-.28.36-.42.12-.14.16-.24.24-.4.08-.16.04-.3-.02-.42-.06-.12-.54-1.3-.74-1.78-.2-.46-.4-.4-.54-.4z"/></svg>
                            </a>
                            <a href="<?= htmlspecialchars($fbUrl) ?>" target="_blank" rel="noopener" class="icon-btn" title="Bagikan ke Facebook" aria-label="Bagikan ke Facebook">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M13.5 22v-8.2h2.8l.5-3.3h-3.3V8.4c0-.9.4-1.7 1.8-1.7h1.6V3.9S15.6 3.6 14.3 3.6c-2.7 0-4.4 1.6-4.4 4.5v2.4H7v3.3h2.9V22h3.6z"/></svg>
                            </a>
                            <a href="<?= htmlspecialchars($xUrl) ?>" target="_blank" rel="noopener" class="icon-btn" title="Bagikan ke X" aria-label="Bagikan ke X">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.75 3h3.07l-6.7 7.66L22 21h-6.17l-4.83-6.32L5.47 21H2.4l7.17-8.2L2 3h6.33l4.37 5.78L17.75 3zm-1.08 16.17h1.7L7.4 4.74H5.58l11.09 14.43z"/></svg>
                            </a>
                            <button type="button" class="icon-btn" data-share-copy data-url="<?= htmlspecialchars($shareUrl) ?>" title="Salin tautan" aria-label="Salin tautan acara">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.07 0l3-3a5 5 0 0 0-7.07-7.07l-1.5 1.5"/><path d="M14 11a5 5 0 0 0-7.07 0l-3 3a5 5 0 0 0 7.07 7.07l1.5-1.5"/></svg>
                            </button>
                            <button type="button" class="icon-btn" data-share-native hidden title="Bagikan lewat aplikasi lain" aria-label="Bagikan lewat aplikasi lain"
                                data-url="<?= htmlspecialchars($shareUrl) ?>" data-title="<?= htmlspecialchars($event['judul_event']) ?>" data-text="<?= htmlspecialchars($shareText) ?>">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="M8.6 13.5l6.8 4M15.4 6.5l-6.8 4"/></svg>
                            </button>
                        </div>
                        <p class="help" id="share-note" role="status" aria-live="polite"></p>

                        <?php if ($eventTerbuka): ?>
                            <h3 class="share-title">Pengingat jadwal</h3>
                            <div class="share-row">
                                <a href="<?= htmlspecialchars($gcalUrl) ?>" target="_blank" rel="noopener" class="icon-btn" title="Tambahkan ke Google Kalender" aria-label="Tambahkan ke Google Kalender">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                </aside>
            </div>
        </main>

        <footer class="footer">
            <div class="container tx-style-a3d12b9b83">
                <div>
                    <div class="logo">
                        <img class="logo-img" src="<?= BASE_URL ?>/assets/logo.png" alt="Logo TIXORA">
                    </div>
                    <p class="footer-text">Platform acara dan tiket digital.</p>
                </div>
                <nav class="footer-links">
                    <a href="#">Bantuan</a>
                    <a href="#">Syarat &amp; ketentuan</a>
                    <a href="#">Kebijakan privasi</a>
                </nav>
            </div>
        </footer>
    </div>
    <script src="<?= BASE_URL ?>/assets/default-banner.js"></script>
    <script src="<?= BASE_URL ?>/assets/event-actions.js"></script>
</body>

</html>