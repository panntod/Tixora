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

require_once __DIR__ . '/../../api/helpers/EventLocationHelper.php';
header('Cache-Control: no-store');
$errorMsg = '';
$successMsg = match ($_GET['location_result'] ?? '') {
    'saved' => 'Lokasi resmi berhasil diperbarui.',
    'requested' => 'Pengajuan dikirim. Lokasi resmi sebelumnya tetap berlaku sampai disetujui Admin.',
    'withdrawn' => 'Pengajuan lokasi ditarik.',
    'unchanged' => 'Tidak ada perubahan lokasi.',
    default => isset($_GET['saved']) ? 'Perubahan berhasil disimpan.' : '',
};
$ready = EventLocationHelper::ready($db);
$history = [];
$directHistory = [];
$pending = null;
$blocked = 'Migration 022 belum diterapkan.';
$locationLatitude = '';
$locationLongitude = '';
$editable = false;
if ($ready) {
    try {
        $event = EventLocationHelper::event($db, $id, $owner['id']);
        EventLocationHelper::checkActor($db, $owner['id'], AuthHelper::ROLE_EVENT_OWNER, false);
        $editable = in_array($event['status_verifikasi'], EventLocationHelper::DIRECT, true);
        $blocked = EventLocationHelper::blocked($event);
        $locationLatitude = (string) ($event['latitude'] ?? '');
        $locationLongitude = (string) ($event['longitude'] ?? '');
        $stmt = $db->prepare("SELECT * FROM event_location_requests WHERE event_id=:id AND owner_id=:owner ORDER BY (status='MENUNGGU') DESC, requested_at DESC, id DESC LIMIT 30");
        $stmt->execute(['id'=>$id,'owner'=>$owner['id']]);
        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $auditStmt=$db->prepare("SELECT summary,created_at FROM event_owner_action_logs WHERE event_id=:id AND action_type='location.applied' AND summary->>'request_id' IS NULL ORDER BY created_at DESC,id DESC LIMIT 30");
        $auditStmt->execute(['id'=>$id]); $directHistory=$auditStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($history as $request) { if ($request['status']==='MENUNGGU') { $pending=$request; break; } }
    } catch (DomainException $e) { $blocked=$e->getMessage(); $editable=false; }
}
$locationEditable = $ready && $blocked===null && !$pending;
$locationReview = in_array($event['status_verifikasi'],EventLocationHelper::REVIEW,true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!AuthHelper::verifyCsrfRequest()) { throw new DomainException('Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.'); }
        EventLocationHelper::requireReady($db);
        $action = $_POST['action'] ?? 'save_info';
        if ($action === 'save_location') {
            $allowed=['action','csrf_token','location_revision','nama_tempat','kota','latitude','longitude','reason','confirm_same_point'];
            if (array_diff(array_keys($_POST),$allowed)) { throw new DomainException('Form hanya boleh mengubah informasi lokasi.'); }
            $result=EventLocationHelper::submit($db,$id,$owner['id'],$_POST);
            header('Location: '.EO::url('edit-informasi',$id,['location_result'=>$result]).'#lokasi'); exit;
        }
        if ($action === 'withdraw_location') {
            if (array_diff(array_keys($_POST),['action','csrf_token','request_id'])) { throw new DomainException('Data penarikan tidak valid.'); }
            EventLocationHelper::decide($db,is_string($_POST['request_id'] ?? null)?$_POST['request_id']:'',$owner['id'],AuthHelper::ROLE_EVENT_OWNER,'DITARIK',null,$id);
            header('Location: '.EO::url('edit-informasi',$id,['location_result'=>'withdrawn']).'#lokasi'); exit;
        }
        if ($action !== 'save_info') { throw new DomainException('Tindakan tidak dikenal.'); }
        // Form informasi lama dipertahankan; lokasi disimpan melalui helper bersama jika klien lama mengirimkannya.
        $db->beginTransaction();
        $locked=EventLocationHelper::event($db,$id,$owner['id'],true);
        EventLocationHelper::checkActor($db,$owner['id'],AuthHelper::ROLE_EVENT_OWNER);
        EventLocationHelper::checkRevision($locked,$_POST['location_revision'] ?? null);
        if (!in_array($locked['status_verifikasi'],EventLocationHelper::DIRECT,true)) { throw new DomainException('Acara tidak dapat diedit pada status ini.'); }
        $fields=['judul_event','deskripsi','tanggal_mulai','tanggal_selesai','kategori','nama_penyelenggara'];
        $values=[];
        foreach ($fields as $field) {
            $v=$_POST[$field] ?? '';
            if (!is_string($v)) { throw new DomainException('Informasi acara tidak valid.'); }
            $values[$field]=trim($v);
        }
        if (!$values['judul_event'] || !$values['deskripsi'] || !in_array($values['kategori'],['Seminar','Workshop','Konferensi','Kompetisi'],true)
            || mb_strlen($values['judul_event'])>255 || mb_strlen($values['nama_penyelenggara'])>255
            || strtotime($values['tanggal_mulai'])===false || strtotime($values['tanggal_selesai'])===false
            || strtotime($values['tanggal_selesai'])<=strtotime($values['tanggal_mulai'])) { throw new DomainException('Lengkapi informasi dan pastikan waktu selesai setelah waktu mulai.'); }
        if (array_intersect(['nama_tempat','kota','latitude','longitude'],array_keys($_POST))) {
            EventLocationHelper::updateDraft($db,$id,$owner['id'],$_POST,$_POST['location_revision'] ?? null);
        }
        $db->prepare("UPDATE events SET judul_event=:judul_event,deskripsi=:deskripsi,kategori=:kategori,nama_penyelenggara=:nama_penyelenggara,
            tanggal_mulai=:tanggal_mulai,tanggal_selesai=:tanggal_selesai,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND owner_id=:owner")
            ->execute($values+['id'=>$id,'owner'=>$owner['id']]);
        $db->commit();
        header('Location: '.EO::url('edit-informasi',$id,['saved'=>1])); exit;
    } catch (DomainException $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        $errorMsg=$e->getMessage();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        AppLogger::error('location','owner_form',$e);
        $errorMsg='Perubahan gagal disimpan. Muat ulang halaman dan coba lagi.';
    }
}

