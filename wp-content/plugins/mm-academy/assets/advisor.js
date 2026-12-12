(() => {
  'use strict';

  const formatNumber = new Intl.NumberFormat('fa-IR', { useGrouping: false });

  function element(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text) node.textContent = text;
    return node;
  }

  function icon(className, text) {
    const node = element('span', className, text);
    node.setAttribute('aria-hidden', 'true');
    return node;
  }

  function safeUrl(value) {
    if (typeof value !== 'string' || !value) return null;
    try {
      const url = new URL(value, document.baseURI);
      return ['http:', 'https:'].includes(url.protocol) ? url.href : null;
    } catch {
      return null;
    }
  }

  function cardMarkup(card) {
    const url = safeUrl(card?.url);
    if (!url || !card.title) return null;

    const article = element('article', 'mm-advisor__card');
    const imageUrl = safeUrl(card.image);
    if (imageUrl) {
      const image = element('img');
      image.src = imageUrl;
      image.alt = '';
      image.loading = 'lazy';
      image.decoding = 'async';
      image.addEventListener('error', () => image.remove(), { once: true });
      article.append(image);
    }

    const body = element('div', 'mm-advisor__card-body');
    body.append(element('h3', '', card.title));
    if (card.reason) body.append(element('p', '', card.reason));

    if (Array.isArray(card.sections) && card.sections.length) {
      const sections = element('ul');
      sections.setAttribute('aria-label', 'سرفصل‌های آموزش');
      card.sections.forEach((section) => {
        if (!section?.title) return;
        const item = element('li', '', section.title);
        if (Number.isFinite(section.minutes) && section.minutes > 0) {
          item.append(element('span', 'mm-advisor__section-time', ` · ${formatNumber.format(section.minutes)} دقیقه`));
        }
        sections.append(item);
      });
      if (sections.childElementCount) body.append(sections);
    }

    const actions = element('div', 'mm-advisor__card-actions');
    const label = card.owned ? 'رفتن به آموزش‌های من' : 'مشاهدهٔ آموزش';
    const link = element('a', '', label);
    link.href = url;
    link.setAttribute('aria-label', `${label}، ${card.title}`);
    link.append(icon('', '←'));
    actions.append(link);
    if (card.price && !card.owned) actions.append(element('span', 'mm-advisor__card-price', card.price));
    body.append(actions);
    article.append(body);
    return article;
  }

  function renderTurn(messages, text, data, catalogUrl) {
    const turn = element('div', 'mm-advisor__turn');
    const request = element('p', 'mm-advisor__message mm-advisor__message--user', text);
    const reply = element('section', 'mm-advisor__reply');
    const speaker = element('p', 'mm-advisor__reply-label');
    speaker.append(icon('mm-advisor__mark'), 'راهنمای یادگیری');
    const answer = element('p', 'mm-advisor__message mm-advisor__message--guide', data.answer);
    answer.tabIndex = -1;
    reply.append(speaker, answer);

    const cards = element('div', 'mm-advisor__cards');
    data.cards.forEach((card) => {
      const article = cardMarkup(card);
      if (article) cards.append(article);
    });
    const cardCount = cards.childElementCount;
    if (cardCount) reply.append(cards);

    if (data.question) reply.append(element('p', 'mm-advisor__question', data.question));
    if (Array.isArray(data.followups) && data.followups.length) {
      const followups = element('div', 'mm-advisor__followups');
      followups.setAttribute('role', 'group');
      followups.setAttribute('aria-label', 'پرسش‌های پیشنهادی برای ادامه');
      data.followups.forEach((followup) => {
        if (!followup?.label || !followup.prompt) return;
        const button = element('button', '', followup.label);
        button.type = 'button';
        button.dataset.mmPrompt = followup.prompt;
        followups.append(button);
      });
      if (followups.childElementCount) reply.append(followups);
    }

    if (!cardCount && catalogUrl) {
      const empty = element('div', 'mm-advisor__empty');
      const link = element('a', '', 'مرور فهرست آموزش‌ها');
      link.href = catalogUrl;
      link.append(icon('', '←'));
      empty.append(link);
      reply.append(empty);
    }

    turn.append(request, reply);
    messages.append(turn);
    return { answer, cardCount };
  }

  function initialize(root) {
    const form = root.querySelector('.mm-advisor__form');
    const input = form.elements.message;
    const messages = root.querySelector('[data-mm-messages]');
    const status = root.querySelector('[data-mm-status]');
    const pending = root.querySelector('[data-mm-pending]');
    const counter = root.querySelector('[data-mm-count]');
    const reset = root.querySelector('[data-mm-reset]');
    const submit = form.querySelector('[type="submit"]');
    const submitLabel = submit.querySelector('[data-mm-submit-label]');
    const catalogUrl = safeUrl(root.dataset.catalog);
    let history = [];
    let requestPending = false;

    function announce(text, error = false) {
      status.toggleAttribute('data-error', error);
      status.textContent = text;
    }

    function updateCounter() {
      counter.textContent = `${formatNumber.format(input.value.length)} / ${formatNumber.format(input.maxLength)}`;
      input.setCustomValidity('');
    }

    function setPending(value) {
      requestPending = value;
      submit.disabled = value;
      reset.disabled = value;
      pending.hidden = !value;
      root.toggleAttribute('data-pending', value);
      messages.setAttribute('aria-busy', String(value));
      submitLabel.textContent = value ? 'در حال بررسی' : 'پیدا کردن آموزش';
    }

    function applyPrompt(prompt) {
      if (typeof prompt !== 'string' || !prompt.trim()) return;
      input.value = prompt.slice(0, input.maxLength);
      updateCounter();
      input.focus();
    }

    submit.disabled = false;
    input.addEventListener('input', updateCounter);
    root.addEventListener('click', (event) => {
      const button = event.target.closest('[data-mm-prompt]');
      if (button && root.contains(button)) applyPrompt(button.dataset.mmPrompt);
    });

    reset.addEventListener('click', () => {
      history = [];
      messages.replaceChildren();
      form.reset();
      updateCounter();
      reset.hidden = true;
      announce('گفت‌وگو پاک شد.');
      input.focus();
    });

    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (requestPending) return;

      const draft = input.value;
      const text = draft.trim();
      if (!text) {
        input.setCustomValidity('لطفاً پرسش خود را بنویسید.');
        input.reportValidity();
        return;
      }

      setPending(true);
      announce('در حال بررسی آموزش‌ها.');
      const payload = new URLSearchParams({
        action: 'mm_academy_advisor',
        nonce: root.dataset.nonce,
        message: text,
        history: JSON.stringify(history),
        consent: form.elements.consent?.checked ? '1' : '0',
      });
      const controller = new AbortController();
      const timeout = window.setTimeout(() => controller.abort(), 34000);
      let focusTarget;

      try {
        const response = await fetch(root.dataset.endpoint, {
          method: 'POST',
          credentials: 'same-origin',
          body: payload,
          signal: controller.signal,
        });
        const result = await response.json().catch(() => null);
        const data = result?.data;
        if (!response.ok || !result?.success || typeof data?.answer !== 'string' || !Array.isArray(data.cards)) {
          const message = response.status === 403
            ? 'صفحه را تازه کنید تا بتوانید پرسش را دوباره بفرستید.'
            : 'پاسخ دریافت نشد. دوباره تلاش کنید.';
          throw new Error(typeof data?.message === 'string' ? data.message : message);
        }

        const { answer, cardCount } = renderTurn(messages, text, data, catalogUrl);
        history = [...history, text, data.answer].slice(-4);
        reset.hidden = false;
        const active = document.activeElement;
        if (input.value === draft) {
          input.value = '';
          updateCounter();
          if (active === input || active === submit || active === document.body) focusTarget = answer;
        }
        announce(cardCount
          ? `${formatNumber.format(cardCount)} آموزش پیدا شد. پاسخ در بخش گفت‌وگوست.`
          : 'پاسخ راهنما در بخش گفت‌وگوست.');
      } catch (error) {
        const message = error.name === 'AbortError'
          ? 'دریافت پاسخ طول کشید. دوباره تلاش کنید.'
          : error instanceof TypeError
            ? 'ارتباط با راهنما برقرار نشد. دوباره تلاش کنید.'
            : error.message;
        announce(message, true);
        if (document.activeElement === document.body) focusTarget = submit;
      } finally {
        window.clearTimeout(timeout);
        setPending(false);
        if (focusTarget) {
          const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
          focusTarget.focus({ preventScroll: true });
          focusTarget.scrollIntoView({ block: 'nearest', behavior: reducedMotion ? 'instant' : 'smooth' });
        }
      }
    });

    return applyPrompt;
  }

  const advisors = Array.from(document.querySelectorAll('[data-mm-advisor]'), initialize);
  if (advisors.length) {
    window.addEventListener('mm:advisor-prompt', (event) => {
      advisors[0](typeof event.detail === 'string' ? event.detail : event.detail?.prompt);
    });
  }
})();
