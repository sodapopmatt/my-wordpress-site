/**
 * Browser tests for assets/js/nr-signup.js and nr-attribution.js.
 * Run:  cd wp-content/plugins/nr-signup/tests && npm install && npm test
 */
'use strict';

const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const FORM_JS = fs.readFileSync(path.join(__dirname, '../assets/js/nr-signup.js'), 'utf8');
const ATTR_JS = fs.readFileSync(path.join(__dirname, '../assets/js/nr-attribution.js'), 'utf8');
// The same rules the server sends (NR_Signup_Context::email_rules()).
const EMAIL_RULES = JSON.parse(require('child_process').execFileSync('php', [path.join(__dirname, 'email-rules.php')], { encoding: 'utf8' }));

const MARKUP = `
<div class="nr-signup" data-nr-signup data-state="idle" data-location="subscribe-page" data-redirect="">
  <form class="nr-signup__form" method="post" action="/wp-admin/admin-post.php">
    <div class="nr-signup__row">
      <label class="nr-signup__label" for="e">Email address</label>
      <input class="nr-signup__input" id="e" type="email" name="email" required />
      <button class="nr-signup__button" type="submit"><span class="nr-signup__button-text">Subscribe</span><span class="nr-signup__spinner"></span></button>
    </div>
    <div class="nr-signup__hp"><input type="text" name="nr_website" value="" /></div>
    TURNSTILE
    <p class="nr-signup__status" role="status" aria-live="polite"></p>
  </form>
  <div class="nr-signup__success" tabindex="-1" hidden><p>You're in!</p></div>
  <div class="nr-signup__success nr-signup__already" tabindex="-1" hidden><p>You're already subscribed!</p><a class="nr-signup__again" href="#nr-signup">Use a different email</a></div>
</div>`;

let pass = 0;
let fail = 0;
const tests = [];

function test(name, fn) { tests.push({ name, fn }); }
function check(cond, label) {
  if (cond) { pass++; console.log('  PASS  ' + label); } else { fail++; console.log('  FAIL  ' + label); }
}
const tick = (ms = 0) => new Promise((r) => setTimeout(r, ms));

/**
 * Build a page. `responses` is a list of what fetch returns, in order:
 *   { status, body } | 'network-error'
 */
function page({ responses = [], fbq = true, fetch = true, turnstile = false, url = 'https://www.newsnroses.com/subscribe/?utm_source=facebook&fbclid=IwAR0abc123456' } = {}) {
  const dom = new JSDOM('<!doctype html><body>' + MARKUP.replace('TURNSTILE', turnstile ? '<div class="nr-signup__turnstile"></div>' : '') + '</body>', {
    url,
    runScripts: 'outside-only',
    pretendToBeVisual: true
  });
  const w = dom.window;
  w.document.cookie = '_fbp=fb.1.1732900000000.1234567890';
  w.document.cookie = '_fbc=fb.1.1732900000000.IwAR0abc123456';

  const calls = { fetch: [], fbq: [] };
  w.nrSignupConfig = {
    restUrl: 'https://www.newsnroses.com/wp-json/nr/v1/signup',
    turnstileSiteKey: turnstile ? 'site-key' : '',
    messages: { invalid: 'Please enter a valid email address.', network: 'NETWORK', generic: 'GENERIC' },
    emailRules: EMAIL_RULES
  };
  if (fbq) w.fbq = (...args) => calls.fbq.push(args);
  if (fetch) {
    const queue = responses.slice();
    w.fetch = (url, opts) => {
      calls.fetch.push({ url, body: JSON.parse(opts.body) });
      const next = queue.length > 1 ? queue.shift() : queue[0];
      if (!next || next === 'network-error') return Promise.reject(new TypeError('Failed to fetch'));
      return Promise.resolve({ status: next.status, json: () => Promise.resolve(next.body) });
    };
  } else {
    w.fetch = undefined;
  }
  if (turnstile === 'error') {
    w.turnstile = { render: (el, opts) => { setTimeout(() => opts['error-callback']('300030'), 10); return 'w1'; }, reset: () => {} };
  } else if (turnstile === 'never') {
    // script blocked: window.turnstile never appears
  } else if (turnstile) {
    w.turnstile = {
      render: (el, opts) => { calls.turnstileOpts = opts; setTimeout(() => opts.callback('TS_TOKEN'), 50); return 'w1'; },
      reset: () => { calls.turnstileReset = (calls.turnstileReset || 0) + 1; }
    };
  }

  w.eval(FORM_JS);
  w.NRSignup.initAll(); // jsdom may still be "loading"; init is idempotent

  const $ = (s) => w.document.querySelector(s);
  return {
    w, calls, $,
    async submit(email) {
      $('.nr-signup__input').value = email;
      $('.nr-signup__form').dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true }));
      await tick(30);
    },
    state: () => $('[data-nr-signup]').getAttribute('data-state'),
    status: () => $('.nr-signup__status').textContent
  };
}

