<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../helpers/AuthHelper.php';
require_once __DIR__ . '/../helpers/EventWorkflowHelper.php';
require_once __DIR__ . '/../helpers/EventOperationsHelper.php';
require_once __DIR__ . '/../domain/statuses/EventStatus.php';
require_once __DIR__ . '/../helpers/EventAuditHelper.php';
require_once __DIR__ . '/../helpers/SpatialHelper.php';
require_once __DIR__ . '/../helpers/EventLocationHelper.php';
require_once __DIR__ . '/../helpers/EventMetricsHelper.php';
require_once __DIR__ . '/../helpers/AccountLifecycleHelper.php';

/**
 * Controller Modul Event Owner (Penyelenggara Acara) Tixora
 * Mengelola Dasbor, Wizard Pembuatan Acara, Tiket, Rundown, Panitia, RAB, Peserta, Analitik, hingga Pengaturan & Publikasi.
 */
class OwnerController
{
    private PDO $db;
    private string $ownerId;

    public function __construct()
    {
        AuthHelper::initSession();
        AuthHelper::checkRole(AuthHelper::ROLE_EVENT_OWNER);

        $this->db = Database::getInstance()->getConnection();
        $this->ownerId = $_SESSION['user']['id'] ?? '';
    }

    /**
     * Pastikan event ada DAN dimiliki Event Owner yang sedang login.
     * Dipakai oleh semua endpoint yang menerima {eventId} dari URL, supaya owner lain
     * tidak bisa membaca/mengubah data acara yang bukan miliknya (mencegah IDOR).
     * Mengirim respons 404 dan mengembalikan false bila tidak lolos.
     */
    private function assertOwnsEvent(string $eventId): bool
    {
        $isUuid = (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $eventId);
        if ($isUuid) {
            try {
                $stmt = $this->db->prepare("SELECT 1 FROM events WHERE id = :id AND owner_id = :owner_id AND deleted_at IS NULL");
                $stmt->execute(['id' => $eventId, 'owner_id' => $this->ownerId]);
                if ($stmt->fetchColumn()) {
                    return true;
                }
            } catch (PDOException $e) {
                AppLogger::error('owner', 'assert_owns_event', $e);
            }
        }
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Acara tidak ditemukan atau akses ditolak.']);
        return false;
    }

