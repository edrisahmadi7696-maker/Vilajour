<?php
declare(strict_types=1);

/**
 * حساب‌های کاربری مهمان/میزبان، سفرها، علاقه‌مندی‌ها، نظرات و پنل میزبان.
 * توسط index.php پس از lib.php بارگذاری می‌شود.
 */

if (!function_exists('fail')) {
    http_response_code(404);
    exit;
}

function handle_user_register(array $in): void
{
    require_csrf();

    // ساخت حساب فقط از مسیر «ورود با کد پیامکی» انجام می‌شود؛
    // ثبت‌نام مستقیم با شمارهٔ تأییدنشده امکان جعل شماره و دیدن رزرو دیگران را می‌داد.
    fail('ساخت حساب فقط با تأیید کد پیامکی انجام می‌شود. از گزینهٔ «ورود یا ثبت‌نام» استفاده کنید.', 403);
}

function handle_user_login(array $in): void
{
    require_csrf();
    throttle_check();

    $phone = normalize_phone($in['phone'] ?? '');
    $password = (string) ($in['password'] ?? '');
    $user = find_user_by_phone(users(), $phone);

    $ok = $user && password_verify($password, (string) ($user['password_hash'] ?? ''));
    throttle_mark((bool) $ok);

    if (!$ok) {
        fail('شماره موبایل یا رمز عبور اشتباه است.', 401);
    }

    session_regenerate_id(true);
    $_SESSION['vj_uid'] = $user['id'];
    issue_remember_token($user);

    out(['ok' => true, 'user' => public_user($user), 'csrf' => csrf_token()]);
}

/**
 * اتصال خودکار رزروها فقط بر اساس شمارهٔ موبایل حذف شده است؛
 * شماره بدون تأیید پیامکی قابل جعل بود و باعث دیدن رزرو دیگران می‌شد.
 */

function handle_profile_save(array $in): void
{
    require_csrf();
    $user = require_user();
    $list = users();
    $index = user_index($list, (string) $user['id']);
    if ($index < 0) {
        fail('حساب کاربری پیدا نشد.', 404);
    }

    $fields = ['name', 'email', 'nationalId', 'iban', 'passport', 'gender', 'about', 'language', 'avatar', 'docName'];
    foreach ($fields as $field) {
        if (!array_key_exists($field, $in)) {
            continue;
        }
        $value = clean_string($in[$field], $field === 'avatar' ? 180000 : 2000);
        if ($field === 'avatar' && $value !== '') {
            if (strlen($value) > 180000 || !preg_match('#^data:image/(png|jpe?g|webp);base64,#', $value)) {
                fail('تصویر حساب کاربری معتبر یا کوچک نیست.', 422);
            }
            $raw = base64_decode(substr($value, (int) strpos($value, ',') + 1), true);
            $image = $raw !== false ? @getimagesizefromstring($raw) : false;
            if (!$image || (int) $image[0] > 1024 || (int) $image[1] > 1024) {
                fail('ابعاد تصویر حساب کاربری باید حداکثر ۱۰۲۴×۱۰۲۴ باشد.', 422);
            }
        }
        if ($field === 'name' && mb_strlen($value) < 3) {
            fail('نام و نام خانوادگی را کامل وارد کنید.', 422);
        }
        if ($field === 'nationalId' && $value !== '' && !preg_match('/^\d{10}$/', $value)) {
            fail('کد ملی باید ۱۰ رقم باشد.', 422);
        }
        if ($field === 'iban') {
            $value = strtoupper(preg_replace('/\s+/', '', $value));
            if ($value !== '' && !preg_match('/^IR\d{24}$/', $value)) {
                fail('شماره شبا باید با IR شروع شود و ۲۴ رقم داشته باشد.', 422);
            }
        }
        $list[$index][$field] = $value;
    }

    if (array_key_exists('phone', $in)) {
        $phone = normalize_phone($in['phone']);
        if (!preg_match('/^09\d{9}$/', $phone)) {
            fail('شماره موبایل معتبر نیست.', 422);
        }
        $currentPhone = normalize_phone($list[$index]['phone'] ?? '');
        if ($phone !== $currentPhone) {
            fail('تغییر شمارهٔ موبایل فقط با تأیید کد پیامکی همان شماره ممکن است.', 403);
        }
    }

    $list[$index]['updatedAt'] = gmdate('c');
    save_users($list);
    out(['ok' => true, 'user' => public_user($list[$index])]);
}

function handle_user_password(array $in): void
{
    require_csrf();
    $user = require_user();
    $list = users();
    $index = user_index($list, (string) $user['id']);
    if ($index < 0) {
        fail('حساب کاربری پیدا نشد.', 404);
    }
    if (!password_verify((string) ($in['current'] ?? ''), (string) ($list[$index]['password_hash'] ?? ''))) {
        fail('رمز عبور فعلی درست نیست.', 422);
    }
    $next = (string) ($in['password'] ?? '');
    if (mb_strlen($next) < 6) {
        fail('رمز عبور جدید باید حداقل ۶ کاراکتر باشد.', 422);
    }
    $list[$index]['password_hash'] = password_hash($next, PASSWORD_DEFAULT);
    $list[$index]['updatedAt'] = gmdate('c');
    save_users($list);
    out(['ok' => true]);
}

