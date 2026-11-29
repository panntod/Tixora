<?php
declare(strict_types=1);

/**
 * UploadHelper untuk menangani unggahan berkas fisik (Banner Event / Poster) 
 * secara aman menggunakan PHP Native (PHP 8.x+)
 */
class UploadHelper {
    private string $uploadDir;
    private array $allowedMimeTypes;
    private int $maxFileSize;

    public function __construct(
        string $uploadDir = __DIR__ . '/../public/uploads/', 
        int $maxFileSize = 2 * 1024 * 1024 // Batasan maksimal 2 MB
    ) {
        $this->uploadDir = rtrim($uploadDir, '/') . '/';
        $this->maxFileSize = $maxFileSize;
        
        // Jenis MIME yang diizinkan untuk gambar event/banner
        $this->allowedMimeTypes = [
            'image/jpeg',
            'image/png',
            'image/webp'
        ];

        // Pastikan direktori penyimpanan ada
        if (!is_dir($this->uploadDir)) {
            mkdir($this->uploadDir, 0755, true);
        }
    }

    /**
     * Memproses unggahan satu berkas fisik
     * 
     * @param array $file Berasal dari $_FILES['nama_input']
     * @return string Mengembalikan nama file unik yang berhasil disimpan
     * @throws Exception Jika terjadi kesalahan validasi atau proses simpan
     */
    public function uploadFile(array $file): string {
        // 1. Validasi keberadaan error pada PHP File Upload
        if (!isset($file['error']) || is_array($file['error'])) {
            throw new Exception('Parameter berkas unggahan tidak valid.');
        }

        switch ($file['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                throw new Exception('Tidak ada berkas yang diunggah.');
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new Exception('Ukuran berkas melebihi batas maksimal yang diizinkan server.');
            default:
                throw new Exception('Terjadi kesalahan yang tidak diketahui saat mengunggah berkas.');
        }

        // 2. Validasi ukuran fisik berkas
        if ($file['size'] > $this->maxFileSize) {
            throw new Exception('Ukuran berkas terlalu besar. Maksimal 2MB.');
        }

        // 3. Validasi MIME dari isi file dan pastikan payload benar-benar gambar yang dapat dibaca.
        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_file($tmpName) || !is_uploaded_file($tmpName)) {
            throw new Exception('Berkas unggahan tidak berasal dari proses upload yang sah.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tmpName);
        $extensionsByMime = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($extensionsByMime[$mimeType]) || !in_array($mimeType, $this->allowedMimeTypes, true)) {
            throw new Exception('Tipe berkas tidak diizinkan. Hanya format JPEG, PNG, dan WebP yang diperbolehkan.');
        }
        $imageInfo = @getimagesize($tmpName);
        if ($imageInfo === false || ($imageInfo['mime'] ?? '') !== $mimeType) {
            throw new Exception('Isi berkas bukan gambar yang valid.');
        }
        $width = (int) ($imageInfo[0] ?? 0);
        $height = (int) ($imageInfo[1] ?? 0);
        if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000 || ($width * $height) > 20000000) {
            throw new Exception('Dimensi gambar terlalu besar. Maksimal 6000 × 6000 piksel dan 20 megapiksel.');
        }

        // 4. Ekstensi ditentukan dari MIME server, bukan nama file dari browser.
        $extension = $extensionsByMime[$mimeType];
        $safeFilename = sprintf('banner_%s_%s.%s', date('YmdHis'), bin2hex(random_bytes(8)), $extension);
        $destination = $this->uploadDir . $safeFilename;

        // 5. Pindahkan berkas dari direktori temporary ke direktori tujuan permanen
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new Exception('Gagal memindahkan berkas unggahan ke server.');
        }

        return $safeFilename;
    }
}