/* ====================================================================== */

test('New subscriber: Pixel fires once with the server event_id, success shown', async () => {
  const p = page({ responses: [{ status: 200, body: { ok: true, fire: true, event_id: 'evt-123' } }] });
  let signupEvent = null;
  p.w.document.addEventListener('nr:signup', (e) => { signupEvent = e.detail; });
  await p.submit('  Reader@Example.com ');

  check(p.calls.fetch.length === 1, 'one request');
  const body = p.calls.fetch[0].body;
  check(body.email === 'Reader@Example.com', 'email trimmed');
  check(body.page_url === 'https://www.newsnroses.com/subscribe/?utm_source=facebook&fbclid=IwAR0abc123456', 'page_url sent');
  check(body.utm.utm_source === 'facebook', 'UTMs sent');
  check(body.fbp === 'fb.1.1732900000000.1234567890', 'fbp cookie sent');
  check(body.fbc === 'fb.1.1732900000000.IwAR0abc123456', 'fbc cookie sent');
  check(body.location === 'subscribe-page', 'location sent');
  check(body.nr_website === '', 'honeypot empty');
  check(p.calls.fbq.length === 1, 'fbq called once');
  check(p.calls.fbq[0][0] === 'track' && p.calls.fbq[0][1] === 'CompleteRegistration', 'CompleteRegistration');
  check(p.calls.fbq[0][3].eventID === 'evt-123', 'eventID from the server');
  check(p.state() === 'success', 'success state');
  check(p.$('.nr-signup__form').hidden === true && p.$('.nr-signup__success').hidden === false, 'form swapped for success message');
  check(p.w.document.activeElement === p.$('.nr-signup__success'), 'focus moved to the message');
  check(signupEvent && signupEvent.counted === true, 'nr:signup event dispatched');
});

test('Redirect: goes to the thank-you page with the email filled in, after the Pixel fires', async () => {
  const p = page({ responses: [{ status: 200, body: { ok: true, fire: true, event_id: 'evt-r' } }] });
  p.$('[data-nr-signup]').setAttribute('data-redirect', 'https://www.newsnroses.com/thank-you/?email={email}');
  const went = [];
  p.w.NRSignup.navigate = (url) => went.push(url);
  await p.submit('a+b@example.com');
  check(p.calls.fbq.length === 1, 'Pixel fired first');
  check(went.length === 0, 'waits a moment before leaving');
  await tick(800);
  check(went[0] === 'https://www.newsnroses.com/thank-you/?email=a%2Bb%40example.com', 'email filled in and encoded');
});

test('Redirect: none set → stays on the page', async () => {
  const p = page({ responses: [{ status: 200, body: { ok: true, fire: false } }] });
  const went = [];
  p.w.NRSignup.navigate = (url) => went.push(url);
  await p.submit('reader@example.com');
  await tick(800);
  check(went.length === 0 && p.state() === 'success', 'no redirect, success message shown');
});

test('Redirect: not on an error', async () => {
  const p = page({ responses: [{ status: 422, body: { ok: false, code: 'rejected', message: 'Nope' } }] });
  p.$('[data-nr-signup]').setAttribute('data-redirect', 'https://www.newsnroses.com/thank-you/');
  const went = [];
  p.w.NRSignup.navigate = (url) => went.push(url);
  await p.submit('reader@example.com');
  await tick(800);
  check(went.length === 0, 'stays to show the error');
});

test('Existing subscriber: success shown, Pixel NOT fired', async () => {
  const p = page({ responses: [{ status: 200, body: { ok: true, fire: false, event_id: null } }] });
  await p.submit('reader@example.com');
  check(p.calls.fbq.length === 0, 'no fbq call');
  check(p.state() === 'success', 'success state');
});