function handle_user_delete(array $in): void
{
    require_csrf();
    $user = require_user();
    $list = users();
    $index = user_index($list, (string) $user['id']);
    if ($index < 0) {
        fail('حساب کاربری پیدا نشد.', 404);
    }
    if (!password_verify((string) ($in['password'] ?? ''), (string) ($list[$index]['password_hash'] ?? ''))) {
        fail('برای حذف حساب، رمز عبور را درست وارد کنید.', 422);
    }
    $userId = (string) ($list[$index]['id'] ?? '');
    array_splice($list, $index, 1);
    save_users($list);

    // داده‌های مرتبط با کاربر هم پاک/بی‌نام می‌شوند تا پس از حذف حساب باقی نمانند.
    $reviews = array_values(array_filter(
        user_reviews(),
        fn ($review) => (string) ($review['userId'] ?? '') !== $userId
    ));
    save_user_reviews($reviews);
    $allBookings = bookings();
    $changed = false;
    foreach ($allBookings as &$booking) {
        if ((string) ($booking['userId'] ?? '') === $userId) {
            $booking['userId'] = '';
            $changed = true;
        }
    }
    unset($booking);
    if ($changed) {
        save_bookings($allBookings);
    }

    // حذف پروفایل میزبان: ویلاهای ایجادشده توسط این کاربر بی‌نام می‌شوند.
    $villas = content()['villas'] ?? [];
    $villaChanged = false;
    foreach ($villas as &$villa) {
        if ((string) ($villa['hostId'] ?? '') === $userId) {
            $villa['host'] = false;
            $villa['hostId'] = '';
            $villaChanged = true;
        }
    }
    unset($villas);
    if ($villaChanged) {
        $content = content();
        $content['villas'] = $villas;
        write_json_file(DATA_DIR . '/content.json', $content);
    }

    clear_remember_token();
    unset($_SESSION['vj_uid']);
    out(['ok' => true]);
}

function handle_favorite_toggle(array $in): void
{
    require_csrf();
    $user = require_user();
    $villaId = clean_string($in['villaId'] ?? '', 40);
    if ($villaId === '') {
        fail('شناسهٔ اقامتگاه لازم است.', 422);
    }

    $list = users();
    $index = user_index($list, (string) $user['id']);
    if ($index < 0) {
        fail('حساب کاربری پیدا نشد.', 404);
    }
    $favorites = is_array($list[$index]['favorites'] ?? null) ? $list[$index]['favorites'] : [];
    $had = in_array($villaId, array_map('strval', $favorites), true);
    $favorites = array_values(array_filter($favorites, fn ($id) => (string) $id !== $villaId));
    if (!$had) {
        $favorites[] = $villaId;
    }
    $list[$index]['favorites'] = $favorites;
    $list[$index]['updatedAt'] = gmdate('c');
    save_users($list);

    out(['ok' => true, 'favorites' => $favorites]);
}

function handle_review_add(array $in): void
{
    require_csrf();
    $user = require_user();

    $villaId = clean_string($in['villaId'] ?? '', 40);
    $rating = (int) ($in['rating'] ?? 0);
    $text = clean_string($in['text'] ?? '', 1200);

    if ($rating < 1 || $rating > 5) {
        fail('امتیاز را بین ۱ تا ۵ ستاره انتخاب کنید.', 422);
    }
    if (mb_strlen($text) < 10) {
        fail('متن نظر باید حداقل ۱۰ کاراکتر باشد.', 422);
    }

    $villa = null;
    foreach (content()['villas'] ?? [] as $candidate) {
        if ((string) ($candidate['id'] ?? '') === $villaId) {
            $villa = $candidate;
            break;
        }
    }
    if (!$villa) {
        fail('اقامتگاه مورد نظر پیدا نشد.', 404);
    }

    $stayed = false;
    foreach (my_booking_list($user) as $booking) {
        if ((string) ($booking['villaId'] ?? '') !== $villaId || (string) ($booking['status'] ?? '') !== 'confirmed') {
            continue;
        }
        // فقط پس از پایان اقامت، نظر مجاز است (نه برای رزروهای آینده).
        $checkout = strtotime((string) ($booking['checkOut'] ?? ''));
        if ($checkout !== false && $checkout < strtotime('today')) {
            $stayed = true;
            break;
        }
    }
    if (!$stayed) {
        fail('ثبت نظر فقط برای مهمانانی امکان‌پذیر است که این اقامتگاه را رزرو کرده‌اند.', 403);
    }

    $reviews = user_reviews();
    foreach ($reviews as $review) {
        if ((string) ($review['userId'] ?? '') === (string) $user['id'] && (string) ($review['villaId'] ?? '') === $villaId) {
            fail('شما قبلاً برای این اقامتگاه نظر ثبت کرده‌اید.', 409);
        }
    }

    $review = [
        'id' => 'r-' . bin2hex(random_bytes(5)),
        'villaId' => $villaId,
        'userId' => (string) $user['id'],
        'name' => (string) ($user['name'] ?? 'مهمان'),
        'rating' => $rating,
        'text' => $text,
        'status' => 'approved',
        'createdAt' => gmdate('c'),
    ];
    $reviews[] = $review;
    save_user_reviews($reviews);

    out(['ok' => true, 'review' => $review]);
}

