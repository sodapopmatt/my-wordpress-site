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
    var where = info.source === 'constant' ? 'Set in wp-config.php.'
      : info.source === 'legacy' ? 'Saved in the old NR Meta plugin and used from there.'
      : 'Saved.';

    if (locked) {
      return el(C.BaseControl, { label: props.label, help: props.help ? where + ' ' + props.help : where, __nextHasNoMarginBottom: true },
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
        help: info.set ? 'Type the new value, then Save settings. Cancel keeps the saved one.' : (props.help || 'Not set.'),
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
        b.source === 'legacy' ? el('p', { className: 'description' }, 'Using the API key saved in the old NR Beehiiv plugin.') : null,
        b.source === 'constant' ? el('p', { className: 'description' }, 'The API key is set in wp-config.php.') : null,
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
          help: 'Found in your Beehiiv dashboard URL. It starts with pub_',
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

    var pixelHelp = eff.meta_pixel_source === 'legacy' && !f.meta_pixel_id
      ? 'Using ' + eff.meta_pixel_id + ' from the old NR Meta plugin.'
      : 'Events Manager → Data sources → your Pixel.';

    var graphHelp = (eff.meta_graph_source === 'legacy' && !f.meta_graph_version
      ? 'Using ' + eff.meta_graph_version + ' from the old NR Meta plugin. '
      : (!f.meta_graph_version ? 'Using ' + eff.meta_graph_version + '. ' : '')) +
      "Meta retires each version about two years after release, so check the current one in Meta's changelog.";

    return el(C.Card, null,
      el(C.CardHeader, null, el('strong', null, 'Meta (Pixel + Conversions API)')),
      el(C.CardBody, null,
        el(VStack, null,
          el(Msg, { message: message }),
          f.meta_test_event_code
            ? el(C.Notice, { status: 'warning', isDismissible: false }, 'Test event code is set: server conversions only show in Meta Test Events. Clear it before going live.')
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
              help: pixelHelp,
              __nextHasNoMarginBottom: true
            }),
            el(C.TextControl, {
              label: 'Graph API version',
              value: f.meta_graph_version,
              placeholder: eff.meta_graph_version,
              onChange: function (v) { props.setField('meta_graph_version', v); },
              help: graphHelp,
              __nextHasNoMarginBottom: true
            })
          ),
          el(SecretField, {
            key: 'meta-token-' + (state.secrets.meta_access_token.hint || '') + state.secrets.meta_access_token.source,
            label: 'Conversions API access token',
            info: state.secrets.meta_access_token,
            value: f.meta_access_token,
            onChange: function (v) { props.setField('meta_access_token', v); },
            help: 'Use a System User token.'
          }),
          el(C.TextControl, {
            label: 'Test event code',
            value: f.meta_test_event_code,
            onChange: function (v) { props.setField('meta_test_event_code', v); },
            help: 'From Events Manager → Test events. Leave blank in production.',
            __nextHasNoMarginBottom: true
          }),
          el(C.ToggleControl, {
            label: 'Limited Data Use (CCPA)',
            help: 'Meta applies California privacy restrictions to California visitors.',
            checked: !!f.meta_ldu,
            onChange: function (v) { props.setField('meta_ldu', v); },
            __nextHasNoMarginBottom: true
          }),
          el(HStack, null,
            el(C.Button, { variant: 'secondary', onClick: test, disabled: busy, isBusy: busy }, 'Test connection')
          ),
          el('p', { className: 'description' }, f.meta_test_event_code
            ? 'Test connection sends one event named “NR Signup connection test” with your test code. It only appears in Events Manager → Test events, never as a conversion.'
            : 'Tip: enter a Test event code first. Test connection then sends one test event (only visible under Test events), which is the surest check that the token and Pixel ID work.')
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
          el('p', { className: 'description' }, 'Optional. Without it the form still uses a hidden honeypot and a rate limit. Keys are free at dash.cloudflare.com → Turnstile.'),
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

  function AfterSignupCard(props) {
    var url = props.form.redirect_url || '';
    var example = url ? url.split('{email}').join(encodeURIComponent('reader@example.com')) : '';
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
            help: 'Where to send readers after they subscribe. Leave blank to show the success message in place. '
              + '{email} is replaced with the address they typed. A single form can override this with redirect="…" or redirect="none".',
            __nextHasNoMarginBottom: true
          }),
          example ? el('p', { className: 'description' }, 'Example: ', el('code', null, example)) : null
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
          help: 'Where to send an email if signups can’t reach Beehiiv or Meta (at most one per problem per hour). Defaults to the site admin email.',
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

  function App() {
    var _state = useState(null), state = _state[0], setState = _state[1];
    var _form = useState(null), form = _form[0], setForm = _form[1];
    var _err = useState(null), loadError = _err[0], setLoadError = _err[1];
    var _saving = useState(false), saving = _saving[0], setSaving = _saving[1];
    var _msg = useState(null), message = _msg[0], setMessage = _msg[1];
    var _dirty = useState(false), dirty = _dirty[0], setDirty = _dirty[1];

    useEffect(function () {
      call('/settings')
        .then(function (s) { setState(s); setForm(formFrom(s)); })
        .catch(function (e) { setLoadError(errorText(e)); });
    }, []);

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

    var cardProps = { state: state, form: form, setField: setField };

    return el('div', { className: 'nr-settings' },
      el(VStack, { spacing: 5 },
        el(BeehiivCard, Object.assign({}, cardProps, { onState: onBeehiivState })),
        el(MetaCard, cardProps),
        el(AfterSignupCard, cardProps),
        el(BotCard, cardProps),
        el(AlertsCard, cardProps),
        el(Msg, { message: message }),
        el(HStack, null,
          el(C.Button, { variant: 'primary', onClick: save, disabled: saving || !dirty, isBusy: saving }, 'Save settings'),
          dirty ? el('span', { className: 'nr-unsaved' }, 'Unsaved changes') : null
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
