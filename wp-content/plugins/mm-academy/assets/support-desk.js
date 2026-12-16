(() => {
  'use strict';
  const desk = document.querySelector('[data-mm-desk]');
  if (!desk) return;
  const reports = desk.querySelector('.mm-reports');
  const status = desk.querySelector('[data-mm-status]');
  const search = desk.querySelector('input[name="q"]');
  if (search) {
    const full = search.placeholder;
    const compact = window.matchMedia('(max-width: 640px)');
    const label = () => { search.placeholder = compact.matches ? 'نام یا موبایل' : full; };
    label();
    compact.addEventListener?.('change', label);
  }
  let request;
  let changed = false;

  function addCopyButtons(scope) {
    if (!navigator.clipboard?.writeText) return;
    scope.querySelectorAll('[data-mm-copy]').forEach(text => {
      if (!text.textContent.trim()) return;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'mm-copy dashicons dashicons-admin-page';
      button.title = 'کپی ' + text.dataset.mmCopy;
      button.setAttribute('aria-label', button.title);
      button.addEventListener('click', async () => {
        try {
          await navigator.clipboard.writeText(text.textContent.trim());
          status.textContent = text.dataset.mmCopy + ' کپی شد.';
          button.classList.add('is-copied');
          setTimeout(() => button.classList.remove('is-copied'), 1600);
        } catch {
          const selection = window.getSelection();
          selection.selectAllChildren(text);
          status.textContent = 'متن انتخاب شد. از گزینهٔ کپی مرورگر استفاده کنید.';
        }
      });
      text.after(button);
    });
  }
  addCopyButtons(desk);

  document.addEventListener('click', event => {
    if (reports?.open && !reports.contains(event.target)) reports.open = false;
  });
  desk.addEventListener('keydown', event => {
    if (event.key === 'Escape' && reports?.open) {
      reports.open = false;
      reports.querySelector('summary').focus();
    }
  });
  desk.addEventListener('input', event => {
    if (event.target.closest('.mm-detail form')) changed = true;
  });
  window.addEventListener('beforeunload', event => {
    if (!changed) return;
    event.preventDefault();
    event.returnValue = true;
  });
  desk.addEventListener('submit', event => {
    const form = event.target;
    const message = event.submitter?.dataset.mmConfirm;
    if (form.getAttribute('aria-busy') === 'true' || (message && !window.confirm(message))) {
      event.preventDefault();
      return;
    }
    if (!form.closest('.mm-detail')) return;
    // Keep the submitter enabled so its operation is part of the POST.
    changed = false;
    form.setAttribute('aria-busy', 'true');
  });
  window.addEventListener('pageshow', () => {
    desk.querySelectorAll('form[aria-busy]').forEach(form => form.removeAttribute('aria-busy'));
  });

  function expand(row, open) {
    const button = row.querySelector('[data-mm-toggle]');
    row.classList.toggle('is-open', open);
    button.href = open ? desk.dataset.list : button.dataset.openUrl;
    button.setAttribute('aria-expanded', String(open));
    button.firstElementChild.textContent = open ? 'بستن' : 'بررسی';
    const target = row.querySelector('.mm-case');
    target.hidden = !open;
    if (!open) {
      target.firstElementChild.replaceChildren();
      if (row.hasAttribute('data-mm-pinned')) row.remove();
    }
  }

  desk.addEventListener('click', async event => {
    const link = event.target.closest('a[data-mm-open],a[data-mm-toggle]');
    if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey ||
        event.altKey || event.shiftKey || !window.fetch || !window.AbortController) return;
    // Let the server restore the empty state when the last resolved entry leaves a queue.
    if (link.matches('[data-mm-toggle][aria-expanded="true"]') &&
        link.closest('[data-mm-pinned]') && desk.querySelectorAll('.mm-student').length === 1) return;
    const url = new URL(link.href);
    if (url.origin !== location.origin) return;
    event.preventDefault();
    if (changed && !window.confirm('تغییرات ثبت نشده‌اند. از این بخش خارج می‌شوید؟')) return;
    const row = link.closest('.mm-student');
    const previous = desk.querySelector('.mm-student.is-open');
    request?.abort();
    if (previous === row && link.hasAttribute('data-mm-toggle')) {
      expand(row, false);
      changed = false;
      status.textContent = '';
      history.replaceState(history.state, '', desk.dataset.list);
      return;
    }
    request = new AbortController();
    const { signal } = request;
    row.setAttribute('aria-busy', 'true');
    status.textContent = 'در حال دریافت پرونده…';
    try {
      const response = await fetch(url, { signal, cache: 'no-store', headers: { 'X-MM-Desk': 'student' } });
      if (!response.ok) throw new Error();
      const html = new DOMParser().parseFromString(await response.text(), 'text/html');
      const detail = html.querySelector('[data-mm-detail]');
      if (signal.aborted) return;
      if (!detail || row.id !== 'mm-student-' + detail.dataset.mmDetail) throw new Error();
      if (previous && previous !== row) expand(previous, false);
      row.querySelector('.mm-case td').replaceChildren(detail);
      addCopyButtons(detail);
      expand(row, true);
      changed = false;
      history.replaceState(history.state, '', url);
      detail.focus({ preventScroll: true });
      const rect = row.getBoundingClientRect();
      if (rect.top < 40 || rect.top > innerHeight / 3) row.scrollIntoView({ block: 'start' });
      status.textContent = 'پرونده باز شد';
    } catch (error) {
      if (!signal.aborted) {
        changed = false;
        location.assign(url.href);
      }
    } finally {
      row.removeAttribute('aria-busy');
    }
  });
})();