test('Already subscribed (active): own message, no redirect, no Pixel', async () => {
  const p = page({ responses: [{ status: 200, body: { ok: true, fire: false, event_id: null, already_subscribed: true } }] });
  p.$('[data-nr-signup]').setAttribute('data-redirect', 'https://www.newsnroses.com/thank-you/?email={email}');
  const went = [];
  p.w.NRSignup.navigate = (url) => went.push(url);
  await p.submit('reader@example.com');
  await tick(800);
  check(went.length === 0, 'no redirect');
  check(p.calls.fbq.length === 0, 'no fbq call');
  check(p.state() === 'already', 'already state');
  check(p.$('.nr-signup__form').hidden === true, 'form hidden');
  check(p.$('.nr-signup__already').hidden === false, 'already-subscribed message shown');
  check(p.$('.nr-signup__success:not(.nr-signup__already)').hidden === true, 'normal success message not shown');
  check(p.w.document.activeElement === p.$('.nr-signup__already'), 'focus moved to the message');
});

test('Already subscribed: "Use a different email" brings back an empty form', async () => {
  const p = page({ responses: [{ status: 200, body: { ok: true, fire: false, already_subscribed: true } }] });
  await p.submit('reader@example.com');
  p.$('.nr-signup__again').dispatchEvent(new p.w.MouseEvent('click', { bubbles: true, cancelable: true }));
  check(p.state() === 'idle', 'idle again');
  check(p.$('.nr-signup__form').hidden === false && p.$('.nr-signup__already').hidden === true, 'form back, message hidden');
  check(p.$('.nr-signup__input').value === '', 'field cleared');
  check(p.w.document.activeElement === p.$('.nr-signup__input'), 'focus in the field');
});

test('Invalid email: caught before sending', async () => {
  const p = page({ responses: [{ status: 200, body: { ok: true } }] });
  await p.submit('not-an-email');
  check(p.calls.fetch.length === 0, 'nothing sent');
  check(p.state() === 'error', 'error state');
  check(p.status() === 'Please enter a valid email address.', 'message shown');
  check(p.$('.nr-signup__input').getAttribute('aria-invalid') === 'true', 'aria-invalid set');
  p.$('.nr-signup__input').value = 'x';
  p.$('.nr-signup__input').dispatchEvent(new p.w.Event('input'));
  check(p.state() === 'idle' && p.status() === '', 'error clears while typing');
});

test('Server error message is shown and the form can be resubmitted', async () => {
  const p = page({ responses: [{ status: 429, body: { ok: false, code: 'rate_limited', message: 'Too many attempts.' } }, { status: 200, body: { ok: true, fire: false } }] });
  await p.submit('reader@example.com');
  check(p.calls.fetch.length === 1, '4xx is not retried automatically');
  check(p.status() === 'Too many attempts.', 'server message shown');
  check(p.$('.nr-signup__button').disabled === false, 'button re-enabled');
  await p.submit('reader@example.com');
  check(p.state() === 'success', 'second try succeeds');
});

test('Network blip: retried once automatically, then succeeds', async () => {
  const p = page({ responses: ['network-error', { status: 200, body: { ok: true, fire: true, event_id: 'e2' } }] });
  await p.submit('reader@example.com');
  await tick(1700);
  check(p.calls.fetch.length === 2, 'retried once');
  check(p.state() === 'success', 'success');
  check(p.calls.fbq.length === 1, 'Pixel fired once');
});

test('Server 5xx: retried once automatically', async () => {
  const p = page({ responses: [{ status: 502, body: null }, { status: 200, body: { ok: true, fire: false } }] });
  await p.submit('reader@example.com');
  await tick(1700);
  check(p.calls.fetch.length === 2, 'retried once');
  check(p.state() === 'success', 'success');
});

test('Network down: clear message, button usable again', async () => {
  const p = page({ responses: ['network-error'] });
  await p.submit('reader@example.com');
  await tick(1700);
  check(p.calls.fetch.length === 2, 'tried twice');
  check(p.status() === 'NETWORK', 'network message');
  check(p.$('.nr-signup__button').disabled === false, 'button re-enabled');
});

test('Double click sends one request', async () => {
  const p = page({ responses: [{ status: 200, body: { ok: true, fire: true, event_id: 'e3' } }] });
  p.$('.nr-signup__input').value = 'reader@example.com';
  const form = p.$('.nr-signup__form');
  form.dispatchEvent(new p.w.Event('submit', { cancelable: true }));
  form.dispatchEvent(new p.w.Event('submit', { cancelable: true }));
  await tick(30);
  check(p.calls.fetch.length === 1, 'one request');
  check(p.calls.fbq.length === 1, 'one Pixel event');
});

