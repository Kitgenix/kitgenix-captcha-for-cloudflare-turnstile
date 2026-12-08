=== Kitgenix CAPTCHA for Cloudflare Turnstile ===
Contributors: kitgenix
Donate link: https://www.paypal.com/donate/?hosted_button_id=KALF36K6JJ9B2
Tags: cloudflare turnstile, captcha, anti spam, woocommerce, form security
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 2.3.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Add Cloudflare Turnstile to WordPress, WooCommerce and popular forms with server-side verification and anti-spam controls.

== Description ==

**Kitgenix CAPTCHA for Cloudflare Turnstile** adds Cloudflare Turnstile CAPTCHA and anti-spam protection to WordPress, WooCommerce and a wide range of form, membership, community and ecommerce plugins. Every Turnstile token is verified server-side with Cloudflare before a protected action is accepted, so the widget is never just decoration.

It helps cut automated login attempts, fake registrations, comment spam, card testing and unwanted form submissions, using Cloudflare's privacy-friendly Turnstile challenge instead of a traditional image CAPTCHA. Settings, diagnostics and metrics live inside WordPress. The only service needed for the CAPTCHA is Cloudflare Turnstile itself, with no Kitgenix proxy in between.

The plugin can also decide how hard to challenge each visitor, score submissions for spam, check passwords against known breaches, add two-factor authentication and passkeys, show your Cloudflare security events in wp-admin, deploy edge rules to your Cloudflare zone, and manage settings across a fleet of sites. Each of these is optional and off until you turn it on.

