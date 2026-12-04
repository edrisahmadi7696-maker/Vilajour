<?php
declare(strict_types=1);

/**
 * ورود و ثبت‌نام با کد یکبار مصرف پیامکی (OTP) و بازیابی رمز عبور با پیامک.
 *
 * تنظیمات پنل پیامک (کلید API، کد الگو و حالت آزمایشی) در `api/data/sms.json`
 * نگهداری می‌شود؛ این پوشه با .htaccess از دسترس وب بسته است و کلید هرگز
 * در پاسخ‌های عمومی سایت برنمی‌گردد.
 *
 * توسط index.php پس از lib.php بارگذاری می‌شود.
 */

if (!function_exists('fail')) {
    http_response_code(404);
    exit;
}

const OTP_TTL = 180;       // عمر هر کد (ثانیه)
const OTP_RETRY = 60;      // فاصلهٔ مجاز بین دو درخواست کد
const OTP_MAX_SENDS = 5;   // حداکثر ارسال کد برای یک شماره در هر ساعت
const OTP_MAX_TRIES = 5;   // حداکثر تلاش برای هر کد
const OTP_IP_LIMIT = 20;   // حداکثر درخواست کد از یک اتصال در هر ساعت

/* ------------------------------------------------------------------ */
/* تنظیمات سرویس پیامک                                                */
/* ------------------------------------------------------------------ */

function sms_config(): array
{
    $defaults = ['provider' => 'off', 'apiKey' => '', 'sender' => '', 'template' => '', 'devMode' => false];
    $stored = read_json_file(DATA_DIR . '/sms.json', []);
    return array_merge($defaults, is_array($stored) ? $stored : []);
}

function save_sms_config(array $config): void
{
    write_json_file(DATA_DIR . '/sms.json', $config, false);
}

/** نسخهٔ قابل نمایش تنظیمات؛ خود کلید API هرگز برگردانده نمی‌شود. */
function sms_public_config(array $config): array
{
    return [
        'provider' => (string) ($config['provider'] ?? 'off'),
        'hasKey' => (string) ($config['apiKey'] ?? '') !== '',
        'sender' => (string) ($config['sender'] ?? ''),
        'template' => (string) ($config['template'] ?? ''),
        'devMode' => !empty($config['devMode']),
        'updatedAt' => (string) ($config['updatedAt'] ?? ''),
    ];
}

function handle_sms_config_save(array $in): void
{
    require_admin();

    $provider = strtolower(clean_string($in['provider'] ?? 'off', 20));
    if (!in_array($provider, ['off', 'kavenegar', 'smsir', 'melipayamak'], true)) {
        fail('سرویس پیامک انتخاب‌شده معتبر نیست.', 422);
    }

    $current = sms_config();
    $apiKey = trim((string) ($in['apiKey'] ?? ''));
    if ($apiKey === '') {
        $apiKey = (string) ($current['apiKey'] ?? '');
    }

    $config = [
        'provider' => $provider,
        'apiKey' => clean_string($apiKey, 200),
        'sender' => clean_string($in['sender'] ?? '', 40),
        'template' => clean_string($in['template'] ?? '', 60),
        'devMode' => !empty($in['devMode']),
        'updatedAt' => gmdate('c'),
    ];
    save_sms_config($config);

    out(['ok' => true, 'config' => sms_public_config($config)]);
}

/* ------------------------------------------------------------------ */
/* ارسال پیامک                                                        */
/* ------------------------------------------------------------------ */

/** یک درخواست HTTP ساده؛ اگر curl نبود از stream استفاده می‌کند. */
function sms_http(string $url, string $method = 'GET', array $headers = [], ?string $body = null): array
{
    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        if ($handle === false) {
            return ['status' => 0, 'body' => '', 'error' => 'راه‌اندازی درخواست ممکن نشد.'];
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_CUSTOMREQUEST => $method,
        ]);
        if ($headers) {
            curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);
        }
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = (string) curl_error($handle);
        curl_close($handle);
        return ['status' => $status, 'body' => is_string($response) ? $response : '', 'error' => $error];
    }

    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body ?? '',
            'timeout' => 12,
            'ignore_errors' => true,
        ],
    ]);
    $response = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $match)) {
            $status = (int) $match[1];
        }
    }
    return [
        'status' => $status,
        'body' => is_string($response) ? $response : '',
        'error' => $response === false ? 'ارتباط با سرویس پیامک برقرار نشد.' : '',
    ];
}

/**
 * ارسال کد یکبار مصرف. ورودی: شمارهٔ نرمال‌شده و کد.
 * خروجی: ['ok' => bool, 'error' => string]
 */
