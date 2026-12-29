/**
 * node tests/desk-browser.cjs (see desk-fixture.php for the local DB requirements).
 * Set VOICEWEB_PLAYWRIGHT_PATH and VOICEWEB_BROWSER_EXECUTABLE for a shared install.
 * MM_DESK_SHOTS=1 saves screenshots to the system temporary directory.
 */
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const os = require('node:os');
const path = require('node:path');
const { chromium } = require(process.env.VOICEWEB_PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../../../..');
const origin = 'https://moghaddasi-main.local';
const desk = origin + '/wp-admin/admin.php?page=mm-academy';
const assets = '/wp-content/plugins/mm-academy/assets/support-desk';
const styles = [
  '/wp-includes/css/dashicons.min.css', '/wp-includes/css/buttons-rtl.min.css',
  '/wp-admin/css/common-rtl.min.css', '/wp-admin/css/forms-rtl.min.css', '/wp-admin/css/list-tables-rtl.min.css',
  '/wp-content/plugins/mm-academy/assets/admin.css', '/wp-content/plugins/mm-academy/assets/spot-admin.css',
  '/wp-content/plugins/mm-academy/assets/license-admin.css', assets + '.css',
];
const files = new Set([...styles, assets + '.js', '/wp-includes/fonts/dashicons.woff2', '/wp-includes/fonts/dashicons.woff']);
const fonts = Object.entries({ Regular: 400, Medium: 500, Bold: 700 }).map(([face, weight]) => {
  const url = `/wp-content/themes/voiceweb/assets/fonts/dana/DanaFaNum-${face}.woff2`;
  files.add(url);
  return `@font-face{font-family:MMDesk;src:url("${url}") format("woff2");font-weight:${weight};font-display:swap}`;
}).join('');

function render(query, role, inline = false) {
  const args = ['-d', 'mysqli.default_port=' + (process.env.VOICEWEB_MYSQL_PORT || '10137'),
    path.join(__dirname, 'desk-fixture.php'), query, role];
  if (inline) args.push('student');
  const html = execFileSync(process.env.VOICEWEB_PHP || 'php', args, { cwd: root, encoding: 'utf8' });
  assert(!/FIXTURE_PRIVATE_VALUE|Fatal error|Warning:|WordPress database error/i.test(html), 'Unexpected PHP output');
  return html;
}

function wrap(html) {
  return `<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    ${styles.map(url => `<link rel="stylesheet" href="${url}">`).join('')}
    <style>${fonts}</style></head>
    <body class="wp-admin wp-core-ui rtl auto-fold toplevel_page_mm-academy">
    <div id="wpcontent"><div id="wpbody"><div id="wpbody-content">${html}</div></div></div>
    <script src="${assets}.js"></script></body></html>`;
}

const errors = [];
let documents = 0, fragments = 0;
async function openPage(browser, role = 'admin', javaScriptEnabled = true) {
  const page = await browser.newPage({ javaScriptEnabled, viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' });
  page.setDefaultTimeout(10000);
  // Capture copy actions in memory. Do not touch the operator's clipboard.
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'clipboard', { value: { writeText: async value => { window.copied = value; } } });
  });
  page.on('pageerror', error => errors.push(error.message));
  // No passthrough. Only serve disk assets or CLI-rendered support screen GETs.
  await page.context().route('**/*', async route => {
    const req = route.request();
    const url = new URL(req.url());
    try {
      assert.equal(req.method(), 'GET');
      assert.equal(url.origin, origin);
      if (files.has(url.pathname)) {
        return await route.fulfill({ path: path.join(root, url.pathname) });
      }
      assert.equal(url.pathname, '/wp-admin/admin.php');
      assert.equal(url.searchParams.get('page'), 'mm-academy');
      const inline = req.headers()['x-mm-desk'] === 'student';
      inline ? fragments++ : documents++;
      const html = render(url.search.slice(1), role, inline);
      assert(html.includes(inline ? 'data-mm-detail' : 'data-mm-desk'), 'Unexpected support screen response');
      await route.fulfill({ contentType: 'text/html; charset=UTF-8', body: inline ? html : wrap(html) });
    } catch (error) {
      errors.push(error.message);
      await route.abort();
    }
  });
  await page.goto(desk);
  return page;
}

async function shot(page, name) {
  if (process.env.MM_DESK_SHOTS !== '1') return;
  await page.evaluate(() => document.fonts.ready);
  await page.screenshot({ path: path.join(os.tmpdir(), name + '.png') });
}

async function fits(page) {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
  assert(overflow <= 1, `Horizontal overflow of ${overflow}px at ${page.url()}`);
}

