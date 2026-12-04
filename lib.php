<?php
declare(strict_types=1);

/**
 * هستهٔ پنل مدیریت ویلاجور (PHP + JSON، بدون نیاز به دیتابیس).
 * این فایل نباید مستقیماً از وب فراخوانی شود؛ فقط index.php و villa.php آن را require می‌کنند.
 */

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'نسخهٔ PHP هاست باید ۸.۱ یا بالاتر باشد. از MultiPHP Manager آن را تغییر دهید.'], JSON_UNESCAPED_UNICODE);
    exit;
}

const API_VERSION = '1.0.0';
const MAX_JSON_BYTES = 4194304;   // 4MB
const MAX_UPLOAD_BYTES = 6291456; // 6MB
const MAX_BACKUPS = 40;

define('API_DIR', __DIR__);
define('SITE_DIR', dirname(API_DIR));
define('LEGACY_DATA_DIR', API_DIR . '/data');
define('DATA_DIR', resolve_data_dir());
define('BACKUP_DIR', DATA_DIR . '/backups');
define('UPLOAD_DIR', SITE_DIR . '/uploads');

/**
 * پوشهٔ داده را بیرون از document root انتخاب می‌کند تا حتی اگر هاست به Nginx
 * مهاجرت کرد یا AllowOverride خاموش بود، فایل‌های auth/content/bookings با
 * آدرس مستقیم قابل دانلود نباشند. اگر ساخت پوشه ممکن نبود، به مسیر قبلی
 * (که با .htaccess بسته است) برمی‌گردد تا سایت از کار نیفتد.
 * مسیر با متغیر محیطی VILAJOUR_DATA_DIR هم قابل تغییر است.
 */
function resolve_data_dir(): string
{
    static $resolved = null;
    if ($resolved !== null) {
        return $resolved;
    }

    $candidates = [];
    $override = getenv('VILAJOUR_DATA_DIR');
    if (is_string($override) && $override !== '') {
        $candidates[] = rtrim($override, '/');
    }

    // یک یا چند سطح بالا می‌رویم تا از document root خارج شویم.
    $base = dirname(SITE_DIR);
    $docroot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string) $_SERVER['DOCUMENT_ROOT']) : false;
    for ($i = 0; $i < 4; $i++) {
        $realBase = realpath($base);
        $insideDocroot = $docroot && $realBase !== false
            && str_starts_with($realBase . '/', rtrim((string) $docroot, '/') . '/');
        if (!$insideDocroot) {
            break;
        }
        $parent = dirname($base);
        if ($parent === $base) {
            $base = '';
            break;
        }
        $base = $parent;
    }
    if ($base !== '' && $base !== '/') {
        $candidates[] = $base . '/vilajour-data';
    }
    $candidates[] = LEGACY_DATA_DIR;

    foreach ($candidates as $candidate) {
        if (!is_dir($candidate)) {
            $parent = dirname($candidate);
            if (!is_dir($parent) || !is_writable($parent)) {
                continue;
            }
            if (!@mkdir($candidate, 0700, true) && !is_dir($candidate)) {
                continue;
            }
        }
        if (!is_writable($candidate)) {
            continue;
        }
        if ($candidate !== LEGACY_DATA_DIR) {
            migrate_legacy_data($candidate);
        }
        $resolved = $candidate;
        return $resolved;
    }

    $resolved = LEGACY_DATA_DIR;
    return $resolved;
}

/** کپی اتمیک یک فایل داده (نوشتن در فایل موقت و بعد rename). */
function copy_data_file(string $source, string $target): bool
{
    $dir = dirname($target);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $target . '.tmp-' . bin2hex(random_bytes(4));
    if (!@copy($source, $tmp)) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0600);
    $size = @filesize($source);
    if ($size !== false && @filesize($tmp) !== $size) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * انتقال یک‌بارهٔ دادهٔ نسخهٔ قبلی از public/api/data (و backups) به پوشهٔ خصوصی.
 * فقط بعد از کپی سالم، نسخهٔ داخل وب حذف می‌شود؛ seed.json عمداً سر جایش می‌ماند
 * چون محتوای پیش‌فرض است و با هر build دوباره ساخته می‌شود.
 */