function sms_send_otp(string $phone, string $code): array
{
    $config = sms_config();
    $provider = strtolower(trim((string) ($config['provider'] ?? 'off')));
    $key = trim((string) ($config['apiKey'] ?? ''));
    $template = trim((string) ($config['template'] ?? ''));

    if ($provider === '' || $provider === 'off' || $key === '' || $template === '') {
        // فقط زمان و شمارهٔ پوشانده‌شده ثبت می‌شود؛ خود کد هرگز در فایل نمی‌ماند.
        @file_put_contents(
            DATA_DIR . '/sms.log',
            gmdate('c') . "\t" . substr($phone, 0, 4) . '****' . substr($phone, -2) . "\tارسال نشد (سرویس تنظیم نشده)\n",
            FILE_APPEND | LOCK_EX,
        );
        return ['ok' => false, 'error' => 'سرویس پیامک هنوز در پنل مدیریت تنظیم نشده است.'];
    }

    switch ($provider) {
        case 'kavenegar':
            $url = 'https://api.kavenegar.com/v1/' . rawurlencode($key)
                . '/verify/lookup.json?receptor=' . rawurlencode($phone)
                . '&token=' . rawurlencode($code)
                . '&template=' . rawurlencode($template);
            $result = sms_http($url);
            break;

        case 'smsir':
            $payload = [
                'mobile' => $phone,
                'templateId' => (int) $template,
                'parameters' => [['name' => 'CODE', 'value' => $code]],
            ];
            $result = sms_http(
                'https://api.sms.ir/v1/send/verify',
                'POST',
                ['Content-Type: application/json', 'Accept: application/json', 'x-api-key: ' . $key],
                (string) json_encode($payload, JSON_UNESCAPED_UNICODE),
            );
            break;

        case 'melipayamak':
            $payload = ['bodyId' => (int) $template, 'to' => $phone, 'args' => [$code]];
            $result = sms_http(
                'https://console.melipayamak.com/api/send/shared/' . rawurlencode($key),
                'POST',
                ['Content-Type: application/json', 'Accept: application/json'],
                (string) json_encode($payload, JSON_UNESCAPED_UNICODE),
            );
            break;

        default:
            return ['ok' => false, 'error' => 'سرویس پیامک انتخاب‌شده پشتیبانی نمی‌شود.'];
    }

    if ($result['error'] !== '') {
        return ['ok' => false, 'error' => 'ارسال پیامک ناموفق بود: ' . $result['error']];
    }
    if ($result['status'] < 200 || $result['status'] >= 300) {
        return ['ok' => false, 'error' => 'سرویس پیامک خطا برگرداند (کد ' . $result['status'] . ').'];
    }

    $decoded = json_decode((string) $result['body'], true);
    if ($provider === 'kavenegar' && is_array($decoded)) {
        $status = (int) ($decoded['return']['status'] ?? 200);
        if ($status !== 200) {
            return ['ok' => false, 'error' => 'کاوه‌نگار: ' . (string) ($decoded['return']['message'] ?? 'خطای نامشخص')];
        }
    }
    if ($provider === 'smsir' && is_array($decoded)) {
        $status = (int) ($decoded['status'] ?? 1);
        if ($status !== 1) {
            return ['ok' => false, 'error' => 'sms.ir: ' . (string) ($decoded['message'] ?? 'خطای نامشخص')];
        }
    }

    return ['ok' => true, 'error' => ''];
}

function handle_sms_test(array $in): void
{
    require_admin();

    $phone = normalize_phone($in['phone'] ?? '');
    if (!preg_match('/^09\d{9}$/', $phone)) {
        fail('شماره موبایل معتبر وارد کنید. نمونه: ۰۹۱۲۳۴۵۶۷۸۹', 422);
    }

    $result = sms_send_otp($phone, (string) random_int(100000, 999999));
    if (!$result['ok']) {
        fail((string) ($result['error'] ?? 'ارسال پیامک ناموفق بود.'), 503);
    }
    out(['ok' => true, 'message' => 'پیامک آزمایشی ارسال شد.']);
}

/* ------------------------------------------------------------------ */
/* ذخیره‌سازی کدها و محدودیت نرخ                                       */
/* ------------------------------------------------------------------ */

function otp_records(): array
{
    $list = read_json_file(DATA_DIR . '/otp.json', []);
    return is_array($list) ? $list : [];
}

function save_otp_records(array $list): void
{
    write_json_file(DATA_DIR . '/otp.json', $list, false);
}

function otp_key(string $phone, string $purpose): string
{
    return $purpose . ':' . $phone;
}

