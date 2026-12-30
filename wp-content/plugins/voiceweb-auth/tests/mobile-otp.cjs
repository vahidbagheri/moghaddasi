/* Render the real WordPress forms once. All browser requests and SMS credentials are simulated. */
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { chromium } = require(process.env.VOICEWEB_PLAYWRIGHT_PATH || 'playwright');
const html = execFileSync(process.env.VOICEWEB_PHP || 'php', [
  '-d', 'mysqli.default_port=' + (process.env.VOICEWEB_MYSQL_PORT || '10046'),
  path.join(__dirname, 'render-ui.php'), 'sms'
], { cwd: path.resolve(__dirname, '../../../..'), encoding: 'utf8' });

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.VOICEWEB_BROWSER_EXECUTABLE });
  try {
    const page = await browser.newPage({ viewport: { width: 375, height: 760 }, isMobile: true, hasTouch: true });
    page.setDefaultTimeout(5000);
    const errors = [], verified = [], checks = [];
    let sent = 0;
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(() => {
      window.listeners = [];
      window.OTPCredential = class {};
      Object.defineProperty(navigator, 'credentials', { value: {
        get({ otp, signal }) {
          if (location.search === '?blocked') throw new Error('WebOTP disabled');
          return new Promise(resolve => {
            window.listeners.push({ transport: otp.transport, signal, deliver: code => resolve({ code }) });
            if (location.search === '?early') resolve({ code: '123456' });
          });
        }
      } });
    });
    await page.route('**/*', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (url.pathname === '/fixture') return route.fulfill({ contentType: 'text/html; charset=utf-8',
        body: html.replace('<body>', '<body class="vwa-has-mobile-nav"><nav class="vwa-mobile-nav"></nav>') });
      if (url.pathname === '/api/session') return route.fulfill({ json: { csrf: 'test', sms_available: true } });
      if (url.pathname === '/api/request-code') {
        sent++;
        return route.fulfill({ json: { challenge: String(sent).repeat(64), phone: request.postDataJSON().phone, resend_after: 0 } });
      }
      if (url.pathname === '/api/verify-code') {
        const body = request.postDataJSON();
        verified.push(body);
        if (body.code !== '123456') return route.fulfill({ status: 400, json: { code: 'vwa_invalid_code', message: 'کد نادرست است' } });
        return route.fulfill({ json: page.url().endsWith('?new') ? { registration_required: true } : { authenticated: true, redirect: '/account/' } });
      }
      return route.fulfill({ contentType: 'text/html', body: 'Test destination' });
    });
    const modal = page.locator('#vwa-modal');
    const code = modal.locator('[name=code]');
    async function start(mode, inline = false) {
      sent = 0;
      verified.length = 0;
      await page.goto('https://voiceweb-auth.test/fixture?' + mode);
      if (!inline) await page.locator('.vwa-account-link').click();
      const root = inline ? page.locator('.vwa-inline') : modal;
      await root.locator('[name=phone]').fill('۰۹۰۰۰۰۰۱۲۳۴');
      await root.locator('[data-vwa-remember]').uncheck();
      await root.locator('[data-vwa-form=phone] button[type=submit]').click();
      if (mode !== 'early') await root.locator('[name=code]').waitFor();
    }
    const paste = value => code.evaluate((input, value) => {
      const clipboardData = new DataTransfer();
      clipboardData.setData('text/plain', value);
      input.dispatchEvent(new ClipboardEvent('paste', { clipboardData, cancelable: true }));
    }, value);
    async function loggedIn(count = 1) {
      await page.waitForURL(url => url.pathname === '/account/' && url.searchParams.has('vwa_login'));
      assert.equal(verified.length, count);
      assert.equal(verified.at(-1).code, '123456');
      assert.equal(verified.at(-1).challenge, String(sent).repeat(64));
      assert.equal(verified.at(-1).remember, false);
    }

    await start('early', true);
    await loggedIn();
    checks.push('WebOTP before the send response waits for the inline challenge');

    await start('manual');
    assert.equal(await code.getAttribute('autocomplete'), 'one-time-code');
    assert.equal(await code.getAttribute('inputmode'), 'numeric');
    await page.evaluate(() => {
      document.body.classList.add('vwa-keyboard-open');
      document.documentElement.style.setProperty('--vwa-viewport-height', '400px');
    });
    await code.fill('۱۲۳۴۵');
    await page.waitForTimeout(300);
    assert.equal(verified.length, 0);
    for (const selector of ['[data-vwa-edit-phone]', '[name=code]', '[data-vwa-form=code] button[type=submit]']) {
      const box = await modal.locator(selector).boundingBox();
      assert.ok(box.y >= 0 && box.y + box.height <= 400, JSON.stringify(box));
    }
    await code.press('6');
    await loggedIn();
    checks.push('375×400 keyboard layout, five digits wait, sixth submits once');

    await start('blocked');
    await code.evaluate(input => {
      input.value = '١٢٣٤٥٦';
      input.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await loggedIn();
    checks.push('keyboard change event still works when WebOTP throws');

    await start('paste');
    await code.fill('000000');
    await modal.locator('[name=code][aria-invalid=true]').waitFor();
    assert.equal(await page.evaluate(() => window.listeners[0].signal.aborted), true);
    await paste('۱۲۳ ۴۵۶');
    await loggedIn(2);
    checks.push('wrong code followed by formatted Persian paste');

    await start('message');
    await paste('Login code\n\n@other.test #123456');
    assert.equal(await code.inputValue(), '');
    await paste('Login code\n\n@voiceweb-auth.test #123456');
    await loggedIn();
    checks.push('pasted SMS accepts the current hostname only');

    await start('carrier');
    await paste('کد ورود\n\n@other.test #123456\nلغو11');
    assert.equal(await code.inputValue(), '');
    await paste('کد ورود\n\n@voiceweb-auth.test #123456\nلغو12');
    assert.equal(await code.inputValue(), '');
    await paste('کد ورود آکادمی محمود مقدسی\r\n\r\n@voiceweb-auth.test #123456\r\nلغو11');
    await loggedIn();
    checks.push('carrier footer is ignored only for a matching SMS origin and known suffix');

    await start('carrier-localized');
    await paste('کد ورود\n\n@voiceweb-auth.test #۱۲۳۴۵۶\n\u200fلغو ۱۱');
    await loggedIn();
    checks.push('localized digits and RTL marks in the carrier footer');

    await start('resend');
    await modal.locator('[data-vwa-resend]').click();
    await page.waitForFunction(() => window.listeners.length === 2);
    assert.deepEqual(await page.evaluate(() => window.listeners.map(item => item.signal.aborted)), [true, false]);
    await page.evaluate(() => window.listeners[0].deliver('999999'));
    await page.waitForTimeout(300);
    assert.equal(verified.length, 0);
    await page.evaluate(() => window.listeners[1].deliver('123456'));
    await loggedIn();
    checks.push('resend rejects stale WebOTP and uses only the new challenge');

    await start('cancel');
    assert.deepEqual(await page.evaluate(() => window.listeners[0].transport), ['sms']);
    await code.evaluate(input => {
      input.value = '123456';
      input.dispatchEvent(new Event('input'));
      document.querySelector('#vwa-modal .vwa-close').click();
      window.listeners[0].deliver('123456');
    });
    await page.waitForTimeout(300);
    assert.equal(verified.length, 0);
    checks.push('closing the modal cancels auto-submit and late SMS');

    await start('new');
    await page.evaluate(() => window.listeners[0].deliver('123456'));
    await modal.locator('[data-vwa-form=register]').waitFor();
    assert.equal(verified.length, 1);
    assert.equal(await modal.locator('[data-vwa-success]').isVisible(), false);
    checks.push('new mobile goes to account setup only');
    async function checkRegistration(root, height) {
      const form = root.locator('[data-vwa-form=register]');
      await form.locator('[name=username]').fill('mobile_test');
      await form.locator('[name=password]').fill('Example!1234');
      await page.waitForFunction(() => document.activeElement.name === 'password');
      const button = form.locator('button[type=submit]');
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      const box = await button.boundingBox();
      assert.ok(box.y >= 0 && box.y + box.height <= height, JSON.stringify(box));
      assert.ok(await button.evaluate(el => {
        const r = el.getBoundingClientRect();
        return el.contains(document.elementFromPoint(r.x + r.width / 2, r.bottom - 2));
      }));
    }
    await page.setViewportSize({ width: 320, height: 400 });
    await checkRegistration(modal, 400);
    checks.push('short modal keeps submit reachable as the password meter appears');
    await page.setViewportSize({ width: 320, height: 568 });
    await start('new', true);
    const inline = page.locator('.vwa-inline');
    await inline.locator('[name=code]').fill('123456');
    await inline.locator('[data-vwa-form=register]').waitFor();
    await checkRegistration(inline, (await page.locator('.vwa-mobile-nav').boundingBox()).y);
    checks.push('inline registration clears the fixed store navigation');
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ passed: checks.length, checks, javascriptErrors: 0, realDeliveries: 0 }));
  } finally { await browser.close(); }
})().catch(error => { console.error(error.stack); process.exitCode = 1; });