$formVenue=$event['nama_tempat']; $formCity=$event['kota']; $formReason='';
if ($errorMsg && $locationEditable && ($_POST['action'] ?? '')==='save_location' && is_string($_POST['location_revision'] ?? null) && (string)$event['location_revision']===$_POST['location_revision']) {
    foreach (['nama_tempat'=>'formVenue','kota'=>'formCity','reason'=>'formReason','latitude'=>'locationLatitude','longitude'=>'locationLongitude'] as $field=>$var) {
        if (isset($_POST[$field]) && is_string($_POST[$field])) { $$var=substr($_POST[$field],0,4000); }
    }
}
$subtitle = EO::badge(EO::eventBadge($event['status_verifikasi']))
    . ' &nbsp;<span class="slate" style="font-size:14px">'
    . ($editable ? 'Dapat diedit' : 'Tidak dapat diedit pada status ini')
    . '</span>';

EO::open($db, $owner, $event, '', $subtitle, '', $editable ? 'Edit informasi acara' : 'Informasi acara', $editable ? 'Edit' : 'Informasi', true);
?>
<div class="stack gap-24" style="width:100%;max-width:880px">
    <?php if ($successMsg): ?>
        <div class="alert alert-success"><?= EO::e($successMsg) ?></div>
    <?php endif; ?>
    <?php if ($errorMsg): ?>
        <div class="alert alert-error"><?= EO::e($errorMsg) ?></div>
    <?php endif; ?>

    <?php if (!$editable): ?>
        <div class="alert alert-warning">
            Informasi umum acara berstatus <b><?= EO::e($event['status_verifikasi']) ?></b> tidak dapat diedit.
            <?php if ($event['status_verifikasi'] === 'MENUNGGU_TINJAUAN'): ?>
                <a href="<?= EO::url('pengajuan', $id) ?>" class="link-text" style="text-decoration:none">Tarik pengajuan</a>
                untuk mengedit.
            <?php elseif ($locationReview): ?>
                Perubahan lokasi diajukan melalui bagian Edit lokasi di bawah.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="" class="stack gap-24">
        <?= ViewHelper::csrfField() ?>
        <input type="hidden" name="action" value="save_info">
        <input type="hidden" name="location_revision" value="<?= EO::e((string)($event['location_revision'] ?? '')) ?>">

        <div class="card">
            <h2 class="card-title">Informasi dasar</h2>
            <p class="slate">Simpan informasi umum terpisah dari form Edit lokasi di bawah.</p>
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
            <h2 class="card-title">Waktu acara</h2>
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
            </div>
        </div>

        <?php if ($editable): ?>
            <div class="wizard-footer" style="width:100%;box-sizing:border-box;display:flex;flex-wrap:wrap;justify-content:flex-end;gap:12px">
                <a href="<?= EO::url('ringkasan', $id) ?>" class="button secondary-button" style="text-decoration:none">Batal</a>
                <button type="submit" class="button primary-button" style="cursor:pointer">Simpan perubahan</button>
            </div>
        <?php endif; ?>
    </form>
    <section id="lokasi" class="card stack gap-16">
        <h2 class="card-title">Edit lokasi acara</h2>
        <p><b>Lokasi resmi:</b> <?= EO::e($event['nama_tempat'].', '.$event['kota']) ?><?= isset($event['latitude']) ? ' · '.EO::e($event['latitude'].', '.$event['longitude']) : ' · Belum ada koordinat' ?></p>
        <?php if ($blocked !== null): ?><div class="alert alert-warning"><?= EO::e($blocked) ?></div><?php endif; ?>
        <?php if ($pending): ?><div class="alert alert-warning">Ada pengajuan lokasi menunggu. Lokasi resmi tetap di bawah. Tarik pengajuan untuk mengajukan lokasi lain.</div><?php endif; ?>
        <?php if ($locationReview && !$pending && !$blocked): ?><p class="slate">Lokasi baru hanya berlaku setelah Admin menyetujui. Tiket dan pembayaran tetap tersedia.</p><?php endif; ?>
        <form method="POST" action="" class="stack gap-16" data-location-submit>
            <?= ViewHelper::csrfField() ?>
            <input type="hidden" name="action" value="save_location">
            <input type="hidden" name="location_revision" value="<?= EO::e((string)($event['location_revision'] ?? '')) ?>">
                <div class="two-fields">
                    <div>
                        <label class="field-label">Nama tempat</label>
                        <input type="text" name="nama_tempat" class="input" required maxlength="255"
                            value="<?= EO::e($formVenue) ?>" <?= $locationEditable ? '' : 'disabled' ?>>
                    </div>
                    <div>
                        <label class="field-label">Kota</label>
                        <input type="text" name="kota" class="input" required maxlength="100"
                            value="<?= EO::e($formCity) ?>" <?= $locationEditable ? '' : 'disabled' ?>>
                    </div>
                </div>
                <div class="spatial-picker" data-spatial-picker data-disabled="<?= $locationEditable ? '0' : '1' ?>" data-tile-url="<?= EO::e(SpatialHelper::tileUrl()) ?>" data-tile-attribution="<?= EO::e(SpatialHelper::tileAttribution()) ?>">
                    <div>
                        <label class="field-label">Titik lokasi event (WGS84)</label>
                        <p class="spatial-picker-help">Klik peta atau geser marker untuk memperbarui titik lokasi. Lokasi perangkat hanya titik awal—verifikasi posisi venue. Tentukan titik baru untuk perubahan lokasi. Koordinat existing tidak boleh dihapus.</p>
                        <p class="spatial-picker-help"><b>Penting:</b> hanya acara yang memiliki titik lokasi yang muncul di peta pencarian peserta, sehingga lebih mudah ditemukan.</p>
                    </div>
                    <?php if ($locationEditable): ?>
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
                        <div><label class="field-label" for="event-latitude">Latitude</label><input class="input" type="number" id="event-latitude" name="latitude" step="any" min="-90" max="90" value="<?= EO::e($locationLatitude) ?>" <?= $locationEditable ? '' : 'disabled' ?>></div>
                        <div><label class="field-label" for="event-longitude">Longitude</label><input class="input" type="number" id="event-longitude" name="longitude" step="any" min="-180" max="180" value="<?= EO::e($locationLongitude) ?>" <?= $locationEditable ? '' : 'disabled' ?>></div>
                    </div>
                    <p class="spatial-picker-help" data-spatial-status aria-live="polite">Jika peta tidak tersedia, masukkan koordinat secara manual.</p>
                    <?php if ($locationEditable): ?><div class="spatial-coordinate-actions"><button type="button" class="button secondary-button" data-spatial-locate>Gunakan lokasi perangkat (opsional)</button></div><?php endif; ?>
                </div>

            <?php if ($locationEditable): ?>
                <label><input type="checkbox" name="confirm_same_point" value="1"> Jika hanya mengoreksi teks, saya memastikan titik yang sama masih benar.</label>
                <div><label class="field-label" for="location-reason">Alasan perubahan lokasi</label>
                    <textarea class="input input-area" id="location-reason" name="reason" required maxlength="1000" rows="3"><?= EO::e($formReason) ?></textarea></div>
                <div class="wizard-footer" style="width:100%;display:flex;flex-wrap:wrap;justify-content:flex-end;gap:12px">
                    <a class="button secondary-button" href="<?= EO::url('ringkasan',$id) ?>" style="text-decoration:none">Batal</a>
                    <button class="button primary-button" type="submit"><?= $locationReview ? 'Ajukan perubahan lokasi' : 'Simpan lokasi' ?></button>
                </div>
            <?php endif; ?>
        </form>
    </section>
    <?php if ($history): ?>
    <section class="card stack gap-16">
        <h2 class="card-title">Riwayat pengajuan lokasi (30 terbaru)</h2>
        <?php foreach ($history as $request): ?>
            <div class="stack gap-8" style="border-bottom:1px solid #e2e8f0;padding-bottom:12px">
                <b><?= EO::e($request['status']) ?> · <?= EO::e(EO::tanggal($request['requested_at'],true)) ?></b>
                <p>Lokasi sebelum: <?= EO::e($request['old_venue'].', '.$request['old_city']) ?> · <?= EO::e($request['old_lat']===null?'Belum ada titik':$request['old_lat'].', '.$request['old_lng']) ?></p>
                <p>Lokasi diajukan: <?= EO::e($request['new_venue'].', '.$request['new_city']) ?> · <?= EO::e($request['new_lat'].', '.$request['new_lng']) ?></p>
                <p>Alasan: <?= EO::e($request['reason']) ?></p>
                <?php if ($request['decision_note']): ?><p>Catatan Admin: <?= EO::e($request['decision_note']) ?></p><?php endif; ?>
                <?php if ($request['resolved_at']): ?><p>Diproses: <?= EO::e(date('d/m/Y H:i',strtotime($request['resolved_at']))) ?></p><?php endif; ?>
                <?php if ($request['status']==='MENUNGGU'): ?>
                    <?php if ($why=EventLocationHelper::approvalBlocked($event,$request)): ?><p class="slate"><?= EO::e($why) ?></p><?php endif; ?>
                    <form method="POST" data-location-submit><?= ViewHelper::csrfField() ?>
                        <input type="hidden" name="action" value="withdraw_location"><input type="hidden" name="request_id" value="<?= EO::e($request['id']) ?>">
                        <button type="submit" class="button secondary-button">Tarik pengajuan</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>
    <?php if ($directHistory): ?>
    <section class="card stack gap-16"><h2 class="card-title">Riwayat edit langsung (30 terbaru)</h2>
        <?php foreach ($directHistory as $log): $data=json_decode((string)$log['summary'],true); if (!is_array($data)) { continue; } ?>
            <div style="border-bottom:1px solid #e2e8f0;padding-bottom:12px;overflow-wrap:anywhere">
                <b><?= EO::e(date('d/m/Y H:i',strtotime($log['created_at']))) ?></b>
                <?php foreach (['before'=>'Sebelum','after'=>'Sesudah'] as $key=>$label): $loc=$data[$key] ?? []; ?>
                    <p><?= EO::e($label) ?>: <?= EO::e(($loc['nama_tempat'] ?? '').', '.($loc['kota'] ?? '')) ?> · <?= EO::e(isset($loc['latitude'])?$loc['latitude'].', '.$loc['longitude']:'Belum ada koordinat') ?></p>
                <?php endforeach; ?>
                <p>Alasan: <?= EO::e($data['reason'] ?? '') ?></p>
            </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>
    <script defer src="<?= BASE_URL ?>/assets/location-forms.js"></script>
</div>
<?php EO::close(); ?>