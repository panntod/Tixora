<?php
declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/../../api/helpers/AccountApplicationHelper.php';
require_once __DIR__ . '/_helpers.php';
$db = ViewHelper::getDb();
$admin = ViewHelper::requireLogin(AuthHelper::ROLE_ADMIN);

$activePage = 'notifikasi';

AccountApplicationHelper::ensureSchema($db);

$uuidRe = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

function pa_role_label(string $roleId): array
{
    return match ($roleId) {
        AuthHelper::ROLE_ADMIN => ['badge-neutral', 'Admin'],
        AuthHelper::ROLE_EVENT_OWNER => ['badge-info', 'Penyelenggara'],
        default => ['badge-purple', 'Peserta'],
    };
}

// === FILTER ===
$search = trim((string) ($_GET['search'] ?? ($_POST['search'] ?? '')));
$roleFilter = trim((string) ($_GET['role'] ?? ($_POST['role'] ?? '')));
$statusFilter = trim((string) ($_GET['status'] ?? ($_POST['status'] ?? '')));
if ($roleFilter !== '' && !preg_match($uuidRe, $roleFilter)) {
    $roleFilter = '';
}
if ($statusFilter !== '' && !in_array($statusFilter, AccountApplicationHelper::STATUSES, true)) {
    $statusFilter = '';
}

/** Query string filter aktif (untuk redirect / tautan), ditambah parameter ekstra. */
function pa_query(string $search, string $role, string $status, array $extra = []): string
{
    $q = array_filter(['search' => $search, 'role' => $role, 'status' => $status] + $extra, fn($v) => $v !== '');
    return $q ? '?' . http_build_query($q) : '';
}

$errorMsg = '';

// === TINDAK: SETUJUI / TOLAK ===
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $targetId = trim((string) ($_POST['id'] ?? ''));
    $aksi = (string) ($_POST['action'] ?? '');
    $alasan = trim((string) ($_POST['alasan'] ?? ''));

    if (!ViewHelper::checkCsrf()) {
        $errorMsg = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } elseif (!preg_match($uuidRe, $targetId) || !in_array($aksi, ['approve', 'reject'], true)) {
        $errorMsg = 'Permintaan tidak valid.';
    } else {
        try {
            $decision = $aksi === 'approve' ? AccountApplicationHelper::DISETUJUI : AccountApplicationHelper::DITOLAK;
            AccountApplicationHelper::decide($db, $targetId, (string) $admin['id'], $decision, $aksi === 'reject' ? $alasan : null);
            header('Location: ' . BASE_URL . '/admin/permohonan-akun'
                . pa_query($search, $roleFilter, $statusFilter, ['saved' => $aksi, 'u' => $targetId]));
            exit;
        } catch (InvalidArgumentException | DomainException | RuntimeException $e) {
            $errorMsg = $e->getMessage();
        } catch (Throwable $e) {
            require_once __DIR__ . '/../../api/helpers/AppLogger.php';
            AppLogger::error('account_application', 'admin_decision', $e, ['resource_id' => $targetId, 'actor_id' => (string) $admin['id']]);
            $errorMsg = 'Keputusan pengajuan gagal disimpan. Silakan coba lagi.';
        }
    }
}

// === DATA ===
$where = ['u.status_pengajuan IS NOT NULL'];
$params = [];
if ($search !== '') {
    $where[] = '(u.nama ILIKE :s_name OR u.email ILIKE :s_email)';
    $params['s_name'] = '%' . $search . '%';
    $params['s_email'] = '%' . $search . '%';
}
if ($roleFilter !== '') {
    $where[] = 'u.role_id = :role';
    $params['role'] = $roleFilter;
}
if ($statusFilter !== '') {
    $where[] = 'u.status_pengajuan = :status';
    $params['status'] = $statusFilter;
}
$whereSql = implode(' AND ', $where);
$perPage = 20;
$page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
$countStmt = $db->prepare("SELECT COUNT(*) FROM users u WHERE {$whereSql}");
$countStmt->execute($params);
$totalFiltered = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalFiltered / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$sqlList = "
    SELECT u.id, u.nama, u.email, u.no_whatsapp, u.institusi, u.role_id, u.status_pengajuan,
           u.diajukan_pada, u.alasan_penolakan_akun, u.ditinjau_pada, reviewer.nama AS reviewer_nama
    FROM users u
    LEFT JOIN users reviewer ON reviewer.id = u.ditinjau_oleh
    WHERE {$whereSql}
    ORDER BY CASE u.status_pengajuan WHEN 'MENUNGGU' THEN 0 ELSE 1 END, u.diajukan_pada DESC NULLS LAST, u.nama ASC