function handle_booking_cancel(array $in): void
{
    require_csrf();
    $user = require_user();
    $code = clean_string($in['code'] ?? '', 40);

    $list = bookings();
    $found = false;
    foreach ($list as &$booking) {
        if ((string) ($booking['code'] ?? '') !== $code || !booking_owner($booking, $user)) {
            continue;
        }
        if ((string) ($booking['status'] ?? '') === 'cancelled') {
            fail('این رزرو قبلاً لغو شده است.', 409);
        }
        if (strtotime((string) ($booking['checkIn'] ?? '')) <= strtotime('today')) {
            fail('رزروهایی که تاریخ ورودشان گذشته یا امروز است قابل لغو آنلاین نیستند؛ با پشتیبانی تماس بگیرید.', 409);
        }

        // مبلغ بازگشتی بر اساس سیاست لغو همان اقامتگاه محاسبه و روی رزرو ثبت می‌شود.
        $policy = (string) ($booking['cancellationPolicy'] ?? 'moderate');
        $villa = null;
        foreach (content()['villas'] ?? [] as $candidate) {
            if ((string) ($candidate['id'] ?? '') === (string) ($booking['villaId'] ?? '')) {
                $villa = $candidate;
                break;
            }
        }
        if ($villa !== null) {
            $policy = cancellation_policy_key($villa);
        }
        $rent = (int) ($booking['rent'] ?? max(0, (int) ($booking['total'] ?? 0) - (int) ($booking['fee'] ?? 0)));
        $percent = cancellation_refund_percent($policy, days_until_check_in((string) ($booking['checkIn'] ?? '')));
        $booking['cancellationPolicy'] = $policy;
        $booking['refundPercent'] = $percent;
        $booking['refundAmount'] = (int) (round(($rent * $percent) / 100 / 1000) * 1000);
        $booking['status'] = 'cancelled';
        $booking['cancelledBy'] = 'guest';
        $booking['cancelledAt'] = gmdate('c');
        $booking['updatedAt'] = gmdate('c');
        $found = true;
        break;
    }
    unset($booking);
    if (!$found) {
        fail('رزرو پیدا نشد.', 404);
    }
    save_bookings($list);
    out(['ok' => true]);
}

/* ------------------------------------------------------------------ */
/* پنل میزبان                                                          */
/* ------------------------------------------------------------------ */

function host_overview(array $user): array
{
    $content = content();
    $userId = (string) $user['id'];
    $myIds = villa_ids_of($content['villas'] ?? [], $userId);

    $listings = [];
    foreach ($content['villas'] ?? [] as $villa) {
        if (!isset($myIds[(string) ($villa['id'] ?? '')])) {
            continue;
        }
        $listings[] = [
            'id' => (string) $villa['id'],
            'title' => (string) ($villa['name'] ?? ''),
            'city' => (string) ($villa['city'] ?? ''),
            'status' => (string) ($villa['status'] ?? 'pending'),
            'image' => (string) ($villa['images'][0] ?? ''),
            'price' => (int) ($villa['price'] ?? 0),
            'discount' => (int) ($villa['discount'] ?? 0),
            'updatedAt' => (string) ($villa['updatedAt'] ?? $villa['createdAt'] ?? ''),
        ];
    }

    $requests = [];
    $reservations = [];
    $cancelled = [];
    $income = 0;
    $commissionTotal = 0;
    $commissionPending = 0;
    $commissionPaid = 0;
    $all = 0;
    foreach (bookings() as $booking) {
        if (!isset($myIds[(string) ($booking['villaId'] ?? '')])) {
            continue;
        }
        $all++;
        $status = (string) ($booking['status'] ?? 'pending');
        if ($status === 'confirmed') {
            $total = (int) ($booking['total'] ?? 0);
            $fee = (int) ($booking['fee'] ?? 0);
            $rent = max(0, (int) ($booking['rent'] ?? ($total - $fee)));
            $commission = (int) ($booking['commission'] ?? (int) round($rent * PLATFORM_COMMISSION_RATE));
            $commissionStatus = (string) ($booking['commissionStatus'] ?? 'unpaid');
            $booking['rent'] = $rent;
            $booking['commission'] = $commission;
            // کل اجاره‌بها به میزبان می‌رسد؛ ۷٪ را مهمان جداگانه به سایت می‌پردازد.
            $booking['payout'] = $rent;
            $booking['commissionStatus'] = $commissionStatus;
            $reservations[] = $booking;
            $income += $rent;
            $commissionTotal += $commission;
            if ($commissionStatus === 'paid') {
                $commissionPaid += $commission;
            } else {
                $commissionPending += $commission;
            }
        } elseif ($status === 'cancelled') {
            $cancelled[] = $booking;
        } else {
            $requests[] = $booking;
        }
    }
    usort($requests, fn ($a, $b) => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
    usort($reservations, fn ($a, $b) => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));

    $blocks = [];
    $storedBlocks = read_json_file(DATA_DIR . '/host_blocks.json', []);
    $rates = [];
    foreach (array_keys($myIds) as $id) {
        if (is_array($storedBlocks[$id] ?? null)) {
            $blocks[$id] = array_values($storedBlocks[$id]);
        }
        $rates[$id] = villa_rates($id);
    }

    $active = 0;
    $pending = 0;
    foreach ($listings as $listing) {
        if ($listing['status'] === 'active') {
            $active++;
        } elseif ($listing['status'] === 'pending') {
            $pending++;
        }
    }

    return [
        'ok' => true,
        'listings' => $listings,
        'requests' => $requests,
        'reservations' => $reservations,
        'cancelled' => $cancelled,
        'blocks' => $blocks,
        'rates' => $rates,
        'stats' => [
            'income' => $income,
            'commission' => $commissionTotal,
            'commissionPending' => $commissionPending,
            'commissionPaid' => $commissionPaid,
            'netIncome' => $income,
            'commissionRate' => PLATFORM_COMMISSION_RATE,
            'total' => $all,
            'confirmed' => count($reservations),
            'cancelled' => count($cancelled),
            'pending' => count($requests),
            'activeListings' => $active,
            'pendingListings' => $pending,
            'listings' => count($listings),
        ],
    ];
}

