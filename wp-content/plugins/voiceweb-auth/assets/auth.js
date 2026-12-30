(function () {
  'use strict';
  var config = window.VoiceWebAuth;
  if (!config) return;
  var text = config.strings;
  var sessionPromise = null;
  var instances = [];
  var stages = { sms: 'phone', email: 'email', google: 'google', password: 'password' };
  var numberFormat = new Intl.NumberFormat(config.locale, { useGrouping: false });
  if (config.authError || config.googlePending || config.loggedIn) {
    var cleanUrl = new URL(window.location.href);
    cleanUrl.searchParams.delete('vwa_error'); cleanUrl.searchParams.delete('vwa_google_link');
    if (config.loggedIn) cleanUrl.searchParams.delete('vwa_login');
    window.history.replaceState(window.history.state, '', cleanUrl.href);
  }

  function digits(value) {
    return String(value).replace(/[۰-۹٠-٩]/g, function (digit) {
      var code = digit.charCodeAt(0);
      return String(code - (code >= 1776 ? 1776 : 1632));
    });
  }
  function phone(value) {
    return digits(value).replace(/[\s()-]/g, '').replace(/^(?:\+98|0098|98)(?=9\d{9}$)/, '0');
  }
  function formatted(value) { return String(value).replace(/[0-9]/g, function (digit) { return numberFormat.format(Number(digit)); }); }
  function session(refresh) {
    if (!sessionPromise || refresh) {
      sessionPromise = request('session', {}, false).catch(function (error) { sessionPromise = null; throw error; });
    }
    return sessionPromise;
  }
  async function request(path, body, protectedRequest, retry) {
    var headers = { 'Content-Type': 'application/json' };
    if (config.wpNonce) headers['X-WP-Nonce'] = config.wpNonce;
    if (protectedRequest !== false) {
      var currentSession = await session();
      headers['X-VWA-CSRF'] = currentSession.csrf;
    }
    var response;
    try {
      response = await fetch(config.api + path, { method: 'POST', credentials: 'same-origin', headers: headers, body: JSON.stringify(body), cache: 'no-store' });
    } catch (error) { throw { message: text.network }; }
    var data;
    try { data = await response.json(); } catch (error) { throw { message: text.network }; }
    if (!response.ok) {
      if (data.code === 'vwa_invalid_session' && protectedRequest !== false && !retry) {
        await session(true);
        return request(path, body, true, true);
      }
      throw data;
    }
    return data;
  }
  function goToAccount(url, replace) {
    var target = new URL(url || config.accountUrl, window.location.href);
    target.searchParams.delete('vwa_error'); target.searchParams.delete('vwa_google_link'); target.searchParams.delete('vwa_google_callback');
    // A distinct URL forces a document load even when signing in on the account page itself.
    target.searchParams.set('vwa_login', Date.now().toString(36) + '-' + Math.random().toString(36).slice(2));
    if (replace) window.location.replace(target.href); else window.location.assign(target.href);
  }

  function Form(root) {
    this.root = root;
    this.panel = root.querySelector('.vwa-panel');
    this.forms = Array.from(root.querySelectorAll('[data-vwa-form]'));
    this.methods = config.methods || ['sms', 'password'];
    this.defaultStage = stages[this.methods[0]] || 'password';
    this.stage = this.defaultStage;
    this.channel = this.methods[0] === 'email' ? 'email' : 'sms';
    this.email = '';
    this.googleProof = '';
    this.cooldowns = {};
    this.busy = false;
    this.challenge = '';
    this.verified = false;
    this.mobile = '';
    this.cooldownUntil = 0;
    this.lastCode = '';
    this.codeTimer = null;
    this.otpController = null;
    this.redirect = config.returnUrl;
    this.opener = null;
    this.inertSiblings = [];
    this.scrollY = 0;
    this.bind();
    this.stageTo(this.stage);
    if (config.authError) this.feedback(config.authError);
    if (config.googlePending && (root.dataset.vwaMode === 'inline' || !document.querySelector('.vwa-inline[data-vwa-root]'))) {
      this.channel = 'email'; this.googleProof = config.googlePending.proof;
      this.form('email').elements.email.value = config.googlePending.email;
      this.form('email').elements.email.readOnly = true;
      this.redirect = config.googlePending.redirect;
      this.root.querySelector('[data-vwa-remember]').checked = config.googlePending.remember;
      this.stageTo('email'); this.feedback(text.google_verify_email);
    }
    this.updateTimer();
    var self = this;
    this.timer = window.setInterval(function () { self.updateTimer(); }, 1000);
  }
  Form.prototype.visible = function () { return !this.root.hidden; };
  Form.prototype.selectMethod = function (method) {
    if (this.busy || this.methods.indexOf(method) < 0) return;
    this.challenge = ''; this.verified = false; this.lastCode = '';
    this.googleProof = ''; this.form('email').elements.email.readOnly = false;
    if (method === 'email' || method === 'sms') this.channel = method;
    this.cooldownUntil = this.cooldowns[this.channel] || 0;
    this.stageTo(stages[method]);
    this.updateTimer();
  };
  Form.prototype.applySession = function (data) {
    if (data.logged_in) { goToAccount(data.account_url, true); return; }
    var self = this;
    if (data.methods) {
      this.methods = data.methods;
      this.root.querySelectorAll('[data-vwa-method]').forEach(function (button) { button.hidden = self.methods.indexOf(button.dataset.vwaMethod) < 0; });
    }
    var unavailable = this.stage === 'phone' && !data.sms_available ? 'sms_configuration' : this.stage === 'google' && !data.google_available ? 'google_configuration' : '';
    if (unavailable) {
      var alternate = this.methods.find(function (method) { return (method !== 'sms' || data.sms_available) && (method !== 'google' || data.google_available); });
      if (alternate) this.selectMethod(alternate);
      this.feedback(text[unavailable]);
    }
  };
  Form.prototype.form = function (stage) { return this.forms.find(function (form) { return form.dataset.vwaForm === stage; }); };
  Form.prototype.feedback = function (message, input) {
    var box = this.root.querySelector('[data-vwa-feedback]');
    box.textContent = message || '';
    box.hidden = !message;
    this.root.querySelectorAll('[aria-invalid]').forEach(function (field) { field.removeAttribute('aria-invalid'); });
    if (input) { input.setAttribute('aria-invalid', 'true'); if (this.visible()) input.focus(); }
  };
  Form.prototype.stageTo = function (stage) {
    if (stage !== 'code') this.stopOtp();
    this.stage = stage;
    this.root.dataset.vwaStage = stage;
    this.feedback('');
    this.forms.forEach(function (form) { form.hidden = form.dataset.vwaForm !== stage; });
    var titles = { phone: 'login_title', email: 'email_title', google: 'google_title', code: 'code_title', register: 'register_title', password: 'password_title' };
    var descriptions = { phone: text.phone_intro, email: text.email_intro, google: text.google_intro, code: this.channel === 'email' ? text.email_code_intro.replace('%s', this.email) : text.code_intro, register: text.register_intro, password: '' };
    this.root.querySelector('[data-vwa-title]').textContent = text[titles[stage]];
    this.root.querySelector('[data-vwa-description]').textContent = descriptions[stage];
    this.root.querySelector('[data-vwa-description]').hidden = !descriptions[stage];
    this.root.querySelector('[data-vwa-back]').hidden = stage !== 'code' && stage !== 'register';
    this.root.querySelector('[data-vwa-remember-wrap]').hidden = stage === 'email';
    var method = stage === 'phone' ? 'sms' : stage === 'code' || stage === 'register' ? this.channel : stage;
    this.root.querySelectorAll('[data-vwa-method]').forEach(function (button) { button.setAttribute('aria-pressed', String(button.dataset.vwaMethod === method)); });
    this.root.querySelector('[data-vwa-edit-label]').textContent = this.channel === 'email' ? text.edit_email : text.edit_phone;
    var self = this;
    this.root.querySelectorAll('[data-vwa-phone]').forEach(function (el) { el.textContent = self.channel === 'email' ? self.email : formatted(self.mobile); });
    if (this.visible()) {
      window.requestAnimationFrame(function () {
        var field = self.form(stage).querySelector('input:not([type="checkbox"])');
        if (field) field.focus();
      });
    }
  };
  // Keep the focused field and submit button together when the keyboard or
  // password meter changes the space available in the panel or account page.
  Form.prototype.revealRegistration = function () {
    var self = this;
    window.requestAnimationFrame(function () {
      var field = document.activeElement;
      var form = self.form('register');
      if (self.stage !== 'register' || !form.contains(field) || !field.matches('input') || field.hasAttribute('aria-invalid')) return;
      var view = window.visualViewport;
      var top = view ? view.offsetTop : 0;
      var bottom = top + (view ? view.height : window.innerHeight);
      var button = form.querySelector('button[type="submit"]');
      var modal = self.root.dataset.vwaMode === 'modal';
      if (modal) {
        var panel = self.panel.getBoundingClientRect();
        top = Math.max(top, panel.top);
        bottom = Math.min(bottom, panel.bottom);
      }
      var margin = parseFloat(getComputedStyle(button).scrollMarginBottom) || 12;
      var overflow = button.getBoundingClientRect().bottom + margin - bottom;
      var distance = Math.min(overflow, field.getBoundingClientRect().top - top - 28);
      if (distance > 0) {
        if (modal) self.panel.scrollTop += distance;
        else window.scrollBy({ top: distance, behavior: 'instant' });
      }
    });
  };
  Form.prototype.pending = function (value) {
    this.busy = value;
    this.panel.setAttribute('aria-busy', String(value));
    this.forms.forEach(function (form) {
      form.querySelectorAll('button, input').forEach(function (el) {
        if (el.matches('[data-vwa-resend]')) return;
        el.disabled = value;
        if (el.type === 'submit') {
          if (value) { el.dataset.vwaLabel = el.textContent; el.textContent = text.working; }
          else if (el.dataset.vwaLabel) { el.textContent = el.dataset.vwaLabel; delete el.dataset.vwaLabel; }
        }
      });
    });
    this.root.querySelector('[data-vwa-back]').disabled = value;
    this.root.querySelectorAll('[data-vwa-method]').forEach(function (button) { button.disabled = value; });
    this.updateTimer();
    if (!value && this.visible()) {
      var invalid = this.form(this.stage).querySelector('[aria-invalid="true"]');
      if (invalid) { invalid.focus(); if (invalid.name === 'code') invalid.select(); }
    }
  };
  Form.prototype.error = function (error) {
    var field = error.data && error.data.field;
    var input = field ? this.form(this.stage).querySelector('[name="' + (field === 'username' ? 'username' : 'password') + '"]') : null;
    if (error.code === 'vwa_invalid_phone') input = this.form('phone').elements.phone;
    if (error.code === 'vwa_invalid_email') input = this.form('email').elements.email;
    if (error.code === 'vwa_invalid_code') input = this.form('code').elements.code;
    if (error.code === 'vwa_invalid_credentials') input = this.form('password').elements.password;
    this.feedback(error.message || text.network, input);
    if (error.data && error.data.retry_after) {
      this.cooldownUntil = Date.now() + error.data.retry_after * 1000;
      this.cooldowns[this.channel] = this.cooldownUntil;
      this.updateTimer();
    }
    if (error.code === 'vwa_invalid_code' && input) input.select();
  };
  Form.prototype.stopOtp = function () {
    window.clearTimeout(this.codeTimer);
    if (this.otpController) { this.otpController.abort(); this.otpController = null; }
  };
  Form.prototype.canVerify = function () {
    return this.visible() && !this.root.closest('[inert]') && !this.busy && this.stage === 'code' && !this.form('code').hidden && !!this.challenge;
  };
  Form.prototype.webOtp = async function () {
    if (!('OTPCredential' in window) || !window.isSecureContext || !navigator.credentials || !window.AbortController) return;
    var controller = new AbortController();
    this.otpController = controller;
    var timeout = window.setTimeout(function () { controller.abort(); }, (config.otpSeconds || 300) * 1000);
    try {
      var credential = await navigator.credentials.get({ otp: { transport: ['sms'] }, signal: controller.signal });
      var code = credential && digits(credential.code);
      if (/^\d{6}$/.test(code)) return { code: code, signal: controller.signal };
    } catch (error) { /* Manual entry and keyboard autofill remain available. */ }
    finally { window.clearTimeout(timeout); }
  };
  Form.prototype.send = async function (resend) {
    if (this.busy || (resend && Date.now() < this.cooldownUntil)) return;
    var emailMode = this.channel === 'email';
    var emailInput = this.form('email').elements.email;
    var email = emailInput.value.trim();
    var mobile = phone(this.form('phone').elements.phone.value);
    if (emailMode && (!email || !emailInput.validity.valid)) { this.feedback(text.invalid_email, emailInput); return; }
    if (!emailMode && !/^09\d{9}$/.test(mobile)) { this.feedback(text.invalid_phone, this.form('phone').elements.phone); return; }
    this.stopOtp();
    this.feedback(''); this.pending(true);
    // Listen before sending, but only apply an early SMS after its challenge is active.
    var otp = emailMode ? null : this.webOtp();
    try {
      var data = await request(emailMode ? 'request-email-code' : 'request-code', emailMode ? { email: email, google_proof: this.googleProof } : { phone: mobile });
      if (emailMode) this.email = data.email; else this.mobile = data.phone;
      this.challenge = data.challenge;
      this.verified = false;
      this.lastCode = '';
      this.form('code').elements.code.value = '';
      this.cooldownUntil = Date.now() + data.resend_after * 1000;
      this.cooldowns[this.channel] = this.cooldownUntil;
      this.stageTo('code');
    } catch (error) { this.stopOtp(); this.error(error); return; }
    finally { this.pending(false); }
    if (otp) {
      var received = await otp;
      if (!received || received.signal.aborted || !this.canVerify()) return;
      var input = this.form('code').elements.code;
      if (input.value.length === 6) return;
      input.value = received.code;
      input.dispatchEvent(new Event('input', { bubbles: true }));
    }
  };
  Form.prototype.authenticate = async function (form) {
    if (this.busy) return;
    var stage = form.dataset.vwaForm;
    var body = { remember: this.root.querySelector('[data-vwa-remember]').checked, redirect_to: this.redirect };
    var route;
    if (stage === 'code') {
      if (!this.canVerify()) return;
      body.challenge = this.challenge;
      body.code = digits(form.elements.code.value).replace(/\s/g, '');
      if (!/^\d{6}$/.test(body.code)) { this.feedback(text.invalid_code, form.elements.code); return; }
      this.stopOtp();
      this.lastCode = body.code;
      route = this.channel === 'email' ? 'verify-email-code' : 'verify-code';
    } else if (stage === 'google') {
      route = 'google-start';
    } else if (stage === 'register') {
      body.challenge = this.challenge;
      body.username = form.elements.username.value.trim();
      body.password = form.elements.password.value;
      if (!/^[A-Za-z0-9][A-Za-z0-9._-]{2,31}$/.test(body.username)) { this.feedback(text.invalid_username, form.elements.username); return; }
      if (Array.from(body.password).length < 8 || Array.from(body.password).length > 128 || body.password !== body.password.trim()) { this.feedback(text.weak_password, form.elements.password); return; }
      route = 'register';
    } else {
      body.identity = form.elements.identity.value.trim();
      body.password = form.elements.password.value;
      if (!body.identity || !body.password) { this.feedback(text.invalid_credentials, !body.identity ? form.elements.identity : form.elements.password); return; }
      if (this.verified) body.challenge = this.challenge;
      route = 'password-login';
    }
    this.feedback(''); this.pending(true);
    try {
      var data = await request(route, body);
      if (data.url && stage === 'google') {
        window.location.assign(data.url);
      } else if (data.registration_required) {
        this.verified = true;
        this.stageTo('register');
      } else if (data.authenticated) {
        this.stopOtp();
        sessionPromise = null;
        this.forms.forEach(function (item) { item.hidden = true; });
        this.root.querySelector('[data-vwa-remember-wrap]').hidden = true;
        this.root.querySelector('[data-vwa-back]').hidden = true;
        this.root.querySelector('[data-vwa-methods]').hidden = true;
        this.root.querySelector('[data-vwa-description]').hidden = true;
        this.root.querySelector('[data-vwa-success]').hidden = false;
        this.root.querySelector('[data-vwa-title]').textContent = text.account;
        this.root.dispatchEvent(new CustomEvent('voiceweb:authenticated', { bubbles: true }));
        window.setTimeout(function () { goToAccount(data.redirect || config.accountUrl); }, route === 'verify-code' ? 300 : 800);
      }
    } catch (error) { this.error(error); }
    finally { this.pending(false); }
  };
  Form.prototype.updateTimer = function () {
    var button = this.root.querySelector('[data-vwa-resend]');
    var seconds = Math.max(0, Math.ceil((this.cooldownUntil - Date.now()) / 1000));
    button.disabled = this.busy || seconds > 0;
    button.textContent = seconds ? text.resend_wait.replace('%s', formatted(seconds)) : text.resend;
    // Avoid screen reader announcements for every second.
    button.setAttribute('aria-live', 'off');
  };
  Form.prototype.open = async function (opener) {
    instances.forEach(function (form) { if (form.root.dataset.vwaMode === 'inline') form.stopOtp(); });
    this.opener = opener;
    this.redirect = opener && opener.dataset.vwaRedirect || (this.googleProof ? this.redirect : config.returnUrl);
    this.root.hidden = false;
    this.scrollY = window.scrollY;
    document.body.style.setProperty('--vwa-scroll-y', '-' + this.scrollY + 'px');
    document.body.classList.add('vwa-auth-open');
    var self = this;
    Array.from(document.body.children).forEach(function (child) {
      if (child === self.root || child.contains(self.root) || child.tagName === 'SCRIPT') return;
      self.inertSiblings.push({ element: child, inert: child.inert, ariaHidden: child.getAttribute('aria-hidden') });
      child.inert = true;
      child.setAttribute('aria-hidden', 'true');
    });
    this.panel.focus();
    if (!this.busy) this.stageTo(this.stage);
    try {
      var data = await session();
      this.applySession(data);
    } catch (error) { this.error(error); }
  };
  Form.prototype.close = function () {
    if (this.root.dataset.vwaMode !== 'modal') return;
    this.root.hidden = true;
    this.stopOtp();
    document.body.classList.remove('vwa-auth-open');
    document.body.style.removeProperty('--vwa-scroll-y');
    this.inertSiblings.forEach(function (state) {
      state.element.inert = state.inert;
      if (state.ariaHidden === null) state.element.removeAttribute('aria-hidden');
      else state.element.setAttribute('aria-hidden', state.ariaHidden);
    });
    this.inertSiblings = [];
    window.scrollTo(0, this.scrollY);
    if (this.opener && this.opener.isConnected) this.opener.focus();
  };
  Form.prototype.bind = function () {
    var self = this;
    this.forms.forEach(function (form) {
      form.addEventListener('submit', function (event) { event.preventDefault(); if (form.dataset.vwaForm === 'phone' || form.dataset.vwaForm === 'email') self.send(false); else self.authenticate(form); });
    });
    this.root.querySelectorAll('[data-vwa-close]').forEach(function (button) { button.addEventListener('click', function () { self.close(); }); });
    this.root.querySelectorAll('[data-vwa-password-mode]').forEach(function (button) { button.addEventListener('click', function () { self.stageTo('password'); }); });
    this.root.querySelectorAll('[data-vwa-method]').forEach(function (button) { button.addEventListener('click', function () { self.selectMethod(button.dataset.vwaMethod); }); });
    this.root.querySelectorAll('[data-vwa-otp-mode]').forEach(function (button) { button.addEventListener('click', function () { self.selectMethod(self.methods.find(function (method) { return method === 'sms' || method === 'email'; })); }); });
    function backToEntry() { if (self.googleProof) { self.challenge = ''; self.stageTo('email'); } else self.selectMethod(self.channel); }
    this.root.querySelector('[data-vwa-edit-phone]').addEventListener('click', backToEntry);
    this.root.querySelector('[data-vwa-back]').addEventListener('click', backToEntry);
    this.root.querySelector('[data-vwa-resend]').addEventListener('click', function () { self.send(true); });
    this.root.querySelectorAll('[data-vwa-toggle-password]').forEach(function (button) {
      button.addEventListener('click', function () {
        var input = button.parentElement.querySelector('input');
        var show = input.type === 'password'; input.type = show ? 'text' : 'password';
        button.setAttribute('aria-pressed', String(show)); button.setAttribute('aria-label', show ? text.hide_password : text.show_password);
      });
    });
    var codeInput = this.form('code').elements.code;
    function checkCode() {
      window.clearTimeout(self.codeTimer);
      var code = digits(codeInput.value).replace(/\D/g, '');
      if (codeInput.value !== code) codeInput.value = code;
      if (!self.canVerify() || code === self.lastCode) return;
      if (codeInput.hasAttribute('aria-invalid')) self.feedback('');
      if (code.length !== 6) return;
      self.codeTimer = window.setTimeout(function () {
        if (codeInput.value === code && code !== self.lastCode && self.canVerify()) self.authenticate(self.form('code'));
      }, 150);
    }
    codeInput.addEventListener('input', checkCode);
    codeInput.addEventListener('change', checkCode);
    codeInput.addEventListener('paste', function (event) {
      if (!event.clipboardData || !self.canVerify()) return;
      // Normalize before maxlength truncates a formatted code, even when replacing a partial one.
      var pasted = digits(event.clipboardData.getData('text')).replace(/[\u200e\u200f]/g, '').trim();
      // Allow the carrier's mandatory opt-out footer on an explicitly pasted SMS.
      var sms = pasted.match(/(?:^|\n)@(\S+) #(\d{6})(?:\s+لغو[ \t]*11)?$/);
      if (self.channel === 'sms' && sms && sms[1] === window.location.hostname) pasted = sms[2];
      pasted = pasted.replace(/[\s-]/g, '');
      if (/^\d{1,5}$/.test(pasted)) return;
      event.preventDefault();
      if (!/^\d{6}$/.test(pasted)) {
        window.clearTimeout(self.codeTimer);
        self.feedback(text.invalid_code, codeInput);
        return;
      }
      codeInput.value = pasted;
      checkCode();
    });
    this.form('register').addEventListener('focusin', function () { self.revealRegistration(); });
    this.form('register').elements.password.addEventListener('input', function (event) {
      var value = event.target.value;
      var meter = self.root.querySelector('[data-vwa-strength]');
      if (meter.hidden && value) self.revealRegistration();
      meter.hidden = !value;
      var score = value.length >= 8 ? 1 : 0;
      if (value.length >= 12) score++;
      if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
      if (/[0-9]/.test(value) && /[^a-zA-Z0-9]/.test(value)) score++;
      meter.dataset.score = String(score);
      self.root.querySelector('[data-vwa-strength-label]').textContent = text[score >= 3 ? 'strength_strong' : score >= 2 ? 'strength_good' : 'strength_weak'];
    });
    this.root.addEventListener('keydown', function (event) {
      if (self.root.dataset.vwaMode !== 'modal' || !self.visible()) return;
      if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); self.close(); return; }
      if (event.key !== 'Tab') return;
      var focusable = Array.from(self.panel.querySelectorAll('a[href], button:not(:disabled), input:not(:disabled), [tabindex="0"]')).filter(function (el) { return el.getClientRects().length > 0; });
      if (!focusable.length) { event.preventDefault(); self.panel.focus(); return; }
      var first = focusable[0], last = focusable[focusable.length - 1];
      if (event.shiftKey && (document.activeElement === first || document.activeElement === self.panel)) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });
  };

  document.querySelectorAll('[data-vwa-root]').forEach(function (root) { instances.push(new Form(root)); });
  if (instances.some(function (form) { return form.root.dataset.vwaMode === 'inline'; })) {
    session().then(function (data) { instances.forEach(function (form) { if (form.root.dataset.vwaMode === 'inline') form.applySession(data); }); }).catch(function (error) { instances.forEach(function (form) { if (form.root.dataset.vwaMode === 'inline') form.error(error); }); });
  }
  var modal = instances.find(function (form) { return form.root.dataset.vwaMode === 'modal'; });
  if (config.googlePending && modal && !instances.some(function (form) { return form.root.dataset.vwaMode === 'inline'; })) {
    modal.open(); modal.feedback(text.google_verify_email);
  }
  if (modal) {
    document.querySelectorAll('a[href]').forEach(function (link) {
      try {
        var url = new URL(link.href, window.location.href);
        if (url.origin === window.location.origin && url.pathname === config.loginPath && !url.searchParams.has('action') && !link.hasAttribute('data-vwa-ignore')) link.setAttribute('data-vwa-open', '');
      } catch (error) { /* A non-HTTP link is not an authentication trigger. */ }
    });
    document.addEventListener('click', function (event) {
      var opener = event.target.closest('[data-vwa-open]');
      if (!opener || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      if (!modal.visible()) modal.open(opener);
    });
  }
  function viewport(event) {
    var view = window.visualViewport;
    document.documentElement.style.setProperty('--vwa-viewport-height', (view ? view.height : window.innerHeight) + 'px');
    document.documentElement.style.setProperty('--vwa-viewport-top', (view ? view.offsetTop : 0) + 'px');
    document.body.classList.toggle('vwa-keyboard-open', !!view && window.innerHeight - view.height > 150);
    if (event && event.type === 'resize') {
      instances.forEach(function (form) { if (form.stage === 'register') form.revealRegistration(); });
    }
  }
  viewport();
  if (window.visualViewport) { window.visualViewport.addEventListener('resize', viewport); window.visualViewport.addEventListener('scroll', viewport); }
  window.addEventListener('resize', viewport);
  window.addEventListener('pagehide', function () { instances.forEach(function (form) { form.stopOtp(); }); });
  window.addEventListener('pageshow', function (event) {
    if (!event.persisted || !instances.length) return;
    session(true).then(function (data) { if (data.logged_in) goToAccount(data.account_url, true); }).catch(function () { /* The visible form can retry normally. */ });
  });
})();
