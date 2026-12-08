/* node course-browser.cjs COURSE_URL RUNTIME_DIRECTORY (local isolated server only). */
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require(path.join(process.env.CODEX_PRIMARY_RUNTIME_NODE_MODULES, 'playwright'));
const url = process.argv[2];
const runtime = process.argv[3];
if (!url || !runtime || !['127.0.0.1', 'localhost'].includes(new URL(url).hostname)) throw new Error('A local test URL and runtime directory are required.');
const normalize = text => text.replace(/[۰-۹]/g, d => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٬,\s\u00a0]/g, '');
(async () => {
  const browser = await chromium.launch({ executablePath: path.join(runtime, 'browser-root/usr/lib/chromium/chromium-headless-shell'), env: { ...process.env, LD_LIBRARY_PATH: path.join(runtime, 'browser-root/usr/lib/x86_64-linux-gnu') }, headless: true, args: ['--no-sandbox'] });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.route('**/*', route => ['127.0.0.1','localhost'].includes(new URL(route.request().url()).hostname) ? route.continue() : route.abort());
  const page = await context.newPage(); const errors=[]; let checks=0;
  page.on('pageerror', error => errors.push(error.message));
  async function amount(expected) {
    await page.waitForFunction(() => !document.querySelector('.mm-course-form')?.hasAttribute('aria-busy'));
    const text=normalize(await page.locator('.mm-quote-total').innerText());
    assert(text.includes(expected), `Expected ${expected}, received ${text}`);checks++;
  }
  try {
    const response=await page.goto(url,{waitUntil:'networkidle'}); assert.equal(response.status(),200);checks++;
    await amount('7000000');
    await page.locator('[name="mm_mode"][value="selected"]').check();await amount('9500000');
    await page.locator('[name="mm_sections[]"][value="test_two"]').uncheck();await amount('5000000');
    await page.locator('[name="mm_sections[]"][value="test_three"]').uncheck();await amount('3000000');
    await page.locator('[name="mm_sections[]"][value="test_three"]').check();await amount('5000000');
    await page.locator('[name="mm_mode"][value="full"]').check();await amount('7000000');
    await Promise.all([page.waitForNavigation({waitUntil:'networkidle'}),page.locator('header .mm-currency-switcher select').selectOption('USD')]);
    assert.equal(await page.locator('header .mm-currency-switcher select').inputValue(),'USD');checks++;
    await amount('39.95');
    const preselected=new URL(url);preselected.searchParams.set('mm_sections','test_one,test_three');preselected.searchParams.set('mm_mode','selected');
    await page.goto(preselected.href,{waitUntil:'networkidle'});await amount('30.90');
    assert(await page.locator('[name="mm_sections[]"][value="test_one"]').isChecked());checks++;
    assert(!(await page.locator('[name="mm_sections[]"][value="test_two"]').isChecked()));checks++;
    assert((await page.locator('[name="quote_fingerprint"]').inputValue()).length===64);checks++;
    await page.setViewportSize({width:390,height:844});
    assert(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth));checks++;
    await page.locator('.mm-section-details summary').first().click();
    assert(await page.locator('.mm-section-details').first().getAttribute('open')!==null);checks++;
    await page.screenshot({path:path.join(runtime,'screenshots/course-picker-mobile.png'),fullPage:true});
    assert.deepEqual(errors,[]);checks++;
    console.log(JSON.stringify({pass:true,checks,coverage:'Full, one/multiple sections, independent USD/IRR, real currency POST, advisor preselection, mobile width, details, JS errors'}));
  } finally { await browser.close(); }
})().catch(error=>{console.error(error.stack);process.exitCode=1;});
