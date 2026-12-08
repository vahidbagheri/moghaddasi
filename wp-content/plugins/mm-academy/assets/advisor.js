(() => {
  'use strict';
  const nodes = Array.from(document.querySelectorAll('[data-mm-advisor]'));
  nodes.forEach((root) => {
    const form = root.querySelector('form');
    const input = form.elements.message;
    const messages = root.querySelector('.mm-advisor__messages');
    const status = root.querySelector('[role="status"]');
    const submit = form.querySelector('[type="submit"]');
    const history = [];
    const message = (text, who) => {
      const item = document.createElement('p');
      item.className = `mm-advisor__message mm-advisor__message--${who}`;
      item.textContent = text;
      messages.append(item);
    };
    root.addEventListener('click', (event) => {
      const chip = event.target.closest('[data-mm-prompt]');
      if (chip) { input.value = chip.dataset.mmPrompt; input.focus(); }
    });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const text = input.value.trim();
      if (!text || submit.disabled) return;
      submit.disabled = true;
      status.textContent = 'در حال بررسی آموزش‌های مرتبط…';
      root.setAttribute('aria-busy', 'true');
      const data = new URLSearchParams({ action: 'mm_academy_advisor', nonce: root.dataset.nonce, message: text, history: JSON.stringify(history.slice(-4)), consent: form.elements.consent?.checked ? '1' : '0' });
      try {
        const response = await fetch(root.dataset.endpoint, { method: 'POST', credentials: 'same-origin', body: data });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.data?.message || 'پاسخ دریافت نشد؛ صفحه را تازه کنید و دوباره تلاش کنید.');
        message(text, 'user');
        message(result.data.answer + (result.data.question ? '\n' + result.data.question : ''), 'guide');
        const cards = document.createElement('div'); cards.className = 'mm-advisor__cards';
        result.data.cards.forEach((card) => {
          const article = document.createElement('article');
          const title = document.createElement('h3'); title.textContent = card.title;
          const explanation = document.createElement('p'); explanation.textContent = card.reason;
          const link = document.createElement('a'); link.href = card.url; link.textContent = card.owned ? 'مشاهده در آموزش‌های من ←' : 'مشاهده سرفصل‌های پیشنهادی ←';
          article.append(title, explanation);
          if (card.price && !card.owned) { const price = document.createElement('span'); price.textContent = card.price; article.append(price); }
          article.append(link); cards.append(article);
        });
        if (cards.childElementCount) messages.append(cards);
        history.push(text, result.data.answer);
        input.value = '';
        status.textContent = result.data.mode === 'catalogue' ? 'نتیجه بر اساس جست‌وجوی موضوعی در آموزش‌ها' : 'پیشنهادها را با هدف و پیش‌نیازهای خود تطبیق دهید.';
      } catch (error) { status.textContent = error.message; }
      finally { root.removeAttribute('aria-busy'); submit.disabled = false; }
    });
  });
  window.addEventListener('mm:advisor-prompt', (event) => {
    const root = nodes[0]; if (!root) return;
    const input = root.querySelector('textarea');
    input.value = typeof event.detail === 'string' ? event.detail : (event.detail?.prompt || '');
    root.scrollIntoView({ behavior: 'smooth', block: 'center' }); input.focus({ preventScroll: true });
  });
})();