function handle_host_villa_create(array $in): void
{
    require_csrf();
    $user = require_user();

    $name = clean_string($in['title'] ?? '', 120);
    $city = clean_string($in['city'] ?? '', 60);
    $description = clean_string($in['description'] ?? '', 4000);
    if (mb_strlen($name) < 3) {
        fail('نام اقامتگاه را وارد کنید.', 422);
    }
    if (mb_strlen($city) < 2) {
        fail('شهر اقامتگاه را وارد کنید.', 422);
    }
    if (mb_strlen($description) < 30) {
        fail('توضیحات اقامتگاه باید کامل‌تر باشد.', 422);
    }

    $images = [];
    foreach ((array) ($in['photos'] ?? []) as $url) {
        if (!is_string($url)) {
            continue;
        }
        $url = trim($url);
        if ($url === '' || strlen($url) > 500) {
            continue;
        }
        if (!preg_match('#^(/uploads/[A-Za-z0-9._-]+|https?://[^\s"\'<>]+)$#', $url)) {
            continue;
        }
        $images[] = $url;
    }
    if (!$images) {
        fail('حداقل یک تصویر برای اقامتگاه لازم است.', 422);
    }

    $price = (int) preg_replace('/\D/', '', (string) ($in['price'] ?? '0'));
    if ($price <= 0) {
        fail('نرخ هر شب را تعیین کنید.', 422);
    }

    $amenities = [];
    foreach ((array) ($in['amenities'] ?? []) as $item) {
        $item = clean_string($item, 60);
        if ($item !== '') {
            $amenities[] = $item;
        }
    }

    $rules = [];
    foreach ((array) ($in['rules'] ?? []) as $item) {
        $item = clean_string($item, 120);
        if ($item !== '') {
            $rules[] = $item;
        }
    }
    if (!$rules) {
        $rules = ['ورود حیوان خانگی با هماهنگی میزبان', 'برگزاری جشن با هماهنگی میزبان'];
    }

    $content = content();
    $existing = array_map(fn ($v) => (string) ($v['id'] ?? ''), $content['villas'] ?? []);
    $id = 'h-' . bin2hex(random_bytes(4));
    while (in_array($id, $existing, true)) {
        $id = 'h-' . bin2hex(random_bytes(4));
    }

    $capacity = max(1, min(50, (int) ($in['capacity'] ?? 1)));
    $lat = is_numeric($in['lat'] ?? null) ? (float) $in['lat'] : null;
    $lng = is_numeric($in['lng'] ?? null) ? (float) $in['lng'] : null;
    if ($lat !== null && ($lat < -90 || $lat > 90)) {
        $lat = null;
    }
    if ($lng !== null && ($lng < -180 || $lng > 180)) {
        $lng = null;
    }
    $villa = [
        'id' => $id,
        'name' => $name,
        'city' => $city,
        'province' => clean_string($in['province'] ?? '', 40),
        'area' => clean_string($in['area'] ?? '', 80),
        'address' => clean_string($in['address'] ?? '', 300),
        'lat' => $lat,
        'lng' => $lng,
        'type' => clean_string($in['type'] ?? 'ویلا', 40),
        'region' => clean_string($in['region'] ?? '', 40),
        'price' => min(500000000, $price),
        'discount' => min(90, max(0, (int) ($in['discount'] ?? 0))),
        'capacity' => $capacity,
        'bedrooms' => max(0, min(30, (int) ($in['bedrooms'] ?? 0))),
        'beds' => max(1, min(50, (int) ($in['beds'] ?? 1))),
        'baths' => max(0, min(30, (int) ($in['baths'] ?? 1))),
        'size' => max(0, min(10000, (int) ($in['size'] ?? 0))),
        'rating' => 0,
        'reviewCount' => 0,
        'images' => $images,
        'amenities' => $amenities,
        'rules' => $rules,
        'description' => $description,
        'instantBooking' => !empty($in['instantBooking']),
        'minNights' => max(1, (int) ($in['minNights'] ?? 1)),
        'cancellationPolicy' => cancellation_policy_key($in),
        'extraGuestPrice' => max(0, (int) ($in['extraGuestPrice'] ?? 0)),
        'extraGuestAfter' => max(1, (int) ($in['extraGuestAfter'] ?? $capacity)),
        'host' => [
            'name' => (string) ($user['name'] ?? 'میزبان ویلاجور'),
            'color' => sprintf('#%06x', crc32((string) ($user['id'] ?? 'host')) % 0xffffff),
            'since' => '۱۴۰۵',
            'response' => 100,
        ],
        'status' => 'pending',
        'hostId' => (string) $user['id'],
        'createdAt' => gmdate('c'),
        'updatedAt' => gmdate('c'),
    ];

    $content['villas'][] = $villa;
    $content['updatedAt'] = gmdate('c');
    write_json_file(DATA_DIR . '/content.json', $content);

    $list = users();
    $index = user_index($list, (string) $user['id']);
    if ($index >= 0) {
        $list[$index]['host'] = true;
        $list[$index]['updatedAt'] = gmdate('c');
        save_users($list);
    }

    cleanup_orphan_uploads();
    audit_log('host_villa_create', ['id' => $id]);
    out(['ok' => true, 'villa' => $villa]);
}

