/**
 * NR Signup settings screen.
 *
 * Built from WordPress's own admin components (the same ones Beehiiv Sync
 * uses), loaded from WordPress itself, so there is no build step.
 */
(function (wp, config) {
  'use strict';

  if (!wp || !wp.element || !wp.components || !wp.apiFetch) {
    return;
  }

  var el = wp.element.createElement;
  var Fragment = wp.element.Fragment;
  var useState = wp.element.useState;
  var useEffect = wp.element.useEffect;
  var C = wp.components;
  var apiFetch = wp.apiFetch;
  var base = (config && config.path) || '/nr/v1/admin';

  // Same layout helpers Beehiiv Sync uses, with a plain fallback for older WordPress.
  function VStack(props) {
    var Comp = C.__experimentalVStack;
    if (Comp) return el(Comp, Object.assign({ spacing: 4 }, props));
    return el('div', { className: 'nr-vstack' }, props.children);
  }
  function HStack(props) {
    var Comp = C.__experimentalHStack;
    if (Comp) return el(Comp, Object.assign({ justify: 'flex-start' }, props));
    return el('div', { className: 'nr-hstack' }, props.children);
  }

  function call(path, method, data) {
    return apiFetch({ path: base + path, method: method || 'GET', data: data });
  }

  function errorText(e) {
    return (e && e.message) || 'Something went wrong. Please try again.';
  }

  function Msg(props) {
    if (!props.message) return null;
    return el(C.Notice, { status: props.message.status, isDismissible: false }, props.message.text);
  }

  /**
   * A saved secret shows as a locked field (dots + last 4 characters).
   * "Change" unlocks it for a new value; "Cancel" keeps the saved one.
   */
  function SecretField(props) {
    var info = props.info || {};
    var _edit = useState(false), editing = _edit[0], setEditing = _edit[1];
    var locked = info.set && !editing;

    if (locked) {
      return el(C.BaseControl, { label: props.label, __nextHasNoMarginBottom: true },
        el('div', { className: 'nr-secret-locked' },
          el('span', { className: 'dashicons dashicons-lock', 'aria-hidden': true }),
          el('span', { className: 'nr-secret-dots', 'aria-label': 'Saved secret' + (info.hint ? ' ending in ' + info.hint : '') },
            '••••••••' + (info.hint || '')),
          info.source !== 'constant'
            ? el(C.Button, { variant: 'secondary', size: 'compact', onClick: function () { setEditing(true); } }, 'Change')
            : null
        )
      );
    }

    return el('div', { className: 'nr-secret-edit' },
      el(C.TextControl, {
        label: props.label,
        type: 'password',
        value: props.value,
        autoComplete: 'new-password',
        onChange: props.onChange,
        __nextHasNoMarginBottom: true
      }),
      info.set
        ? el(C.Button, { variant: 'tertiary', size: 'compact', onClick: function () { props.onChange(''); setEditing(false); } }, 'Cancel')
        : null
    );
  }

  /* ------------------------------------------------------------------ */
  /* Beehiiv: works like Beehiiv Sync's Connect tab                      */
  /* ------------------------------------------------------------------ */

  function BeehiivCard(props) {
    var state = props.state;
    var b = state.beehiiv;
    var _key = useState(''), apiKey = _key[0], setApiKey = _key[1];
    var _pub = useState(b.publication_id || ''), pub = _pub[0], setPub = _pub[1];
    var _busy = useState(false), busy = _busy[0], setBusy = _busy[1];
    var _msg = useState(null), message = _msg[0], setMessage = _msg[1];

    function connect() {
      setBusy(true);
      setMessage(null);
      call('/beehiiv', 'POST', { api_key: apiKey, publication_id: pub })
        .then(function (r) {
          setApiKey('');
          setMessage({ status: 'success', text: 'Connected to ' + (r.publication_name || pub) });
          props.onState(r.state);
        })
        .catch(function (e) { setMessage({ status: 'error', text: errorText(e) }); })
        .then(function () { setBusy(false); });
    }

    function test() {
      setBusy(true);
      setMessage(null);
      call('/beehiiv/test', 'POST', {})
        .then(function (r) {
          setMessage({ status: 'success', text: 'OK: ' + (r.publication_name || b.publication_id) });
          props.onState(r.state);
        })
        .catch(function (e) { setMessage({ status: 'error', text: errorText(e) }); })
        .then(function () { setBusy(false); });
    }

    function disconnect() {
      if (!window.confirm('Disconnect Beehiiv? New signups will be saved and retried, but not sent to Beehiiv until you reconnect.')) return;
      setBusy(true);
      call('/beehiiv', 'DELETE')
        .then(function (r) {
          setPub('');
          setMessage(null);
          props.onState(r.state);
        })
        .catch(function (e) { setMessage({ status: 'error', text: errorText(e) }); })
        .then(function () { setBusy(false); });
    }

    var body;
    if (b.connected) {
      body = el(Fragment, null,
        el('p', { className: 'nr-connected' },
          'Connected to: ',
          b.publication_name ? el(Fragment, null, el('strong', null, b.publication_name), ' ') : null,
          el('code', null, b.publication_id)
        ),
        el(HStack, null,
          el(C.Button, { variant: 'secondary', onClick: test, disabled: busy, isBusy: busy }, 'Test connection'),
          b.source !== 'constant'
            ? el(C.Button, { variant: 'tertiary', isDestructive: true, onClick: disconnect, disabled: busy }, 'Disconnect')
            : null
        )
      );
    } else {
      body = el(Fragment, null,
        el(C.TextControl, {
          label: 'Beehiiv API key',
          type: 'password',
          value: apiKey,
          onChange: setApiKey,
          autoComplete: 'off',
          __nextHasNoMarginBottom: true
        }),
        el(C.TextControl, {
          label: 'Publication ID',
          value: pub,
          onChange: setPub,
          __nextHasNoMarginBottom: true
        }),
        el(HStack, null,
          el(C.Button, { variant: 'primary', onClick: connect, disabled: busy || !apiKey || !pub, isBusy: busy }, 'Save & connect')
        )
      );
    }

    return el(C.Card, null,
      el(C.CardHeader, null, el('strong', null, 'Beehiiv')),
      el(C.CardBody, null,
        el(VStack, null,
          el(Msg, { message: message }),
          body,
          el('hr', { className: 'nr-divider' }),
          el(C.ToggleControl, {
            label: "Send Beehiiv's welcome email to new subscribers",
            checked: !!props.form.beehiiv_send_welcome,
            onChange: function (v) { props.setField('beehiiv_send_welcome', v); },
            __nextHasNoMarginBottom: true
          })
        )
      )
    );
  }

  /* ------------------------------------------------------------------ */
  /* Meta                                                                */
  /* ------------------------------------------------------------------ */

  function MetaCard(props) {
    var f = props.form;
    var state = props.state;
    var eff = state.effective;
    var _busy = useState(false), busy = _busy[0], setBusy = _busy[1];
    var _msg = useState(null), message = _msg[0], setMessage = _msg[1];

    function test() {
      setBusy(true);
      setMessage(null);
      call('/meta/test', 'POST', {
        meta_pixel_id: f.meta_pixel_id,
        meta_access_token: f.meta_access_token,
        meta_graph_version: f.meta_graph_version,
        meta_test_event_code: f.meta_test_event_code
      })
        .then(function (r) {
          setMessage({ status: 'success', text: r.message || ('OK: Pixel ' + r.pixel_id) });
        })
        .catch(function (e) { setMessage({ status: 'error', text: errorText(e) }); })
        .then(function () { setBusy(false); });
    }


    return el(C.Card, null,
      el(C.CardHeader, null, el('strong', null, 'Meta (Pixel + Conversions API)')),
      el(C.CardBody, null,
        el(VStack, null,
          el(Msg, { message: message }),
          f.meta_test_event_code
            ? el(C.Notice, { status: 'warning', isDismissible: false }, 'Test mode is on. Clear the test event code before going live.')
            : null,
          el(C.ToggleControl, {
            label: 'Report new subscribers to Meta as CompleteRegistration',
            checked: !!f.meta_enabled,
            onChange: function (v) { props.setField('meta_enabled', v); },
            __nextHasNoMarginBottom: true
          }),
          el('div', { className: 'nr-grid' },
            el(C.TextControl, {
              label: 'Pixel ID',
              value: f.meta_pixel_id,
              placeholder: eff.meta_pixel_source === 'legacy' ? eff.meta_pixel_id : '',
              onChange: function (v) { props.setField('meta_pixel_id', v); },
              __nextHasNoMarginBottom: true
            }),
            el(C.TextControl, {
              label: 'Graph API version',
              value: f.meta_graph_version,
              placeholder: eff.meta_graph_version,
              onChange: function (v) { props.setField('meta_graph_version', v); },
              __nextHasNoMarginBottom: true
            })
          ),
          el(SecretField, {
            key: 'meta-token-' + (state.secrets.meta_access_token.hint || '') + state.secrets.meta_access_token.source,
            label: 'Conversions API access token',
            info: state.secrets.meta_access_token,
            value: f.meta_access_token,
            onChange: function (v) { props.setField('meta_access_token', v); },
          }),
          el(C.TextControl, {
            label: 'Test event code',
            value: f.meta_test_event_code,
            onChange: function (v) { props.setField('meta_test_event_code', v); },
            __nextHasNoMarginBottom: true
          }),
          el(C.ToggleControl, {
            label: 'Limited Data Use (CCPA)',
            checked: !!f.meta_ldu,
            onChange: function (v) { props.setField('meta_ldu', v); },
            __nextHasNoMarginBottom: true
          }),
          el(HStack, null,
            el(C.Button, { variant: 'secondary', onClick: test, disabled: busy, isBusy: busy }, 'Test connection')
          ),
          !f.meta_test_event_code ? el('p', { className: 'description' }, 'Test connection needs a test event code.') : null
        )
      )
    );
  }

  /* ------------------------------------------------------------------ */
  /* Bot protection + Alerts                                             */
  /* ------------------------------------------------------------------ */

  function BotCard(props) {
    var f = props.form;
    return el(C.Card, null,
      el(C.CardHeader, null, el('strong', null, 'Bot protection (Cloudflare Turnstile)')),
      el(C.CardBody, null,
        el(VStack, null,
          el('div', { className: 'nr-grid' },
            el(C.TextControl, {
              label: 'Site key',
              value: f.turnstile_site_key,
              onChange: function (v) { props.setField('turnstile_site_key', v); },
              __nextHasNoMarginBottom: true
            }),
            el(SecretField, {
              key: 'ts-secret-' + (props.state.secrets.turnstile_secret_key.hint || '') + props.state.secrets.turnstile_secret_key.source,
              label: 'Secret key',
              info: props.state.secrets.turnstile_secret_key,
              value: f.turnstile_secret_key,
              onChange: function (v) { props.setField('turnstile_secret_key', v); }
            })
          )
        )
      )
    );
  }

  /* ------------------------------------------------------------------ */
  /* Form look: wording + two colours, with a live preview               */
  /* ------------------------------------------------------------------ */

  var SWATCHES = [
    { name: 'News N’ Roses red', color: '#cc0000' },
    { name: 'Deep red', color: '#a30000' },
    { name: 'Black', color: '#111111' },
    { name: 'Charcoal', color: '#333333' },
    { name: 'White', color: '#ffffff' }
  ];

  function FormPreview(props) {
    var style = { '--nr-accent': props.accent, '--nr-accent-ink': props.ink };
    return el('div', { className: 'nr-signup nr-signup--inline ' + (props.dark ? 'nr-signup--dark' : 'nr-signup--light'), style: style },
      el('div', { className: 'nr-signup__row' },
        el('input', { className: 'nr-signup__input', type: 'email', placeholder: props.placeholder, readOnly: true, tabIndex: -1, 'aria-hidden': true }),
        el('button', { className: 'nr-signup__button', type: 'button', tabIndex: -1, 'aria-hidden': true },
          el('span', { className: 'nr-signup__button-text' }, props.button))
      )
    );
  }

  /** The shortcode with a Copy button, plus the few per-form options. */
  function ShortcodeBox() {
    var code = '[nr_signup location="subscribe-page"]';
    var _copied = useState(false), copied = _copied[0], setCopied = _copied[1];

    function copy() {
      function done() { setCopied(true); setTimeout(function () { setCopied(false); }, 2000); }
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(code).then(done, function () {});
      } else {
        var t = document.createElement('textarea');
        t.value = code;
        document.body.appendChild(t);
        t.select();
        try { document.execCommand('copy'); done(); } catch (e) { /* ignore */ }
        document.body.removeChild(t);
      }
    }

    var options = [
      ['location="footer"', 'label in the Signups list'],
      ['theme="dark"', 'dark backgrounds'],
      ['redirect="none"', 'no redirect'],
      ['placeholder="…" button="…" accent="#000000"', 'this form only']
    ];

    return el('div', { className: 'nr-shortcode' },
      el('div', { className: 'nr-shortcode__head' },
        el('strong', null, 'Shortcode')
      ),
      el('div', { className: 'nr-shortcode__code' },
        el('code', null, code),
        el(C.Button, { variant: 'secondary', size: 'compact', icon: copied ? 'yes' : 'admin-page', onClick: copy }, copied ? 'Copied' : 'Copy')
      ),
      el('details', { className: 'nr-shortcode__more' },
        el('summary', null, 'Options'),
        el('ul', null, options.map(function (o) {
          return el('li', { key: o[0] }, el('code', null, o[0]), ' — ', o[1]);
        }))
      )
    );
  }

  function FormCard(props) {
    var f = props.form;
    var d = props.state.form_defaults || {};
    var placeholder = f.form_placeholder || d.form_placeholder;
    var button = f.form_button || d.form_button;
    var accent = f.form_accent || d.form_accent;
    var ink = f.form_button_ink || d.form_button_ink;

    // Compact colour choice: preset swatches + the browser's own colour picker.
    function colour(label, key, help) {
      var current = (f[key] || d[key] || '#000000').toLowerCase();
      return el(C.BaseControl, { label: label, __nextHasNoMarginBottom: true },
        el('div', { className: 'nr-color' },
          SWATCHES.map(function (s) {
            var on = current === s.color;
            return el('button', {
              key: s.color,
              type: 'button',
              className: 'nr-color__swatch' + (on ? ' is-selected' : ''),
              style: { background: s.color },
              title: s.name,
              'aria-label': s.name,
              'aria-pressed': on,
              onClick: function () { props.setField(key, s.color === d[key] ? '' : s.color); }
            });
          }),
          el('label', { className: 'nr-color__custom', title: 'Pick any colour' },
            el('input', {
              type: 'color',
              value: current,
              onChange: function (e) { props.setField(key, e.target.value === d[key] ? '' : e.target.value); }
            }),
            'Custom'
          ),
          el('code', { className: 'nr-color__hex' }, current.toUpperCase()),
          f[key] ? el(C.Button, { variant: 'link', onClick: function () { props.setField(key, ''); } }, 'Reset') : null
        )
      );
    }

    return el(C.Card, null,
      el(C.CardHeader, null, el('strong', null, 'Form')),
      el(C.CardBody, null,
        el(VStack, { spacing: 5 },
          el(ShortcodeBox),
          el('div', { className: 'nr-preview' },
            el('div', { className: 'nr-preview__light' }, el(FormPreview, { placeholder: placeholder, button: button, accent: accent, ink: ink })),
            el('div', { className: 'nr-preview__dark' }, el(FormPreview, { placeholder: placeholder, button: button, accent: accent, ink: ink, dark: true }))
          ),
          el('div', { className: 'nr-grid' },
            el(C.TextControl, {
              label: 'Placeholder text',
              value: f.form_placeholder,
              placeholder: d.form_placeholder,
              onChange: function (v) { props.setField('form_placeholder', v); },
              __nextHasNoMarginBottom: true
            }),
            el(C.TextControl, {
              label: 'Button text',
              value: f.form_button,
              placeholder: d.form_button,
              onChange: function (v) { props.setField('form_button', v); },
              __nextHasNoMarginBottom: true
            })
          ),
          el('div', { className: 'nr-grid' },
            colour('Main colour', 'form_accent'),
            colour('Button text colour', 'form_button_ink')
          )
        )
      )
    );
  }

  function AfterSignupCard(props) {
    var url = props.form.redirect_url || '';
    return el(C.Card, null,
      el(C.CardHeader, null, el('strong', null, 'After signup')),
      el(C.CardBody, null,
        el(VStack, null,
          el(C.TextControl, {
            label: 'Redirect URL',
            type: 'url',
            value: url,
            placeholder: 'https://www.newsnroses.com/thank-you/?email={email}',
            onChange: function (v) { props.setField('redirect_url', v); },
            help: '{email} is replaced with the subscriber\u2019s email.',
            __nextHasNoMarginBottom: true
          }),
        )
      )
    );
  }

  function AlertsCard(props) {
    return el(C.Card, null,
      el(C.CardHeader, null, el('strong', null, 'Alerts')),
      el(C.CardBody, null,
        el(C.TextControl, {
          label: 'Alert email',
          type: 'email',
          value: props.form.alert_email,
          placeholder: props.state.effective.admin_email,
          onChange: function (v) { props.setField('alert_email', v); },
          __nextHasNoMarginBottom: true
        })
      )
    );
  }

  /* ------------------------------------------------------------------ */
  /* App                                                                 */
  /* ------------------------------------------------------------------ */

  function formFrom(state) {
    return Object.assign({}, state.settings, { meta_access_token: '', turnstile_secret_key: '' });
  }

  /**
   * Left-hand menu: one page per category. status() returns [text, tone]
   * for the small line under each name (tone: ok | warn | bad | muted).
   */
  var PANELS = [
    { id: 'beehiiv', label: 'Beehiiv', icon: 'email-alt', Card: BeehiivCard,
      status: function (s) { return s.beehiiv.connected ? ['Connected', 'ok'] : ['Not connected', 'bad']; } },
    { id: 'meta', label: 'Meta', icon: 'chart-line', Card: MetaCard,
      status: function (s, f) {
        if (!f.meta_enabled) return ['Off', 'muted'];
        return f.meta_test_event_code ? ['Test mode', 'warn'] : ['On', 'ok'];
      } },
    { id: 'after', label: 'After signup', icon: 'migrate', Card: AfterSignupCard,
      status: function (s, f) { return f.redirect_url ? ['Redirects to a page', 'ok'] : ['Shows a message', 'muted']; } },
    { id: 'bots', label: 'Bot protection', icon: 'shield', Card: BotCard,
      status: function (s, f) {
        return f.turnstile_site_key && s.secrets.turnstile_secret_key.set ? ['Turnstile on', 'ok'] : ['Honeypot only', 'muted'];
      } },
    { id: 'alerts', label: 'Alerts', icon: 'bell', Card: AlertsCard,
      status: function (s, f) { return [f.alert_email || s.effective.admin_email || 'Admin email', 'muted']; } },
    { id: 'form', label: 'Form', icon: 'admin-appearance', Card: FormCard,
      status: function (s, f) {
        return f.form_placeholder || f.form_button || f.form_accent || f.form_button_ink ? ['Customized', 'ok'] : ['Default look', 'muted'];
      } }
  ];

  function panelFromHash() {
    var id = (window.location.hash || '').replace('#', '');
    for (var i = 0; i < PANELS.length; i++) {
      if (PANELS[i].id === id) return id;
    }
    return PANELS[0].id;
  }

  function App() {
    var _state = useState(null), state = _state[0], setState = _state[1];
    var _form = useState(null), form = _form[0], setForm = _form[1];
    var _err = useState(null), loadError = _err[0], setLoadError = _err[1];
    var _saving = useState(false), saving = _saving[0], setSaving = _saving[1];
    var _msg = useState(null), message = _msg[0], setMessage = _msg[1];
    var _dirty = useState(false), dirty = _dirty[0], setDirty = _dirty[1];
    var _tab = useState(panelFromHash), tab = _tab[0], setTab = _tab[1];

    useEffect(function () {
      call('/settings')
        .then(function (s) { setState(s); setForm(formFrom(s)); })
        .catch(function (e) { setLoadError(errorText(e)); });
    }, []);

    // Warn before leaving the page with unsaved changes.
    useEffect(function () {
      if (!dirty) return undefined;
      function warn(e) { e.preventDefault(); e.returnValue = ''; }
      window.addEventListener('beforeunload', warn);
      return function () { window.removeEventListener('beforeunload', warn); };
    }, [dirty]);

    function select(id) {
      setTab(id);
      setMessage(null);
      if (window.history && window.history.replaceState) {
        window.history.replaceState(null, '', '#' + id);
      }
    }

    if (loadError) return el(C.Notice, { status: 'error', isDismissible: false }, loadError);
    if (!state || !form) return el(C.Spinner);

    function setField(key, value) {
      setForm(Object.assign({}, form, (function () { var o = {}; o[key] = value; return o; })()));
      setDirty(true);
    }

    // Beehiiv actions update the connection without touching unsaved edits elsewhere.
    function onBeehiivState(next) {
      setState(next);
    }

    function save() {
      setSaving(true);
      setMessage(null);
      call('/settings', 'POST', form)
        .then(function (r) {
          setState(r.state);
          setForm(formFrom(r.state));
          setDirty(false);
          setMessage(r.errors && r.errors.length
            ? { status: 'warning', text: 'Saved, except: ' + r.errors.join(' ') }
            : { status: 'success', text: 'Settings saved.' });
        })
        .catch(function (e) { setMessage({ status: 'error', text: errorText(e) }); })
        .then(function () { setSaving(false); });
    }

    var cardProps = { state: state, form: form, setField: setField, onState: onBeehiivState };
    var current = PANELS.filter(function (p) { return p.id === tab; })[0] || PANELS[0];

    var nav = el('nav', { className: 'nr-nav', 'aria-label': 'Settings sections' },
      PANELS.map(function (p) {
        var st = p.status(state, form);
        var active = p.id === current.id;
        return el('button', {
          key: p.id,
          type: 'button',
          className: 'nr-nav__item' + (active ? ' is-active' : ''),
          'aria-current': active ? 'page' : undefined,
          onClick: function () { select(p.id); }
        },
          el('span', { className: 'dashicons dashicons-' + p.icon, 'aria-hidden': true }),
          el('span', { className: 'nr-nav__text' },
            el('span', { className: 'nr-nav__label' }, p.label),
            el('span', { className: 'nr-nav__status is-' + st[1] }, st[0])
          )
        );
      })
    );

    return el('div', { className: 'nr-settings nr-layout' },
      nav,
      el('div', { className: 'nr-panel' },
        el(current.Card, Object.assign({ key: current.id }, cardProps)),
        el('div', { className: 'nr-panel__footer' },
          el(Msg, { message: message }),
          el(HStack, null,
            el(C.Button, { variant: 'primary', onClick: save, disabled: saving || !dirty, isBusy: saving }, 'Save settings'),
            dirty ? el('span', { className: 'nr-unsaved' }, 'Unsaved changes') : null
          )
        )
      )
    );
  }

  function mount() {
    var root = document.getElementById('nr-signup-settings-root');
    if (!root) return;
    if (wp.element.createRoot) {
      wp.element.createRoot(root).render(el(App));
    } else {
      wp.element.render(el(App), root);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
  } else {
    mount();
  }
})(window.wp, window.nrSignupAdmin);
