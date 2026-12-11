<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../helpers/AuthHelper.php';
require_once __DIR__ . '/../helpers/PaymentHelper.php';
require_once __DIR__ . '/../domain/statuses/EventStatus.php';

/**
 * Controller Modul User & Manajemen Pengguna (Tixora)
 * Mengelola eksplorasi event, pendaftaran tiket, profil akun saya, ganti kata sandi, dan daftar pengguna.
 */
class UserController
{
    /** Status acara yang tampil & bisa didaftar publik (disamakan dengan halaman web). */
    private const OPEN_STATUSES = [EventStatus::PUBLISHED];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getInstance()->getConnection();
    }

    /**
     * 1. Mengambil daftar event
     * Mengambil daftar event publik yang berstatus TERBIT / PUBLISHED
     * Mengoperasikan parameter Query: search, kategori, sortBy
     */
    public function getActiveEvents(): void
    {
        try {
            $search = trim((string) ($_GET['search'] ?? ''));
            $kategori = trim((string) ($_GET['kategori'] ?? ''));
            $sortBy = (string) ($_GET['sortBy'] ?? 'terbaru');
            $page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
            $perPage = max(1, min(100, (int) ($_GET['per_page'] ?? 24)));
            $where = ["e.status_verifikasi = 'TERBIT' AND e.deleted_at IS NULL"];
            $params = [];
            if ($kategori !== '' && strtolower($kategori) !== 'semua') {
                $where[] = 'e.kategori ILIKE :kategori';
                $params['kategori'] = $kategori;
            }
            if ($search !== '') {
                $where[] = '(e.judul_event ILIKE :search_title OR e.deskripsi ILIKE :search_description OR e.nama_tempat ILIKE :search_place OR e.kota ILIKE :search_city)';
                $pattern = '%' . addcslashes($search, '%_\\') . '%';
                $params['search_title'] = $pattern; $params['search_description'] = $pattern;
                $params['search_place'] = $pattern; $params['search_city'] = $pattern;
            }
            $whereSql = ' WHERE ' . implode(' AND ', $where);
            $count = $this->db->prepare('SELECT COUNT(*) FROM events e' . $whereSql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $totalPages = max(1, (int) ceil($total / $perPage));
            $page = min($page, $totalPages);
            $offset = ($page - 1) * $perPage;
            $order = $sortBy === 'terdekat' ? 'e.tanggal_mulai ASC, e.id ASC' : 'e.created_at DESC, e.id DESC';

            $sql = "SELECT e.*, u.nama AS owner_nama, COALESCE(tc.total_pendaftar, 0) AS total_pendaftar
                FROM events e JOIN users u ON e.owner_id = u.id
                LEFT JOIN (SELECT t.event_id, COUNT(*) AS total_pendaftar FROM tickets t JOIN events ev ON ev.id=t.event_id LEFT JOIN payments p ON p.ticket_id=t.id
                   WHERE " . PaymentHelper::OCCUPIED_SQL . " GROUP BY t.event_id) tc ON tc.event_id = e.id
                {$whereSql} ORDER BY {$order} LIMIT {$perPage} OFFSET {$offset}";
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            $events = $stmt->fetchAll();
            foreach ($events as &$event) {
                $event['sisa_kuota'] = max(0, (int) $event['kuota'] - (int) $event['total_pendaftar']);
            }
            unset($event);
            ApiResponse::paginated('Daftar event berhasil diambil.', $events, $page, $perPage, $total);
        } catch (PDOException $e) {
            require_once __DIR__ . '/../helpers/AppLogger.php';
            AppLogger::error('public_events', 'list', $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal mengambil data event. Terjadi kesalahan pada server.']);
        }
    }

    /**
     * Mengambil detail event publik berdasarkan ID-nya
     */
    public function getEventById(string $eventId): void
    {
        try {
            // Ambil detail event yang statusnya TERBIT / PUBLISHED
            $stmt = $this->db->prepare("
                SELECT e.*, u.nama as owner_nama, u.email as owner_email 
                FROM events e
                JOIN users u ON e.owner_id = u.id
                WHERE e.id = :id AND e.status_verifikasi = 'TERBIT' AND e.deleted_at IS NULL
            ");
            $stmt->execute(['id' => $eventId]);
            $event = $stmt->fetch();

            if (!$event) {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'message' => 'Event tidak ditemukan atau belum dipublikasikan.'
                ]);
                return;
            }

            // Ambil kategori tiket
            $stmtTickets = $this->db->prepare("
                SELECT id, nama_kategori, kuota, wajib_ktm, harga 
                FROM ticket_categories 
                WHERE event_id = :event_id
            ");
            $stmtTickets->execute(['event_id' => $eventId]);
            $kategoriTiket = $stmtTickets->fetchAll();

            // Ambil rundown acara
            $stmtRundown = $this->db->prepare("
                SELECT id, waktu_mulai, waktu_selesai, judul_sesi, pembicara, keterangan 
                FROM rundowns 
                WHERE event_id = :event_id 
                ORDER BY waktu_mulai ASC
            ");
            $stmtRundown->execute(['event_id' => $eventId]);
            $rundowns = $stmtRundown->fetchAll();

            // Hitung sisa kuota total
            $stmtCount = $this->db->prepare("
                SELECT COUNT(*) FROM tickets t JOIN events ev ON ev.id=t.event_id LEFT JOIN payments p ON p.ticket_id=t.id
                WHERE t.event_id=:event_id AND " . PaymentHelper::OCCUPIED_SQL . "
            ");
            $stmtCount->execute(['event_id' => $eventId]);
            $totalTerdaftar = (int) $stmtCount->fetchColumn();

            $event['sisa_kuota'] = max(0, (int) $event['kuota'] - $totalTerdaftar);
            $event['kategori_tiket'] = $kategoriTiket;
            $event['rundowns'] = $rundowns;

            echo json_encode([
                'success' => true,
                'message' => 'Detail event berhasil diambil.',
                'data' => $event
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode([
                'success' => false,
                'message' => 'Gagal mengambil detail event. Terjadi kesalahan pada server.'
            ]);
        }
    }

    /**
     * 2. Pendaftaran event / reservasi TIKET GRATIS (Create transaksi/pendaftaran)
     * Dilengkapi pencegahan race condition menggunakan Transaction & Row Locking (FOR UPDATE).
     * Tiket berbayar wajib lewat halaman /pendaftaran -> /pembayaran.
     *
     * Body JSON: event_id (wajib), ticket_category_id (wajib jika acara punya kategori),
     *            no_whatsapp, institusi (opsional)
     */
    public function registerEvent(): void
    {
        AuthHelper::initSession();
        AuthHelper::checkRole(AuthHelper::ROLE_USER); // Hanya role USER yang dapat mendaftar

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        $userId = $_SESSION['user']['id'];
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $eventId = (string) ($input['event_id'] ?? '');
        $categoryId = (string) ($input['ticket_category_id'] ?? '');
        $noWhatsApp = trim($input['no_whatsapp'] ?? '');
        $institusi = trim($input['institusi'] ?? '');

        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
        if ($eventId === '' || !preg_match($uuid, $eventId)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'ID Event wajib diisi dengan benar.']);
            return;
        }
        if ($categoryId !== '' && !preg_match($uuid, $categoryId)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'ID kategori tiket tidak valid.']);
            return;
        }

        require_once __DIR__ . '/../helpers/PaymentHelper.php';
        require_once __DIR__ . '/../helpers/EventHelper.php';

        try {
            EventHelper::ensureSchema($this->db);

            $this->db->beginTransaction();

            // 1. Kunci baris event untuk mencegah race condition (kuota penuh bersamaan)
            $stmtEvent = $this->db->prepare("
                SELECT id, kuota, status_verifikasi, tanggal_mulai, tanggal_selesai
                FROM events
                WHERE id = :event_id AND deleted_at IS NULL FOR UPDATE
            ");
            $stmtEvent->execute(['event_id' => $eventId]);
            $event = $stmtEvent->fetch();
            require_once __DIR__ . '/../helpers/AccountLifecycleHelper.php';
            AccountLifecycleHelper::lockActor($this->db,(string)$userId,AuthHelper::ROLE_USER,true);
            if ($event) {
                $clock=$this->db->prepare('SELECT CASE WHEN tanggal_mulai<=clock_timestamp()::timestamp OR tanggal_selesai<=clock_timestamp()::timestamp THEN 1 ELSE 0 END FROM events WHERE id=:id');
                $clock->execute(['id'=>$eventId]);
                $event['pendaftaran_ditutup']=(int)$clock->fetchColumn();
            }


            if (!$event || !in_array($event['status_verifikasi'], self::OPEN_STATUSES, true)) {
                throw new DomainException('Event tidak ditemukan atau belum disetujui/terbit oleh Admin.');
            }
            if ($event['pendaftaran_ditutup']) {
                throw new DomainException('Pendaftaran untuk acara ini sudah ditutup karena acara telah dimulai atau berakhir.');
            }

            PaymentHelper::expireEventLocked($this->db,$eventId);

            // 2. Kuota total event (semua tiket selain BATAL, termasuk yang sudah check-in)
            $stmtCount = $this->db->prepare("SELECT COUNT(*) FROM tickets WHERE event_id = :event_id AND status_tiket != 'BATAL'");
            $stmtCount->execute(['event_id' => $eventId]);
            if ((int) $stmtCount->fetchColumn() >= (int) $event['kuota']) {
                throw new DomainException('Mohon maaf, kuota pendaftaran untuk event ini sudah penuh!');
            }

            // 3. Satu peserta = satu tiket per event (AKTIF, MENUNGGU_PEMBAYARAN, atau SUDAH_PAKAI)
            $stmtDup = $this->db->prepare("
                SELECT 1 FROM tickets
                WHERE event_id = :event_id AND user_id = :user_id
                  AND status_tiket IN ('AKTIF', 'MENUNGGU_PEMBAYARAN', 'SUDAH_PAKAI')
            ");
            $stmtDup->execute(['event_id' => $eventId, 'user_id' => $userId]);
            if ($stmtDup->fetchColumn()) {
                throw new DomainException('Anda sudah terdaftar dalam event ini.');
            }

            // 4. Kategori tiket: wajib dipilih bila acara punya kategori; kuota & harga dibaca dari DB
            $stmtCats = $this->db->prepare("SELECT COUNT(*) FROM ticket_categories WHERE event_id = :event_id");
            $stmtCats->execute(['event_id' => $eventId]);
            $punyaKategori = (int) $stmtCats->fetchColumn() > 0;

            $jenisTiket = 'Umum';
            $ticketCatId = null;

            if ($punyaKategori) {
                if ($categoryId === '') {
                    throw new DomainException('Pilih kategori tiket terlebih dahulu (ticket_category_id).');
                }
                $stmtCat = $this->db->prepare("
                    SELECT id, nama_kategori, kuota, harga, mulai_dijual, berakhir_dijual
                    FROM ticket_categories
                    WHERE id = :id AND event_id = :event_id FOR UPDATE
                ");
                $stmtCat->execute(['id' => $categoryId, 'event_id' => $eventId]);
                $cat = $stmtCat->fetch();
                if (!$cat) {
                    throw new DomainException('Kategori tiket tidak ditemukan untuk acara ini.');
                }
                if ((float) $cat['harga'] > 0) {
                    throw new DomainException('Kategori tiket ini berbayar. Silakan pesan melalui halaman pendaftaran agar dapat membayar.');
                }
                // Gunakan tanggal server PostgreSQL (timezone sesi APP_TIMEZONE),
                // bukan jam browser atau timezone default PHP CLI.
                $today = (string) $this->db->query('SELECT clock_timestamp()::date')->fetchColumn();
                if (!empty($cat['mulai_dijual']) && $today < (string) $cat['mulai_dijual']) {
                    throw new DomainException('Penjualan kategori tiket ini belum dibuka.');
                }
                if (!empty($cat['berakhir_dijual']) && $today > (string) $cat['berakhir_dijual']) {
                    throw new DomainException('Penjualan kategori tiket ini sudah ditutup.');
                }
                $stmtCatCount = $this->db->prepare("SELECT COUNT(*) FROM tickets WHERE ticket_category_id = :id AND status_tiket != 'BATAL'");
                $stmtCatCount->execute(['id' => $cat['id']]);
                if ((int) $stmtCatCount->fetchColumn() >= (int) $cat['kuota']) {
                    throw new DomainException('Maaf, kuota untuk kategori tiket ini sudah penuh.');
                }
                $jenisTiket = $cat['nama_kategori'];
                $ticketCatId = $cat['id'];
            }

            // 5. Perbarui data profil opsional jika disertakan saat pendaftaran
            if ($noWhatsApp !== '' || $institusi !== '') {
                $this->db->prepare("
                    UPDATE users
                    SET no_whatsapp = COALESCE(NULLIF(:no_whatsapp, ''), no_whatsapp),
                        institusi = COALESCE(NULLIF(:institusi, ''), institusi),
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = :user_id
                ")->execute([
                            'no_whatsapp' => $noWhatsApp,
                            'institusi' => $institusi,
                            'user_id' => $userId
                        ]);
            }

            // 6. Kode tiket unik (Format: TXR-YYYYMMDD-Random), diulang bila bentrok
            $kodeTiket = '';
            $stmtKode = $this->db->prepare("SELECT 1 FROM tickets WHERE kode_tiket = :kode");
            for ($i = 0; $i < 5; $i++) {
                $kodeTiket = 'TXR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                $stmtKode->execute(['kode' => $kodeTiket]);
                if (!$stmtKode->fetchColumn()) {
                    break;
                }
            }

            $clock->execute(['id'=>$eventId]);
            if ((int)$clock->fetchColumn()===1) throw new DomainException('Pendaftaran sudah ditutup.');
            // 7. Simpan pendaftaran tiket
            $this->db->prepare("
                INSERT INTO tickets (event_id, ticket_category_id, user_id, kode_tiket, jenis_tiket, status_tiket, status_kehadiran)
                VALUES (:event_id, :ticket_category_id, :user_id, :kode_tiket, :jenis_tiket, 'AKTIF', FALSE)
            ")->execute([
                        'event_id' => $eventId,
                        'ticket_category_id' => $ticketCatId,
                        'user_id' => $userId,
                        'kode_tiket' => $kodeTiket,
                        'jenis_tiket' => $jenisTiket
                    ]);

            $this->db->commit();

            http_response_code(201);
            echo json_encode([
                'success' => true,
                'message' => 'Pendaftaran event berhasil! E-Ticket digital telah diterbitkan.',
                'data' => [
                    'kode_tiket' => $kodeTiket,
                    'jenis_tiket' => $jenisTiket
                ]
            ]);

        } catch (DomainException $e) {
            // Pesan aturan bisnis aman ditampilkan ke pengguna
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $constraint = (string) ($e->errorInfo[2] ?? $e->getMessage());
            if ($e->getCode() === '23505' && str_contains($constraint, 'uq_tickets_one_per_user_event')) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Anda sudah terdaftar dalam event ini.']);
                return;
            }
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Pendaftaran gagal diproses. Silakan coba lagi.']);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Pendaftaran gagal diproses. Silakan coba lagi.']);
        }
    }

    /**
     * 3. Memperbarui Profil Pengguna (Halaman Akun Saya)
     */
    public function updateProfile(): void
    {
        AuthHelper::initSession();
        AuthHelper::checkAnyRole([
            AuthHelper::ROLE_USER,
            AuthHelper::ROLE_EVENT_OWNER,
            AuthHelper::ROLE_ADMIN,
        ]);

        $userId = $_SESSION['user']['id'];
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;

        $nama = trim($input['nama'] ?? '');
        $noWhatsApp = trim($input['no_whatsapp'] ?? '');
        $institusi = trim($input['institusi'] ?? '');

        try {
            $stmt = $this->db->prepare("
                UPDATE users 
                SET nama = COALESCE(NULLIF(:nama, ''), nama),
                    no_whatsapp = COALESCE(NULLIF(:no_whatsapp, ''), no_whatsapp),
                    institusi = COALESCE(NULLIF(:institusi, ''), institusi),
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = :id
            ");
            $stmt->execute([
                'nama' => $nama,
                'no_whatsapp' => $noWhatsApp,
                'institusi' => $institusi,
                'id' => $userId
            ]);

            // Ambil data terbaru untuk session
            $stmtUser = $this->db->prepare("SELECT id, nama, email, no_whatsapp, institusi FROM users WHERE id = :id");
            $stmtUser->execute(['id' => $userId]);
            $updatedUser = $stmtUser->fetch();

            $_SESSION['user']['nama'] = $updatedUser['nama'];

            echo json_encode([
                'success' => true,
                'message' => 'Profil berhasil diperbarui.',
                'data' => $updatedUser
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            echo json_encode(['success' => false, 'message' => 'Gagal memperbarui profil. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }

    /**
     * 4. Ganti Kata Sandi (Halaman Akun Saya)
     * Wajib menyertakan kata sandi lama, supaya sesi yang dibajak tidak langsung bisa
     * mengambil alih akun.
     */
    public function changePassword(): void
    {
        AuthHelper::initSession();
        AuthHelper::checkAnyRole([
            AuthHelper::ROLE_USER,
            AuthHelper::ROLE_EVENT_OWNER,
            AuthHelper::ROLE_ADMIN,
        ]);

        $userId = $_SESSION['user']['id'];
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $kataSandiLama = (string) ($input['kata_sandi_lama'] ?? '');
        $kataSandiBaru = (string) ($input['kata_sandi_baru'] ?? '');

        if ($kataSandiLama === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Kata sandi lama wajib diisi.']);
            return;
        }
        if (strlen($kataSandiBaru) < 8 || strlen($kataSandiBaru) > 72 || str_contains($kataSandiBaru,"\0")) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Kata sandi baru wajib 8–72 byte.']);
            return;
        }

        try {
            $stmtOld = $this->db->prepare("SELECT password FROM users WHERE id = :id");
            $stmtOld->execute(['id' => $userId]);
            $hashLama = $stmtOld->fetchColumn();

            if (!$hashLama || !password_verify($kataSandiLama, (string) $hashLama)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Kata sandi lama tidak sesuai.']);
                return;
            }

            $hashedPassword = password_hash($kataSandiBaru, PASSWORD_BCRYPT);
            if (!AuthHelper::changePassword($this->db,$userId,(string)$hashLama,$hashedPassword)) {
                http_response_code(409); echo json_encode(['success'=>false,'message'=>'Kata sandi telah berubah. Login kembali.']); return;
            }

            echo json_encode([
                'success' => true,
                'message' => 'Kata sandi berhasil diperbarui.'
            ]);
        } catch (PDOException $e) {
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal mengubah kata sandi. Terjadi kesalahan pada server, silakan coba lagi.']);
        }
    }
}