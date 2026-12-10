<?php
declare(strict_types=1);

require_once __DIR__ . '/AuthHelper.php';
require_once __DIR__ . '/AccountApplicationHelper.php';
require_once __DIR__ . '/AppLogger.php';

/**
 * Pengajuan akun Event Owner.
 * Form "Ajukan Akun" membuat user ber-role EVENT_OWNER dengan status_pengajuan MENUNGGU;
 * akun baru bisa masuk setelah admin menyetujui (/admin/permohonan-akun).
 */
final class OwnerApplicationHelper
{
    /**
     * Normalisasi nomor WhatsApp Indonesia ke +62xxxxxxxxxx.
     * Menerima: +62-897-9777-9879, 0897 9777 9879, 62897..., 897...
     */
    public static function normalizePhone(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 25 || !preg_match('/^\+?[0-9 ().-]+$/', $raw)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '62')) {
            // sudah internasional
        } elseif (str_starts_with($digits, '0')) {
            $digits = '62' . substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62' . $digits;
        } else {
            return null;
        }
        return preg_match('/^628\d{8,11}$/', $digits) ? '+' . $digits : null;
    }

    /**
     * Buat akun Event Owner.
     *
     * @return array{ok:bool,error:?string,user?:array}
     */
    public static function register(PDO $db, string $nama, string $kontakRaw, string $emailRaw, string $password): array
    {
        $nama = trim(preg_replace('/\s+/u', ' ', $nama) ?? '');
        $kontak = self::normalizePhone($kontakRaw);
        $email = filter_var(trim($emailRaw), FILTER_VALIDATE_EMAIL);

        $len = function_exists('mb_strlen') ? mb_strlen($nama, 'UTF-8') : strlen($nama);
        if ($len < 3 || $len > 255 || preg_match('/[\x00-\x1F\x7F]/', $nama)) {
            return ['ok' => false, 'error' => 'Nama penyelenggara/komunitas wajib diisi (3–255 karakter) dan tidak boleh mengandung karakter kontrol.'];
        }
        if ($kontak === null) {
            return ['ok' => false, 'error' => 'Kontak harus berupa nomor WhatsApp Indonesia yang valid, contoh: +62 897-9777-9879.'];
        }
        if (!$email) {
            return ['ok' => false, 'error' => 'Email tidak valid.'];
        }
        if (strlen($password) < 8 || strlen($password) > 72) {
            return ['ok' => false, 'error' => 'Kata sandi harus 8–72 byte agar seluruh karakter diproses oleh algoritme hash.'];
        }
        $email = strtolower($email);

        $check = $db->prepare("SELECT 1 FROM users WHERE LOWER(email) = :email");
        $check->execute(['email' => $email]);
        if ($check->fetchColumn()) {
            return ['ok' => false, 'error' => 'Email tersebut sudah terdaftar di sistem. Silakan masuk.'];
        }

        try {
            AccountApplicationHelper::ensureSchema($db);
            $db->beginTransaction();
            $ins = $db->prepare("
                INSERT INTO users (nama, email, password, no_whatsapp, role_id, status_pengajuan, diajukan_pada)
                VALUES (:nama, :email, :password, :wa, :role_id, 'MENUNGGU', CURRENT_TIMESTAMP)
                RETURNING id
            ");
            $ins->execute([
                'nama' => $nama,
                'email' => $email,
                'password' => password_hash($password, PASSWORD_BCRYPT),
                'wa' => $kontak,
                'role_id' => AuthHelper::ROLE_EVENT_OWNER,
            ]);
            $id = (string) $ins->fetchColumn();
            $db->prepare("INSERT INTO account_application_logs
                (user_id, previous_status, new_status, admin_id, reason)
                VALUES (:user, NULL, 'MENUNGGU', NULL, NULL)")->execute(['user' => $id]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof PDOException && $e->getCode() === '23505') {
                return ['ok' => false, 'error' => 'Email tersebut sudah terdaftar di sistem. Silakan masuk.'];
            }
            AppLogger::error('owner_application', 'register', $e);
            return ['ok' => false, 'error' => 'Pendaftaran gagal karena kesalahan server. Silakan coba lagi.'];
        }

        return [
            'ok' => true,
            'error' => null,
            'user' => [
                'id' => $id,
                'nama' => $nama,
                'email' => $email,
                'role' => AuthHelper::ROLE_EVENT_OWNER,
            ]
        ];
    }
}