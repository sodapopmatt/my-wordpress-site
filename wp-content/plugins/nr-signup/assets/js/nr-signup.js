/**
 * NNR Signup form.
 *
 * - Submits in place to /wp-json/nr/v1/signup. If this script never loads, the
 *   form still works: it posts to admin-post.php and comes back with a message.
 * - The server decides whether the signup is a new subscriber. Only then does it
 *   return { fire: true, event_id }, and only then is the Pixel fired, with the
 *   same event_id as the server's Conversions API event so Meta deduplicates.
 * - Never logs email addresses.
 */
(function () {
  'use strict';

  var cfg = window.nrSignupConfig || {};
  var msg = cfg.messages || {};
  var REQUEST_TIMEOUT = 20000;
  var RETRY_DELAY = 1500;
  var TURNSTILE_WAIT = 4000;

  // Email rules (mistyped domains like gmai.com, g.mail.com, yahoo.con), sent by the server so both check the same way.
  var rules = cfg.emailRules || {};

  var UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

  // Public API (window.NRSignup). navigate is separate so tests can watch redirects.
  var api = {
    navigate: function (url) { window.location.assign(url); }
  };

  /* ------------------------------------------------------------------ */
  /* Helpers                                                             */
  /* ------------------------------------------------------------------ */

  function has(list, value) {
    return Array.isArray(list) && list.indexOf(value) !== -1;
  }

  /** Typing distance: letters added, dropped, changed or swapped. Mirrors NR_Signup_Context::edit_distance(). */
  function editDistance(a, b, max) {
    var d = [];
    var i, j;
    for (i = 0; i <= a.length; i++) d[i] = [i];
    for (j = 0; j <= b.length; j++) d[0][j] = j;
    for (i = 1; i <= a.length; i++) {
      var rowMin = Infinity;
      for (j = 1; j <= b.length; j++) {
        var cost = a.charAt(i - 1) === b.charAt(j - 1) ? 0 : 1;
        var v = Math.min(d[i - 1][j] + 1, d[i][j - 1] + 1, d[i - 1][j - 1] + cost);
        if (i > 1 && j > 1 && a.charAt(i - 1) === b.charAt(j - 2) && a.charAt(i - 2) === b.charAt(j - 1)) {
          v = Math.min(v, d[i - 2][j - 2] + 1);
        }
        d[i][j] = v;
        if (v < rowMin) rowMin = v;
      }
      if (rowMin > max) return max + 1;
    }
    return d[a.length][b.length];
  }

  function endings() {
    return rules.endings || {};
  }

  function isProvider(name) {
    return Object.prototype.hasOwnProperty.call(endings(), name);
  }

  function endingOk(allowed, rest) {
    if (Array.isArray(allowed)) return has(allowed, rest);
    if (rest === 'com' || /^(?:co|com)\.[a-z]{2}$/.test(rest)) return true;
    return /^[a-z]{2}$/.test(rest) && !has(rules.providerBadTlds, rest);
  }

  function nearProvider(name) {
    if (has(rules.realNames, name) || has(rules.providers, name)) return false;
    var names = Object.keys(endings());
    for (var k = 0; k < names.length; k++) {
      var p = names[k];
      if (p.length < 5 || name === p) continue;
      var max = p.length >= 9 ? 2 : 1;
      if (Math.abs(name.length - p.length) <= max && editDistance(name, p, max) <= max) return true;
    }
    return false;
  }

  /** Mirrors NR_Signup_Context::valid_email_domain(). */
  function validDomain(domain) {
    domain = domain.toLowerCase();
    var labels = domain.split('.');
    var count = labels.length;
    if (count < 2 || domain.length > 253) return false;
    for (var i = 0; i < count; i++) {
      if (!/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(labels[i])) return false;
    }
    var name = labels[0];
    var tld = labels[count - 1];
    var rest = labels.slice(1).join('.');

    if (!/^[a-z]{2,}$/.test(tld) || has(rules.fakeTlds, tld)) return false;
    var generic = ['com', 'net', 'org', 'edu'];
    if (count >= 3 && has(generic, labels[count - 2]) && has(generic, tld)) return false;
    if (has(rules.typoNames, name)) return false;
    if (isProvider(name)) return endingOk(endings()[name], rest);
    if (has(rules.providers, name) || has(rules.realNames, name)) {
      return !(count === 2 && has(rules.providerBadTlds, tld));
    }
    var m = /^(.+)(com|net)$/.exec(name);
    if (m && isProvider(m[1])) return false;
    if (nearProvider(name)) return false;
    for (var n = 2; n <= Math.min(3, count - 1); n++) {
      var joined = labels.slice(0, n).join('');
      if (isProvider(joined) || nearProvider(joined)) return false;
    }
    return true;
  }

  function isValidEmail(value) {
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value) || value.length > 191) return false;
    var at = value.lastIndexOf('@');
    var local = value.slice(0, at);
    // Same characters the server (filter_var) allows; no dot at the start or end, no "..".
    if (!/^[A-Za-z0-9!#$%&'*+\/=?^_`{|}~.-]+$/.test(local) || /^\.|\.$|\.\./.test(local) || local.length > 64) return false;
    return validDomain(value.slice(at + 1));
  }

  function readCookie(name) {
    var parts = ('; ' + document.cookie).split('; ' + name + '=');
    if (parts.length < 2) return '';
    try {
      return decodeURIComponent(parts.pop().split(';').shift());
    } catch (e) {
      return '';
    }
  }

  function utmFromUrl() {
    var out = {};
    try {
      var params = new URLSearchParams(window.location.search);
      UTM_KEYS.forEach(function (key) {
        var v = params.get(key);
        if (v) out[key] = v;
      });
    } catch (e) { /* old browser */ }
    return out;
  }

  function wait(ms) {
    return new Promise(function (resolve) { setTimeout(resolve, ms); });
  }

  /** POST JSON. Resolves { status, data }; rejects on network failure or timeout. */
  function postJSON(url, body) {
    var controller = typeof AbortController === 'function' ? new AbortController() : null;
    var timer = controller ? setTimeout(function () { controller.abort(); }, REQUEST_TIMEOUT) : null;

    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(body),
      signal: controller ? controller.signal : undefined
    }).then(function (res) {
      if (timer) clearTimeout(timer);
      return res.json().catch(function () { return null; }).then(function (data) {
        return { status: res.status, data: data };
      });
    }, function (err) {
      if (timer) clearTimeout(timer);
      throw err;
    });
  }

  /**
   * One automatic retry for network failures, timeouts and 5xx. Safe because
   * the server treats the same email within 60 seconds as the same signup.
   */
  function submitWithRetry(url, body) {
    return postJSON(url, body).then(function (r) {
      if (r.status >= 500) throw new Error('server ' + r.status);
      return r;
    }).catch(function () {
      return wait(RETRY_DELAY).then(function () { return postJSON(url, body); });
    });
  }

  function firePixel(eventId) {
    if (typeof window.fbq !== 'function' || !eventId) return false;
    try {
      window.fbq('track', 'CompleteRegistration', { content_name: 'Newsletter' }, { eventID: eventId });
      return true;
    } catch (e) {
      return false;
    }
  }

  /* ------------------------------------------------------------------ */
  /* Turnstile (optional)                                                */
  /* ------------------------------------------------------------------ */

  function setupTurnstile(root, state) {
    var box = root.querySelector('.nr-signup__turnstile');
    if (!box || !cfg.turnstileSiteKey) return;

    var tries = 0;
    (function render() {
      if (window.turnstile && typeof window.turnstile.render === 'function') {
        try {
          state.tsWidget = window.turnstile.render(box, {
            sitekey: cfg.turnstileSiteKey,
            appearance: 'interaction-only',
            size: 'flexible',
            callback: function (token) { state.tsToken = token; state.tsExpired = false; },
            'expired-callback': function () { state.tsToken = ''; state.tsExpired = true; },
            'error-callback': function (code) { state.tsFailed = true; state.tsError = String(code || 'unknown'); }
          });
          state.tsLoaded = true;
        } catch (e) {
          state.tsFailed = true;
          state.tsError = 'render_failed';
        }
        return;
      }
      if (++tries < 60) {
        setTimeout(render, 250);
      } else {
        state.tsFailed = true; // script blocked or never loaded: submit without a token
      }
    })();
  }

  function turnstileToken(state) {
    if (!cfg.turnstileSiteKey || state.tsFailed) return Promise.resolve(state.tsToken || '');
    var waited = 0;
    return new Promise(function (resolve) {
      (function check() {
        if (state.tsToken || state.tsFailed || waited >= TURNSTILE_WAIT) return resolve(state.tsToken || '');
        waited += 200;
        setTimeout(check, 200);
      })();
    });
  }

  /**
   * Why there is no Turnstile token, for the signup's Details. The server refuses a
   * signup with no token AND no diagnostic (a direct request), so always send it when
   * there's no token. null when there is a token or no Turnstile.
   */
  function turnstileDiag(state, token, tappedAt, waitedMs) {
    if (token || !cfg.turnstileSiteKey) return null;
    var reason = state.tsError ? 'error' : !state.tsLoaded ? 'not_loaded' : state.tsExpired ? 'expired' : 'timeout';
    return {
      reason: reason,
      code: state.tsError || '',
      on_page: Math.round(tappedAt / 100) / 10,
      waited: Math.round(waitedMs / 100) / 10
    };
  }

  function resetTurnstile(state) {
    state.tsToken = '';
    if (window.turnstile && state.tsWidget !== undefined) {
      try { window.turnstile.reset(state.tsWidget); } catch (e) { /* ignore */ }
    }
  }

  /* ------------------------------------------------------------------ */
  /* Form                                                                */
  /* ------------------------------------------------------------------ */

  function init(root) {
    if (!root || root.__nrSignup) return;
    root.__nrSignup = true;

    var form = root.querySelector('.nr-signup__form');
    var input = root.querySelector('.nr-signup__input');
    var button = root.querySelector('.nr-signup__button');
    var status = root.querySelector('.nr-signup__status');
    var success = root.querySelector('.nr-signup__success:not(.nr-signup__already)');
    var already = root.querySelector('.nr-signup__already');
    var again = root.querySelector('.nr-signup__again');
    var honeypot = root.querySelector('input[name="nr_website"]');
    if (!form || !input || !button || !cfg.restUrl || typeof window.fetch !== 'function' || typeof Promise === 'undefined') {
      return; // leave the plain HTML form working
    }

    var state = {
      busy: false, tsToken: '', tsFailed: false, tsWidget: undefined,
      tsLoaded: false, tsExpired: false, tsError: '', openedAt: Date.now()
    };
    form.noValidate = true; // we show our own, friendlier messages
    setupTurnstile(root, state);

    function setState(name) {
      root.setAttribute('data-state', name);
      button.disabled = name === 'loading';
      root.setAttribute('aria-busy', name === 'loading' ? 'true' : 'false');
    }

    function showError(text) {
      status.textContent = text;
      status.classList.add('is-error');
      input.setAttribute('aria-invalid', 'true');
      setState('error');
    }

    function clearError() {
      status.textContent = '';
      status.classList.remove('is-error');
      input.removeAttribute('aria-invalid');
    }

    function showPanel(panel, name) {
      setState(name);
      form.hidden = true;
      panel.hidden = false;
      try { panel.focus({ preventScroll: true }); } catch (e) { panel.focus(); }
    }

    function showSuccess() { showPanel(success, 'success'); }

    // Back to an empty form, e.g. to try another address.
    function showForm() {
      if (already) already.hidden = true;
      success.hidden = true;
      form.hidden = false;
      input.value = '';
      clearError();
      setState('idle');
      input.focus();
    }

    if (again) {
      again.addEventListener('click', function (event) {
        event.preventDefault();
        showForm();
      });
    }

    input.addEventListener('input', function () {
      if (root.getAttribute('data-state') === 'error') {
        clearError();
        setState('idle');
      }
    });

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (state.busy) return;

      var email = input.value.trim();
      if (!isValidEmail(email)) {
        showError(msg.invalid || 'Please enter a valid email address.');
        input.focus();
        return;
      }

      state.busy = true;
      clearError();
      setState('loading');

      var tappedAt = Date.now();
      turnstileToken(state).then(function (token) {
        return submitWithRetry(cfg.restUrl, {
          ts_diag: turnstileDiag(state, token, tappedAt - state.openedAt, Date.now() - tappedAt),
          email: email,
          nr_website: honeypot ? honeypot.value : '',
          turnstile_token: token,
          location: root.getAttribute('data-location') || '',
          page_url: window.location.href.split('#')[0],
          referrer: document.referrer || '',
          utm: utmFromUrl(),
          fbp: readCookie('_fbp'),
          fbc: readCookie('_fbc')
        });
      }).then(function (r) {
        var data = r.data || {};
        if (data.ok === true) {
          if (data.already_subscribed === true && already) {
            // Already on the list and receiving emails: say so, and stay on the page.
            showPanel(already, 'already');
            return;
          }
          if (data.fire === true) firePixel(data.event_id);
          try {
            document.dispatchEvent(new CustomEvent('nr:signup', { detail: { location: root.getAttribute('data-location') || '', counted: data.fire === true } }));
          } catch (e) { /* old browser */ }
          showSuccess();
          var redirect = root.getAttribute('data-redirect');
          if (redirect) {
            // {email} → the address they typed (URL-encoded). The short pause lets
            // the Pixel event leave the page before we navigate away.
            var target = redirect.split('{email}').join(encodeURIComponent(email));
            setTimeout(function () { api.navigate(target); }, 700);
          }
          return;
        }
        resetTurnstile(state);
        showError(data.message || msg.generic || 'Something went wrong. Please try again.');
        input.focus();
      }).catch(function () {
        resetTurnstile(state);
        showError(msg.network || "We couldn't reach the server. Check your connection and try again.");
      }).then(function () {
        state.busy = false;
        if (root.getAttribute('data-state') === 'loading') setState('idle');
      });
    });
  }

  function initAll() {
    var roots = document.querySelectorAll('[data-nr-signup]');
    for (var i = 0; i < roots.length; i++) init(roots[i]);
  }

  api.init = init;
  api.initAll = initAll;
  api._isValidEmail = isValidEmail;
  window.NRSignup = api;

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAll);
  } else {
    initAll();
  }
  // Salient's AJAX page transitions
  document.addEventListener('nectar-pjax-page-load', initAll);
})();
