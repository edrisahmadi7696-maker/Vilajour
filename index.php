<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/users.php';
require __DIR__ . '/otp.php';

api_session();

$action = isset($_GET['action']) ? clean_string($_GET['action'], 40) : 'content';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method === 'GET') {
    switch ($action) {
        case 'content':
            $content = content();
            if (!is_admin()) {
                $content['villas'] = array_values(array_filter(
                    $content['villas'] ?? [],
                    fn ($villa) => ($villa['status'] ?? 'active') !== 'pending'
                ));
            }
            $payload = json_encode(['ok' => true, 'content' => $content, 'version' => API_VERSION], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $etag = '"' . hash('sha256', (string) $payload) . '"';
            header('Content-Type: application/json; charset=utf-8');
            // پاسخ مدیر ویلاهای pending را هم دارد؛ هرگز در کش مشترک ذخیره نشود.
            header('Cache-Control: ' . (is_admin() ? 'private, no-store' : 'public, max-age=30'));
            header('ETag: ' . $etag);
            if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
                http_response_code(304);
                exit;
            }
            echo $payload;
            exit;
        case 'session':
            out([
                'ok' => true,
                'setupRequired' => !auth_configured(),
                'authenticated' => is_admin(),
                'csrf' => csrf_token(),
                'username' => $_SESSION['vj_user'] ?? null,
                'totpEnabled' => !empty(auth_record()['totp_secret']),
                'user' => ($user = current_user()) ? public_user($user) : null,
                'version' => API_VERSION,
            ]);
            break;
        case 'bookings':
            require_admin(false);
            out(['ok' => true, 'bookings' => bookings()]);
            break;
        case 'sms_config':
            require_admin(false);
            out(['ok' => true, 'config' => sms_public_config(sms_config())]);
            break;
        case 'availability':
            $villaId = clean_string($_GET['villaId'] ?? '', 40);
            if ($villaId === '') {
                // فهرست کامل روزهای مسدود؛ برای فیلترکردن نتایج جست‌وجو بر اساس تاریخ.
                $map = [];
                $content = content();
                foreach (($content['villas'] ?? []) as $villa) {
                    $id = (string) ($villa['id'] ?? '');
                    if ($id !== '') {
                        $map[$id] = blocked_dates($id);
                    }
                }
                out(['ok' => true, 'blocked' => $map]);
            }
            out([
                'ok' => true,
                'villaId' => $villaId,
                'blocked' => blocked_dates($villaId),
                'rates' => villa_rates($villaId),
            ]);
            break;
        case 'booking_by_code':
            $code = clean_string($_GET['code'] ?? '', 40);
            $token = clean_string($_SERVER['HTTP_X_BOOKING_TOKEN'] ?? ($_GET['token'] ?? ''), 80);
            $user = current_user();
            foreach (bookings() as $booking) {
                if ((string) ($booking['code'] ?? '') !== $code) {
                    continue;
                }
                $isOwner = $user && booking_owner($booking, $user);
                $hasToken = $token !== '' && hash_equals((string) ($booking['accessToken'] ?? ''), $token);
                if (!$isOwner && !$hasToken) {
                    break;
                }
                unset($booking['accessToken']);
                out(['ok' => true, 'booking' => $booking]);
            }
            fail('رزروی با این کد پیدا نشد.', 404);
            break;
        case 'my_bookings':
            $user = require_user();
            $list = array_map(function ($booking) {
                unset($booking['accessToken']);
                return $booking;
            }, my_booking_list($user));
            out(['ok' => true, 'bookings' => $list]);
            break;
        case 'my_reviews':
            $user = require_user();
            $list = array_values(array_filter(
                user_reviews(),
                fn ($review) => (string) ($review['userId'] ?? '') === (string) $user['id']
            ));
            out(['ok' => true, 'reviews' => array_reverse($list)]);
            break;
        case 'reviews':
            $villaId = clean_string($_GET['villaId'] ?? '', 40);
            $list = array_values(array_filter(
                user_reviews(),
                fn ($review) => $villaId === '' || (string) ($review['villaId'] ?? '') === $villaId
            ));
            out(['ok' => true, 'reviews' => array_reverse($list)]);
            break;
        case 'host_overview':
            $user = require_user();
            out(host_overview($user));
            break;
        case 'host_villa_get':
            $user = require_user();
            out(['ok' => true, 'villa' => host_owned_villa($user, clean_string($_GET['id'] ?? '', 40))]);
            break;
        case 'payment_info':
            // اطلاعات لازم برای پرداخت اجاره به میزبان و کارمزد به سایت.
            $villaId = clean_string($_GET['villaId'] ?? '', 40);
            $settings = content()['settings'] ?? [];
            $hostIban = '';
            $hostName = '';
            foreach (content()['villas'] ?? [] as $villa) {
                if ((string) ($villa['id'] ?? '') !== $villaId) {
                    continue;
                }
                if (!empty($villa['hostId'])) {
                    foreach (users() as $hostUser) {
                        if ((string) ($hostUser['id'] ?? '') === (string) $villa['hostId']) {
                            $hostIban = (string) ($hostUser['iban'] ?? '');
                            $hostName = (string) ($hostUser['name'] ?? '');
                            break;
                        }
                    }
                }
                break;
            }
            out([
                'ok' => true,
                'hostIban' => $hostIban,
                'hostName' => $hostName,
                'platformIban' => (string) ($settings['platformIban'] ?? ''),
                'platformAccountName' => (string) ($settings['platformAccountName'] ?? ''),
                'commissionRate' => PLATFORM_COMMISSION_RATE,
            ]);
            break;
        case 'booking_messages':
            $code = clean_string($_GET['code'] ?? '', 40);
            $token = clean_string($_SERVER['HTTP_X_BOOKING_TOKEN'] ?? ($_GET['token'] ?? ''), 80);
            out(['ok' => true, 'messages' => booking_chat_messages($code, $token), 'role' => booking_chat_role($code, $token)]);
            break;
        case 'quote':
            $villaId = clean_string($_GET['villaId'] ?? '', 40);
            $nights = max(1, min(60, (int) ($_GET['nights'] ?? 0)));
            $checkIn = normalize_date($_GET['checkIn'] ?? '');
            $checkOut = normalize_date($_GET['checkOut'] ?? '');
            foreach (content()['villas'] ?? [] as $candidate) {
                if ((string) ($candidate['id'] ?? '') === $villaId && (string) ($candidate['status'] ?? 'active') === 'active') {
                    if ($checkIn !== '' && $checkOut !== '' && $checkOut > $checkIn) {
                        out(['ok' => true, 'amount' => booking_amount_range($candidate, $checkIn, $checkOut)]);
                    }
                    out(['ok' => true, 'amount' => booking_amount($candidate, $nights)]);
                }
            }
            fail('اقامتگاه مورد نظر یافت نشد.', 404);
            break;
        default:
            fail('درخواست ناشناخته است.', 404);
    }
}

