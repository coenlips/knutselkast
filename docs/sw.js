// Service worker van de knutselkast: alleen voor pushmeldingen (er wordt niets gecachet).
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));

self.addEventListener('push', e => {
  let m = {};
  try { m = e.data ? e.data.json() : {}; } catch (err) { m = { body: e.data ? e.data.text() : '' }; }
  e.waitUntil(self.registration.showNotification(m.title || 'Onze knutselkast', {
    body: m.body || 'Er hangt een nieuw werkje in de kast!',
    icon: 'icon-192.png',
    badge: 'icon-192.png',
    tag: m.tag || 'kk-nieuw',
    renotify: true,
    data: { work: m.work || '' }
  }));
});

self.addEventListener('notificationclick', e => {
  e.notification.close();
  const work = (e.notification.data && e.notification.data.work) || '';
  const url = new URL(work ? './?w=' + encodeURIComponent(work) : './', self.registration.scope).href;
  e.waitUntil((async () => {
    const list = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const c of list) {
      if (c.url.startsWith(self.registration.scope)) {
        await c.focus();
        if (work) c.postMessage({ open: work });
        return;
      }
    }
    await self.clients.openWindow(url);
  })());
});
