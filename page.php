<?php
declare(strict_types=1);

/**
 * متای سمت سرور برای صفحات عمومی SPA (about، faq، search و ...).
 * کرالرها و پیش‌نمایش شبکه‌های اجتماعی بدون اجرای JS هم عنوان و توضیح درست می‌گیرند.
 */
require __DIR__ . '/lib.php';

$content = content();
$settings = is_array($content['settings'] ?? null) ? $content['settings'] : [];
$SITE = rtrim((string) ($settings['baseUrl'] ?? 'https://villa.vilajour.ir'), '/');
$siteName = (string) ($settings['siteName'] ?? 'ویلاجور');

$page = preg_replace('/[^a-z]/', '', (string) ($_GET['p'] ?? ''));
$city = clean_string($_GET['city'] ?? '', 60);

$pages = [
    'about' => ['درباره ما', 'داستان ویلاجور، تیم و اهداف ما برای ساده‌تر کردن اجارهٔ ویلا و اقامتگاه.'],
    'faq' => ['سوالات متداول', 'پاسخ پرتکرارترین پرسش‌های مهمانان و میزبانان ویلاجور.'],
    'guide' => ['راهنمای رزرو و میزبانی', 'آموزش کامل رزرو، پرداخت و مدیریت اقامتگاه در ویلاجور.'],
    'guarantee' => ['ضمانت تحویل', 'تضمین تحویل اقامتگاه مطابق اطلاعات ثبت‌شده و بازگشت وجه در صورت تخلف.'],
    'rules' => ['قوانین و مقررات', 'شرایط استفاده، رزرو و لغو رزرو در ویلاجور.'],
    'support' => ['پشتیبانی', 'پشتیبانی ویلاجور برای رزرو، پرداخت و اقامت؛ پاسخ سریع به پرسش‌ها و پیگیری مشکلات.'],
    'host' => ['میزبان شوید', 'اقامتگاه خود را رایگان در ویلاجور ثبت کنید؛ از ثبت تا انتشار و دریافت رزرو، تیم ویلاجور همراه شماست.'],
    'app' => ['نصب اپلیکیشن', 'اپلیکیشن ویلاجور را نصب کنید و اقامتگاه‌های سراسر ایران را از موبایل رزرو کنید.'],
    'search' => ['جست‌وجوی اقامتگاه', 'جست‌وجوی ویلا، کلبه و سوئیت در سراسر ایران بر اساس شهر، تاریخ، تعداد مهمان و امکانات.'],
    'reviews' => ['نظرات من', 'نظرات و امتیازهایی که برای اقامتگاه‌های ویلاجور ثبت کرده‌اید.'],
];

if (!isset($pages[$page])) {
    http_response_code(404);
    readfile(SITE_DIR . '/index.html');
    exit;
}

[$label, $description] = $pages[$page];
$canonical = $SITE . '/' . $page;
$title = $label . ' | ' . $siteName;

if ($page === 'search' && $city !== '') {
    $title = 'اجاره ویلا و اقامتگاه در ' . $city . ' | ' . $siteName;
    $description = 'ویلا، کلبه و سوئیت‌های قابل رزرو در ' . $city . ' با قیمت شفاف، امکانات کامل و رزرو آنلاین.';
    $canonical .= '?city=' . rawurlencode($city);
}

$noindex = $page === 'reviews';

$html = (string) @file_get_contents(SITE_DIR . '/index.html');
if ($html === '') {
    http_response_code(500);
    exit('index.html not found');
}

$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$head = '<title data-rh="true">' . $esc($title) . "</title>\n"
    . '<meta data-rh="true" name="description" content="' . $esc($description) . "\" />\n"
    . '<link data-rh="true" rel="canonical" href="' . $esc($canonical) . "\" />\n"
    . '<meta property="og:site_name" content="' . $esc($siteName) . "\" />\n"
    . '<meta property="og:locale" content="fa_IR" />' . "\n"
    . '<meta property="og:type" content="website" />' . "\n"
    . '<meta property="og:title" content="' . $esc($title) . "\" />\n"
    . '<meta property="og:description" content="' . $esc($description) . "\" />\n"
    . '<meta property="og:url" content="' . $esc($canonical) . "\" />\n"
    . '<meta property="og:image" content="' . $esc($SITE . '/img/hero.jpg') . "\" />\n"
    . ($noindex ? '<meta name="robots" content="noindex, nofollow" />' . "\n" : '');

$html = preg_replace('/<title>[\s\S]*?<\/title>/i', '', $html, 1);
$html = preg_replace('/<meta\b[^>]*name="description"[^>]*>/i', '', (string) $html);
$html = preg_replace('/<link\b[^>]*rel="canonical"[^>]*>/i', '', (string) $html);
$html = preg_replace('/<\/head>/i', $head . '</head>', (string) $html, 1);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=300');
echo $html;