";

// === EKSPOR DAFTAR (CSV) — mengikuti filter aktif ===
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $stmt = $db->prepare($sqlList);
    $stmt->execute($params);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="tixora-pengajuan-akun-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM untuk Excel
    fputcsv($out, ['Nama', 'Email', 'WhatsApp', 'Institusi', 'Peran', 'Mengajukan', 'Status Pengajuan', 'Alasan Penolakan']);
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($out, [
            $r['nama'],
            $r['email'],
            $r['no_whatsapp'] ?? '',
            $r['institusi'] ?? '',
            pa_role_label((string) $r['role_id'])[1],
            $r['diajukan_pada'] ? date('Y-m-d', strtotime((string) $r['diajukan_pada'])) : '',
            AccountApplicationHelper::badge($r['status_pengajuan'])[1],
            $r['alasan_penolakan_akun'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

$stmt = $db->prepare($sqlList . ' LIMIT ' . $perPage . ' OFFSET ' . $offset);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
$historyByUser = [];
if ($rows) {
    $ids = array_values(array_filter(array_column($rows, 'id'), 'is_string'));
    $placeholders = [];
    $historyParams = [];
    foreach ($ids as $i => $id) {
        $key = 'u' . $i;
        $placeholders[] = ':' . $key;
        $historyParams[$key] = $id;
    }
    if ($placeholders) {
        $historyStmt = $db->prepare("WITH ranked_history AS (
                    SELECT l.user_id, l.previous_status, l.new_status, l.reason, l.created_at, l.admin_id,
                           ROW_NUMBER() OVER (PARTITION BY l.user_id ORDER BY l.created_at DESC, l.id DESC) AS row_num
                    FROM account_application_logs l
                    WHERE l.user_id IN (" . implode(',', $placeholders) . ")
                )
                SELECT h.user_id, h.previous_status, h.new_status, h.reason, h.created_at,
                       COALESCE(a.nama, 'Admin tidak tersedia') AS admin_nama
                FROM ranked_history h LEFT JOIN users a ON a.id = h.admin_id
                WHERE h.row_num <= 5
                ORDER BY h.user_id, h.created_at DESC");
        $historyStmt->execute($historyParams);
        foreach ($historyStmt->fetchAll(PDO::FETCH_ASSOC) as $history) {
            $historyByUser[$history['user_id']][] = sprintf(
                '%s · %s · %s%s',
                AccountApplicationHelper::badge($history['new_status'])[1],
                adm_tgl((string) $history['created_at'], true),
                $history['admin_nama'],
                !empty($history['reason']) ? ' · ' . $history['reason'] : ''
            );
        }
    }
}
foreach ($rows as &$applicationRow) {
    $applicationRow['history_summary'] = implode(' | ', array_slice($historyByUser[$applicationRow['id']] ?? [], 0, 5));
}
unset($applicationRow);

$totalPengajuan = (int) $db->query("SELECT COUNT(*) FROM users WHERE status_pengajuan IS NOT NULL")->fetchColumn();
$totalMenunggu = (int) $db->query("SELECT COUNT(*) FROM users WHERE status_pengajuan = 'MENUNGGU'")->fetchColumn();
$menungguCount = (int) $db->query("SELECT COUNT(*) FROM events WHERE status_verifikasi = 'MENUNGGU_TINJAUAN'")->fetchColumn();

$roleOptions = $db->query("
    SELECT DISTINCT r.id
    FROM users u JOIN roles r ON r.id = u.role_id
    WHERE u.status_pengajuan IS NOT NULL
")->fetchAll(PDO::FETCH_COLUMN);

$statusLabel = ['MENUNGGU' => 'Menunggu', 'DISETUJUI' => 'Disetujui', 'DITOLAK' => 'Ditolak'];

// Pesan sukses setelah redirect.
$successMsg = '';
$saved = (string) ($_GET['saved'] ?? '');
$savedUser = (string) ($_GET['u'] ?? '');
if (in_array($saved, ['approve', 'reject'], true) && preg_match($uuidRe, $savedUser)) {
    $stmtN = $db->prepare("SELECT nama FROM users WHERE id = :id");
    $stmtN->execute(['id' => $savedUser]);
    $namaSaved = $stmtN->fetchColumn();
    if ($namaSaved !== false) {
        $successMsg = 'Pengajuan akun ' . $namaSaved . ($saved === 'approve' ? ' disetujui.' : ' ditolak.');
    }
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Admin — Notifikasi</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/admin/styles.css">
    <script src="<?= BASE_URL ?>/admin/responsive.js" defer></script>
</head>

<body>
    <div class="frame" style="width:1440px;min-height:700px;height:auto">
        <div class="app">
            <?php include __DIR__ . '/_sidebar.php'; ?>

            <main class="main">
                <p class="crumb">Notifikasi</p>
                <div class="head">
                    <div>
                        <h1 class="page-title">Notifikasi</h1>
                        <p class="page-subtitle"><?= number_format($totalPengajuan, 0, ',', '.') ?> pengajuan
                            akun<?= $totalMenunggu > 0 ? ' · ' . $totalMenunggu . ' menunggu' : '' ?></p>
                    </div>
                    <div class="head-actions">
                        <a href="<?= BASE_URL ?>/admin/permohonan-akun<?= adm_h(pa_query($search, $roleFilter, $statusFilter, ['export' => 'csv'])) ?>"
                            class="button secondary-button">Ekspor daftar</a>
                    </div>
                </div>

                <?php if ($successMsg !== ''): ?>
                        <div class="alert alert-success" style="margin-bottom:16px"><?= adm_h($successMsg) ?></div>
                <?php endif; ?>
                <?php if ($errorMsg !== ''): ?>
                        <div class="alert alert-error" style="margin-bottom:16px"><?= adm_h($errorMsg) ?></div>
                <?php endif; ?>

                <form method="GET" action="<?= BASE_URL ?>/admin/permohonan-akun" class="pa-filter">
                    <input type="text" name="search" class="input" placeholder="Cari nama atau email"
                        value="<?= adm_h($search) ?>" aria-label="Cari nama atau email">
                    <select name="role" class="input select-input pa-role" aria-label="Filter peran"
                        onchange="this.form.submit()">
                        <option value="">Semua peran</option>
                        <?php foreach ($roleOptions as $rid): ?>
                                <option value="<?= adm_h($rid) ?>" <?= $roleFilter === $rid ? 'selected' : '' ?>>
                                    <?= adm_h(pa_role_label((string) $rid)[1]) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="status" class="input select-input pa-stat" aria-label="Filter status"
                        onchange="this.form.submit()">
                        <option value="">Semua status</option>
                        <?php foreach ($statusLabel as $key => $label): ?>
                                <option value="<?= $key ?>" <?= $statusFilter === $key ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                    <noscript><button type="submit" class="button secondary-button">Terapkan</button></noscript>
                </form>

                <div class="tbl-card">
                    <div class="tbl-head">
                        <div class="tbl-cell ap-nama">NAMA</div>
                        <div class="tbl-cell ap-email">SUREL</div>
                        <div class="tbl-cell ap-peran">PERAN</div>
                        <div class="tbl-cell ap-tgl">MENGAJUKAN</div>
                        <div class="tbl-cell ap-status">STATUS PENGAJUAN</div>
                        <div class="tbl-cell ap-aksi"></div>
                    </div>

                    <?php if (!empty($rows)): ?>
                            <?php foreach ($rows as $r):
                                $role = pa_role_label((string) $r['role_id']);
                                $badge = AccountApplicationHelper::badge($r['status_pengajuan']);
                                $tgl = $r['diajukan_pada'] ? adm_tgl((string) $r['diajukan_pada'], true) : '—';
                                ?>
                                    <div class="tbl-row">
                                        <div class="tbl-cell ap-nama"><b><?= adm_h($r['nama']) ?></b></div>
                                        <div class="tbl-cell ap-email"><?= adm_h($r['email']) ?></div>
                                        <div class="tbl-cell ap-peran">
                                            <span class="badge <?= $role[0] ?>"><span class="badge-dot"></span><?= $role[1] ?></span>
                                        </div>
                                        <div class="tbl-cell ap-tgl"><?= adm_h($tgl) ?></div>
                                        <div class="tbl-cell ap-status">
                                            <span class="badge <?= $badge[0] ?>"><span class="badge-dot"></span><?= $badge[1] ?></span>
                                        </div>
                                        <div class="tbl-cell tbl-right ap-aksi">
                                            <button type="button" class="button secondary-button small-button" data-tindak
                                                data-id="<?= adm_h($r['id']) ?>" data-nama="<?= adm_h($r['nama']) ?>"
                                                data-email="<?= adm_h($r['email']) ?>" data-wa="<?= adm_h($r['no_whatsapp'] ?? '') ?>"
                                                data-institusi="<?= adm_h($r['institusi'] ?? '') ?>" data-tgl="<?= adm_h($tgl) ?>"
                                                data-status="<?= adm_h($r['status_pengajuan']) ?>"
                                                data-status-label="<?= adm_h($badge[1]) ?>"
                                                data-alasan="<?= adm_h($r['alasan_penolakan_akun'] ?? '') ?>"
                                                data-ditinjau="<?= adm_h($r['ditinjau_pada'] ? adm_tgl((string) $r['ditinjau_pada'], true) : '') ?>"
                                                data-reviewer="<?= adm_h($r['reviewer_nama'] ?? '') ?>"
                                                data-history="<?= adm_h($r['history_summary'] ?? '') ?>">Tindak</button>
                                        </div>
                                    </div>
                            <?php endforeach; ?>
                    <?php else: ?>
                            <div style="padding:32px 16px;text-align:center">
                                <p class="slate"><?= ($search !== '' || $roleFilter !== '' || $statusFilter !== '')
                                    ? 'Tidak ada pengajuan yang cocok dengan filter.'
                                    : 'Belum ada pengajuan akun.' ?></p>
                            </div>
                    <?php endif; ?>
                </div>

                <?php if ($totalPages > 1): ?>
                        <div style="display:flex;justify-content:space-between;align-items:center;margin:14px 2px">
                            <span class="slate"><?= number_format($totalFiltered, 0, ',', '.') ?> hasil · Halaman <?= $page ?>
                                dari <?= $totalPages ?></span>
                            <div style="display:flex;gap:8px">
                                <?php if ($page > 1): ?><a class="button secondary-button small-button"
                                            href="<?= BASE_URL ?>/admin/permohonan-akun<?= adm_h(pa_query($search, $roleFilter, $statusFilter, ['page' => $page - 1])) ?>">Sebelumnya</a><?php endif; ?>
                                <?php if ($page < $totalPages): ?><a class="button secondary-button small-button"
                                            href="<?= BASE_URL ?>/admin/permohonan-akun<?= adm_h(pa_query($search, $roleFilter, $statusFilter, ['page' => $page + 1])) ?>">Berikutnya</a><?php endif; ?>
                            </div>
                        </div>
                <?php endif; ?>

                <dialog class="dialog" id="dlg-tindak" data-base="<?= adm_h(BASE_URL) ?>">
                    <form method="POST" action="" style="margin:0">
                        <?= ViewHelper::csrfField() ?>
                        <input type="hidden" name="id" id="tindak-id">
                        <input type="hidden" name="search" value="<?= adm_h($search) ?>">
                        <input type="hidden" name="role" value="<?= adm_h($roleFilter) ?>">
                        <input type="hidden" name="status" value="<?= adm_h($statusFilter) ?>">

                        <h3 class="dialog-title" id="tindak-judul">Tinjau pengajuan akun</h3>
                        <div class="pa-kv-list">
                            <div class="pa-kv"><span>Nama</span><b data-f="nama"></b></div>
                            <div class="pa-kv"><span>Email</span><b data-f="email"></b></div>
                            <div class="pa-kv"><span>WhatsApp</span><b data-f="wa"></b></div>
                            <div class="pa-kv"><span>Catatan</span><b data-f="institusi"></b></div>
                            <div class="pa-kv"><span>Mengajukan</span><b data-f="tgl"></b></div>
                            <div class="pa-kv"><span>Status</span><b data-f="status-label"></b></div>
                            <div class="pa-kv"><span>Ditinjau oleh</span><b data-f="reviewer"></b></div>
                            <div class="pa-kv"><span>Waktu keputusan terakhir</span><b data-f="ditinjau"></b></div>
                            <div class="pa-kv"><span>Riwayat keputusan (maks. 5)</span><b data-f="history"></b></div>
                        </div>

                        <div id="tindak-alasan-wrap" style="margin-top:16px">
                            <label class="field-label" for="tindak-alasan" id="tindak-alasan-label">Alasan penolakan
                                (wajib bila menolak)</label>
                            <textarea id="tindak-alasan" name="alasan" class="input" style="height:88px"></textarea>
                        </div>

                        <div class="dialog-actions">
                            <button type="button" class="button secondary-button" data-close>Tutup</button>
                            <a href="#" class="button secondary-button" id="tindak-lihat" hidden>Lihat penyelenggara</a>
                            <button type="submit" name="action" value="reject" class="button danger-outline-button"
                                id="tindak-tolak">Tolak</button>
                            <button type="submit" name="action" value="approve" class="button primary-button"
                                id="tindak-setujui">Setujui</button>
                        </div>
                    </form>
                </dialog>
            </main>
        </div>
    </div>

    <script>
        (function () {
            var dlg = document.getElementById('dlg-tindak');
            if (!dlg) { return; }
            var ta = document.getElementById('tindak-alasan');
            var wrap = document.getElementById('tindak-alasan-wrap');
            var label = document.getElementById('tindak-alasan-label');
            var btnTolak = document.getElementById('tindak-tolak');
            var btnSetujui = document.getElementById('tindak-setujui');
            var lihat = document.getElementById('tindak-lihat');

            function setText(name, value) {
                var el = dlg.querySelector('[data-f="' + name + '"]');
                if (el) { el.textContent = value && value !== '' ? value : '—'; }
            }

            document.querySelectorAll('[data-tindak]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var d = btn.dataset;
                    document.getElementById('tindak-id').value = d.id;
                    ['nama', 'email', 'wa', 'institusi', 'tgl', 'reviewer', 'ditinjau', 'history'].forEach(function (k) { setText(k, d[k]); });
                    setText('status-label', d.statusLabel);

                    var status = d.status;
                    ta.value = '';
                    ta.setCustomValidity('');
                    document.getElementById('tindak-judul').textContent =
                        status === 'MENUNGGU' ? 'Tinjau pengajuan akun' : 'Detail pengajuan akun';

                    // Menunggu: setujui / tolak (alasan wajib bila menolak).
                    // Ditolak: tampilkan alasan, boleh disetujui ulang. Disetujui: hanya info + tautan.
                    btnTolak.hidden = status !== 'MENUNGGU';
                    btnSetujui.hidden = status === 'DISETUJUI';
                    lihat.hidden = status !== 'DISETUJUI';
                    lihat.href = dlg.dataset.base + '/admin/penyelenggara?id=' + encodeURIComponent(d.id);

                    if (status === 'MENUNGGU') {
                        wrap.hidden = false; ta.hidden = false; ta.readOnly = false;
                        label.textContent = 'Alasan penolakan (wajib bila menolak)';
                    } else if (status === 'DITOLAK') {
                        wrap.hidden = false; ta.hidden = false; ta.readOnly = true;
                        ta.value = d.alasan || '';
                        label.textContent = 'Alasan penolakan';
                    } else {
                        wrap.hidden = true;
                    }

                    if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
                });
            });

            btnTolak.addEventListener('click', function (e) {
                if (ta.value.trim() === '') {
                    e.preventDefault();
                    ta.setCustomValidity('Alasan penolakan wajib diisi.');
                    ta.reportValidity();
                }
            });
            ta.addEventListener('input', function () { ta.setCustomValidity(''); });

            dlg.querySelectorAll('[data-close]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    if (typeof dlg.close === 'function') { dlg.close(); } else { dlg.removeAttribute('open'); }
                });
            });
        })();
    </script>
</body>

</html>