test('Pixel blocked by an ad blocker: signup still succeeds', async () => {
  const p = page({ fbq: false, responses: [{ status: 200, body: { ok: true, fire: true, event_id: 'e4' } }] });
  await p.submit('reader@example.com');
  check(p.state() === 'success', 'success');
});

test('Mistyped domains: instant "invalid email", nothing sent', async () => {
  for (const bad of ['reader@gmai.com', 'reader@gmial.com', 'reader@gmail.co', 'reader@gmail.con', 'reader@yahoo.co', 'reader@hotmial.com', 'reader@icloud.cm', 'reader@example.cmo', 'reader@comcast.met', 'reader@gmail.c']) {
    const p = page({ responses: [{ status: 200, body: { ok: true } }] });
    await p.submit(bad);
    check(p.calls.fetch.length === 0 && p.state() === 'error' && p.status() === 'Please enter a valid email address.', bad + ' → invalid');
  }
  const p = page({ responses: [{ status: 200, body: { ok: true, fire: false } }] });
  check(!p.$('.nr-signup__suggest'), 'no "Did you mean" element');
  for (const good of ['reader@gmail.com', 'reader@yahoo.com', 'reader@yahoo.co.uk', 'reader@hotmail.fr', 'reader@icloud.com', 'reader@me.com', 'reader@pasadena.gov', 'r@caltech.edu', 'reader@ymail.com', 'reader@mail.com']) {
    check(p.w.NRSignup._isValidEmail(good) === true, good + ' → valid');
  }
});

test('1.1.9 email rules: g.mail.com and friends rejected instantly; real domains pass', async () => {
  const p = page({ responses: [{ status: 200, body: { ok: true } }] });
  await p.submit('wjdnjhef@g.mail.com');
  check(p.calls.fetch.length === 0 && p.state() === 'error' && p.status() === 'Please enter a valid email address.', 'g.mail.com → invalid, nothing sent');
  for (const bad of ['reader@g.mail.com', 'reader@hot.mail.com', 'reader@ya.hoo.com', 'reader@out.look.com', 'reader@y.mail.com', 'reader@gmailcom.com', 'reader@gmail.net', 'reader@gmail.com.com', 'reader@yahoo.com.net', 'reader@hotmail.net', 'reader@icloud.net', 'reader@earthlink.com', 'reader@earthlink.bet', 'reader@sbcglobal.com', 'reader@sbcglobal.netl.net', 'reader@pacbell.com', 'reader@live.co', 'reader@sncglobal.net', 'reader@earthink.net', 'reader@earthlin.net', 'reader@comccast.net', 'reader@chartet.net', 'reader@gmsil.com', 'reader@gamil.com', 'reader@yhaoo.com', 'reader@hotmaill.com', 'reader@iclound.com', 'reader@verizn.net', 'reader@roadruner.com', 'reader@bellsouht.net', 'reader@site.com.com', 'reader@gmail.cpm', 'reader@gmail.coml', 'reader@gmail..com', 'reader@gmail,com', 'reader@gmail.com.', 'reader@gm_ail.com', 'a..b@gmail.com', '.a@gmail.com', 'a.@gmail.com']) {
    check(p.w.NRSignup._isValidEmail(bad) === false, bad + ' → invalid');
  }
  for (const good of ['reader@mail.com', 'reader@email.com', 'reader@gmx.com', 'reader@proton.me', 'reader@pm.me', 'reader@fastmail.com', 'reader@zoho.com', 'reader@att.com', 'reader@att.net', 'reader@verizon.com', 'reader@comcast.com', 'reader@charter.com', 'reader@cox.net', 'reader@mac.com', 'reader@live.com', 'reader@live.co.uk', 'reader@msn.com', 'reader@aim.com', 'reader@yahoo.com.mx', 'reader@yahoo.co.jp', 'reader@hotmail.co.uk', 'reader@outlook.fr', 'reader@aol.co.uk', 'reader@googlemail.com', 'reader@protonmail.ch', 'reader@frontiernet.net', 'reader@netzero.net', 'reader@juno.com', 'reader@cityofpasadena.net', 'reader@mail.dreamthink.ai', 'reader@srv1.mail-tester.com', 'reader@privaterelay.appleid.com', 'reader@duck.com', 'reader@carter.com', 'reader@pcloud.com', 'reader@frontiers.org', 'reader@socal.rr.com', 'reader@g.ucla.edu', 'reader@ix.netcom.com']) {
    check(p.w.NRSignup._isValidEmail(good) === true, good + ' → valid');
  }
});

