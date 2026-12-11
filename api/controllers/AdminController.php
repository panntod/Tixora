<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../helpers/AuthHelper.php';
require_once __DIR__ . '/../helpers/EventWorkflowHelper.php';
require_once __DIR__ . '/../helpers/AdminNotificationHelper.php';

/**
 * Controller Modul Admin (Pengelola Sistem Tixora)
 * Mengelola Dasbor Statistik, Antrean & Detail Event, Moderasi (Approve/Reject), Manajemen Pengguna, Laporan, dan Notifikasi.
 */
require_once __DIR__ . "/../helpers/EventMetricsHelper.php";

class AdminController
{
    private PDO $db;

    public function __construct()
    {
        AuthHelper::initSession();
        AuthHelper::checkRole(AuthHelper::ROLE_ADMIN); // Proteksi RBAC ketat khusus ADMIN

        $this->db = Database::getInstance()->getConnection();
    }

    /**
     * 1. Dashboard Statistik Singkat & Aktivitas Terbaru
     */
    public function getDashboardStats(): void
    {
        try {
            $totalPengguna = (int) $this->db->query("SELECT COUNT(*) FROM users WHERE deleted_at IS NULL")->fetchColumn();
            $totalAcara = (int) $this->db->query("SELECT COUNT(*) FROM events WHERE deleted_at IS NULL")->fetchColumn();
            $totalTransaksi = (int) $this->db->query("SELECT COUNT(*) FROM tickets t JOIN events ev ON ev.id=t.event_id LEFT JOIN payments p ON p.ticket_id=t.id WHERE ev.deleted_at IS NULL AND " . PaymentHelper::OCCUPIED_SQL)->fetchColumn();
            $menungguTinjauan = (int) $this->db->query("SELECT COUNT(*) FROM events WHERE deleted_at IS NULL AND status_verifikasi = 'MENUNGGU_TINJAUAN'")->fetchColumn();
            $acaraTerbit = (int) $this->db->query("SELECT COUNT(*) FROM events WHERE deleted_at IS NULL AND status_verifikasi = 'TERBIT'")->fetchColumn();

            // Event yang perlu tindakan (menunggu tinjauan)
            $stmtPerluTindakan = $this->db->query("
                SELECT e.*, u.nama as owner_nama, u.email as owner_email 
                FROM events e 
                JOIN users u ON e.owner_id = u.id 
                WHERE e.deleted_at IS NULL AND e.status_verifikasi = 'MENUNGGU_TINJAUAN'
                ORDER BY e.created_at ASC LIMIT 5
            ");
            $perluTindakan = $stmtPerluTindakan->fetchAll();

            // Aktivitas log pengajuan terbaru
            $stmtAktivitas = $this->db->query("
                SELECT esl.*, e.judul_event, u.nama as owner_nama 
                FROM event_submission_logs esl
                JOIN events e ON esl.event_id = e.id
                JOIN users u ON e.owner_id = u.id
                ORDER BY esl.created_at DESC LIMIT 5
            ");
            $aktivitasTerbaru = $stmtAktivitas->fetchAll();

            echo json_encode([
                'success' => true,
                'message' => 'Data dasbor admin berhasil diambil.',
                'data' => [
                    'ringkasan' => [
                        'total_pengguna' => $totalPengguna,
                        'total_acara' => $totalAcara,
                        'total_transaksi' => $totalTransaksi,
                        'menunggu_tinjauan' => $menungguTinjauan,
                        'acara_terbit' => $acaraTerbit
                    ],
                    'perlu_tindakan' => $perluTindakan,
                    'aktivitas_terbaru' => $aktivitasTerbaru
                ]
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil statistik dasbor. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 2. Antrean Acara (Daftar & Filter Status, Kategori, Search)[cite: 13]
     */
    public function getEventQueue(): void
    {
        try {
            $status = $_GET['status'] ?? null;
            $kategori = $_GET['kategori'] ?? null;
            $search = trim((string) ($_GET['search'] ?? ''));
            $page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
            $perPage = max(1, min(100, (int) ($_GET['per_page'] ?? 25)));
            $where = ['e.deleted_at IS NULL'];
            $params = [];
            if ($status && strtoupper((string) $status) !== 'SEMUA') {
                $where[] = 'e.status_verifikasi = :status';
                $params['status'] = strtoupper((string) $status);
            }
            if ($kategori && $kategori !== 'Semua') {
                $where[] = 'e.kategori = :kategori';
                $params['kategori'] = $kategori;
            }
            if ($search !== '') {
                $where[] = '(e.judul_event ILIKE :search_event OR u.nama ILIKE :search_owner)';
                $pattern = '%' . addcslashes($search, '%_\\') . '%';
                $params['search_event'] = $pattern;
                $params['search_owner'] = $pattern;
            }
            $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
            $count = $this->db->prepare('SELECT COUNT(*) FROM events e JOIN users u ON e.owner_id = u.id' . $whereSql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $totalPages = max(1, (int) ceil($total / $perPage));
            $page = min($page, $totalPages);
            $offset = ($page - 1) * $perPage;

            $sql = "SELECT e.*, u.nama AS owner_nama, u.email AS owner_email,
                       " . EventMetricsHelper::seatCountSql() . " AS total_pendaftar
                    FROM events e JOIN users u ON e.owner_id = u.id
                    {$whereSql}
                    ORDER BY e.created_at ASC, e.id ASC LIMIT {$perPage} OFFSET {$offset}";
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            ApiResponse::paginated('Antrean verifikasi event berhasil diambil.', $stmt->fetchAll(), $page, $perPage, $total);
        } catch (PDOException $e) {
            require_once __DIR__ . '/../helpers/AppLogger.php';
            AppLogger::error('admin_event_queue', 'list', $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil antrean event. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 3. Detail Kelengkapan Acara oleh Admin (Termasuk RAB, Panitia, Rundown, Log)
     */
    public function getAdminEventDetail(string $eventId): void
    {
        try {
            $stmt = $this->db->prepare("
                SELECT e.*, u.id as owner_id, u.nama as owner_nama, u.email as owner_email, u.no_whatsapp as owner_whatsapp, u.institusi as owner_institusi
                FROM events e
                JOIN users u ON e.owner_id = u.id
                WHERE e.id = :id AND e.deleted_at IS NULL
            ");
            $stmt->execute(['id' => $eventId]);
            $event = $stmt->fetch();

            if (!$event) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Acara tidak ditemukan.']);
                return;
            }

            // Ambil relasi penunjang
            $stmtTickets = $this->db->prepare("SELECT * FROM ticket_categories WHERE event_id = :event_id");
            $stmtTickets->execute(['event_id' => $eventId]);
            $event['ticket_categories'] = $stmtTickets->fetchAll();

            $stmtRundown = $this->db->prepare("SELECT r.*, c.nama_panitia as pic_nama FROM rundowns r LEFT JOIN committees c ON r.committee_id = c.id WHERE r.event_id = :event_id ORDER BY r.waktu_mulai ASC");
            $stmtRundown->execute(['event_id' => $eventId]);
            $event['rundowns'] = $stmtRundown->fetchAll();

            $stmtRab = $this->db->prepare("SELECT * FROM rab_details WHERE event_id = :event_id");
            $stmtRab->execute(['event_id' => $eventId]);
            $event['rab_details'] = $stmtRab->fetchAll();

            $stmtPanitia = $this->db->prepare("SELECT * FROM committees WHERE event_id = :event_id");
            $stmtPanitia->execute(['event_id' => $eventId]);
            $event['committees'] = $stmtPanitia->fetchAll();

            $stmtLogs = $this->db->prepare("SELECT * FROM event_submission_logs WHERE event_id = :event_id ORDER BY created_at DESC");
            $stmtLogs->execute(['event_id' => $eventId]);
            $event['submission_logs'] = $stmtLogs->fetchAll();

            $stmtModLogs = $this->db->prepare("SELECT ml.*, u.nama as admin_nama FROM moderation_logs ml JOIN users u ON ml.admin_id = u.id WHERE ml.event_id = :event_id ORDER BY ml.created_at DESC");
            $stmtModLogs->execute(['event_id' => $eventId]);
            $event['moderation_logs'] = $stmtModLogs->fetchAll();

            echo json_encode([
                'success' => true,
                'message' => 'Detail kelengkapan acara berhasil diambil.',
                'data' => $event
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil detail acara. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 4. Verifikasi / Moderasi Event (Approve/Terbit atau Reject/Ditolak dengan Validasi Alasan Min 20 Karakter)[cite: 13]
     */
    public function verifyEvent(string $eventId): void
    {
        if (!in_array($_SERVER['REQUEST_METHOD'], ['PATCH', 'POST'], true)) {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        $requested = strtoupper(trim((string) ($input['status'] ?? '')));
        $note = trim((string) ($input['catatan'] ?? $input['alasan_penolakan'] ?? ''));
        if (!in_array($requested, ['APPROVED', 'DISETUJUI', 'REJECTED', 'DITOLAK'], true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Status moderasi tidak valid.']);
            return;
        }

        $target = in_array($requested, ['APPROVED', 'DISETUJUI'], true) ? 'DISETUJUI' : 'DITOLAK';
        if ($target === 'DITOLAK' && mb_strlen($note) < 20) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Alasan penolakan wajib diisi, minimal 20 karakter.']);
            return;
        }

        try {
            EventWorkflowHelper::transition(
                $this->db,
                $eventId,
                (string) ($_SESSION['user']['id'] ?? ''),
                AuthHelper::ROLE_ADMIN,
                $target,
                $note !== '' ? $note : null
            );
            echo json_encode([
                'success' => true,
                'message' => $target === 'DISETUJUI'
                    ? 'Acara berhasil disetujui. Penyelenggara dapat menerbitkannya.'
                    : 'Acara berhasil ditolak dan alasan tersimpan.'
            ]);
        } catch (EventWorkflowException $e) {
            http_response_code($e->httpStatus);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal memproses moderasi acara. Terjadi kesalahan pada server.']);
        }
    }

    /**
     * 5. Manajemen Pengguna (Daftar & Pencarian)
     */
    public function getAllUsers(): void
    {
        try {
            $search = trim((string) ($_GET['search'] ?? ''));
            $page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
            $perPage = max(1, min(100, (int) ($_GET['per_page'] ?? 25)));
            $whereSql = ' WHERE u.deleted_at IS NULL' . ($search !== '' ? ' AND (u.nama ILIKE :search_name OR u.email ILIKE :search_email)' : '');
            $pattern = '%' . addcslashes($search, '%_\\') . '%';
            $params = $search !== '' ? ['search_name' => $pattern, 'search_email' => $pattern] : [];
            $count = $this->db->prepare('SELECT COUNT(*) FROM users u' . $whereSql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $totalPages = max(1, (int) ceil($total / $perPage));
            $page = min($page, $totalPages);
            $offset = ($page - 1) * $perPage;

            // Explicit projection: password hashes and internal secrets never enter API payloads.
            $stmt = $this->db->prepare("SELECT u.id, u.nama, u.email, u.no_whatsapp, u.institusi,
                    u.is_active, u.created_at, u.role_id, r.nama AS role_nama
                FROM users u JOIN roles r ON r.id = u.role_id{$whereSql}
                ORDER BY u.created_at DESC, u.id DESC LIMIT {$perPage} OFFSET {$offset}");
            $stmt->execute($params);
            ApiResponse::paginated('Daftar pengguna berhasil diambil.', $stmt->fetchAll(), $page, $perPage, $total);
        } catch (PDOException $e) {
            require_once __DIR__ . '/../helpers/AppLogger.php';
            AppLogger::error('admin_users', 'list', $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil daftar pengguna. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 6. Tangguhkan / Suspend Akun Pengguna[cite: 13]
     */
    public function suspendUser(string $userId): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'PATCH' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $isActive = filter_var($input['is_active'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $alasan = trim($input['alasan'] ?? $input['alasan_suspensi'] ?? '');

        if (!$isActive && empty($alasan)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Alasan penangguhan akun wajib diisi!']);
            return;
        }

        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $userId)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'ID pengguna tidak valid.']);
            return;
        }

        // Admin tidak boleh menangguhkan akunnya sendiri (akan terkunci dari sistem)
        if (!$isActive && $userId === ($_SESSION['user']['id'] ?? '')) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Anda tidak dapat menangguhkan akun Anda sendiri.']);
            return;
        }

        try {
            $this->db->beginTransaction();
            $stmtUser = $this->db->prepare("SELECT id, nama, role_id, is_active, alasan_suspensi FROM users WHERE id = :id AND deleted_at IS NULL FOR UPDATE");
            $stmtUser->execute(['id' => $userId]);
            $user = $stmtUser->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                $this->db->rollBack();
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Akun pengguna tidak ditemukan.']);
                return;
            }

            if ($user['role_id']===AuthHelper::ROLE_ADMIN) {
                $this->db->rollBack(); http_response_code(403);
                echo json_encode(['success'=>false,'message'=>'Akun admin tidak dapat ditangguhkan melalui endpoint ini.']); return;
            }
            $previousActive = AuthHelper::isDatabaseBooleanTrue($user['is_active'] ?? false);
            $stmt = $this->db->prepare("UPDATE users
                SET is_active = :is_active, alasan_suspensi = :alasan, updated_at = CURRENT_TIMESTAMP
                WHERE id = :id");
            $stmt->execute([
                'is_active' => $isActive ? 'true' : 'false',
                'alasan' => $isActive ? null : $alasan,
                'id' => $userId
            ]);

            if ($previousActive !== $isActive) {
                $action = $isActive ? 'user_activate' : 'user_suspend';
                $metadata = json_encode([
                    'previous_is_active' => $previousActive,
                    'new_is_active' => $isActive,
                    'reason' => $isActive ? null : $alasan,
                ], JSON_UNESCAPED_UNICODE);
                $this->db->prepare("INSERT INTO admin_action_logs
                    (admin_id, action_type, target_type, target_id, catatan, metadata)
                    VALUES (:admin, :action, 'user', :target, :note, CAST(:metadata AS JSONB))")
                    ->execute([
                        'admin' => (string) ($_SESSION['user']['id'] ?? ''),
                        'action' => $action,
                        'target' => $userId,
                        'note' => $isActive ? 'Akun diaktifkan kembali.' : $alasan,
                        'metadata' => $metadata,
                    ]);
            }
            $this->db->commit();

            echo json_encode([
                'success' => true,
                'message' => $isActive ? "Akun {$user['nama']} berhasil diaktifkan kembali." : "Akun {$user['nama']} berhasil ditangguhkan.",
                'data' => ['is_active' => $isActive]
            ]);
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            require_once __DIR__ . '/../helpers/AppLogger.php';
            AppLogger::error('admin_user', 'suspend_or_activate', $e, ['resource_id' => $userId, 'actor_id' => (string) ($_SESSION['user']['id'] ?? '')]);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal memperbarui status akun. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 7. Laporan & Rekapitulasi Platform
     */
    public function getAdminReports(): void
    {
        try {
            $totalTiket = (int) $this->db->query("SELECT COUNT(*) FROM tickets t JOIN events ev ON ev.id=t.event_id LEFT JOIN payments p ON p.ticket_id=t.id WHERE ev.deleted_at IS NULL AND " . PaymentHelper::OCCUPIED_SQL)->fetchColumn();
            $totalEventTerbit = (int) $this->db->query("SELECT COUNT(*) FROM events WHERE deleted_at IS NULL AND status_verifikasi = 'TERBIT'")->fetchColumn();
            $totalUser = (int) $this->db->query("SELECT COUNT(*) FROM users WHERE deleted_at IS NULL")->fetchColumn();

            $stmtEvents = $this->db->query("
                SELECT e.judul_event, e.kategori, e.tanggal_mulai, e.status_verifikasi, u.nama as owner_nama,
                       " . EventMetricsHelper::seatCountSql() . " as pendaftar
                FROM events e
                JOIN users u ON e.owner_id = u.id
                WHERE e.deleted_at IS NULL ORDER BY e.created_at DESC,e.id DESC
            ");

            echo json_encode([
                'success' => true,
                'message' => 'Laporan platform berhasil diambil.',
                'data' => [
                    'statistik_global' => [
                        'total_tiket_terjual' => $totalTiket,
                        'total_acara_terbit' => $totalEventTerbit,
                        'total_pengguna' => $totalUser
                    ],
                    'rekap_event' => $stmtEvents->fetchAll()
                ]
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil laporan platform. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 8. Pusat Notifikasi Admin
     * Query opsional: ?filter=semua|perlu-tindakan|sistem. Logika sama dengan halaman /admin/notifikasi.
     */
    public function getAdminNotifications(): void
    {
        try {
            $filter = $_GET['filter'] ?? 'semua';
            if (!is_string($filter) || !in_array($filter, AdminNotificationHelper::FILTERS, true)) {
                $filter = 'semua';
            }

            $feed = AdminNotificationHelper::feed($this->db, (string) ($_SESSION['user']['id'] ?? ''));

            echo json_encode([
                'success' => true,
                'message' => 'Daftar notifikasi berhasil diambil.',
                'data' => [
                    'belum_dibaca_count' => $feed['belum_dibaca'],
                    'notifikasi' => AdminNotificationHelper::filter($feed['items'], $filter)
                ]
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil notifikasi. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 9. Tandai Semua Notifikasi Dibaca (per admin)
     */
    public function markAllNotificationsAsRead(): void
    {
        try {
            AdminNotificationHelper::markAllRead($this->db, (string) ($_SESSION['user']['id'] ?? ''));

            echo json_encode([
                'success' => true,
                'message' => 'Semua notifikasi berhasil ditandai sebagai dibaca.'
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal menandai notifikasi. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }
}   