if ($method !== 'POST') {
    fail('متد درخواست مجاز نیست.', 405);
}

// همهٔ درخواست‌های تغییردهنده سریالی اجرا می‌شوند تا read-modify-write داده گم نشود.
acquire_write_lock();

if ($action === 'upload') {
    $uploader = current_user();
    if (!is_admin() && !($uploader && !empty($uploader['host']))) {
        fail('برای بارگذاری تصویر باید میزبان یا مدیر باشید.', 403);
    }
    handle_upload();
}

$in = read_body();

switch ($action) {
    case 'setup':
        handle_setup($in);
        break;

    case 'login':
        handle_login($in);
        break;

    case 'totp_setup':
        require_admin();
        handle_totp_setup();
        break;

    case 'totp_enable':
        require_admin();
        handle_totp_enable($in);
        break;

    case 'totp_disable':
        require_admin();
        handle_totp_disable($in);
        break;

    case 'logout':
        require_admin();
        unset($_SESSION['vj_admin'], $_SESSION['vj_user']);
        out(['ok' => true]);
        break;

    case 'user_register':
        handle_user_register($in);
        break;

    case 'user_login':
        handle_user_login($in);
        break;

    case 'otp_request':
        handle_otp_request($in);
        break;

    case 'otp_verify':
        handle_otp_verify($in);
        break;

    case 'sms_config_save':
        handle_sms_config_save($in);
        break;

    case 'sms_test':
        handle_sms_test($in);
        break;

    case 'user_logout':
        clear_remember_token();
        unset($_SESSION['vj_uid']);
        out(['ok' => true]);
        break;

    case 'profile_save':
        handle_profile_save($in);
        break;

    case 'user_password':
        handle_user_password($in);
        break;

    case 'user_delete':
        handle_user_delete($in);
        break;

    case 'favorite_toggle':
        handle_favorite_toggle($in);
        break;

    case 'review_add':
        handle_review_add($in);
        break;

    case 'booking_cancel':
        handle_booking_cancel($in);
        break;

    case 'booking_commission_pay':
        handle_booking_commission_pay($in);
        break;

    case 'booking_message':
        handle_booking_message($in);
        break;

    case 'booking_commission_confirm':
        require_admin();
        handle_booking_commission_confirm($in);
        break;

    case 'host_villa_create':
        handle_host_villa_create($in);
        break;

    case 'host_block':
        handle_host_block($in);
        break;

    case 'host_villa_update':
        handle_host_villa_update($in);
        break;

    case 'host_villa_status':
        handle_host_villa_status($in);
        break;

    case 'host_villa_delete':
        handle_host_villa_delete($in);
        break;

    case 'host_rates_save':
        handle_host_rates_save($in);
        break;

    case 'host_booking_status':
        handle_host_booking_status($in);
        break;

    case 'change_password':
        require_admin();
        handle_change_password($in);
        break;

    case 'booking':
        handle_new_booking($in);
        break;

    case 'save':
        require_admin();
        handle_save_collection($in);
        break;

    case 'save_site':
        require_admin();
        handle_save_site($in);
        break;

    case 'booking_status':
        require_admin();
        handle_booking_status($in);
        break;

    case 'booking_delete':
        require_admin();
        handle_booking_delete($in);
        break;

    default:
        fail('عملیات ناشناخته است.', 404);
}