function handle_host_block(array $in): void
{
    require_csrf();
    $user = require_user();
    $villaId = clean_string($in['villaId'] ?? '', 40);
    $mode = ($in['mode'] ?? 'add') === 'remove' ? 'remove' : 'add';

    $myIds = villa_ids_of(content()['villas'] ?? [], (string) $user['id']);
    if (!isset($myIds[$villaId])) {
        fail('این اقامتگاه متعلق به حساب شما نیست.', 403);
    }

    $dates = [];
    foreach ((array) ($in['dates'] ?? []) as $date) {
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $dates[] = $date;
        }
    }
    if (!$dates) {
        fail('تاریخ معتبری انتخاب نشده است.', 422);
    }

    $all = read_json_file(DATA_DIR . '/host_blocks.json', []);
    if (!is_array($all)) {
        $all = [];
    }
    $current = is_array($all[$villaId] ?? null) ? $all[$villaId] : [];
    if ($mode === 'add') {
        $current = array_values(array_unique(array_merge($current, $dates)));
    } else {
        $current = array_values(array_diff($current, $dates));
    }
    sort($current);
    if ($current) {
        $all[$villaId] = $current;
    } else {
        unset($all[$villaId]);
    }
    write_json_file(DATA_DIR . '/host_blocks.json', $all);

    out(['ok' => true, 'dates' => $current]);
}

function handle_host_booking_status(array $in): void
{
    require_csrf();
    $user = require_user();
    $code = clean_string($in['code'] ?? '', 40);
    $status = clean_string($in['status'] ?? '', 20);
    if (!in_array($status, ['pending', 'confirmed', 'cancelled'], true)) {
        fail('وضعیت رزرو معتبر نیست.', 422);
    }

    $reason = clean_string($in['reason'] ?? '', 120);

    $myIds = villa_ids_of(content()['villas'] ?? [], (string) $user['id']);
    $list = bookings();
    $index = -1;
    foreach ($list as $i => $candidate) {
        if ((string) ($candidate['code'] ?? '') !== $code) {
            continue;
        }
        if (!isset($myIds[(string) ($candidate['villaId'] ?? '')])) {
            fail('این رزرو متعلق به اقامتگاه‌های شما نیست.', 403);
        }
        $index = $i;
        break;
    }
    if ($index < 0) {
        fail('رزرو پیدا نشد.', 404);
    }

    $booking = $list[$index];

    // تأیید رزرو نباید با رزرو تأییدشدهٔ دیگری در همان اقامتگاه تداخل داشته باشد.
    if ($status === 'confirmed') {
        $from = strtotime((string) ($booking['checkIn'] ?? ''));
        $until = strtotime((string) ($booking['checkOut'] ?? ''));
        foreach ($list as $i => $other) {
            if ($i === $index) {
                continue;
            }
            if ((string) ($other['status'] ?? 'pending') !== 'confirmed') {
                continue;
            }
            if ((string) ($other['villaId'] ?? '') !== (string) ($booking['villaId'] ?? '')) {
                continue;
            }
            if ($from < strtotime((string) ($other['checkOut'] ?? '')) && strtotime((string) ($other['checkIn'] ?? '')) < $until) {
                fail('این تاریخ‌ها با یک رزرو تأییدشدهٔ دیگر تداخل دارند؛ ابتدا آن رزرو را لغو کنید.', 409);
            }
        }
    }

    $list[$index]['status'] = $status;
    $list[$index]['updatedAt'] = gmdate('c');
    if ($status === 'confirmed') {
        $rent = (int) ($list[$index]['rent'] ?? max(0, (int) ($list[$index]['total'] ?? 0) - (int) ($list[$index]['fee'] ?? 0)));
        $list[$index]['rent'] = $rent;
        $list[$index]['commission'] = (int) ($list[$index]['commission'] ?? (int) round($rent * PLATFORM_COMMISSION_RATE));
        $list[$index]['commissionStatus'] = (string) ($list[$index]['commissionStatus'] ?? 'unpaid');
    }
    if ($status === 'cancelled') {
        $list[$index]['cancelReason'] = $reason;
        $list[$index]['cancelledBy'] = 'host';
        $list[$index]['cancelledAt'] = gmdate('c');
        // لغو از سوی میزبان: کل اجاره‌بها به مهمان برمی‌گردد.
        $rent = (int) ($list[$index]['rent'] ?? max(0, (int) ($list[$index]['total'] ?? 0) - (int) ($list[$index]['fee'] ?? 0)));
        $list[$index]['rent'] = $rent;
        $list[$index]['refundPercent'] = 100;
        $list[$index]['refundAmount'] = $rent;
    } else {
        unset($list[$index]['cancelReason']);
    }

    save_bookings($list);
    out(['ok' => true]);
}

