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

  var DOMAIN_TYPOS = {
    'gmial.com': 'gmail.com', 'gmal.com': 'gmail.com', 'gmai.com': 'gmail.com', 'gamil.com': 'gmail.com',
    'gnail.com': 'gmail.com', 'gmaill.com': 'gmail.com', 'gmail.co': 'gmail.com', 'gmail.con': 'gmail.com',
    'gmail.cm': 'gmail.com', 'gmail.om': 'gmail.com', 'gmail.comm': 'gmail.com',
    'yaho.com': 'yahoo.com', 'yahooo.com': 'yahoo.com', 'yahoo.con': 'yahoo.com', 'yahoo.co': 'yahoo.com', 'yhoo.com': 'yahoo.com',
    'hotmial.com': 'hotmail.com', 'hotmai.com': 'hotmail.com', 'hotmail.con': 'hotmail.com', 'hotmal.com': 'hotmail.com',
    'outlok.com': 'outlook.com', 'outlook.con': 'outlook.com', 'outloo.com': 'outlook.com',
    'icloud.con': 'icloud.com', 'iclod.com': 'icloud.com', 'icoud.com': 'icloud.com', 'icloud.co': 'icloud.com',
    'aol.con': 'aol.com', 'comcast.met': 'comcast.net', 'sbcglobal.met': 'sbcglobal.net'
  };

  var UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

  // Public API (window.NRSignup). navigate is separate so tests can watch redirects.
  var api = {
    navigate: function (url) { window.location.assign(url); }
  };

  /* ------------------------------------------------------------------ */
  /* Helpers                                                             */
  /* ------------------------------------------------------------------ */

  function isValidEmail(value) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value) && value.length <= 191;
  }

  function suggestion(value) {
    var at = value.lastIndexOf('@');
    if (at < 1) return '';
    var domain = value.slice(at + 1).toLowerCase();
    return DOMAIN_TYPOS[domain] ? value.slice(0, at + 1) + DOMAIN_TYPOS[domain] : '';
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
            callback: function (token) { state.tsToken = token; },
            'expired-callback': function () { state.tsToken = ''; },
            'error-callback': function () { state.tsFailed = true; }
          });
        } catch (e) {
          state.tsFailed = true;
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
    var suggest = root.querySelector('.nr-signup__suggest');
    var success = root.querySelector('.nr-signup__success:not(.nr-signup__already)');
    var already = root.querySelector('.nr-signup__already');
    var again = root.querySelector('.nr-signup__again');
    var honeypot = root.querySelector('input[name="nr_website"]');
    if (!form || !input || !button || !cfg.restUrl || typeof window.fetch !== 'function' || typeof Promise === 'undefined') {
      return; // leave the plain HTML form working
    }

    var state = { busy: false, tsToken: '', tsFailed: false, tsWidget: undefined };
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

    function showSuggestion() {
      var s = suggestion(input.value.trim());
      if (!s) {
        suggest.hidden = true;
        suggest.textContent = '';
        return;
      }
      var parts = (msg.suggest || 'Did you mean %s?').split('%s');
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'nr-signup__suggest-btn';
      btn.textContent = s;
      btn.addEventListener('click', function () {
        input.value = s;
        suggest.hidden = true;
        input.focus();
      });
      suggest.textContent = '';
      suggest.appendChild(document.createTextNode(parts[0] || ''));
      suggest.appendChild(btn);
      suggest.appendChild(document.createTextNode(parts[1] || ''));
      suggest.hidden = false;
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
    input.addEventListener('blur', showSuggestion);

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

      turnstileToken(state).then(function (token) {
        return submitWithRetry(cfg.restUrl, {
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
  api._suggestion = suggestion;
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
