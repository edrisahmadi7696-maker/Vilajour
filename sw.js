const CACHE = "vilajour-v6";
// hero.jpg عمداً در کش نیست؛ تصویر سنگین است و نصب سرویس‌ورکر را کند می‌کرد.
const SHELL = ["/", "/manifest.webmanifest", "/icon.svg"];

self.addEventListener("install", (event) => {
  event.waitUntil(
    caches
      .open(CACHE)
      .then((cache) => cache.addAll(SHELL))
      .then(() => self.skipWaiting()),
  );
});

self.addEventListener("activate", (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim()),
  );
});

self.addEventListener("fetch", (event) => {
  const { request } = event;
  if (request.method !== "GET" || new URL(request.url).origin !== self.location.origin) return;

  // دادهٔ پنل مدیریت هرگز از کش سرو نمی‌شود تا ویرایش‌ها فوراً دیده شوند
  if (new URL(request.url).pathname.startsWith("/api/")) return;

  // پاسخ‌های خطا (۴۰۴/۵۰۳ و ...) کش نمی‌شوند تا بعداً صفحهٔ اشتباه گیر نکند
  const store = (response) => {
    if (response.ok) {
      const copy = response.clone();
      caches.open(CACHE).then((cache) => cache.put(request, copy));
    }
    return response;
  };

  if (request.mode === "navigate") {
    event.respondWith(
      fetch(request)
        .then(store)
        .catch(() => caches.match(request).then((hit) => hit || caches.match("/"))),
    );
    return;
  }

  event.respondWith(
    caches.match(request).then((hit) => {
      if (hit) return hit;
      return fetch(request).then(store);
    }),
  );
});