function migrate_legacy_data(string $target): void
{
    $marker = $target . '/.migrated-v1';
    if (is_file($marker)) {
        return;
    }
    $lock = @fopen($target . '/.migrate.lock', 'c');
    if ($lock) {
        @flock($lock, LOCK_EX);
    }
    if (!is_file($marker)) {
        $ok = true;
        $sources = [LEGACY_DATA_DIR => $target, API_DIR . '/backups' => $target . '/backups'];
        foreach ($sources as $source => $destination) {
            if (!is_dir($source)) {
                continue;
            }
            foreach (scandir($source) ?: [] as $name) {
                if ($name === '.' || $name === '..' || $name[0] === '.' || str_contains($name, '.tmp-')) {
                    continue;
                }
                $from = $source . '/' . $name;
                if (!is_file($from)) {
                    continue;
                }
                if ($source === LEGACY_DATA_DIR && $name === 'seed.json') {
                    continue;
                }
                $to = $destination . '/' . $name;
                $copied = is_file($to) || copy_data_file($from, $to);
                if (!$copied || filesize($to) !== filesize($from)) {
                    // اگر حتی یک فایل منتقل نشد، مارکر نوشته نمی‌شود تا در درخواست
                    // بعدی دوباره تلاش شود و دادهٔ قدیمی از دست نرود.
                    $ok = false;
                    continue;
                }
                // نسخهٔ قابل‌دانلود در وب حذف می‌شود؛ فقط بعد از کپی سالم.
                @unlink($from);
            }
        }
        if ($ok) {
            @file_put_contents($marker, gmdate('c'));
        }
    }
    if ($lock) {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
}
const UPLOAD_URL = '/uploads';

/** هدرهای امنیتی پایه برای پاسخ‌هایی که از PHP سرو می‌شوند (آپاچی همین‌ها را هم ست می‌کند). */
function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy: frame-ancestors 'self'");
    header('Permissions-Policy: geolocation=(self), camera=(), microphone=()');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if ($https) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

send_security_headers();

/**
 * نصب پنل فقط از localhost یا تا یک ساعت پس از ساخت فایل setup.allow مجاز است؛
 * این فایل داخل api/data است که از وب بسته است، پس فقط مدیر هاست می‌تواند بسازدش.
 */
function setup_allowed(): bool
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip === '127.0.0.1' || $ip === '::1') {
        return true;
    }
    $marker = DATA_DIR . '/setup.allow';
    return is_file($marker) && (time() - (int) @filemtime($marker) < 3600);
}

function api_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('vj_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => $https,
        'samesite' => 'Lax',
    ]);
    @session_start();
}

function is_admin(): bool
{
    api_session();
    if (empty($_SESSION['vj_admin'])) {
        return false;
    }
    // تغییر رمز، نسخه را بالا می‌برد و نشست‌های قدیمی را باطل می‌کند.
    $version = (int) (auth_record()['authVersion'] ?? 1);
    if ((int) ($_SESSION['vj_auth_version'] ?? 0) !== $version) {
        unset($_SESSION['vj_admin'], $_SESSION['vj_user'], $_SESSION['vj_auth_version']);
        return false;
    }
    return true;
}

function csrf_token(): string
{
    api_session();
    if (empty($_SESSION['vj_csrf'])) {
        $_SESSION['vj_csrf'] = bin2hex(random_bytes(24));
    }
    return (string) $_SESSION['vj_csrf'];
}

function out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, max-age=0');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $code = 400, array $extra = []): void
{
    out(['ok' => false, 'error' => $message] + $extra, $code);
}

function read_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    if (strlen($raw) > MAX_JSON_BYTES) {
        fail('حجم داده ارسالی بیش از حد مجاز است.', 413);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        fail('دادهٔ ارسالی JSON معتبر نیست.', 422);
    }
    return $data;
}

function read_json_file(string $path, $fallback = null)
{
    if (!is_file($path)) {
        return $fallback;
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return $fallback;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $fallback;
}

function backup_file(string $path): void
{
    if (!is_file($path)) {
        return;
    }
    if (!is_dir(BACKUP_DIR) && !mkdir(BACKUP_DIR, 0775, true) && !is_dir(BACKUP_DIR)) {
        return;
    }
    $name = pathinfo($path, PATHINFO_FILENAME);
    $target = BACKUP_DIR . '/' . $name . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.json';
    @copy($path, $target);

    $old = glob(BACKUP_DIR . '/' . $name . '-*.json') ?: [];
    if (count($old) > MAX_BACKUPS) {
        sort($old);
        foreach (array_slice($old, 0, count($old) - MAX_BACKUPS) as $file) {
            @unlink($file);
        }
    }
}

function write_json_file(string $path, $data, bool $backup = true): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fail('ساخت پوشهٔ داده ممکن نشد. دسترسی پوشه را بررسی کنید.', 500);
    }
    if ($backup) {
        backup_file($path);
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        fail('تبدیل داده به JSON ناموفق بود.', 500);
    }
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        fail('ذخیره‌سازی فایل داده ممکن نشد؛ دسترسی پوشهٔ api/data را بررسی کنید.', 500);
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        fail('جای‌گذاری فایل داده ممکن نشد.', 500);
    }
    @chmod($path, 0664);
}

