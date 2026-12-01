/**
 * NNR Signup attribution beacon.
 *
 * Runs on every page but only sends anything when the visit arrives with a
 * Meta click ID (fbclid) or UTM tags. The server then stores them in
 * first-party cookies it sets itself, which (unlike JavaScript cookies)
 * aren't cut to 7 days by Safari. That keeps ad clicks attributable when a
 * reader comes back to subscribe days later.
 */
(function () {
  'use strict';
  try {
    var cfg = window.nrSignupAttr || {};
    if (!cfg.url || typeof window.fetch !== 'function' || typeof URLSearchParams !== 'function') return;

    var params = new URLSearchParams(window.location.search);
    var keys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
    var utm = {};
    var hasUtm = false;
    keys.forEach(function (key) {
      var v = params.get(key);
      if (v) { utm[key] = v; hasUtm = true; }
    });
    var fbclid = params.get('fbclid') || '';
    if (!fbclid && !hasUtm) return;

    fetch(cfg.url, {
      method: 'POST',
      credentials: 'same-origin',
      keepalive: true,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        fbclid: fbclid,
        utm: utm,
        landing: window.location.origin + window.location.pathname,
        referrer: document.referrer || ''
      })
    }).catch(function () { /* best effort */ });
  } catch (e) { /* never break the page */ }
})();
