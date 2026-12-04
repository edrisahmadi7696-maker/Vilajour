<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$content = content();
$settings = is_array($content['settings'] ?? null) ? $content['settings'] : [];
$SITE = rtrim((string) ($settings['baseUrl'] ?? 'https://villa.vilajour.ir'), '/');
$lastmod = gmdate('Y-m-d');
if (!empty($content['updatedAt'])) {
    $time = strtotime((string) $content['updatedAt']);
    if ($time) {
        $lastmod = gmdate('Y-m-d', $time);
    }
}

$entries = [];
$add = function (string $path, string $changefreq = 'monthly', string $priority = '0.5') use (&$entries, $SITE): void {
    $entries[] = ['loc' => $SITE . $path, 'changefreq' => $changefreq, 'priority' => $priority];
};

$add('/', 'daily', '1.0');
$add('/search', 'daily', '0.9');

$cityCounts = [];
foreach (($content['villas'] ?? []) as $villa) {
    if ((string) ($villa['status'] ?? 'active') !== 'active') {
        continue;
    }
    $city = (string) ($villa['city'] ?? '');
    if ($city !== '') {
        $cityCounts[$city] = ($cityCounts[$city] ?? 0) + 1;
    }
}
foreach ($cityCounts as $city => $count) {
    $add('/search?city=' . rawurlencode($city), 'weekly', $count > 1 ? '0.8' : '0.7');
}
// فقط ویلاهای منتشرشده در سایت‌مپ می‌آیند.
foreach (($content['villas'] ?? []) as $villa) {
    if (isset($villa['id']) && (string) ($villa['status'] ?? 'active') === 'active') {
        $add('/villa/' . rawurlencode((string) $villa['id']), 'weekly', '0.8');
    }
}
// صفحات عمومی؛ صفحات خصوصی (سفرها، علاقه‌مندی، حساب و ...) عمداً اضافه نمی‌شوند.
foreach (['/host', '/app', '/about', '/faq', '/guide', '/guarantee', '/rules', '/support'] as $path) {
    $add($path, 'monthly', $path === '/host' ? '0.7' : '0.4');
}

$esc = fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');

$xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
$xml .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
foreach ($entries as $entry) {
    $xml .= "  <url>\n";
    $xml .= '    <loc>' . $esc($entry['loc']) . "</loc>\n";
    $xml .= '    <lastmod>' . $lastmod . "</lastmod>\n";
    $xml .= '    <changefreq>' . $entry['changefreq'] . "</changefreq>\n";
    $xml .= '    <priority>' . $entry['priority'] . "</priority>\n";
    $xml .= "  </url>\n";
}
$xml .= "</urlset>\n";

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=300');
echo $xml;