function seed_content(): array
{
    // seed همیشه از بستهٔ سایت خوانده می‌شود (نه از پوشهٔ خصوصی) تا آپدیت‌های
    // بعدی بتوانند ویلای پیش‌فرض جدید را اضافه کنند؛ نسخهٔ قدیمی هم پشتیبانی می‌شود.
    $seed = read_json_file(LEGACY_DATA_DIR . '/seed.json', []);
    if (!is_array($seed) || $seed === []) {
        $seed = read_json_file(DATA_DIR . '/seed.json', []);
    }
    return is_array($seed) ? $seed : ['villas' => []];
}

/**
 * محتوای زنده: نسخهٔ ذخیره‌شده روی seed سوار می‌شود تا کلیدهای جدید همیشه موجود باشند.
 * برای لیست‌ها (ویلاها، نظرات و ...) نسخهٔ ذخیره‌شده جایگزین کامل seed می‌شود.
 */
function content(): array
{
    $seed = seed_content();
    $stored = read_json_file(DATA_DIR . '/content.json', []);
    if (!is_array($stored) || $stored === []) {
        return $seed;
    }
    $merged = $stored;
    foreach (['texts', 'settings'] as $key) {
        $merged[$key] = array_replace_recursive($seed[$key] ?? [], $stored[$key] ?? []);
    }
    foreach ($seed as $key => $value) {
        if (!array_key_exists($key, $merged)) {
            $merged[$key] = $value;
        }
    }
    return $merged;
}

function bookings(): array
{
    $list = read_json_file(DATA_DIR . '/bookings.json', []);
    return is_array($list) ? array_values($list) : [];
}

function save_bookings(array $list): void
{
    $list = array_values($list);

    // به‌جای حذف بی‌صدای قدیمی‌ها، رزروهای تمام‌شدهٔ قدیمی به آرشیو سالانه منتقل می‌شوند.
    if (count($list) > 18000) {
        $cutoff = date('Y-m-d', strtotime(today_tehran() . ' -365 days'));
        $keep = [];
        $old = [];
        foreach ($list as $booking) {
            $checkOut = (string) ($booking['checkOut'] ?? '');
            $status = (string) ($booking['status'] ?? 'pending');
            if ($checkOut !== '' && $checkOut < $cutoff && $status !== 'confirmed') {
                $old[] = $booking;
            } else {
                $keep[] = $booking;
            }
        }
        if ($old) {
            $year = substr((string) ($old[0]['checkOut'] ?? ''), 0, 4) ?: 'old';
            $archivePath = DATA_DIR . '/bookings-archive-' . $year . '.json';
            $archive = read_json_file($archivePath, []);
            $archive = is_array($archive) ? $archive : [];
            foreach ($old as $booking) {
                $archive[] = $booking;
            }
            write_json_file($archivePath, $archive, false);
            $list = $keep;
        }
    }

    write_json_file(DATA_DIR . '/bookings.json', $list);
}

/** تصاویر آپلودی که در هیچ جای محتوا استفاده نشده‌اند (و قدیمی‌تر از یک ساعت‌اند) پاک می‌شوند. */
function cleanup_orphan_uploads(): void
{
    if (!is_dir(UPLOAD_DIR)) {
        return;
    }
    $refs = [];
    $content = content();
    array_walk_recursive($content, function ($value) use (&$refs) {
        if (is_string($value) && str_starts_with($value, '/uploads/')) {
            $refs[basename($value)] = true;
        }
    });
    $now = time();
    foreach (glob(UPLOAD_DIR . '/villa-*') ?: [] as $file) {
        $base = basename($file);
        if (isset($refs[$base])) {
            continue;
        }
        if ($now - (int) @filemtime($file) < 3600) {
            continue;
        }
        @unlink($file);
    }
}

function auth_record(): array
{
    $auth = read_json_file(DATA_DIR . '/auth.json', []);
    return is_array($auth) ? $auth : [];
}

function auth_configured(): bool
{
    $auth = auth_record();
    return !empty($auth['password_hash']);
}

/* ------------------- ورود دومرحله‌ای (TOTP، بدون سرویس بیرونی) ------------------- */

function totp_base32_encode(string $bytes): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    $len = strlen($bytes);
    for ($i = 0; $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alphabet[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    }
    return $out;
}

