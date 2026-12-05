<?php
// Peta acara untuk ADMIN (dipakai di Dasbor dan Sebaran event).
// Beda dengan peta peserta: memuat SEMUA acara bertitik lokasi (semua status), penanda berwarna
// per status, filter status + pencarian, panel daftar, dan tautan ke halaman tinjauan admin.
// Butuh variabel dari halaman pemanggil: $db. Opsional: $petaAdminCompact (bool).
require_once __DIR__ . '/../../api/helpers/SpatialHelper.php';
require_once __DIR__ . '/_helpers.php';
require_once PAGES_DIR . '_spatial-assets.php';

$petaAdminCompact = (bool) ($petaAdminCompact ?? false);
$statusColors = [
    'MENUNGGU_TINJAUAN' => '#D97706',
    'DISETUJUI' => '#2563EB',
    'TERBIT' => '#16A34A',
    'SELESAI' => '#0891B2',
    'DITOLAK' => '#DC2626',
    'BATAL' => '#7F1D1D',
    'DRAF' => '#8A90A6',
];
$statusMeta = [];
foreach ($statusColors as $key => $color) {
    $statusMeta[] = ['key' => $key, 'label' => adm_status_label($key), 'color' => $color];
}

$petaItems = [];
$petaNoLoc = [];
$petaNoLocTotal = 0;
$petaError = '';
if (!SpatialHelper::hasLocationColumn($db)) {
    $petaError = 'Fitur peta belum aktif: kolom lokasi belum ada di database. Jalankan "php bin/migrate.php" (butuh ekstensi PostGIS).';
} else {
    try {
        $rows = $db->query(<<<'SQL'
            SELECT e.id::text AS id, e.judul_event AS title, e.nama_tempat AS venue, e.kota AS city,
                   e.kategori AS category, e.status_verifikasi AS status, e.tanggal_mulai AS starts_at,
                   COALESCE(NULLIF(e.nama_penyelenggara, ''), u.nama) AS organizer,
                   ST_Y(e.location::geometry) AS latitude, ST_X(e.location::geometry) AS longitude
            FROM events e JOIN users u ON u.id = e.owner_id
            WHERE e.deleted_at IS NULL AND e.location IS NOT NULL
            ORDER BY e.tanggal_mulai DESC, e.id DESC
            LIMIT 1000
SQL
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $lat = (float) $r['latitude'];
            $lng = (float) $r['longitude'];
            if (!is_finite($lat) || !is_finite($lng)) {
                continue;
            }
            $st = adm_status_norm($r['status']);
            $petaItems[] = [
                'id' => (string) $r['id'], 'title' => (string) $r['title'], 'venue' => (string) $r['venue'],
                'city' => (string) $r['city'], 'category' => (string) $r['category'], 'status' => $st,
                'date' => adm_tgl((string) $r['starts_at'], true), 'organizer' => (string) $r['organizer'],
                'lat' => $lat, 'lng' => $lng,
            ];
        }
        // Hanya pengajuan yang belum diputuskan admin (belum disetujui/terbit), agar mudah dibatalkan/ditolak.
        $petaNoLocTotal = (int) $db->query("SELECT COUNT(*) FROM events WHERE deleted_at IS NULL AND location IS NULL AND status_verifikasi = 'MENUNGGU_TINJAUAN'")->fetchColumn();
        $petaNoLoc = $db->query(<<<'SQL'
            SELECT e.id::text AS id, e.judul_event AS title, e.kota AS city, e.status_verifikasi AS status,
                   COALESCE(NULLIF(e.nama_penyelenggara, ''), u.nama) AS organizer
            FROM events e JOIN users u ON u.id = e.owner_id
            WHERE e.deleted_at IS NULL AND e.location IS NULL
              AND e.status_verifikasi = 'MENUNGGU_TINJAUAN'
            ORDER BY e.created_at DESC LIMIT 50
SQL
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('[TIXORA] peta admin: ' . $e->getMessage());
        $petaError = 'Data peta belum dapat dimuat. Periksa log server.';
    }
}
$petaJson = json_encode(['statuses' => $statusMeta, 'items' => $petaItems],
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
if ($petaJson === false) {
    $petaJson = '{"statuses":[],"items":[]}';
}
?>
<section class="card admin-map<?= $petaAdminCompact ? ' admin-map--compact' : '' ?>" data-spatial-admin
    data-base-url="<?= htmlspecialchars(BASE_URL, ENT_QUOTES) ?>"
    data-tile-url="<?= htmlspecialchars(SpatialHelper::tileUrl(), ENT_QUOTES) ?>"
    data-tile-attribution="<?= htmlspecialchars(SpatialHelper::tileAttribution(), ENT_QUOTES) ?>">
    <div class="admin-map-head">
        <div>
            <h2 class="admin-map-title">Peta acara terdaftar</h2>
            <p class="admin-map-desc">Semua acara dari penyelenggara beserta statusnya. Warna penanda menunjukkan status acara; klik penanda atau item daftar untuk melihat ringkasan dan membuka tinjauan.</p>
        </div>
        <label class="admin-map-heat"><input type="checkbox" data-admin-heat> Heatmap kepadatan</label>
    </div>

    <?php if ($petaError): ?>
        <div class="alert alert-error"><?= htmlspecialchars($petaError) ?></div>
    <?php else: ?>
        <div class="admin-chips" data-admin-chips role="group" aria-label="Filter status acara"></div>
        <div class="admin-map-body">
            <div class="tixora-map admin-map-canvas" data-admin-map aria-label="Peta acara terdaftar (admin)"></div>
            <aside class="admin-map-aside">
                <div class="admin-map-search">
                    <input type="search" class="input" data-admin-search placeholder="Cari acara, penyelenggara, kota…" aria-label="Cari acara di peta">
                    <p class="admin-map-summary" data-admin-summary aria-live="polite"></p>
                </div>
                <div class="admin-map-list" data-admin-list></div>
            </aside>
        </div>
        <script type="application/json" data-admin-data><?= $petaJson ?></script>

        <?php if ($petaNoLocTotal > 0): ?>
            <details class="admin-noloc">
                <summary><?= number_format($petaNoLocTotal, 0, ',', '.') ?> pengajuan acara belum memiliki titik lokasi (tidak tampil di peta)</summary>
                <p class="admin-noloc-hint">Hanya acara yang masih dalam pengajuan. Buka tinjauan untuk menolak/membatalkan pengajuan.</p>
                <ul>
                    <?php foreach ($petaNoLoc as $n): ?>
                        <li>
                            <a href="<?= BASE_URL ?>/admin/tinjauan-acara?id=<?= urlencode((string) $n['id']) ?>"><?= adm_h($n['title']) ?></a>
                            <span class="badge badge-sm <?= adm_status_badge($n['status']) ?>"><?= adm_h(adm_status_label($n['status'])) ?></span>
                            <span class="admin-noloc-meta"><?= adm_h($n['organizer']) ?><?= $n['city'] !== '' ? ' · ' . adm_h($n['city']) : '' ?></span>
                            <a class="admin-noloc-action" href="<?= BASE_URL ?>/admin/tinjauan-acara?id=<?= urlencode((string) $n['id']) ?>">Tinjau &amp; tolak</a>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($petaNoLocTotal > count($petaNoLoc)): ?>
                    <p class="admin-noloc-meta">Menampilkan <?= count($petaNoLoc) ?> terbaru dari <?= number_format($petaNoLocTotal, 0, ',', '.') ?> acara.</p>
                <?php endif; ?>
            </details>
        <?php endif; ?>
    <?php endif; ?>
</section>
<script defer src="<?= BASE_URL ?>/assets/spatial-admin.js?v=<?= @filemtime(__DIR__ . '/../../assets/spatial-admin.js') ?: time() ?>"></script>