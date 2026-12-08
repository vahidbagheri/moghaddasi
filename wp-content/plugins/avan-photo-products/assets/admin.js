(function () {
  'use strict';

  const root = document.querySelector('.avan-photo-pack');
  const config = window.AvanPhotoPack;
  if (!root || !config) return;

  let snapshot = config.initial;
  let busy = false;
  const start = root.querySelector('[data-avan-start]');
  const live = root.querySelector('[data-avan-live]');
  const progress = root.querySelector('[data-avan-progress]');
  const progressText = root.querySelector('[data-avan-progress-text]');
  const labels = { done: 'تکمیل شده', pending: 'در انتظار', blocked: 'نیاز به بررسی', importing: 'در حال ورود', failed: 'ناموفق' };
  const rows = new Map(Array.from(root.querySelectorAll('[data-avan-key]')).map(row => [row.dataset.avanKey, row]));

  function render() {
    let completed = 0;
    snapshot.products.forEach(item => {
      const row = rows.get(item.key);
      if (!row) return;
      if (item.state === 'done') completed++;
      row.dataset.state = item.state;
      row.querySelector('[data-avan-badge]').textContent = labels[item.state] || labels.pending;
      row.querySelector('[data-avan-message]').textContent = item.message;
      const edit = row.querySelector('[data-avan-edit]');
      edit.hidden = !item.edit_url;
      if (item.edit_url) edit.href = item.edit_url;
      const retry = row.querySelector('[data-avan-retry]');
      retry.hidden = item.state !== 'failed';
      retry.disabled = busy || !snapshot.ready;
    });
    progress.max = Math.max(1, snapshot.products.length);
    progress.value = completed;
    progressText.textContent = `${completed.toLocaleString('fa-IR')} از ${snapshot.products.length.toLocaleString('fa-IR')} محصول تکمیل شده`;
    start.disabled = busy || !snapshot.ready || completed === snapshot.products.length;
    start.textContent = busy ? 'در حال ورود محصولات…' : completed === snapshot.products.length && completed ? 'همهٔ محصولات تکمیل شده‌اند' : completed ? 'ادامهٔ ورود محصولات' : 'شروع ورود محصولات';
  }

  async function request(action, key) {
    const body = new FormData();
    body.append('action', action);
    body.append('nonce', config.nonce);
    if (key) body.append('key', key);
    const response = await fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body });
    let result;
    try { result = await response.json(); }
    catch (_) { throw new Error(response.status === 403 ? 'مجوز یا نشست شما معتبر نیست. صفحه را تازه کنید و دوباره تلاش کنید.' : 'پاسخ سرور قابل خواندن نیست. برای بررسی وضعیت، صفحه را تازه کنید.'); }
    if (!response.ok || !result.success) throw new Error(result.data && result.data.message ? result.data.message : 'عملیات انجام نشد. صفحه را تازه کنید و دوباره تلاش کنید.');
    return result.data;
  }

  async function importOne(item) {
    item.state = 'importing';
    item.message = 'در حال بررسی تصاویر و ذخیرهٔ محصول…';
    live.textContent = `در حال ورود «${item.title}»؛ لطفاً این صفحه را باز نگه دارید.`;
    render();
    try {
      const result = await request('avan_photo_pack_import', item.key);
      Object.assign(item, result);
    } catch (error) {
      // A lost HTTP response can follow a successful save; reconcile from the durable marker.
      try {
        const fresh = await request('avan_photo_pack_status');
        const saved = fresh.products.find(candidate => candidate.key === item.key);
        if (saved && saved.state === 'done') { Object.assign(item, saved); render(); return; }
      } catch (_) { /* Keep the original, useful failure message. */ }
      item.state = 'failed';
      item.message = error.message || 'اتصال قطع شد. می‌توانید دوباره تلاش کنید.';
    }
    render();
  }

  async function run(items) {
    if (busy || !snapshot.ready || !items.length) return;
    busy = true;
    render();
    try {
      for (const item of items) await importOne(item);
    } finally {
      busy = false;
      const failed = snapshot.products.filter(item => item.state === 'failed').length;
      live.textContent = failed ? `ورود پایان یافت؛ ${failed.toLocaleString('fa-IR')} مورد به تلاش دوباره نیاز دارد. علت هر خطا کنار همان محصول نوشته شده است.` : 'ورود محصولات تکمیل شد. از لینک ویرایش هر محصول می‌توانید نتیجه را بررسی کنید.';
      render();
    }
  }

  start.addEventListener('click', () => run(snapshot.products.filter(item => item.state === 'pending' || item.state === 'failed')));
  root.addEventListener('click', event => {
    const retry = event.target.closest('[data-avan-retry]');
    if (!retry || !root.contains(retry)) return;
    const row = retry.closest('[data-avan-key]');
    const item = snapshot.products.find(candidate => candidate.key === row.dataset.avanKey);
    if (item && item.state === 'failed') run([item]);
  });
  window.addEventListener('beforeunload', event => {
    if (busy) { event.preventDefault(); event.returnValue = ''; }
  });
  render();
}());