/** اقامتگاه متعلق به همین میزبان را برمی‌گرداند و در غیر این صورت ۴۰۴ می‌دهد. */
function host_owned_villa(array $user, string $villaId): array
{
    foreach (content()['villas'] ?? [] as $villa) {
        if ((string) ($villa['id'] ?? '') === $villaId
            && (string) ($villa['hostId'] ?? '') === (string) ($user['id'] ?? '')) {
            return $villa;
        }
    }
    fail('اقامتگاه پیدا نشد یا متعلق به حساب شما نیست.', 404);
}

/** فهرست تصاویر ارسالی را پاک‌سازی می‌کند؛ فقط مسیر آپلود یا URL معتبر می‌ماند. */
function host_clean_images(array $in): array
{
    $images = [];
    foreach ((array) ($in['photos'] ?? []) as $url) {
        if (!is_string($url)) {
            continue;
        }
        $url = trim($url);
        if ($url === '' || strlen($url) > 500) {
            continue;
        }
        if (!preg_match('#^(/uploads/[A-Za-z0-9._-]+|https?://[^\s"\'<>]+)$#', $url)) {
            continue;
        }
        $images[] = $url;
    }
    return array_values(array_unique($images));
}

function handle_host_villa_update(array $in): void
{
    require_csrf();
    $user = require_user();
    $villaId = clean_string($in['id'] ?? '', 40);
    host_owned_villa($user, $villaId);

    $name = clean_string($in['title'] ?? '', 120);
    $city = clean_string($in['city'] ?? '', 60);
    $description = clean_string($in['description'] ?? '', 4000);
    if (mb_strlen($name) < 3) {
        fail('نام اقامتگاه را وارد کنید.', 422);
    }
    if (mb_strlen($city) < 2) {
        fail('شهر اقامتگاه را وارد کنید.', 422);
    }
    if (mb_strlen($description) < 30) {
        fail('توضیحات اقامتگاه باید کامل‌تر باشد.', 422);
    }

    $images = host_clean_images($in);
    if (!$images) {
        fail('حداقل یک تصویر برای اقامتگاه لازم است.', 422);
    }

    $price = (int) preg_replace('/\D/', '', (string) ($in['price'] ?? '0'));
    if ($price <= 0) {
        fail('نرخ هر شب را تعیین کنید.', 422);
    }

    $amenities = [];
    foreach ((array) ($in['amenities'] ?? []) as $item) {
        $item = clean_string($item, 60);
        if ($item !== '') {
            $amenities[] = $item;
        }
    }
    $amenities = array_values(array_unique($amenities));

    $rules = [];
    foreach ((array) ($in['rules'] ?? []) as $item) {
        $item = clean_string($item, 120);
        if ($item !== '') {
            $rules[] = $item;
        }
    }
    $rules = array_values(array_unique($rules));

    $capacity = max(1, min(50, (int) ($in['capacity'] ?? 1)));
    $lat = is_numeric($in['lat'] ?? null) ? (float) $in['lat'] : null;
    $lng = is_numeric($in['lng'] ?? null) ? (float) $in['lng'] : null;
    if ($lat !== null && ($lat < -90 || $lat > 90)) {
        $lat = null;
    }
    if ($lng !== null && ($lng < -180 || $lng > 180)) {
        $lng = null;
    }

    $content = content();
    $updated = null;
    foreach ($content['villas'] ?? [] as $index => $villa) {
        if ((string) ($villa['id'] ?? '') !== $villaId) {
            continue;
        }

        $content['villas'][$index] = array_merge($villa, [
            'name' => $name,
            'city' => $city,
            'province' => clean_string($in['province'] ?? '', 40),
            'area' => clean_string($in['area'] ?? '', 80),
            'address' => clean_string($in['address'] ?? '', 300),
            'type' => clean_string($in['type'] ?? (string) ($villa['type'] ?? 'ویلا'), 40),
            'region' => clean_string($in['region'] ?? '', 40),
            'price' => min(500000000, $price),
            'discount' => min(90, max(0, (int) ($in['discount'] ?? 0))),
            'capacity' => $capacity,
            'bedrooms' => max(0, min(30, (int) ($in['bedrooms'] ?? 0))),
            'beds' => max(1, min(50, (int) ($in['beds'] ?? 1))),
            'baths' => max(0, min(30, (int) ($in['baths'] ?? 1))),
            'size' => max(0, min(10000, (int) ($in['size'] ?? 0))),
            'images' => $images,
            'amenities' => $amenities,
            'rules' => $rules,
            'description' => $description,
            'instantBooking' => !empty($in['instantBooking']),
            'minNights' => max(1, min(60, (int) ($in['minNights'] ?? 1))),
            'cancellationPolicy' => cancellation_policy_key($in),
            'extraGuestPrice' => max(0, (int) ($in['extraGuestPrice'] ?? 0)),
            'extraGuestAfter' => max(1, min(50, (int) ($in['extraGuestAfter'] ?? $capacity))),
            'lat' => $lat,
            'lng' => $lng,
            'updatedAt' => gmdate('c'),
        ]);
        // وضعیت، شناسه و اطلاعات ثبت اولیه دست‌نخورده می‌مانند.
        $content['villas'][$index]['status'] = (string) ($villa['status'] ?? 'pending');
        $content['villas'][$index]['hostId'] = (string) ($villa['hostId'] ?? $user['id']);
        $content['villas'][$index]['createdAt'] = (string) ($villa['createdAt'] ?? gmdate('c'));
        $updated = $content['villas'][$index];
        break;
    }

    if ($updated === null) {
        fail('اقامتگاه پیدا نشد.', 404);
    }

    $content['updatedAt'] = gmdate('c');
    write_json_file(DATA_DIR . '/content.json', $content);
    audit_log('host_villa_update', ['id' => $villaId]);
    out(['ok' => true, 'villa' => $updated]);
}

