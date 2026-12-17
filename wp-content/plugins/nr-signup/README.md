# NNR Signup

The News N' Roses newsletter signup form. One plugin replaces the Forminator signup form,
*NR Beehiiv Forminator* and *NR Meta Forminator*.

## How a signup flows

1. The reader submits `[nr_signup]`. With JavaScript it posts to `POST /wp-json/nr/v1/signup`.
   Without JavaScript, or if the script is delayed, it posts to `admin-post.php` and the page reloads with the result.
2. The server checks the email, the honeypot, Cloudflare Turnstile (optional) and an
   8-per-10-minutes-per-IP rate limit. It then saves the signup **before calling anything external**.
   The email check runs in the browser first (instant, nothing sent) and again on the server, with the same
   rules: broken format, misplaced dots (`g.mail.com`), near-misses of known providers (`gmial.com`,
   `sncglobal.net`, `earthink.net`) and wrong endings (`gmail.net`, `earthlink.com`, `gmail.com.com`).
   The rules live in `NR_Signup_Context` (`EMAIL_ENDINGS`, `EMAIL_REAL_NAMES`, ...).
   When the bot check doesn't pass, the signup's Details start with why: the browser reports whether
   Cloudflare's check never loaded, errored, expired or was too slow, plus timing and whether it was the
   Facebook/Instagram in-app browser. "No browser details" means it was sent without the page's script.
   The reasons never change the outcome, but a signup with no ticket **and** no browser details is refused
   (`verification_failed`), as is one with no user agent: that is a script posting to the endpoint directly,
   not a reader. Real browsers where the check fails to load still send details, so they are accepted.
   Every refusal (no ticket, no user agent, failed check, honeypot, rate limit) is listed on
   **NNR Signup → Blocked**: email typed, why, city/country/IP, user agent. It keeps the last 300 for
   up to 30 days in the `nr_signup_blocked` option and is never sent anywhere.
3. Beehiiv lookup (`/subscriptions/by_email`) → subscribe → classify:
   `new` · `reactivated` (was unsubscribed) · `existing` · `unknown`.
4. Only `new`/`reactivated` signups that passed the bot check get a server `CompleteRegistration`
   (Conversions API). Only these return `{ fire: true, event_id }`, and the browser then fires the Pixel
   with that same `event_id`. Meta merges the two events into one conversion.
5. If Beehiiv said the address was already `active`, the reader sees "You're already subscribed" with tips
   for finding the emails, and is not redirected. Any other status (unconfirmed, invalid, unsubscribed,
   lookup failed) gets the normal success message and redirect.
6. If Beehiiv or Meta fail, the reader still sees success. The signup retries in the background
   (1 min, 5 min, 15 min, 1 h, 4 h, 12 h) through Action Scheduler (or WP-Cron if WooCommerce is off).
   If it still fails, an alert email is sent.

The same email submitted twice within 60 seconds (double-click, automatic retry) counts once. After that every submission goes to Beehiiv, which decides whether it is new.

## Setup

1. Activate **NNR Signup**. Its settings start with the values from the old NR Beehiiv / NR Meta plugins.
2. **NNR Signup → Settings**: check the Graph API version. Optionally add Turnstile keys.
   Secrets can live in `wp-config.php` instead:
   `NR_SIGNUP_BEEHIIV_API_KEY`, `NR_SIGNUP_META_ACCESS_TOKEN`, `NR_SIGNUP_TURNSTILE_SECRET_KEY`.
3. Cloudflare → Rules → Managed Transforms → turn on **Add visitor location headers**
   (city/zip for Beehiiv and Meta; replaces ip-api.com).
4. Put the form on a page: the WPBakery element **NNR Signup Form**, or the shortcode

   ```
   [nr_signup location="subscribe-page"]
   ```

   Options: `button`, `placeholder`, `fineprint`, `success_title`, `success_text`, `already_title`, `already_text`, `location`,
   `layout="inline|stacked"`, `theme="light|dark"`, `accent="#cc0000"`, `redirect="https://…"`.
5. **NNR Signup → Signups** shows each signup, its result, what was sent to Meta, and a health check.

## Tests

```
php wp-content/plugins/nr-signup/tests/run.php
cd wp-content/plugins/nr-signup/tests && npm install && npm test
```

Both run offline. They also run in the deploy workflow, and a failure stops the deploy.
`tests/` is never uploaded to the server.