function totp_base32_decode(string $encoded): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $encoded = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $encoded) ?? '');
    $bits = '';
    $len = strlen($encoded);
    for ($i = 0; $i < $len; $i++) {
        $value = strpos($alphabet, $encoded[$i]);
        if ($value === false) {
            continue;
        }
        $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

/** کد ۶ رقمی TOTP برای بازهٔ زمانی مشخص (۳۰ ثانیه‌ای). */
function totp_code(string $secret, int $slice = 0): string
{
    $key = totp_base32_decode($secret);
    $counter = intdiv(time(), 30) + $slice;
    $binary = pack('N*', 0) . pack('N*', $counter);
    $hash = hash_hmac('sha1', $binary, $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $value = ((ord($hash[$offset]) & 0x7f) << 24)
        | ((ord($hash[$offset + 1]) & 0xff) << 16)
        | ((ord($hash[$offset + 2]) & 0xff) << 8)
        | (ord($hash[$offset + 3]) & 0xff);
    return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
}

/** پذیرش یک بازهٔ ۳۰ ثانیه‌ای قبل و بعد برای اختلاف ساعت دستگاه. */
function totp_verify(string $secret, string $code): bool
{
    $code = preg_replace('/\s+/', '', $code) ?? '';
    if ($secret === '' || !preg_match('/^\d{6}$/', $code)) {
        return false;
    }
    foreach ([-1, 0, 1] as $slice) {
        if (hash_equals(totp_code($secret, $slice), $code)) {
            return true;
        }
    }
    return false;
}

function totp_new_secret(): string
{
    return totp_base32_encode(random_bytes(20));
}

function totp_uri(string $secret, string $account, string $issuer = 'Vilajour Admin'): string
{
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
        . '?secret=' . $secret
        . '&issuer=' . rawurlencode($issuer)
        . '&algorithm=SHA1&digits=6&period=30';
}

/** بررسی کد ذخیره‌شدهٔ یک‌بارمصرف؛ در صورت صحت، ایندکس آن برگردانده می‌شود. */
function totp_recovery_match(array $hashes, string $code): ?int
{
    $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    if (strlen($normalized) < 8) {
        return null;
    }
    foreach ($hashes as $index => $hash) {
        if (is_string($hash) && $hash !== '' && password_verify($normalized, $hash)) {
            return (int) $index;
        }
    }
    return null;
}

function client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    // پشت Cloudflare، IP واقعی کاربر در این هدر است؛ بدون آن همه یک IP می‌شدند.
    if (!empty($_SERVER['HTTP_CF_RAY'])) {
        $candidate = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
        if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_IP)) {
            $ip = $candidate;
        }
    }
    return substr(hash('sha256', $ip), 0, 32);
}

/** قفل سراسری نوشتن؛ درخواست‌های تغییردهنده را سریالی می‌کند تا همزمانی داده گم نشود. */
function acquire_write_lock(): void
{
    static $handle = null;
    if ($handle) {
        return;
    }
    $handle = @fopen(DATA_DIR . '/api.lock', 'c');
    if (!$handle) {
        // بدون قفل نوشتن ادامه نده (fail-closed) تا دو درخواست روی هم ننویسند.
        fail('پوشهٔ دادهٔ پنل قابل نوشتن نیست؛ دسترسی پوشه را بررسی کنید.', 503);
    }
    @chmod(DATA_DIR . '/api.lock', 0600);
    $deadline = microtime(true) + 8.0;
    while (!@flock($handle, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $deadline) {
            @fclose($handle);
            $handle = null;
            fail('سرور در حال پردازش درخواست‌های دیگر است؛ چند لحظه بعد دوباره تلاش کنید.', 503);
        }
        usleep(50000);
    }
}

/** ثبت عملیات مدیریتی برای پیگیری بعدی. */
function audit_log(string $action, array $meta = []): void
{
    $line = json_encode([
        'at' => gmdate('c'),
        'action' => $action,
        'ip' => client_ip(),
        'user' => (string) ($_SESSION['vj_user'] ?? ''),
        'meta' => $meta,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line !== false) {
        @file_put_contents(DATA_DIR . '/audit.log', $line . "\n", FILE_APPEND | LOCK_EX);
        // چرخش ساده: بیش از ۵۰۰۰ خط نگهداری نشود.
        $path = DATA_DIR . '/audit.log';
        if (is_file($path) && filesize($path) > 1048576) {
            $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines) && count($lines) > 5000) {
                $trimmed = array_slice($lines, -5000);
                @file_put_contents($path, implode("\n", $trimmed) . "\n", LOCK_EX);
            }
        }
    }
}

function throttle_state(): array
{
    $all = read_json_file(DATA_DIR . '/throttle.json', []);
    return is_array($all) ? $all : [];
}

function throttle_check(): void
{
    $state = throttle_state()[client_ip()] ?? null;
    if (!is_array($state)) {
        return;
    }
    $until = (int) ($state['until'] ?? 0);
    if ($until > time()) {
        $minutes = max(1, (int) ceil(($until - time()) / 60));
        fail('تلاش‌های ناموفق زیاد بوده است. لطفاً ' . $minutes . ' دقیقه دیگر دوباره تلاش کنید.', 429);
    }
}

