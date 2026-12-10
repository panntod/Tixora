<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/AppLogger.php';

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../helpers/AuthHelper.php';
require_once __DIR__ . '/../helpers/MailHelper.php';
require_once __DIR__ . '/../helpers/AccountApplicationHelper.php';
require_once __DIR__ . '/../helpers/OwnerApplicationHelper.php';

/**
 * Controller Autentikasi untuk Manajemen Registrasi, Login, dan Logout
 * Menggunakan PHP Native OOP, PDO, dan Keamanan Sesi Ketat
 */
class AuthController
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getInstance()->getConnection();
    }

    /**
     * Fitur Registrasi Pengguna Baru (Default Role: USER)
     */
    public function register(): void
    {
        AuthHelper::initSession();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        // Ambil input dari JSON payload atau form POST
        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;

        $nama = trim((string) ($input['nama'] ?? ''));
        $email = filter_var(strtolower(trim((string) ($input['email'] ?? ''))), FILTER_VALIDATE_EMAIL);
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        $roleId = strtolower(trim((string) ($input['role_id'] ?? AuthHelper::ROLE_USER))); // Default role USER

        // Registrasi publik tidak boleh membuat akun ADMIN.
        if (!in_array($roleId, AuthHelper::PUBLIC_ROLES, true)) {
            $roleId = AuthHelper::ROLE_USER;
        }

        if (mb_strlen($nama) < 3 || mb_strlen($nama) > 255 || preg_match('/[\x00-\x1F\x7F]/', $nama) || !$email || strlen($password) < 8 || strlen($password) > 72) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Data tidak valid. Nama 3–255 karakter, email valid, dan password 8–72 byte wajib diisi.'
            ]);
            return;
        }

        // Validasi keberadaan role di database menggunakan Prepared Statement
        $stmtRole = $this->db->prepare("SELECT id FROM roles WHERE id = :id");
        $stmtRole->execute(['id' => $roleId]);
        $role = $stmtRole->fetch();

        if (!$role) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Role sistem tidak valid.']);
            return;
        }

        // Cek duplikasi email
        $stmtCheck = $this->db->prepare("SELECT id FROM users WHERE LOWER(email) = :email");
        $stmtCheck->execute(['email' => $email]);
        if ($stmtCheck->fetch()) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'Email sudah terdaftar di sistem.']);
            return;
        }

        // Semua jalur registrasi EVENT_OWNER menggunakan validasi kontak dan status onboarding yang sama.
        if ($role['id'] === AuthHelper::ROLE_EVENT_OWNER) {
            $result = OwnerApplicationHelper::register(
                $this->db,
                $nama,
                (string) ($input['no_whatsapp'] ?? $input['kontak'] ?? ''),
                (string) $email,
                $password
            );
            if (!$result['ok']) {
                $message = (string) ($result['error'] ?? 'Pengajuan akun gagal.');
                http_response_code(str_contains(strtolower($message), 'sudah terdaftar') ? 409 : 400);
                echo json_encode(['success' => false, 'message' => $message]);
                return;
            }
            http_response_code(201);
            echo json_encode([
                'success' => true,
                'message' => 'Pengajuan akun penyelenggara berhasil dikirim. Anda dapat masuk setelah admin menyetujui akun Anda.',
                'data' => ['perlu_persetujuan' => true],
            ]);
            return;
        }

        // Enkripsi password menggunakan Bcrypt
        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);

        // Penyelenggara harus disetujui admin dulu sebelum bisa masuk (migrasi 012).
        $perluPersetujuan = ($role['id'] === AuthHelper::ROLE_EVENT_OWNER);

        try {
            if ($perluPersetujuan) {
                AccountApplicationHelper::ensureSchema($this->db);
                $stmt = $this->db->prepare("
                    INSERT INTO users (nama, email, password, role_id, status_pengajuan, diajukan_pada)
                    VALUES (:nama, :email, :password, :role_id, 'MENUNGGU', CURRENT_TIMESTAMP)
                ");
            } else {
                $stmt = $this->db->prepare("
                    INSERT INTO users (nama, email, password, role_id) 
                    VALUES (:nama, :email, :password, :role_id)
                ");
            }
            $stmt->execute([
                'nama' => $nama,
                'email' => $email,
                'password' => $hashedPassword,
                'role_id' => $role['id']
            ]);

            http_response_code(201);
            echo json_encode([
                'success' => true,
                'message' => $perluPersetujuan
                    ? 'Pengajuan akun penyelenggara berhasil dikirim. Anda dapat masuk setelah admin menyetujui akun Anda.'
                    : 'Registrasi berhasil! Silakan masuk menggunakan akun Anda.',
                'data' => ['perlu_persetujuan' => $perluPersetujuan]
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') { // unique_violation: email didaftarkan bersamaan
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Email sudah terdaftar di sistem.']);
                return;
            }
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'message' => 'Gagal mendaftarkan akun. Terjadi kesalahan pada server, silakan coba lagi.'
            ]);
        }
    }

    /**
     * Fitur Login Pengguna & Pencegahan Session Fixation
     */
    public function login(): void
    {
        AuthHelper::initSession();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Metode HTTP tidak diizinkan.']);
            return;
        }

        $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $email = filter_var($input['email'] ?? '', FILTER_VALIDATE_EMAIL);
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';

        if (!$email || !$password) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Email dan password wajib diisi.']);
            return;
        }

        if (!MailHelper::allowLogin($this->db,(string)$email)) {
            http_response_code(429); echo json_encode(['success'=>false,'message'=>'Terlalu banyak percobaan masuk. Coba lagi dalam beberapa menit.']); return;
        }

        // Ambil data user beserta rolenya
        $stmt = $this->db->prepare("
            SELECT u.* 
            FROM users u 
            WHERE u.email = :email AND u.deleted_at IS NULL
        ");
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        // Verifikasi password
        // Verifikasi password dengan timing-safe comparison.
        // password_verify() SELALU dipanggil, baik user ditemukan maupun tidak,
        // supaya waktu respons identik (mencegah user enumeration via timing).
        $dummyHash = '$2y$10$abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789012';
        $hashToCheck = $user ? $user['password'] : $dummyHash;
        $passwordOk = password_verify($password, $hashToCheck);

        if (!$user || !$passwordOk) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Email atau password salah.']);
            return;
        }

        // Pengajuan akun penyelenggara harus disetujui admin dulu (migrasi 012).
        $statusPengajuan = $user['status_pengajuan'] ?? null;
        if ($statusPengajuan === AccountApplicationHelper::MENUNGGU) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Pengajuan akun Anda sedang ditinjau admin. Anda dapat masuk setelah akun disetujui.'
            ]);
            return;
        }
        if ($statusPengajuan === AccountApplicationHelper::DITOLAK) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Pengajuan akun Anda ditolak. Alasan: ' . ($user['alasan_penolakan_akun'] ?? 'Tidak memenuhi persyaratan.')
            ]);
            return;
        }

        // Cek status aktif akun (Suspensi)
        if (!AuthHelper::accountAllowed($user)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Akun Anda ditangguhkan. Alasan: ' . ($user['alasan_suspensi'] ?? 'Kebijakan Admin.')
            ]);
            return;
        }

        // Regenerasi session ID untuk pencegahan Session Hijacking / Fixation
        session_regenerate_id(true);
        AuthHelper::bindSession($user);
        // Token CSRF harus terikat pada sesi baru setelah autentikasi berhasil.
        unset($_SESSION['csrf_token']);

        $_SESSION['user'] = [
            'id' => $user['id'],
            'nama' => $user['nama'],
            'email' => $user['email'],
            'role' => $user['role_id']
        ];

        echo json_encode([
            'success' => true,
            'message' => 'Login berhasil!',
            'data' => [
                'id' => $user['id'],
                'nama' => $user['nama'],
                'email' => $user['email'],
                'role' => $user['role_id']
            ]
        ]);
    }

    /**
     * Fitur Logout & Pembersihan Session
     */
    public function logout(): void
    {
        AuthHelper::destroySession();
        echo json_encode(['success' => true, 'message' => 'Logout berhasil.']);
    }
}