function otp_prune(array $list): array
{
    $now = time();
    return array_filter($list, fn ($row) => is_array($row) && (int) ($row['expires'] ?? 0) + 3600 > $now);
}

/** تاریخچهٔ ارسال کد برای هر شماره (برای محدودیت ساعت و فاصلهٔ ارسال). */
function otp_sends(): array
{
    $log = read_json_file(DATA_DIR . '/sms-sends.json', []);
    return is_array($log) ? $log : [];
}

function otp_send_marks(string $phone): array
{
    $now = time();
    $marks = (array) (otp_sends()[$phone] ?? []);
    return array_values(array_filter($marks, fn ($time) => (int) $time > $now - 3600));
}

function otp_last_send(string $phone): int
{
    $marks = otp_send_marks($phone);
    return $marks ? (int) max(array_map('intval', $marks)) : 0;
}

function otp_send_count(string $phone): int
{
    return count(otp_send_marks($phone));
}

function otp_send_mark(string $phone): void
{
    $log = otp_sends();
    $marks = otp_send_marks($phone);
    $marks[] = time();
    $log[$phone] = $marks;

    $now = time();
    foreach ($log as $key => $list) {
        $fresh = array_values(array_filter((array) $list, fn ($time) => (int) $time > $now - 3600));
        if (!$fresh) {
            unset($log[$key]);
        } else {
            $log[$key] = $fresh;
        }
    }
    write_json_file(DATA_DIR . '/sms-sends.json', $log, false);
}

function otp_ip_mark(): void
{
    $all = read_json_file(DATA_DIR . '/otp-ip.json', []);
    $all = is_array($all) ? $all : [];
    $ip = client_ip();
    $now = time();
    $hits = array_values(array_filter((array) ($all[$ip] ?? []), fn ($time) => (int) $time > $now - 3600));
    $hits[] = $now;
    $all[$ip] = $hits;
    foreach ($all as $key => $list) {
        if (!is_array($list) || !$list) {
            unset($all[$key]);
        }
    }
    write_json_file(DATA_DIR . '/otp-ip.json', $all, false);
}

function otp_ip_limit_reached(): bool
{
    $all = read_json_file(DATA_DIR . '/otp-ip.json', []);
    $hits = (array) (is_array($all) ? ($all[client_ip()] ?? []) : []);
    $now = time();
    $recent = array_filter($hits, fn ($time) => (int) $time > $now - 3600);
    return count($recent) >= OTP_IP_LIMIT;
}

/* ------------------------------------------------------------------ */
/* درخواست کد                                                          */
/* ------------------------------------------------------------------ */

function handle_otp_request(array $in): void
{
    require_csrf();

    $phone = normalize_phone($in['phone'] ?? '');
    if (!preg_match('/^09\d{9}$/', $phone)) {
        fail('شماره موبایل معتبر وارد کنید. نمونه: ۰۹۱۲۳۴۵۶۷۸۹', 422);
    }
    $purpose = ($in['purpose'] ?? 'login') === 'reset' ? 'reset' : 'login';
    $user = find_user_by_phone(users(), $phone);
    if ($purpose === 'reset' && !$user) {
        fail('حسابی با این شماره پیدا نشد؛ ابتدا با همین شماره ثبت‌نام کنید.', 404);
    }

    $now = time();
    $last = otp_last_send($phone);
    if ($last > 0 && $now - $last < OTP_RETRY) {
        $wait = OTP_RETRY - ($now - $last);
        fail(
            'کمی صبر کنید؛ ' . $wait . ' ثانیه دیگر می‌توانید کد جدید بگیرید.',
            429,
            ['retryAfter' => $wait],
        );
    }
    if (otp_send_count($phone) >= OTP_MAX_SENDS) {
        fail('برای این شماره تعداد درخواست کد زیاد بوده است؛ یک ساعت دیگر تلاش کنید.', 429);
    }
    if (otp_ip_limit_reached()) {
        fail('تعداد درخواست کد از این اتصال زیاد بوده است؛ کمی بعد دوباره تلاش کنید.', 429);
    }

    $code = (string) random_int(100000, 999999);
    $salt = bin2hex(random_bytes(8));
    $list = otp_prune(otp_records());
    $key = otp_key($phone, $purpose);
    $list[$key] = [
        'phone' => $phone,
        'purpose' => $purpose,
        'hash' => hash('sha256', $salt . $code),
        'salt' => $salt,
        'expires' => $now + OTP_TTL,
        'sentAt' => $now,
        'tries' => 0,
        'ip' => client_ip(),
        'createdAt' => gmdate('c'),
    ];
    save_otp_records($list);
    otp_send_mark($phone);
    otp_ip_mark();

    $sent = sms_send_otp($phone, $code);
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $isLocal = in_array($remote, ['127.0.0.1', '::1'], true);
    // حالت آزمایشی فقط روی localhost کد را برمی‌گرداند؛ روی سرور واقعی هرگز.
    $devMode = !empty(sms_config()['devMode']) && $isLocal;
    if (!$sent['ok'] && !$devMode) {
        fail((string) ($sent['error'] ?? 'ارسال پیامک ناموفق بود.'), 503);
    }

    out([
        'ok' => true,
        'expiresIn' => OTP_TTL,
        'retryAfter' => OTP_RETRY,
        'sent' => (bool) $sent['ok'],
        // فقط در حالت آزمایشی (که مدیر در پنل روشن می‌کند) کد در پاسخ می‌آید
        'devCode' => $devMode ? $code : null,
        'message' => $sent['ok']
            ? 'کد تأیید به شمارهٔ شما پیامک شد.'
            : (string) ($sent['error'] ?? 'پیامک ارسال نشد.'),
    ]);
}

