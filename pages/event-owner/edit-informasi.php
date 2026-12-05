<?php
declare(strict_types=1);

require_once defined('ROOT_DIR')
    ? ROOT_DIR . '/api/helpers/ViewHelper.php'
    : __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/event-layout.php';
require_once __DIR__ . '/../../api/helpers/SpatialHelper.php';

$db = ViewHelper::getDb();
$owner = ViewHelper::requireLogin(AuthHelper::ROLE_EVENT_OWNER);
$event = EO::loadEvent($db, $owner);
$id = $event['id'];

$editable = in_array($event['status_verifikasi'], ['DRAF', 'DITOLAK'], true);
$errorMsg = '';
$hasLocation = SpatialHelper::hasLocationColumn($db);
$savedLocation = [];
if ($hasLocation) {
    $locationStmt = $db->prepare('SELECT ST_Y(location::geometry) AS latitude, ST_X(location::geometry) AS longitude FROM events WHERE id = :id AND owner_id = :owner');
    $locationStmt->execute(['id' => $id, 'owner' => $owner['id']]);
    $savedLocation = $locationStmt->fetch(PDO::FETCH_ASSOC) ?: [];
}
$locationLatitude = isset($savedLocation['latitude']) ? (string) $savedLocation['latitude'] : '';
$locationLongitude = isset($savedLocation['longitude']) ? (string) $savedLocation['longitude'] : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!ViewHelper::checkCsrf()) {
        $errorMsg = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } elseif (!$editable) {
        $errorMsg = 'Acara tidak dapat diedit pada status ini. Tarik pengajuan atau hubungi admin.';
    } else {
        $judul          = trim($_POST['judul_event'] ?? '');
        $deskripsi      = trim($_POST['deskripsi'] ?? '');
        $tanggalMulai   = $_POST['tanggal_mulai'] ?? '';
        $tanggalSelesai = $_POST['tanggal_selesai'] ?? '';
        $tempat         = trim($_POST['nama_tempat'] ?? '');
        $kota           = trim($_POST['kota'] ?? '');
        $kategori       = trim($_POST['kategori'] ?? 'Seminar');
        $penyelenggara  = trim($_POST['nama_penyelenggara'] ?? '');
        try {
            $coordinates = SpatialHelper::parseCoordinates($_POST['latitude'] ?? '', $_POST['longitude'] ?? '');
            $locationLatitude = (string) ($_POST['latitude'] ?? '');
            $locationLongitude = (string) ($_POST['longitude'] ?? '');
            if ($coordinates !== null) {
                $locationLatitude = (string) $coordinates['latitude'];
                $locationLongitude = (string) $coordinates['longitude'];
            }
        } catch (InvalidArgumentException $e) {
            $coordinates = null;
            $errorMsg = $e->getMessage();
        }

        if (!$errorMsg && (!$judul || !$deskripsi || !$tanggalMulai || !$tanggalSelesai || !$tempat || !$kota)) {
            $errorMsg = 'Semua kolom wajib diisi.';
        } elseif (!$errorMsg && strtotime($tanggalSelesai) <= strtotime($tanggalMulai)) {
            $errorMsg = 'Waktu selesai harus setelah waktu mulai.';
        } elseif (!$errorMsg && mb_strlen($penyelenggara) > 255) {
            $errorMsg = 'Nama penyelenggara maksimal 255 karakter.';
        } elseif (!$errorMsg) {
            $locationSql = $hasLocation ? 'location = ' . SpatialHelper::pointSql() . ',' : '';
            $updateParams = [
                'judul'    => $judul,
                'deskripsi'=> $deskripsi,
                'kategori' => $kategori,
                'penyelenggara' => $penyelenggara !== '' ? $penyelenggara : null,
                'tm'       => $tanggalMulai,
                'ts'       => $tanggalSelesai,
                'tempat'   => $tempat,
                'kota'     => $kota,
                'id'       => $id,
                'owner_id' => $owner['id'],
            ];
            if ($hasLocation) {
                $updateParams['has_location'] = $coordinates !== null ? 1 : 0;
                $updateParams['latitude'] = $coordinates['latitude'] ?? null;
                $updateParams['longitude'] = $coordinates['longitude'] ?? null;
            }
            $db->prepare("
                UPDATE events SET
                    judul_event = :judul,
                    deskripsi = :deskripsi,
                    kategori = :kategori,
                    nama_penyelenggara = :penyelenggara,
                    tanggal_mulai = :tm,
                    tanggal_selesai = :ts,
                    nama_tempat = :tempat,
                    kota = :kota,
                    {$locationSql}
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = :id AND owner_id = :owner_id
            ")->execute($updateParams);
            header('Location: ' . EO::url('edit-informasi', $id) . '?saved=1');
            exit;
        }
    }
}

