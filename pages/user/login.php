<?php
declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
$db = ViewHelper::getDb();

// Tombol "Ajukan acara Anda" di landing page membuka /login?tujuan=acara.
// Tujuan disimpan di sesi supaya tetap berlaku setelah form login dikirim (POST).
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['tujuan'] ?? '') === 'acara') {
        $_SESSION['tujuan_login'] = 'acara';
    } else {
        unset($_SESSION['tujuan_login']);
    }
}
$tujuanAcara = ($_SESSION['tujuan_login'] ?? '') === 'acara';

$currentUser = ViewHelper::getCurrentUser();
if ($currentUser) {
    unset($_SESSION['tujuan_login']);
    if ($currentUser['role'] === AuthHelper::ROLE_ADMIN) {
        header('Location: ' . BASE_URL . '/admin');
    } elseif ($currentUser['role'] === AuthHelper::ROLE_EVENT_OWNER) {
        header('Location: ' . BASE_URL . ($tujuanAcara ? '/event-owner/buat-acara' : '/event-owner'));
    } else {
        // Peserta belum boleh membuat acara: arahkan ke pengajuan akun penyelenggara.
        header('Location: ' . BASE_URL . ($tujuanAcara ? '/ajukan-akun' : '/jelajah-acara'));
    }
    exit;
}

$errorMessage = '';
$successMessage = '';

$infoMessage = '';
if (($_GET['info'] ?? '') === 'wajib-login') {
    $infoMessage = 'Silakan login terlebih dahulu untuk mendaftar acara. Belum punya akun? Daftar akun lebih dulu.';
}

if (isset($_GET['diajukan'])) {
    $successMessage = 'Pengajuan akun penyelenggara berhasil dikirim. Anda dapat masuk setelah admin menyetujui akun Anda.';
} elseif (isset($_GET['registered'])) {
    $successMessage = 'Registrasi berhasil! Silakan masuk menggunakan akun Anda.';
} elseif (isset($_GET['reset'])) {
    $successMessage = 'Kata sandi berhasil diubah. Silakan masuk dengan kata sandi baru.';
}

