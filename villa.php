<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$content = content();
$settings = is_array($content['settings'] ?? null) ? $content['settings'] : [];
$SITE = rtrim((string) ($settings['baseUrl'] ?? 'https://villa.vilajour.ir'), '/');
$DEFAULT_IMAGE = '/img/hero.jpg';

$id = isset($_GET['id']) ? (string) $_GET['id'] : '';
$villa = null;
foreach (($content['villas'] ?? []) as $candidate) {
    if (!is_array($candidate)) {
        continue;
    }
    if ((string) ($candidate['status'] ?? 'active') !== 'active') {
        continue;
    }
    if ((string) ($candidate['id'] ?? '') === $id || (string) ($candidate['slug'] ?? '') === $id) {
        $villa = $candidate;
        break;
    }
}

if (!$villa) {
    // ویلاهای حذف‌شده یا «در انتظار تأیید» نباید از فایل استاتیک قدیمی سرو شوند.
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    readfile(SITE_DIR . '/index.html');
    exit;
}

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fa_digits(string $value): string
{
    return strtr($value, [
        '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
        '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹', ',' => '٬',
    ]);
}

function fa_number($value): string
{
    return fa_digits(number_format((float) $value, 0, '.', ','));
}

function abs_url(string $src): string
{
    global $SITE;
    return str_starts_with($src, 'http') ? $src : $SITE . $src;
}

function json_ld(array $data): string
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return str_replace('<', '\u003c', (string) $json);
}

$id = (string) $villa['id'];
$url = $SITE . '/villa/' . rawurlencode($id);
$perNight = (int) ($villa['price'] ?? 0);
$discount = (int) ($villa['discount'] ?? 0);
if ($discount > 0) {
    $perNight = (int) (round(($perNight * (100 - $discount)) / 100 / 1000) * 1000);
}

$images = is_array($villa['images'] ?? null) && $villa['images'] ? array_values($villa['images']) : [$DEFAULT_IMAGE];
$amenities = is_array($villa['amenities'] ?? null) ? $villa['amenities'] : [];
$rules = is_array($villa['rules'] ?? null) ? $villa['rules'] : [];
$host = is_array($villa['host'] ?? null) ? $villa['host'] : [];
$amenityMap = is_array($content['amenities'] ?? null) ? $content['amenities'] : [];
$amenityLabel = function (string $key) use ($amenityMap): string {
    return (string) ($amenityMap[$key]['label'] ?? $key);
};

$specs = [
    ((int) ($villa['bedrooms'] ?? 0) > 0) ? fa_number($villa['bedrooms']) . ' اتاق خواب' : 'استودیو',
    fa_number($villa['size'] ?? 0) . ' متر مربع',
    fa_number($villa['beds'] ?? 0) . ' تخت',
    'ظرفیت ' . fa_number($villa['capacity'] ?? 0) . ' مسافر',
    fa_number($villa['baths'] ?? 0) . ' سرویس',
    !empty($villa['instantBooking']) ? 'رزرو فوری' : 'تأیید میزبان',
];

$thumbs = '';
foreach (array_slice($images, 0, 3) as $src) {
    $thumbs .= '<img src="' . e($src) . '" alt="' . e($villa['name'] ?? '') . '" loading="lazy" />';
}
$amenityHtml = '';
foreach ($amenities as $key) {
    $amenityHtml .= '<li>' . e($amenityLabel((string) $key)) . '</li>';
}
$rulesHtml = '';
foreach ($rules as $rule) {
    $rulesHtml .= '<li>' . e($rule) . '</li>';
}

$hostName = (string) ($host['name'] ?? '');
$hostColor = (string) ($host['color'] ?? '#009688');
$initial = $hostName !== '' ? mb_substr($hostName, 0, 1) : 'م';
$locationMeta = !empty($villa['area']) ? e($villa['area']) . '، ' : '';