/* ------------------------------------------------------------------ */

function handle_setup(array $in): void
{
    if (auth_configured()) {
        fail('پنل مدیریت قبلاً راه‌اندازی شده است.', 409);
    }
    if (!setup_allowed()) {
        fail('راه‌اندازی پنل قفل است. برای فعال‌سازی، یک فایل خالی با نام setup.allow داخل پوشهٔ دادهٔ خصوصی پنل (vilajour-data، کنار public_html) بسازید، نصب را انجام دهید و بعد فایل را حذف کنید.', 403);
    }
    $username = clean_string($in['username'] ?? 'admin', 40);
    if (!preg_match('/^[A-Za-z0-9_.-]{3,40}$/', $username)) {
        fail('نام کاربری باید ۳ تا ۴۰ کاراکتر و شامل حروف لاتین، عدد، نقطه یا خط تیره باشد.');
    }
    $password = (string) ($in['password'] ?? '');
    if (mb_strlen($password) < 8) {
        fail('رمز عبور باید حداقل ۸ کاراکتر باشد.');
    }
    write_json_file(DATA_DIR . '/auth.json', [
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'authVersion' => 1,
        'createdAt' => gmdate('c'),
        'updatedAt' => gmdate('c'),
    ], false);

    session_regenerate_id(true);
    $_SESSION['vj_admin'] = true;
    $_SESSION['vj_user'] = $username;
    $_SESSION['vj_auth_version'] = 1;

    out(['ok' => true, 'authenticated' => true, 'username' => $username, 'csrf' => csrf_token()]);
}

function handle_login(array $in): void
{
    if (!auth_configured()) {
        fail('پنل هنوز راه‌اندازی نشده است.', 409, ['setupRequired' => true]);
    }
    throttle_check();

    $username = clean_string($in['username'] ?? '', 40);
    $password = (string) ($in['password'] ?? '');
    $auth = auth_record();

    $ok = $username === (string) ($auth['username'] ?? '')
        && password_verify($password, (string) ($auth['password_hash'] ?? ''));

    if (!$ok) {
        throttle_mark(false);
        fail('نام کاربری یا رمز عبور اشتباه است.', 401);
    }

    // ورود دومرحله‌ای: اگر فعال باشد، کد ۶ رقمی یا کد بازیابی الزامی است.
    if (!empty($auth['totp_secret'])) {
        $code = clean_string($in['code'] ?? '', 20);
        if ($code === '') {
            fail('کد ورود دومرحله‌ای را وارد کنید.', 401, ['totpRequired' => true]);
        }
        $recoveryUsed = null;
        if (!totp_verify((string) $auth['totp_secret'], $code)) {
            $hashes = is_array($auth['recovery_hashes'] ?? null) ? $auth['recovery_hashes'] : [];
            $recoveryUsed = totp_recovery_match($hashes, $code);
            if ($recoveryUsed === null) {
                throttle_mark(false);
                audit_log('admin_login_2fa_failed', ['username' => $username]);
                fail('کد ورود دومرحله‌ای نادرست است.', 401, ['totpRequired' => true]);
            }
            array_splice($auth['recovery_hashes'], $recoveryUsed, 1);
            $auth['updatedAt'] = gmdate('c');
            write_json_file(DATA_DIR . '/auth.json', $auth);
            audit_log('admin_recovery_code_used', ['remaining' => count($auth['recovery_hashes'])]);
        }
    }

    session_regenerate_id(true);
    $_SESSION['vj_admin'] = true;
    $_SESSION['vj_user'] = $username;
    $_SESSION['vj_auth_version'] = (int) ($auth['authVersion'] ?? 1);
    throttle_mark(true);
    audit_log('admin_login', ['username' => $username]);

    out(['ok' => true, 'authenticated' => true, 'username' => $username, 'csrf' => csrf_token()]);
}