// Pembatasan percobaan masuk per sesi: 5 kali gagal -> kunci 60 detik.
const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_LOCK_SECONDS = 60;
$lockedUntil = (int) ($_SESSION['login_locked_until'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = filter_var($_POST['email'] ?? '', FILTER_VALIDATE_EMAIL);
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if (!ViewHelper::checkCsrf()) {
        $errorMessage = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } elseif ($lockedUntil > time()) {
        $errorMessage = 'Terlalu banyak percobaan gagal. Coba lagi dalam ' . ($lockedUntil - time()) . ' detik.';
    } elseif (!$email || !$password) {
        $errorMessage = 'Email dan kata sandi wajib diisi.';
    } elseif (!MailHelper::allowLogin($db,(string)$email)) {
        $errorMessage = 'Terlalu banyak percobaan masuk. Coba lagi dalam beberapa menit.';
    } else {
        $stmt = $db->prepare("
            SELECT u.* 
            FROM users u 
            WHERE u.email = :email AND u.deleted_at IS NULL
        ");
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        $dummyHash = '$2y$10$abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789012';
        $hashToCheck = $user ? $user['password'] : $dummyHash;
        $passwordOk = password_verify($password, $hashToCheck);

        if (!$user || !$passwordOk) {
            $_SESSION['login_failed'] = (int) ($_SESSION['login_failed'] ?? 0) + 1;
            if ($_SESSION['login_failed'] >= LOGIN_MAX_ATTEMPTS) {
                $_SESSION['login_locked_until'] = time() + LOGIN_LOCK_SECONDS;
                $_SESSION['login_failed'] = 0;
            }
            $errorMessage = 'Email atau kata sandi salah. Coba lagi.';
        } elseif (($user['status_pengajuan'] ?? null) === 'MENUNGGU') {
            $errorMessage = 'Pengajuan akun Anda sedang ditinjau admin. Anda dapat masuk setelah akun disetujui.';
        } elseif (($user['status_pengajuan'] ?? null) === 'DITOLAK') {
            $errorMessage = 'Pengajuan akun Anda ditolak. Alasan: ' . ($user['alasan_penolakan_akun'] ?? 'Tidak memenuhi persyaratan.');
        } elseif (!AuthHelper::accountAllowed($user)) {
            $errorMessage = 'Akun Anda ditangguhkan. Alasan: ' . ($user['alasan_suspensi'] ?? 'Kebijakan Admin.');
        } else {
            $afterLogin = $_SESSION['after_login'] ?? null;
            session_regenerate_id(true);
            AuthHelper::bindSession($user);
            unset($_SESSION['csrf_token']);
            unset($_SESSION['login_failed'], $_SESSION['login_locked_until'], $_SESSION['after_login'], $_SESSION['tujuan_login']);
            $_SESSION['user'] = [
                'id' => $user['id'],
                'nama' => $user['nama'],
                'email' => $user['email'],
                'role' => $user['role_id']
            ];

            if ($user['role_id'] === AuthHelper::ROLE_ADMIN) {
                header('Location: ' . BASE_URL . '/admin');
            } elseif ($user['role_id'] === AuthHelper::ROLE_EVENT_OWNER) {
                // Datang dari "Ajukan acara Anda": langsung ke wizard pembuatan acara.
                header('Location: ' . BASE_URL . ($tujuanAcara ? '/event-owner/buat-acara' : '/event-owner'));
            } elseif ($tujuanAcara) {
                // Peserta biasa belum punya akun penyelenggara: arahkan ke form pengajuan akun.
                header('Location: ' . BASE_URL . '/ajukan-akun');
            } else {
                // Peserta kembali ke halaman yang tadi dituju (mis. pendaftaran), jika aman.
                header('Location: ' . (ViewHelper::safeRedirectTarget($afterLogin) ?? BASE_URL . '/jelajah-acara'));
            }
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Masuk</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/user/styles.css">
</head>

<body>
    <div class="frame">
        <?php ViewHelper::renderNavbar('login'); ?>

        <main class="tx-style-29d2027ab1">
            <div class="card stack gap-16">
                <h2 class="card-title tx-style-1169661891">Masuk</h2>
                <p class="slate tx-style-5db37930f2">Akses tiket dan riwayat pendaftaran Anda.</p>

                <?php if ($tujuanAcara): ?>
                    <div class="alert alert-info tx-style-602d1a6aa5">
                        Masuk dengan akun penyelenggara untuk membuat acara. Belum punya akun penyelenggara?
                        <a href="<?= BASE_URL ?>/ajukan-akun" class="link-text" style="color:#4B34DB;font-weight:700">Ajukan
                            akun</a>.
                    </div>
                <?php endif; ?>

                <?php if ($infoMessage !== ''): ?>
                    <div class="alert alert-info tx-style-602d1a6aa5">
                        Silakan login terlebih dahulu untuk mendaftar acara. Belum punya akun?
                        <a href="<?= BASE_URL ?>/register" class="link-text" style="color:#4B34DB;font-weight:700">Daftar akun</a>.
                    </div>
                <?php endif; ?>

                <?php if ($successMessage): ?>
                    <div class="alert alert-success tx-style-602d1a6aa5">
                        <?= htmlspecialchars($successMessage) ?>
                    </div>
                <?php endif; ?>

                <?php if ($errorMessage): ?>
                    <div class="alert alert-error tx-style-82cdadaa59">
                        <?= htmlspecialchars($errorMessage) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="" class="stack gap-16">
                    <?= ViewHelper::csrfField() ?>
                    <div>
                        <label class="field-label tx-style-113f846dc6">Email</label>
                        <input type="email" name="email" class="input" placeholder="nama@email.com" required
                            value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                    </div>

                    <div>
                        <label class="field-label tx-style-113f846dc6">Kata sandi</label>
                        <input type="password" name="password" class="input" placeholder="••••••••" required>
                    </div>

                    <div class="tx-style-b5c9733a73">
                        <a href="<?= BASE_URL ?>/lupa-kata-sandi" class="link-text"
                            style="font-size:13px;color:#4B34DB">Lupa kata sandi?</a>
                    </div>

                    <button type="submit"
                        class="button button-large primary-button full-width tx-style-e6b96676ce">Masuk</button>
                </form>

                <p class="slate tx-style-94cf2aa250">
                    Belum punya akun? <a href="<?= BASE_URL ?>/register" class="link-text"
                        style="color:#4B34DB;font-weight:700">Daftar</a>
                </p>
            </div>
        </main>

        <footer class="footer">
            <div class="container tx-style-a3d12b9b83">
                <div>
                    <div class="logo">
                        <img class="logo-img" src="<?= BASE_URL ?>/assets/logo.png" alt="Logo TIXORA">
                    </div>
                    <p class="footer-text">Platform acara dan tiket digital.</p>
                </div>
                <nav class="footer-links">
                    <a href="#">Bantuan</a>
                    <a href="#">Syarat &amp; ketentuan</a>
                    <a href="#">Kebijakan privasi</a>
                </nav>
            </div>
        </footer>
    </div>
    <script src="<?= BASE_URL ?>/assets/password-toggle.js"></script>
</body>

</html>