$body = '<div class="seo-wrap" dir="rtl">
  <header class="seo-top">
    <a class="seo-brand" href="/">ویلا<span>جور</span></a>
    <a href="/search">همه اقامتگاه‌ها</a>
  </header>
  <nav class="seo-crumb" aria-label="مسیر صفحه">
    <a href="/">صفحه اصلی</a> ›
    <a href="/search?city=' . rawurlencode((string) ($villa['city'] ?? '')) . '">اجاره ویلا ' . e($villa['city'] ?? '') . '</a> ›
    <span>' . e($villa['name'] ?? '') . '</span>
  </nav>
  <h1 class="seo-h1">' . e($villa['name'] ?? '') . '</h1>
  <p class="seo-meta" data-rh="true">' . $locationMeta . e($villa['city'] ?? '') . ' · ' . e($villa['province'] ?? '') . ' · ' . e($villa['type'] ?? '') . '</p>
  <div class="seo-gallery">
    <img class="seo-main" src="' . e($images[0]) . '" alt="' . e($villa['name'] ?? '') . '" />
    <div class="seo-side">' . $thumbs . '</div>
  </div>
  <div class="seo-grid">
    <main>
      <section class="seo-card">
        <h2>مشخصات اقامتگاه</h2>
        <ul class="seo-specs">' . implode('', array_map(fn ($s) => '<li>' . $s . '</li>', $specs)) . '</ul>
      </section>
      <section class="seo-card">
        <h2>درباره اقامتگاه</h2>
        <p>' . e($villa['description'] ?? '') . '</p>
      </section>
      <section class="seo-card">
        <h2>امکانات</h2>
        <ul class="seo-amenities">' . $amenityHtml . '</ul>
      </section>
      <section class="seo-card">
        <h2>مقررات اقامتگاه</h2>
        <ul class="seo-rules">' . $rulesHtml . '</ul>
      </section>
      <section class="seo-card">
        <h2>میزبان</h2>
        <div class="seo-host">
          <span class="seo-avatar" style="background:' . e($hostColor) . '">' . e($initial) . '</span>
          <div>
            <strong>' . e($hostName) . '</strong>
            <div class="seo-note">میزبان از ' . e($host['since'] ?? '') . ' · پاسخ‌گویی به ' . fa_number($host['response'] ?? 0) . '٪ پیام‌ها</div>
          </div>
        </div>
      </section>
    </main>
    <aside class="seo-card">
      <div>'
    . (!empty($discount) ? '<span class="seo-old">' . fa_number($villa['price'] ?? 0) . ' تومان</span>' : '')
    . '
        <div class="seo-price">' . fa_number($perNight) . ' تومان <small style="font-size:13px;color:#666;font-weight:400">/ شب</small></div>
      </div>
      <p class="seo-note">ظرفیت ' . fa_number($villa['capacity'] ?? 0) . ' نفر · حداقل اقامت ' . (!empty($villa['instantBooking']) ? '۱' : '۲') . ' شب</p>
      <a class="seo-btn" href="/villa/' . e($id) . '">مشاهده و رزرو در ویلاجور</a>
      <p class="seo-note">قیمت شفاف · پشتیبانی هر روز · ضمانت تحویل</p>
    </aside>
  </div>
</div>';

$title = ($villa['name'] ?? '') . ' | اجاره ' . ($villa['type'] ?? '') . ' در ' . ($villa['city'] ?? '') . ' - ویلاجور';
$description = mb_substr((string) ($villa['description'] ?? ''), 0, 150) . '… ظرفیت ' . ($villa['capacity'] ?? 0) . ' نفر، ' . ($villa['bedrooms'] ?? 0) . ' اتاق خواب. رزرو آنلاین در ویلاجور.';
$image = abs_url((string) ($images[0] ?? $DEFAULT_IMAGE));

$amenityFeatures = [];
foreach ($amenities as $key) {
    $amenityFeatures[] = [
        '@type' => 'LocationFeatureSpecification',
        'name' => $amenityLabel((string) $key),
        'value' => true,
    ];
}