function handle_totp_setup(): void
{
    $auth = auth_record();
    if (!empty($auth['totp_secret'])) {
        fail('ورود دومرحله‌ای از قبل فعال است.', 409);
    }
    $secret = totp_new_secret();
    $auth['totpPending'] = $secret;
    $auth['totpPendingAt'] = gmdate('c');
    $auth['updatedAt'] = gmdate('c');
    write_json_file(DATA_DIR . '/auth.json', $auth, true);
    audit_log('admin_totp_setup');
    out([
        'ok' => true,
        'secret' => $secret,
        'uri' => totp_uri($secret, (string) ($auth['username'] ?? 'admin')),
        'digits' => 6,
        'period' => 30,
    ]);
}

function handle_totp_enable(array $in): void
{
    $code = (string) ($in['code'] ?? '');
    $auth = auth_record();
    if (!empty($auth['totp_secret'])) {
        fail('ورود دومرحله‌ای از قبل فعال است.', 409);
    }
    $pending = (string) ($auth['totpPending'] ?? '');
    if ($pending === '') {
        fail('ابتدا کلید ورود دومرحله‌ای را بسازید.', 409);
    }
    $startedAt = (int) strtotime((string) ($auth['totpPendingAt'] ?? ''));
    if ($startedAt > 0 && time() - $startedAt > 1800) {
        fail('مهلت راه‌اندازی تمام شده است؛ دوباره شروع کنید.', 409);
    }
    if (!totp_verify($pending, $code)) {
        fail('کد ۶ رقمی درست نیست. ساعت گوشی را بررسی کنید و دوباره تلاش کنید.', 422);
    }

    $codes = [];
    $hashes = [];
    for ($i = 0; $i < 8; $i++) {
        $raw = strtoupper(bin2hex(random_bytes(4)));
        $pretty = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
        $codes[] = $pretty;
        $hashes[] = password_hash(str_replace('-', '', $pretty), PASSWORD_DEFAULT);
    }

    $auth['totp_secret'] = $pending;
    $auth['recovery_hashes'] = $hashes;
    $auth['totpEnabledAt'] = gmdate('c');
    $auth['updatedAt'] = gmdate('c');
    // نشست‌های قبلی باطل می‌شوند تا فقط نشست فعلی (که 2FA را تأیید کرده) معتبر بماند.
    $auth['authVersion'] = (int) ($auth['authVersion'] ?? 1) + 1;
    unset($auth['totpPending'], $auth['totpPendingAt']);
    write_json_file(DATA_DIR . '/auth.json', $auth, true);
    $_SESSION['vj_auth_version'] = (int) $auth['authVersion'];
    audit_log('admin_totp_enabled');

    out(['ok' => true, 'enabled' => true, 'recoveryCodes' => $codes]);
}

function handle_totp_disable(array $in): void
{
    $auth = auth_record();
    if (empty($auth['totp_secret'])) {
        fail('ورود دومرحله‌ای فعال نیست.', 409);
    }
    if (!password_verify((string) ($in['password'] ?? ''), (string) ($auth['password_hash'] ?? ''))) {
        fail('رمز عبور درست نیست.', 422);
    }
    $code = (string) ($in['code'] ?? '');
    $recoveryUsed = null;
    $valid = totp_verify((string) $auth['totp_secret'], $code);
    if (!$valid) {
        $hashes = is_array($auth['recovery_hashes'] ?? null) ? $auth['recovery_hashes'] : [];
        $recoveryUsed = totp_recovery_match($hashes, $code);
        $valid = $recoveryUsed !== null;
    }
    if (!$valid) {
        fail('کد ورود دومرحله‌ای یا کد بازیابی درست نیست.', 422);
    }

    unset($auth['totp_secret'], $auth['recovery_hashes'], $auth['totpEnabledAt'], $auth['totpPending'], $auth['totpPendingAt']);
    $auth['updatedAt'] = gmdate('c');
    // سایر نشست‌ها با تغییر تنظیمات امنیتی باطل می‌شوند.
    $auth['authVersion'] = (int) ($auth['authVersion'] ?? 1) + 1;
    write_json_file(DATA_DIR . '/auth.json', $auth, true);
    $_SESSION['vj_auth_version'] = (int) $auth['authVersion'];
    audit_log('admin_totp_disabled');

    out(['ok' => true, 'enabled' => false]);
}

