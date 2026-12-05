<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/../../api/helpers/SpatialHelper.php';
$db = ViewHelper::getDb();

// Peta ini dipisah dari halaman Jelajah Acara agar daftar acara tetap rapi.
// Filter yang dibawa dari halaman daftar: kata kunci dan satu kategori.
$petaSearch = (isset($_GET['search']) && is_scalar($_GET['search'])) ? trim((string) $_GET['search']) : '';
$petaKategori = (isset($_GET['kategori']) && is_scalar($_GET['kategori'])) ? trim((string) $_GET['kategori']) : '';
$petaJudul = 'Peta acara';
$petaHeat = true;
$kembali = array_filter(['search' => $petaSearch, 'kategori' => $petaKategori]);
$kembaliUrl = BASE_URL . '/jelajah-acara' . ($kembali ? '?' . http_build_query($kembali) : '');
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Peta Acara</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/user/styles.css">
    <meta name="csrf-token" content="<?= htmlspecialchars(AuthHelper::generateCsrfToken(), ENT_QUOTES) ?>">
    <?php require PAGES_DIR . '_spatial-assets.php'; ?>
</head>

<body>
    <div class="frame">
        <?php ViewHelper::renderNavbar('peta'); ?>

        <main class="page-body tx-style-27072cba65">
            <p class="breadcrumb"><a href="<?= htmlspecialchars($kembaliUrl) ?>" style="text-decoration:none">&larr; Kembali ke daftar acara</a></p>
            <div style="margin-top:12px">
                <?php require PAGES_DIR . 'user/_peta-acara.php'; ?>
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
</body>

</html>