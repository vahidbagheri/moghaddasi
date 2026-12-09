(() => {
  'use strict';
  document.querySelectorAll('[data-mm-course]').forEach((form) => {
    const modes = form.querySelectorAll('[name="mm_mode"]');
    const checkboxes = form.querySelectorAll('[name="mm_sections[]"]');
    const total = form.querySelector('.mm-quote-total');
    const count = form.querySelector('.mm-quote-count');
    const message = form.querySelector('.mm-quote-message');
    const button = form.querySelector('.mm-add-course');
    const fingerprint = form.querySelector('[name="quote_fingerprint"]');
    let controller;
    let sequence = 0;
    let pending = false;

    function syncMode() {
      const full = form.querySelector('[name="mm_mode"]:checked')?.value === 'full';
      form.classList.toggle('is-full', full);
      checkboxes.forEach((checkbox) => {
        // Keep the ability to click a section to switch into selected mode.
        checkbox.closest('.mm-section-row')?.classList.toggle('is-included', full && !checkbox.closest('.is-owned'));
        if (full) checkbox.checked = !checkbox.closest('.is-owned');
        else if (checkbox.dataset.mmSelectable !== '1') checkbox.checked = false;
      });
    }

    async function quote() {
      syncMode();
      controller?.abort();
      controller = new AbortController();
      const current = ++sequence;
      const data = new FormData(form);
      data.set('action', 'mm_academy_quote');
      data.set('nonce', window.mmAcademy?.nonce || data.get('nonce'));
      fingerprint.value = '';
      button.disabled = true;
      pending = true;
      form.setAttribute('aria-busy', 'true');
      message.textContent = 'در حال محاسبه مبلغ…';
      try {
        const response = await fetch(window.mmAcademy.ajaxUrl, {
          method: 'POST', body: data, credentials: 'same-origin', signal: controller.signal,
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const result = await response.json();
        if (current !== sequence) return;
        if (!response.ok || !result.success) throw new Error(result.data?.message || 'محاسبه قیمت انجام نشد. صفحه را تازه کنید.');
        // Server-owned price markup contains only wc_price presentation.
        const price = new DOMParser().parseFromString(result.data.total_html, 'text/html');
        total.textContent = price.body.textContent;
        count.textContent = `${new Intl.NumberFormat('fa-IR').format(result.data.count)} ${form.dataset.mmBundle === '1' ? 'دوره' : 'سرفصل'}`;
        fingerprint.value = result.data.fingerprint;
        message.textContent = result.data.message || '';
        button.disabled = !result.data.can_purchase;
      } catch (error) {
        if (error.name === 'AbortError' || current !== sequence) return;
        total.textContent = '—';
        count.textContent = '';
        message.textContent = error.message;
        button.disabled = true;
      } finally {
        if (current === sequence) {
          pending = false;
          form.removeAttribute('aria-busy');
        }
      }
    }

    modes.forEach((radio) => radio.addEventListener('change', quote));
    checkboxes.forEach((checkbox) => checkbox.addEventListener('change', () => {
      const selectedMode = form.querySelector('[name="mm_mode"][value="selected"]');
      if (selectedMode) selectedMode.checked = true;
      quote();
    }));
    form.addEventListener('submit', (event) => {
      if (pending || button.disabled || !fingerprint.value) {
        event.preventDefault();
        if (!pending) quote();
        return;
      }
      button.disabled = true;
      button.textContent = 'در حال افزودن به سبد…';
    });
    syncMode();
    if (form.querySelector('[name="mm_mode"]:checked')?.value === 'selected') {
      if ([...checkboxes].some((checkbox) => checkbox.checked && !checkbox.disabled)) quote();
      else button.disabled = true;
    }
  });
})();