function handle_change_password(array $in): void
{
    $current = (string) ($in['current'] ?? '');
    $next = (string) ($in['password'] ?? '');
    $auth = auth_record();

    if (!password_verify($current, (string) ($auth['password_hash'] ?? ''))) {
        fail('رمز عبور فعلی درست نیست.', 422);
    }
    if (mb_strlen($next) < 8) {
        fail('رمز عبور جدید باید حداقل ۸ کاراکتر باشد.');
    }
    $auth['password_hash'] = password_hash($next, PASSWORD_DEFAULT);
    $auth['authVersion'] = (int) ($auth['authVersion'] ?? 1) + 1;
    $auth['updatedAt'] = gmdate('c');
    write_json_file(DATA_DIR . '/auth.json', $auth, true);
    // نشست فعلی معتبر می‌ماند؛ بقیهٔ نشست‌ها با نسخهٔ قدیمی باطل می‌شوند.
    $_SESSION['vj_auth_version'] = (int) $auth['authVersion'];
    audit_log('admin_password_change');
    out(['ok' => true]);
}

function handle_new_booking(array $in): void
{
    require_csrf();

    $villaId = clean_string($in['villaId'] ?? '', 40);
    $content = content();
    $villa = null;
    foreach ($content['villas'] as $candidate) {
        if ((string) ($candidate['id'] ?? '') === $villaId) {
            $villa = $candidate;
            break;
        }
    }
    if (!$villa || (string) ($villa['status'] ?? 'active') !== 'active') {
        fail('اقامتگاه مورد نظر یافت نشد.', 404);
    }

    // ورودی می‌تواند ISO کامل باشد؛ فقط بخش تاریخ (به وقت محلی کاربر) استفاده می‌شود.
    $checkIn = normalize_date($in['checkIn'] ?? '');
    $checkOut = normalize_date($in['checkOut'] ?? '');
    $dateOk = $checkIn !== '' && $checkOut !== ''
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkIn)
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkOut)
        && checkdate((int) substr($checkIn, 5, 2), (int) substr($checkIn, 8, 2), (int) substr($checkIn, 0, 4))
        && checkdate((int) substr($checkOut, 5, 2), (int) substr($checkOut, 8, 2), (int) substr($checkOut, 0, 4));
    if (!$dateOk || $checkOut <= $checkIn) {
        fail('تاریخ ورود و خروج معتبر نیست.');
    }
    if ($checkIn < today_tehran()) {
        fail('تاریخ ورود نمی‌تواند در گذشته باشد.');
    }
    $nights = (int) round((strtotime($checkOut) - strtotime($checkIn)) / 86400);
    if ($nights < 1 || $nights > 60) {
        fail('مدت اقامت باید بین ۱ تا ۶۰ شب باشد.');
    }

    $minNights = (int) ($villa['minNights'] ?? 0);
    if ($minNights > 1 && $nights < $minNights) {
        fail('حداقل مدت اقامت در این اقامتگاه ' . $minNights . ' شب است.');
    }

    $blocked = array_flip(blocked_dates($villaId));
    $utc = new DateTimeZone('UTC');
    for ($day = new DateTimeImmutable($checkIn, $utc); $day < new DateTimeImmutable($checkOut, $utc); $day = $day->modify('+1 day')) {
        if (isset($blocked[$day->format('Y-m-d')])) {
            fail('بخشی از این بازه قبلاً رزرو یا مسدود شده است؛ تاریخ دیگری انتخاب کنید.', 409);
        }
    }

    // درخواست‌های در انتظار هم بازه را موقتاً نگه می‌دارند تا دو مهمان همزمان ثبت نکنند.
    foreach (bookings() as $other) {
        if ((string) ($other['villaId'] ?? '') !== $villaId) {
            continue;
        }
        if (!in_array((string) ($other['status'] ?? 'pending'), ['pending', 'confirmed'], true)) {
            continue;
        }
        if ($checkIn < (string) ($other['checkOut'] ?? '') && (string) ($other['checkIn'] ?? '') < $checkOut) {
            fail('برای این تاریخ‌ها درخواست دیگری در حال بررسی است؛ تاریخ دیگری انتخاب کنید.', 409);
        }
    }

    $guests = (int) ($in['guests'] ?? 0);
    $capacity = (int) ($villa['capacity'] ?? 0);
    if ($guests < 1) {
        $guests = 1;
    }
    if ($capacity > 0 && $guests > $capacity) {
        $guests = $capacity;
    }

    $name = clean_string($in['name'] ?? '', 80);
    if (mb_strlen($name) < 3) {
        fail('نام مهمان اصلی را کامل وارد کنید.');
    }
    $phone = normalize_phone($in['phone'] ?? '');
    if (!preg_match('/^09\d{9}$/', $phone)) {
        fail('شماره موبایل معتبر نیست.');
    }
    // دو روش پرداخت اجاره: واریز به شبای میزبان یا پرداخت در محل.
    // کارمزد ۷٪ سایت جدا از اجاره است و مهمان آن را بعد از تأیید میزبان می‌پردازد.
    $payment = ($in['payment'] ?? '') === 'transfer' ? 'transfer' : 'onsite';
    $note = clean_string($in['note'] ?? '', 400);
    $amount = booking_amount_range($villa, $checkIn, $checkOut);
    $total = $amount['total'];

    $hostName = '';
    $hostIban = '';
    if (!empty($villa['hostId'])) {
        foreach (users() as $hostUser) {
            if ((string) ($hostUser['id'] ?? '') === (string) $villa['hostId']) {
                $hostName = (string) ($hostUser['name'] ?? '');
                $hostIban = (string) ($hostUser['iban'] ?? '');
                break;
            }
        }
    }
    if ($payment === 'transfer' && $hostIban === '') {
        fail('میزبان هنوز شماره شبا ثبت نکرده است؛ لطفاً روش «پرداخت در محل» را انتخاب کنید.', 422);
    }

    // قفل فایل هنگام خواندن و نوشتن تا دو رزرو هم‌زمان روی هم ننویسند.
    $lock = @fopen(DATA_DIR . '/bookings.lock', 'c');
    if ($lock) {
        @flock($lock, LOCK_EX);
    }

    $list = bookings();
    $codes = [];
    foreach ($list as $b) {
        $codes[(string) ($b['code'] ?? '')] = true;
    }
    do {
        $code = 'VJ-' . strtoupper(bin2hex(random_bytes(4)));
    } while (isset($codes[$code]));

    $user = current_user();

    $accessToken = bin2hex(random_bytes(16));
    $booking = [
        'code' => $code,
        'accessToken' => $accessToken,
        'userId' => $user ? (string) ($user['id'] ?? '') : '',
        'villaId' => (string) $villa['id'],
        'villaTitle' => (string) ($villa['name'] ?? ''),
        'city' => (string) ($villa['city'] ?? ''),
        'image' => is_array($villa['images'] ?? null) ? (string) ($villa['images'][0] ?? '') : '',
        'checkIn' => $checkIn,
        'checkOut' => $checkOut,
        'nights' => $nights,
        'guests' => $guests,
        'nightly' => $amount['perNight'],
        'fee' => 0,
        'rent' => $amount['rent'],
        'commission' => $amount['commission'],
        'commissionRate' => PLATFORM_COMMISSION_RATE,
        'commissionStatus' => 'unpaid',
        'total' => $total,
        'cancellationPolicy' => cancellation_policy_key($villa),
        'hostName' => $hostName,
        'hostIban' => $hostIban,
        'name' => $name,
        'phone' => $phone,
        'note' => $note,
        'payment' => $payment,
        'status' => 'pending',
        'createdAt' => gmdate('c'),
    ];

    $list[] = $booking;
    save_bookings($list);

    if ($lock) {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }

    out(['ok' => true, 'code' => $code, 'token' => $accessToken, 'booking' => $booking]);
}

