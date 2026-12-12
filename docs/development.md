<?php
declare(strict_types=1);
require_once __DIR__.'/EnvHelper.php';

/** Shared configuration policy; exceptions contain key names, never values. */
final class ConfigHelper
{
    public static function raw(string $key): ?string
    {
        EnvHelper::load();
        $value = getenv($key);
        if ($value !== false) return $value;
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        return is_string($value) ? $value : null;
    }
    public static function environment(): string
    {
        $map = ['local'=>'development','dev'=>'development','development'=>'development',
            'test'=>'testing','testing'=>'testing','staging'=>'staging','prod'=>'production','production'=>'production'];
        $envs=[];
        foreach (['TIXORA_ENV','APP_ENV'] as $key) {
            $raw=self::raw($key);
            if ($raw===null) continue;
            $value=strtolower(trim($raw));
            if (!isset($map[$value])) throw new RuntimeException("Environment $key tidak valid.");
            $envs[]=$map[$value];
        }
        if (count(array_unique($envs))>1) throw new RuntimeException('TIXORA_ENV dan APP_ENV bertentangan.');
        return $envs[0] ?? 'production';
    }
    public static function bool(string $key, bool $default=false): bool
    {
        $raw=self::raw($key);
        if ($raw===null) return $default;
        return match(strtolower(trim($raw))) {
            '1','true','yes','on'=>true, '0','false','no','off'=>false,
            default=>throw new RuntimeException("Boolean $key tidak valid.")
        };
    }
    public static function sandbox(): bool
    {
        return self::environment()!=='production' && self::bool('TIXORA_PAYMENT_SANDBOX');
    }
    public static function timezone(): string
    {
        // Existing columns are timestamp without time zone and store WIB wall time.
        $tz=self::raw('APP_TIMEZONE') ?? 'Asia/Jakarta';
        if ($tz!=='Asia/Jakarta') throw new RuntimeException('APP_TIMEZONE harus Asia/Jakarta untuk skema TIXORA saat ini.');
        return $tz;
    }
    public static function port(string $key, int $default): int
    {
        $raw=self::raw($key) ?? (string)$default;
        if (!ctype_digit($raw) || (int)$raw<1 || (int)$raw>65535) throw new RuntimeException("Port $key tidak valid.");
        return (int)$raw;
    }
    public static function trustedProxies(): array
    {
        $raw=trim(self::raw('TIXORA_TRUSTED_PROXIES') ?? '');
        if ($raw==='') return [];
        $ips=array_map('trim',explode(',',$raw));
        foreach($ips as $ip) if (!filter_var($ip,FILTER_VALIDATE_IP)) throw new RuntimeException('TIXORA_TRUSTED_PROXIES harus daftar IP literal.');
        return $ips;
    }
    public static function httpsRequest(): bool
    {
        if (self::bool('TIXORA_FORCE_HTTPS')) return true;
        if (in_array(strtolower((string)($_SERVER['HTTPS']??'')),['on','1','true'],true)) return true;
        return in_array((string)($_SERVER['REMOTE_ADDR']??''),self::trustedProxies(),true)
            && strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO']??'')))==='https';
    }
    public static function publicUrl(): string
    {
        $raw=trim(self::raw('TIXORA_PUBLIC_URL') ?? '');
        $url=rtrim($raw,'/');
        $parts=parse_url($url);
        if (!filter_var($url,FILTER_VALIDATE_URL) || !is_array($parts) || !in_array($parts['scheme']??'', ['http','https'],true)
            || empty($parts['host']) || isset($parts['user'],$parts['pass']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\\\\\x00-\x20\x7f]/',$url)) {
            throw new RuntimeException('TIXORA_PUBLIC_URL tidak valid atau belum diisi.');
        }
        if (in_array(self::environment(),['staging','production'],true) || self::httpsRequest()) {
            if ($parts['scheme']!=='https') throw new RuntimeException('TIXORA_PUBLIC_URL wajib HTTPS.');
        }
        return $url;
    }
    public static function qrSecret(): string
    {
        $secret=self::raw('TIXORA_QR_SECRET') ?? '';
        // Existing valid random keys remain compatible; never generate a key at request time.
        if (strlen($secret)<32 || trim($secret)!==$secret || preg_match('/[\x00-\x1f\x7f]/',$secret)
            || preg_match('/ganti_dengan|replace[-_]with|placeholder|tixora-local-dev-secret|<.*>/i',$secret)
            || count(array_unique(str_split($secret)))<8) throw new RuntimeException('TIXORA_QR_SECRET belum valid (minimal 32 karakter acak).');
        return $secret;
    }
    public static function boot(): void
    {
        self::environment(); self::bool('TIXORA_PAYMENT_SANDBOX'); self::bool('TIXORA_FORCE_HTTPS'); self::trustedProxies();
        date_default_timezone_set(self::timezone());
    }
    public static function bootWeb(bool $api=false): void
    {
        ini_set('display_errors','0');
        ini_set('zend.exception_ignore_args','1');
        try { self::boot(); }
        catch(Throwable $e) { error_log('[TIXORA][config] '.$e->getMessage()); http_response_code(500); if ($api) { header('Content-Type: application/json; charset=UTF-8'); exit(json_encode(['success'=>false,'message'=>'Konfigurasi aplikasi belum siap.'])); } exit('Konfigurasi aplikasi belum siap.'); }
        if (!$api) self::registerDevErrorPage();
    }
    /**
     * Origin yang boleh memakai API dengan cookie sesi. Selalu origin dari TIXORA_PUBLIC_URL; khusus
     * development lokal, localhost dan 127.0.0.1 (skema/port sama) dianggap setara agar tidak salah tolak.
     * @return string[]
     */
    public static function allowedOrigins(): array
    {
        $parts=parse_url(self::publicUrl());
        $port=isset($parts['port']) ? ':'.$parts['port'] : '';
        $origins=[$parts['scheme'].'://'.$parts['host'].$port];
        if (self::environment()==='development' && in_array($parts['host'],['localhost','127.0.0.1'],true)) {
            foreach (['localhost','127.0.0.1'] as $host) $origins[]=$parts['scheme'].'://'.$host.$port;
        }
        return array_values(array_unique($origins));
    }
    /** Hanya APP_ENV=development: tampilkan penyebab error 500 di browser (di production tetap disembunyikan). */
    private static function registerDevErrorPage(): void
    {
        try { if (self::environment()!=='development') return; } catch(Throwable $e) { return; }
        $render=static function (string $title, string $detail): void {
            if (!headers_sent()) { http_response_code(500); header('Content-Type: text/html; charset=UTF-8'); }
            echo '<div style="font:14px/1.5 system-ui,sans-serif;max-width:960px;margin:24px auto;padding:20px;border:2px solid #b91c1c;border-radius:12px;background:#fff;color:#111">'
                .'<h2 style="margin:0 0 8px;color:#b91c1c">TIXORA error (mode development)</h2>'
                .'<p style="margin:0 0 12px"><b>'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'</b></p>'
                .'<pre style="white-space:pre-wrap;word-break:break-word;background:#f3f4f6;padding:12px;border-radius:8px;margin:0">'.htmlspecialchars($detail,ENT_QUOTES,'UTF-8').'</pre>'
                .'<p style="margin:12px 0 0;color:#555">Kirim teks di atas jika butuh bantuan. Halaman ini hanya muncul saat APP_ENV=development.</p></div>';
        };
        set_exception_handler(static function (Throwable $e) use ($render): void {
            error_log('[TIXORA][dev] '.get_class($e).': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
            $render(get_class($e).': '.$e->getMessage(), $e->getFile().':'.$e->getLine()."\n\n".$e->getTraceAsString());
        });
        register_shutdown_function(static function () use ($render): void {
            $err=error_get_last();
            if ($err && in_array($err['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR],true)) {
                $render('PHP fatal error: '.$err['message'], $err['file'].':'.$err['line']);
            }
        });
    }
}
