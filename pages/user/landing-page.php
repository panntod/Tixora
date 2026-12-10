<?php

declare(strict_types=1);

require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/ViewHelper.php' : __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/BannerHelper.php' : __DIR__ . '/../../api/helpers/BannerHelper.php';
require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/SpatialHelper.php' : __DIR__ . '/../../api/helpers/SpatialHelper.php';
$db = ViewHelper::getDb();
PaymentHelper::ensureSchema($db);

// Ambil event yang berstatus TERBIT
$baseSql = "
    SELECT e.*, COALESCE(NULLIF(e.nama_penyelenggara, ''), u.nama) AS owner_nama,
           COALESCE(tc.total_pendaftar, 0) AS total_pendaftar, COALESCE(pc.harga_mulai, 0) AS harga_mulai
    FROM events e JOIN users u ON e.owner_id = u.id
    LEFT JOIN (SELECT t.event_id, COUNT(*) AS total_pendaftar FROM tickets t JOIN events ev ON ev.id=t.event_id LEFT JOIN payments p ON p.ticket_id=t.id
                   WHERE " . PaymentHelper::OCCUPIED_SQL . " GROUP BY t.event_id) tc ON tc.event_id = e.id
    LEFT JOIN (SELECT event_id, MIN(harga) AS harga_mulai FROM ticket_categories GROUP BY event_id) pc ON pc.event_id = e.id
    WHERE e.status_verifikasi = 'TERBIT' AND e.deleted_at IS NULL
";
// Acara yang sudah ditutup hanya tampil 1 hari setelah pendaftaran ditutup; acara berjalan tampil lebih dulu.
$events = $db->query($baseSql . " AND e.tanggal_selesai > NOW() - INTERVAL '1 day' ORDER BY (e.tanggal_selesai <= NOW()) ASC, e.tanggal_mulai ASC LIMIT 8")->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Platform Acara &amp; Tiket Digital</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/user/styles.css?v=<?= @filemtime(__DIR__ . '/styles.css') ?: time() ?>">
    <meta name="csrf-token" content="<?= htmlspecialchars(AuthHelper::generateCsrfToken(), ENT_QUOTES) ?>">
    <?php require PAGES_DIR . '_spatial-assets.php'; ?>
</head>