test('Turnstile diagnostic: why there was no ticket is sent along', async () => {
  let p = page({ turnstile: true, responses: [{ status: 200, body: { ok: true, fire: true, event_id: 'e' } }] });
  await tick(80);
  await p.submit('reader@example.com');
  await tick(50);
  check(p.calls.fetch[0].body.turnstile_token === 'TS_TOKEN' && p.calls.fetch[0].body.ts_diag === null, 'ticket present → no diagnostic');

  p = page({ turnstile: 'error', responses: [{ status: 200, body: { ok: true, fire: false } }] });
  await tick(30);
  await p.submit('reader@example.com');
  await tick(50);
  const d = p.calls.fetch[0].body.ts_diag;
  check(d && d.reason === 'error' && d.code === '300030' && typeof d.on_page === 'number', 'widget error → reason + code + timing');

  p = page({ turnstile: 'never', responses: [{ status: 200, body: { ok: true, fire: false } }] });
  await p.submit('reader@example.com');
  await tick(4300);
  const n = p.calls.fetch[0] && p.calls.fetch[0].body.ts_diag;
  check(n && n.reason === 'not_loaded' && n.waited >= 4, 'script never loaded → not_loaded after the 4 s wait');
});

test('No fetch support: plain HTML form left alone', async () => {
  const p = page({ fetch: false });
  check(p.$('.nr-signup__form').noValidate === false, 'form not taken over');
});

test('Turnstile: waits for the token and sends it; resets after an error', async () => {
  const p = page({ turnstile: true, responses: [{ status: 400, body: { ok: false, message: 'bot?' } }, { status: 200, body: { ok: true, fire: true, event_id: 'e5' } }] });
  await tick(20);
  check(p.calls.turnstileOpts && p.calls.turnstileOpts.appearance === 'interaction-only', 'rendered invisibly unless needed');
  await p.submit('reader@example.com');
  await tick(300);
  check(p.calls.fetch[0].body.turnstile_token === 'TS_TOKEN', 'token sent');
  check(p.calls.turnstileReset === 1, 'widget reset after the error');
});

test('Never logs the email address', async () => {
  const logged = [];
  const orig = { log: console.log, warn: console.warn, info: console.info };
  console.log = console.warn = console.info = (...a) => logged.push(a.join(' '));
  const p = page({ responses: [{ status: 200, body: { ok: true, fire: true, event_id: 'e6' } }] });
  await p.submit('secret.person@example.com');
  Object.assign(console, orig);
  check(!logged.some((l) => l.includes('secret.person')), 'email not in console');
});

test('Attribution beacon: only on visits with fbclid or UTMs', async () => {
  function run(url) {
    const dom = new JSDOM('<!doctype html><body></body>', { url, runScripts: 'outside-only', referrer: 'https://l.facebook.com/' });
    const sent = [];
    dom.window.nrSignupAttr = { url: 'https://www.newsnroses.com/wp-json/nr/v1/attr' };
    dom.window.fetch = (u, o) => { sent.push({ u, o, body: JSON.parse(o.body) }); return Promise.resolve({}); };
    dom.window.eval(ATTR_JS);
    return sent;
  }
  check(run('https://www.newsnroses.com/events/').length === 0, 'plain visit: nothing sent');
  const s = run('https://www.newsnroses.com/subscribe/?fbclid=IwAR0abc123456&utm_source=facebook&utm_campaign=fall');
  check(s.length === 1, 'ad click: one beacon');
  check(s[0].body.fbclid === 'IwAR0abc123456', 'fbclid sent');
  check(s[0].body.utm.utm_campaign === 'fall', 'UTMs sent');
  check(s[0].body.landing === 'https://www.newsnroses.com/subscribe/', 'landing page without query');
  check(s[0].o.keepalive === true && s[0].o.credentials === 'same-origin', 'keepalive, same-origin cookies');
});

(async () => {
  for (const t of tests) {
    console.log('\n' + t.name);
    try { await t.fn(); } catch (e) { fail++; console.log('  FAIL  threw ' + e.stack); }
  }
  console.log(`\n${pass} passed, ${fail} failed`);
  process.exit(fail === 0 ? 0 : 1);
})();
