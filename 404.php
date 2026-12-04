<?php
declare(strict_types=1);

/**
 * پاسخ ۴۰۴ واقعی برای آدرس‌های ناشناخته: همان اپلیکیشن را با کد وضعیت ۴۰۴ برمی‌گرداند
 * تا صفحهٔ «پیدا نشد» نمایش داده شود و موتور جست‌وجو هم آن را ۴۰۴ ببیند.
 */
http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

$index = dirname(__DIR__) . '/index.html';
if (is_file($index)) {
    readfile($index);
    return;
}
echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>صفحه پیدا نشد | ویلاجور</title><body style="font-family:Tahoma,sans-serif;padding:40px;text-align:center"><h1>۴۰۴ — صفحه پیدا نشد</h1><p><a href="/">بازگشت به صفحهٔ اصلی</a></p></body></html>';
