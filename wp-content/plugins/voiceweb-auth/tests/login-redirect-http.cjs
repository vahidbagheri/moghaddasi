/* Local WordPress HTTP integration: real cookies and account rendering, mocked delivery/Google. */
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { request } = require(process.env.VOICEWEB_PLAYWRIGHT_PATH || 'playwright');
const site = new URL(process.env.VOICEWEB_AUTH_SITE || 'https://avanback.local');
assert.ok(site.hostname.endsWith('.local') || ['127.0.0.1', 'localhost'].includes(site.hostname), 'Use a local development site only.');
const root = path.resolve(__dirname, '../../../..');
const prefix = 'vwa_http_' + crypto.randomBytes(6).toString('hex');
const key = crypto.randomBytes(32).toString('hex');
const emails = [prefix + '@example.com', prefix + '@gmail.com'];
const guard = path.join(root, 'wp-content/mu-plugins/' + prefix + '.php');
const bindings = [];
function php(source) {
  const result = spawnSync(process.env.VOICEWEB_PHP || 'php', ['-d', 'mysqli.default_port=' + (process.env.VOICEWEB_MYSQL_PORT || '10046')], {
    input: `<?php $_SERVER['HTTP_HOST']='${site.hostname}'; $_SERVER['REQUEST_URI']='/'; require 'wp-content/plugins/voiceweb-auth/tests/isolate.php'; require 'wp-load.php'; require_once ABSPATH.'wp-admin/includes/user.php';` + source,
    cwd: root, encoding: 'utf8', windowsHide: true,
    env: { ...process.env, VOICEWEB_AUTH_HTTP_FIXTURES: JSON.stringify({ emails, bindings, subject: prefix }) },
  });
  if (result.status !== 0 || result.error) throw new Error(result.error?.message || result.stderr || 'Fixture cleanup failed.');
  return result.stdout;
}
(async () => {
  let emailContext, googleContext, fixtureStarted = false;
  const checks = [];
  assert.ok(!fs.existsSync(guard), 'Never overwrite another fixture file.');
  try {
    assert.equal(php('echo "ready";'), 'ready', 'Verify CLI/database access before creating HTTP fixtures.');
    fs.writeFileSync(guard, `<?php
// Temporary, local, secret-header-scoped test only. Removed by the runner in finally.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true) || !hash_equals('${key}', (string)($_SERVER['HTTP_X_VWA_HTTP_TEST'] ?? ''))) { return; }
if (!defined('DISABLE_WP_CRON')) { define('DISABLE_WP_CRON', true); }
add_filter('option_active_plugins', static fn($plugins) => array_values(array_filter($plugins, static fn($plugin) => !str_starts_with($plugin,'ithemes-security'))), -100);
add_filter('voiceweb_auth_client_ip', static fn() => '203.0.113.246');
add_filter('pre_wp_mail', static function($pre,$args) {
    if (str_contains($_SERVER['REQUEST_URI'] ?? '', '/request-email-code') && preg_match('/\\b[1-9][0-9]{5}\\b/', $args['message'], $m)) { header('X-VWA-Fixture-Code: '.$m[0]); }
    return true;
}, PHP_INT_MAX, 2);
add_action('plugins_loaded', static function() {
    add_filter('pre_option_voiceweb_auth_settings', static fn() => ['enabled_methods'=>['email','google','password'],'method_order'=>['email','google','password','sms'],'registration_enabled'=>true,'google_client_id'=>'fixture.apps.googleusercontent.com','google_secret_enc'=>VoiceWeb\\Auth\\Settings::seal('fixture-secret')]);
});
add_filter('pre_http_request', static function($pre,$args,$url) {
    if ($url !== 'https://oauth2.googleapis.com/token') { return new WP_Error('fixture_network','External requests disabled.'); }
    $claims = json_decode((string)base64_decode($args['body']['code'] ?? '',true),true);
    $encode = static fn($value) => rtrim(strtr(base64_encode(wp_json_encode($value)),'+/','-_'),'=');
    return ['response'=>['code'=>200],'headers'=>[],'body'=>wp_json_encode(['id_token'=>$encode(['alg'=>'RS256']).'.'.$encode($claims).'.fixture-signature'])];
}, PHP_INT_MAX, 3);
`);
    fixtureStarted = true;
    async function context() {
      return request.newContext({ baseURL: site.origin, ignoreHTTPSErrors: site.hostname.endsWith('.local'), extraHTTPHeaders: { 'X-VWA-HTTP-Test': key, Origin: site.origin } });
    }
    async function api(client, endpoint, data = {}, csrf) {
      const response = await client.post('/wp-json/voiceweb-auth/v1/' + endpoint, { data, headers: csrf ? { 'X-VWA-CSRF': csrf } : {}, timeout: 30000 });
      assert.equal(response.status(), 200, endpoint + ': ' + (response.ok() ? '' : (await response.text()).slice(0, 160)));
      return { response, data: await response.json() };
    }
    async function captureDevice(client) {
      const state = await client.storageState();
      const device = state.cookies.find(cookie => cookie.name === 'vwa_device');
      if (device) bindings.push(device.value);
    }
    async function dashboard(client, destination, label) {
      const url = new URL(destination);
      assert.equal(url.pathname, '/my-account/', label + ' must target the account page.');
      assert.ok(url.searchParams.has('vwa_login'), label + ' must request a new document.');
      const first = await client.get(destination, { maxRedirects: 0 });
      assert.equal(first.status(), 200);
      const html = await first.text();
      assert.ok(html.includes('woocommerce-MyAccount-navigation'), label + ' must show the dashboard on the first request.');
      assert.ok(!html.includes('data-vwa-form="email"'), label + ' must not show the login form again.');
      assert.ok(html.includes('"loggedIn":true'), label + ' must render the authenticated browser configuration.');
      assert.match(first.headers()['cache-control'], /no-store/);
      checks.push(label + ': real WordPress cookie reaches dashboard immediately');
    }
    emailContext = await context();
    const guest = await emailContext.get('/my-account/');
    assert.ok((await guest.text()).includes('data-vwa-form="email"'));
    assert.match(guest.headers()['cache-control'], /no-store/, 'Guest account forms must not be stored by the browser.');
    checks.push('guest account document is private and no-store');
    const session = await api(emailContext, 'session'); await captureDevice(emailContext);
    const sent = await api(emailContext, 'request-email-code', { email: emails[0] }, session.data.csrf);
    const code = sent.response.headers()['x-vwa-fixture-code'];
    assert.match(code || '', /^\d{6}$/, 'The isolated mail hook must capture the code without sending it.');
    const emailLogin = await api(emailContext, 'verify-email-code', { challenge: sent.data.challenge, code, remember: true }, session.data.csrf);
    await dashboard(emailContext, emailLogin.data.redirect, 'email login');
    const loggedSession = await api(emailContext, 'session');
    assert.equal(loggedSession.data.logged_in, true, 'Guest REST nonce handling must still detect the logged-in cookie.');
    checks.push('session detects the authenticated cookie after login');
    googleContext = await context();
    const googleSession = await api(googleContext, 'session'); await captureDevice(googleContext);
    const started = await api(googleContext, 'google-start', { remember: true }, googleSession.data.csrf);
    const authUrl = new URL(started.data.url);
    const claims = { iss: 'https://accounts.google.com', aud: 'fixture.apps.googleusercontent.com', sub: prefix, email: emails[1], email_verified: true, iat: Math.floor(Date.now() / 1000), exp: Math.floor(Date.now() / 1000) + 300, nonce: authUrl.searchParams.get('nonce') };
    const callback = new URL(authUrl.searchParams.get('redirect_uri'));
    callback.searchParams.set('state', authUrl.searchParams.get('state'));
    callback.searchParams.set('code', Buffer.from(JSON.stringify(claims)).toString('base64'));
    const returned = await googleContext.get(callback.href, { maxRedirects: 0 });
    assert.equal(returned.status(), 302, 'Google callback must redirect after setting the login cookie.');
    await dashboard(googleContext, returned.headers().location, 'Google callback');
    console.log(JSON.stringify({ passed: checks.length, checks, realMail: 0, realGoogleRequests: 0 }));
  } finally {
    await emailContext?.dispose(); await googleContext?.dispose();
    try {
      if (fixtureStarted) php(`
$fixture=json_decode(getenv('VOICEWEB_AUTH_HTTP_FIXTURES'),true); $db=new VoiceWeb\\Auth\\Database();
foreach($fixture['emails'] as $email){
    $user=get_user_by('email',$email); if($user){wp_delete_user($user->ID);}
    $wpdb->delete(VoiceWeb\\Auth\\Database::table('flows'),['identity'=>$email]);
    $wpdb->delete(VoiceWeb\\Auth\\Database::table('identities'),['key_hash'=>VoiceWeb\\Auth\\Security::hash('email_lock|'.$email)]);
    $db->release_send_lease('email|'.$email);
    foreach(['email_send_window','email_send_day'] as $scope){$wpdb->delete(VoiceWeb\\Auth\\Database::table('limits'),['key_hash'=>VoiceWeb\\Auth\\Security::hash('limit|'.$scope.'|'.$email)]);}
}
foreach($fixture['bindings'] as $device){$wpdb->delete(VoiceWeb\\Auth\\Database::table('flows'),['binding_hash'=>VoiceWeb\\Auth\\Security::hash('device|'.$device)]);}
$wpdb->delete(VoiceWeb\\Auth\\Database::table('identities'),['key_hash'=>VoiceWeb\\Auth\\Security::hash('google|'.$fixture['subject'])]);
foreach(['email_send_ip','email_verify_ip','google_ip'] as $scope){$wpdb->delete(VoiceWeb\\Auth\\Database::table('limits'),['key_hash'=>VoiceWeb\\Auth\\Security::hash('limit|'.$scope.'|203.0.113.246')]);}
`);
    } finally { if (fs.existsSync(guard)) fs.unlinkSync(guard); }
  }
})().catch(error => { console.error(error.stack); process.exitCode = 1; });