function handle_save_collection(array $in): void
{
    $key = clean_string($in['key'] ?? '', 40);
    $items = $in['items'] ?? null;
    $assocKeys = ['amenities', 'platform'];
    $allowed = ['villas', 'reviews', 'destinations', 'articles', 'amenities', 'cities', 'quickSearches', 'regions', 'lmdCities', 'platform'];

    if (!in_array($key, $allowed, true)) {
        fail('مجموعهٔ داده ناشناخته است.', 422);
    }
    if (!is_array($items)) {
        fail('دادهٔ ارسالی برای این مجموعه معتبر نیست.', 422);
    }
    if (!in_array($key, $assocKeys, true) && !json_list($items)) {
        fail('این مجموعه باید به‌صورت لیست ارسال شود.', 422);
    }
    if (count($items) > 2000) {
        fail('تعداد آیتم‌ها بیش از حد مجاز است.', 422);
    }

    if ($key === 'villas') {
        $ids = [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                fail('اطلاعات ویلا شماره ' . ($index + 1) . ' معتبر نیست.', 422);
            }
            $id = clean_string($item['id'] ?? '', 40);
            $name = clean_string($item['name'] ?? '', 120);
            if ($id === '' || $name === '') {
                fail('هر ویلا باید شناسه و نام داشته باشد.', 422);
            }
            if (isset($ids[$id])) {
                fail('شناسهٔ ویلا تکراری است: ' . $id, 422);
            }
            $ids[$id] = true;
        }
    }

    $content = content();
    $content[$key] = $items;
    $content['updatedAt'] = gmdate('c');
    write_json_file(DATA_DIR . '/content.json', $content);
    cleanup_orphan_uploads();
    audit_log('save_collection', ['key' => $key, 'count' => count($items)]);

    out(['ok' => true, 'key' => $key, 'count' => count($items), 'savedAt' => $content['updatedAt']]);
}