function throttle_mark(bool $success): void
{
    $ip = client_ip();
    $all = throttle_state();
    if ($success) {
        unset($all[$ip]);
    } else {
        $state = $all[$ip] ?? ['fails' => 0, 'first' => time(), 'until' => 0];
        if (time() - (int) $state['first'] > 900) {
            $state = ['fails' => 0, 'first' => time(), 'until' => 0];
        }
        $state['fails'] = (int) $state['fails'] + 1;
        if ($state['fails'] >= 8) {
            $state['until'] = time() + 900;
        }
        $all[$ip] = $state;
    }
    write_json_file(DATA_DIR . '/throttle.json', $all, false);
}

function require_admin(bool $checkCsrf = true): void
{
    if (!is_admin()) {
        fail('برای انجام این عملیات باید وارد پنل شوید.', 401);
    }
    if ($checkCsrf) {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? null);
        if (!is_string($token) || $token === '' || !hash_equals(csrf_token(), $token)) {
            fail('توکن امنیتی نامعتبر یا منقضی شده است؛ صفحه را دوباره بارگذاری کنید.', 419);
        }
    }
}

/**
 * محافظت CSRF برای عملیات مهمان: توکن نشست باید در هدر X-CSRF-Token (یا فیلد _csrf) بیاید.
 * این روش مستقل از پروکسی/CDN است و درخواست‌های بین‌سایتی را رد می‌کند.
 */
function require_csrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? null);
    if (!is_string($token) || $token === '' || !hash_equals(csrf_token(), $token)) {
        fail('نشست شما منقضی شده است؛ صفحه را دوباره بارگذاری کنید.', 419);
    }
}

/** فقط درخواست‌هایی را می‌پذیرد که از همین دامنه آمده‌اند (برای جلوگیری از ثبت رزرو متقاطع). */
function guard_same_origin(): void
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $key) {
        $value = $_SERVER[$key] ?? '';
        if ($value === '') {
            continue;
        }
        $parsed = parse_url($value, PHP_URL_HOST);
        $port = parse_url($value, PHP_URL_PORT);
        if (!is_string($parsed) || $parsed === '') {
            continue;
        }
        $originHost = $port ? $parsed . ':' . $port : $parsed;
        if (!hash_equals((string) $host, $originHost)) {
            fail('درخواست از دامنهٔ مجاز ارسال نشده است.', 403);
        }
    }
}

function normalize_date($value): string
{
    if (!is_string($value) && !is_int($value)) {
        return '';
    }
    $raw = trim((string) $value);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $match)) {
        return $match[1] . '-' . $match[2] . '-' . $match[3];
    }
    return '';
}