Learn more about Kitgenix WordPress plugins at [Kitgenix](https://kitgenix.com/).

= Supported Integrations =

* WordPress login, registration, lost password, password reset and comments.
* Custom login forms built with `wp_login_form()`.
* WooCommerce login, registration, lost password, checkout (classic and Blocks) and account forms.
* WooCommerce Pay for Order links, controlled separately from checkout.
* Easy Digital Downloads.
* Elementor Pro Forms and Elementor Atomic Forms.
* Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Formidable Forms, Forminator, Ninja Forms, Jetpack Forms, JetFormBuilder and Kadence Forms.
* MailPoet.
* bbPress, BuddyPress and wpDiscuz.
* Ultimate Member, MemberPress and Paid Memberships Pro.

Each integration loads only when its plugin is active and uses that plugin's own display and validation hooks.

= Server-Side Verification =

When a protected form is submitted, the plugin sends the Turnstile token to Cloudflare's Siteverify endpoint through the WordPress HTTP API, and only allows the action if Cloudflare confirms it. The latest result, error codes and response time are kept for diagnostics.

= Safe Setup =

Login, registration and other account forms are only protected once you have verified your Site Key and Secret Key, so a broken key pair cannot lock you or your customers out. Keys can also be set with environment variables or constants, keeping the secret out of the database.

= Replay Protection and Honeypot =

Optional replay protection stores a short-lived hash of each accepted token, so the same token cannot be used twice. An optional hidden honeypot field catches simple bots that fill in fields visitors never see. Whitelisting rules (and a developer filter) let trusted requests skip the challenge.

= Trusted Proxies and Visitor IPs =

Behind Cloudflare, another reverse proxy or a load balancer, forwarding headers are only trusted from the proxies you configure, so visitors cannot spoof their IP address. You can also choose whether the visitor IP is sent to Cloudflare with each verification.

= Widget Appearance =

Set a default theme, size, appearance and language, then override them per integration, and choose the placement where an integration offers more than one. The `[kitgenix_turnstile]` shortcode shows the widget in custom forms, but your form handler must still verify the token server-side.

= Diagnostics and Reporting =

Diagnostics cover configuration and verification health, pass and fail counts, response times, recent events and per-integration metrics, and Site Health shows configuration or connection problems. Developer Mode adds troubleshooting detail.

Challenge performance reporting on the Log tab shows how fast Cloudflare answers (average, 95th percentile, slow and slowest responses), which forms are failing more checks than before, daily charts, top error codes and a CSV export for the last 7, 14 or 30 days. Only daily counts, response times and error codes are kept, for 60 days.

Settings can be exported and imported between sites.

= Adaptive Risk-Based Challenges =

The optional risk engine (Protection → Adaptive Risk) scores each visitor from 0 to 100 and picks how to challenge them:

* **Low risk:** Turnstile runs, but only appears if Cloudflare needs the visitor to interact.
* **Medium risk:** your normal Turnstile widget.
* **High risk:** a second "step-up" widget, such as one set to Managed mode in Cloudflare. Without step-up keys, the normal widget is used.
* **Very high risk (optional):** the submission is blocked before Cloudflare is contacted.
* **Trusted returning visitors (optional):** after several successful checks, a signed cookie lets the browser skip Turnstile on contact, comment and similar forms. Login, registration, password and membership forms are never skipped.

Signals include recent failures and honeypot trips from the visitor's IP address and network, submission speed, missing or automated browser headers, Tor exit traffic, and countries you mark as high-risk or trusted. Country and Tor signals need "Trust Cloudflare/Proxy Headers" on, with Cloudflare as a trusted proxy. Failures raise the score and passes lower it. Counters last 24 hours and are keyed by a one-way hash of the IP address.

= Content Spam Protection =

Turnstile proves a real browser sent the form, not that the content is wanted. The optional spam layer (Protection → Content Spam) runs after Turnstile passes and checks for disposable email domains (a bundled list plus your own, with an allowlist), too many links, your keywords (and optionally WordPress's Disallowed Comment Keys), too many submissions in a short time, and a blocklist of IPs, CIDR ranges, emails and email domains. Choose "Log only" or "Block". Comments can be sent to spam, held for moderation or rejected. Every match is logged with its reason.

= Breached Password Protection =

Optionally check passwords against Have I Been Pwned's database of breached passwords. Only the first five characters of the password's SHA-1 hash leave your server, with response padding. The password is never sent.

* **Notify:** users who sign in with a breached password see a wp-admin warning.
* **Require reset:** the sign-in is refused and a reset email is sent.
* Profile, password-reset and WooCommerce account forms can refuse breached passwords.
* An admin report lists affected accounts, with a one-click forced reset.

Each password is checked at most once every 30 days. If the service can't be reached, sign-in is allowed.

= Two-Factor Authentication and Passkeys =

Add a second sign-in step for any role (Protection → Two-Factor & Passwords):

* Authenticator apps (TOTP), set up with a QR code generated on your own server.
* Passkeys and security keys (WebAuthn), as a second factor or a password-free "Sign in with a passkey" button.
* Ten single-use backup codes.
* Required roles with a grace period.
* Optional "remember this device" for up to 90 days.
* Five attempts per sign-in, and optional blocking of XML-RPC password sign-in for 2FA users.
* WooCommerce My Account and other front-end logins go through the second step too.

Administrators can see who uses 2FA in the Users list and reset a user who has lost their device.

= Cloudflare Security Dashboard and Edge Rules =

Connect a Cloudflare API token (Cloudflare tab) to see what Cloudflare stopped before it reached WordPress: blocks, challenges, solve rate, an hourly chart, and the top actions, sources, countries, networks and paths for the last 24 hours or 7 days, plus recent events.

With a token that can edit your zone's WAF, the plugin can deploy recommended rules to your zone: block `xmlrpc.php`, block REST API and `?author=` username enumeration for logged-out visitors, rate-limit logins, and optionally add a Managed Challenge on `wp-login.php`. Rules are scoped to this site, clearly labelled, and can be rolled back one at a time or all at once. Rules you created yourself are never touched.

= Agency and Multisite Fleet Management =

Manage Turnstile settings across many sites from one hub (Advanced → Agency & Fleet):

* Pair sites with a one-time code. Every request is signed with a per-site secret, protected against replay and sent over HTTPS.
* Push any mix of settings groups (keys, display, integrations, security, risk, spam, breached passwords, two-factor policy) to some or all sites.
* Give a site its own keys, or exclude it from any group.
* See each site's version, protection state and recent check counts.
* On multisite, push to every site in the network without pairing.

Each site decides whether it accepts fleet management and whether the hub may change its keys.

= Shared API and Performance =

Other Kitgenix plugins, such as Order Tracking, Document Manager and Affiliate Link Manager, can reuse this plugin's client IP, country lookup, risk assessment, verification, widget and spam check through small `kitgenix_turnstile_*()` functions (see the FAQ).

The Cloudflare script loads only where a widget may be needed, and is never loaded twice. Admin code does not run on public form requests.

= Common Uses =

* Protect login and registration from bots and credential attacks.
* Stop spam sign-ups, comments and contact form submissions.
* Protect WooCommerce checkout, accounts and Pay for Order links from abuse and card testing.
* Secure administrator accounts with 2FA, passkeys and breached-password checks.
* Harden your Cloudflare edge without leaving WordPress.
* Roll out one Turnstile configuration across every client site.

== Installation ==

1. Upload the plugin through **Plugins → Add New → Upload Plugin**, or install it from the WordPress.org Plugin Directory.
2. Activate **Kitgenix CAPTCHA for Cloudflare Turnstile**.
3. Create a Turnstile widget in your Cloudflare account and copy its Site Key and Secret Key.
4. Open the plugin settings from the Kitgenix menu in wp-admin.
5. Enter the Site Key and Secret Key and run the setup verification test.
6. Enable only the integrations and forms you want to protect.
7. Test the protected forms while logged out and, where relevant, through checkout/account flows.

A Cloudflare account and Turnstile key pair are required. Your website does not need to use Cloudflare's CDN or proxy service to use Turnstile.

== Frequently Asked Questions ==

= What is Cloudflare Turnstile? =

Cloudflare Turnstile is a CAPTCHA alternative that runs a challenge in the visitor's browser and produces a token. The token must then be validated server-side before the protected action is accepted.

= Do I need to use Cloudflare DNS or the Cloudflare CDN? =

No. Turnstile can be used on a WordPress site even when the site's traffic is not proxied through Cloudflare.

= Do I need a Cloudflare account? =

Yes. You need a Cloudflare account and a Turnstile Site Key / Secret Key pair.

= Does the plugin verify Turnstile on the server? =

Yes. Supported integrations validate the token with Cloudflare's Siteverify endpoint before accepting the protected submission, unless Developer Mode or the relevant per-integration Test Mode is intentionally configured to warn rather than block.

= Which WordPress forms can it protect? =

Native WordPress login, registration, lost/reset password and comment forms are supported. The plugin also supports WooCommerce, Easy Digital Downloads, Elementor Pro Forms, Elementor Atomic Forms, Contact Form 7, WPForms, Fluent Forms, Formidable Forms, Forminator, Gravity Forms, JetFormBuilder, Jetpack Forms, Kadence Forms, Ninja Forms and several membership/community plugins.

= Does it support WooCommerce Checkout Blocks? =

Yes. The plugin can render Turnstile in block-based checkout and validates the token server-side during the WooCommerce Store API checkout request.

= Can I protect WooCommerce "Pay for order" links? =

Yes. Enable **Pay for Order Form** under Integrations → WooCommerce. It is independent of the checkout toggles, so you can protect order-payment links (for example the "Customer payment page" link or failed-payment retries) with or without protecting the normal checkout. The token is verified before WooCommerce passes the payment to the gateway.

= Can I see how fast Cloudflare verification is? =

Yes. The **Challenge performance** section on the Log tab reports Cloudflare Siteverify response times and per-form unsuccessful-check trends for the last 7, 14 or 30 days. Only aggregate numbers and Cloudflare error codes are stored; no submitted personal data is kept.

= Does it support WooCommerce HPOS? =

Yes. The plugin declares HPOS compatibility and uses WooCommerce order CRUD methods for its Checkout Blocks verification metadata.

= Can I choose where the Turnstile widget appears? =

Yes. Automatic placement is available for supported integrations, and many integrations include a shortcode-only placement option. The `[kitgenix_turnstile]` shortcode can also render a widget manually.

= Can I use the shortcode on any custom form? =

The shortcode can render the widget, but an unsupported custom form still needs a server-side validation integration. Rendering a widget alone is not sufficient security.

= Can different forms use different Turnstile themes or sizes? =

Yes. Global theme, size and language settings can be overridden per integration.

= What does Developer Mode do? =

Developer Mode is warn-only. Failed verification is recorded but does not block the submission. Individual integrations can also be placed in Test Mode without putting the entire site into warn-only mode.

= What is replay protection? =

Replay protection helps reject a Turnstile token that has already been accepted or processed. This reduces the usefulness of captured or repeatedly submitted tokens.

= Does the plugin include a honeypot? =

Yes. The optional honeypot can reject simple automated submissions before Cloudflare Siteverify is contacted.

= Can I whitelist administrators or trusted visitors? =

The plugin can whitelist logged-in users, configured IP addresses/ranges and User-Agent strings. Whitelisted visitors do not need to complete Turnstile, and the frontend Turnstile script is skipped for them. Because User-Agent strings can be spoofed, the User-Agent whitelist only applies to page views (for example uptime monitors and crawlers) and never exempts a form submission from verification.

= Does it work behind Cloudflare or another reverse proxy? =

Yes. Proxy-aware IP detection is included. For security, forwarded headers are trusted only when proxy trust is enabled and the connecting proxy matches your configured trusted proxy list.

= Can I stop the visitor IP address being sent to Cloudflare Siteverify? =

Developers can return `false` from the `kitgenix_turnstile_send_remoteip` filter. See the External Services section for the default data flow.

= Can I store the Site Key and Secret Key outside the WordPress database? =

Yes. The plugin supports the `KITGENIX_CAPTCHA_FOR_CLOUDFLARE_TURNSTILE_SITE_KEY` and `KITGENIX_CAPTCHA_FOR_CLOUDFLARE_TURNSTILE_SECRET_KEY` constants and matching environment variables.

= Can I move settings between sites? =

Yes. Export settings to JSON and import them using Replace or Merge mode. Credentials are excluded by default unless you explicitly include them.

= Will adaptive risk let bots skip Turnstile? =

Only a browser that has already passed several Turnstile checks can skip it, and only on forms like contact forms and comments. The skip cookie is signed, tied to the browser and its network, and cancelled by any failed check. Login, registration, password-reset and membership forms always show Turnstile.

= Which Cloudflare API token permissions do I need? =

Create a custom token in Cloudflare (My Profile → API Tokens) limited to your site's zone. The security dashboard needs Zone → Zone → Read and Zone → Analytics → Read. Deploying edge rules also needs Zone → Zone WAF → Edit. The token is stored encrypted, or you can define it in `wp-config.php` as `KITGENIX_TURNSTILE_CF_API_TOKEN` (or as an environment variable of the same name).

= Can I undo the edge rules? =

Yes. Each rule can be rolled back on its own, or all at once, from the Cloudflare tab. Disconnecting the token keeps the record of deployed rules, so you can reconnect and roll them back later. Uninstalling the plugin does not remove rules from Cloudflare (it can no longer reach your zone at that point), so roll them back first if you no longer want them.

= Does the breached-password check send passwords to a third party? =

No. Only the first five characters of the password's SHA-1 hash are sent to Have I Been Pwned, which returns every breached hash starting with those characters (padded with decoys). The comparison happens on your server.

= What if a user loses their phone or passkey? =

They can sign in with one of their backup codes. An administrator can also use "Remove all two-factor methods for this user" on that user's profile screen, after which the user sets it up again.

= Is fleet pairing secure? =

A site only accepts pairing if you switch on "Allow a Fleet Hub to Manage This Site" there. Pairing uses a single-use code that expires after ten minutes, and failed attempts are rate-limited. After pairing, every request from the hub is signed with a secret unique to that site, must be recent, and can't be replayed. Pairing requires HTTPS. Each site can also refuse to let the hub change its Turnstile keys.

= Why is the widget not appearing? =

Check that the Site Key exists, the integration and relevant form toggle are enabled, the visitor is not whitelisted, and another plugin or optimisation rule is not blocking `https://challenges.cloudflare.com`. Also check the plugin's duplicate-loader warning and Site Health test.

= Why do I see expired, missing or replayed-token errors? =

Turnstile tokens are short-lived and single-use. Cached forms, back-button resubmissions, double-clicks, delayed JavaScript or submitting after a token has expired can all require a fresh Turnstile challenge.

= Which filters and actions can developers use? =

The shortcode is `[kitgenix_turnstile]` and the main settings are stored in the `kitgenix_captcha_for_cloudflare_turnstile_settings` option.

Script and display:

* `kitgenix_captcha_for_cloudflare_turnstile_script_url`
* `kitgenix_turnstile_freshness_ms`
* `kitgenix_turnstile_inline_style`

Verification:

* `kitgenix_turnstile_siteverify_url`
* `kitgenix_turnstile_siteverify_timeout`
* `kitgenix_turnstile_siteverify_sslverify`
* `kitgenix_turnstile_siteverify_http_args`
* `kitgenix_turnstile_send_remoteip`
* `kitgenix_turnstile_remote_ip`
* `kitgenix_turnstile_token_from_request`
* `kitgenix_turnstile_error_codes`
* `kitgenix_turnstile_error_message`
* `kitgenix_turnstile_replay_message`
* `kitgenix_turnstile_skip_wp_login_validation`

Replay protection:

* `kitgenix_turnstile_replay_ttl`

Whitelisting and proxy handling:

* `kitgenix_turnstile_is_whitelisted`
* `kitgenix_turnstile_trust_headers`
* `kitgenix_turnstile_trusted_proxies`

Operational alerts:

* `kitgenix_turnstile_alert_window_seconds`
* `kitgenix_turnstile_alert_failure_spike_min_failures`
* `kitgenix_turnstile_alert_failure_spike_failure_rate`
* `kitgenix_turnstile_alert_http_error_min_failures`

Developer logging action:

* `kitgenix_turnstile_dev_log`

The plugin also exposes context-specific error-message filtering through `kitgenix_captcha_for_cloudflare_turnstile_{context}_turnstile_error_message`.

Adaptive risk:

* `kitgenix_turnstile_risk_engine_enabled`
* `kitgenix_turnstile_risk_signals` – add, remove or re-weight risk signals
* `kitgenix_turnstile_risk_mode` – override the challenge mode chosen for a request
* `kitgenix_turnstile_risk_never_skip_integrations`
* `kitgenix_turnstile_verify_secret` – the secret key used for a siteverify call
* `kitgenix_turnstile_client_country`, `kitgenix_turnstile_client_asn`

Content spam:

* `kitgenix_turnstile_spam_reasons`
* `kitgenix_turnstile_spam_check_integration` – turn spam scoring off for one integration
* `kitgenix_turnstile_spam_message`
* `kitgenix_turnstile_disposable_domains`
* `kitgenix_turnstile_spam_blocklist`

Breached passwords and two-factor:

* `kitgenix_turnstile_pwned_api_url`, `kitgenix_turnstile_pwned_timeout`
* `kitgenix_turnstile_2fa_required` – decide per user whether 2FA is required
* `kitgenix_turnstile_totp_issuer`
* `kitgenix_turnstile_webauthn_rp_id`, `kitgenix_turnstile_webauthn_origins`

Cloudflare and fleet:

* `kitgenix_turnstile_cf_api_timeout`
* `kitgenix_turnstile_edge_rule_definitions` – adjust the edge rule catalogue (for example higher rate limits on paid plans)
* `kitgenix_turnstile_fleet_require_https`

Actions:

* `kitgenix_turnstile_verification_outcome` – `( $integration, $passed, $codes )` after every verification
* `kitgenix_turnstile_breached_password_login` – `( $user, $mode )`
* `kitgenix_turnstile_2fa_login` – `( $user )` after a successful second step
* `kitgenix_turnstile_fleet_applied` – `( $groups, $payload )` on a site receiving a fleet push

= Can other plugins use its verification and risk functions? =

Wrap calls in `function_exists()` so your plugin still works when this one is inactive.

* `kitgenix_turnstile_api_version()` – the API version string
* `kitgenix_turnstile_is_ready()` – whether a Site Key and Secret Key are configured
* `kitgenix_turnstile_get_client_ip()` – the visitor IP, honouring the trusted-proxy settings
* `kitgenix_turnstile_get_country()` – two-letter country code from Cloudflare (needs trusted proxy headers)
* `kitgenix_turnstile_assess_request( $context )` – risk score, level and signals
* `kitgenix_turnstile_is_request_risky( $threshold )`
* `kitgenix_turnstile_render_widget( $context )` – widget markup, including the honeypot and nonce
* `kitgenix_turnstile_verify( $token, $context )` – server-side verification, logged under `$context`
* `kitgenix_turnstile_last_error()` – the friendly message for the last failed verification
* `kitgenix_turnstile_check_spam( $fields )` – run the content-spam rules on an array of fields

REST routes:

* `GET /wp-json/kitgenix-turnstile/v1/risk` – the challenge mode for the current visitor (used by the front-end script, never cached)
* `POST /wp-json/kitgenix-turnstile/v1/fleet/pair` and the signed `fleet/status`, `fleet/apply` and `fleet/unpair` routes, used by fleet management

Constants:

* `KITGENIX_TURNSTILE_CF_API_TOKEN` – Cloudflare API token (also read from an environment variable of the same name)

= What does the plugin store on my site? =

The plugin stores its configuration in the WordPress database. Depending on enabled features it also stores local operational data such as setup-verification state, aggregate integration metrics, challenge performance aggregates, the recent event log and replay-protection transients.

Challenge performance aggregates (option `kitgenix_turnstile_performance`) hold, per day and per integration, only check counts, Siteverify response-time totals and buckets, and Cloudflare error-code counts. They contain no tokens, IP addresses, user agents or form contents, are deleted after 60 days, and can be reset from the Log tab.

The recent event log is limited to 50 events and contains operational fields such as time, integration, success/failure, error codes and Siteverify latency. It does not store raw form submissions, the raw Turnstile response token, the visitor's raw IP address or the request URL in that log.

The 2.3.0 features store the following, only when they are switched on:

* **Settings:** option `kitgenix_turnstile_security_settings` (adaptive risk, spam, breached-password, two-factor and fleet settings). The step-up secret key is stored encrypted.
* **Adaptive risk:** short-lived counters of failed, passed and honeypot-tripped checks per IP address and per network, kept for 24 hours and keyed by a keyed one-way hash (HMAC) of the address, not the address itself. A signed `kitgenix_ts_trust` cookie is set on browsers that earn trusted-visitor status.
* **Content spam:** per-visitor submission timestamps for the velocity check, kept for the configured window and keyed by a hash of the IP address. Any IP addresses or email addresses you add to the blocklist are stored in the settings.
* **Breached passwords:** user meta recording when an account's password was last checked and whether it was found in a breach. The password, and any part of its hash, are never stored.
* **Two-factor:** user meta holding the authenticator secret (encrypted), hashed backup codes, passkey public keys and a random passkey user handle. Cookies: `kitgenix_ts_2fa_pending` (10 minutes, during a front-end sign-in) and `kitgenix_ts_2fa_device` (only if "remember this device" is used).
* **Cloudflare:** option `kitgenix_turnstile_cloudflare` holds the API token (encrypted), the zone ID and name, and a record of deployed edge rules. Dashboard results are cached for five minutes.
* **Fleet:** option `kitgenix_turnstile_fleet` holds this site's fleet ID, paired sites or hub, and their shared secrets (encrypted).

All of this, including the user meta, is removed when the plugin is uninstalled. Edge rules deployed to Cloudflare are not, so roll them back first.

Turnstile itself is an external Cloudflare service and receives data when a widget is loaded and when the server validates a token. See **External Services**.

== Screenshots ==

1. WordPress login protected with Cloudflare Turnstile.
2. WordPress registration protected with Cloudflare Turnstile.
3. Cloudflare Turnstile on WooCommerce Classic Checkout.
4. Cloudflare Turnstile on WooCommerce Checkout Blocks / Store API checkout.
5. WooCommerce My Account login protection.
6. Turnstile protection on a contact form.
7. WPForms protected with Cloudflare Turnstile.
8. Elementor Pro Forms protected with Cloudflare Turnstile.
9. Site Key, Secret Key and setup-verification settings.
10. Security controls.

== External Services ==

The plugin connects to the following services. The optional ones are only used once you turn them on.

= Cloudflare Turnstile =

Cloudflare Turnstile is the CAPTCHA / bot-verification service that provides the plugin's core protection. A Cloudflare account and Turnstile Site Key / Secret Key are required.

When a protected widget is rendered, the visitor's browser loads Cloudflare Turnstile from:

`https://challenges.cloudflare.com/turnstile/v0/api.js`

The browser communicates with Cloudflare as part of the Turnstile challenge. As with normal web requests, Cloudflare can receive network/request information such as the visitor's IP address and browser/request metadata, and Turnstile evaluates browser signals to generate a verification token.

When a protected form is submitted, the WordPress server sends a POST request to:

`https://challenges.cloudflare.com/turnstile/v0/siteverify`

By default, that request contains:

* The configured Turnstile Secret Key
* The Turnstile response token
* The visitor IP address as Cloudflare's optional `remoteip` parameter when an address is available

The `remoteip` value can be disabled by developers with the `kitgenix_turnstile_send_remoteip` filter.

Cloudflare documentation: https://developers.cloudflare.com/turnstile/
Cloudflare Terms: https://www.cloudflare.com/website-terms/
Cloudflare Privacy Policy: https://www.cloudflare.com/privacypolicy/

= Cloudflare API (optional) =

Used only if you connect a Cloudflare API token on the Cloudflare tab. Requests go from your server to `https://api.cloudflare.com/client/v4/`, authenticated with your token, to:

* find the Cloudflare zone for this site's domain;
* read security events for the dashboard (GraphQL Analytics API), when an administrator opens it;
* create, update, list or delete the plugin's own WAF and rate-limiting rules on your zone, when an administrator deploys, refreshes or rolls them back.

No visitor data or form contents are sent. The dashboard receives event details Cloudflare already holds for your zone, including visitor IP addresses, countries, networks and request paths. These are shown to administrators and cached for five minutes, and are not otherwise stored.

Cloudflare API documentation: https://developers.cloudflare.com/api/
Cloudflare Terms: https://www.cloudflare.com/website-terms/
Cloudflare Privacy Policy: https://www.cloudflare.com/privacypolicy/

= Have I Been Pwned – Pwned Passwords (optional) =

Used only if Breached Password Protection is set to "Notify" or "Require reset". When a user signs in, or sets a password on a form that is checked, your server requests:

`https://api.pwnedpasswords.com/range/{first five characters of the password's SHA-1 hash}`

with the `Add-Padding` header. The password, its full hash, the username and the visitor's details are not sent. The service returns a list of hash suffixes, and the comparison is done on your server. A sign-in check is remembered for 30 days, or until the account's password changes.

Pwned Passwords: https://haveibeenpwned.com/Passwords
API documentation: https://haveibeenpwned.com/API/v3#PwnedPasswords
Terms of use: https://haveibeenpwned.com/API/v3#AcceptableUse
Privacy Policy: https://haveibeenpwned.com/Privacy

= Your own sites (fleet management, optional) =

Used only if you pair sites on the Agency & Fleet tab. The hub site sends requests to the paired sites' REST API (`/wp-json/kitgenix-turnstile/v1/fleet/…`) to pair, push the settings you choose (which can include Turnstile keys) and read their status. Paired sites only answer requests signed with their shared secret. No data is sent to Kitgenix or any other third party.

= WordPress.org Plugin API =

The shared Kitgenix Hub in wp-admin uses WordPress core's `plugins_api()` functionality to request public WordPress.org plugin-directory information such as plugin details, active-install counts, ratings and media.

These requests occur on Kitgenix administration screens. The plugin supplies WordPress.org plugin slugs to WordPress core; the outbound request itself is handled by WordPress and can include normal HTTP request metadata generated by WordPress. Responses are cached locally with WordPress transients to reduce repeat requests.

WordPress.org: https://wordpress.org/
WordPress.org Privacy Policy: https://wordpress.org/about/privacy/

= Google Fonts =

The Kitgenix administration stylesheet imports the Inter and Manrope font families from Google Fonts. This occurs on Kitgenix plugin administration screens, not as part of the Turnstile verification request itself.

Loading those font resources causes the administrator's browser to connect to Google-hosted domains such as `fonts.googleapis.com` and `fonts.gstatic.com`, which can receive normal request information such as IP address and browser headers.

Google Fonts: https://fonts.google.com/
Google Privacy Policy: https://policies.google.com/privacy
Google Terms: https://policies.google.com/terms

== Trademark Notice ==

Cloudflare and Cloudflare Turnstile are trademarks or services of Cloudflare, Inc. This plugin is independently developed by Kitgenix and is not affiliated with or endorsed by Cloudflare, Inc.

WordPress and WooCommerce trademarks belong to their respective owners. References are descriptive and identify supported integrations.

== Support Development ==

Kitgenix CAPTCHA for Cloudflare Turnstile is free software. If the plugin is useful to you, you can support continued maintenance and development through the Donate link shown on the WordPress.org plugin page.

More WordPress plugins and development resources are available from [Kitgenix](https://kitgenix.com/).

== Upgrade Notice ==

= 2.3.0 =
Adds optional adaptive risk challenges, content-spam filtering, breached-password checks, 2FA and passkeys, a Cloudflare dashboard, edge rules and fleet management, all off until enabled. Fixes Contact Form 7 and wpDiscuz submissions bypassing Turnstile. Recommended for all sites.

= 2.2.0 =
Security release: closes login and WooCommerce checkout CAPTCHA bypasses and stops the User-Agent whitelist exempting form submissions. Adds optional Pay for Order protection and challenge reporting. Recommended for all sites.

== Changelog ==

= 2.3.0 (8 December 2026) =

* New: Adaptive risk-based challenges (Protection → Adaptive Risk, off by default). Each visitor gets a 0–100 risk score from recent failures and honeypot trips (per IP address and network), submission speed and velocity, browser headers, Tor traffic and the countries you choose. Low risk renders Turnstile so it appears only when needed, high risk switches to an optional second "step-up" Turnstile widget, and very high risk can be blocked outright. Optionally, trusted returning visitors skip the challenge on non-account forms. Outcomes feed back into the score.
* New: Content spam layer (Protection → Content Spam, off by default), run after Turnstile passes: disposable email domains (bundled list plus your own, with an allowlist), link limits, keywords (optionally WordPress's Disallowed Comment Keys), per-visitor submission velocity and a blocklist of IPs, IP ranges, emails and email domains. Log-only or block, with spam/hold/reject handling for comments.
* New: Breached password protection using Have I Been Pwned's k-anonymity range API. "Notify" warns affected users in wp-admin, "Require reset" refuses the sign-in and emails a reset link, password changes can refuse breached passwords (profile, reset, WooCommerce account and registration forms), and an admin report lists affected accounts with a forced reset. Fails open if the service can't be reached.
* New: Two-factor authentication: authenticator-app (TOTP) codes with an on-site QR code, passkeys and security keys (WebAuthn), single-use backup codes, required roles with a grace period, "remember this device", an attempt limit, XML-RPC blocking for 2FA users and optional password-free passkey sign-in. Front-end sign-ins such as WooCommerce My Account also go through the second step.
* New: Cloudflare security dashboard (Cloudflare tab). Connect a scoped API token to see edge blocks, challenges, solve rate, an hourly chart and top actions, sources, countries, ASNs and paths, plus recent events, for 24 hours or 7 days.
* New: Cloudflare edge rules with rollback. One-click deployment of rules that block xmlrpc.php, REST API and ?author= user enumeration, rate-limit wp-login.php and optionally Managed Challenge it, scoped to this site and individually reversible. Your own Cloudflare rules are left alone.
* New: Agency and multisite fleet management (Advanced → Agency & Fleet). Pair sites with a one-time code, push chosen settings groups with per-site key overrides and exclusions, and view each site's status. Requests are HMAC-signed with replay protection over HTTPS. On multisite, network sites are available without pairing.
* New: Shared API for other Kitgenix plugins: `kitgenix_turnstile_verify()`, `kitgenix_turnstile_render_widget()`, `kitgenix_turnstile_assess_request()`, `kitgenix_turnstile_get_client_ip()`, `kitgenix_turnstile_get_country()`, `kitgenix_turnstile_check_spam()` and more.
* Fix: On the WooCommerce block checkout, a shopper whose payment failed (for example a declined card) and who tried again straight away got a Turnstile error. The first attempt had already used up the single-use token. The Turnstile widget now quietly refreshes after every Place Order attempt, so a retry gets a fresh token, the same as on the classic checkout.
* Fix: Importing settings on the Portability tab reported success but saved nothing, because the save was rejected by the main settings form's security check. Imports now save.
* Fix: The first save of the plugin's main settings outside wp-admin, for example from WP-CLI or the REST API, silently did nothing on a site where the settings had never been saved. This also affected fleet pushes to a freshly installed site.
* Security fix: Contact Form 7 sent forms even when the Turnstile challenge was not solved, because Contact Form 7 6.x silently ignored the plugin's error. These submissions are now blocked, and the message shows below the widget.
* Security fix: wpDiscuz comments were never checked, because wpDiscuz posts comments through its own handler, which skips the hook the plugin used. Comments are now verified, and errors show in wpDiscuz's message popup.
* Fix: On the WooCommerce lost-password form, the step that sets the new password was not checked. It is now verified as well.
* Fix: The WordPress lost-password and reset-password checks also ran on WooCommerce's own forms and could reject a valid submission. They now run only on the wp-login.php forms.
* Fix: Logged-in visitors always got "Security check failed. Please try again." on Contact Form 7, even after solving the challenge. Contact Form 7 sends forms without WordPress's login check, so WordPress treated the visitor as logged out and the plugin's security token no longer matched. It now matches for logged-in visitors too.
* Fix: wpDiscuz comments and some WooCommerce reviews were verified twice, so the second check rejected the already-used token. Each comment is now verified once.
* Fix: BuddyPress activity updates and activity replies were not checked, and reply forms had no Turnstile widget. Reply forms now show the widget when opened, and both updates and replies are verified before BuddyPress saves them, including when posted without JavaScript. The widget resets after each post. Works with the Nouveau and Legacy templates.
* Fix: Ultimate Member forms showed no message when the Turnstile check failed. The error now shows below the widget.
* Fix: On Paid Memberships Pro checkout, a passed Turnstile check could cancel another plugin's earlier rejection. That rejection is now kept.
* Fix: Kadence Blocks Advanced Forms never showed the Turnstile widget, because its script loaded too late to be printed, so every submission was rejected. The widget now appears and submissions are verified.
* Fix: After a successful Contact Form 7 or wpDiscuz submission the widget was not reset, so sending again without reloading the page failed. The widget now resets after each submission.
* Fix: The Elementor script now uses the correct attribute name to mark the widgets it adds.
* Improved: Clearer settings screens. A Save button appears at the side once you change something, and there is one at the bottom of the page. WordPress notices show below the Kitgenix header and above the settings cards, and setting descriptions use the full width of the row.
* Improved: Tested up to WordPress 7.2. The readme previously claimed WordPress 7.4, a version that does not exist yet, which the WordPress.org Plugin Check rejects. The "Tested up to" line is also removed from the main plugin file header, as Plugin Check now requires it to be declared only in `readme.txt`.
* Fix: A previous version-bump pass had accidentally replaced a literal em dash ("—") with the version/date string in several comments and two user-facing strings, including the "no data yet" placeholder on the Performance panel and the `format_ms()` helper. Both now correctly display "—" again.
* Dev: Removed an unused duplicate brand icon file (`assets/images/logos/kitgenix-white-favixon.svg`, a typo'd duplicate of `kitgenix-white-favicon.svg`) and stray macOS `.DS_Store` files.
* Dev: New hooks (`kitgenix_turnstile_verification_outcome`, `kitgenix_turnstile_verify_secret`, `kitgenix_turnstile_risk_signals`, `kitgenix_turnstile_risk_mode`, `kitgenix_turnstile_spam_reasons`, `kitgenix_turnstile_2fa_required`, `kitgenix_turnstile_edge_rule_definitions` and others listed in the FAQ) and REST routes under `kitgenix-turnstile/v1`.
* Dev: Uninstall now also removes the new settings, Cloudflare connection, fleet state and per-user two-factor and breached-password data, on every site of a multisite network.
* Documentation: Added the Cloudflare API, Have I Been Pwned and fleet connections to External Services, documented the new stored data, and added FAQs for the new features.
* Hardening: The `?author=` enumeration check, the two-factor `redirect_to` value and the passkey state are now sanitised before use, and the Cloudflare dashboard chart escapes every attribute.
* Improved: The public script loads with the `defer` strategy on WordPress 6.3 and later, so it no longer blocks page rendering. The WooCommerce Blocks fetch bridge now runs before it.
* Dev: Reviewed with the official WordPress.org Plugin Check tool. Flagged lines are fixed, or annotated where the code is already safe.
* Dev: Release packages leave out development notes (`ROADMAP.md`, `DOCUMENTATION.md`, `YOUTUBE-SCRIPT.md`) through new `.distignore` and `.gitattributes` files.
* Documentation: Reorganised the readme to fit WordPress.org's length limits. Developer hooks, functions and stored data are now FAQ entries, and the 2.2.0 upgrade notice is within the 300-character limit.

= 2.2.0 (30 October 2026) =

* New: Added Turnstile support for Elementor Atomic Forms (the Editor V4 `e-form` element in Elementor Pro 4.x), alongside the existing Elementor Pro Forms integration. The widget is added before the form's submit button, a submission without a solved challenge is blocked before it is sent, and every submission is verified server-side before Elementor stores uploads or runs any after-submit actions (email, webhook, collect submissions). The existing Elementor toggle and its Auto-inject/Shortcode-only, theme, size and language settings apply to both form types.
* New: Added WooCommerce Pay for Order protection. A new "Pay for Order Form" toggle (Integrations → WooCommerce) adds Turnstile to order-payment links, such as the "Customer payment page" link and failed or pending payment retries, independently of the checkout toggles. The token is verified before WooCommerce sends the payment to the gateway, helping stop card-testing through shared payment links. It is off by default and is reported as "WooCommerce pay for order" in the Log tab and Test Mode per Integration.
* New: Added Challenge Performance Reporting to the Log tab. It shows Cloudflare Siteverify response times (average, 95th-percentile range, slow responses over 2 seconds and the slowest response) and per-form unsuccessful-check trends compared with the previous period, with daily charts, top Cloudflare error codes, a 7/14/30-day period switch, a CSV export and a "Reset performance data" button. Only daily counts, response times and error codes per integration are stored – never tokens, IP addresses or submitted form data – and data older than 60 days is pruned automatically and removed on uninstall.
* Security: Fixed a login CAPTCHA bypass. A login request sent to an alternative form of the login URL (for example `//wp-login.php`, `/./wp-login.php` or `/wp%2Dlogin.php`) without the Turnstile fields could skip verification, because the check compared the raw request URL against the login URL. Login protection is now decided by the script WordPress actually runs, so every route to `wp-login.php` is covered, including when a login-URL renaming plugin is used.
* Security: The User-Agent whitelist now only skips loading the widget on page views (GET/HEAD requests), for example for uptime monitors and crawlers. Because user agents can be spoofed, a whitelisted user agent no longer exempts a form submission from Turnstile verification.
* Security: Fixed a possible CAPTCHA bypass through the IP whitelist when "Trust Cloudflare/Proxy Headers" is enabled behind a proxy that appends to `X-Forwarded-For` (for example a load balancer, nginx or Varnish). The client IP was taken from the left-most public address in `X-Forwarded-For`, which the visitor controls, so sending `X-Forwarded-For: <whitelisted IP>` could skip Turnstile verification. The header is now read right to left, skipping your trusted proxies, and the first address the trusted proxy actually saw is used. If that address is not a valid public IP, the proxy's own address is used instead.
* Security: Fixed a WooCommerce block checkout CAPTCHA bypass. Several checkouts sent together in one WooCommerce Store API batch request (`/wc/store/v1/batch`) could all pass Turnstile using a single token, because the token was only verified for the first one. This allowed repeated payment attempts, for example card testing. Each checkout in a batch is now checked separately, and a token can authorise only one checkout.
* Security: Fixed a WooCommerce block checkout CAPTCHA bypass where a checkout sent to the Store API route in different letter case (for example `/wc/store/v1/CHECKOUT`) skipped the Turnstile check entirely. WordPress still routed it to the checkout, so an order could be placed without a token.
* Security: Improved the WooCommerce classic checkout and Pay for Order checks so the order stays blocked if the check runs again in the same request after a failed Turnstile verification. Previously, a second pass returned early without re-adding the error. The token is still sent to Cloudflare only once, and the error message is not shown twice.
* Fix: Resolved a WordPress 6.7+ "translation loading too early" debug notice logged on every request. A settings gate that runs on every options read was building a translated status message every time, even though it only needed a yes/no check. It no longer builds any translated strings.
* Fix: The shared "kitgenix" icon collection/icon was registered unconditionally on `init`, so on a site running more than one Kitgenix plugin, every plugin after the first to load triggered an "Icon collection is already registered" notice. It is now only registered if not already present.
* Removed: Removed the Kitgenix Plugin Score integration, as Kitgenix Plugin Score has been discontinued. Its settings card, saved settings, setup-verification entries and analytics labels have been removed. Existing saved Plugin Score settings are ignored and are dropped the next time settings are saved.
* Improved: Raised the minimum PHP version to 8.2 (`Requires PHP: 8.2`). The activation check now also blocks activation on PHP versions below 8.2.
* Improved: Tested up to WordPress 7.4, and reviewed for compatibility with PHP 8.2 to 8.5. The full codebase passes syntax checks on PHP 8.5 and a PHPCompatibility scan for PHP 8.2–8.5, and uses no dynamic properties or functions deprecated in PHP 8.2–8.5.
* Improved: Declared compatibility with the WooCommerce Cart and Checkout blocks (`cart_checkout_blocks`), so WooCommerce no longer lists the plugin as possibly incompatible in the Checkout block editor.
* Fix: The CSV `$escape` argument is now passed explicitly in the admin CSV exports, preventing "the $escape parameter must be provided" deprecation notices on PHP 8.4 and later. The CSV format is unchanged.
* Security: Hardened verification by checking the `action` and `hostname` fields Cloudflare's siteverify response echoes back, guarding against a token solved on one form being replayed against a different one. Ships in log-only mode this release – mismatches are logged, not blocked, pending full enforcement in a later release.
* Fix: Siteverify requests now send an idempotency key and retry once on a network-level failure, so a retry after Cloudflare already recorded success is no longer incorrectly blocked as a duplicate.
* Fix: Avoided false "Security check failed" errors on page-cached forms. A stale WP nonce on a cached page is now treated as informational (relying on the Turnstile token instead) for non-authentication forms; login, registration and password-reset forms are unaffected and still require a valid nonce.
* Improved: Reduced database write load during a bot flood by rate-limiting diagnostic logging for failed checks, with a tighter limit for a tripped honeypot. Successful checks are unaffected.
* Improved: The replay-protection record is now only stored when an external object cache (Redis/Memcached) is present, avoiding an extra database row per successful check on sites without one.
* New: Added a "Lazy Render Widgets" setting (Settings → Display, off by default) that defers loading a widget until its form scrolls near the viewport, reducing script cost and layout shift on pages with below-the-fold forms.
* New: Added a "Login Lockout" setting (Settings → Security, off by default) that temporarily blocks further login attempts from an IP address or username after too many failures in a row. It also rate-limits XML-RPC and Application Password logins, which share the same underlying check, and clears automatically on a successful login.
* New: Added an optional "Disable XML-RPC" setting (Settings → Security, off by default) for sites that don't rely on the `xmlrpc.php` endpoint.
* New: Added a "Block User Enumeration" setting (Settings → Security, off by default) that blocks discovering valid usernames via the REST API's users endpoint or the legacy "?author=&lt;id&gt;" link, for logged-out visitors.
* Dev: Hardened the performance-export and log-retention `days` request parameters to use `absint()` instead of a raw integer cast.
* Dev: Corrected WordPress coding-standards (PHPCS) escaping and resource-version annotations in the settings UI and script handler; no behaviour change.
* Dev: Removed the PluginScore verification code from the readme, as Kitgenix Plugin Score has been discontinued.
* Dev: Bumped the version to 2.2.0 across the plugin.
* Documentation: Updated `DOCUMENTATION.md` to remove the Plugin Score integration, describe the new login and User-Agent whitelist behaviour, and document WooCommerce Pay for Order protection and challenge performance reporting.
* Documentation: The regenerated `.pot` template also picks up the Easy Digital Downloads block strings added in 2.1.4, which were missing from the previous template.
* Documentation: Regenerated the `.pot` translation template for 2.2.0.
* Documentation: The readme changelog now lists only the current release. The full release history is in `CHANGELOG.md`.

Full release history is available in the plugin's `CHANGELOG.md` file.