function handle_save_site(array $in): void
{
    $content = content();
    $saved = [];

    if (array_key_exists('texts', $in)) {
        if (!is_array($in['texts'])) {
            fail('متن‌های سایت معتبر نیستند.', 422);
        }
        $content['texts'] = $in['texts'];
        $saved[] = 'texts';
    }

    if (array_key_exists('settings', $in)) {
        if (!is_array($in['settings'])) {
            fail('تنظیمات سایت معتبر نیستند.', 422);
        }
        $settings = $in['settings'];
        foreach (['siteName', 'logo', 'phone', 'phoneHref', 'email', 'address', 'instagram', 'telegram', 'aparat', 'whatsapp', 'metaTitle', 'metaDescription', 'baseUrl', 'platformIban', 'platformAccountName'] as $field) {
            if (isset($settings[$field]) && !is_string($settings[$field])) {
                fail('مقدار «' . $field . '» باید متنی باشد.', 422);
            }
        }
        if (isset($settings['colors']) && is_array($settings['colors'])) {
            foreach ($settings['colors'] as $name => $color) {
                if (!is_string($color) || !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                    unset($settings['colors'][$name]);
                }
            }
        }
        if (isset($settings['baseUrl']) && !preg_match('#^https?://[^/]+$#', rtrim((string) $settings['baseUrl'], '/'))) {
            fail('آدرس دامنه باید به شکل https://example.com باشد.', 422);
        }
        if (isset($settings['platformIban'])) {
            $iban = strtoupper(preg_replace('/\s+/', '', (string) $settings['platformIban']));
            if ($iban !== '' && !preg_match('/^IR\d{24}$/', $iban)) {
                fail('شماره شبا سایت باید با IR شروع شود و ۲۴ رقم داشته باشد.', 422);
            }
            $settings['platformIban'] = $iban;
        }
        // لینک تماس با ارقام فارسی/فاصله/خط تیره هم درست ساخته شود.
        if (isset($settings['phoneHref']) && is_string($settings['phoneHref'])) {
            $settings['phoneHref'] = normalize_tel_href($settings['phoneHref']);
        }
        $content['settings'] = $settings;
        $saved[] = 'settings';
    }

    if (!$saved) {
        fail('داده‌ای برای ذخیره ارسال نشده است.', 422);
    }

    $content['updatedAt'] = gmdate('c');
    write_json_file(DATA_DIR . '/content.json', $content);
    cleanup_orphan_uploads();
    audit_log('save_site', ['parts' => $saved]);
    out(['ok' => true, 'saved' => $saved, 'savedAt' => $content['updatedAt'], 'content' => content()]);
}

