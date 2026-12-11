<?php
declare(strict_types=1);

/**
 * UploadHelper untuk menangani unggahan berkas fisik (Banner Event / Poster) 
 * secara aman menggunakan PHP Native (PHP 8.x+)
 */
class UploadHelper {
    private string $uploadDir;
    private int $maxFileSize;

    public function __construct(
        string $uploadDir = __DIR__ . '/../public/uploads/', 
        int $maxFileSize = 2 * 1024 * 1024 // Batasan maksimal 2 MB
    ) {
        $this->uploadDir = rtrim($uploadDir, '/') . '/';
        $this->maxFileSize = $maxFileSize;
        

        // Pastikan direktori penyimpanan ada
        if (!is_dir($this->uploadDir)) {
            if (!@mkdir($this->uploadDir, 0755, true) && !is_dir($this->uploadDir)) throw new RuntimeException('Direktori unggahan tidak tersedia.');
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
        if (!isset($file['error']) || !is_int($file['error'])) {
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

        $tmpName = $file['tmp_name'] ?? null;
        if (!is_string($tmpName) || !is_uploaded_file($tmpName)) {
            throw new RuntimeException('Berkas unggahan tidak berasal dari proses upload yang sah.');
        }
        $extension = self::inspectImage($tmpName,$this->maxFileSize);

        // 4. Ekstensi ditentukan dari MIME server, bukan nama file dari browser.
        $safeFilename = sprintf('banner_%s_%s.%s', date('YmdHis'), bin2hex(random_bytes(8)), $extension);
        $destination = $this->uploadDir . $safeFilename;

        // 5. Pindahkan berkas dari direktori temporary ke direktori tujuan permanen
        if (!@move_uploaded_file($tmpName, $destination)) {
            throw new Exception('Gagal memindahkan berkas unggahan ke server.');
        }

        return $safeFilename;
    }
    /** Inspect actual bytes. Transport authenticity is checked by uploadFile, not here. */
    public static function inspectImage(string $path, int $maxBytes=2097152): string
    {
        if (!is_file($path) || is_link($path)) throw new RuntimeException('Berkas gambar tidak valid.');
        $size=@filesize($path);
        if ($size===false || $size<1 || $size>$maxBytes) throw new RuntimeException('Ukuran berkas tidak valid atau melebihi 2 MB.');
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);
        $extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
        if (!is_string($mime) || !isset($extensions[$mime])) throw new RuntimeException('Hanya JPEG, PNG dan WebP yang diperbolehkan.');
        $info=@getimagesize($path);
        if (!$info || ($info['mime']??null)!==$mime) throw new RuntimeException('Isi berkas bukan gambar yang valid.');
        $w=(int)$info[0]; $h=(int)$info[1];
        if ($w<1 || $h<1 || $w>6000 || $h>6000 || $w*$h>20000000) throw new RuntimeException('Dimensi gambar terlalu besar.');
        return $extensions[$mime];
    }

}