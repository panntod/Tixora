<?php
// Komponen peta pencarian acara (dipakai di Beranda dan Jelajah Acara).
// Variabel opsional dari halaman pemanggil:
//   $petaSearch   (string) kata kunci pencarian aktif
//   $petaKategori (string) kategori aktif
//   $petaJudul    (string) judul bagian
//   $petaHeat     (bool)   tampilkan toggle heatmap
$petaSearch = (string) ($petaSearch ?? '');
$petaKategori = (string) ($petaKategori ?? '');
$petaJudul = (string) ($petaJudul ?? 'Cari acara lewat peta');
$petaHeat = (bool) ($petaHeat ?? false);
?>
<section class="card spatial-explorer" id="peta-acara" data-spatial-explorer>
    <div class="spatial-explorer-head">
        <div class="spatial-explorer-intro">
            <h2 class="spatial-explorer-title"><?= htmlspecialchars($petaJudul, ENT_QUOTES) ?></h2>
            <p class="spatial-explorer-desc">Temukan acara yang paling dekat dengan Anda. Arahkan kursor ke penanda untuk melihat info singkat, lalu klik untuk membuka detail acara.</p>
        </div>
        <div class="spatial-toolbar">
            <?php if ($petaHeat): ?>
                <label class="spatial-check"><input type="checkbox" data-spatial-heat-toggle> Heatmap</label>
            <?php endif; ?>
            <label class="field" style="font-size:13px">Radius
                <select class="input" data-spatial-radius>
                    <option value="1">1 km</option><option value="5" selected>5 km</option>
                    <option value="10">10 km</option><option value="25">25 km</option><option value="50">50 km</option>
                </select>
            </label>
            <button type="button" class="button primary-button" data-spatial-nearby-button>Cari acara di sekitar saya</button>
            <button type="button" class="button secondary-button" data-spatial-select-origin>Pilih titik di peta</button>
        </div>
    </div>
    <p class="spatial-status" data-spatial-count aria-live="polite"></p>
    <p class="spatial-status" data-spatial-nearby-status aria-live="polite"></p>
    <div class="tixora-map tixora-map--explore" data-spatial-events-map
        data-base-url="<?= htmlspecialchars(BASE_URL, ENT_QUOTES) ?>"
        data-endpoint="<?= htmlspecialchars(BASE_URL . '/api/spatial/events', ENT_QUOTES) ?>"
        data-search="<?= htmlspecialchars($petaSearch, ENT_QUOTES) ?>"
        data-category="<?= htmlspecialchars($petaKategori, ENT_QUOTES) ?>"
        data-tile-url="<?= htmlspecialchars(SpatialHelper::tileUrl(), ENT_QUOTES) ?>"
        data-tile-attribution="<?= htmlspecialchars(SpatialHelper::tileAttribution(), ENT_QUOTES) ?>"
        aria-label="Peta lokasi acara"></div>
    <div class="spatial-legend"><span><i class="spatial-dot"></i>Lokasi acara</span><span>Angka pada lingkaran = beberapa acara berdekatan, klik untuk memperbesar</span></div>
    <div class="spatial-nearby-results" data-spatial-nearby-results></div>
    <p class="spatial-map-note">Lokasi perangkat hanya dipakai saat Anda menekan tombol pencarian sekitar. Koordinat tidak disimpan ke akun maupun database.</p>
</section>