function handle_host_villa_status(array $in): void
{
    require_csrf();
    $user = require_user();
    $villaId = clean_string($in['id'] ?? '', 40);
    $status = clean_string($in['status'] ?? '', 20);
    if (!in_array($status, ['active', 'inactive'], true)) {
        fail('وضعیت درخواستی معتبر نیست.', 422);
    }

    $content = content();
    $found = false;
    foreach ($content['villas'] ?? [] as $index => $villa) {
        if ((string) ($villa['id'] ?? '') !== $villaId) {
            continue;
        }
        if ((string) ($villa['hostId'] ?? '') !== (string) ($user['id'] ?? '')) {
            fail('این اقامتگاه متعلق به حساب شما نیست.', 403);
        }
        $current = (string) ($villa['status'] ?? 'pending');
        if (!in_array($current, ['active', 'inactive'], true)) {
            fail('این اقامتگاه در انتظار تأیید کارشناس است و وضعیت آن قابل تغییر نیست.', 409);
        }
        $content['villas'][$index]['status'] = $status;
        $content['villas'][$index]['updatedAt'] = gmdate('c');
        $found = true;
        break;
    }
    if (!$found) {
        fail('اقامتگاه پیدا نشد.', 404);
    }

    $content['updatedAt'] = gmdate('c');
    write_json_file(DATA_DIR . '/content.json', $content);
    audit_log('host_villa_status', ['id' => $villaId, 'status' => $status]);
    out(['ok' => true, 'status' => $status]);
}

function handle_host_villa_delete(array $in): void
{
    require_csrf();
    $user = require_user();
    $villaId = clean_string($in['id'] ?? '', 40);
    host_owned_villa($user, $villaId);

    $today = today_tehran();
    foreach (bookings() as $booking) {
        if ((string) ($booking['villaId'] ?? '') !== $villaId) {
            continue;
        }
        $status = (string) ($booking['status'] ?? 'pending');
        if (!in_array($status, ['pending', 'confirmed'], true)) {
            continue;
        }
        if ((string) ($booking['checkOut'] ?? '') >= $today) {
            fail('این اقامتگاه رزرو فعال یا در انتظار پاسخ دارد؛ ابتدا آن‌ها را تعیین تکلیف کنید.', 409);
        }
    }

    $content = content();
    $before = count($content['villas'] ?? []);
    $content['villas'] = array_values(array_filter(
        $content['villas'] ?? [],
        fn ($villa) => (string) ($villa['id'] ?? '') !== $villaId
    ));
    if (count($content['villas']) === $before) {
        fail('اقامتگاه پیدا نشد.', 404);
    }
    $content['updatedAt'] = gmdate('c');
    write_json_file(DATA_DIR . '/content.json', $content);

    $blocks = read_json_file(DATA_DIR . '/host_blocks.json', []);
    if (is_array($blocks) && isset($blocks[$villaId])) {
        unset($blocks[$villaId]);
        write_json_file(DATA_DIR . '/host_blocks.json', $blocks);
    }

    // پاک کردن شناسه از فهرست علاقه‌مندی‌های کاربران تا لینک مرده نماند.
    $list = users();
    $changed = false;
    foreach ($list as $index => $item) {
        $favorites = $item['favorites'] ?? null;
        if (!is_array($favorites)) {
            continue;
        }
        $filtered = array_values(array_filter($favorites, fn ($id) => (string) $id !== $villaId));
        if (count($filtered) !== count($favorites)) {
            $list[$index]['favorites'] = $filtered;
            $changed = true;
        }
    }
    if ($changed) {
        save_users($list);
    }

    cleanup_orphan_uploads();
    audit_log('host_villa_delete', ['id' => $villaId]);
    out(['ok' => true]);
}

function handle_host_rates_save(array $in): void
{
    require_csrf();
    $user = require_user();
    $villaId = clean_string($in['villaId'] ?? '', 40);
    host_owned_villa($user, $villaId);

    $input = $in['rates'] ?? [];
    if (!is_array($input) || count($input) > 400) {
        fail('تعداد روزهای ارسالی بیش از حد مجاز است.', 422);
    }

    $all = read_json_file(DATA_DIR . '/host_rates.json', []);
    if (!is_array($all)) {
        $all = [];
    }
    $current = is_array($all[$villaId] ?? null) ? $all[$villaId] : [];

    foreach ($input as $date => $value) {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            continue;
        }
        if (!checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            continue;
        }
        $price = (int) preg_replace('/\D/', '', (string) $value);
        if ($price <= 0) {
            unset($current[$date]);
            continue;
        }
        $current[$date] = min(500000000, max(10000, $price));
    }

    ksort($current);
    if ($current) {
        $all[$villaId] = $current;
    } else {
        unset($all[$villaId]);
    }
    write_json_file(DATA_DIR . '/host_rates.json', $all);
    audit_log('host_rates_save', ['id' => $villaId, 'days' => count($current)]);
    out(['ok' => true, 'rates' => $current]);
}

/* ------------------------------------------------------------------ */
/* کارمزد ۷٪ سایت و چت داخلی مهمان/میزبان                              */
/* ------------------------------------------------------------------ */