$successMsg = isset($_GET['saved']) ? 'Perubahan berhasil disimpan.' : '';

$subtitle = EO::badge(EO::eventBadge($event['status_verifikasi']))
    . ' &nbsp;<span class="slate" style="font-size:14px">'
    . ($editable ? 'Dapat diedit' : 'Tidak dapat diedit pada status ini')
    . '</span>';

EO::open($db, $owner, $event, '', $subtitle, '', $editable ? 'Edit informasi acara' : 'Informasi acara', $editable ? 'Edit' : 'Informasi', true);
?>
<div class="stack gap-24" style="width:880px">
    <?php if ($successMsg): ?>
        <div class="alert alert-success"><?= EO::e($successMsg) ?></div>
    <?php endif; ?>
    <?php if ($errorMsg): ?>
        <div class="alert alert-error"><?= EO::e($errorMsg) ?></div>
    <?php endif; ?>

    <?php if (!$editable): ?>
        <div class="alert alert-warning">
            Acara berstatus <b><?= EO::e($event['status_verifikasi']) ?></b> — tidak dapat diedit.
            <?php if ($event['status_verifikasi'] === 'MENUNGGU_TINJAUAN'): ?>
                <a href="<?= EO::url('pengajuan', $id) ?>" class="link-text" style="text-decoration:none">Tarik pengajuan</a>
                untuk mengedit.
            <?php elseif ($event['status_verifikasi'] === 'TERBIT'): ?>
                Hubungi admin untuk perubahan pada acara yang sudah terbit.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="" class="stack gap-24">
        <?= ViewHelper::csrfField() ?>

        <div class="card">
            <h2 class="card-title">Informasi dasar</h2>
            <div class="stack gap-16">
                <div>
                    <label class="field-label">Nama acara</label>
                    <input type="text" name="judul_event" class="input" required maxlength="255"
                        value="<?= EO::e($event['judul_event']) ?>" <?= $editable ? '' : 'disabled' ?>>
                </div>
                <div class="two-fields">
                    <div>
                        <label class="field-label">Kategori</label>
                        <select name="kategori" class="input" <?= $editable ? '' : 'disabled' ?>>
                            <?php foreach (['Seminar', 'Workshop', 'Konferensi', 'Kompetisi'] as $k): ?>
                                <option value="<?= $k ?>" <?= $event['kategori'] === $k ? 'selected' : '' ?>><?= $k ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="field-label">Penyelenggara</label>
                        <input type="text" name="nama_penyelenggara" class="input" maxlength="255"
                            value="<?= EO::e(($event['nama_penyelenggara'] ?? '') !== '' ? $event['nama_penyelenggara'] : $owner['nama']) ?>"
                            <?= $editable ? '' : 'disabled' ?>>
                    </div>
                </div>
                <div>
                    <label class="field-label">Deskripsi</label>
                    <textarea name="deskripsi" class="input input-area" style="height:120px" required
                        <?= $editable ? '' : 'disabled' ?>><?= EO::e($event['deskripsi']) ?></textarea>
                </div>
            </div>
        </div>

        <div class="card">
            <h2 class="card-title">Waktu &amp; lokasi</h2>
            <div class="stack gap-16">
                <div class="two-fields">
                    <div>
                        <label class="field-label">Mulai</label>
                        <input type="datetime-local" name="tanggal_mulai" class="input" required
                            value="<?= date('Y-m-d\TH:i', strtotime($event['tanggal_mulai'])) ?>"
                            <?= $editable ? '' : 'disabled' ?>>
                    </div>
                    <div>
                        <label class="field-label">Selesai</label>
                        <input type="datetime-local" name="tanggal_selesai" class="input" required
                            value="<?= date('Y-m-d\TH:i', strtotime($event['tanggal_selesai'])) ?>"
                            <?= $editable ? '' : 'disabled' ?>>
                    </div>
                </div>
                <div class="two-fields">
                    <div>
                        <label class="field-label">Nama tempat</label>
                        <input type="text" name="nama_tempat" class="input" required maxlength="255"
                            value="<?= EO::e($event['nama_tempat']) ?>" <?= $editable ? '' : 'disabled' ?>>
                    </div>
                    <div>
                        <label class="field-label">Kota</label>
                        <input type="text" name="kota" class="input" required maxlength="100"
                            value="<?= EO::e($event['kota']) ?>" <?= $editable ? '' : 'disabled' ?>>
                    </div>
                </div>
                <div class="spatial-picker" data-spatial-picker data-disabled="<?= $editable ? '0' : '1' ?>" data-tile-url="<?= EO::e(SpatialHelper::tileUrl()) ?>" data-tile-attribution="<?= EO::e(SpatialHelper::tileAttribution()) ?>">
                    <div>
                        <label class="field-label">Titik lokasi event (opsional, WGS84)</label>
                        <p class="spatial-picker-help">Klik peta atau geser marker untuk memperbarui titik lokasi. Lokasi perangkat hanya titik awal—verifikasi posisi venue. Koordinat dapat dikosongkan bila belum tersedia.</p>
                        <p class="spatial-picker-help"><b>Penting:</b> hanya acara yang memiliki titik lokasi yang muncul di peta pencarian peserta, sehingga lebih mudah ditemukan.</p>
                    </div>
                    <?php if ($editable): ?>
                    <div class="spatial-geocode">
                                    <label class="field-label">Cari alamat atau nama venue (opsional)</label>
                                    <div class="spatial-geocode-row">
                                        <input type="search" class="input" maxlength="180" data-spatial-geocode-query placeholder="Contoh: Gedung Kuliah, Malang">
                                        <button type="button" class="button secondary-button" data-spatial-geocode-button data-endpoint="<?= htmlspecialchars(BASE_URL . '/api/spatial/geocode', ENT_QUOTES, 'UTF-8') ?>">Cari alamat</button>
                                    </div>
                                    <p class="spatial-picker-help">Pencarian hanya dilakukan saat tombol ditekan. Teks alamat dikirim ke OpenStreetMap Nominatim; hasil pencarian © OpenStreetMap contributors. Pilih hasil yang benar lalu periksa kembali posisi marker.</p>
                                    <div class="spatial-geocode-results" data-spatial-geocode-results aria-live="polite"></div>
                                </div>
                    <?php endif; ?>
                                <div class="tixora-map tixora-map--picker" data-spatial-picker-map aria-label="Peta lokasi event"></div>
                    <div class="spatial-coordinate-fields">
                        <div><label class="field-label" for="event-latitude">Latitude</label><input class="input" type="number" id="event-latitude" name="latitude" step="any" min="-90" max="90" value="<?= EO::e($locationLatitude) ?>" <?= $editable ? '' : 'disabled' ?>></div>
                        <div><label class="field-label" for="event-longitude">Longitude</label><input class="input" type="number" id="event-longitude" name="longitude" step="any" min="-180" max="180" value="<?= EO::e($locationLongitude) ?>" <?= $editable ? '' : 'disabled' ?>></div>
                    </div>
                    <?php if ($editable): ?><div class="spatial-coordinate-actions"><button type="button" class="button secondary-button" data-spatial-locate>Gunakan lokasi perangkat (opsional)</button><button type="button" class="button secondary-button" data-spatial-clear>Hapus titik</button></div><?php endif; ?>
                    <p class="spatial-status" data-spatial-status aria-live="polite"></p>
                </div>
            </div>
        </div>

        <?php if ($editable): ?>
            <div class="wizard-footer" style="width:880px;box-sizing:border-box;display:flex;justify-content:flex-end;gap:12px">
                <a href="<?= EO::url('ringkasan', $id) ?>" class="button secondary-button" style="text-decoration:none">Batal</a>
                <button type="submit" class="button primary-button" style="cursor:pointer">Simpan perubahan</button>
            </div>
        <?php endif; ?>
    </form>
</div>
<?php EO::close(); ?>