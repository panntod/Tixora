<?php
declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/../../api/helpers/SpatialHelper.php';
require_once __DIR__ . '/_helpers.php';

$db = ViewHelper::getDb();
$admin = ViewHelper::requireLogin(AuthHelper::ROLE_ADMIN);
$activePage = 'spatial';
$menungguCount = (int) $db->query("SELECT COUNT(*) FROM events WHERE deleted_at IS NULL AND status_verifikasi = 'MENUNGGU_TINJAUAN'")->fetchColumn();

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Admin — Sebaran Event</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/admin/styles.css">
    <script src="<?= BASE_URL ?>/admin/responsive.js" defer></script>
</head>
<body>
<div class="frame">
    <div class="app">
        <?php require __DIR__ . '/_sidebar.php'; ?>
        <main class="main">
            <p class="crumb">Analitik / Sebaran event</p>
            <div class="head">
                <div>
                    <h1 class="page-title">Sebaran event</h1>
                    <p class="page-subtitle">Pantau di mana saja acara terdaftar, apa pun statusnya, berdasarkan titik lokasi yang disimpan penyelenggara.</p>
                </div>
            </div>

            <div style="margin-bottom:20px">
                <?php require __DIR__ . '/_peta-admin.php'; ?>
            </div>
        </main>
    </div>
</div>
</body>
</html>