/** رزرو را با کد پیدا می‌کند یا ۴۰۴ می‌دهد. */
function booking_by_code_or_fail(string $code): array
{
    foreach (bookings() as $booking) {
        if ((string) ($booking['code'] ?? '') === $code) {
            return $booking;
        }
    }
    fail('رزرو پیدا نشد.', 404);
}

/** دسترسی به رزرو: مهمان با مالکیت/توکن، میزبان با مالکیت اقامتگاه. */
function booking_access_role(array $booking, string $token): string
{
    $user = current_user();
    if ($user) {
        $myIds = villa_ids_of(content()['villas'] ?? [], (string) $user['id']);
        if (isset($myIds[(string) ($booking['villaId'] ?? '')])) {
            return 'host';
        }
        if (booking_owner($booking, $user)) {
            return 'guest';
        }
    }
    if ($token !== '' && hash_equals((string) ($booking['accessToken'] ?? ''), $token)) {
        return 'guest';
    }
    return '';
}

/** پیام‌های چت یک رزرو؛ فقط برای مهمان یا میزبان همان رزرو. */
function booking_chat_messages(string $code, string $token): array
{
    $booking = booking_by_code_or_fail($code);
    if (booking_access_role($booking, $token) === '') {
        fail('برای دیدن پیام‌های این رزرو باید مهمان یا میزبان آن باشید.', 403);
    }
    return booking_messages($code);
}

function booking_chat_role(string $code, string $token): string
{
    $booking = booking_by_code_or_fail($code);
    return booking_access_role($booking, $token);
}

function handle_booking_message(array $in): void
{
    require_csrf();
    $code = clean_string($in['code'] ?? '', 40);
    $token = clean_string($in['token'] ?? '', 80);
    $text = clean_string($in['text'] ?? '', 1000);
    if (mb_strlen($text) < 1) {
        fail('متن پیام را بنویسید.', 422);
    }

    $booking = booking_by_code_or_fail($code);
    $role = booking_access_role($booking, $token);
    if ($role === '') {
        fail('برای ارسال پیام باید مهمان یا میزبان این رزرو باشید.', 403);
    }
    if ((string) ($booking['status'] ?? 'pending') === 'cancelled') {
        fail('این رزرو لغو شده و چت آن بسته است.', 409);
    }

    $name = $role === 'host'
        ? (string) ($booking['hostName'] ?? 'میزبان')
        : (string) ($booking['name'] ?? 'مهمان');
    $message = [
        'id' => 'm-' . bin2hex(random_bytes(5)),
        'from' => $role,
        'name' => $name,
        'text' => $text,
        'at' => gmdate('c'),
    ];
    out(['ok' => true, 'messages' => append_booking_message($code, $message)]);
}

/** مهمان پس از تأیید میزبان، پرداخت ۷٪ کارمزد سایت را ثبت می‌کند. */
function handle_booking_commission_pay(array $in): void
{
    require_csrf();
    $code = clean_string($in['code'] ?? '', 40);
    $token = clean_string($in['token'] ?? '', 80);
    $ref = clean_string($in['ref'] ?? '', 60);

    $list = bookings();
    $index = -1;
    foreach ($list as $i => $booking) {
        if ((string) ($booking['code'] ?? '') === $code) {
            $index = $i;
            break;
        }
    }
    if ($index < 0) {
        fail('رزرو پیدا نشد.', 404);
    }
    $booking = $list[$index];
    if (booking_access_role($booking, $token) !== 'guest') {
        fail('ثبت پرداخت کارمزد فقط برای مهمان همین رزرو ممکن است.', 403);
    }
    if ((string) ($booking['status'] ?? 'pending') !== 'confirmed') {
        fail('پرداخت کارمزد پس از تأیید میزبان قابل ثبت است.', 409);
    }
    $status = (string) ($booking['commissionStatus'] ?? 'unpaid');
    if ($status === 'paid') {
        fail('کارمزد این رزرو قبلاً تأیید شده است.', 409);
    }

    $list[$index]['commissionStatus'] = 'awaiting';
    $list[$index]['commissionRef'] = $ref;
    $list[$index]['commissionPaidAt'] = gmdate('c');
    $list[$index]['updatedAt'] = gmdate('c');
    save_bookings($list);
    audit_log('booking_commission_pay', ['code' => $code]);

    unset($list[$index]['accessToken']);
    out(['ok' => true, 'booking' => $list[$index]]);
}

/** مدیر پس از بررسی واریز، پرداخت کارمزد را تأیید یا رد می‌کند. */
function handle_booking_commission_confirm(array $in): void
{
    $code = clean_string($in['code'] ?? '', 40);
    $status = ($in['status'] ?? '') === 'reject' ? 'unpaid' : 'paid';

    $list = bookings();
    $found = false;
    foreach ($list as &$booking) {
        if ((string) ($booking['code'] ?? '') !== $code) {
            continue;
        }
        $booking['commissionStatus'] = $status;
        $booking['commissionVerifiedAt'] = gmdate('c');
        $booking['updatedAt'] = gmdate('c');
        if ($status === 'unpaid') {
            $booking['commissionRef'] = '';
        }
        $found = true;
        break;
    }
    unset($booking);
    if (!$found) {
        fail('رزرو پیدا نشد.', 404);
    }
    save_bookings($list);
    audit_log('booking_commission_confirm', ['code' => $code, 'status' => $status]);
    out(['ok' => true, 'commissionStatus' => $status]);
}
