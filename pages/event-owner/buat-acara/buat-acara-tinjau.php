<?php
declare(strict_types=1);

require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/ViewHelper.php' : __DIR__ . '/../../../api/helpers/ViewHelper.php';
require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/EventHelper.php' : __DIR__ . '/../../../api/helpers/EventHelper.php';
require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/EventWorkflowHelper.php' : __DIR__ . '/../../../api/helpers/EventWorkflowHelper.php';
require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/SpatialHelper.php' : __DIR__ . '/../../../api/helpers/SpatialHelper.php';

$db = ViewHelper::getDb();
$owner = ViewHelper::requireLogin(AuthHelper::ROLE_EVENT_OWNER);
$event = EventHelper::requireDraft($db, $owner);
EventHelper::ensureSchema($db);
$eventId = (string) $event['id'];

$review = EventHelper::review($db, $event);
$missingLocation = false;
if (SpatialHelper::hasLocationColumn($db)) {
    $locCheck = $db->prepare('SELECT location IS NULL FROM events WHERE id = :id AND owner_id = :owner');
    $locCheck->execute(['id' => $eventId, 'owner' => $owner['id']]);
    $missingLocation = (bool) $locCheck->fetchColumn();
}
$topError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'ajukan') {
    if (!ViewHelper::checkCsrf()) {
        $topError = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } elseif (!$review['ready']) {
        $topError = 'Lengkapi bagian yang bertanda "Perlu dilengkapi" sebelum mengajukan.';
    } else {
        try {
            $db->beginTransaction();
            $lock = $db->prepare("SELECT * FROM events WHERE id=:id AND owner_id=:owner AND status_verifikasi IN ('DRAF','DITOLAK') AND deleted_at IS NULL FOR UPDATE");
            $lock->execute(['id'=>$eventId, 'owner'=>$owner['id']]);
            $locked = $lock->fetch();
            if (!$locked || !EventHelper::review($db, $locked)['ready']) {
                throw new EventWorkflowException('INCOMPLETE_EVENT', 'Acara tidak lagi siap diajukan. Muat ulang halaman.', 409);
            }
            EventWorkflowHelper::transition(
                $db, $eventId, (string) $owner['id'], AuthHelper::ROLE_EVENT_OWNER, 'MENUNGGU_TINJAUAN'
            );
            $db->commit();
            EventHelper::redirect(BASE_URL . '/event-owner/acara-saya?diajukan=1');
        } catch (EventWorkflowException $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            $topError = $e->getMessage();
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            error_log('[TIXORA] buat-acara langkah 4: SQLSTATE=' . $e->getCode());
            $topError = 'Acara gagal diajukan karena kesalahan server. Silakan coba lagi.';
        }
    }
}

$h = [EventHelper::class, 'h'];
$badge = static fn(bool $ok, string $okLabel = 'Lengkap', string $badLabel = 'Perlu dilengkapi'): string => $ok
    ? '<span class="badge badge-success"><span class="badge-dot"></span>' . $okLabel . '</span>'
    : '<span class="badge badge-warning"><span class="badge-dot"></span>' . $badLabel . '</span>';
$fix = static fn(int $step): string => '<a href="' . EventHelper::stepUrl($step, $eventId) . '" style="color:#4b34db;font-weight:600">Lengkapi di langkah ' . $step . '</a>';

// Ringkasan tiket: "Umum Rp250.000 (200), Mahasiswa Rp150.000 (100) dan VIP Gratis (20)".
$items = array_map(static fn($k) => $k['nama_kategori'] . ' '
    . ((float) $k['harga'] > 0 ? EO::rp($k['harga']) : 'Gratis') . ' (' . (int) $k['kuota'] . ')', $review['kategori']);
$daftarTiket = count($items) > 1 ? implode(', ', array_slice($items, 0, -1)) . ' dan ' . end($items) : ($items[0] ?? '');

$infoOk = !$review['info'];
$tiketOk = $review['total_kuota'] > 0;
$rundownOk = $review['rundown'] > 0;