(async () => {
  const detail = 'page=mm-academy&student=900124&section=tickets';
  assert(!render(detail, 'none').trim(), 'Unprivileged operator saw the desk');
  assert(!render(detail, 'none', true).trim(), 'Unprivileged operator saw an inline case');
  assert(!render('page=mm-academy&student=900122', 'manager', true).trim(), 'Account-only case leaked');
  const browser = await chromium.launch({ executablePath: process.env.VOICEWEB_BROWSER_EXECUTABLE, headless: true });
  try {
    const page = await openPage(browser);
    const rows = page.locator('.mm-student');
    const student = '#mm-student-900124';
    const current = section => `.mm-case-nav a[aria-current="page"][href*="section=${section}"]`;
    const toggle = student + ' [data-mm-toggle]';
    assert.equal(await rows.count(), 20);
    assert.equal(await rows.first().getAttribute('id'), 'mm-student-900124');
    assert.match(await rows.first().innerText(), /نازنین کریمی/);
    await fits(page);
    await shot(page, 'mm-desk');
    await page.click('.mm-reports summary');
    assert(await page.isVisible('.mm-reports a[href*="mm-academy-customers"]'));
    await page.keyboard.press('Escape');
    assert(!await page.isVisible('.mm-reports nav'));

    const firstLoad = documents;
    await page.click(toggle);
    await page.waitForSelector(current('tickets'));
    assert.equal(await page.locator('.mm-item').count(), 2);
    assert(await page.isVisible('.mm-support-switch-link'));
    assert.equal(await page.getAttribute(toggle, 'aria-expanded'), 'true');
    assert.match(await page.locator('.mm-detail').textContent(), /دوره روی گوشی باز نمی‌شود/);
    await shot(page, 'mm-desk-detail');
    await page.click(student + ' .mm-summary .mm-copy');
    assert.equal(await page.evaluate(() => window.copied), '09000000124');
    await page.click('.mm-item:nth-of-type(2) > summary');
    const reply = page.locator('.mm-item textarea[name="reply"]');
    await reply.fill('پاسخ آزمایشی');
    let warnings = 0;
    for (const selector of ['.mm-item [value="close"]', toggle]) {
      page.once('dialog', dialog => { warnings++; return dialog.dismiss(); });
      await page.click(selector);
      assert.equal(await reply.inputValue(), 'پاسخ آزمایشی');
    }
    assert.equal(warnings, 2, 'Expected confirmations for closing and leaving a draft');
    page.once('dialog', dialog => dialog.accept());
    await page.click('.mm-item a[href*="record=501"]');
    await page.waitForSelector(current('licenses'));
    assert.match(await page.locator('.mm-item[open] > summary').textContent(), /#501/);
    await shot(page, 'mm-desk-license');
    await page.click('.mm-item[open] .mm-copy');
    assert.equal(await page.evaluate(() => window.copied), '501'.padStart(24, '0'));
    await page.click('.mm-case-nav a[href*="section=tickets"]');
    await page.waitForSelector(current('tickets'));

    const sections = { tickets: 'mm_spot_support_manage', licenses: 'mm_academy_access', devices: 'mm_device_replacement_manage', capacity: '', orders: '' };
    for (const [section, action] of Object.entries(sections)) {
      if (section !== 'tickets') await page.click(`.mm-case-nav a[href*="section=${section}"]`);
      await page.waitForSelector(current(section));
      assert.equal(new URL(page.url()).searchParams.get('section'), section);
      assert.equal(await page.locator(section === 'orders' ? '.mm-order' : '.mm-item').count(), section === 'devices' ? 1 : 2);
      if (action) {
        const forms = page.locator('.mm-detail form');
        assert(await forms.count() > 0);
        assert.equal(await forms.locator(`input[name="action"][value="${action}"]`).count(), await forms.count());
        assert.equal(await forms.locator('input[name="_wpnonce"][value]:not([value=""])').count(), await forms.count());
        assert.equal(await forms.locator('input[name="_wp_http_referer"][value*="student=900124"]').count(), await forms.count());
        assert.equal(await forms.locator('form').count(), 0);
      }
      if (section === 'licenses') {
        const titles = await page.locator('.mm-item summary strong').allTextContents();
        assert(titles.some(title => title.includes('شناخت هیجان‌ها')));
        assert(titles.some(title => title.includes('رابطه با دیگران')));
        const card = page.locator('.mm-item[open]');
        const choices = card.locator('.mm-key-actions summary');
        assert.equal(await choices.count(), 3);
        assert.equal(await card.locator('.mm-key-actions form:visible').count(), 0);
        await choices.first().click();
        assert(await card.locator('button[value="retry-create"]').isVisible());
        await choices.nth(1).click();
        assert.equal(await card.locator('.mm-key-actions form:visible').count(), 1);
        assert(await card.locator('button[value="link"]').isVisible());
        assert(!await card.locator('form:visible').evaluate(form => form.checkValidity()));
        assert(await card.locator('input[type="password"]:visible').isVisible());
        if (process.env.MM_DESK_SHOTS === '1') await card.screenshot({path: path.join(os.tmpdir(), 'mm-key-manual.png')});
        await choices.last().click();
        assert(await card.locator('button[value="revoke-license"]').isVisible());
        assert(await card.locator('input[name="confirmed_revoked"]').isVisible());
        assert.equal(await card.locator('button[value="issue-new"]').count(), 0);
        await choices.last().click();
        if (process.env.MM_DESK_SHOTS === '1') await card.screenshot({path: path.join(os.tmpdir(), 'mm-key-review.png')});
      }
      if (section === 'orders') assert.match(await page.locator('.mm-detail').innerText(), /90201/);
      await fits(page);
    }
    await page.click('#mm-student-900122 .mm-name');
    await page.waitForSelector('#mm-student-900122 .mm-no-record');
    assert.equal(await page.locator('.mm-student.is-open').count(), 1);
    await page.click('#mm-student-900122 [data-mm-toggle]');
    assert.equal(await page.locator('.mm-detail').count(), 0);
    assert.equal(documents, firstLoad, 'Inline navigation triggered a full reload');
    assert.equal(fragments, 8);
    await page.click('.mm-desk-footer a[href*="paged=2"]');
    assert.equal(await rows.count(), 4);
    await page.goto(desk);
    for (const [filter, count] of Object.entries({ tickets: 1, attention: 3, devices: 2, capacity: 1, active: 3 })) {
      await page.click(`.mm-queues a[href*="filter=${filter}"]`);
      assert.equal(await rows.count(), count, filter);
      assert.equal(await page.locator(student).count(), 1);
      if (filter === 'devices' || filter === 'attention') {
        await page.click(toggle);
        await page.waitForSelector(current(filter === 'devices' ? 'devices' : 'licenses'));
        await page.click(toggle);
      }
    }
    await page.click('.mm-desk-search a');
    await page.fill('input[name="q"]', '507'.padStart(24, '0'));
    await page.click('.mm-desk-search button');
    assert.equal(await rows.count(), 1);
    await page.click('#mm-student-900118 [data-mm-toggle]');
    await page.waitForSelector(current('licenses'));
    assert.equal(await page.locator('.mm-key-actions button[value="revoke-license"]').count(), 0);
    await page.click('.mm-key-actions summary');
    assert(await page.isVisible('.mm-key-actions button[value="issue-new"]'));
    assert(await page.isVisible('.mm-key-actions input[name="confirmed_new"]'));
    if (process.env.MM_DESK_SHOTS === '1') await page.locator('.mm-item[open]').screenshot({path: path.join(os.tmpdir(), 'mm-key-reissue.png')});
    for (const q of ['۰۹۰۰۰۰۰۰۱۲۴', '+98 900 000 0124', 'نازنین کریمی', '#90201', 'شناخت هیجان‌ها', 'missing@example.test']) {
      await page.fill('input[name="q"]', q);
      await page.click('.mm-desk-search button');
      if (q.startsWith('missing')) {
        assert(await page.isVisible('.mm-empty'));
      } else {
        assert.equal(await rows.count(), 1, q);
        assert.equal(await rows.first().getAttribute('id'), 'mm-student-900124');
      }
    }

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(desk);
    await fits(page);
    await shot(page, 'mm-desk-mobile');
    await page.click(student + ' .mm-titles');
    await page.waitForSelector(current('licenses'));
    await shot(page, 'mm-desk-mobile-licenses');
    await page.locator('.mm-item[open] .mm-key-actions summary').nth(1).click();
    assert(await page.locator('.mm-item[open] button[value="link"]').isVisible());
    if (process.env.MM_DESK_SHOTS === '1') await page.locator('.mm-item[open]').screenshot({path: path.join(os.tmpdir(), 'mm-key-mobile.png')});
    for (const width of [320, 768, 1024, 390]) {
      await page.setViewportSize({ width, height: 844 });
      await fits(page);
    }
    await fits(page);
    await page.click('.mm-case-nav a[href*="section=devices"]');
    await page.waitForSelector(current('devices'));
    await fits(page);
    await page.close();

    const manager = await openPage(browser, 'manager');
    assert.equal(await manager.locator('.mm-student').count(), 6);
    await manager.click(toggle);
    await manager.waitForSelector(current('tickets'));
    assert.equal(await manager.locator('.mm-support-switch-link, .mm-reports a[href*="mm-academy-customers"], .mm-profile a[href*="user-edit.php"]').count(), 0);
    await manager.close();

    const fallback = await openPage(browser, 'admin', false);
    await fallback.click(toggle);
    await fallback.waitForSelector(current('tickets'));
    await fallback.click('.mm-case-nav a[href*="section=licenses"]');
    await fallback.waitForSelector(current('licenses'));
    await fallback.locator('.mm-item[open] .mm-key-actions summary').first().click();
    assert(await fallback.isVisible('.mm-item[open] button[value="retry-create"]'));
    await fallback.click(toggle);
    assert.equal(await fallback.locator('.mm-detail').count(), 0);
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ pass: true, documents, fragments, coverage: 'RTL search, queues, pagination, five tabs, permissions, mobile, no JS' }));
  } finally { await browser.close(); }
})().catch(error => { console.error(error.stack, errors); process.exitCode = 1; });
