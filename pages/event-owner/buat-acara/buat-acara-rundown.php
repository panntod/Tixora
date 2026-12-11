<?php
declare(strict_types=1);

require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/ViewHelper.php' : __DIR__ . '/../../../api/helpers/ViewHelper.php';
require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/EventHelper.php' : __DIR__ . '/../../../api/helpers/EventHelper.php';
require_once defined('ROOT_DIR') ? ROOT_DIR . '/api/helpers/EventAuditHelper.php' : __DIR__ . '/../../../api/helpers/EventAuditHelper.php';

$db = ViewHelper::getDb();
$owner = ViewHelper::requireLogin(AuthHelper::ROLE_EVENT_OWNER);
$event = EventHelper::requireDraft($db, $owner);
$eventId = (string) $event['id'];
$self = EventHelper::stepUrl(3, $eventId);

$uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

/** Rundown acara, urut jam mulai (format "HH.MM" berurutan secara leksikografis). */
$loadRows = static function () use ($db, $eventId): array {
    $st = $db->prepare("
        SELECT r.*, COALESCE(c.nama_panitia, r.pic_nama_snapshot) AS pic_nama
        FROM rundowns r LEFT JOIN committees c ON c.id = r.committee_id
        WHERE r.event_id = :id
        ORDER BY r.waktu_mulai ASC, r.created_at ASC");
    $st->execute(['id' => $eventId]);
    return $st->fetchAll();
};

$st = $db->prepare("SELECT id, nama_panitia, posisi_jabatan FROM committees WHERE event_id = :id ORDER BY created_at ASC");
$st->execute(['id' => $eventId]);
$committees = $st->fetchAll();
$committeeIds = array_column($committees, 'id');

// Kunci acara di dalam transaksi agar pemeriksaan rundown konsisten dengan endpoint API.
$lockDraft = static function () use ($db, $eventId, $owner): void {
    $lock = $db->prepare("SELECT id FROM events WHERE id=:id AND owner_id=:owner AND status_verifikasi IN ('DRAF','DITOLAK') AND deleted_at IS NULL FOR UPDATE");
    $lock->execute(['id'=>$eventId, 'owner'=>$owner['id']]);
    if (!$lock->fetchColumn()) { throw new DomainException('Acara tidak lagi dapat disunting.'); }
    require_once __DIR__.'/../../../api/helpers/AccountLifecycleHelper.php';
    AccountLifecycleHelper::lockActor($db,(string)$owner['id'],AuthHelper::ROLE_EVENT_OWNER);
};

$topError = '';
$errors = [];
$form = ['id' => '', 'mulai' => '', 'selesai' => '', 'judul' => '', 'keterangan' => '', 'pic' => ''];
$rows = $loadRows();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = (string) ($_POST['aksi'] ?? '');
    $rid = (string) ($_POST['rundown_id'] ?? '');

    if (!ViewHelper::checkCsrf()) {
        $topError = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } elseif ($aksi === 'hapus' || $aksi === 'naik' || $aksi === 'turun') {
        if (preg_match($uuid, $rid)) {
            if ($aksi === 'hapus') {
                try {
                    $db->beginTransaction();
                    $lockDraft();
                    $find = $db->prepare('SELECT judul_sesi, waktu_mulai, waktu_selesai FROM rundowns WHERE id = :id AND event_id = :event FOR UPDATE');
                    $find->execute(['id' => $rid, 'event' => $eventId]);
                    $oldRundown = $find->fetch(PDO::FETCH_ASSOC);
                    if ($oldRundown) {
                        $db->prepare("DELETE FROM rundowns WHERE id = :id AND event_id = :e")->execute(['id' => $rid, 'e' => $eventId]);
                        EventAuditHelper::record($db, $eventId, (string) $owner['id'], 'rundown.delete', 'rundown', $rid, $oldRundown);
                    }
                    $db->prepare("UPDATE events SET updated_at=clock_timestamp() WHERE id=:id")->execute(['id'=>$eventId]);
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) { $db->rollBack(); }
                    error_log('[TIXORA] rundown wizard delete failed: ' . get_class($e));
                    $topError = 'Kegiatan gagal dihapus. Silakan coba lagi.';
                }
            } else {
                // Tukar slot jam dengan kegiatan di atas/bawahnya; urutan tetap kronologis dan tidak pernah bentrok.
                $pos = array_search($rid, array_column($rows, 'id'), true);
                $other = $pos === false ? null : ($rows[$aksi === 'naik' ? $pos - 1 : $pos + 1] ?? null);
                if ($pos !== false && $other && ($aksi === 'turun' || $pos > 0)) {
                    $a = $rows[$pos];
                    try {
                        $db->beginTransaction();
                        $lockDraft();
                        $fresh = $loadRows();
                        if ($fresh !== $rows) { throw new DomainException('Susunan acara berubah. Muat ulang halaman.'); }
                        $upd = $db->prepare("UPDATE rundowns SET waktu_mulai = :m, waktu_selesai = :s WHERE id = :id AND event_id = :e");
                        $upd->execute(['m' => $other['waktu_mulai'], 's' => $other['waktu_selesai'], 'id' => $a['id'], 'e' => $eventId]);
                        $upd->execute(['m' => $a['waktu_mulai'], 's' => $a['waktu_selesai'], 'id' => $other['id'], 'e' => $eventId]);
                        EventAuditHelper::record($db, $eventId, (string) $owner['id'], 'rundown.reorder', 'rundown', (string) $a['id'], ['waktu_mulai_baru' => $other['waktu_mulai'], 'waktu_selesai_baru' => $other['waktu_selesai']]);
                        EventAuditHelper::record($db, $eventId, (string) $owner['id'], 'rundown.reorder', 'rundown', (string) $other['id'], ['waktu_mulai_baru' => $a['waktu_mulai'], 'waktu_selesai_baru' => $a['waktu_selesai']]);
                        $db->prepare("UPDATE events SET updated_at=clock_timestamp() WHERE id=:id")->execute(['id'=>$eventId]);
                    $db->commit();
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                        error_log('[TIXORA] rundown wizard swap: SQLSTATE=' . $e->getCode());
                    }
                }
            }
        }
        EventHelper::redirect($self);
    } elseif ($aksi === 'simpan') {
        $form = [
            'id' => preg_match($uuid, $rid) ? $rid : '',
            'mulai' => trim((string) ($_POST['mulai'] ?? '')),
            'selesai' => trim((string) ($_POST['selesai'] ?? '')),
            'judul' => trim((string) ($_POST['judul'] ?? '')),
            'keterangan' => trim((string) ($_POST['keterangan'] ?? '')),
            'pic' => trim((string) ($_POST['pic'] ?? '')),
        ];
        $mulai = EventHelper::normalizeTime($form['mulai']);
        $selesai = EventHelper::normalizeTime($form['selesai']);

        if ($mulai === null) {
            $errors['mulai'] = 'Isi jam dengan format JJ.MM, mis. 08.30.';
        }
        if ($selesai === null) {
            $errors['selesai'] = 'Isi jam dengan format JJ.MM, mis. 09.30.';
        }
        if ($mulai !== null && $selesai !== null) {
            $m = EventHelper::timeToMinutes($mulai);
            $s = EventHelper::timeToMinutes($selesai);
            if ($s <= $m) {
                $errors['selesai'] = 'Jam selesai harus setelah jam mulai.';
            } else {
                foreach ($rows as $r) {
                    if ($r['id'] === $form['id']) {
                        continue;
                    }
                    $rm = EventHelper::timeToMinutes((string) $r['waktu_mulai']);
                    $rs = EventHelper::timeToMinutes((string) $r['waktu_selesai']);
                    if ($m < $rs && $s > $rm) {
                        $errors['mulai'] = 'Bentrok dengan ' . $r['judul_sesi'] . ' (' . $r['waktu_mulai'] . '–' . $r['waktu_selesai'] . ').';
                        break;
                    }
                }
            }
        }
        if ($form['judul'] === '') {
            $errors['judul'] = 'Nama kegiatan wajib diisi.';
        } elseif (mb_strlen($form['judul']) > 255) {
            $errors['judul'] = 'Nama kegiatan maksimal 255 karakter.';
        }
        if (mb_strlen($form['keterangan']) > 1000) {
            $errors['keterangan'] = 'Deskripsi maksimal 1000 karakter.';
        }
        if ($form['pic'] !== '' && !in_array($form['pic'], $committeeIds, true)) {
            $errors['pic'] = 'Penanggung jawab tidak valid untuk acara ini.';
        }

        if (!$errors) {
            try {
                $db->beginTransaction();
                $lockDraft();
                foreach ($loadRows() as $existing) {
                    if ((string) $existing['id'] === $form['id']) { continue; }
                    if (EventHelper::timeToMinutes($mulai) < EventHelper::timeToMinutes((string) $existing['waktu_selesai']) &&
                        EventHelper::timeToMinutes($selesai) > EventHelper::timeToMinutes((string) $existing['waktu_mulai'])) {
                        throw new DomainException('Jadwal bertabrakan dengan kegiatan lain pada acara ini.');
                    }
                }
                $picNameSnapshot = null;
                foreach ($committees as $committee) {
                    if ((string) $committee['id'] === (string) $form['pic']) {
                        $picNameSnapshot = (string) $committee['nama_panitia'];
                        break;
                    }
                }
                $p = [
                    'm' => $mulai, 's' => $selesai, 'judul' => $form['judul'],
                    'ket' => $form['keterangan'], 'pic' => $form['pic'] !== '' ? $form['pic'] : null,
                    'pic_name' => $picNameSnapshot, 'e' => $eventId,
                ];
                if ($form['id'] !== '') {
                    $p['id'] = $form['id'];
                    $db->prepare("UPDATE rundowns SET waktu_mulai = :m, waktu_selesai = :s, judul_sesi = :judul, keterangan = :ket,
                                  committee_id = :pic, pic_nama_snapshot = :pic_name WHERE id = :id AND event_id = :e")->execute($p);
                    EventAuditHelper::record($db, $eventId, (string) $owner['id'], 'rundown.update', 'rundown', $form['id'], [
                        'judul_sesi' => $form['judul'], 'waktu_mulai' => $mulai, 'waktu_selesai' => $selesai, 'pic_nama' => $picNameSnapshot,
                    ]);
                } else {
                    $insert = $db->prepare("INSERT INTO rundowns (event_id, committee_id, pic_nama_snapshot, waktu_mulai, waktu_selesai, judul_sesi, pembicara, keterangan)
                                  VALUES (:e, :pic, :pic_name, :m, :s, :judul, '', :ket) RETURNING id");
                    $insert->execute($p);
                    $newId = (string) $insert->fetchColumn();
                    EventAuditHelper::record($db, $eventId, (string) $owner['id'], 'rundown.create', 'rundown', $newId, [
                        'judul_sesi' => $form['judul'], 'waktu_mulai' => $mulai, 'waktu_selesai' => $selesai, 'pic_nama' => $picNameSnapshot,
                    ]);
                }
                $db->prepare("UPDATE events SET updated_at = CURRENT_TIMESTAMP WHERE id = :id")->execute(['id' => $eventId]);
                $db->commit();
                EventHelper::redirect($self);
            } catch (DomainException $e) {
                if ($db->inTransaction()) { $db->rollBack(); }
                $topError = $e->getMessage();
            } catch (Throwable $e) {
                if ($db->inTransaction()) { $db->rollBack(); }
                error_log('[TIXORA] rundown wizard save failed: ' . get_class($e));
                $topError = 'Kegiatan gagal disimpan karena kesalahan server. Silakan coba lagi.';
            }
        }
    }
} elseif (preg_match($uuid, (string) ($_GET['edit'] ?? ''))) {
    foreach ($rows as $r) {
        if ($r['id'] === $_GET['edit']) {
            $form = [
                'id' => $r['id'], 'mulai' => $r['waktu_mulai'], 'selesai' => $r['waktu_selesai'], 'judul' => $r['judul_sesi'],
                'keterangan' => (string) $r['keterangan'], 'pic' => (string) ($r['committee_id'] ?? ''),
            ];
        }
    }
}

// Kegiatan baru: jam terisi otomatis mengikuti informasi acara (lihat EventHelper::rundownDefaults).
if ($form['id'] === '' && $form['mulai'] === '' && $form['selesai'] === '') {
    [$form['mulai'], $form['selesai']] = EventHelper::rundownDefaults($event, $rows);
}

$h = [EventHelper::class, 'h'];
$cls = static fn(string $k): string => isset($errors[$k]) ? ' input-error' : '';
$msg = static function (string $k) use ($errors, $h): void {
    if (isset($errors[$k])) {
        echo '<p class="help help-error">' . $h($errors[$k]) . '</p>';
    }
};
$editing = $form['id'] !== '';
$last = count($rows) - 1;

EventHelper::renderTop($db, $owner, 3, $event);
?>
                <?php if ($topError): ?>
                    <div class="alert alert-error" style="width:1128px;margin-bottom:16px"><?= $h($topError) ?></div>
                <?php endif; ?>

                <div class="cols">
                    <div style="width:680px">
                        <?php foreach ($rows as $n => $r):
                            $sub = [];
                            if (trim((string) $r['pembicara']) !== '') {
                                $sub[] = $r['pembicara'];
                            }
                            if (trim((string) $r['keterangan']) !== '') {
                                $sub[] = $r['keterangan'];
                            }
                            if (!empty($r['pic_nama'])) {
                                $sub[] = 'PIC: ' . $r['pic_nama'];
                            }
                            $aksiForm = static function (string $aksi, string $inner, string $extra = '') use ($r, $self): string {
                                return '<form method="POST" action="' . htmlspecialchars($self, ENT_QUOTES) . '" style="margin:0;display:inline-flex"' . $extra . '>'
                                    . ViewHelper::csrfField()
                                    . '<input type="hidden" name="aksi" value="' . $aksi . '">'
                                    . '<input type="hidden" name="rundown_id" value="' . htmlspecialchars((string) $r['id'], ENT_QUOTES) . '">'
                                    . $inner . '</form>';
                            };
                            $naik = '<svg width="14" height="14" viewBox="0 0 14 14" aria-hidden="true"><path d="M7 11V3M3.5 6.5L7 3l3.5 3.5" stroke="#4B5170" stroke-width="1.6" fill="none" stroke-linecap="round" stroke-linejoin="round" /></svg>';
                            $turun = '<svg width="14" height="14" viewBox="0 0 14 14" aria-hidden="true"><path d="M7 3v8M3.5 7.5L7 11l3.5-3.5" stroke="#4B5170" stroke-width="1.6" fill="none" stroke-linecap="round" stroke-linejoin="round" /></svg>';
                            ?>
                            <div class="run-row" style="margin-bottom:12px<?= $editing && $form['id'] === $r['id'] ? ';outline:2px solid #4B34DB' : '' ?>">
                                <span class="run-time" title="s.d. <?= $h($r['waktu_selesai']) ?>"><?= $h($r['waktu_mulai']) ?></span>
                                <div class="run-body">
                                    <b><?= $h($r['judul_sesi']) ?></b>
                                    <?php if ($sub): ?><p><?= $h(implode(' · ', $sub)) ?></p><?php endif; ?>
                                </div>
                                <?= $aksiForm('naik', '<button type="submit" class="button ghost-button small-button" style="padding:0 8px"'
                                    . ($n === 0 ? ' disabled' : '') . ' title="Tukar ke atas (jam mengikuti posisi)" aria-label="Naikkan">' . $naik . '</button>') ?>
                                <?= $aksiForm('turun', '<button type="submit" class="button ghost-button small-button" style="padding:0 8px"'
                                    . ($n === $last ? ' disabled' : '') . ' title="Tukar ke bawah (jam mengikuti posisi)" aria-label="Turunkan">' . $turun . '</button>') ?>
                                <a class="button ghost-button small-button" href="<?= $self ?>&amp;edit=<?= $h($r['id']) ?>">Edit</a>
                                <?= $aksiForm('hapus', '<button type="submit" class="button ghost-button small-button" style="color:#B91C1C">Hapus</button>',
                                    ' data-dlg-title="Hapus kegiatan ini?" data-dlg-text="' . $h('"' . $r['judul_sesi'] . '" akan dihapus dari rundown. Tindakan ini tidak dapat dibatalkan.') . '" data-dlg-confirm="Hapus" data-dlg-tone="danger"') ?>
                            </div>
                        <?php endforeach; ?>
                        <?php if (!$rows): ?>
                            <div class="card" style="text-align:center;color:#5F6483">Belum ada kegiatan. Tambahkan kegiatan pertama lewat formulir di samping.</div>
                        <?php endif; ?>
                    </div>

                    <div class="card col-narrow" style="box-sizing:border-box">
                        <h2 class="card-title"><?= $editing ? 'Edit kegiatan' : 'Kegiatan baru' ?></h2>
                        <form method="POST" action="<?= $self ?>" class="stack gap-16" novalidate>
                            <?= ViewHelper::csrfField() ?>
                            <input type="hidden" name="aksi" value="simpan">
                            <input type="hidden" name="rundown_id" value="<?= $h($form['id']) ?>">
                            <div class="two-fields">
                                <div>
                                    <label class="field-label" for="f-mulai">Mulai</label>
                                    <input type="text" id="f-mulai" name="mulai" class="input<?= $cls('mulai') ?>" placeholder="08.00" maxlength="5" value="<?= $h($form['mulai']) ?>">
                                </div>
                                <div>
                                    <label class="field-label" for="f-selesai">Selesai</label>
                                    <input type="text" id="f-selesai" name="selesai" class="input<?= $cls('selesai') ?>" placeholder="09.00" maxlength="5" value="<?= $h($form['selesai']) ?>">
                                </div>
                            </div>
                            <?php $msg('mulai'); $msg('selesai'); ?>
                            <div>
                                <label class="field-label" for="f-judul">Kegiatan</label>
                                <input type="text" id="f-judul" name="judul" class="input<?= $cls('judul') ?>" placeholder="Nama kegiatan" maxlength="255" value="<?= $h($form['judul']) ?>">
                                <?php $msg('judul'); ?>
                            </div>
                            <div>
                                <label class="field-label" for="f-ket">Deskripsi</label>
                                <input type="text" id="f-ket" name="keterangan" class="input<?= $cls('keterangan') ?>" placeholder="Keterangan singkat" value="<?= $h($form['keterangan']) ?>">
                                <?php $msg('keterangan'); ?>
                            </div>
                            <div>
                                <label class="field-label" for="f-pic">Penanggung jawab</label>
                                <select id="f-pic" name="pic" class="input<?= $cls('pic') ?>">
                                    <option value="">Pilih anggota panitia</option>
                                    <?php foreach ($committees as $c): ?>
                                        <option value="<?= $h($c['id']) ?>" <?= $form['pic'] === $c['id'] ? 'selected' : '' ?>><?= $h($c['nama_panitia']) ?> — <?= $h($c['posisi_jabatan']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php $msg('pic'); ?>
                                <p class="help">
                                    <?= $committees ? '' : 'Belum ada panitia. ' ?><a href="<?= BASE_URL ?>/event-owner/panitia?id=<?= $h($eventId) ?>&amp;dari=rundown" style="color:#4b34db"><?= $committees ? '+ Tambah panitia lain' : 'Tambah panitia' ?></a><?= $committees ? '' : ' untuk memilih PIC (opsional)' ?>. Setelah disimpan, Anda kembali ke halaman ini.
                                </p>
                            </div>
                            <button type="submit" class="button primary-button full-width"><?= $editing ? 'Simpan perubahan' : 'Simpan kegiatan' ?></button>
                            <?php if ($editing): ?>
                                <a href="<?= $self ?>" class="button secondary-button full-width" style="justify-content:center">Batal</a>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>

                <div class="wizard-footer" style="width:1128px;box-sizing:border-box;margin-top:24px">
                    <a href="<?= BASE_URL ?>/event-owner/acara-saya?draf=1" class="button ghost-button">Simpan draf</a>
                    <div class="row">
                        <a href="<?= EventHelper::stepUrl(2, $eventId) ?>" class="button secondary-button">Kembali</a>
                        <a href="<?= EventHelper::stepUrl(4, $eventId) ?>" class="button primary-button">Lanjut: Tinjau &amp; ajukan</a>
                    </div>
                </div>
<?php EventHelper::renderBottom(); ?>