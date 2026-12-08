/* Clipboard action for existing and new license cards. No license data is sent remotely. */
document.addEventListener('click', async (event) => {
  const button = event.target.closest('[data-mm-copy]');
  if (!button) return;
  const field = document.getElementById(button.dataset.mmCopy);
  if (!field) return;
  const initial = button.dataset.mmCopyOriginal || button.textContent.trim() || 'کپی لایسنس';
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(field.value);
    } else {
      field.focus();
      field.select();
      if (!document.execCommand('copy')) throw new Error('copy failed');
    }
    button.textContent = 'کپی شد ✓';
    button.setAttribute('aria-label', 'کلید لایسنس کپی شد');
    window.setTimeout(() => {
      button.textContent = initial;
      button.setAttribute('aria-label', initial);
    }, 2500);
  } catch (_) {
    field.focus();
    field.select();
    button.textContent = 'کلید را انتخاب و کپی کنید';
    button.setAttribute('aria-label', 'کپی خودکار ممکن نبود؛ کلید انتخاب شده است');
  }
});