<body>
    <div class="landing-page">
        <?php ViewHelper::renderNavbar('beranda'); ?>

        <section class="hero">
            <div class="container">
                <div class="hero-copy">
                    <div class="hero-badge-row">
                        <span class="badge badge-purple"><span class="badge-dot"></span>Seminar, workshop,
                            konferensi</span>
                    </div>
                    <h1 class="hero-title">Temukan acaranya.<br>Simpan tiketnya.<br><span
                            class="hero-title-accent">Masuk tanpa antre.</span></h1>
                    <p class="hero-lead">TIXORA mempertemukan peserta dan penyelenggara acara<br>kampus maupun umum:
                        pendaftaran, tiket QR, dan<br>persetujuan acara dalam satu tempat.</p>

                    <form action="<?= BASE_URL ?>/jelajah-acara" method="GET" class="search-bar"
                        style="display:flex;align-items:center;padding-right:6px">
                        <input type="text" name="search" class="search-field tx-style-cba6e71c35"
                            placeholder="Cari acara, topik, atau penyelenggara">
                        <button type="submit" class="button button-large primary-button tx-style-2eda1daa91">Cari
                            acara</button>
                    </form>

                    <div class="popular-row">
                        <span>Populer:</span>
                        <a href="<?= BASE_URL ?>/jelajah-acara?kategori=Seminar" class="chip">Seminar</a>
                        <a href="<?= BASE_URL ?>/jelajah-acara?kategori=Workshop" class="chip">Workshop</a>
                        <a href="<?= BASE_URL ?>/jelajah-acara" class="chip">Gratis</a>
                        <a href="<?= BASE_URL ?>/jelajah-acara?sortBy=terdekat" class="chip">Akan Datang</a>
                        <a href="#peta-beranda" class="chip">&#128205; Di peta</a>
                    </div>
                </div>

                <div class="hero-visual">
                    <div class="ticket">
                        <!-- Contoh tiket di hero: banner statis dari generator -->
                        <img style="display:block;width:100%;height:200px;border-radius:16px 16px 0 0"
                            data-default-banner="1" data-layout="ticket" data-kicker="SABTU · 24 OKT 2026"
                            data-title="SENTEK|2026">
                        <div class="ticket-stub">
                            <span class="ticket-notch-left"></span>
                            <span class="ticket-notch-right"></span>
                            <div class="ticket-info">
                                <span class="badge badge-success"><span class="badge-dot"></span>Sah</span>
                                <h3 class="ticket-title">Seminar Nasional Teknologi Informatika</h3>
                                <p class="ticket-meta">Auditorium Utama, Malang · 08.00 WIB</p>
                                <p class="ticket-id">TXR-2610-0482</p>
                            </div>
                            <svg width="84" height="84" viewBox="0 0 9 9" role="img" aria-label="Placeholder kode QR"
                                shape-rendering="crispEdges">
                                <path d="M0 0h3v3H0zM6 0h3v3H6zM0 6h3v3H0z" fill="#0E1128" />
                                <path d="M1 1h1v1H1zM7 1h1v1H7zM1 7h1v1H1z" fill="#FFFFFF" />
                                <path d="M4 0h1v2H4zM4 3h2v1H4zM4 5h1v1H4zM4 7h1v2H4zM6 4h1v1H6zM8 4h1v2H8zM6 7h2v1H6z"
                                    fill="#0E1128" />
                            </svg>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="section tx-style-c1bf29204c">
            <div class="container">
                <div class="section-header tx-style-535c87a53e">
                    <div>
                        <h2 class="section-title">Acara pilihan minggu ini</h2>
                        <p class="section-subtitle">Daftar sekarang sebelum kuota habis.</p>
                    </div>
                </div>

                <?php if (!empty($events)): ?>
                    <div class="chips-row chips-wrap" id="home-chips" role="group" aria-label="Kategori acara" style="margin:0 0 20px">
                        <?php foreach (['Semua', 'Seminar', 'Workshop', 'Konferensi', 'Kompetisi'] as $i => $cat): ?>
                            <button type="button" class="chip<?= $i === 0 ? ' chip-active' : '' ?>" data-cat="<?= $cat ?>" aria-pressed="<?= $i === 0 ? 'true' : 'false' ?>"><?= $cat ?></button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="event-grid event-carousel tx-style-7044f63f91">
                    <?php if (!empty($events)): ?>
                        <?php foreach ($events as $idx => $ev): ?>
                            <?php
                            $sisaKuota = max(0, (int) $ev['kuota'] - (int) $ev['total_pendaftar']);
                            $dateStr = date('d M Y', strtotime($ev['tanggal_mulai']));
                            $ditutup = ViewHelper::isEventClosed($ev);
                            $penuh = !$ditutup && $sisaKuota <= 0;   // kuota habis: kartu abu-abu, pendaftaran ditutup
                            $nonaktif = $ditutup || $penuh;
                            ?>
                            <article class="event-card tx-style-30e741d98e<?= $nonaktif ? ' event-card-closed' : '' ?>" data-kategori="<?= htmlspecialchars((string) $ev['kategori']) ?>">
                                <?= BannerHelper::render($ev, 'card') ?>
                                <div class="event-card-body">
                                    <?php if ($ditutup): ?>
                                        <span class="badge badge-neutral"><span class="badge-dot"></span>Sudah ditutup</span>
                                    <?php elseif ($penuh): ?>
                                        <span class="badge badge-neutral"><span class="badge-dot"></span>Kuota penuh</span>
                                    <?php else: ?>
                                        <span class="badge badge-purple"><span class="badge-dot"></span>Akan datang</span>
                                    <?php endif; ?>
                                    <h3 class="event-card-title"><?= htmlspecialchars($ev['judul_event']) ?></h3>
                                    <?php ViewHelper::renderEventCardMeta($ev); ?>
                                    <div class="event-card-footer tx-style-34c37090dc">
                                        <?php if ((float) $ev['harga_mulai'] > 0): ?>
                                            <b class="event-card-price">Mulai <?= PaymentHelper::rupiah($ev['harga_mulai']) ?></b>
                                        <?php else: ?>
                                            <b class="event-card-price price-free">Gratis</b>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($ditutup): ?>
                                        <span class="button disabled-button closed-button" aria-disabled="true"
                                            style="width:100%;margin-top:12px;text-align:center;cursor:not-allowed">Pendaftaran Ditutup</span>
                                    <?php elseif ($penuh): ?>
                                        <span class="button disabled-button closed-button" aria-disabled="true"
                                            style="width:100%;margin-top:12px;text-align:center;cursor:not-allowed">Pendaftaran Penuh</span>
                                    <?php else: ?>
                                        <a href="<?= BASE_URL ?>/detail-acara?id=<?= $ev['id'] ?>" class="button primary-button"
                                            style="width:100%;margin-top:12px;text-align:center">Lihat Detail &amp; Tiket</a>
                                    <?php endif; ?>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="tx-style-8771fb4e0a">
                            <p class="slate">Belum ada acara yang dipublikasikan saat ini.</p>
                        </div>
                    <?php endif; ?>
                    <div class="tx-style-8771fb4e0a" id="home-empty" style="display:none">
                        <p class="slate">Belum ada acara untuk kategori ini.</p>
                    </div>
                </div>

                <div class="section-cta">
                    <a href="<?= BASE_URL ?>/jelajah-acara" class="see-all-btn">Lihat Semua</a>
                </div>
            </div>
        </section>

        <section class="section" id="peta-beranda" style="height:auto;padding:8px 0 48px">
            <div class="container">
                <?php
                $petaJudul = 'Cari acara di sekitar Anda';
                require PAGES_DIR . 'user/_peta-acara.php';
                ?>
            </div>
        </section>

        <section class="section tx-style-8e4344d65e">
            <div class="container">
                <div class="section-header tx-style-d07120d3fa">
                    <h2 class="section-title">Dari pendaftaran sampai pintu masuk</h2>
                </div>
                <div class="steps">
                    <div class="step">
                        <div class="step-number">1</div>
                        <h3 class="step-title">Temukan acara</h3>
                        <p class="step-text">Cari berdasarkan kategori, tanggal, atau penyelenggara. Status kursi dan
                            jadwal terlihat sebelum mendaftar.</p>
                    </div>
                    <div class="step">
                        <div class="step-number">2</div>
                        <h3 class="step-title">Daftar &amp; Dapatkan Tiket</h3>
                        <p class="step-text">Pilih kategori tiket, isi data peserta, lalu terima e-ticket digital
                            lengkap dengan kode unik.</p>
                    </div>
                    <div class="step">
                        <div class="step-number">3</div>
                        <h3 class="step-title">Tunjukkan kode QR</h3>
                        <p class="step-text">Tiket tersimpan di akun Anda. Petugas memindai kode tiket dan kehadiran
                            Anda langsung terkonfirmasi.</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="section tx-style-ba11ce87eb">
            <div class="container">
                <div class="organizer-card">
                    <div class="organizer-copy">
                        <span class="badge badge-purple"><span class="badge-dot"></span>Untuk penyelenggara</span>
                        <h2 class="organizer-title">Kelola acara dari draf sampai terbit.</h2>
                        <ul class="feature-list">
                            <li class="feature-item"><span class="feature-dot"></span><span>Wizard pembuatan acara
                                    dengan rundown dan kategori tiket.</span></li>
                            <li class="feature-item"><span class="feature-dot"></span><span>Pantau pendaftar, kuota, dan
                                    anggaran (RAB) di satu dasbor.</span></li>
                            <li class="feature-item"><span class="feature-dot"></span><span>Ajukan ke admin, dapatkan
                                    keputusan, lalu publikasikan.</span></li>
                        </ul>
                        <a href="<?= BASE_URL ?>/login?tujuan=acara" class="button button-large primary-button"
                            style="display:inline-flex">Ajukan acara Anda</a>
                    </div>
                    <div class="approval-panel">
                        <div class="panel-label">ALUR PERSETUJUAN</div>
                        <div class="status-carousel">
                            <div class="status-row" tabindex="0" role="group" aria-label="Tahapan alur persetujuan">
                                <span class="badge badge-neutral"><span class="badge-dot"></span>Draf</span>
                                <span class="badge badge-warning"><span class="badge-dot"></span>Menunggu tinjauan</span>
                                <span class="badge badge-info"><span class="badge-dot"></span>Disetujui</span>
                                <span class="badge badge-success"><span class="badge-dot"></span>Terbit</span>
                            </div>
                        </div>
                        <div class="event-row">
                            <span>Seminar Nasional Teknologi Informasi</span>
                            <span class="badge badge-success"><span class="badge-dot"></span>Terbit</span>
                        </div>
                        <p class="panel-note">Alur transparan: ajukan draf acara dan pantau proses verifikasi langsung
                            oleh Admin Kampus.</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="tx-style-61ee32661d">
            <div class="container">
                <div class="cta tx-style-13313b1a3a">
                    <h2 class="cta-title">Punya acara berikutnya? Mulai dari satu draf.</h2>
                    <div class="cta-actions">
                        <a href="<?= BASE_URL ?>/ajukan-akun" class="button button-large white-button">Ajukan Akun</a>
                    </div>
                </div>
            </div>
        </section>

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
    <script src="<?= BASE_URL ?>/assets/event-marquee.js?v=<?= @filemtime(__DIR__ . '/../../assets/event-marquee.js') ?: time() ?>"></script>
    <script>
        // Carousel "Alur persetujuan": tampilkan bayangan putih samar di sisi yang masih bisa digeser
        (function () {
            document.querySelectorAll('.status-carousel').forEach(function (box) {
                var row = box.querySelector('.status-row');
                if (!row) return;
                function update() {
                    var max = row.scrollWidth - row.clientWidth;
                    box.classList.toggle('has-more-left', max > 2 && row.scrollLeft > 2);
                    box.classList.toggle('has-more-right', max > 2 && row.scrollLeft < max - 2);
                }
                row.addEventListener('scroll', update, { passive: true });
                window.addEventListener('resize', update);
                update();
            });
        })();

        // Filter kategori pada kartu acara beranda
        (function () {
            var chips = document.querySelectorAll('#home-chips .chip');
            var grid = document.querySelector('.event-carousel');
            if (!chips.length || !grid) return;
            var cards = grid.querySelectorAll('.event-card');
            var empty = document.getElementById('home-empty');
            chips.forEach(function (chip) {
                chip.addEventListener('click', function () {
                    var cat = chip.getAttribute('data-cat');
                    chips.forEach(function (c) {
                        c.classList.toggle('chip-active', c === chip);
                        c.setAttribute('aria-pressed', c === chip ? 'true' : 'false');
                    });
                    var shown = 0;
                    cards.forEach(function (card) {
                        var ok = cat === 'Semua' || (card.getAttribute('data-kategori') || '').toLowerCase() === cat.toLowerCase();
                        card.style.display = ok ? '' : 'none';
                        if (ok) shown++;
                    });
                    if (empty) empty.style.display = shown ? 'none' : '';
                    grid.scrollLeft = 0;
                });
            });
        })();
    </script>
</body>

</html>