EventHelper::renderTop($db, $owner, 4, $event);
?>
                <?php if ($topError): ?>
                    <div class="alert alert-error" style="width:880px;margin-bottom:16px"><?= $h($topError) ?></div>
                <?php endif; ?>

                <form method="POST" action="<?= EventHelper::stepUrl(4, $eventId) ?>"
                    data-dlg-title="Ajukan acara untuk ditinjau?"
                    data-dlg-text="Acara akan berstatus Menunggu tinjauan dan tidak dapat diedit sampai admin memberi keputusan."
                    data-dlg-confirm="Ya, ajukan">
                    <?= ViewHelper::csrfField() ?>
                    <input type="hidden" name="aksi" value="ajukan">

                    <div class="stack gap-24" style="width:880px">
                        <div class="alert alert-info">Setelah diajukan, acara berstatus <b>Menunggu tinjauan</b> dan tidak
                            dapat diedit sampai admin memberi keputusan.</div>

                        <?php if ($missingLocation): ?>
                            <div class="alert alert-info">Acara ini belum punya titik lokasi, jadi <b>tidak akan muncul di peta pencarian peserta</b>. Tambahkan di langkah 1 (Informasi acara) agar lebih mudah ditemukan.</div>
                        <?php endif; ?>

                        <div class="card">
                            <div class="row-between" style="margin-bottom:12px">
                                <h2 class="card-title" style="margin:0">Informasi &amp; jadwal</h2>
                                <?= $badge($infoOk) ?>
                            </div>
                            <dl class="definition">
                                <div>
                                    <dt>NAMA ACARA</dt>
                                    <dd><?= $h($event['judul_event']) ?></dd>
                                </div>
                                <div>
                                    <dt>KATEGORI</dt>
                                    <dd><?= $h($event['kategori']) ?></dd>
                                </div>
                                <div>
                                    <dt>WAKTU</dt>
                                    <dd><?= $event['tanggal_mulai'] !== $event['tanggal_selesai'] ? $h(EventHelper::rentang((string) $event['tanggal_mulai'], (string) $event['tanggal_selesai'])) : '—' ?></dd>
                                </div>
                                <div>
                                    <dt>LOKASI</dt>
                                    <dd><?= trim((string) $event['nama_tempat']) !== '' ? $h($event['nama_tempat'] . ', ' . $event['kota']) : '—' ?></dd>
                                </div>
                            </dl>
                            <?php if (!$infoOk): ?>
                                <p class="slate" style="font-size:14px;line-height:21px;margin-top:12px">
                                    <?= $h(implode(' ', array_values($review['info']))) ?> <?= $fix(1) ?>
                                </p>
                            <?php endif; ?>
                        </div>

                        <div class="card">
                            <div class="row-between" style="margin-bottom:12px">
                                <h2 class="card-title" style="margin:0">Tiket &amp; kapasitas</h2>
                                <?= $badge($tiketOk) ?>
                            </div>
                            <?php if ($tiketOk): ?>
                                <p class="slate" style="font-size:14px;line-height:21px"><?= count($review['kategori']) ?> kategori · <?= $h($daftarTiket) ?> · kapasitas <?= number_format($review['total_kuota'], 0, ',', '.') ?> kursi</p>
                            <?php else: ?>
                                <p class="slate" style="font-size:14px;line-height:21px">Belum ada kategori tiket. <?= $fix(2) ?></p>
                            <?php endif; ?>
                        </div>

                        <div class="card">
                            <div class="row-between" style="margin-bottom:12px">
                                <h2 class="card-title" style="margin:0">Rundown</h2>
                                <?= $badge($rundownOk) ?>
                            </div>
                            <p class="slate" style="font-size:14px;line-height:21px">
                                <?php if ($rundownOk): ?>
                                    <?= $review['rundown'] ?> kegiatan
                                <?php else: ?>
                                    Belum ada kegiatan. <?= $fix(3) ?>
                                <?php endif; ?>
                            </p>
                        </div>

                        <div class="card">
                            <div class="row-between" style="margin-bottom:12px">
                                <h2 class="card-title" style="margin:0">RAB</h2>
                                <?= $badge($review['rab_count'] > 0, 'Lengkap', 'Opsional') ?>
                            </div>
                            <p class="slate" style="font-size:14px;line-height:21px">
                                <?= $review['rab_count'] > 0
                                    ? $h(EO::rp($review['rab_total'])) . ' terlampir'
                                    : 'Belum ada anggaran. RAB bersifat opsional dan tidak menghalangi pengajuan.' ?>
                            </p>
                        </div>
                    </div>

                    <div class="wizard-footer" style="width:880px;box-sizing:border-box;margin-top:24px">
                        <a href="<?= BASE_URL ?>/event-owner/acara-saya?draf=1" class="button ghost-button">Simpan draf</a>
                        <div class="row">
                            <a href="<?= EventHelper::stepUrl(3, $eventId) ?>" class="button secondary-button">Kembali</a>
                            <button type="submit" class="button primary-button"<?= $review['ready'] ? '' : ' disabled' ?>>Ajukan untuk ditinjau</button>
                        </div>
                    </div>
                </form>
<?php EventHelper::renderBottom(); ?>