    /**
     * 1. Ringkasan Dasbor Event Owner (/event-owner)
     */
    public function getDashboardSummary(): void
    {
        try {
            $metrics = EventMetricsHelper::ownerSummary($this->db,$this->ownerId);
            $totalAcara=$metrics['total_acara']; $acaraTerbit=$metrics['acara_terbit'];
            $draftCount=$metrics['draft_count']; $pendingCount=$metrics['pending_count'];
            $totalPendaftar=$metrics['total_pendaftar'];

            // Acara mendatang (tanggal mulai > hari ini)
            $stmtUpcoming = $this->db->prepare("
                SELECT * FROM events 
                WHERE owner_id = :owner_id AND deleted_at IS NULL AND tanggal_mulai > CURRENT_TIMESTAMP 
                ORDER BY tanggal_mulai ASC, id ASC LIMIT 5
            ");
            $stmtUpcoming->execute(['owner_id' => $this->ownerId]);
            $acaraMendatang = $stmtUpcoming->fetchAll();

            echo json_encode([
                'success' => true,
                'message' => 'Ringkasan dasbor berhasil diambil.',
                'data' => [
                    'total_acara' => $totalAcara,
                    'acara_terbit' => $acaraTerbit,
                    'draft_count' => $draftCount,
                    'pending_count' => $pendingCount,
                    'total_pendaftar' => $totalPendaftar,
                    'total_tiket_terjual' => $totalPendaftar,
                    'acara_mendatang' => $acaraMendatang
                ]
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal memuat ringkasan dasbor. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 2. Daftar Acara Saya (/event-owner/acara-saya)
     */
    public function getMyEvents(): void
    {
        try {
            $status = strtoupper(trim((string) ($_GET['status'] ?? 'SEMUA')));
            $search = trim((string) ($_GET['search'] ?? ''));
            $page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
            $perPage = max(1, min(100, (int) ($_GET['per_page'] ?? 25)));
            $where = ['e.owner_id = :owner_id AND e.deleted_at IS NULL'];
            $params = ['owner_id' => $this->ownerId];

            if ($status !== '' && $status !== 'SEMUA') {
                $where[] = 'e.status_verifikasi = :status';
                $params['status'] = $status;
            }
            if ($search !== '') {
                $where[] = 'e.judul_event ILIKE :search';
                $params['search'] = '%' . addcslashes($search, '%_\\') . '%';
            }
            $whereSql = ' WHERE ' . implode(' AND ', $where);
            $count = $this->db->prepare('SELECT COUNT(*) FROM events e' . $whereSql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $totalPages = max(1, (int) ceil($total / $perPage));
            $page = min($page, $totalPages);
            $offset = ($page - 1) * $perPage;

            $sql = "SELECT e.*, " . EventMetricsHelper::seatCountSql() . " AS total_pendaftar
                FROM events e
                {$whereSql}
                ORDER BY e.created_at DESC, e.id DESC LIMIT {$perPage} OFFSET {$offset}";
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            $events = $stmt->fetchAll();

            ApiResponse::paginated('Daftar acara berhasil diambil.', $events, $page, $perPage, $total);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil data acara. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 3. Buat Draf Acara Baru (/event-owner/buat-acara)
     */
    public function createEventDraft(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;

        $judulEvent = trim($input['judul_event'] ?? $input['judulEvent'] ?? '');
        $deskripsi = trim($input['deskripsi'] ?? '');
        $kategori = trim($input['kategori'] ?? 'Seminar');
        $kuota = (int) ($input['kuota'] ?? 100);
        $tanggalMulai = $input['tanggal_mulai'] ?? $input['tanggalMulai'] ?? '';
        $tanggalSelesai = $input['tanggal_selesai'] ?? $input['tanggalSelesai'] ?? '';
        $namaTempat = trim($input['nama_tempat'] ?? $input['namaTempat'] ?? '');
        $kota = trim($input['kota'] ?? '');
        $bannerUrl = trim($input['banner_url'] ?? $input['bannerUrl'] ?? $input['posterUrl'] ?? '');
        try {
            $coordinates = SpatialHelper::parseCoordinates($input['latitude'] ?? '', $input['longitude'] ?? '');
        } catch (InvalidArgumentException $e) {
            ApiResponse::error($e->getMessage(), 'INVALID_COORDINATES', null, 422);
        }

        // Jika banner kosong, pilih banner default secara acak
        if ($bannerUrl === '') {
            $randomBanner = rand(1, 4);
            $bannerUrl = "default-" . $randomBanner;
        }

        if (!$judulEvent || !$tanggalMulai || !$tanggalSelesai || !$namaTempat || !$kota || $kuota < 1) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Informasi utama event wajib diisi dan kuota harus minimal 1.']);
            return;
        }

        try {
            $this->db->beginTransaction();
            AccountLifecycleHelper::lockActor($this->db,$this->ownerId,AuthHelper::ROLE_EVENT_OWNER);
            $hasLocation = SpatialHelper::hasLocationColumn($this->db);
            $stmt = $this->db->prepare("
                INSERT INTO events (
                    owner_id, judul_event, deskripsi, kategori, kuota, 
                    tanggal_mulai, tanggal_selesai, nama_tempat, kota, banner_url, status_verifikasi" . ($hasLocation ? ', location' : '') . "
                ) VALUES (
                    :owner_id, :judul_event, :deskripsi, :kategori, :kuota,
                    :tanggal_mulai, :tanggal_selesai, :nama_tempat, :kota, :banner_url, 'DRAF'" . ($hasLocation ? ', ' . SpatialHelper::pointSql() : '') . "
                ) RETURNING id
            ");

            $insertParams = [
                'owner_id' => $this->ownerId,
                'judul_event' => $judulEvent,
                'deskripsi' => $deskripsi,
                'kategori' => $kategori,
                'kuota' => $kuota,
                'tanggal_mulai' => $tanggalMulai,
                'tanggal_selesai' => $tanggalSelesai,
                'nama_tempat' => $namaTempat,
                'kota' => $kota,
                'banner_url' => $bannerUrl,
            ];
            if ($hasLocation) {
                $insertParams['has_location'] = $coordinates !== null ? 1 : 0;
                $insertParams['latitude'] = $coordinates['latitude'] ?? null;
                $insertParams['longitude'] = $coordinates['longitude'] ?? null;
            }
            $stmt->execute($insertParams);

            $newId = $stmt->fetchColumn();

            // Catat log draf
            $stmtLog = $this->db->prepare("
                INSERT INTO event_submission_logs (event_id, status, catatan) VALUES (:event_id, 'DRAF', 'Draf acara berhasil dibuat.')
            ");
            $stmtLog->execute(['event_id' => $newId]);
            $this->db->commit();

            http_response_code(201);
            echo json_encode([
                'success' => true,
                'message' => 'Draf acara berhasil disimpan.',
                'data' => ['id' => $newId]
            ]);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal menyimpan draf event. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 4. Sunting Informasi Acara (/event-owner/edit-informasi)
     */
    public function updateOwnerEvent(string $eventId): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'PUT' && $_SERVER['REQUEST_METHOD'] !== 'PATCH') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        if (!is_array($input)) {
            http_response_code(422);
            echo json_encode(['success'=>false,'message'=>'Data acara tidak valid.']);
            return;
        }
        $locationChanged = (bool) array_intersect(['nama_tempat','namaTempat','kota','latitude','longitude'],array_keys($input));
        if (array_key_exists('latitude',$input) || array_key_exists('longitude',$input)) {
            try { SpatialHelper::parseCoordinates($input['latitude'] ?? '',$input['longitude'] ?? ''); }
            catch (InvalidArgumentException $e) { ApiResponse::error($e->getMessage(),'INVALID_COORDINATES',null,422); }
        }

        try {
            $this->db->beginTransaction();

            $stmtCheck = $this->db->prepare("
                SELECT id, status_verifikasi, kuota
                FROM events
                WHERE id = :id AND owner_id = :owner_id AND deleted_at IS NULL
                FOR UPDATE
            ");
            $stmtCheck->execute(['id' => $eventId, 'owner_id' => $this->ownerId]);
            $event = $stmtCheck->fetch(PDO::FETCH_ASSOC);

            if (!$event) {
                $this->db->rollBack();
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Acara tidak ditemukan atau akses ditolak.']);
                return;
            }

            if (!in_array($event['status_verifikasi'], ['DRAF', 'DITOLAK'], true)) {
                $this->db->rollBack();
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'message' => 'Acara hanya dapat disunting saat berstatus DRAF atau DITOLAK. Tarik pengajuan terlebih dahulu.'
                ]);
                return;
            }

            AccountLifecycleHelper::lockActor($this->db,$this->ownerId,AuthHelper::ROLE_EVENT_OWNER);
            $newQuota = array_key_exists('kuota', $input) ? filter_var($input['kuota'], FILTER_VALIDATE_INT) : (int) $event['kuota'];
            if ($newQuota === false || $newQuota < 1) {
                $this->db->rollBack();
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Kuota acara harus berupa bilangan bulat minimal 1.']);
                return;
            }

            $stmtCount = $this->db->prepare("
                SELECT COUNT(*) FROM tickets
                WHERE event_id = :event_id AND status_tiket <> 'BATAL'
            ");
            $stmtCount->execute(['event_id' => $eventId]);
            $occupiedSeats = (int) $stmtCount->fetchColumn();

            if ($newQuota < $occupiedSeats) {
                $this->db->rollBack();
                http_response_code(409);
                echo json_encode([
                    'success' => false,
                    'message' => 'Kuota baru tidak boleh lebih kecil daripada jumlah tiket aktif atau reservasi yang sedang menahan kuota (' . $occupiedSeats . ').'
                ]);
                return;
            }

            $categoryQuotaStmt = $this->db->prepare("
                SELECT COALESCE(SUM(kuota), 0)
                FROM ticket_categories WHERE event_id = :event_id
            ");
            $categoryQuotaStmt->execute(['event_id' => $eventId]);
            $allocatedCategoryQuota = (int) $categoryQuotaStmt->fetchColumn();
            if ($newQuota < $allocatedCategoryQuota) {
                $this->db->rollBack();
                http_response_code(409);
                echo json_encode([
                    'success' => false,
                    'message' => 'Kuota baru tidak boleh lebih kecil daripada total alokasi kuota kategori (' . $allocatedCategoryQuota . ').'
                ]);
                return;
            }

            if ($locationChanged) {
                EventLocationHelper::updateDraft($this->db,$eventId,$this->ownerId,$input,$input['location_revision'] ?? null,false,true);
            }
            $stmt = $this->db->prepare("
                UPDATE events SET
                    judul_event = COALESCE(:judul_event, judul_event),
                    deskripsi = COALESCE(:deskripsi, deskripsi),
                    kategori = COALESCE(:kategori, kategori),
                    kuota = :kuota,
                    tanggal_mulai = COALESCE(:tanggal_mulai, tanggal_mulai),
                    tanggal_selesai = COALESCE(:tanggal_selesai, tanggal_selesai),
                    banner_url = COALESCE(:banner_url, banner_url),
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = :id AND owner_id = :owner_id
            ");
            $updateParams = [
                'judul_event' => $input['judul_event'] ?? $input['judulEvent'] ?? null,
                'deskripsi' => $input['deskripsi'] ?? null,
                'kategori' => $input['kategori'] ?? null,
                'kuota' => $newQuota,
                'tanggal_mulai' => $input['tanggal_mulai'] ?? $input['tanggalMulai'] ?? null,
                'tanggal_selesai' => $input['tanggal_selesai'] ?? $input['tanggalSelesai'] ?? null,
                'banner_url' => $input['banner_url'] ?? $input['bannerUrl'] ?? $input['posterUrl'] ?? null,
                'id' => $eventId,
                'owner_id' => $this->ownerId
            ];
            $stmt->execute($updateParams);
            $changedFields = array_values(array_intersect(
                ['judul_event', 'judulEvent', 'deskripsi', 'kategori', 'kuota', 'tanggal_mulai', 'tanggalMulai',
                 'tanggal_selesai', 'tanggalSelesai', 'nama_tempat', 'namaTempat', 'kota', 'banner_url', 'bannerUrl', 'posterUrl', 'latitude', 'longitude'],
                array_keys($input)
            ));
            EventAuditHelper::record($this->db, $eventId, $this->ownerId, 'event.update', 'event', $eventId, [
                'fields' => $changedFields,
                'kuota_baru' => $newQuota,
            ]);

            $this->db->commit();
            echo json_encode(['success' => true, 'message' => 'Detail draf acara berhasil diperbarui.']);
        } catch (DomainException $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            http_response_code(422);
            echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal memperbarui draf acara. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 5. Kelola Kategori Tiket (/event-owner/buat-acara/tiket & /tiket)
     */
    public function manageTicketCategory(string $eventId): void
    {
        if (!$this->assertOwnsEvent($eventId)) {
            return;
        }
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $namaKategori = trim($input['nama_kategori'] ?? $input['namaKategori'] ?? 'Umum');
        $harga = (float) ($input['harga'] ?? 0);
        $kuota = (int) ($input['kuota'] ?? 0);
        $mulaiJual = $input['mulai_jual'] ?? $input['mulaiJual'] ?? null;
        $berakhir = $input['berakhir'] ?? null;
        $wajibKtm = filter_var($input['wajib_ktm'] ?? $input['wajibKTM'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (!$namaKategori || $kuota <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Nama kategori dan kuota tiket wajib diisi dengan benar.']);
            return;
        }
        if ($harga < 0 || $harga > 99999999) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Harga tiket tidak valid (0 untuk tiket gratis).']);
            return;
        }

        $validDate = static function (?string $d): bool {
            return $d === null || $d === '' || (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false);
        };

        if (!$validDate($mulaiJual)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Format tanggal mulai jual tidak valid (YYYY-MM-DD).']);
            return;
        }
        if (!$validDate($berakhir)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Format tanggal berakhir jual tidak valid (YYYY-MM-DD).']);
            return;
        }
        if ($mulaiJual && $berakhir && $berakhir < $mulaiJual) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Tanggal berakhir jual harus setelah tanggal mulai.']);
            return;
        }

        require_once __DIR__ . '/../helpers/PaymentHelper.php';
        PaymentHelper::ensureSchema($this->db);

        try {
            $this->db->beginTransaction();

            // Serialize category quota allocation with event registrations.
            $eventStmt = $this->db->prepare("
                SELECT kuota FROM events
                WHERE id = :event_id AND owner_id = :owner_id AND deleted_at IS NULL
                FOR UPDATE
            ");
            $eventStmt->execute(['event_id' => $eventId, 'owner_id' => $this->ownerId]);
            $eventQuota = $eventStmt->fetchColumn();
            if ($eventQuota === false) {
                $this->db->rollBack();
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Acara tidak ditemukan atau akses ditolak.']);
                return;
            }

            AccountLifecycleHelper::lockActor($this->db,$this->ownerId,AuthHelper::ROLE_EVENT_OWNER);

            // Kategori tiket hanya boleh ditambah sebelum acara terbit.
            $statusStmt = $this->db->prepare('SELECT status_verifikasi FROM events WHERE id = :event_id');
            $statusStmt->execute(['event_id' => $eventId]);
            $currentStatus = EventStatus::normalize((string) $statusStmt->fetchColumn());
            if (in_array($currentStatus, [EventStatus::PUBLISHED, EventStatus::COMPLETED, EventStatus::CANCELLED], true)) {
                $this->db->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Kategori tiket tidak dapat ditambahkan setelah acara terbit.']);
                return;
            }

            $sumStmt = $this->db->prepare('SELECT COALESCE(SUM(kuota), 0) FROM ticket_categories WHERE event_id = :event_id');
            $sumStmt->execute(['event_id' => $eventId]);
            $allocatedQuota = (int) $sumStmt->fetchColumn();

            $capacityExpanded = false;
            if ($allocatedQuota + $kuota > (int) $eventQuota) {
                // Saat menunggu tinjauan / sudah disetujui (belum terbit), penyelenggara masih boleh
                // menambah kategori. Kapasitas acara otomatis menyesuaikan total alokasi kategori.
                if (in_array($currentStatus, [EventStatus::PENDING_REVIEW, EventStatus::APPROVED], true)) {
                    $newEventQuota = $allocatedQuota + $kuota;
                    $expand = $this->db->prepare(
                        'UPDATE events SET kuota = :kuota, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND owner_id = :owner_id'
                    );
                    $expand->execute(['kuota' => $newEventQuota, 'id' => $eventId, 'owner_id' => $this->ownerId]);
                    EventAuditHelper::record($this->db, $eventId, $this->ownerId, 'event.quota_expand', 'event', $eventId, [
                        'kuota_lama' => (int) $eventQuota,
                        'kuota_baru' => $newEventQuota,
                        'alasan' => 'Penambahan kategori tiket saat status ' . $currentStatus,
                    ]);
                    $capacityExpanded = true;
                } else {
                    $this->db->rollBack();
                    http_response_code(409);
                    echo json_encode([
                        'success' => false,
                        'message' => 'Total kuota seluruh kategori tidak boleh melebihi kuota acara. Sisa alokasi kategori: ' . max(0, (int) $eventQuota - $allocatedQuota) . '.'
                    ]);
                    return;
                }
            }

            // Jadwal penjualan kosong -> otomatis mengikuti jadwal kategori sebelumnya.
            if (($mulaiJual === null || $mulaiJual === '') && ($berakhir === null || $berakhir === '')) {
                $prevStmt = $this->db->prepare(
                    'SELECT mulai_dijual, berakhir_dijual FROM ticket_categories
                     WHERE event_id = :event_id AND (mulai_dijual IS NOT NULL OR berakhir_dijual IS NOT NULL)
                     ORDER BY created_at DESC LIMIT 1'
                );
                $prevStmt->execute(['event_id' => $eventId]);
                $prev = $prevStmt->fetch(PDO::FETCH_ASSOC);
                if ($prev) {
                    $mulaiJual = $prev['mulai_dijual'];
                    $berakhir = $prev['berakhir_dijual'];
                }
            }

            $stmt = $this->db->prepare("
                INSERT INTO ticket_categories
                    (event_id, nama_kategori, kuota, wajib_ktm, harga, mulai_dijual, berakhir_dijual)
                VALUES
                    (:event_id, :nama_kategori, :kuota, :wajib_ktm, :harga, :mulai_jual, :berakhir)
                RETURNING id
            ");
            $stmt->execute([
                'event_id' => $eventId,
                'nama_kategori' => $namaKategori,
                'kuota' => $kuota,
                'harga' => $harga,
                'wajib_ktm' => $wajibKtm ? 'true' : 'false',
                'mulai_jual' => ($mulaiJual === '' || $mulaiJual === null) ? null : $mulaiJual,
                'berakhir' => ($berakhir === '' || $berakhir === null) ? null : $berakhir,
            ]);
            $categoryId = (string) $stmt->fetchColumn();
            EventAuditHelper::record($this->db, $eventId, $this->ownerId, 'ticket_category.create', 'ticket_category', $categoryId, [
                'nama_kategori' => $namaKategori,
                'kuota' => $kuota,
                'harga' => number_format($harga, 2, '.', ''),
                'wajib_ktm' => $wajibKtm,
            ]);

            $this->db->commit();
            http_response_code(201);
            echo json_encode([
                'success' => true,
                'message' => $capacityExpanded
                    ? 'Kategori tiket berhasil ditambahkan. Kapasitas acara disesuaikan menjadi ' . ($allocatedQuota + $kuota) . ' kursi.'
                    : 'Kategori tiket berhasil ditambahkan.',
            ]);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal menambah kategori tiket. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 6. Kelola Rundown Acara & PIC Panitia (/event-owner/rundown)
     */
    public function manageRundown(string $eventId): void
    {
        if (!$this->assertOwnsEvent($eventId)) {
            return;
        }
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $waktuMulai = trim($input['waktu_mulai'] ?? $input['waktuMulai'] ?? '');
        $waktuSelesai = trim($input['waktu_selesai'] ?? $input['waktuSelesai'] ?? '');
        $judulSesi = trim($input['judul_sesi'] ?? $input['judulSesi'] ?? '');
        $committeeId = $input['committee_id'] ?? $input['pic_id'] ?? $input['committeeId'] ?? null;
        $pembicara = trim($input['pembicara'] ?? '');
        $keterangan = trim($input['keterangan'] ?? '');

        $normalizedStart = EventOperationsHelper::normalizeTime($waktuMulai);
        $normalizedEnd = EventOperationsHelper::normalizeTime($waktuSelesai);
        if ($normalizedStart === null || $normalizedEnd === null || !EventOperationsHelper::validTimeRange($normalizedStart, $normalizedEnd)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Waktu harus valid dalam format HH.MM dan waktu selesai harus setelah waktu mulai. Rentang kegiatan tidak boleh bertabrakan.']);
            return;
        }
        if (!EventOperationsHelper::validText($judulSesi, 255)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Judul kegiatan wajib diisi dan maksimal 255 karakter.']);
            return;
        }
        $waktuMulai = $normalizedStart;
        $waktuSelesai = $normalizedEnd;
        if (strlen($pembicara) > 255 || strlen($keterangan) > 1000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $pembicara . $keterangan)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Nama pembicara atau keterangan terlalu panjang/tidak valid.']);
            return;
        }

        $picNameSnapshot = null;
        if (!empty($committeeId)) {
            $stmtPic = $this->db->prepare("SELECT nama_panitia FROM committees WHERE id = :cid AND event_id = :eid");
            try {
                $stmtPic->execute(['cid' => $committeeId, 'eid' => $eventId]);
                $picNameSnapshot = $stmtPic->fetchColumn();
                $picValid = $picNameSnapshot !== false;
            } catch (PDOException $e) {
                $picValid = false;
            }
            if (!$picValid) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'PIC panitia tidak valid untuk acara ini.']);
                return;
            }
        }

        try {
            $this->db->beginTransaction();
            $lockEvent = $this->db->prepare('SELECT id FROM events WHERE id = :id AND owner_id = :owner AND deleted_at IS NULL FOR UPDATE');
            $lockEvent->execute(['id' => $eventId, 'owner' => $this->ownerId]);
            if (!$lockEvent->fetchColumn()) {
                $this->db->rollBack();
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Acara tidak ditemukan atau akses ditolak.']);
                return;
            }
            AccountLifecycleHelper::lockActor($this->db,$this->ownerId,AuthHelper::ROLE_EVENT_OWNER);
            $overlap = $this->db->prepare("SELECT 1 FROM rundowns
                WHERE event_id = :event_id AND waktu_mulai < :new_end AND waktu_selesai > :new_start LIMIT 1");
            $overlap->execute(['event_id' => $eventId, 'new_end' => $waktuSelesai, 'new_start' => $waktuMulai]);
            if ($overlap->fetchColumn()) {
                $this->db->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Jadwal bertabrakan dengan kegiatan lain pada acara ini.']);
                return;
            }
            $stmt = $this->db->prepare("
                INSERT INTO rundowns (event_id, committee_id, pic_nama_snapshot, waktu_mulai, waktu_selesai, judul_sesi, pembicara, keterangan)
                VALUES (:event_id, :committee_id, :pic_name, :waktu_mulai, :waktu_selesai, :judul_sesi, :pembicara, :keterangan)
                RETURNING id
            ");
            $stmt->execute([
                'event_id' => $eventId,
                'committee_id' => empty($committeeId) ? null : $committeeId,
                'pic_name' => $picNameSnapshot,
                'waktu_mulai' => $waktuMulai,
                'waktu_selesai' => $waktuSelesai,
                'judul_sesi' => $judulSesi,
                'pembicara' => $pembicara,
                'keterangan' => $keterangan
            ]);

            $rundownId = (string) $stmt->fetchColumn();
            EventAuditHelper::record($this->db, $eventId, $this->ownerId, 'rundown.create', 'rundown', $rundownId, [
                'judul_sesi' => $judulSesi, 'waktu_mulai' => $waktuMulai, 'waktu_selesai' => $waktuSelesai,
                'pic_nama' => $picNameSnapshot,
            ]);
            $this->db->commit();
            http_response_code(201);
            echo json_encode(['success' => true, 'message' => 'Sesi rundown berhasil ditambahkan.']);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            http_response_code(500);
            require_once __DIR__ . '/../helpers/AppLogger.php';
            AppLogger::error('event_rundown', 'create', $e, ['resource_id' => $eventId, 'actor_id' => $this->ownerId]);
            echo json_encode(['success' => false, 'message' => 'Gagal menambah rundown. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 6b. Edit kegiatan rundown (PATCH /api/owner/rundown-update/{rundownId}).
     * Boleh dilakukan juga setelah acara terbit agar PIC/jadwal bisa disesuaikan saat ada perubahan mendadak.
     */
    public function updateRundown(string $rundownId): void
    {
        $isUuid = (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $rundownId);
        $owned = false;
        if ($isUuid) {
            $find = $this->db->prepare('SELECT r.event_id FROM rundowns r JOIN events e ON e.id = r.event_id
                WHERE r.id = :id AND e.owner_id = :owner AND e.deleted_at IS NULL');
            $find->execute(['id' => $rundownId, 'owner' => $this->ownerId]);
            $owned = $find->fetchColumn();
        }
        if (!$owned) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Kegiatan rundown tidak ditemukan atau akses ditolak.']);
            return;
        }
        $eventId = (string) $owned;

        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $normalizedStart = EventOperationsHelper::normalizeTime(trim((string) ($input['waktu_mulai'] ?? '')));
        $normalizedEnd = EventOperationsHelper::normalizeTime(trim((string) ($input['waktu_selesai'] ?? '')));
        $judulSesi = trim((string) ($input['judul_sesi'] ?? ''));
        $committeeId = $input['committee_id'] ?? null;

        if ($normalizedStart === null || $normalizedEnd === null || !EventOperationsHelper::validTimeRange($normalizedStart, $normalizedEnd)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Waktu harus valid dalam format HH.MM dan waktu selesai harus setelah waktu mulai.']);
            return;
        }
        if (!EventOperationsHelper::validText($judulSesi, 255)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Judul kegiatan wajib diisi dan maksimal 255 karakter.']);
            return;
        }

        try {
            $this->db->beginTransaction();
            AccountLifecycleHelper::lockOwnedEvent($this->db, $eventId, $this->ownerId);

            $statusStmt = $this->db->prepare('SELECT status_verifikasi FROM events WHERE id = :id');
            $statusStmt->execute(['id' => $eventId]);
            $status = EventStatus::normalize((string) $statusStmt->fetchColumn());
            if (in_array($status, [EventStatus::COMPLETED, EventStatus::CANCELLED], true)) {
                $this->db->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Rundown tidak dapat diubah karena acara sudah selesai atau dibatalkan.']);
                return;
            }

            $picNameSnapshot = null;
            if (!empty($committeeId)) {
                $pic = $this->db->prepare('SELECT nama_panitia FROM committees WHERE id = :cid AND event_id = :eid');
                $pic->execute(['cid' => $committeeId, 'eid' => $eventId]);
                $picNameSnapshot = $pic->fetchColumn();
                if ($picNameSnapshot === false) {
                    $this->db->rollBack();
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'PIC panitia tidak valid untuk acara ini.']);
                    return;
                }
            }

            $overlap = $this->db->prepare('SELECT 1 FROM rundowns
                WHERE event_id = :event_id AND id <> :id AND waktu_mulai < :new_end AND waktu_selesai > :new_start LIMIT 1');
            $overlap->execute(['event_id' => $eventId, 'id' => $rundownId, 'new_end' => $normalizedEnd, 'new_start' => $normalizedStart]);
            if ($overlap->fetchColumn()) {
                $this->db->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Jadwal bertabrakan dengan kegiatan lain pada acara ini.']);
                return;
            }

            $before = $this->db->prepare('SELECT judul_sesi, waktu_mulai, waktu_selesai, pic_nama_snapshot FROM rundowns WHERE id = :id FOR UPDATE');
            $before->execute(['id' => $rundownId]);
            $old = $before->fetch(PDO::FETCH_ASSOC) ?: [];

            $this->db->prepare('UPDATE rundowns
                SET waktu_mulai = :mulai, waktu_selesai = :selesai, judul_sesi = :judul,
                    committee_id = :committee, pic_nama_snapshot = :pic, updated_at = CURRENT_TIMESTAMP
                WHERE id = :id AND event_id = :event_id')->execute([
                'mulai' => $normalizedStart, 'selesai' => $normalizedEnd, 'judul' => $judulSesi,
                'committee' => empty($committeeId) ? null : $committeeId,
                'pic' => $picNameSnapshot === null ? null : $picNameSnapshot,
                'id' => $rundownId, 'event_id' => $eventId,
            ]);
            EventAuditHelper::record($this->db, $eventId, $this->ownerId, 'rundown.update', 'rundown', $rundownId, [
                'sebelum' => $old,
                'sesudah' => [
                    'judul_sesi' => $judulSesi, 'waktu_mulai' => $normalizedStart,
                    'waktu_selesai' => $normalizedEnd, 'pic_nama' => $picNameSnapshot,
                ],
                'setelah_terbit' => $status === EventStatus::PUBLISHED,
            ]);
            $this->db->commit();
            echo json_encode(['success' => true, 'message' => 'Kegiatan rundown berhasil diperbarui.']);
        } catch (DomainException $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            http_response_code(500);
            AppLogger::error('event_rundown', 'update', $e, ['resource_id' => $rundownId, 'actor_id' => $this->ownerId]);
            echo json_encode(['success' => false, 'message' => 'Gagal memperbarui rundown. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 7. Kelola Panitia / Kepanitiaan (/event-owner/panitia)
     */
    public function managePanitia(string $eventId): void
    {
        if (!$this->assertOwnsEvent($eventId)) {
            return;
        }
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $namaPanitia = trim($input['nama_panitia'] ?? $input['namaPanitia'] ?? $input['nama'] ?? '');
        $posisiJabatan = trim($input['posisi_jabatan'] ?? $input['posisiJabatan'] ?? $input['peran'] ?? '');
        $divisi = trim($input['divisi'] ?? 'Inti');
        $kontak = trim($input['kontak'] ?? $input['noWhatsApp'] ?? '');
        $surel = trim($input['email'] ?? $input['surel'] ?? '');

        if (!EventOperationsHelper::validText($namaPanitia, 255)
            || !EventOperationsHelper::validText($posisiJabatan, 100)
            || !EventOperationsHelper::validText($divisi, 100)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Nama, posisi, dan divisi panitia wajib valid (maks. 255/100/100 karakter).']);
            return;
        }
        if ($surel !== '' && (strlen($surel) > 255 || !filter_var($surel, FILTER_VALIDATE_EMAIL))) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Alamat surel panitia tidak valid.']);
            return;
        }
        if (strlen($kontak) > 30 || preg_match('/[\x00-\x1F\x7F]/', $kontak)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Kontak panitia tidak valid.']);
            return;
        }

        try {
            $this->db->beginTransaction();
            AccountLifecycleHelper::lockOwnedEvent($this->db,$eventId,$this->ownerId);
            $accessToken = bin2hex(random_bytes(16));
            $stmt = $this->db->prepare("
                INSERT INTO committees (event_id, nama_panitia, posisi_jabatan, divisi, kontak, email, access_token)
                VALUES (:event_id, :nama_panitia, :posisi_jabatan, :divisi, :kontak, :surel, :access_token)
                RETURNING id
            ");
            $stmt->execute([
                'event_id' => $eventId, 'nama_panitia' => $namaPanitia, 'posisi_jabatan' => $posisiJabatan,
                'divisi' => $divisi, 'kontak' => $kontak, 'surel' => $surel, 'access_token' => $accessToken
            ]);
            $committeeId = (string) $stmt->fetchColumn();
            EventAuditHelper::record($this->db, $eventId, $this->ownerId, 'committee.create', 'committee', $committeeId,
                ['nama_panitia' => $namaPanitia, 'posisi_jabatan' => $posisiJabatan, 'divisi' => $divisi]);
            $this->db->commit();
            http_response_code(201);
            echo json_encode(['success' => true, 'message' => 'Anggota panitia berhasil ditambahkan.']);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal menambah panitia. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /** Anggota panitia milik acara Event Owner yang login, atau null. */
    private function findOwnedCommittee(string $committeeId): ?array
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $committeeId)) {
            return null;
        }
        $stmt = $this->db->prepare("
            SELECT c.id,c.event_id FROM committees c
            JOIN events e ON e.id = c.event_id
            WHERE c.id = :id AND e.owner_id = :owner_id AND e.deleted_at IS NULL
        ");
        $stmt->execute(['id' => $committeeId, 'owner_id' => $this->ownerId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Ubah data anggota panitia (PATCH /api/owner/committee-update/{id}).
     */
    public function updatePanitia(string $committeeId): void
    {
        if (!($ownedCommittee=$this->findOwnedCommittee($committeeId))) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Anggota panitia tidak ditemukan atau akses ditolak.']);
            return;
        }
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $nama = trim($input['nama_panitia'] ?? $input['nama'] ?? '');
        $posisi = trim($input['posisi_jabatan'] ?? $input['peran'] ?? '');
        $divisi = trim($input['divisi'] ?? 'Inti');
        $kontak = trim($input['kontak'] ?? '');
        $surel = trim($input['email'] ?? $input['surel'] ?? '');

        if (!EventOperationsHelper::validText($nama, 255)
            || !EventOperationsHelper::validText($posisi, 100)
            || !EventOperationsHelper::validText($divisi, 100)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Nama, posisi, dan divisi panitia wajib valid (maks. 255/100/100 karakter).']);
            return;
        }
        if ($surel !== '' && (strlen($surel) > 255 || !filter_var($surel, FILTER_VALIDATE_EMAIL))) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Alamat surel panitia tidak valid.']);
            return;
        }
        if (strlen($kontak) > 30 || preg_match('/[\x00-\x1F\x7F]/', $kontak)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Kontak panitia tidak valid.']);
            return;
        }

        try {
            $this->db->beginTransaction();
            AccountLifecycleHelper::lockOwnedEvent($this->db,(string)$ownedCommittee['event_id'],$this->ownerId);
            $this->db->prepare("
                UPDATE committees
                SET nama_panitia = :nama, posisi_jabatan = :posisi, divisi = :divisi,
                    kontak = :kontak, email = :surel, updated_at = CURRENT_TIMESTAMP
                WHERE id = :id AND event_id = :event_id
            ")->execute([
                'nama' => $nama, 'posisi' => $posisi, 'divisi' => $divisi !== '' ? $divisi : 'Inti',
                'kontak' => $kontak, 'surel' => $surel, 'id' => $committeeId, 'event_id' => $ownedCommittee['event_id'],
            ]);
            $eventStmt = $this->db->prepare('SELECT event_id FROM committees WHERE id = :id');
            $eventStmt->execute(['id' => $committeeId]);
            $eventId = (string) $eventStmt->fetchColumn();
            EventAuditHelper::record($this->db, $eventId, $this->ownerId, 'committee.update', 'committee', $committeeId,
                ['nama_panitia' => $nama, 'posisi_jabatan' => $posisi, 'divisi' => $divisi]);
            $this->db->commit();
            echo json_encode(['success' => true, 'message' => 'Data anggota panitia diperbarui.']);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal memperbarui anggota panitia. Silakan coba lagi.']);
        }
    }

    /**
     * Hapus anggota panitia (DELETE /api/owner/committee-delete/{id}).
     * PIC pada rundown otomatis dikosongkan (FK ON DELETE SET NULL).
     */
    public function deletePanitia(string $committeeId): void
    {
        if (!($ownedCommittee=$this->findOwnedCommittee($committeeId))) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Anggota panitia tidak ditemukan atau akses ditolak.']);
            return;
        }
        try {
            $this->db->beginTransaction();
            AccountLifecycleHelper::lockOwnedEvent($this->db,(string)$ownedCommittee['event_id'],$this->ownerId);
            $find = $this->db->prepare('SELECT event_id, nama_panitia, posisi_jabatan FROM committees WHERE id = :id AND event_id = :event FOR UPDATE');
            $find->execute(['id' => $committeeId,'event'=>$ownedCommittee['event_id']]);
            $member = $find->fetch(PDO::FETCH_ASSOC);
            if (!$member) { $this->db->rollBack(); http_response_code(404); echo json_encode(['success' => false, 'message' => 'Anggota panitia tidak ditemukan.']); return; }
            $this->db->prepare('DELETE FROM committees WHERE id = :id')->execute(['id' => $committeeId]);
            EventAuditHelper::record($this->db, (string) $member['event_id'], $this->ownerId, 'committee.delete', 'committee', $committeeId,
                ['nama_panitia' => $member['nama_panitia'], 'posisi_jabatan' => $member['posisi_jabatan']]);
            $this->db->commit();
            echo json_encode(['success' => true, 'message' => 'Anggota panitia dihapus.']);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal menghapus anggota panitia. Silakan coba lagi.']);
        }
    }

    /**
     * Hapus acara berstatus DRAF (DELETE /api/owner/delete-event/{id}).
     * Soft delete: pertahankan data turunan dan audit historis.
     */
    public function deleteEventDraft(string $eventId): void
    {
        if (!$this->assertOwnsEvent($eventId)) {
            return;
        }
        try {
            $this->db->beginTransaction();
            AccountLifecycleHelper::lockOwnedEvent($this->db,$eventId,$this->ownerId);
            $stmt = $this->db->prepare("
                UPDATE events SET deleted_at=clock_timestamp(),updated_at=clock_timestamp()
                WHERE id = :id AND owner_id = :owner_id AND status_verifikasi = 'DRAF' AND deleted_at IS NULL
            ");
            $stmt->execute(['id' => $eventId, 'owner_id' => $this->ownerId]);
            if ($stmt->rowCount() === 0) {
                $this->db->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Hanya acara berstatus Draf yang dapat dihapus.']);
                return;
            }
            EventAuditHelper::record($this->db,$eventId,$this->ownerId,'event.soft_delete','event',$eventId,[]);
            $this->db->commit();
            echo json_encode(['success' => true, 'message' => 'Draf acara dihapus.']);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            http_response_code(409);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Acara tidak dapat dihapus karena masih memiliki data terkait.']);
        }
    }

    /**
     * 8. Kelola RAB / Anggaran Biaya (/event-owner/rab)
     */
    public function manageRabItem(string $eventId): void
    {
        if (!$this->assertOwnsEvent($eventId)) {
            return;
        }
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $kategori = trim((string) ($input['kategori'] ?? ''));
        $rencana = EventOperationsHelper::amount($input['rencana'] ?? $input['estimasiBiaya'] ?? 0);
        $realisasi = EventOperationsHelper::amount($input['realisasi'] ?? 0);

        if (!EventOperationsHelper::validText($kategori, 100)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Kategori RAB wajib diisi dan maksimal 100 karakter.']);
            return;
        }
        if ($rencana === null || $realisasi === null) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Nominal rencana dan realisasi harus berupa angka non-negatif dengan maksimal 2 desimal dan 10 digit sebelum koma.']);
            return;
        }

        try {
            $this->db->beginTransaction();
            AccountLifecycleHelper::lockOwnedEvent($this->db,$eventId,$this->ownerId);
            $stmt = $this->db->prepare("
                INSERT INTO rab_details (event_id, kategori, rencana, realisasi)
                VALUES (:event_id, :kategori, :rencana, :realisasi)
                RETURNING id
            ");
            $stmt->execute([
                'event_id' => $eventId,
                'kategori' => $kategori,
                'rencana' => $rencana,
                'realisasi' => $realisasi
            ]);
            $rabId = (string) $stmt->fetchColumn();
            EventAuditHelper::record($this->db, $eventId, $this->ownerId, 'rab.create', 'rab_detail', $rabId,
                ['kategori' => $kategori, 'rencana' => $rencana, 'realisasi' => $realisasi]);
            $this->db->commit();

            http_response_code(201);
            echo json_encode(['success' => true, 'message' => 'Item RAB berhasil ditambahkan.']);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal menambah item RAB. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 9. Daftar Peserta Event (/event-owner/peserta)
     */
    public function getEventParticipants(string $eventId): void
    {
        try {
            $stmtCheck = $this->db->prepare("SELECT id FROM events WHERE id = :event_id AND owner_id = :owner_id AND deleted_at IS NULL");
            $stmtCheck->execute(['event_id' => $eventId, 'owner_id' => $this->ownerId]);
            if (!$stmtCheck->fetch()) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Acara tidak ditemukan atau akses ditolak.']);
                return;
            }

            $page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
            $perPage = max(1, min(100, (int) ($_GET['per_page'] ?? 25)));
            $count = $this->db->prepare("SELECT COUNT(*) FROM tickets WHERE event_id = :event_id");
            $count->execute(['event_id' => $eventId]);
            $total = (int) $count->fetchColumn();
            $totalPages = max(1, (int) ceil($total / $perPage));
            $page = min($page, $totalPages);
            $offset = ($page - 1) * $perPage;

            // Only operationally relevant participant data; no WhatsApp/institution fields.
            $stmt = $this->db->prepare("SELECT t.id AS ticket_id, t.kode_tiket, t.jenis_tiket, t.status_tiket,
                    t.status_kehadiran, t.waktu_daftar, u.nama, u.email,
                    p.status AS status_pembayaran, ci.checked_in_at
                FROM tickets t JOIN users u ON t.user_id = u.id
                LEFT JOIN payments p ON p.ticket_id = t.id
                LEFT JOIN ticket_checkin_logs ci ON ci.ticket_id = t.id
                WHERE t.event_id = :event_id
                ORDER BY t.waktu_daftar DESC, t.id DESC LIMIT {$perPage} OFFSET {$offset}");
            $stmt->execute(['event_id' => $eventId]);
            ApiResponse::paginated('Daftar peserta berhasil diambil.', $stmt->fetchAll(), $page, $perPage, $total);
        } catch (PDOException $e) {
            require_once __DIR__ . '/../helpers/AppLogger.php';
            AppLogger::error('event_participants', 'list', $e, ['resource_id' => $eventId, 'actor_id' => $this->ownerId]);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil daftar peserta. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 10. Batalkan Tiket Peserta Tertentu
     */
    public function cancelParticipantTicket(string $ticketId): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'PATCH') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        try {
            $this->db->beginTransaction();

            // Initial ownership lookup without a row lock.
            $stmtCheck = $this->db->prepare("
                SELECT e.id FROM tickets t
                JOIN events e ON t.event_id = e.id
                WHERE t.id = :ticket_id AND e.owner_id = :owner_id AND e.deleted_at IS NULL AND t.deleted_at IS NULL FOR UPDATE OF e
            ");
            $stmtCheck->execute(['ticket_id' => $ticketId, 'owner_id' => $this->ownerId]);
            if (!$stmtCheck->fetchColumn()) {
                $this->db->rollBack();
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Tiket tidak ditemukan atau akses ditolak.']);
                return;
            }

            AccountLifecycleHelper::lockActor($this->db,$this->ownerId,AuthHelper::ROLE_EVENT_OWNER);
            // Lock payment before ticket, matching PaymentHelper's lock order.
            $paymentStmt = $this->db->prepare("
                SELECT id
                FROM payments
                WHERE ticket_id = :ticket_id AND status = 'MENUNGGU'
                FOR UPDATE
            ");
            $paymentStmt->execute(['ticket_id' => $ticketId]);
            $pendingPaymentId = $paymentStmt->fetchColumn();

            $ticketLock = $this->db->prepare("
                SELECT t.status_tiket
                FROM tickets t
                JOIN events e ON e.id = t.event_id
                WHERE t.id = :ticket_id AND e.owner_id = :owner_id
                FOR UPDATE OF t
            ");
            $ticketLock->execute(['ticket_id' => $ticketId, 'owner_id' => $this->ownerId]);
            $ticketStatus = $ticketLock->fetchColumn();

            if ($ticketStatus === false) {
                $this->db->rollBack();
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Tiket tidak ditemukan atau akses ditolak.']);
                return;
            }
            if ($ticketStatus === 'SUDAH_PAKAI') {
                $this->db->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Tiket yang sudah digunakan tidak dapat dibatalkan.']);
                return;
            }
            if ($ticketStatus === 'BATAL') {
                $this->db->commit();
                echo json_encode(['success' => true, 'message' => 'Tiket sudah dibatalkan sebelumnya.']);
                return;
            }

            if ($pendingPaymentId) {
                $this->db->prepare("
                    UPDATE payments
                    SET status = CASE WHEN batas_waktu <= clock_timestamp()::timestamp THEN 'KEDALUWARSA' ELSE 'DIBATALKAN' END,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id AND status = 'MENUNGGU'
                ")->execute(['id' => $pendingPaymentId]);
            }

            $this->db->prepare("
                UPDATE tickets
                SET status_tiket = 'BATAL', updated_at = CURRENT_TIMESTAMP
                WHERE id = :id AND status_tiket IN ('AKTIF', 'MENUNGGU_PEMBAYARAN')
            ")->execute(['id' => $ticketId]);

            $this->db->commit();
            echo json_encode(['success' => true, 'message' => 'Tiket peserta berhasil dibatalkan.']);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal membatalkan tiket. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 11. Pengajuan Acara ke Admin (/event-owner/pengajuan)
     */
    public function submitEventForReview(string $eventId): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'PATCH') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        try {
            require_once __DIR__ . '/../helpers/EventHelper.php';
            $this->db->beginTransaction();
            $eventStmt = $this->db->prepare('SELECT * FROM events WHERE id = :id AND owner_id = :owner AND deleted_at IS NULL FOR UPDATE');
            $eventStmt->execute(['id' => $eventId, 'owner' => $this->ownerId]);
            $event = $eventStmt->fetch(PDO::FETCH_ASSOC);
            if (!$event) {
                throw new EventWorkflowException('NOT_FOUND', 'Acara tidak ditemukan.', 404);
            }
            $review = EventHelper::review($this->db, $event);
            if (!$review['ready']) {
                throw new EventWorkflowException(
                    'INCOMPLETE_EVENT',
                    'Lengkapi informasi acara, minimal satu kategori tiket, dan rundown sebelum mengajukan.',
                    422
                );
            }

            EventWorkflowHelper::transition(
                $this->db, $eventId, $this->ownerId, AuthHelper::ROLE_EVENT_OWNER, 'MENUNGGU_TINJAUAN'
            );
            $this->db->commit();
            echo json_encode(['success' => true, 'message' => 'Acara berhasil diajukan kepada Admin untuk ditinjau.']);
        } catch (EventWorkflowException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            http_response_code($e->httpStatus);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal mengajukan acara. Terjadi kesalahan pada server.']);
        }
    }

    /**
     * 12. Tarik Pengajuan Acara Kembali ke Draf
     */
    public function withdrawEventSubmission(string $eventId): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'PATCH') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        try {
            EventWorkflowHelper::transition(
                $this->db, $eventId, $this->ownerId, AuthHelper::ROLE_EVENT_OWNER, 'DRAF'
            );
            echo json_encode(['success' => true, 'message' => 'Pengajuan acara berhasil ditarik kembali ke draf.']);
        } catch (EventWorkflowException $e) {
            http_response_code($e->httpStatus);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal menarik pengajuan. Terjadi kesalahan pada server.']);
        }
    }

    /**
     * 13. Publikasi Acara Resmi (/event-owner/pengaturan-acara)
     */
    public function publishEvent(string $eventId): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'PATCH') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        try {
            $check = $this->db->prepare('SELECT status_verifikasi FROM events WHERE id = :id AND owner_id = :owner AND deleted_at IS NULL');
            $check->execute(['id' => $eventId, 'owner' => $this->ownerId]);
            $status = $check->fetchColumn();
            if ($status === false) {
                throw new EventWorkflowException('NOT_FOUND', 'Acara tidak ditemukan.', 404);
            }
            if ($status === 'TERBIT') {
                echo json_encode(['success' => true, 'message' => 'Acara sudah dalam status terbit.']);
                return;
            }

            EventWorkflowHelper::transition(
                $this->db, $eventId, $this->ownerId, AuthHelper::ROLE_EVENT_OWNER, 'TERBIT'
            );
            echo json_encode(['success' => true, 'message' => 'Acara berhasil dipublikasikan.']);
        } catch (EventWorkflowException $e) {
            http_response_code($e->httpStatus);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal mempublikasikan acara. Terjadi kesalahan pada server.']);
        }
    }

    /**
     * 14. Pembatalan Acara Oleh Owner (/event-owner/dialog-publikasi)
     */
    public function cancelEventByOwner(string $eventId): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'PATCH') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        $reason = trim((string) ($input['alasan_pembatalan'] ?? $input['alasanPembatalan'] ?? ''));

        try {
            EventWorkflowHelper::cancel($this->db, $eventId, $this->ownerId, $reason);
            echo json_encode([
                'success' => true,
                'message' => 'Acara berhasil dibatalkan. Tiket aktif dan reservasi menunggu pembayaran ikut dibatalkan.'
            ]);
        } catch (EventWorkflowException $e) {
            http_response_code($e->httpStatus);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal membatalkan acara. Terjadi kesalahan pada server.']);
        }
    }

    /**
     * 15. Tab Ringkasan Detail Acara (/event-owner/ringkasan)
     */
    public function getEventSummaryDetail(string $eventId): void
    {
        try {
            $stmtCheck = $this->db->prepare("SELECT * FROM events WHERE id = :id AND owner_id = :owner_id AND deleted_at IS NULL");
            $stmtCheck->execute(['id' => $eventId, 'owner_id' => $this->ownerId]);
            $event = $stmtCheck->fetch();

            if (!$event) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Acara tidak ditemukan atau akses ditolak.']);
                return;
            }

            $metrics=EventMetricsHelper::eventSummary($this->db,$eventId);
            $totalPendaftar=(int)$metrics['pendaftar'];
            $totalHadir=(int)$metrics['hadir'];

            // Total Estimasi RAB
            $stmtRab = $this->db->prepare("SELECT SUM(rencana) as total_rencana, SUM(realisasi) as total_realisasi FROM rab_details WHERE event_id = :event_id");
            $stmtRab->execute(['event_id' => $eventId]);
            $rabSummary = $stmtRab->fetch();

            $stmtTickets = $this->db->prepare("SELECT * FROM ticket_categories WHERE event_id = :event_id");
            $stmtTickets->execute(['event_id' => $eventId]);
            $kategoriTiket = $stmtTickets->fetchAll();

            echo json_encode([
                'success' => true,
                'message' => 'Ringkasan detail acara berhasil diambil.',
                'data' => [
                    'event' => $event,
                    'statistik' => [
                        'total_pendaftar' => $totalPendaftar,
                        'total_hadir' => $totalHadir,
                        'persentase_kehadiran' => $totalPendaftar > 0 ? round(($totalHadir / $totalPendaftar) * 100, 1) . '%' : '0%',
                        'total_estimasi_rab' => (float) ($rabSummary['total_rencana'] ?? 0),
                        'sisa_kuota' => EventMetricsHelper::quotaRemaining((int)$event['kuota'],$totalPendaftar)
                    ],
                    'kategori_tiket' => $kategoriTiket
                ]
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil ringkasan acara. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 16. Tab Tiket Acara (/event-owner/tiket)
     */
    public function getEventTickets(string $eventId): void
    {
        if (!$this->assertOwnsEvent($eventId)) {
            return;
        }
        try {
            $stmt = $this->db->prepare("SELECT * FROM ticket_categories WHERE event_id = :event_id");
            $stmt->execute(['event_id' => $eventId]);
            echo json_encode(['success' => true, 'message' => 'Daftar kategori tiket berhasil diambil.', 'data' => $stmt->fetchAll()]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil tiket. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 17. Tab Rundown Acara (/event-owner/rundown)
     */
    public function getEventRundowns(string $eventId): void
    {
        if (!$this->assertOwnsEvent($eventId)) {
            return;
        }
        try {
            $stmt = $this->db->prepare("
                SELECT r.*, COALESCE(c.nama_panitia, r.pic_nama_snapshot) AS pic_nama 
                FROM rundowns r 
                LEFT JOIN committees c ON r.committee_id = c.id 
                WHERE r.event_id = :event_id 
                ORDER BY r.waktu_mulai ASC
            ");
            $stmt->execute(['event_id' => $eventId]);
            echo json_encode(['success' => true, 'message' => 'Daftar rundown berhasil diambil.', 'data' => $stmt->fetchAll()]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil rundown. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 18. Tab RAB Anggaran Acara (/event-owner/rab)
     */
    public function getEventRab(string $eventId): void
    {
        if (!$this->assertOwnsEvent($eventId)) {
            return;
        }
        try {
            $stmt = $this->db->prepare("SELECT * FROM rab_details WHERE event_id = :event_id");
            $stmt->execute(['event_id' => $eventId]);
            $rab = $stmt->fetchAll();

            $totalRencana = 0;
            $totalRealisasi = 0;
            foreach ($rab as $item) {
                $totalRencana += (float) $item['rencana'];
                $totalRealisasi += (float) $item['realisasi'];
            }

            echo json_encode([
                'success' => true,
                'message' => 'Rencana Anggaran Biaya berhasil diambil.',
                'data' => [
                    'items' => $rab,
                    'total_rencana' => $totalRencana,
                    'total_realisasi' => $totalRealisasi,
                    'sisa_anggaran' => $totalRencana - $totalRealisasi
                ]
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil RAB. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 19. Tab Panitia Acara (/event-owner/panitia)
     */
    public function getEventCommittees(string $eventId): void
    {
        if (!$this->assertOwnsEvent($eventId)) {
            return;
        }
        try {
            $stmt = $this->db->prepare("SELECT * FROM committees WHERE event_id = :event_id");
            $stmt->execute(['event_id' => $eventId]);
            echo json_encode(['success' => true, 'message' => 'Daftar panitia berhasil diambil.', 'data' => $stmt->fetchAll()]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil panitia. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 20. Tab Riwayat Log Pengajuan Acara (/event-owner/pengajuan)
     */
    public function getEventSubmissionLogs(string $eventId): void
    {
        if (!$this->assertOwnsEvent($eventId)) {
            return;
        }
        try {
            $stmt = $this->db->prepare("SELECT * FROM event_submission_logs WHERE event_id = :event_id ORDER BY created_at DESC");
            $stmt->execute(['event_id' => $eventId]);
            echo json_encode(['success' => true, 'message' => 'Riwayat pengajuan berhasil diambil.', 'data' => $stmt->fetchAll()]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil riwayat pengajuan. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 21. Tab Analitik Acara (/event-owner/analitik)
     */
    public function getEventAnalytics(string $eventId): void
    {
        try {
            $stmtCheck = $this->db->prepare("SELECT * FROM events WHERE id = :id AND owner_id = :owner_id AND deleted_at IS NULL");
            $stmtCheck->execute(['id' => $eventId, 'owner_id' => $this->ownerId]);
            $event = $stmtCheck->fetch();

            if (!$event) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Acara tidak ditemukan atau akses ditolak.']);
                return;
            }

            $metrics=EventMetricsHelper::eventSummary($this->db,$eventId);
            $totalPendaftar=(int)$metrics['pendaftar'];
            $totalHadir=(int)$metrics['hadir'];
            $stmtRab=$this->db->prepare('SELECT COALESCE(SUM(rencana),0) AS total_rencana, COALESCE(SUM(realisasi),0) AS total_realisasi FROM rab_details WHERE event_id=:id');
            $stmtRab->execute(['id'=>$eventId]); $rabSummary=$stmtRab->fetch() ?: [];
            $statistikTiket=array_map(static fn(array $row): array => [
                'nama_kategori'=>$row['nama_kategori'],'kuota'=>$row['kuota'],'jumlah_terdaftar'=>$row['terjual'],
            ],EventMetricsHelper::categories($this->db,$eventId));

            echo json_encode([
                'success' => true,
                'message' => 'Data analitik acara berhasil diambil.',
                'data' => [
                    'event_id' => $eventId,
                    'judul_event' => $event['judul_event'],
                    'kuota_total' => (int) $event['kuota'],
                    'total_pendaftar' => $totalPendaftar,
                    'total_hadir' => $totalHadir,
                    'persentase_kehadiran' => $totalPendaftar > 0 ? round(($totalHadir / $totalPendaftar) * 100, 1) . '%' : '0%',
                    'sisa_kuota' => EventMetricsHelper::quotaRemaining((int)$event['kuota'],$totalPendaftar),
                    'anggaran_rab' => [
                        'total_rencana' => (float) ($rabSummary['total_rencana'] ?? 0),
                        'total_realisasi' => (float) ($rabSummary['total_realisasi'] ?? 0)
                    ],
                    'statistik_kategori_tiket' => $statistikTiket
                ]
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil data analitik. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }
}