$lodging = [
    '@context' => 'https://schema.org',
    '@type' => 'LodgingBusiness',
    'name' => (string) ($villa['name'] ?? ''),
    'description' => (string) ($villa['description'] ?? ''),
    'url' => $url,
    'image' => array_map('abs_url', $images),
    'priceRange' => number_format((float) ($villa['price'] ?? 0), 0, '.', ',') . ' IRR / شب',
    'address' => [
        '@type' => 'PostalAddress',
        'addressLocality' => (string) ($villa['city'] ?? ''),
        'addressRegion' => (string) ($villa['province'] ?? ''),
        'addressCountry' => 'IR',
    ],
    'geo' => [
        '@type' => 'GeoCoordinates',
        'latitude' => (float) ($villa['geo']['lat'] ?? 32.3806),
        'longitude' => (float) ($villa['geo']['lng'] ?? 48.4058),
    ],
    'amenityFeature' => $amenityFeatures,
    'numberOfRooms' => (int) ($villa['bedrooms'] ?? 0),
    'occupancy' => ['@type' => 'QuantitativeValue', 'maxValue' => (int) ($villa['capacity'] ?? 0)],
];

$breadcrumb = [
    '@context' => 'https://schema.org',
    '@type' => 'BreadcrumbList',
    'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => 'صفحه اصلی', 'item' => $SITE . '/'],
        [
            '@type' => 'ListItem',
            'position' => 2,
            'name' => 'اجاره ویلا در ' . ($villa['city'] ?? ''),
            'item' => $SITE . '/search?city=' . rawurlencode((string) ($villa['city'] ?? '')),
        ],
        ['@type' => 'ListItem', 'position' => 3, 'name' => (string) ($villa['name'] ?? ''), 'item' => $url],
    ],
];

$head = '    <title>' . e($title) . '</title>
    <meta data-rh="true" name="description" content="' . e($description) . '" />
    <link data-rh="true" rel="canonical" href="' . e($url) . '" />
    <meta data-rh="true" property="og:site_name" content="' . e($settings['siteName'] ?? 'ویلاجور') . '" />
    <meta data-rh="true" property="og:locale" content="fa_IR" />
    <meta data-rh="true" property="og:type" content="article" />
    <meta data-rh="true" property="og:title" content="' . e($title) . '" />
    <meta data-rh="true" property="og:description" content="' . e($description) . '" />
    <meta data-rh="true" property="og:url" content="' . e($url) . '" />
    <meta data-rh="true" property="og:image" content="' . e($image) . '" />
    <meta data-rh="true" name="twitter:card" content="summary_large_image" />
    <meta data-rh="true" name="twitter:title" content="' . e($title) . '" />
    <meta data-rh="true" name="twitter:description" content="' . e($description) . '" />
    <meta data-rh="true" name="twitter:image" content="' . e($image) . '" />
    <script data-rh="true" type="application/ld+json">' . json_ld($lodging) . '</script>
    <script data-rh="true" type="application/ld+json">' . json_ld($breadcrumb) . '</script>
';

$css = (string) @file_get_contents(__DIR__ . '/villa.css');
$template = (string) @file_get_contents(SITE_DIR . '/index.html');

if ($template === '') {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'index.html یافت نشد.';
    exit;
}

$html = preg_replace('/<title>[\s\S]*?<\/title>/', '', $template, 1);
$html = preg_replace('/<meta\b[^>]*name="description"[^>]*>/i', '', (string) $html);
$html = preg_replace('/<\/head>/', $head . '  </head>', (string) $html, 1);
$html = preg_replace('/<div id="root"><\/div>/', '<div id="root">' . $body . '</div>', (string) $html, 1);
$html = preg_replace('/(<meta name="theme-color"[^>]*>)/', '$1' . "\n    <style>" . $css . '</style>', (string) $html, 1);

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=30, must-revalidate');
echo $html;