function handle_booking_status(array $in): void
{
    $code = clean_string($in['code'] ?? '', 40);
    $status = clean_string($in['status'] ?? '', 20);
    if (!in_array($status, ['pending', 'confirmed', 'cancelled'], true)) {
        fail('وضعیت رزرو معتبر نیست.', 422);
    }
    $list = bookings();
    $found = false;
    foreach ($list as &$booking) {
        if ((string) ($booking['code'] ?? '') === $code) {
            // تأیید رزرو نباید با رزرو تأییدشدهٔ دیگری در همان اقامتگاه تداخل داشته باشد.
            if ($status === 'confirmed') {
                $from = (string) ($booking['checkIn'] ?? '');
                $until = (string) ($booking['checkOut'] ?? '');
                foreach ($list as $other) {
                    if ((string) ($other['code'] ?? '') === $code) {
                        continue;
                    }
                    if ((string) ($other['status'] ?? 'pending') !== 'confirmed') {
                        continue;
                    }
                    if ((string) ($other['villaId'] ?? '') !== (string) ($booking['villaId'] ?? '')) {
                        continue;
                    }
                    if ($from < (string) ($other['checkOut'] ?? '') && (string) ($other['checkIn'] ?? '') < $until) {
                        fail('این تاریخ‌ها با یک رزرو تأییدشدهٔ دیگر تداخل دارند.', 409);
                    }
                }
            }
            $booking['status'] = $status;
            $booking['updatedAt'] = gmdate('c');
            $found = true;
            break;
        }
    }
    unset($booking);
    if (!$found) {
        fail('رزرو یافت نشد.', 404);
    }
    save_bookings($list);
    audit_log('booking_status', ['code' => $code, 'status' => $status]);
    out(['ok' => true]);
}

function handle_booking_delete(array $in): void
{
    $code = clean_string($in['code'] ?? '', 40);
    $list = bookings();
    $next = array_values(array_filter($list, fn ($b) => (string) ($b['code'] ?? '') !== $code));
    if (count($next) === count($list)) {
        fail('رزرو یافت نشد.', 404);
    }
    save_bookings($next);
    audit_log('booking_delete', ['code' => $code]);
    out(['ok' => true]);
}

function handle_upload(): void
{
    if (!is_admin()) {
        require_csrf();
    }
    if (!isset($_FILES['file'])) {
        fail('فایلی ارسال نشده است.', 422);
    }
    $file = $_FILES['file'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        fail('آپلود فایل ناموفق بود.', 422);
    }
    if ((int) $file['size'] > MAX_UPLOAD_BYTES) {
        fail('حجم تصویر باید کمتر از ۶ مگابایت باشد.', 413);
    }

    $info = @getimagesize($file['tmp_name']);
    $mime = is_array($info) ? ($info['mime'] ?? '') : '';
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    if (!isset($allowed[$mime])) {
        fail('فقط تصویر JPG، PNG، WEBP یا GIF مجاز است.', 422);
    }
    $width = (int) ($info[0] ?? 0);
    $height = (int) ($info[1] ?? 0);
    if ($width < 100 || $height < 100 || $width > 8000 || $height > 8000) {
        fail('ابعاد تصویر باید بین ۱۰۰ و ۸۰۰۰ پیکسل باشد.', 422);
    }

    if (!is_dir(UPLOAD_DIR) && !mkdir(UPLOAD_DIR, 0775, true) && !is_dir(UPLOAD_DIR)) {
        fail('پوشهٔ uploads قابل نوشتن نیست.', 500);
    }

    // لایهٔ دوم دفاعی: اجرای اسکریپت و لیست‌شدن پوشه در آپلودها ممنوع شود.
    $guard = UPLOAD_DIR . '/.htaccess';
    $guardBody = "<FilesMatch \"^\\.\">\n  <IfModule mod_authz_core.c>\n    Require all denied\n  </IfModule>\n  <IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n  </IfModule>\n</FilesMatch>\n" .
        "<FilesMatch \"\\.(php|phtml|phar|php[0-9])$\">\n" .
        "  <IfModule mod_authz_core.c>\n    Require all denied\n  </IfModule>\n" .
        "  <IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n  </IfModule>\n" .
        "</FilesMatch>\nRemoveHandler .php .phtml .phar\nRemoveType .php .phtml .phar\n";
    if (@file_get_contents($guard) !== $guardBody) {
        @file_put_contents($guard, $guardBody);
    }

    // سقف ساده برای جلوگیری از پر شدن بی‌رویهٔ فضای هاست با آپلودهای تکراری.
    $existing = glob(UPLOAD_DIR . '/villa-*') ?: [];
    if (count($existing) >= 800) {
        fail('ظرفیت ذخیرهٔ تصاویر پر شده است؛ برای بارگذاری تصویر جدید با پشتیبانی تماس بگیرید.', 507);
    }

    $name = 'villa-' . gmdate('Ymd') . '-' . bin2hex(random_bytes(5)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . '/' . $name)) {
        fail('ذخیرهٔ تصویر روی سرور ممکن نشد.', 500);
    }
    @chmod(UPLOAD_DIR . '/' . $name, 0644);

    out(['ok' => true, 'url' => UPLOAD_URL . '/' . $name]);
}