/** امروز به وقت تهران؛ مبنای اعتبارسنجی تاریخ رزرو. */
function today_tehran(): string
{
    return (new DateTimeImmutable('today', new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
}

/**
 * مبلغ رزرو: کل اجاره‌بها به میزبان تعلق دارد و ۷٪ کارمزد سایت روی همان اجاره‌بها
 * محاسبه می‌شود؛ کارمزد را مهمان پس از تأیید میزبان به سایت پرداخت می‌کند.
 * کارمزد خدمات ۵٪ قبلی حذف شده است.
 */
function booking_amount(array $villa, int $nights): array
{
    $price = max(0, (int) ($villa['price'] ?? 0));
    $discount = min(90, max(0, (int) ($villa['discount'] ?? 0)));
    $perNight = $discount > 0
        ? (int) (round(($price * (100 - $discount)) / 100 / 1000) * 1000)
        : $price;
    $rent = $perNight * max(1, $nights);
    $commission = (int) (round(($rent * PLATFORM_COMMISSION_RATE) / 1000) * 1000);
    return [
        'perNight' => $perNight,
        'rent' => $rent,
        'fee' => 0,
        'commission' => $commission,
        'total' => $rent,
        'guestTotal' => $rent + $commission,
    ];
}

/** سهم سایت از هر رزرو: ۷٪ کل اجاره‌بها (پرداختی مهمان). */
const PLATFORM_COMMISSION_RATE = 0.07;

/** سه سیاست لغو رزرو قابل انتخاب توسط میزبان. */
const CANCELLATION_POLICIES = [
    'flexible' => [
        'label' => 'انعطاف‌پذیر',
        'summary' => 'تا ۷۲ ساعت قبل از ورود کل اجاره‌بها برمی‌گردد؛ بین ۷۲ تا ۲۴ ساعت ۵۰٪ و بعد از آن قابل بازگشت نیست.',
    ],
    'moderate' => [
        'label' => 'متوسط',
        'summary' => 'تا ۷ روز قبل از ورود کل اجاره‌بها برمی‌گردد؛ بین ۷ تا ۳ روز ۵۰٪ و کمتر از ۳ روز قابل بازگشت نیست.',
    ],
    'strict' => [
        'label' => 'سخت‌گیرانه',
        'summary' => 'تا ۱۴ روز قبل از ورود کل اجاره‌بها برمی‌گردد؛ بین ۱۴ تا ۷ روز ۵۰٪ و کمتر از ۷ روز قابل بازگشت نیست.',
    ],
];

function cancellation_policy_key(array $villa): string
{
    $key = (string) ($villa['cancellationPolicy'] ?? 'moderate');
    return isset(CANCELLATION_POLICIES[$key]) ? $key : 'moderate';
}

/** درصد بازگشت اجاره‌بها بر اساس سیاست ویلا و روزهای باقی‌مانده تا ورود. */
function cancellation_refund_percent(string $policy, int $daysBefore): int
{
    $daysBefore = max(0, $daysBefore);
    switch ($policy) {
        case 'flexible':
            return $daysBefore >= 3 ? 100 : ($daysBefore >= 1 ? 50 : 0);
        case 'strict':
            return $daysBefore >= 14 ? 100 : ($daysBefore >= 7 ? 50 : 0);
        case 'moderate':
        default:
            return $daysBefore >= 7 ? 100 : ($daysBefore >= 3 ? 50 : 0);
    }
}

/** روزهای کامل باقی‌مانده تا ورود (به وقت تهران). */
function days_until_check_in(string $checkIn): int
{
    if ($checkIn === '') {
        return 0;
    }
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Tehran'));
    $start = new DateTimeImmutable($checkIn, new DateTimeZone('Asia/Tehran'));
    return (int) $today->diff($start)->format('%r%a');
}

function villa_rates(string $villaId): array
{
    $all = read_json_file(DATA_DIR . '/host_rates.json', []);
    $map = is_array($all) && is_array($all[$villaId] ?? null) ? $all[$villaId] : [];
    $out = [];
    foreach ($map as $date => $price) {
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && (int) $price > 0) {
            $out[$date] = (int) $price;
        }
    }
    ksort($out);
    return $out;
}

/** نرخ یک شب: نرخ خاص میزبان، وگرنه نرخ پایه با تخفیف و افزایش آخر هفته. */
function nightly_rate(array $villa, string $date, ?array $rates = null): int
{
    $rates ??= villa_rates((string) ($villa['id'] ?? ''));
    if (isset($rates[$date])) {
        return max(0, (int) $rates[$date]);
    }
    $price = max(0, (int) ($villa['price'] ?? 0));
    $discount = min(90, max(0, (int) ($villa['discount'] ?? 0)));
    $base = $discount > 0
        ? (int) (round(($price * (100 - $discount)) / 100 / 1000) * 1000)
        : $price;
    try {
        $dayOfWeek = (int) (new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('w');
    } catch (Exception $e) {
        return $base;
    }
    // چهارشنبه و پنجشنبه (۰ = یکشنبه) نرخ آخر هفته دارند؛ هم‌خوان با تقویم سایت.
    if ($dayOfWeek === 3 || $dayOfWeek === 4) {
        $base = (int) (round(($base * 1.2) / 1000) * 1000);
    }
    return $base;
}

/** مبلغ رزرو بر اساس نرخ هر شبِ همان تاریخ‌ها (شامل نرخ‌های خاص میزبان). */
function booking_amount_range(array $villa, string $checkIn, string $checkOut): array
{
    $rates = villa_rates((string) ($villa['id'] ?? ''));
    $utc = new DateTimeZone('UTC');
    $breakdown = [];
    $rent = 0;
    try {
        $start = new DateTimeImmutable($checkIn, $utc);
        $end = new DateTimeImmutable($checkOut, $utc);
    } catch (Exception $e) {
        $start = null;
        $end = null;
    }
    if ($start && $end) {
        for ($day = $start; $day < $end; $day = $day->modify('+1 day')) {
            $key = $day->format('Y-m-d');
            $price = nightly_rate($villa, $key, $rates);
            $breakdown[] = ['date' => $key, 'price' => $price];
            $rent += $price;
        }
    }
    $nights = count($breakdown);
    $commission = (int) (round(($rent * PLATFORM_COMMISSION_RATE) / 1000) * 1000);
    return [
        'perNight' => $nights > 0 ? (int) round($rent / $nights) : 0,
        'rent' => $rent,
        'fee' => 0,
        'commission' => $commission,
        'total' => $rent,
        'guestTotal' => $rent + $commission,
        'nights' => $nights,
        'breakdown' => $breakdown,
    ];
}

/* ------------------------------------------------------------------ */
/* چت داخلی مهمان و میزبان برای هر رزرو                                 */
/* ------------------------------------------------------------------ */

function booking_messages(string $code): array
{
    $all = read_json_file(DATA_DIR . '/messages.json', []);
    $list = is_array($all) && is_array($all[$code] ?? null) ? $all[$code] : [];
    return array_values(array_filter($list, 'is_array'));
}

function append_booking_message(string $code, array $message): array
{
    $all = read_json_file(DATA_DIR . '/messages.json', []);
    if (!is_array($all)) {
        $all = [];
    }
    $list = is_array($all[$code] ?? null) ? $all[$code] : [];
    $list[] = $message;
    $all[$code] = array_slice($list, -300);
    write_json_file(DATA_DIR . '/messages.json', $all);
    return $all[$code];
}

function clean_string($value, int $max = 5000): string
{
    if (is_int($value) || is_float($value)) {
        $value = (string) $value;
    }
    if (!is_string($value)) {
        return '';
    }
    $value = str_replace("\0", '', $value);
    return trim(mb_substr($value, 0, $max));
}

function json_list(array $value): bool
{
    return array_is_list($value);
}

/* ------------------------------------------------------------------ */
/* حساب‌های کاربری مهمان و میزبان                                      */
/* ------------------------------------------------------------------ */

function users(): array
{
    $list = read_json_file(DATA_DIR . '/users.json', []);
    return is_array($list) ? array_values($list) : [];
}

function save_users(array $list): void
{
    write_json_file(DATA_DIR . '/users.json', array_slice(array_values($list), -50000));
}

function user_index(array $list, string $id): int
{
    foreach ($list as $i => $user) {
        if ((string) ($user['id'] ?? '') === $id) {
            return (int) $i;
        }
    }
    return -1;
}

function find_user_by_phone(array $list, string $phone): ?array
{
    foreach ($list as $user) {
        if ((string) ($user['phone'] ?? '') === $phone) {
            return $user;
        }
    }
    return null;
}

function current_user(): ?array
{
    api_session();
    $uid = (string) ($_SESSION['vj_uid'] ?? '');
    if ($uid !== '') {
        foreach (users() as $user) {
            if ((string) ($user['id'] ?? '') === $uid) {
                return $user;
            }
        }
    }

    // اگر نشست PHP منقضی شده باشد، توکن ماندگار (یک ساله) دوباره نشست را می‌سازد.
    $token = (string) ($_COOKIE[REMEMBER_COOKIE] ?? '');
    if ($token === '') {
        return null;
    }
    $user = user_by_remember_token($token);
    if (!$user) {
        clear_remember_token();
        return null;
    }
    $_SESSION['vj_uid'] = (string) $user['id'];
    return $user;
}

function require_user(): array
{
    $user = current_user();
    if (!$user) {
        fail('برای انجام این کار باید وارد حساب کاربری شوید.', 401);
    }
    return $user;
}

function public_user(array $user): array
{
    return [
        'id' => (string) ($user['id'] ?? ''),
        'name' => (string) ($user['name'] ?? ''),
        'phone' => (string) ($user['phone'] ?? ''),
        'email' => (string) ($user['email'] ?? ''),
        'nationalId' => (string) ($user['nationalId'] ?? ''),
        'iban' => (string) ($user['iban'] ?? ''),
        'passport' => (string) ($user['passport'] ?? ''),
        'gender' => (string) ($user['gender'] ?? ''),
        'about' => (string) ($user['about'] ?? ''),
        'language' => (string) ($user['language'] ?? 'فارسی'),
        'avatar' => (string) ($user['avatar'] ?? ''),
        'docName' => (string) ($user['docName'] ?? ''),
        'host' => !empty($user['host']),
        'favorites' => is_array($user['favorites'] ?? null) ? array_values($user['favorites']) : [],
        'createdAt' => (string) ($user['createdAt'] ?? ''),
    ];
}

function normalize_phone($value): string
{
    // ارقام فارسی/عربی هم پذیرفته می‌شوند؛ کاربران ایرانی معمولاً با این ارقام تایپ می‌کنند.
    $value = strtr((string) $value, [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ]);
    return preg_replace('/\D/', '', $value);
}

/** شمارهٔ قابل استفاده در لینک tel: (ارقام لاتین با امکان + در ابتدا). */
function normalize_tel_href($value): string
{
    $digits = normalize_phone($value);
    if ($digits === '') {
        return '';
    }
    $plus = str_starts_with(trim((string) $value), '+') ? '+' : '';
    return $plus . $digits;
}

/* ------------------------------------------------------------------ */
/* ورود ماندگار (Remember Token، یک ساله)                              */
/* ------------------------------------------------------------------ */

const REMEMBER_COOKIE = 'vj_remember';
const REMEMBER_TTL = 31536000; // یک سال

function remember_tokens(): array
{
    $list = read_json_file(DATA_DIR . '/tokens.json', []);
    return is_array($list) ? $list : [];
}

function save_remember_tokens(array $list): void
{
    $now = time();
    $list = array_filter($list, fn ($row) => is_array($row) && (int) ($row['expires'] ?? 0) > $now);
    write_json_file(DATA_DIR . '/tokens.json', $list, false);
}

function remember_token_hash(string $token): string
{
    return hash('sha256', $token);
}

function remember_cookie_options(int $expires): array
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return [
        'expires' => $expires,
        'path' => '/',
        'httponly' => true,
        'secure' => $https,
        'samesite' => 'Lax',
    ];
}

/** ساخت توکن ماندگار یک‌ساله و ست کردن کوکی HttpOnly روی مرورگر کاربر. */
function issue_remember_token(array $user): string
{
    $token = bin2hex(random_bytes(32));
    $list = remember_tokens();
    $list[remember_token_hash($token)] = [
        'userId' => (string) ($user['id'] ?? ''),
        'expires' => time() + REMEMBER_TTL,
        'createdAt' => gmdate('c'),
        'agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160),
    ];
    save_remember_tokens($list);
    if (!headers_sent()) {
        setcookie(REMEMBER_COOKIE, $token, remember_cookie_options(time() + REMEMBER_TTL));
    }
    return $token;
}

function clear_remember_token(): void
{
    $raw = (string) ($_COOKIE[REMEMBER_COOKIE] ?? '');
    if ($raw !== '') {
        $list = remember_tokens();
        $hash = remember_token_hash($raw);
        if (isset($list[$hash])) {
            unset($list[$hash]);
            save_remember_tokens($list);
        }
    }
    if (!headers_sent()) {
        setcookie(REMEMBER_COOKIE, '', remember_cookie_options(time() - 3600));
    }
    unset($_COOKIE[REMEMBER_COOKIE]);
}

function user_by_remember_token(string $token): ?array
{
    $row = remember_tokens()[remember_token_hash($token)] ?? null;
    if (!is_array($row) || (int) ($row['expires'] ?? 0) < time()) {
        return null;
    }
    foreach (users() as $user) {
        if ((string) ($user['id'] ?? '') === (string) ($row['userId'] ?? '')) {
            return $user;
        }
    }
    return null;
}

function booking_owner(array $booking, array $user): bool
{
    // مالکیت فقط با شناسهٔ حساب تأییدشده تعیین می‌شود؛ تطبیق شمارهٔ خام امن نبود.
    return (string) ($booking['userId'] ?? '') !== ''
        && (string) $booking['userId'] === (string) ($user['id'] ?? '');
}

function my_booking_list(array $user): array
{
    $list = [];
    foreach (bookings() as $booking) {
        if (booking_owner($booking, $user)) {
            $list[] = $booking;
        }
    }
    usort($list, fn ($a, $b) => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
    return $list;
}

/** تاریخ‌های اشغال‌شدهٔ یک اقامتگاه: رزروهای فعال + تاریخ‌های مسدودشده توسط میزبان */
function blocked_dates(string $villaId): array
{
    $blocked = [];
    $utc = new DateTimeZone('UTC');
    foreach (bookings() as $booking) {
        if ((string) ($booking['villaId'] ?? '') !== $villaId) {
            continue;
        }
        // فقط رزروهای تأییدشده تاریخ را می‌بندند؛ درخواست‌های در انتظار می‌توانند هم‌زمان ثبت شوند
        // تا میزبان یکی را تأیید و بقیه را با دلیل لغو کند.
        if ((string) ($booking['status'] ?? 'pending') !== 'confirmed') {
            continue;
        }
        try {
            $start = new DateTimeImmutable((string) ($booking['checkIn'] ?? ''), $utc);
            $end = new DateTimeImmutable((string) ($booking['checkOut'] ?? ''), $utc);
        } catch (Exception $e) {
            continue;
        }
        for ($day = $start; $day < $end; $day = $day->modify('+1 day')) {
            $blocked[$day->format('Y-m-d')] = true;
        }
    }

    $hostBlocks = read_json_file(DATA_DIR . '/host_blocks.json', []);
    if (is_array($hostBlocks) && is_array($hostBlocks[$villaId] ?? null)) {
        foreach ($hostBlocks[$villaId] as $date) {
            if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $blocked[$date] = true;
            }
        }
    }

    $keys = array_keys($blocked);
    sort($keys);
    return $keys;
}

function villa_ids_of(array $villas, string $userId): array
{
    $ids = [];
    foreach ($villas as $villa) {
        if ((string) ($villa['hostId'] ?? '') === $userId) {
            $ids[(string) ($villa['id'] ?? '')] = true;
        }
    }
    return $ids;
}

function user_reviews(): array
{
    $list = read_json_file(DATA_DIR . '/user_reviews.json', []);
    return is_array($list) ? array_values($list) : [];
}

function save_user_reviews(array $list): void
{
    write_json_file(DATA_DIR . '/user_reviews.json', array_slice(array_values($list), -20000));
}