/* ------------------------------------------------------------------ */
/* بررسی کد و ورود                                                     */
/* ------------------------------------------------------------------ */

function handle_otp_verify(array $in): void
{
    require_csrf();
    throttle_check();

    $phone = normalize_phone($in['phone'] ?? '');
    $code = preg_replace('/\D/', '', (string) ($in['code'] ?? '')) ?? '';
    $purpose = ($in['purpose'] ?? 'login') === 'reset' ? 'reset' : 'login';

    if (!preg_match('/^09\d{9}$/', $phone)) {
        fail('شماره موبایل معتبر وارد کنید.', 422);
    }
    if (strlen($code) !== 6) {
        fail('کد ۶ رقمی پیامک‌شده را وارد کنید.', 422);
    }

    $list = otp_prune(otp_records());
    $key = otp_key($phone, $purpose);
    $record = $list[$key] ?? null;

    if (!is_array($record)) {
        fail('کدی برای این شماره ثبت نشده است؛ دوباره درخواست کد بدهید.', 422);
    }
    if ((int) ($record['expires'] ?? 0) < time()) {
        unset($list[$key]);
        save_otp_records($list);
        fail('کد منقضی شده است؛ کد جدید بگیرید.', 422);
    }
    if ((int) ($record['tries'] ?? 0) >= OTP_MAX_TRIES) {
        unset($list[$key]);
        save_otp_records($list);
        fail('تعداد تلاش‌های اشتباه زیاد بود؛ کد جدید بگیرید.', 429);
    }

    $expected = hash('sha256', (string) ($record['salt'] ?? '') . $code);
    if (!hash_equals((string) ($record['hash'] ?? ''), $expected)) {
        $list[$key]['tries'] = (int) ($record['tries'] ?? 0) + 1;
        save_otp_records($list);
        throttle_mark(false);
        fail('کد وارد شده درست نیست.', 422);
    }

    unset($list[$key]);
    save_otp_records($list);
    throttle_mark(true);

    $allUsers = users();
    $user = find_user_by_phone($allUsers, $phone);
    $created = false;

    if ($purpose === 'reset') {
        if (!$user) {
            fail('حسابی با این شماره پیدا نشد.', 404);
        }
        $password = (string) ($in['password'] ?? '');
        if (mb_strlen($password) < 6) {
            fail('رمز عبور جدید باید حداقل ۶ کاراکتر باشد.', 422);
        }
        $index = user_index($allUsers, (string) $user['id']);
        $allUsers[$index]['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        $allUsers[$index]['updatedAt'] = gmdate('c');
        save_users($allUsers);
        $user = $allUsers[$index];
    } elseif (!$user) {
        $name = clean_string($in['name'] ?? '', 80);
        if (mb_strlen($name) < 3) {
            $name = 'کاربر ویلاجور';
        }
        $user = [
            'id' => 'u-' . bin2hex(random_bytes(6)),
            'name' => $name,
            'phone' => $phone,
            'email' => '',
            'password_hash' => '',
            'favorites' => [],
            'host' => false,
            'createdAt' => gmdate('c'),
            'updatedAt' => gmdate('c'),
        ];
        $allUsers[] = $user;
        save_users($allUsers);
        $created = true;
    }

    session_regenerate_id(true);
    $_SESSION['vj_uid'] = (string) $user['id'];
    // رزروهای قدیمی فقط با شماره به حساب وصل نمی‌شوند؛ تطبیق شمارهٔ خام راه حساب‌ربایی بود.
    issue_remember_token($user);

    out([
        'ok' => true,
        'user' => public_user($user),
        'csrf' => csrf_token(),
        'created' => $created,
    ]);
}
