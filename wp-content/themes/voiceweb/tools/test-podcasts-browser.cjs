/**
 * Render real theme templates against the disposable CLI fixture.
 * No web server, browser profile, external HTTP or media files are needed.
 */
const { chromium } = require(process.env.VOICEWEB_PLAYWRIGHT_PATH || 'playwright');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const root = path.resolve(__dirname, '../../../..');
const origin = 'https://moghaddasi-main.local';
const html = new Map();

function render(page) {
  if (!html.has(page)) {
    const routes = {
      home: ["array('page_id' => 900100)", 'get_front_page_template()'],
      archive: ["array('post_type' => 'podcast')", 'get_post_type_archive_template()'],
      single: ["array('post_type' => 'podcast', 'p' => 900001)", 'get_single_template()'],
      partial: ["array('post_type' => 'podcast', 'p' => 900002)", 'get_single_template()'],
      missing: ["array('post_type' => 'podcast', 'p' => 900003)", 'get_single_template()'],
      empty: ["array('post_type' => 'podcast'), array('podcast_title' => 'nomatch')", 'get_post_type_archive_template()'],
    };
    const [query, template] = routes[page];
    const input = "<?php define('MM_PODCAST_FIXTURE', true); require 'wp-content/themes/voiceweb/tools/test-podcasts.php';" +
      'mm_podcast_test_query(' + query + '); require ' + template + ';';
    const body = execFileSync(process.env.VOICEWEB_PHP || 'php', [
      '-d', 'mysqli.default_port=' + (process.env.VOICEWEB_MYSQL_PORT || '10119'),
    ], { input, cwd: root, encoding: 'utf8' });
    assert.doesNotMatch(body, /Fatal error|Warning:|WordPress database error|Deprecated:/);
    html.set(page, body);
  }
  return html.get(page);
}

// A 15-second silent WAV played by the browser's real media implementation.
function silentTrack() {
  const data = Buffer.alloc(44 + 15 * 8000 * 2);
  data.write('RIFF');
  data.writeUInt32LE(data.length - 8, 4);
  data.write('WAVEfmt ', 8);
  data.writeUInt32LE(16, 16);
  data.writeUInt16LE(1, 20);
  data.writeUInt16LE(1, 22);
  data.writeUInt32LE(8000, 24);
  data.writeUInt32LE(16000, 28);
  data.writeUInt16LE(2, 32);
  data.writeUInt16LE(16, 34);
  data.write('data', 36);
  data.writeUInt32LE(data.length - 44, 40);
  return data;
}

