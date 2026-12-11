<?php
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

$petaJson = json_encode(['statuses'=>$statusMeta], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE);
?>
<section class="card admin-map<?= $petaAdminCompact ? ' admin-map--compact' : '' ?>" data-spatial-admin
    data-base-url="<?= htmlspecialchars(BASE_URL, ENT_QUOTES) ?>"
    data-tile-url="<?= htmlspecialchars(SpatialHelper::tileUrl(), ENT_QUOTES) ?>"
    data-tile-attribution="<?= htmlspecialchars(SpatialHelper::tileAttribution(), ENT_QUOTES) ?>">
    <div class="admin-map-head">
        <div><h2 class="admin-map-title">Analitik geografis acara</h2>
            <p class="admin-map-desc">Lokasi resmi terakhir. Statistik mengikuti filter tanggal mulai acara, bukan tanggal transaksi.</p></div>
        <div class="spatial-toolbar">
            <label class="admin-map-heat"><input type="checkbox" data-admin-markers checked> Marker</label>
            <label class="admin-map-heat"><input type="checkbox" data-admin-heat> Heatmap</label>
            <label>Indikator <select class="input" data-admin-mode><option value="events">Kepadatan acara</option><option value="participants">Peserta terdaftar</option><option value="occupancy">Keterisian kuota</option><option value="attendance">Kehadiran terverifikasi</option></select></label>
        </div>
    </div>
    <form class="heatmap-filters" data-admin-filters>
        <label>Mulai tanggal <input class="input" type="date" name="from" min="1900-01-01" max="2099-12-31"></label>
        <label>Sampai tanggal <input class="input" type="date" name="to" min="1900-01-01" max="2099-12-31"></label>
        <label>Tahun <input class="input" type="number" data-admin-year min="1900" max="2099" placeholder="Semua tahun"></label>
        <label>Kategori (nama tepat) <input class="input" name="category" maxlength="100" placeholder="Semua kategori"></label>
        <label>Organisasi (kata kunci) <input class="input" name="organizer" maxlength="255" placeholder="Semua penyelenggara"></label>
        <label>Kota (nama tepat) <input class="input" name="city" maxlength="255" placeholder="Semua kota"></label>
        <div class="heatmap-filter-actions"><button class="button" type="submit">Terapkan filter</button> <button class="button" type="button" data-admin-reset>Reset filter</button></div>
    </form>
    <div class="admin-chips" data-admin-chips role="group" aria-label="Filter status acara"></div>
    <p class="spatial-status" data-admin-feedback role="status" aria-live="polite">Memuat analitik…</p>
    <div class="heatmap-metrics" data-admin-metrics aria-label="Ringkasan seluruh acara yang memenuhi filter"></div>
    <div class="admin-map-body">
        <div class="tixora-map admin-map-canvas" data-admin-map aria-label="Peta acara terdaftar (admin)"></div>
        <aside class="admin-map-aside">
            <div class="admin-map-search"><input type="search" class="input" data-admin-search maxlength="255" placeholder="Cari acara, penyelenggara, kota…" aria-label="Cari acara di peta"><p class="admin-map-summary" data-admin-summary aria-live="polite"></p></div>
            <div class="admin-map-list" data-admin-list></div>
        </aside>
    </div>
    <div class="heatmap-legend" data-admin-legend hidden><strong data-admin-legend-title></strong><div class="heatmap-gradient"></div><div class="heatmap-scale" data-admin-scale></div><p class="spatial-map-note" data-admin-legend-note></p></div>
    <p class="spatial-map-note" data-admin-viewport aria-live="polite"></p>
    <p class="spatial-map-note" data-admin-diagnostics></p>
    <details class="admin-noloc" data-admin-noloc hidden><summary data-admin-noloc-title></summary><ul data-admin-noloc-list></ul></details>
    <section class="heatmap-rank"><h3>Peringkat kelompok koordinat — <span data-admin-rank-mode></span></h3><p class="spatial-map-note">Koordinat sama persis, bukan identitas gedung. Maksimal 20 lokasi teratas.</p><div class="heatmap-table-wrap"><table class="spatial-city-list"><thead><tr><th>Lokasi / koordinat</th><th>Acara</th><th>Peserta</th><th>Keterisian</th><th>Kehadiran</th></tr></thead><tbody data-admin-rank></tbody></table></div></section>
    <section class="heatmap-rank"><h3>Distribusi kota (seluruh hasil filter)</h3><div class="heatmap-table-wrap"><table class="spatial-city-list"><thead><tr><th>Kota</th><th>Acara</th><th>Terpetakan</th><th>Peserta</th><th>Keterisian</th><th>Kehadiran</th></tr></thead><tbody data-admin-cities></tbody></table></div><p class="spatial-map-note">Maksimal 20 kota teratas menurut indikator.</p></section>
    <script type="application/json" data-admin-data><?= $petaJson ?: '{"statuses":[]}' ?></script>
</section>
<script defer src="<?= BASE_URL ?>/assets/spatial-admin.js?v=<?= @filemtime(__DIR__.'/../../assets/spatial-admin.js') ?: time() ?>"></script>
