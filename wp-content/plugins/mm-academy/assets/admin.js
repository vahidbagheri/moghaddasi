(() => {
  'use strict';
  const list = document.getElementById('mm-admin-sections');
  if (!list) return;
  const template = document.getElementById('mm-section-template');
  const panel = document.getElementById('mm-academy-product-data');
  const mode = document.getElementById('_mm_academy_delivery_mode');
  function updateMode() {
    panel.classList.toggle('mm-mode-bundle', mode?.value === 'bundle');
    panel.classList.toggle('mm-mode-single', mode?.value !== 'bundle');
    const button = document.getElementById('mm-add-section');
    if (button) button.textContent = mode?.value === 'bundle' ? '+ افزودن دوره مستقل' : '+ افزودن سرفصل';
  }
  mode?.addEventListener('change', updateMode);
  updateMode();
  function reindex() {
    [...list.children].forEach((row, index) => {
      row.querySelectorAll('[name]').forEach((field) => {
        field.name = field.name.replace(/^mm_sections\[[^\]]+\]/, `mm_sections[${index}]`);
      });
    });
  }
  document.getElementById('mm-add-section')?.addEventListener('click', () => {
    if (list.children.length >= 200) { window.alert('حداکثر تعداد سرفصل ۲۰۰ است.'); return; }
    const fragment = template.content.cloneNode(true);
    list.append(fragment);
    reindex();
    list.lastElementChild.querySelector('.mm-row-name').focus();
  });
  list.addEventListener('input', (event) => {
    if (event.target.matches('.mm-row-name')) {
      event.target.closest('.mm-admin-section').querySelector('.mm-admin-row-title').textContent = event.target.value || 'سرفصل جدید';
    }
  });
  list.addEventListener('click', (event) => {
    const button = event.target.closest('button');
    if (!button) return;
    const row = button.closest('.mm-admin-section');
    if (button.matches('.mm-row-up') && row.previousElementSibling) list.insertBefore(row, row.previousElementSibling);
    if (button.matches('.mm-row-down') && row.nextElementSibling) list.insertBefore(row.nextElementSibling, row);
    if (button.matches('.mm-row-archive')) {
      const archived = row.classList.toggle('is-archived');
      row.querySelector('.mm-archive-input').value = archived ? '1' : '0';
      button.textContent = archived ? 'بازگردانی' : 'بایگانی';
      if (archived) row.querySelector('[name$="[enabled]"]').checked = false;
    }
    reindex();
  });
})();
