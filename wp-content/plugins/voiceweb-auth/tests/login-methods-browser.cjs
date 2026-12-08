/* Real PHP templates + browser interaction. Mail, SMS and Google endpoints are all mocked. */
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { chromium } = require(process.env.VOICEWEB_PLAYWRIGHT_PATH || 'playwright');
const php = process.env.VOICEWEB_PHP || 'php';
const port = process.env.VOICEWEB_MYSQL_PORT || '10046';
const root = path.resolve(__dirname, '../../../..');
const render = scenario => execFileSync(php, ['-d', 'mysqli.default_port=' + port, path.join(__dirname, 'render-ui.php'), scenario], { cwd: root, encoding: 'utf8', maxBuffer: 2 * 1024 * 1024 });
const checks = [];
(async () => {
  const browser = await chromium.launch({ headless: true, ...(process.env.VOICEWEB_BROWSER_EXECUTABLE ? { executablePath: process.env.VOICEWEB_BROWSER_EXECUTABLE } : {}) });
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const errors = [], requests = []; let scenario = 'email';
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/fixture') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: render(scenario) });
      if (!url.pathname.startsWith('/api/')) return route.fulfill({ contentType: 'text/html', body: '<p>Test destination</p>' });
      const endpoint = url.pathname.slice(5), body = route.request().postDataJSON();
      requests.push({ endpoint, body });
      let response = {}, status = 200;
      if (endpoint === 'session') response = { csrf: 'test-csrf', logged_in: scenario === 'stale-session', account_url: 'http://voiceweb-auth.test/account/', methods: scenario === 'password-only' ? ['password'] : [scenario === 'pending' ? 'google' : scenario, 'sms', 'email', 'google', 'password'], sms_available: true, google_available: true };
      else if (endpoint === 'request-email-code') response = { challenge: 'b'.repeat(64), email: body.email, expires_in: 300, resend_after: 60 };
      else if (endpoint === 'verify-email-code') {
        if (body.code !== '123456') { status = 400; response = { code: 'vwa_invalid_code', message: 'کد واردشده درست نیست.' }; }
        else response = { authenticated: true, redirect: 'http://voiceweb-auth.test/done' };
      } else if (endpoint === 'google-start') response = { url: 'https://accounts.google.com/mock-authorize' };
      else if (endpoint === 'password-login') { status = 401; response = { code: 'vwa_invalid_credentials', message: 'رمز درست نیست.' }; }
      else if (endpoint === 'request-code') response = { challenge: 'c'.repeat(64), phone: body.phone, resend_after: 60 };
      return route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(response) });
    });
    async function load(mode) { scenario = mode; requests.length = 0; await page.goto('http://voiceweb-auth.test/fixture'); }
    const inline = page.locator('.vwa-inline');
    await load('email');
    await inline.locator('[data-vwa-form="email"]').waitFor({ state: 'visible' });
    assert.equal(await inline.locator('[data-vwa-method]').first().getAttribute('data-vwa-method'), 'email');
    await inline.locator('[name="email"]').fill('bad');
    await inline.locator('[data-vwa-form="email"] button[type="submit"]').click();
    assert.equal(requests.filter(r => r.endpoint === 'request-email-code').length, 0);
    assert.equal(await inline.locator('[name="email"]').getAttribute('aria-invalid'), 'true');
    checks.push('email priority and client validation');
    await inline.locator('[name="email"]').fill('test@example.com');
    await inline.locator('[data-vwa-form="email"] button[type="submit"]').click();
    await inline.locator('[data-vwa-form="code"]').waitFor({ state: 'visible' });
    assert.equal(await inline.locator('[data-vwa-form="code"] [data-vwa-phone]').innerText(), 'test@example.com');
    assert.equal(await inline.locator('[data-vwa-edit-label]').innerText(), 'ویرایش ایمیل');
    assert.equal(await inline.locator('[data-vwa-resend]').isDisabled(), true);
    await inline.locator('[name="code"]').fill('000000');
    await inline.locator('[name="code"][aria-invalid="true"]').waitFor();
    assert.equal(await inline.locator('[name="code"]').evaluate(el => document.activeElement === el), true);
    await inline.locator('[name="code"]').fill('123456');
    await inline.locator('[data-vwa-success]').waitFor({ state: 'visible' });
    assert.equal(await inline.locator('[data-vwa-methods]').isVisible(), false);
    await page.waitForURL(url => url.pathname === '/done');
    assert.ok(new URL(page.url()).searchParams.get('vwa_login'), 'Successful login forces a fresh account document.');
    checks.push('email OTP, cooldown, invalid-code focus and successful login');
    await load('stale-session');
    await page.waitForURL(url => url.pathname === '/account/' && url.searchParams.has('vwa_login'));
    assert.equal(requests.filter(r => r.endpoint === 'request-email-code' || r.endpoint === 'verify-email-code').length, 0);
    const restoredSession = page.waitForResponse(response => response.url().endsWith('/api/session'));
    await load('email');
    await restoredSession;
    scenario = 'stale-session';
    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
    await page.waitForURL(url => url.pathname === '/account/' && url.searchParams.has('vwa_login'));
    checks.push('stale login forms and back/forward restores detect the authenticated session without another code');
    await load('sms');
    await inline.locator('[data-vwa-method="email"]').click();
    await inline.locator('[name="email"]').fill('test@example.com');
    await inline.locator('[data-vwa-form="email"] button[type="submit"]').click();
    await inline.locator('[data-vwa-form="code"]').waitFor({ state: 'visible' });
    await inline.locator('[data-vwa-back]').click();
    assert.equal(await inline.locator('[data-vwa-form="email"]').isVisible(), true);
    await inline.locator('[data-vwa-method="sms"]').click();
    await inline.locator('[name="phone"]').fill('۰۹۱۲۳۴۵۶۷۸۹');
    await inline.locator('[data-vwa-form="phone"] button[type="submit"]').click();
    await inline.locator('[data-vwa-form="code"]').waitFor({ state: 'visible' });
    assert.equal(requests.find(r => r.endpoint === 'request-code').body.phone, '09123456789');
    checks.push('switching between email and SMS uses separate challenges and cooldowns');
    await load('google');
    assert.equal(await inline.locator('[data-vwa-form="google"]').isVisible(), true);
    await inline.locator('[data-vwa-remember]').uncheck();
    await inline.locator('[data-vwa-form="google"] button').click();
    await page.waitForURL('https://accounts.google.com/mock-authorize');
    assert.equal(requests.find(r => r.endpoint === 'google-start').body.remember, false);
    checks.push('Google priority and redirect initiation preserve remember preference');
    await load('password-only');
    assert.equal(await inline.locator('[data-vwa-methods]').isVisible(), false);
    assert.equal(await inline.locator('[data-vwa-form="password"]').isVisible(), true);
    assert.equal(await inline.locator('[data-vwa-otp-mode]').count(), 0);
    await inline.locator('[name="identity"]').fill('user@example.com');
    await inline.locator('[data-vwa-form="password"] [name="password"]').fill('bad-password');
    await inline.locator('[data-vwa-form="password"] button[type="submit"]').click();
    await inline.locator('[data-vwa-form="password"] [aria-invalid="true"]').waitFor();
    checks.push('password-only setting hides other entry points and preserves password login');
    await load('pending');
    assert.equal(await inline.locator('[data-vwa-form="email"]').isVisible(), true);
    assert.equal(await inline.locator('[name="email"]').getAttribute('readonly'), '');
    await inline.locator('[data-vwa-form="email"] button[type="submit"]').click();
    await inline.locator('[data-vwa-form="code"]').waitFor({ state: 'visible' });
    assert.equal(requests.find(r => r.endpoint === 'request-email-code').body.google_proof, 'a'.repeat(64));
    await inline.locator('[data-vwa-back]').click();
    assert.equal(await inline.locator('[data-vwa-form="email"]').isVisible(), true);
    await load('pending-modal');
    await page.locator('#vwa-modal').waitFor({ state: 'visible' });
    assert.equal(await page.locator('#vwa-modal [data-vwa-form="email"]').isVisible(), true);
    assert.equal(await page.locator('#vwa-modal [name="email"]').inputValue(), 'test@example.com');
    checks.push('non-Gmail Google accounts continue through bound mailbox verification');
    for (const width of [320, 390, 768, 1440]) {
      await page.setViewportSize({ width, height: 850 }); await load('email');
      await page.locator('.vwa-account-link').click();
      const modal = page.locator('#vwa-modal'); await modal.waitFor({ state: 'visible' });
	  await modal.locator('.vwa-panel').evaluate(el => Promise.all(el.getAnimations().map(animation => animation.finished)));
      const box = await modal.locator('.vwa-panel').boundingBox();
      assert(box.x >= 0 && box.x + box.width <= width + 1 && box.y + box.height <= 851, JSON.stringify({ width, box }));
      assert.equal(await modal.locator('[data-vwa-method="email"]').getAttribute('aria-pressed'), 'true');
      await page.keyboard.press('Escape'); await modal.waitFor({ state: 'hidden' });
      assert.equal(await page.locator('.vwa-account-link').evaluate(el => document.activeElement === el), true);
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth), false);
    }
    checks.push('RTL layout, focus return and modal bounds at 320/390/768/1440');
    await load('admin');
    assert.equal(await page.locator('[name="voiceweb_auth_settings[enabled_methods][]"][type="checkbox"]').count(), 4);
    assert.equal(await page.locator('[name^="voiceweb_auth_settings[priority]"]').count(), 4);
    assert.equal(await page.locator('#vwa-google-secret').getAttribute('value'), '');
    checks.push('admin exposes four method switches, priorities and an empty secret field');
    if (process.env.VOICEWEB_AUTH_SCREENSHOTS) {
      await load('email'); await page.setViewportSize({ width: 390, height: 844 });
      await page.locator('.vwa-account-link').click();
      await page.locator('#vwa-modal .vwa-panel').evaluate(el => Promise.all(el.getAnimations().map(animation => animation.finished)));
      await page.screenshot({ path: path.join(process.env.VOICEWEB_AUTH_SCREENSHOTS, 'login-methods-mobile.png') });
      await page.setViewportSize({ width: 1440, height: 1000 });
      await page.screenshot({ path: path.join(process.env.VOICEWEB_AUTH_SCREENSHOTS, 'login-methods-desktop.png') });
    }
    assert.deepEqual(errors, []); console.log(JSON.stringify({ passed: checks.length, checks, javascriptErrors: 0, realDeliveries: 0 }));
  } finally { await browser.close(); }
})().catch(error => { console.error(error.stack); process.exitCode = 1; });