async function run(browser) {
  const track = silentTrack();
  const errors = [];
  let requests = 0;
  let breakAudio = false;
  async function routeLocal(route) {
    const url = new URL(route.request().url());
    if (url.origin !== origin) return route.abort();
    if (route.request().resourceType() === 'document') {
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body: render(url.pathname.slice(1)) });
    }
    if (/\/fixture-\d+\.mp3$/.test(url.pathname)) {
      requests++;
      if (breakAudio) return route.fulfill({ status: 404, body: '' });
      const from = Number((route.request().headers().range || '').match(/bytes=(\d+)-/)?.[1] || 0);
      return route.fulfill({
        status: 206, contentType: 'audio/wav', body: track.subarray(from),
        headers: { 'accept-ranges': 'bytes', 'content-range': 'bytes ' + from + '-' + (track.length - 1) + '/' + track.length },
      });
    }
    const file = path.resolve(root, '.' + decodeURIComponent(url.pathname));
    if (file.startsWith(root + path.sep) && /\.(?:css|js|woff2?|svg|png|jpe?g|webp|avif)$/i.test(file) && fs.existsSync(file)) {
      return route.fulfill({ path: file });
    }
    return route.abort();
  }

  const page = await browser.newPage({ reducedMotion: 'reduce' });
  page.setDefaultTimeout(10000);
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/*', routeLocal);
  for (const name of ['archive', 'home', 'empty', 'missing', 'single']) {
    await page.goto(origin + '/' + name, { timeout: 45000 });
    const section = page.locator(name === 'home' ? '.mm-podcast-home' : '.mm-podcast-page');
    await section.waitFor();
    if (name === 'archive' || name === 'home') {
      assert.equal(await section.locator('.mm-podcast-card').count(), name === 'home' ? 4 : 12);
      assert.match(await section.locator('.mm-podcast-card a').first().getAttribute('href'), /\/podcasts\/series-1\//);
      assert.match(await section.locator('.mm-podcast-stats').first().innerText(), /۱:۰۹:۰۰/);
      assert.equal(await section.locator('.mm-podcast-stats').nth(1).locator('bdi').count(), 0);
      if (name === 'archive') {
        assert.match(await page.locator('.pagination .next').getAttribute('href'), /\/page\/2\//);
        assert.equal(await page.locator('#podcast-category option').count(), 2);
      }
    }
    if (name === 'empty') await section.locator('.mm-podcast-empty').waitFor();
    if (name === 'missing') await section.locator('.mm-podcast-unavailable').waitFor();
    if (name !== 'single') assert.equal(await page.locator('script[src*="podcast-player"]').count(), 0);
    for (const width of [1440, 1024, 768, 390, 320]) {
      await page.setViewportSize({ width, height: 940 });
      await section.evaluate(el => el.scrollIntoView({ block: 'start' }));
      await page.evaluate(() => document.fonts.ready);
      assert.ok(await section.evaluate(el => el.scrollWidth <= el.clientWidth + 1), name + ' overflow at ' + width);
      if (name === 'home') {
        for (const count of [1, 2, 3]) {
          assert.ok(await section.evaluate((el, count) => {
            const list = el.querySelector('.mm-podcast-grid');
            const extra = [...list.children].slice(count);
            extra.forEach(card => card.remove());
            const fits = list.scrollWidth <= list.clientWidth + 1;
            list.append(...extra);
            return fits;
          }, count), 'Home layout with ' + count + ' cards at ' + width);
        }
      }
      if (process.env.MM_PODCAST_SHOTS && [1440, 390].includes(width)) {
        await page.screenshot({ path: path.join(os.tmpdir(), 'podcast-' + name + '-' + width + '.png') });
      }
    }
    console.log(name + ' passed at 5 widths');
  }

  const players = page.locator('.mm-podcast-player');
  assert.equal(await players.count(), 12);
  assert.equal(requests, 0, 'No media request before interaction');
  const first = players.first();
  const audio = first.locator('audio');
  const play = first.locator('[data-play]');
  await play.press('Enter');
  await page.waitForFunction(() => document.querySelector('.mm-podcast-player audio').currentTime > 0);
  assert.match(await first.locator('[data-duration]').innerText(), /۰۰:۱۵/);
  await first.locator('select').selectOption('1.5');
  assert.equal(await audio.evaluate(a => a.playbackRate), 1.5);
  await first.locator('.mm-podcast-player__timeline input').press('ArrowRight');
  assert.ok(await audio.evaluate(a => a.currentTime >= 1));
  await first.locator('.mm-podcast-player__options input').press('ArrowLeft');
  assert.equal(await audio.evaluate(a => a.volume), 0.99);
  await first.locator('[data-mute]').click();
  assert.ok(await audio.evaluate(a => a.muted));
  await players.nth(1).locator('[data-play]').press('Space');
  await page.waitForFunction(() => document.querySelectorAll('.mm-podcast-player audio')[1].currentTime > 0);
  assert.ok(await audio.evaluate(a => a.paused));
  await players.nth(1).locator('[data-play]').click();
  assert.ok(await players.nth(1).locator('audio').evaluate(a => a.paused));
  breakAudio = true;
  await players.nth(2).locator('[data-play]').click();
  await players.nth(2).locator('[role=alert]').waitFor();
  breakAudio = false;
  await page.goto(origin + '/partial', { timeout: 45000 });
  const unknown = players.nth(1);
  assert.equal(await unknown.locator('[data-duration]').innerText(), '--:--');
  assert.ok(await unknown.locator('.mm-podcast-player__timeline input').isDisabled());
  await unknown.locator('[data-play]').click();
  await page.waitForFunction(() => document.querySelectorAll('.mm-podcast-player audio')[1].currentTime > 0);
  assert.equal(await unknown.locator('[data-duration]').innerText(), '۰۰:۱۵');
  assert.ok(await unknown.locator('.mm-podcast-player__timeline input').isEnabled());
  await unknown.locator('[data-play]').click();
  assert.deepEqual(errors, []);
  const native = await browser.newPage({ javaScriptEnabled: false });
  await native.route('**/*', routeLocal);
  await native.goto(origin + '/single');
  assert.equal(await native.locator('audio[controls][preload=none]:visible').count(), 12);
  console.log('Playback, controls, keyboard, switching, media error and native fallback passed');
}

(async () => {
  const browser = await chromium.launch({ executablePath: process.env.VOICEWEB_BROWSER_EXECUTABLE, headless: true });
  try {
    await run(browser);
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
