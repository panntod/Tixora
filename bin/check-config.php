<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/../api/helpers/ConfigHelper.php';
try {
    ConfigHelper::boot(); ConfigHelper::qrSecret(); ConfigHelper::publicUrl();
    ConfigHelper::port('PORT',80); ConfigHelper::port('DB_PORT',5432);
    $auto=ConfigHelper::bool('AUTO_MIGRATE',false);
    $url=ConfigHelper::raw('DATABASE_URL'); $host=ConfigHelper::raw('DB_HOST');
    if (($url===null || trim($url)==='') && ($host===null || trim($host)==='')) throw new RuntimeException('DATABASE_URL atau DB_HOST wajib diisi.');
    if ($url!==null && $url!=='') {
        $parts=parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme']??'',['postgres','postgresql'],true) || empty($parts['host']) || empty($parts['path']) || empty($parts['user'])) throw new RuntimeException('DATABASE_URL tidak valid.');
        $host=$parts['host'];
    }
    if (str_contains(strtolower((string)$host),'-pooler.')) throw new RuntimeException('Gunakan endpoint direct Neon; timezone session membutuhkan koneksi direct.');
    if (ConfigHelper::environment()==='production' && ConfigHelper::bool('TIXORA_PAYMENT_SANDBOX')) fwrite(STDERR,"[WARN] Flag sandbox production diabaikan.\n");
    echo '[OK] Environment='.ConfigHelper::environment().'; sandbox='.(ConfigHelper::sandbox()?'aktif':'nonaktif').'; timezone='.ConfigHelper::timezone().'; AUTO_MIGRATE='.($auto?'true':'false')."\n";
    if (in_array('--database',$argv,true)) {
        require_once __DIR__.'/../api/config/Database.php';
        require_once __DIR__.'/../api/helpers/SchemaHelper.php';
        SchemaHelper::requireCurrent(Database::getInstance()->getConnection());
        echo "[OK] Database dapat diakses dan ledger 001–022 lengkap.\n";
    }
} catch(Throwable $e) {
    // No connection URL, value or secret is printed.
    fwrite(STDERR,'[ERROR] Pemeriksaan konfigurasi gagal: '.($e instanceof PDOException?'database':$e->getMessage())."\n"); exit(1);
}
