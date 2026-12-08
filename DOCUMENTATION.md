# Kitgenix CAPTCHA for Cloudflare Turnstile

## Overview

**Kitgenix CAPTCHA for Cloudflare Turnstile** adds Cloudflare Turnstile CAPTCHA/anti-bot verification to WordPress core forms, WooCommerce, Easy Digital Downloads, Elementor, and a long list of third-party form, membership, community and newsletter plugins, with mandatory server-side verification against Cloudflare's `siteverify` endpoint.

Read from the main plugin file's docblock (`kitgenix-captcha-for-cloudflare-turnstile.php`, lines 2–22):

| Field | Value |
|---|---|
| Plugin Name | Kitgenix CAPTCHA for Cloudflare Turnstile |
| Plugin URI | https://wordpress.org/plugins/kitgenix-captcha-for-cloudflare-turnstile/ |
| Description | Add Cloudflare Turnstile CAPTCHA to WordPress, WooCommerce, Elementor, and popular form plugins with privacy-first server-side verification. |
| Version | 2.3.0 |
| Requires at least (WP) | 6.0 |
| Tested up to (WP) | 7.2 (declared in `readme.txt` only; removed from the plugin header in 2.3.0 as Plugin Check requires) |
| Requires PHP | 8.2 |
| Author | Kitgenix |
| License | GPLv3 or later |
| Text Domain | `kitgenix-captcha-for-cloudflare-turnstile` |
| Domain Path | `/languages` |

Note: `readme.txt`'s `Stable tag` and `CHANGELOG.md`'s latest heading (2.3.0, 8 December 2026) are in sync with the plugin header's `Version` constant (2.3.0). `readme.txt` lists only the current release in its changelog; the full release history is in `CHANGELOG.md`.

The plugin's activation hook additionally enforces a runtime PHP ≥ 8.2 / WP ≥ 5.0 floor (`kitgenix_captcha_for_cloudflare_turnstile_activate_plugin()`), which is looser on the WP side than the `Requires at least: 6.0` declared in the header.

No Kitgenix-hosted verification proxy is used: the only external service required for CAPTCHA functionality is Cloudflare Turnstile itself. The plugin also talks to `wordpress.org` (via core's `plugins_api()`) to populate the shared "Kitgenix Hub" admin page, and loads Google Fonts (Inter/Manrope) on Kitgenix admin screens. Since 2.3.0 three optional, off-by-default features add their own connections: the Cloudflare API (`api.cloudflare.com/client/v4`, security dashboard + edge rules, only with an admin-supplied token), Have I Been Pwned's Pwned Passwords range API (`api.pwnedpasswords.com`, breached-password checks) and the site's own paired fleet sites (REST, HMAC-signed). All are documented in `readme.txt`'s "External Services" section.

## Architecture

### Folder / file layout

```
kitgenix-captcha-for-cloudflare-turnstile.php   Main bootstrap file (constants, activation/deactivation/uninstall hooks, Kitgenix Hub page, shared admin menu)
uninstall.php                                    Uninstall cleanup (options, transients, cron)
readme.txt                                       WordPress.org readme (FAQ, external services, current-release changelog)
CHANGELOG.md                                     Full, human-maintained release history
languages/kitgenix-captcha-for-cloudflare-turnstile.pot  Translation template (no .po/.mo shipped)

includes/core/
  class-turnstile-loader.php        Central bootstrap: loads core, admin (if is_admin()), and conditionally loads each integration
  class-turnstile-validator.php     Cloudflare siteverify client, replay protection, honeypot, dev/test mode, metrics, recent-event log, alerts
  class-script-handler.php          Enqueues public/admin/Turnstile assets, widget attribute helpers, per-integration overrides, duplicate-loader detection
  class-turnstile-shortcode.php     Registers [kitgenix_turnstile] shortcode + shortcode/marker detection helper
  class-client-ip.php               Trusted-proxy-aware client IP resolution
  class-cloudflare-health.php       Independent Cloudflare Turnstile reachability probe (outage failsafe)
  class-whitelist.php               Logged-in/IP/User-Agent whitelist evaluation
  class-setup-verification.php      Gates login-sensitive integrations behind a passed end-to-end Cloudflare verification test
  class-settings-overrides.php      wp-config.php constant / environment variable overrides for Site Key & Secret Key
  class-security-settings.php       2.3.0: the `kitgenix_turnstile_security_settings` option (risk/spam/password/twofactor/fleet groups), per-group sanitizers, libsodium secret encryption
  class-risk-engine.php             2.3.0: adaptive risk scoring, challenge-mode decision, validator gates, trust cookie, `GET kitgenix-turnstile/v1/risk`
  class-spam-guard.php              2.3.0: content-spam rules (disposable domains, links, keywords, velocity, blocklist) + comment filter
  class-breached-passwords.php      2.3.0: Have I Been Pwned range-API checks on login and password change, report, forced reset
  class-fleet.php                   2.3.0: fleet pairing, signed REST routes, payload build/apply, hub push/refresh, multisite targets
  two-factor/class-two-factor.php   2.3.0: login interrupt + second step, passkey sign-in, profile UI + AJAX, enforcement, users column
  two-factor/class-totp.php         2.3.0: RFC 4226/6238 TOTP + base32
  two-factor/class-qr-code.php      2.3.0: pure-PHP QR encoder (byte mode, level M, versions 1–20) → SVG
  two-factor/class-webauthn.php     2.3.0: WebAuthn registration/assertion verification (CBOR, COSE→PEM, ES256/RS256/EdDSA)
  cloudflare/class-cloudflare-api.php       2.3.0: Cloudflare API v4 client (token storage, zone discovery, GraphQL)
  cloudflare/class-security-dashboard.php   2.3.0: GraphQL firewall-events query + reduction for the dashboard
  cloudflare/class-edge-rules.php           2.3.0: rule catalogue, deploy/rollback/sync via the Rulesets API

includes/data/
  disposable-domains.php            2.3.0: bundled disposable-email domain list (returns an array)

includes/functions-public-api.php   2.3.0: global `kitgenix_turnstile_*()` functions for other plugins

includes/admin/
  class-admin-options.php           Registers the settings option + sanitizes the entire settings payload
  class-settings-ui.php             The full tabbed settings page (~2,945 lines): rendering, AJAX handlers, CSV export, sidebar
  class-settings-transfer.php       JSON export/import of settings (admin-post handlers)
  class-site-health.php             WP Site Health test + "Protection Health" state computation
  class-feature-ui.php              2.3.0: Cloudflare / Adaptive Risk / Content Spam / Two-Factor & Passwords / Agency & Fleet tabs, their admin-post handler and the dashboard AJAX

includes/integrations/
  wordpress/class-wp-core.php               WP login/register/lost-password/reset-password/comments (+ wp_login_form())
  ecommerce/class-woocommerce.php           WooCommerce Classic + Blocks (Store API) checkout, login, register, lost password, reviews
  ecommerce/class-easy-digital-downloads.php EDD checkout, login, register, profile editor
  page-builder/class-elementor.php          Elementor Pro Forms + Elementor Atomic Forms + Elementor (free) fallback injection
  forms/contact-form-7.php                  Contact Form 7
  forms/wpforms.php                         WPForms
  forms/fluent-forms.php                    Fluent Forms
  forms/gravity-forms.php                   Gravity Forms
  forms/formidable-forms.php                Formidable Forms
  forms/forminator-forms.php                Forminator
  forms/jetpack-forms.php                   Jetpack Forms
  forms/kadence-forms.php                   Kadence Blocks "Form (Adv)"
  forms/jetformbuilder.php                  JetFormBuilder
  forms/ninja-forms.php                     Ninja Forms
  forums/bbpress.php                        bbPress topic/reply/forum forms
  forums/buddypress.php                     BuddyPress registration + activity post form
  community/class-wpdiscuz.php              wpDiscuz comment forms
  membership/class-memberpress.php          MemberPress checkout/signup
  membership/class-paid-memberships-pro.php Paid Memberships Pro checkout
  membership/class-ultimate-member.php      Ultimate Member login/register/password-reset
  newsletters/class-mailpoet.php            MailPoet subscription forms

assets/js/
  public.js                    Frontend widget renderer + per-plugin render/reset glue (1,406 lines)
  elementor.js                 Elementor container-ensure bridge (does NOT call turnstile.render)
  admin.js                     Settings page behaviour (reveal/copy secret, setup verification AJAX, unsaved-changes bar, import preview)
  security-admin.js            2.3.0: lazy-loads the Cloudflare dashboard over AJAX, range/refresh controls, data-kitgenix-confirm prompts
  two-factor.js                2.3.0: profile enrolment (TOTP/passkeys/backup codes), second-step passkey button, password-free passkey sign-in
  kitgenix-admin-tabs.js       Shared Kitgenix topbar/tabs/search controller (identical across Kitgenix plugins)
  kitgenix-admin-components.js Shared modal/collapsible/copy/table-search/table-filter/table-pagination/toast library

assets/css/
  public.css                   Front-end widget styling (light/dark tokens, RTL, reduced-motion, per-integration spacing)
  admin.css                    Plugin-specific additions on top of the shared admin UI stylesheet
  kitgenix-admin-ui.css        Shared Kitgenix design-system stylesheet (2,673 lines; identical across Kitgenix plugins)
  kitgenix-hub.css             Styling for the shared "Kitgenix" top-level hub page

assets/images/                 Banners, icons, screenshots, brand logos, social-media icons
```

### Bootstrap sequence

1. **File load** (`kitgenix-captcha-for-cloudflare-turnstile.php`, always executed on every request once the plugin is active):
   - Defines the shared Kitgenix top-level admin menu helper functions (`kitgenix_get_admin_menu_icon()`, `kitgenix_ensure_admin_menu()` — hooked to `admin_menu` priority 5) and the Kitgenix Hub renderer (`kitgenix_render_admin_page()`), used identically across all Kitgenix plugins so only one "Kitgenix" top-level menu item is ever created regardless of how many Kitgenix plugins are active.
   - Registers `kitgenix_captcha_for_cloudflare_turnstile_register_icons()` on `init` (WP 7.1+ Icon Registration API — `wp_get_icon('kitgenix/mark')`).
   - Registers admin-UI stylesheet + Kitgenix Hub asset enqueues (`admin_enqueue_scripts`).
   - Defines version/path/URL constants (guarded with `defined()` checks): `KitgenixCaptchaForCloudflareTurnstile_Version`, `KITGENIX_CAPTCHA_FOR_CLOUDFLARE_TURNSTILE_VERSION`, `_File`, `_Path`, `_URL`, `_Includes_Path`, `_Assets_URL`.
   - Declares WooCommerce HPOS (`custom_order_tables`) compatibility via `before_woocommerce_init`.
   - `require_once`s and immediately calls `::init()` on: `Turnstile_Loader`, `Setup_Verification`, `Settings_Overrides`, `Admin_Options`, `Settings_Transfer`, `Settings_UI` — note `Turnstile_Loader::init()` itself is deferred to `plugins_loaded` (see below), while the other five run their `init()` calls immediately at file-load time (each registers its own hooks, so this is safe before `plugins_loaded`).
   - Registers `plugins_loaded` → `kitgenix_captcha_for_cloudflare_turnstile_init_plugin()`, which calls `Turnstile_Loader::init()` (or shows an admin error notice if the class failed to load).
   - Registers activation hook (`register_activation_hook`) — enforces PHP ≥ 8.2 / WP ≥ 5.0, `deactivate_plugins()` + `wp_die()` if not met; otherwise sets a 30-second `kitgenix_captcha_for_cloudflare_turnstile_do_activation_redirect` transient.
   - Registers `admin_init` → one-time redirect to the plugin's settings page (skipped on bulk activation via `$_GET['activate-multi']`).
   - Registers deactivation hook — clears the activation-redirect transient and the `kitgenix_turnstile_prune_event_log` cron event.
   - Registers uninstall hook (`register_uninstall_hook`) that `include`s `uninstall.php` (though WordPress prefers `uninstall.php` directly when present, per its own docblock comment).
   - Adds a "Settings" link to the Plugins screen row via `plugin_action_links_{basename}`.

2. **`Turnstile_Loader::init()`** (on `plugins_loaded`):
   - `load_core()` — always runs: requires `class-client-ip.php`, `class-cloudflare-health.php`, `class-turnstile-validator.php`, `class-script-handler.php`, `class-turnstile-shortcode.php`, `class-whitelist.php`; calls `Script_Handler::init()` and `Whitelist::init()`; registers the `kitgenix_turnstile_prune_event_log` cron callback unconditionally (not gated on `is_admin()`) so the scheduled event has something to run even outside wp-admin.
   - Since 2.3.0, `load_core()` also requires `class-security-settings.php`, `class-risk-engine.php`, `class-spam-guard.php`, `class-breached-passwords.php`, the `two-factor/` and `cloudflare/` classes and `class-fleet.php`, and calls `Risk_Engine::init()`, `Spam_Guard::init()`, `Breached_Passwords::init()`, `TwoFactor\Two_Factor::init()` and `Fleet::init()`. Each `init()` returns early when its feature is switched off (the risk and fleet REST routes are still registered so a browser or hub gets a well-formed answer). `class-security-settings.php` and `includes/functions-public-api.php` are also required directly by the main file so the public functions exist from file load.
   - `load_admin()` — only when `is_admin()`: requires `class-admin-options.php`, `class-settings-ui.php`, `class-site-health.php`, `class-feature-ui.php`; calls `Site_Health::init()` and `Feature_UI::init()` (the other two classes were already `init()`'d by the main file).
   - `load_integrations()` — reads the stored settings array once, then for each integration checks **both** the matching `enable_*` setting **and** presence of the third-party plugin (class/function/constant existence checks specific to each plugin) before `require_once`-ing and initializing that integration file. Integration files fall into two patterns: classes with an explicit static `::init()` call from the loader (WP Core, WooCommerce, EDD, MailPoet, Paid Memberships Pro, Ultimate Member, MemberPress, wpDiscuz, BuddyPress, bbPress), and files that self-initialize at the bottom of the file with a bare `ClassName::init();` call once `require_once`d (Elementor, WPForms, Fluent Forms, Gravity Forms, Contact Form 7, Formidable Forms, Forminator, Jetpack Forms, Kadence Forms, JetFormBuilder, Ninja Forms).

### Autoloading / class-loading approach

No PSR-4 autoloader or Composer — every class file is `require_once`d explicitly (from the main file or from `Turnstile_Loader`), gated by conditional checks (`is_admin()`, `class_exists()`, `defined()`, setting flags) so unused integrations never load their PHP or register hooks. All classes live under the `KitgenixCaptchaForCloudflareTurnstile\` namespace root, with sub-namespaces `Core`, `Admin`, `Integrations\WordPress`, `Integrations\Ecommerce`, `Integrations\PageBuilder`, `Integrations\Forms`, `Integrations\Forums`, `Integrations\Community`, `Integrations\Membership`, `Integrations\Newsletters`, `Integrations\Kitgenix`.

### Key classes and responsibilities

| Class | Responsibility |
|---|---|
| `Core\Turnstile_Loader` | Central conditional bootstrap for core/admin/integrations |
| `Core\Turnstile_Validator` | The single canonical entry point every integration calls to validate a submission: nonce check (with a page-caching-aware soft bypass for non-authentication integrations), honeypot check, token extraction, Cloudflare `siteverify` call (memoized per-request; sends an `idempotency_key` and retries once on a transport failure; checks the returned `action`/`hostname` against the integration and an allowlist, log-only), replay protection (skipped when no external object cache is present), dev-mode/test-mode warn-only logic, rate-limited metrics + recent-event-log recording (`record_outcome()`/`flood_guard_allow()`), error-code → message mapping, alert computation |
| `Core\Script_Handler` | All asset enqueuing (public/admin/Turnstile API script), widget `data-*` attribute builder (including `data-action`, used by the action/hostname check above), per-integration theme/size/language override resolution, honeypot field renderer, duplicate-Turnstile-loader detection |
| `Core\Cloudflare_Health` | Server-side, cached (2 min) probe of `https://challenges.cloudflare.com/turnstile/v0/api.js`; backs the opt-in "Cloudflare outage failsafe" |
| `Core\Client_IP` | Resolves the "real" client IP, trusting `CF-Connecting-IP`/`True-Client-IP`/`X-Forwarded-For`/`X-Real-IP` only when `REMOTE_ADDR` matches an admin-configured trusted-proxy IP/CIDR |
| `Core\Whitelist` | Per-request-cached decision: is this request exempt from Turnstile (logged-in bypass, IP match, User-Agent match)? |
| `Core\Login_Lockout` | Rate limiting / lockouts per IP and per username, hooking `authenticate` at priority 9999 (the final word over any earlier result) and `wp_login_failed`/`wp_login`; also rate-limits XML-RPC and Application Password auth, since both call `wp_authenticate()` internally |
| `Core\Enumeration_Guard` | Blocks unauthenticated access to the REST `/wp/v2/users` route and the legacy `?author=<id>` enumeration redirect |
| `Core\Setup_Verification` | Gates every "login-sensitive" integration (WP login/register/lost-password, WooCommerce/EDD account forms, membership plugins) behind a real, admin-triggered Cloudflare verification test tied to a hash of the current Site Key + Secret Key pair |
| `Core\Settings_Overrides` | Transparently substitutes `site_key`/`secret_key` from wp-config.php constants or environment variables via `pre_option_*`/`pre_update_option_*` filters |
| `Core\Turnstile_Shortcode` | `[kitgenix_turnstile]` shortcode + `has_shortcode_in()` helper used by every "auto vs shortcode" integration to detect existing widget markup |
| `Admin\Admin_Options` | WordPress Settings API registration (`register_setting`) + the single `sanitize()` callback that cleans the entire settings array on every save |
| `Admin\Settings_UI` | The entire tabbed settings screen, AJAX handlers, CSV export, sidebar |
| `Admin\Settings_Transfer` | JSON export/import (`admin-post.php` actions) |
| `Admin\Site_Health` | WP Site Health "Cloudflare Turnstile readiness" test + discrete Protection Health states used on the Log tab |
| `Core\Security_Settings` | 2.3.0 settings store (`kitgenix_turnstile_security_settings`): defaults, per-group `sanitize_group()`/`save_section()`, `apply_groups()` for fleet, `encrypt()`/`decrypt()` (libsodium secretbox, `kgx1:` prefix, key from `wp_salt('auth')`) |
| `Core\Risk_Engine` | Scores requests, decides `skip`/`invisible`/`managed`/`stepup`/`block`, gates the validator before/after siteverify, learns from `kitgenix_turnstile_verification_outcome`/`wp_login_failed`, issues the trust cookie and signed render stamp |
| `Core\Spam_Guard` | Evaluates submitted fields against the spam rules; validator post-gate and `pre_comment_approved` filter |
| `Core\Breached_Passwords` | HIBP range lookups, `authenticate` (priority 60) check, password-change validators, report, forced reset |
| `Core\TwoFactor\Two_Factor` (+ `Totp`, `Qr_Code`, `Webauthn`) | Second-factor login flow, passkey sign-in, enrolment UI/AJAX, enforcement |
| `Core\Cloudflare\Cloudflare_Api` / `Security_Dashboard` / `Edge_Rules` | Cloudflare API client, dashboard data, edge-rule lifecycle |
| `Core\Fleet` | Fleet pairing, signing, push/apply and status |
| `Admin\Feature_UI` | Renders the 2.3.0 tabs and handles every 2.3.0 admin action (`admin-post.php?action=kitgenix_turnstile_feature&op=…`) |

## Features

- **Server-side verification for every supported integration** — no integration trusts a client-side widget alone; each calls `Turnstile_Validator::is_valid_submission()` or `::validate_token()`.
- **Honeypot fallback field** (`Settings → Security → Enable Honeypot Fallback Field`) — a CSS-hidden, `tabindex="-1"` text field rendered alongside every widget. A non-empty value short-circuits validation before Cloudflare is even contacted, recorded as error code `honeypot_tripped`.
- **Replay protection** — SHA-256 hash of `token|wp_salt('auth')` stored as a transient for a filterable TTL (`kitgenix_turnstile_replay_ttl`, default 10 minutes); a repeated token is rejected with `replay_detected`. Checkout-style flows pass `$check_replay = false` and instead mark the token used only after the order/purchase/membership is actually created (`mark_submission_token_used()` / `mark_token_used()`), so a payment retry doesn't get rejected as a replay.
- **Cloudflare outage failsafe** (`Settings → Advanced → Reliability`, off by default) — when enabled *and* `Cloudflare_Health::is_down()` (cached probe) reports Cloudflare unreachable, every protected form is allowed through without a token (`allow_via_failsafe()`), logged distinctly with error code `cloudflare_failsafe_bypass` so it is never confused with a genuine pass. A visitor cannot trigger this themselves — it is entirely server-side and probe-driven.
- **Developer Mode (warn-only)** (`Settings → Advanced → Developer Mode`) — site-wide switch that turns every validation failure into a logged-but-allowed pass.
- **Test Mode per Integration** — a multi-select of the same warn-only behaviour scoped to individual integration keys (`test_mode_integrations` setting), so one integration can be trialled without disabling enforcement everywhere.
- **Whitelisting** — logged-in users, IP addresses/ranges (exact, `*` wildcard, CIDR v4/v6), and User-Agent strings (substring or `*` wildcard). Whitelisted requests skip both the frontend Turnstile script enqueue and every integration's validation. The User-Agent whitelist only applies to read-only page loads (GET/HEAD, `Whitelist::is_read_only_request()`): because the header is client-controlled, a matching User-Agent never exempts a form submission (POST) from verification.
- **Trusted-proxy-aware client IP** — `CF-Connecting-IP`, `True-Client-IP`, `X-Forwarded-For`, `X-Real-IP` are honoured only when `REMOTE_ADDR` matches a configured trusted proxy IP or CIDR; header values must additionally be valid public (non-private/non-reserved) addresses. `X-Forwarded-For` is walked right to left, skipping trusted proxies, and the first untrusted hop is used (never the client-controlled left-most entry); if that hop is not public, `REMOTE_ADDR` is used.
- **Setup verification gate** — until an admin runs the test widget on the Site Keys tab and the resulting server-side check succeeds for the *current* Site Key + Secret Key pair (tracked by a SHA-256 hash), every "auth-sensitive" setting (`wp_login_form`, `wp_register_form`, `wp_lostpassword_form`, WooCommerce/EDD account-form settings, membership-plugin enable flags) is forced to `0` at read time via `Setup_Verification::mask_runtime_settings()` on the frontend (admin screens are exempt so the admin can still see/edit the real stored values).
- **Per-integration widget overrides** — Theme/Widget Size/Language can be overridden per integration (`theme_override_{key}`, `size_override_{key}`, `language_override_{key}`) instead of following the global Display settings.
- **Auto-inject vs Shortcode-only modes** — most integrations support `mode_{integration}` = `auto` (PHP auto-injects the widget) or `shortcode` (admin must place `[kitgenix_turnstile]` manually); validation is always registered regardless of mode.
- **Diagnostics** — a capped (50-entry), privacy-safe recent event log (`kitgenix_turnstile_recent_event_log` option), auto-pruned by age (configurable 7/14/30-day retention, default 30) both on every write and via a daily cron job, plus a manual "Clear log" action. Aggregate pass/fail/retry metrics are kept per-integration (`kitgenix_captcha_for_cloudflare_turnstile_metrics` option). Neither store contains raw IPs, request URIs, or the raw Turnstile token — only a SHA-256 hash is ever used internally for replay-dedup keys.
- **Operational alerts** — computed live from the recent event log: a "blocked-siteverify-requests" alert (HTTP errors reaching Cloudflare) and a "verification-failure-spike" alert (genuine — not retry-classified — failures exceeding a rate/count threshold within a rolling window), both filterable via `kitgenix_turnstile_alert_*` filters, surfaced in wp-admin notices, the Log tab, and WP Site Health.
- **Duplicate Turnstile loader detection** — `Script_Handler::detect_duplicate_loader()` inspects `wp_scripts()->registered` on `wp_print_scripts` (frontend only) for any other enqueued script whose `src` contains `challenges.cloudflare.com/turnstile/v0/api.js`, stores the match in a 12-hour transient, and surfaces a dismissible admin notice + Site Health warning.
- **Settings export/import (Portability tab)** — JSON export (Site Key/Secret Key excluded by default, opt-in inclusion checkbox) and import in Replace or Merge mode, with a client-side (never-submitted) preview of what the uploaded JSON contains before the admin commits it.
- **Multisite support** — `uninstall.php` iterates every site via `get_sites()` + `switch_to_blog()` to remove per-site options and transients in addition to network-wide cleanup.
- **CSV export** — Integration analytics, challenge performance (per period) and the recent diagnostic log can each be downloaded as CSV from the Log tab (`admin-post.php?action=kitgenix_turnstile_export_analytics`).
- **Action/hostname verification hardening (log-only)** — every widget renders with a `data-action` attribute (its integration's override group, from `Script_Handler::get_widget_data_attributes()`); `verify_with_site()` compares the `action`/`hostname` Cloudflare's siteverify response echoes back against that group and a filterable hostname allowlist (`kitgenix_turnstile_allowed_hostnames`, default: this site's own host). A mismatch is recorded as a non-blocking notice (fires `kitgenix_turnstile_action_hostname_mismatch`) rather than failing verification, pending full enforcement in a later release; a site/integrator can opt into enforcing it now via `kitgenix_turnstile_enforce_action_hostname`.
- **Bot-flood write throttling** — `Turnstile_Validator::record_outcome()` rate-limits failed-check diagnostic writes (metrics, challenge performance, recent-event log) to a small number per integration per rolling minute (`kitgenix_turnstile_flood_guard_max_per_minute`, default 20) via `flood_guard_allow()`, buffered in the object cache when one is present or capped via a transient otherwise; a tripped honeypot — which fails identically on every bot request — is capped far tighter (`kitgenix_turnstile_flood_guard_honeypot_max_per_minute`, default 1). Successful checks are never throttled.
- **Page-caching-aware nonce handling** — on a site where `WP_CACHE` is detected, a stale/missing WP nonce no longer hard-fails `is_valid_submission()` for integrations outside `nonce_is_soft_checked()`'s critical list (login/registration/password-reset/account-security, filterable via `kitgenix_turnstile_nonce_critical_integrations`); the Turnstile token is relied on instead, and the bypass is logged (`nonce_invalid_soft_bypass`) for visibility.
- **Siteverify idempotency + retry** — every siteverify call sends a stable `idempotency_key` (via `wp_generate_uuid4()`) and retries once on a transport-level failure only (timeout, DNS, connection reset — never a well-formed but unsuccessful Cloudflare response), so a retried request after Cloudflare already recorded success is recognized as a duplicate of that success rather than failing as `timeout-or-duplicate`.
- **Object-cache-gated replay storage** — the replay-protection transient (`mark_used()`/`is_replay()`) is only stored when an external object cache is present (`kitgenix_turnstile_replay_storage_available` filter), avoiding a `wp_options` row per successful check on sites without one; Cloudflare's own `timeout-or-duplicate` error still catches a reused token either way.
- **Lazy Render Widgets** (`Settings → Display`, off by default) — defers the actual `turnstile.render()` call via `IntersectionObserver` until a widget's container is near the viewport, for WordPress core, Elementor, Gravity Forms, Formidable Forms, Forminator and Jetpack Forms widgets, reducing the Cloudflare script's up-front cost and layout shift on pages with below-the-fold forms.
- **Login Lockout** (`Settings → Security → Account & Login Security`, off by default) — after a configurable number of failed login attempts (wrong password or failed Turnstile) from one IP address or against one username within a rolling window, further attempts are blocked for a configurable duration. Implemented as a single `authenticate` filter at priority 9999 so it always has the final say, plus `wp_login_failed`/`wp_login` bookkeeping; see `Core\Login_Lockout`.
- **Disable XML-RPC** (`Settings → Security → Account & Login Security`, off by default) — a one-line `add_filter('xmlrpc_enabled', '__return_false')`, for sites that don't need the endpoint. Login Lockout above still rate-limits any XML-RPC login attempt even with this left off.
- **Block User Enumeration** (`Settings → Security → Account & Login Security`, off by default) — blocks logged-out access to the REST API's `/wp/v2/users` collection/item routes and the legacy numeric `?author=` enumeration redirect; see `Core\Enumeration_Guard`.
- **Adaptive risk-based challenges (2.3.0, off by default)** — see [2.3.0 protection features](#230-protection-features).
- **Content spam layer, breached-password checks, two-factor authentication and passkeys, Cloudflare security dashboard, Cloudflare edge rules, fleet management and the shared public API (2.3.0)** — see [2.3.0 protection features](#230-protection-features).
- **Challenge performance reporting** — `Turnstile_Validator::record_performance()` (called at the end of `record_metrics()`, so it inherits that method's once-per-token de-duplication) adds each check to a per-day, per-integration aggregate in the `kitgenix_turnstile_performance` option: `checks`/`passed`/`failed`/`retries`, Siteverify response-time sum/count/max, and up to 10 distinct Cloudflare error-code tallies, plus a site-wide response-time histogram (buckets ≤250/≤500/≤1000/≤2000/≤5000 ms and slower). A response time is only recorded when `verify_with_site()` actually called Cloudflare (`$last_latency_ms > 0`), so honeypot/nonce/missing-token short-circuits and failsafe passes count as checks without skewing timings. Day keys use the site timezone (`wp_date('Y-m-d')`). `get_performance_report( 7|14|30 )` returns summary figures (average, 95th-percentile bucket bound, slow responses over `PERFORMANCE_SLOW_MS` = 2000 ms, slowest), a daily series and per-integration rows with an unsuccessful rate ((failed + retries) / checks) compared with the previous period of equal length (`worse`/`better`/`steady` at a 5-percentage-point threshold, `new` when there is no earlier data). 60 days are retained (pruned on write and by the daily cron) so the 30-day view always has a comparison period. No tokens, token hashes, IPs, user agents, URLs or form values are stored.

## Admin Interface

### Menu structure

- A shared top-level **Kitgenix** menu (slug `kitgenix`, capability `manage_woocommerce` when WooCommerce is active and the admin lacks it falls back to `manage_options`, otherwise `manage_options`) is registered once by `kitgenix_ensure_admin_menu()` (guarded against double-registration via `$admin_page_hooks['kitgenix']`) and shared across all installed Kitgenix plugins. Its page (`kitgenix_render_admin_page()`) is a plugin-discovery "Hub" grid listing Kitgenix's plugin catalogue (Turnstile, Custom Tabs for WooCommerce, Document Manager, Order Tracking, PDF Invoicing, Stock Sync, MultiStore, Image Optimizer, Affiliate Link Manager) with Install/Activate/Open/Details/Review/Support Forum actions per card, backed by cached (`DAY_IN_SECONDS` transients) `plugins_api()` lookups for active-install counts, ratings, and banner/icon media.
- A submenu page **Cloudflare Turnstile** (slug `kitgenix-captcha-for-cloudflare-turnstile`, capability `manage_options`) registered by `Settings_UI::register_menu()` via `add_submenu_page('kitgenix', ...)`.

### Settings page tabs

The settings page (`Settings_UI::render_page()`) uses a single `<form method="post" action="options.php">` wrapping the Site Keys, Display, Advanced (Developer Mode + Reliability), Security, and Integrations tab panels (all stored under one option via the WordPress Settings API), plus panels **outside** that form that use their own `admin-post.php` actions: Log, Support, Portability and (since 2.3.0) Cloudflare, Adaptive Risk, Content Spam, Two-Factor & Passwords and Agency & Fleet. The 2.3.0 panels are rendered by `Feature_UI::render_panels()` immediately after the main form closes, and each has its own small `<form>` posting to `admin-post.php?action=kitgenix_turnstile_feature` with an `op` field and a per-op nonce (`kitgenix_turnstile_feature_{op}`); fields are posted as `kgx[...]`. Menu entries: "Cloudflare" (top level), "Protection" dropdown (Adaptive Risk, Content Spam, Two-Factor & Passwords) and "Agency & Fleet" inside the Advanced dropdown.

#### Site Keys tab

| Field | Option key | Notes |
|---|---|---|
| Site Key | `site_key` | Text input; read-only when overridden by constant/env var |
| Secret Key | `secret_key` | Password input, never pre-filled in HTML; "Reveal secret key" fetches it via AJAX on demand; "Clear saved secret" checkbox (`secret_key_clear`); `secret_key_present` hidden flag preserves the stored secret when the field is left blank |
| Test Cloudflare Turnstile Response | — | Renders a live Turnstile test widget; on solve, POSTs the token to the `kitgenix_turnstile_verify_setup` AJAX action, which calls `Turnstile_Validator::perform_setup_check()` and persists the result via `Setup_Verification::store_result()` |
| Managed Key Overrides | — | Informational card listing the supported constant/env var names |

#### Display tab

| Field | Option key | Values / default |
|---|---|---|
| Theme | `theme` | `auto` (default) / `light` / `dark` |
| Widget Size | `widget_size` | `normal` (default) / `compact` (accepts legacy `small`) / `flexible` |
| Appearance | `appearance` | `always` (default) / `interaction-only` |
| Language | `language` | free text validated against `Script_Handler::get_allowed_languages()`; default `auto` |
| Disable Submit Button | `disable_submit` | checkbox, default off |
| Custom Error Message | `error_message` | free text, overrides all mapped error messages when non-empty |
| Extra Failure Message | `extra_message` | free text appended to the frontend config, surfaced to public.js |
| Lazy Render Widgets | `lazy_render_widgets` | checkbox, default off — defers `turnstile.render()` via `IntersectionObserver` until the widget is near the viewport |
| Per-Integration Widget Overrides | `theme_override_{key}`, `size_override_{key}`, `language_override_{key}` | one row per key from `Script_Handler::get_override_integration_keys()`; empty = inherit global |

#### Integrations tab

Master `enable_{integration}` toggle per plugin, each with a card only rendered when that plugin is detected active (mirroring `Turnstile_Loader`'s own presence checks), containing: per-form checkboxes where applicable (see the [Form Integrations](#form-integrations) table below for every checkbox and hook), and — for most — an Auto-inject/Shortcode-only radio (`mode_{integration}`). WordPress Core, WooCommerce (Classic + Blocks separately), Easy Digital Downloads, Elementor, and every form-builder plugin listed under Form Integrations each get their own card.

#### Security tab

| Field | Option key |
|---|---|
| Enable Replay Protection | `replay_protection` (default on for fresh installs) |
| Enable Honeypot Fallback Field | `honeypot_enabled` |
| Skip for Logged-in Users | `whitelist_loggedin` |
| IP Address Whitelist | `whitelist_ips` (textarea, one pattern per line) |
| User Agent Whitelist | `whitelist_user_agents` (textarea) |
| Trust Cloudflare/Proxy Headers | `trust_proxy` |
| Trusted Proxy IPs | `trusted_proxies` (textarea, IPs/CIDRs) |

##### Account & Login Security (card within the Security tab)

| Field | Option key | Notes |
|---|---|---|
| Login Lockout | `login_lockout_enabled` | checkbox, default off; see `Core\Login_Lockout` |
| Max Failed Attempts | `login_lockout_max_attempts` | integer, default 5, clamped 3–20 |
| Lockout Duration (minutes) | `login_lockout_minutes` | integer, default 15, clamped 1–1440; also the rolling window attempts are counted over |
| Disable XML-RPC | `disable_xmlrpc` | checkbox, default off — `add_filter('xmlrpc_enabled', '__return_false')` |
| Block User Enumeration | `block_user_enumeration` | checkbox, default off; see `Core\Enumeration_Guard` |

#### Advanced tab (via the "Advanced" dropdown)

| Field | Option key |
|---|---|
| Development Mode (Warn-only) | `dev_mode_warn_only` |
| Test Mode (per integration) | `test_mode_integrations` (multi-select against `Turnstile_Validator::get_all_integration_keys()`) |
| Cloudflare outage failsafe | `cf_failsafe_enabled` |

#### Log tab

Not part of the settings form — reads live data via `Turnstile_Validator::get_metrics_snapshot()`, `::get_integration_analytics()`, `::get_recent_event_log()`, `Site_Health::get_protection_states()`, and `Settings_UI::get_operational_alerts()`. Renders: a Protection Health state list, Active protection alerts, five "Your site impact" stat tiles (checks/passed/failed/retries/friction-rate), a Challenge Performance section (`Turnstile_Validator::get_performance_report()` for 7/14/30 days, pre-rendered as three panels switched client-side in `admin.js`; four stat tiles, two inline-SVG daily bar charts with per-day `<title>` tooltips, a paginated per-form table, a per-period CSV export and "Reset performance data" via `admin-post.php?action=kitgenix_turnstile_clear_performance`), a searchable/paginated Integration Health Matrix table, and a searchable/filterable/paginated Recent Diagnostic Log table with a category legend. Includes: "Clear log" (`admin-post.php?action=kitgenix_turnstile_clear_event_log`), an auto-delete retention `<select>` (7/14/30 days, `admin-post.php?action=kitgenix_turnstile_save_log_retention`), "Copy recent log" (client-side clipboard), and two CSV export links.

#### Support tab

Donate/marketing content (PayPal donate link, documentation/support links, Facebook group, social links) — no settings stored here.

#### Portability tab

Export form (`admin-post.php?action=kitgenix_turnstile_export_settings`, checkbox to include keys) and Import form (`admin-post.php?action=kitgenix_turnstile_import_settings`, file upload + Replace/Merge radio), both nonce-protected, handled by `Admin\Settings_Transfer`.

### Sidebar

Rendered on every tab via `Settings_UI::render_sidebar()`: "Need Help?" (documentation + support links), "Visit Our Official Facebook Group", and a "Follow Us" social-icon grid.

### Option storage

All of the above (except `kitgenix_turnstile_log_retention_days`, a handful of diagnostic/transient options, and the 2.3.0 tabs, which use `kitgenix_turnstile_security_settings`, `kitgenix_turnstile_cloudflare` and `kitgenix_turnstile_fleet` — see [Data Storage](#data-storage)) is stored as **one** serialized array option: `kitgenix_captcha_for_cloudflare_turnstile_settings`, registered via `register_setting('kitgenix_captcha_for_cloudflare_turnstile_settings_group', ...)` with `Admin_Options::sanitize()` as its `sanitize_callback`.

## 2.3.0 protection features

All 2.3.0 settings live in the `kitgenix_turnstile_security_settings` option (`Core\Security_Settings`, not autoloaded), split into five groups that are saved independently. Everything is off by default except the sub-options noted.

### Adaptive risk (`risk` group, Protection → Adaptive Risk)

| Key | Default | Notes |
|---|---|---|
| `risk_enabled` | 0 | Master switch (`kitgenix_turnstile_risk_engine_enabled`) |
| `risk_invisible_low` | 1 | Low risk renders the widget with `data-appearance="interaction-only"` |
| `risk_low_threshold` / `risk_high_threshold` | 20 / 60 | Score bands; high is forced above low |
| `risk_block_enabled` / `risk_block_threshold` | 0 / 90 (50–100) | Hard block before siteverify (`risk_blocked`) |
| `risk_trust_enabled` / `risk_trust_passes` / `risk_trust_days` | 0 / 3 / 30 | Trusted-visitor cookie |
| `risk_min_submit_seconds` | 3 | Faster submissions add the `too_fast` signal |
| `risk_high_risk_countries` / `risk_trusted_countries` | '' | ISO-3166 codes, comma-separated |
| `risk_stepup_site_key` / `risk_stepup_secret_key` | '' | Optional second Turnstile widget; the secret is stored encrypted and only kept while a step-up site key is set |

**Signals** (points; `kitgenix_turnstile_risk_signals` can add/remove/re-weight): `ip_failures` 8 each (max 40), `honeypot_trips` 25 each (max 50), `recent_passes` −5 each (min −15), `network_failures` 2 each (max 20, from the /24 or /48), `velocity` 15–30 (10+ checks in 10 minutes), `tor_exit` 30 (`CF-IPCountry: T1`), `high_risk_country` 25, `trusted_country` −10, `no_user_agent` 20, `automation_user_agent` 30, `no_accept_language` 10, `render_stamp_tampered` 15, `too_fast` 30, `trusted_visitor` −20. Score is clamped to 0–100. Country/Tor signals require `Client_IP::headers_trusted()` (Trust Cloudflare/Proxy Headers + `REMOTE_ADDR` in the trusted proxy list).

**Modes** (`Risk_Engine::decide()`, filter `kitgenix_turnstile_risk_mode`): `skip` (trusted cookie, never for `Risk_Engine::is_never_skip()` integrations — login/registration/password/membership/EDD account), `invisible`, `managed`, `stepup` (only when both step-up keys are set; otherwise `managed`), `block`.

**Flow.** `public.js` calls `GET kitgenix-turnstile/v1/risk` (no-store) before rendering and receives `{mode, rt, sitekey, variant}`; it adds hidden `kitgenix_ts_rt` (signed render timestamp) and `kitgenix_ts_variant` fields, rewrites `data-sitekey`/`data-appearance` on this plugin's own containers, and wraps `turnstile.render()` once so explicit renders get the same treatment. Skip mode collapses the container (`.kitgenix-ts-risk-skip`) and inserts a marker. If the endpoint doesn't answer within `timeout_ms` (2000) the page renders normally. Server side, `Turnstile_Validator` calls `Risk_Engine::gate_before()` after the nonce/honeypot checks (block, or allow a trusted skip with code `risk_trusted_skip`) and `gate_after()` after a successful siteverify (a high-risk request that solved the normal widget fails with `risk_stepup_required`). When `kitgenix_ts_variant=stepup` is posted, `kitgenix_turnstile_verify_secret` swaps in the step-up secret. Outcomes are learned from `kitgenix_turnstile_verification_outcome` and `wp_login_failed`; per-IP and per-network rows are transients `kitgenix_turnstile_risk_{hmac}` (24 h). The trust cookie `kitgenix_ts_trust` is `base64url(JSON{passes, issued, expires, network hash, User-Agent hash}).hmac` (HMAC-SHA256 keyed with `wp_salt('secure_auth')`), so it only validates from the same /24 (IPv4) or /48 (IPv6) network and browser; any failure deletes it.

### Content spam (`spam` group, Protection → Content Spam)

| Key | Default | Notes |
|---|---|---|
| `spam_mode` | `off` | `off` / `log` / `block` |
| `spam_disposable` | 1 | Bundled list (`includes/data/disposable-domains.php`, 144 domains, `kitgenix_turnstile_disposable_domains`), parent-domain matching |
| `spam_custom_disposable` / `spam_allowed_domains` | '' | One domain per line; allowlist wins |
| `spam_max_links` | 3 (0–100) | `http(s)://` and `www.` links across all fields; 0 = off |
| `spam_keywords` | '' | One per line, whole-word/phrase, case-insensitive |
| `spam_use_wp_disallowed` | 0 | Also use core's `disallowed_keys` |
| `spam_velocity_max` / `spam_velocity_minutes` | 5 / 10 | Per-IP (HMAC-keyed transient `kitgenix_turnstile_spamv_*`); 0 = off |
| `spam_blocklist` | '' | IPs, IPv4/IPv6 CIDRs, emails, `@domain` (`kitgenix_turnstile_spam_blocklist`) |
| `spam_comment_action` | `spam` | `spam` / `hold` / `reject` for WordPress comments |

`Spam_Guard::gate_after()` runs inside the validator after Cloudflare succeeds and before the token is marked used, for every integration except those with no free text (`Spam_Guard::NO_CONTENT`: sign-in, lost/reset password, WooCommerce login and pay-for-order, EDD checkout, setup check) and comment-style ones (WordPress comments, WooCommerce reviews, wpDiscuz), which go through `pre_comment_approved` instead (skipping pingbacks/trackbacks and users who can `moderate_comments`). Registration forms are scored, so disposable-email sign-ups are caught. Fields whose names look like passwords, tokens, nonces, secrets or card details are never scored; `kitgenix_turnstile_spam_check_integration` can switch scoring off per integration. In `log` mode matches are recorded as `spam-logged` events and the submission passes. Reason codes: `spam_blocklist_ip`, `spam_blocklist_email`, `spam_disposable_email`, `spam_too_many_links`, `spam_keyword`, `spam_velocity` (`kitgenix_turnstile_spam_reasons` filter). The block message is filterable via `kitgenix_turnstile_spam_message`.

### Breached passwords (`password` group, Protection → Two-Factor & Passwords)

| Key | Default | Notes |
|---|---|---|
| `pwned_mode` | `off` | `off` / `notify` / `require` |
| `pwned_check_on_change` | 1 | Validate new passwords on profile, reset, WooCommerce account details and registration |
| `pwned_min_count` | 1 (1–1000) | Minimum breach count to count as breached |

Lookups: `GET https://api.pwnedpasswords.com/range/{5-char SHA-1 prefix}` with `Add-Padding: true`, 5 s timeout (`kitgenix_turnstile_pwned_api_url`, `kitgenix_turnstile_pwned_timeout`). On `authenticate` (priority 60, after core's password check; skipped for Application Passwords), the result is cached in user meta `kitgenix_ts_pwned_checked` (`{m: hmac(user_pass), t}`) for 30 days and `kitgenix_ts_pwned` holds the flag timestamp. `require` returns `WP_Error('kitgenix_breached_password')` and calls `retrieve_password()` at most hourly. API failure → allow. The admin report and "Force reset" (`pwned_force_reset` op) live on the same tab.

### Two-factor authentication (`twofactor` group, Protection → Two-Factor & Passwords)

| Key | Default | Notes |
|---|---|---|
| `tfa_enabled` | 0 | Master switch |
| `tfa_totp` / `tfa_passkeys` | 1 / 1 | Methods offered (at least one stays on) |
| `tfa_required_roles` | `['administrator']` | Roles that must enrol (`kitgenix_turnstile_2fa_required`) |
| `tfa_grace_days` | 7 (0–90) | From first admin visit (`kitgenix_ts_2fa_grace_start`) |
| `tfa_passkey_login` | 0 | "Sign in with a passkey" button on wp-login.php |
| `tfa_block_xmlrpc` | 1 | Refuse XML-RPC password logins for enrolled users |
| `tfa_remember_days` | 0 (0–90) | "Remember this device" cookie lifetime |

**Login flow.** `capture_session_token()` (on `set_logged_in_cookie`) records the session tokens WordPress issues; `maybe_interrupt_login()` (on `wp_login`, priority `PHP_INT_MAX`) destroys them, clears the auth cookies, stores a login session in `kitgenix_ts_2fa_login` (`hash = hmac(token)`, 10-minute expiry, attempts, remember, redirect, WebAuthn challenge) and either renders the second step directly (wp-login.php) or sets the HttpOnly `kitgenix_ts_2fa_pending` cookie and redirects to `wp-login.php?action=kitgenix_2fa` (other sign-in forms). The second step accepts a TOTP code (`Totp::verify()`, ±1 step, last-used step stored in `kitgenix_ts_2fa_totp_last`), a backup code (HMAC-hashed, single-use) or a passkey assertion; after 5 failures the session is deleted. REST/AJAX/XML-RPC logins for enrolled users have their sessions refused. **Passkey sign-in** (`action=kitgenix_passkey`) uses a 5-minute challenge transient `kitgenix_turnstile_pk_{state}` from the `kitgenix_ts_passkey_login_options` AJAX action, looks the user up by `kitgenix_ts_2fa_handle`, and requires user verification. **Enrolment** AJAX actions (`kitgenix_ts_2fa_{totp_setup,totp_enable,totp_disable,backup_generate,passkey_options,passkey_register,passkey_delete,reset_user}`) use nonce `kitgenix_ts_2fa_{user_id}`; setup actions are restricted to the account owner, removal/reset to users who can `edit_user` (reset also needs `promote_users` for others). The RP ID is the site host (`kitgenix_turnstile_webauthn_rp_id`); allowed origins come from the site, home and admin URLs (`kitgenix_turnstile_webauthn_origins`).

### Cloudflare dashboard and edge rules (Cloudflare tab)

State lives in `kitgenix_turnstile_cloudflare` (`token` encrypted, `zone_id`, `zone_name`, `account_id`, `plan`, `connected_at`, `edge_rules`). The token comes from `KITGENIX_TURNSTILE_CF_API_TOKEN` (constant, then environment), else the option. Zone discovery walks up the home URL's host labels (IP addresses and single-label hosts are refused with a clear message). Requests: `GET /zones?name=`, `POST /graphql` (dashboard), `GET|PUT /zones/{id}/rulesets/phases/{phase}/entrypoint`, `POST|PATCH|DELETE /zones/{id}/rulesets/{ruleset}/rules[/{rule}]`; timeout 15 s (`kitgenix_turnstile_cf_api_timeout`).

Edge rule catalogue (`Edge_Rules::definitions()`, `kitgenix_turnstile_edge_rule_definitions`): `kitgenix_ts_xmlrpc`, `kitgenix_ts_rest_users`, `kitgenix_ts_author_enum`, `kitgenix_ts_login_ratelimit` (5 POSTs / 10 s per IP and colo, 10 s block — Free-plan values) and `kitgenix_ts_login_challenge` (off by default). Every expression is scoped to the site host (and home host for front-end rules) plus any subdirectory path. Deploy creates the phase entrypoint only on 404, otherwise POSTs new rules or PATCHes rules whose `ref` already exists; rollback DELETEs by stored rule ID (404 counts as removed); "Refresh status" reconciles with the live rulesets (adopts live `kitgenix_ts_*` rules, forgets missing ones, and reports `unknown` without changing records when a phase can't be read).

### Fleet (`fleet` group + `kitgenix_turnstile_fleet` option, Advanced → Agency & Fleet)

| Key | Default | Notes |
|---|---|---|
| `fleet_child_enabled` | 0 | Accept pairing and signed requests from a hub |
| `fleet_allow_keys` | 1 | Accept Site Key/Secret Key from the hub |

The fleet option holds this site's `uuid`, `sites` (hub side: per-site URL, REST base, encrypted secret, last status, overrides) and `hub` (child side: hub UUID, name, URL, encrypted secret). Pushable groups (`Fleet::group_labels()`): `keys`, `display`, `integrations`, `security`, `risk`, `spam`, `password`, `twofactor`; main-settings keys are mapped to groups by `Fleet::main_key_group()`. Apply on the child goes through `Admin_Options::sanitize_imported_settings()` + `save_trusted()` and `Security_Settings::apply_groups()`; boolean keys missing from a pushed group are set to off. Signing: `X-Kitgenix-Fleet` (hub UUID), `X-Kitgenix-Timestamp`, `X-Kitgenix-Nonce`, `X-Kitgenix-Signature = hmac_sha256(secret, METHOD\nroute\ntimestamp\nnonce\nsha256(body))`; ±300 s window; nonces remembered for 600 s (`kitgenix_turnstile_fleet_n_*`). Pairing code: hash in `kitgenix_turnstile_fleet_code` (10 min); the plain code is also kept for 10 minutes in `kitgenix_turnstile_fleet_code_plain_{user_id}` only so the generating admin can see it after the redirect. Hub requests try the stored REST base, `/wp-json/`, then `?rest_route=`.

### Public API (`includes/functions-public-api.php`)

`kitgenix_turnstile_api_version()`, `kitgenix_turnstile_is_ready()`, `kitgenix_turnstile_get_client_ip()`, `kitgenix_turnstile_get_country()`, `kitgenix_turnstile_assess_request( array $context = [] )`, `kitgenix_turnstile_is_request_risky( ?int $threshold = null )`, `kitgenix_turnstile_verify( ?string $token = null, string $context = 'kitgenix-ecosystem' )` (runs the full validator including risk/spam gates and logs under `$context`), `kitgenix_turnstile_last_error()`, `kitgenix_turnstile_render_widget( string $context )` (container + honeypot + nonce + public assets), `kitgenix_turnstile_check_spam( array $fields )`. All are guarded with `function_exists()` at definition so they can't fatally collide.

## Turnstile Integration

### Client-side widget rendering

Every integration echoes the same three-part markup (built by shared helpers, never hand-rolled per integration):

1. A WordPress nonce field: `wp_nonce_field('kitgenix_captcha_for_cloudflare_turnstile_action', 'kitgenix_captcha_for_cloudflare_turnstile_nonce')` (Ninja Forms and WooCommerce Blocks are exceptions — see their sections below, since they don't submit as classic forms).
2. A hidden `<input type="hidden" name="cf-turnstile-response" value="" />` that JS populates once solved.
3. A container `<div class="cf-turnstile" data-sitekey="..." data-theme="..." data-size="..." data-appearance="..." [data-language="..."]></div>`, built by `Script_Handler::get_widget_data_attributes($integrationKey, $siteKey)`, which resolves theme/size/language per-integration overrides (falling back to the global Display settings) via `get_effective_theme()`, `get_effective_size()`, `get_effective_appearance()`, `get_effective_language_override()`.

The container is deliberately **never** rendered with `turnstile.render()` in PHP — every integration only emits the placeholder `<div>`; actual rendering happens centrally in `assets/js/public.js`'s `KitgenixCaptchaForCloudflareTurnstile.renderWidgets()` (and its per-plugin variants: `renderElementorWidgets()`, `renderGravityFormsWidgets()`, `renderFormidableFormsWidgets()`, `renderForminatorWidgets()`, `renderJetpackFormsWidgets()`, `renderKadenceFormsWidgets()` — the last defined conditionally only if Kadence is enabled), which:

- Calls `turnstile.render(el, params)` with `sitekey`, `theme`, `size` (mapped through `sizeMap` to Cloudflare's `compact`/`normal`/`flexible`), `appearance`, optional `language`, and `callback`/`expired-callback`/`error-callback`/`unsupported-callback`/`timeout-callback` handlers.
- Always calls `turnstile.remove(el)` (`_safeRemoveWidget()`) before re-rendering into a container, to avoid Cloudflare's "Cannot find Widget" warnings from a stale registered widget ID (fixed in 2.0.2).
- Writes the solved token into the nearest `input[name="cf-turnstile-response"]` (`setResponseInput()`), and — for MailPoet forms specifically — also into `input[name="data[cf-turnstile-response]"]`.
- Optionally disables the submit button until a token is present (`disable_submit` setting), unless `appearance === 'interaction-only'`, in which case the submit stays enabled and is only disabled if a visible challenge actually becomes necessary (unsupported/timeout/error callbacks).
- Auto-resets the widget after an idle period with no token, or after a token-age period once solved, both governed by the filterable `kitgenix_turnstile_freshness_ms` (default 150000ms / 2.5 minutes).
- Watches the DOM via `MutationObserver` for dynamically added `.cf-turnstile` containers (AJAX-rendered forms, popups) and re-initializes.
- Exposes `window.KitgenixCaptchaForCloudflareTurnstile` globally, with `getLastToken()` used by the WooCommerce Blocks `fetch()`-patching bridge (see below) to attach the token to Store API requests without a DOM lookup.

The Cloudflare script itself is loaded from `https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=kitgenix_captcha_for_cloudflare_turnstile_TurnstileOnLoad` (with `&hl={language}` appended when a non-`auto` language is set), registered with **no version query string** (`$ver = null`) deliberately — appending `?ver=` to Cloudflare's own CDN URL previously triggered a console warning from Turnstile's own script about an unrecognized parameter (fixed in 2.0.2). It loads with `strategy: 'async'` on WP ≥ 6.3, or `wp_script_add_data($handle, 'async', true)` on WP 5.7–6.2. `wp_resource_hints` is filtered to add a `preconnect`/`dns-prefetch` hint for `https://challenges.cloudflare.com`.

### Server-side verification

The single verification entry point is `Turnstile_Validator::verify_with_site(string $token, string $integration = ''): bool` (private, called internally by `is_valid_submission()` and `validate_token()`), memoized per-request per-token (`self::$verified_tokens`):

- **Endpoint**: `POST https://challenges.cloudflare.com/turnstile/v0/siteverify` (filterable via `kitgenix_turnstile_siteverify_url`), called through `wp_remote_post()`.
- **Request body**: `secret` (the configured/overridden Secret Key), `response` (the token), `idempotency_key` (a `wp_generate_uuid4()` UUID, identical across retries of the same call), and `remoteip` (the resolved client IP from `Client_IP::get()`, filterable via `kitgenix_turnstile_remote_ip`) — `remoteip` is omitted entirely when the `kitgenix_turnstile_send_remoteip` filter returns `false`.
- **Request args**: `timeout` (filterable `kitgenix_turnstile_siteverify_timeout`, default 10s), `headers` (`User-Agent: kitgenix-captcha-for-cloudflare-turnstile/{version}`, `Accept: application/json`), `sslverify` (filterable `kitgenify_turnstile_siteverify_sslverify` — sic, actually `kitgenix_turnstile_siteverify_sslverify`, default `true`), all assembled into an `$args` array further filterable wholesale via `kitgenix_turnstile_siteverify_http_args`.
- **Retry**: on a transport-level failure (`is_wp_error()` or no response) the request is retried once, reusing the same `idempotency_key`, before being recorded as `http_error` and returning `false`. A well-formed but unsuccessful Cloudflare response (e.g. `invalid-input-response`) is never retried.
- **Response handling**: otherwise JSON-decodes the body; `success` (bool) determines the return value; `error-codes` (array) is captured for diagnostics/messages. On success, `evaluate_action_hostname()` additionally compares the response's `action`/`hostname` fields against the integration's expected group (via `Script_Handler::get_integration_analytics_key_map()`) and a hostname allowlist — see the action/hostname feature above.
- **Latency**: round-trip time in milliseconds is measured (`microtime(true)` before/after the *last* attempt) and stored as `self::$last_latency_ms`, surfaced in the recent event log and CSV exports, reset to `0` at the start of every public call so `0` reliably means "no siteverify call was made this request" (honeypot/nonce/token-missing short-circuits).

`Turnstile_Validator::is_valid_submission(bool $require_nonce = true, string $integration = 'general', bool $check_replay = true): bool` is the primary integration entry point (form-based flows with a nonce field). Its order of checks:

1. `Cloudflare_Health::failsafe_active()` — if the outage failsafe is enabled and Cloudflare is confirmed down, allow through immediately (`allow_via_failsafe()`).
2. Honeypot check (`is_honeypot_tripped()`) — before Cloudflare is contacted at all.
3. Nonce check (`wp_verify_nonce($nonce, 'kitgenix_captcha_for_cloudflare_turnstile_action')`) when `$require_nonce`. A missing/invalid nonce on an integration outside `nonce_is_soft_checked()`'s critical list, on a site where `page_caching_detected()` (`WP_CACHE`) is true, does not hard-fail here — it falls through to the token check instead, tagged `nonce_invalid_soft_bypass` on success.
4. Token extraction (`get_token_from_request()`) — prefers `$_SERVER['HTTP_X_TURNSTILE_TOKEN']`, then `$_POST['cf-turnstile-response']` (re-verifying the plugin nonce if present), then the `kitgenix_turnstile_token_from_request` filter.
5. `verify_with_site($token, $integration)`.
6. Replay check (`is_replay()`) when `$check_replay` is true; otherwise the token is left unmarked for the caller to mark used later.
7. On any failure step, returns `dev_mode_enabled($integration)` (true only if site-wide Developer Mode or that integration's Test Mode is on) instead of hard `false` — meaning the *effective* return value can be `true` even though validation genuinely failed, all failures/passes are still recorded either way (subject to the flood guard on failures — see `record_outcome()` above).

`Turnstile_Validator::validate_token(string $token, string $integration = 'general', bool $check_replay = true): bool` is the header/JSON-payload variant used by integrations that don't submit classic `$_POST` fields (Ninja Forms via `X-Turnstile-Token` header, WooCommerce Blocks Store API, MailPoet, Elementor's token-agnostic paths) — same failsafe/honeypot/verify/replay/dev-mode flow, minus the nonce step.

### Error handling

Cloudflare's documented `error-codes` (and several plugin-internal markers) are mapped to friendly, localized, filterable messages by `message_from_error_codes()` (first matching code wins) and exposed via `Turnstile_Validator::get_error_message(string $context = '')`, which additionally:
- Special-cases `replay_detected` with its own filterable message (`kitgenix_turnstile_replay_message`).
- Applies the admin's `error_message` setting override when non-empty.
- Applies a context-specific filter `kitgenix_captcha_for_cloudflare_turnstile_{context}_turnstile_error_message` (e.g. `..._wp_core_turnstile_error_message`, `..._woocommerce_turnstile_error_message`) so each integration's displayed message can be customized independently.

Every failure and success is additionally classified into a human-readable `{category, note}` pair by `get_event_category_and_note()` for the Log tab (categories: `passed`, `honeypot-blocked`, `cached-or-expired-page`, `widget-not-loaded`, `token-rejected`, `token-expired`, `replay-blocked`, `config-error`, `network-error`, `cloudflare-error`, `bad-request`, `blocked` (fallback)).

### Configuration options affecting widget rendering

Theme (`auto`/`light`/`dark`), Widget Size (`normal`/`compact`/`flexible` — legacy `small` maps to `compact`), Appearance (`always`/`interaction-only`), Language (30 total options, `auto` plus 29 Turnstile-supported language codes) — each settable globally under Display and overridable per integration under "Per-Integration Widget Overrides".

## Form Integrations

Every integration below follows the same shape: render the widget (auto-inject unless "Shortcode only" mode is selected), and call `Turnstile_Validator::is_valid_submission()`/`::validate_token()` on the plugin's own real submit/validation hook. "Auto vs Shortcode" only ever controls *placement*; validation is registered unconditionally in every case reviewed.

| Integration | Enable option(s) | Render hook(s) | Validation hook(s) | Notes |
|---|---|---|---|---|
| **WordPress Core** — Login | `enable_wordpress`, `wp_login_form` | `login_form`, `login_form_middle` filter (for `wp_login_form()` custom screens) | `authenticate` filter (priority 30) | Enforced when the request is handled by `wp-login.php` (decided from `$pagenow` / `SCRIPT_FILENAME`, never the raw `REQUEST_URI`, so path variants like `//wp-login.php` cannot skip it) or when the Turnstile fields are present (e.g. `wp_login_form()` on other pages); skips XML-RPC/REST auth requests and empty-username/password pre-fails; `kitgenix_turnstile_skip_wp_login_validation` filter available |
| **WordPress Core** — Register | `wp_register_form` | `register_form` | `registration_errors` filter | |
| **WordPress Core** — Lost/Reset Password | `wp_lostpassword_form` | `lostpassword_form`, `resetpass_form` | `lostpassword_post`, `validate_password_reset` | Skips when an admin is resetting another user's password from wp-admin |
| **WordPress Core** — Comments | `wp_comments_form` | `comment_form_submit_field` filter | `preprocess_comment` filter | Shares the comment system with WooCommerce product reviews and wpDiscuz; routing decided by `should_handle_comment_form()` + the `kitgenix_turnstile_handle_comment_form` filter; defers entirely to wpDiscuz when that integration is active |
| **WooCommerce** — Classic Checkout | `enable_woocommerce`, `wc_checkout_form` | `woocommerce_review_order_before_submit` | `woocommerce_checkout_process`, `woocommerce_after_checkout_validation` (once per request, replay check skipped; token marked used on `woocommerce_thankyou`) | |
| **WooCommerce** — Blocks Checkout | `mode_woocommerce_blocks` | `render_block_woocommerce/checkout-actions-block` filter (regex-inserted before the Place Order button) | `rest_request_before_callbacks` filter, scoped to POST `/wc/store/*checkout*` routes | Token via `X-Turnstile-Token` header or `extensions.kitgenix_captcha_for_cloudflare_turnstile_turnstile.token`; verified marker written to order meta `_kitgenix_turnstile_verified` via `WC_Order::update_meta_data()`+`save()` (HPOS-safe) on `woocommerce_store_api_checkout_update_order_from_request` |
| **WooCommerce** — Pay for Order | `enable_woocommerce`, `wc_pay_order_form` | `woocommerce_pay_order_before_submit` (always auto-injected; ignores `mode_woocommerce` because `form-pay.php` has no editable content for a shortcode) | `woocommerce_before_pay_action` (once per request, replay check on). Fires only after WooCommerce's own `woocommerce-pay` nonce, order-key and `needs_payment()` checks; the error notice it adds makes `WC_Form_Handler::pay_action()` skip the gateway's `process_payment()` | Independent of `wc_checkout_form` — the order-pay page never fires the classic checkout hooks. Analytics key `woocommerce-pay-order`. Off by default |
| **WooCommerce** — Login | `wc_login_form` | `woocommerce_login_form` | `woocommerce_process_login_errors` filter + legacy `woocommerce_login_errors` filter (memoized once per request) | |
| **WooCommerce** — Registration | `wc_register_form` | `woocommerce_register_form` | `woocommerce_registration_errors` filter | Replaced the broken `woocommerce_register_post`+`wc_add_notice()` pattern which never actually blocked account creation |
| **WooCommerce** — Lost/Reset Password | `wc_lostpassword_form` | `woocommerce_lostpassword_form`, `woocommerce_resetpassword_form`, `woocommerce_reset_password_form` | `woocommerce_reset_password_validation` (2nd step); `lostpassword_post` (1st step, only registered when WP Core's own lost-password setting is off, scoped via WooCommerce's `wc_reset_password` POST marker) | |
| **WooCommerce** — Product Reviews | `wc_reviews_form` | shared with WP Core comments (`comment_form_submit_field`) | shared with WP Core comments (`preprocess_comment`) | Separate toggle from blog comments; uses the `woocommerce` message context |
| **Easy Digital Downloads** — Checkout | `enable_edd`, `edd_checkout_form` | `edd_purchase_form_before_submit` | `edd_checkout_error_checks` (replay check skipped; marked used on `edd_complete_purchase`) | |
| **Easy Digital Downloads** — Login | `edd_login_form` | `edd_login_form` filter | `authenticate` filter (priority 30, scoped via `$_POST['edd_login_nonce']`) | Replaced the non-existent `edd_process_login_form` action |
| **Easy Digital Downloads** — Registration | `edd_register_form` | `edd_register_fields_after` | `edd_process_register_form` | |
| **Easy Digital Downloads** — Profile Editor | `edd_profile_form` | `edd_profile_editor_after_password_fields` | `edd_pre_update_user_profile` | |
| **Elementor Pro Forms** | `enable_elementor` | `elementor_pro/forms/render_form_after_fields` | `elementor_pro/forms/validation` | Also a `wp_footer` fallback injector (`fallback_inject_widget()`) for Elementor free forms lacking the Pro render hook |
| **Elementor Atomic Forms** (Editor V4 `e-form`) | `enable_elementor` | Client-side only: `assets/js/elementor.js` injects the container before the submit button (no PHP render hook exists) | `wp_ajax(_nopriv)_elementor_pro_atomic_forms_send_form` at priority 1, before Elementor Pro's handler (priority 10) | Elementor posts Atomic Forms via `fetch()` with only its own `form_fields`, so `elementor.js` appends `cf-turnstile-response` (and the honeypot) to that FormData and resets the widget after each response. A capture-phase `submit` listener blocks token-less submits before Alpine's handler. Widget settings reach JS via `window.KitgenixCaptchaForCloudflareTurnstileElementorConfig` |
| **Contact Form 7** | `enable_cf7` | `wpcf7_form_elements` filter | `wpcf7_validate` filter | Shortcode-only mode still registers a `wpcf7_form_elements` filter to run `do_shortcode()` (fixed a 2.0.0 bypass where shortcode-only submissions skipped validation entirely) |
| **WPForms** | `enable_wpforms` | `wpforms_display_after_fields`, `wpforms_display_submit_before` | `wpforms_process` (priority 9) | Shortcode-only mode additionally registers a `wpforms_display_fields` filter (`process_shortcodes_in_wpforms_fields`) to run `do_shortcode()` on field output |
| **Fluent Forms** | `enable_fluentforms` | `fluentform_rendering_field_data` filter + `fluentform/render_item_submit_button` fallback | `fluentform/validation_errors` filter | Replaced the non-existent `fluentform_submit_validation` hook |
| **Gravity Forms** | `enable_gravityforms` | `gform_submit_button` filter | `gform_validation` filter | |
| **Formidable Forms** | `enable_formidableforms` | `frm_submit_button_html` filter | `frm_validate_entry` action | |
| **Forminator** | `enable_forminator` | `forminator_render_form_submit_markup` filter | `forminator_custom_form_submit_errors` filter | |
| **Jetpack Forms** | `enable_jetpackforms` | `jetpack_contact_form_html` filter | `jetpack_contact_form_is_spam` filter (priority 9) | |
| **Kadence Forms** | `enable_kadenceforms` | `wp_footer` inline-script injector (no PHP render filter exists for the Advanced Form block) | `kadence_blocks_advanced_form_submission_reject` filter | Only the "Form (Adv)" block (`Kadence_Blocks_Advanced_Form_Block`) is protectable — the classic Kadence "Form" block has no pre-actions rejection hook at all |
| **JetFormBuilder** | `enable_jetformbuilder` | `jet-form-builder/after-start-form-row` (submit-row heuristic) | `jet-form-builder/form-handler/before-send`, throws `Jet_Form_Builder\Exceptions\Action_Exception` on failure | |
| **Ninja Forms** | `enable_ninjaforms` | `wp_footer` inline script + `MutationObserver` (Ninja Forms is fully client-rendered) | `ninja_forms_submit_data` filter; failure short-circuits via `wp_send_json()` directly (writing to `errors.form` is silently ignored by NF) | No nonce field is submitted (JSON blob transport); token instead sent via `X-Turnstile-Token` header through a patched `XMLHttpRequest.prototype.send` |
| **bbPress** | `enable_bbpress` | `bbp_theme_before_{topic,reply}_form_submit_{wrapper,button}`, `bbp_theme_before_forum_form_submit_wrapper` (forum only gets the wrapper hook, no button hook), `bbp_theme_after_{topic,reply,forum}_form` | `bbp_new_topic_pre_extras`, `bbp_new_reply_pre_extras`, `bbp_new_forum_pre_extras` | `bbp_new_forum_pre_insert` deliberately not used — it's a filter, not an action, and hooking it broke forum data |
| **BuddyPress** | `enable_buddypress` | `bp_before_registration_submit_buttons`, `bp_before_activity_post_form` | `bp_actions` (priority 1), scoped to the registration page via `bp_is_register_page()` | Redirects with `bp_core_add_message()`/`bp_core_redirect()` (or `wp_safe_redirect()` fallback) on failure rather than blocking inline |
| **wpDiscuz** | `enable_wpdiscuz` | `wpdiscuz_submit_button_before` | `wpdiscuz_before_comment_post` | WP Core comments defers to this integration when active, to avoid double handling |
| **MailPoet** | `enable_mailpoet` | `mailpoet_form_widget_post_process` filter | `mailpoet_subscription_before_subscribe` action, throws `MailPoet\UnexpectedValueException` on failure | No WP nonce is exposed on this hook; token read directly from `$_POST['data']['cf-turnstile-response']` or `$_POST['cf-turnstile-response']` |
| **MemberPress** | `enable_memberpress` | `mepr-checkout-before-submit` | `mepr-validate-signup` filter | |
| **Paid Memberships Pro** | `enable_paidmembershipspro` | `pmpro_checkout_before_submit_button` | `pmpro_registration_checks` filter (replay check skipped; marked used on `pmpro_after_change_membership_level`) | |
| **Ultimate Member** | `enable_ultimatemember` | `um_after_login_fields`, `um_after_register_fields`, `um_after_password_reset_fields` | `um_submit_form_errors_hook_login`, `um_submit_form_errors_hook__registration`, `um_reset_password_errors_hook` (priority 20, memoized once per request) | |

## Hooks Reference

### WordPress/WooCommerce/third-party hooks this plugin consumes

The tables above list every third-party action/filter each integration hooks into. Additional plugin-internal/WordPress-core hooks used outside the per-integration tables:

| Hook | Type | Used for |
|---|---|---|
| `admin_menu` (priority 5) | action | `kitgenix_ensure_admin_menu()` |
| `admin_menu` | action | `Settings_UI::register_menu()` |
| `init` | action | `kitgenix_captcha_for_cloudflare_turnstile_register_icons()`, `Turnstile_Shortcode::register_shortcode()` |
| `admin_enqueue_scripts` | action | Kitgenix admin-UI stylesheet registration, Kitgenix Hub assets, `Script_Handler::enqueue_admin_assets()`, `Settings_UI::enqueue_assets()` |
| `wp_enqueue_scripts` / `login_enqueue_scripts` | action | `Script_Handler::enqueue_public_assets()` |
| `wp_print_scripts` (priority 99) | action | `Script_Handler::detect_duplicate_loader()` |
| `login_enqueue_scripts` / `admin_enqueue_scripts` (priority 99) | action | Late centering CSS (`align_login_turnstile()`, `align_admin_turnstile()`) |
| `wp_resource_hints` | filter | Preconnect/dns-prefetch hint for Cloudflare's domain |
| `admin_notices` | action | Duplicate-loader notice, operational alerts, dev-mode notice, setup-verification notice, import/export result notices |
| `admin_init` | action | Activation-redirect handler, duplicate-notice dismissal, `Admin_Options::register_settings()`, `Settings_UI::maybe_schedule_log_pruning()` |
| `admin_post_{action}` | action | `kitgenix_turnstile_export_settings`, `kitgenix_turnstile_import_settings`, `kitgenix_turnstile_export_analytics`, `kitgenix_turnstile_clear_event_log`, `kitgenix_turnstile_clear_performance`, `kitgenix_turnstile_save_log_retention` |
| `wp_ajax_kitgenix_turnstile_get_secret` | action | Reveal-secret AJAX |
| `wp_ajax_{Setup_Verification::AJAX_ACTION}` (`kitgenix_turnstile_verify_setup`) | action | Setup verification AJAX |
| `pre_option_kitgenix_captcha_for_cloudflare_turnstile_settings` | filter | `Settings_Overrides::filter_pre_option()` — merges constant/env overrides, applies `Setup_Verification::mask_runtime_settings()` |
| `pre_update_option_kitgenix_captcha_for_cloudflare_turnstile_settings` | filter | `Settings_Overrides::filter_pre_update()` — re-forces overridden key values on save |
| `before_woocommerce_init` | action | HPOS `custom_order_tables` compatibility declaration |
| `site_status_tests` | filter | `Site_Health::register_tests()` |
| `plugin_action_links_{basename}` | filter | Settings link on Plugins screen |
| `register_activation_hook` / `register_deactivation_hook` / `register_uninstall_hook` | — | Lifecycle |
| `authenticate` (priority 9999) | filter | `Login_Lockout::enforce_lockout()` — runs after every other `authenticate` callback (core's password check, this plugin's own Turnstile check at priority 30, Application Password auth) so a lockout always wins |
| `wp_login_failed` / `wp_login` | action | `Login_Lockout::on_login_failed()` / `::on_login_success()` — count/clear per-IP and per-username lockout buckets |
| `rest_pre_dispatch` | filter | `Enumeration_Guard::block_rest_users_route()` — blocks logged-out access to `/wp/v2/users` |
| `template_redirect` | action | `Enumeration_Guard::block_legacy_author_param()` — blocks the logged-out `?author=<id>` enumeration redirect |
| `xmlrpc_enabled` | filter | Forced to `false` when the "Disable XML-RPC" setting is on (`Turnstile_Loader::load_core()`) |
| `rest_api_init` | action | `Risk_Engine::register_routes()`, `Fleet::register_routes()` (2.3.0) |
| `wp_login_failed` | action | `Risk_Engine::on_login_failed()` — feeds failures into the risk score (2.3.0) |
| `pre_comment_approved` | filter | `Spam_Guard::filter_comment()` (2.3.0, when spam mode is not off) |
| `authenticate` (priority 60) | filter | `Breached_Passwords::on_authenticate()` (2.3.0) |
| `authenticate` (priority 99990) | filter | `Two_Factor::block_xmlrpc_for_2fa_users()` (2.3.0) |
| `user_profile_update_errors`, `validate_password_reset`, `woocommerce_save_account_details_errors`, `woocommerce_registration_errors` | action/filter | Breached-password checks on password change (2.3.0) |
| `profile_update`, `after_password_reset` | action | Clear the breached-password flag when the password changes (2.3.0) |
| `set_logged_in_cookie`, `wp_login` (priority `PHP_INT_MAX`) | action | Two-factor login interrupt (2.3.0) |
| `login_form_kitgenix_2fa`, `login_form_kitgenix_passkey`, `login_form`, `wp_login_errors` | action/filter | Two-factor second step, passkey sign-in button and messages (2.3.0) |
| `show_user_profile`, `edit_user_profile`, `manage_users_columns`, `manage_users_custom_column` | action/filter | Two-factor profile section and Users-list column (2.3.0) |
| `admin_init` (priority 1) | action | `Two_Factor::enforce_enrollment()` (2.3.0) |
| `admin_post_kitgenix_turnstile_feature`, `wp_ajax_kitgenix_ts_cf_dashboard` | action | `Feature_UI` (2.3.0) |

### Custom actions/filters this plugin fires (for other developers)

| Hook | Type | Arguments | Purpose |
|---|---|---|---|
| `kitgenix_captcha_for_cloudflare_turnstile_script_url` | filter | `$url, $settings` | Alter the Cloudflare `api.js` URL before enqueue |
| `kitgenix_turnstile_freshness_ms` | filter | `$ms` (default 150000) | Idle/token-age auto-reset window |
| `kitgenix_turnstile_inline_style` | filter | `$style, $context` | Inline CSS on the widget container per context (login/register/comment/buddypress/bbpress/etc.) |
| `kitgenix_turnstile_siteverify_url` | filter | `$url` | Override the siteverify endpoint |
| `kitgenix_turnstile_siteverify_timeout` | filter | `$timeout` (default 10) | HTTP timeout for siteverify |
| `kitgenix_turnstile_siteverify_sslverify` | filter | `$verify` (default true) | SSL verification for siteverify |
| `kitgenix_turnstile_siteverify_http_args` | filter | `$args, $token` | Full `wp_remote_post()` args array |
| `kitgenix_turnstile_send_remoteip` | filter | `$send` (default true) | Whether to include `remoteip` in the siteverify body |
| `kitgenix_turnstile_remote_ip` | filter | `$ip` | Override the resolved client IP before sending |
| `kitgenix_turnstile_token_from_request` | filter | `''` | Last-resort token source when neither header nor POST field is present |
| `kitgenix_turnstile_error_codes` | filter | `$codes, $context, $response` | Adjust Cloudflare error codes before message mapping |
| `kitgenix_turnstile_error_message` | filter | `$message, $codes, $context, $response` | Post-process the mapped friendly message |
| `kitgenix_captcha_for_cloudflare_turnstile_{context}_turnstile_error_message` | filter | `$message` | Per-context (dynamic) error message override, e.g. `..._wp_core_turnstile_error_message` |
| `kitgenix_turnstile_replay_message` | filter | `$message, $context` | Replay-specific error message |
| `kitgenix_turnstile_replay_ttl` | filter | `$ttl` (default `10 * MINUTE_IN_SECONDS`) | Replay-protection transient TTL |
| `kitgenix_turnstile_skip_wp_login_validation` | filter | `$skip, $user` | Let developers bypass WP Core login validation entirely |
| `kitgenix_turnstile_is_whitelisted` | filter | `$result, ['reason','client_ip','user_agent']` | Final override of the whitelist decision |
| `kitgenix_turnstile_trust_headers` | filter | `$trust_flag, $settings` | Force/disable proxy-header trust |
| `kitgenix_turnstile_trusted_proxies` | filter | `$list, $settings` | Adjust the trusted-proxy IP/CIDR list |
| `kitgenix_turnstile_alert_window_seconds` | filter | `$seconds` (default 900) | Rolling window for alert computation |
| `kitgenix_turnstile_alert_failure_spike_min_failures` | filter | `$count` (default 5) | Minimum failures to trigger a failure-spike alert |
| `kitgenix_turnstile_alert_failure_spike_failure_rate` | filter | `$rate` (default 60.0) | Minimum failure-rate percentage to trigger the alert |
| `kitgenix_turnstile_alert_http_error_min_failures` | filter | `$count` (default 3) | Minimum HTTP errors to trigger the blocked-siteverify alert |
| `kitgenix_turnstile_dev_log` | action | `$what, $data` | Fires whenever `log_dev()` runs (dev-mode diagnostic logging) |
| `kitgenix_turnstile_handle_comment_form` | filter | `$should_handle, $post_id, $post_type, $commentdata, $args` | Override whether the WP Core comments integration should act on a given comment form |
| `kitgenix_turnstile_cf_status_ttl` | filter | `$ttl` (default `2 * MINUTE_IN_SECONDS`) | `Cloudflare_Health` probe cache duration |
| `kitgenix_turnstile_cf_status_probe_url` | filter | `$url` | URL used for the outage-failsafe reachability probe |
| `kitgenix_turnstile_cf_status_timeout` | filter | `$timeout` (default 5) | Probe HTTP timeout |
| `kitgenix_turnstile_cf_status_sslverify` | filter | `$verify` (default true) | Probe SSL verification |
| `kitgenix_turnstile_allowed_hostnames` | filter | `$hosts, $integration` (default: this site's own host) | Hostname allowlist for the action/hostname check |
| `kitgenix_turnstile_enforce_action_hostname` | filter | `$enforce` (default false), `$integration, $notices` | Opt into blocking (not just logging) an action/hostname mismatch |
| `kitgenix_turnstile_action_hostname_mismatch` | action | `$integration, $notices, $response` | Fires whenever an action/hostname mismatch is detected |
| `kitgenix_turnstile_flood_guard_max_per_minute` | filter | `$max` (default 20) | Per-integration failed-check diagnostic writes allowed per minute |
| `kitgenix_turnstile_flood_guard_honeypot_max_per_minute` | filter | `$max` (default 1) | Same, but for honeypot trips specifically |
| `kitgenix_turnstile_nonce_critical_integrations` | filter | `$integrations` (list of integration keys) | Integrations that always hard-require a valid nonce, even on a page-cached site |
| `kitgenix_turnstile_page_caching_detected` | filter | `$detected` (default: `defined('WP_CACHE') && WP_CACHE`) | Override page-caching detection for the nonce soft-bypass |
| `kitgenix_turnstile_replay_storage_available` | filter | `$available` (default: whether an external object cache is in use) | Force replay-protection transient storage on/off |
| `kitgenix_turnstile_login_lockout_max_attempts` | filter | `$n` (default from settings, 5) | Override the Login Lockout failure threshold |
| `kitgenix_turnstile_login_lockout_minutes` | filter | `$minutes` (default from settings, 15) | Override the Login Lockout duration/counting window |
| `kitgenix_turnstile_verification_outcome` | action | `$integration, $passed, $codes` | 2.3.0: fires for every recorded verification outcome (before flood-guard throttling) and for comment-spam decisions |
| `kitgenix_turnstile_verify_secret` | filter | `$secret, $integration` | 2.3.0: secret key sent to siteverify (used for the step-up widget) |
| `kitgenix_turnstile_risk_engine_enabled` | filter | `$enabled` | 2.3.0 |
| `kitgenix_turnstile_risk_signals` | filter | `$signals, $ip, $context` | 2.3.0: signal name → points |
| `kitgenix_turnstile_risk_mode` | filter | `$mode, $assessment, $integration` | 2.3.0: `skip`/`invisible`/`managed`/`stepup`/`block` |
| `kitgenix_turnstile_risk_never_skip_integrations` | filter | `$integrations` | 2.3.0: integrations a trusted visitor may never skip |
| `kitgenix_turnstile_client_country` / `kitgenix_turnstile_client_asn` | filter | `$value, $ip` | 2.3.0 |
| `kitgenix_turnstile_spam_reasons` | filter | `$reasons, $fields, $context` | 2.3.0 |
| `kitgenix_turnstile_spam_check_integration` | filter | `$check, $integration` | 2.3.0 |
| `kitgenix_turnstile_spam_message` | filter | `$message` | 2.3.0: message shown when a submission is blocked as spam |
| `kitgenix_turnstile_disposable_domains` / `kitgenix_turnstile_spam_blocklist` | filter | `$list` | 2.3.0 |
| `kitgenix_turnstile_pwned_api_url` | filter | `$url, $prefix` | 2.3.0 |
| `kitgenix_turnstile_pwned_timeout` | filter | `$seconds` (5) | 2.3.0 |
| `kitgenix_turnstile_breached_password_login` | action | `$user, $mode` | 2.3.0 |
| `kitgenix_turnstile_2fa_required` | filter | `$required, $user` | 2.3.0 |
| `kitgenix_turnstile_2fa_login` | action | `$user` | 2.3.0: after a successful second step |
| `kitgenix_turnstile_totp_issuer` | filter | `$issuer` | 2.3.0 |
| `kitgenix_turnstile_webauthn_rp_id` / `kitgenix_turnstile_webauthn_origins` | filter | `$rp_id` / `$origins` | 2.3.0 |
| `kitgenix_turnstile_cf_api_timeout` | filter | `$seconds` (15) | 2.3.0 |
| `kitgenix_turnstile_edge_rule_definitions` | filter | `$definitions, $scope` | 2.3.0 |
| `kitgenix_turnstile_fleet_require_https` | filter | `$require` (true) | 2.3.0 |
| `kitgenix_turnstile_fleet_applied` | action | `$groups, $payload` | 2.3.0: on a site receiving a push |

## Shortcodes / Blocks / Widgets

- **Shortcode**: `[kitgenix_turnstile]` — registered on `init` by `Turnstile_Shortcode::register_shortcode()`. Renders the same nonce + hidden input + `.cf-turnstile[data-kitgenix-shortcode="1"]` markup used by every auto-inject integration, so it is interchangeable/detectable. Accepts arbitrary shortcode attributes, which are echoed verbatim as additional HTML attributes on the container `<div>` (`esc_attr()`-escaped). Returns an empty string when no Site Key is configured.
- No Gutenberg blocks are registered.
- No WordPress widgets (`WP_Widget`) are registered.
- REST routes: since 2.3.0, `kitgenix-turnstile/v1/risk` and the `kitgenix-turnstile/v1/fleet/*` routes (see [AJAX / REST Endpoints](#ajax--rest-endpoints)). WooCommerce Blocks validation still hooks the generic `rest_request_before_callbacks` filter, scoped in PHP to matching routes, and (when "Block User Enumeration" is on) `Enumeration_Guard` hooks `rest_pre_dispatch` to block logged-out access to core's existing `/wp/v2/users` route.

## Data Storage

No custom database tables are created (no `dbDelta()`/`CREATE TABLE` anywhere in the codebase). All persistent state is WordPress options and transients.

### Options

| Option name | Autoload | Purpose |
|---|---|---|
| `kitgenix_captcha_for_cloudflare_turnstile_settings` | default (yes) — registered via `register_setting()` | The entire settings array (see [Admin Interface](#admin-interface) for every key) |
| `kitgenix_turnstile_last_verify` | `false` | Snapshot of the most recent siteverify outcome: `time`, `success`, `codes`, `latency_ms` |
| `kitgenix_captcha_for_cloudflare_turnstile_metrics` | `false` | Aggregate pass/fail/retry counters, both global and per-integration (`checks_total`, `checks_passed`, `checks_failed`, `checks_retries`, `last_checked`, `last_outcome`, `last_codes`) |
| `kitgenix_turnstile_recent_event_log` | `false` | Array of up to 50 recent events: `time`, `integration`, `outcome`, `codes`, `latency_ms` |
| `kitgenix_turnstile_log_retention_days` | default | Integer, one of `[7, 14, 30]`, default `30` |
| `kitgenix_turnstile_performance` | `false` | Challenge performance aggregates keyed by site-timezone date (`Y-m-d`), last 60 days: `buckets` (site-wide response-time histogram counts) and `integrations` → `{checks, passed, failed, retries, lat_sum, lat_n, lat_max, codes}`. No personal data |
| `kitgenix_turnstile_security_settings` | `false` | 2.3.0 risk/spam/password/twofactor/fleet settings (see [2.3.0 protection features](#230-protection-features)); `risk_stepup_secret_key` encrypted |
| `kitgenix_turnstile_cloudflare` | `false` | 2.3.0 Cloudflare connection (encrypted token, zone) + `edge_rules` record |
| `kitgenix_turnstile_fleet` | `false` | 2.3.0 fleet UUID, paired sites or hub, encrypted secrets |
| `kitgenix_turnstile_setup_verification` | `false` | `Setup_Verification`'s gate state: `verified`, `checked_at`, `message`, `codes`, `keys_hash` (SHA-256 of `site_key|secret_key|wp_salt('auth')`), `outbound_http_ok`, `secret_valid` |

### Transients

| Transient (prefix) | TTL | Purpose |
|---|---|---|
| `kitgenix_captcha_for_cloudflare_turnstile_ts_{hash}` | replay TTL (default 10 min, filterable) | One per accepted-and-not-yet-reused token, keyed by `sha256(token|wp_salt('auth'))` — replay-protection marker |
| `kitgenix_turnstile_duplicate_scripts` | 12 hours | Duplicate Turnstile API loader detection payload |
| `kitgenix_turnstile_cf_status` | 2 minutes (filterable) | `Cloudflare_Health`'s cached "up"/"down" probe result |
| `kitgenix_captcha_for_cloudflare_turnstile_do_activation_redirect` | 30 seconds | One-time post-activation redirect flag |
| `kitgenix_turnstile_lockout_ip_{hash}`, `kitgenix_turnstile_lockout_user_{hash}` | Lockout duration (default 15 min, filterable) | `Login_Lockout`'s per-IP/per-username failed-attempt counters and lockout state, via the plain WP Transients API (correctness-critical, so always used rather than branching on object-cache presence — like any transient, this still avoids a `wp_options` row entirely when an external object cache is active, since the Transients API itself is object-cache-aware) |
| `kitgenix_turnstile_flood_{hash}_{minute}` | 90 seconds | `flood_guard_allow()`'s per-integration failed-check write-rate counter — explicitly uses `wp_cache_add()`/`wp_cache_incr()` in the `kitgenix_turnstile` cache group when `wp_using_ext_object_cache()` is true, falling back to a transient (capped at the same per-minute limit) otherwise |
| `kitgenix_hub_wporg_active_installs_v1`, `kitgenix_hub_wporg_ratings_v1`, `kitgenix_hub_wporg_media_v1` | 1 day | Cached `plugins_api()` lookups for the Kitgenix Hub page |
| `kitgenix_turnstile_risk_{hmac}` | 24 hours | 2.3.0 per-IP / per-network risk rows (fails, honeypot trips, passes, recent timestamps) |
| `kitgenix_turnstile_spamv_{hmac}` | spam velocity window | 2.3.0 per-IP submission timestamps |
| `kitgenix_turnstile_cf_dash_24h`, `kitgenix_turnstile_cf_dash_7d` | 5 minutes | 2.3.0 Cloudflare dashboard data (also cleared on deactivation) |
| `kitgenix_turnstile_pk_{state}` | 5 minutes | 2.3.0 password-free passkey sign-in challenge |
| `kitgenix_turnstile_pwned_mail_{user_id}` | 1 hour | 2.3.0 throttle for breached-password reset emails |
| `kitgenix_turnstile_fleet_code`, `kitgenix_turnstile_fleet_code_plain_{user_id}` | 10 minutes | 2.3.0 pairing code hash / display copy |
| `kitgenix_turnstile_fleet_rl_{md5(ip)}`, `kitgenix_turnstile_fleet_n_{md5}` | 10 minutes | 2.3.0 pairing rate limit / signed-request nonce replay guard |
| `kitgenix_turnstile_notice_{user_id}` | 2 minutes | 2.3.0 flash notice carried across a `kitgenix_turnstile_feature` redirect |

### Postmeta / usermeta

- **WooCommerce order meta**: `_kitgenix_turnstile_verified` — a GMT timestamp string written by `WooCommerce::annotate_blocks_order()` on orders created through Checkout Blocks, exclusively via `WC_Order::update_meta_data()` + `save()` (HPOS-compatible, no direct `$wpdb`/postmeta queries).
- **Usermeta (2.3.0):** `kitgenix_ts_2fa_totp` (encrypted TOTP seed), `kitgenix_ts_2fa_totp_pending`, `kitgenix_ts_2fa_totp_last`, `kitgenix_ts_2fa_backup` (HMAC hashes), `kitgenix_ts_2fa_passkeys` (credential ID → public key PEM, algorithm, sign count, name, dates), `kitgenix_ts_2fa_handle`, `kitgenix_ts_2fa_challenge`, `kitgenix_ts_2fa_login`, `kitgenix_ts_2fa_grace_start`, `kitgenix_ts_pwned`, `kitgenix_ts_pwned_checked`.
- **Cookies (2.3.0):** `kitgenix_ts_trust` (signed trusted-visitor level, up to `risk_trust_days`), `kitgenix_ts_2fa_pending` (10 min, HttpOnly, SameSite=Lax), `kitgenix_ts_2fa_device` (signed, `tfa_remember_days`).

### Uninstall cleanup

`kitgenix_captcha_for_cloudflare_turnstile_remove_plugin_data()` (in `uninstall.php`) deletes every option above (both `delete_option()` and `delete_site_option()`), clears the `kitgenix_turnstile_prune_event_log` cron event, and deletes every transient matching the `kitgenix_captcha_for_cloudflare_turnstile_` and `kitgenix_turnstile_` prefixes (via a direct `$wpdb->get_col()` `SELECT` on `option_name LIKE`, then removed one-by-one through `delete_transient()`/`delete_option()` for proper cache invalidation — the direct query is explicitly justified in a code comment as the only way to discover dynamic replay-protection transient names). On multisite, this entire routine is additionally repeated per-site via `get_sites()` + `switch_to_blog()`/`restore_current_blog()`. Since 2.3.0 it also deletes the `kitgenix_turnstile_security_settings`, `kitgenix_turnstile_cloudflare` and `kitgenix_turnstile_fleet` options (per site) and every 2.3.0 usermeta key above (`delete_metadata( 'user', 0, $key, '', true )`). Edge rules already deployed to Cloudflare are **not** removed, as that would need the API token and a network call during uninstall.

## AJAX / REST Endpoints

Before 2.3.0 the plugin had no REST routes; the 2.3.0 additions are listed after this table. The original admin-only actions:

| Action | Type | Permission | Nonce | Handler | Purpose |
|---|---|---|---|---|---|
| `kitgenix_turnstile_get_secret` | `wp_ajax_` | `current_user_can('manage_options')`; refuses if secret is overridden by constant/env | `kitgenix_turnstile_reveal_secret` | `Settings_UI::ajax_get_secret()` | Returns the stored secret key JSON (`{secret_key}`) for the "Reveal" button, so it is never printed into page HTML by default |
| `kitgenix_turnstile_verify_setup` | `wp_ajax_` | `current_user_can('manage_options')` | `kitgenix_turnstile_verify_setup` | `Setup_Verification::ajax_verify_setup()` | Runs `Turnstile_Validator::perform_setup_check($token)` against a real token from the admin test widget and stores/returns the result |
| `kitgenix_turnstile_export_settings` | `admin_post_` | `current_user_can('manage_options')` | `kitgenix_turnstile_export_settings` | `Settings_Transfer::handle_export()` | Streams a JSON file download of stored settings (keys omitted unless `include_keys=1`) |
| `kitgenix_turnstile_import_settings` | `admin_post_` | `current_user_can('manage_options')` | `kitgenix_turnstile_import_settings` | `Settings_Transfer::handle_import()` | Validates/sanitizes an uploaded JSON file (≤2MB), merges or replaces settings, redirects with a result flag |
| `kitgenix_turnstile_export_analytics` | `admin_post_` | `current_user_can('manage_options')` | `kitgenix_turnstile_export_analytics` | `Settings_UI::handle_export_analytics()` | Streams a CSV of integration analytics, challenge performance or the recent event log (`?export=integrations`\|`performance` (with `&days=7`\|`14`\|`30`)\|`recent-log`) |
| `kitgenix_turnstile_clear_event_log` | `admin_post_` | `current_user_can('manage_options')` | `kitgenix_turnstile_clear_event_log` | `Settings_UI::handle_clear_event_log()` | Deletes the `kitgenix_turnstile_recent_event_log` option entirely |
| `kitgenix_turnstile_clear_performance` | `admin_post_` | `current_user_can('manage_options')` | `kitgenix_turnstile_clear_performance` | `Settings_UI::handle_clear_performance()` | Deletes the `kitgenix_turnstile_performance` option entirely |
| `kitgenix_turnstile_save_log_retention` | `admin_post_` | `current_user_can('manage_options')` | `kitgenix_turnstile_save_log_retention` | `Settings_UI::handle_save_log_retention()` | Saves the log auto-delete window (clamped to 7/14/30) |

2.3.0 additions:

| Endpoint | Type | Permission | Nonce / auth | Handler | Purpose |
|---|---|---|---|---|---|
| `GET kitgenix-turnstile/v1/risk` | REST | public | none (read-only, `Cache-Control: no-store`) | `Risk_Engine::rest_risk()` | `{mode, rt, sitekey, variant}` for the current visitor; never exposes the score or signals |
| `POST kitgenix-turnstile/v1/fleet/pair` | REST | public, but refused unless `fleet_child_enabled`; HTTPS; 15 attempts / 10 min / IP | single-use pairing code | `Fleet::rest_pair()` | Stores the hub and shared secret, returns status |
| `GET fleet/status`, `POST fleet/apply`, `POST fleet/unpair` | REST | `Fleet::verify_signed_request()` | HMAC signature + timestamp + nonce | `Fleet::rest_*()` | Status, apply a pushed payload, forget the hub |
| `kitgenix_turnstile_feature` | `admin_post_` | `manage_options` | `kitgenix_turnstile_feature_{op}` (rollback reuses `edge_deploy`) | `Feature_UI::handle()` | Every 2.3.0 save/connect/deploy/rollback/sync/pairing/push/override operation (`op` field) |
| `kitgenix_ts_cf_dashboard` | `wp_ajax_` | `manage_options` | `kitgenix_ts_cf_dashboard` | `Feature_UI::ajax_dashboard()` | Dashboard HTML for 24h/7d, optional refresh |
| `kitgenix_ts_2fa_*` (8 actions) | `wp_ajax_` | `edit_user` (+ account owner for enrolment) | `kitgenix_ts_2fa_{user_id}` | `Two_Factor::ajax_*()` | Enrolment and removal |
| `kitgenix_ts_passkey_login_options` | `wp_ajax_` + `wp_ajax_nopriv_` | public | none (issues a 5-minute single-use challenge) | `Two_Factor::ajax_passkey_login_options()` | Password-free passkey sign-in options |
| `wp-login.php?action=kitgenix_2fa` / `?action=kitgenix_passkey` | login action | public | single-use login token / challenge state | `Two_Factor::handle_second_step()` / `::handle_passkey_login()` | Second step / passkey sign-in |

Additionally, `Script_Handler::handle_dup_notice_dismiss()` (hooked on `admin_init`, keyed off `$_GET['kitgenix_captcha_for_cloudflare_turnstile_ts_dismiss_dupe']`) is a nonce-protected (`kitgenix_captcha_for_cloudflare_turnstile_ts_dismiss`), `manage_options`-gated GET action that clears the duplicate-loader transient and redirects.

## Cron / Scheduled Events

| Hook | Schedule | Registered by | Callback |
|---|---|---|---|
| `kitgenix_turnstile_prune_event_log` | `daily` (via `wp_schedule_event(time(), 'daily', ...)`, guarded by `wp_next_scheduled()`) | `Settings_UI::maybe_schedule_log_pruning()` (on `admin_init`) | `[Turnstile_Validator::class, 'prune_event_log']` — registered unconditionally in `Turnstile_Loader::load_core()` (not gated on `is_admin()`), so it still has a callback to run outside wp-admin | Removes recent-event-log entries older than the configured retention window; complements the same age-filtering already applied on every write inside `record_recent_event()`. A second callback, `[Turnstile_Validator::class, 'prune_performance']`, is registered on the same hook and drops challenge performance days older than 60 days |

The event is scheduled only from an admin request but registered to run correctly regardless of how `wp-cron.php` is triggered; it is unscheduled on both plugin deactivation (`wp_clear_scheduled_hook()` in the main file's deactivation callback) and uninstall.

## Frontend Behavior

- **Public assets** (`Script_Handler::enqueue_public_assets()`, hooked to `wp_enqueue_scripts` and `login_enqueue_scripts`) load: the Cloudflare `api.js` script (only when a Site Key is configured, the request isn't whitelisted, and the outage failsafe isn't currently bypassing verification — loading a script from a service just confirmed unreachable would only strand widgets in a broken loading state), `assets/css/public.css`, and `assets/js/public.js` (jQuery dependency), each versioned by `filemtime()` for cache-busting. A `window.KitgenixCaptchaForCloudflareTurnstileConfig` object is inlined before `public.js` with site key, disable_submit, appearance, size, theme, extra_message, debug flag, dev_mode/annotate_dev flags, replay message, freshness_ms, per-integration `modes` (currently just `woocommerce_blocks`), and effective WooCommerce Blocks widget attributes.
- A small inline script patches `window.fetch` to attach `X-Turnstile-Token` and a JSON `extensions.kitgenix_captcha_for_cloudflare_turnstile_turnstile.token` field to any `fetch()` call whose URL matches `/wc/store/` + `checkout|cart` — the WooCommerce Blocks Store API bridge. Once any `POST` to a checkout route completes (success, error or network failure), the bridge calls `KitgenixCaptchaForCloudflareTurnstile.resetWooBlocksWidgets()`. This silently resets the checkout's widgets so a retry, for example after a declined card, carries a fresh single-use token. Server-side, `WooCommerce::blocks_rest_validate()` (on `rest_request_before_callbacks`) enforces it for every `POST` to a Store API checkout route. The route is matched in lower case because WordPress routes REST requests case-insensitively. The filter also fires once per sub-request of a `/wc/store/v1/batch` request, so a per-request ledger lets each token authorise only one checkout, and every checkout in a batch needs its own verified token.
- Widgets render wherever a `.cf-turnstile` container exists in the DOM, across every enabled integration (see [Turnstile Integration](#turnstile-integration) above for the full render/reset lifecycle).
- **wp-login.php / wp-admin centering CSS** is force-applied late (priority 99) on `login_enqueue_scripts`/`admin_enqueue_scripts` via `wp_add_inline_style()` on a dummy registered style handle (`kitgenix-captcha-for-cloudflare-turnstile-login-align` / `-admin-align`), so it wins the CSS cascade regardless of theme/plugin ordering.
- **Admin assets** (`Script_Handler::enqueue_admin_assets()`) load only on screens whose hook suffix contains `kitgenix-captcha-for-cloudflare-turnstile`: `assets/css/admin.css` (depends on the shared `kitgenix-admin-ui.css`), `assets/js/kitgenix-admin-tabs.js`, `assets/js/admin.js` (jQuery dependency, localized as `KitgenixTurnstileAdmin` with `ajax_url`, reveal-secret action/nonce, setup-verify action/nonce).

## Assets

### JavaScript

| File | Enqueued on | Purpose |
|---|---|---|
| `assets/js/public.js` | Every frontend page + all `wp-login.php` screens | Central Turnstile widget renderer/reset engine for every integration; WooCommerce Blocks self-healing container logic; global submit guard for Interaction-Only appearance; per-plugin AJAX/DOM-event listeners (CF7, WPForms, Gravity Forms, Forminator, Fluent Forms, Elementor, WooCommerce checkout fragments, bfcache `pageshow` restore) |
| `assets/js/elementor.js` | Frontend pages only, and only when a global `$post` context exists (guards against Elementor's own null-post PHP warnings in REST/AJAX/cron) | Ensures a hidden input + `.cf-turnstile` container exist in Elementor forms/popups and Elementor Atomic Forms (`e-form`); bridges the token into Atomic Forms' `fetch()` submission (does not itself render — rendering is centralized in `public.js`); clears/collapses the widget after a *confirmed successful* AJAX submission only (reads the JSON response body, never infers success from "request completed") |
| `assets/js/admin.js` | Only the plugin's own settings screen | Reveal/copy secret key (with on-demand AJAX fetch of the stored secret), setup-verification AJAX handler + status rendering, "Copy recent log" clipboard action, unsaved-changes floating bar, shortcode-copy button, client-side JSON import preview (never submits the file, just parses it locally), Challenge Performance period switcher |
| `assets/js/security-admin.js` | Only the plugin's own settings screen (2.3.0) | Lazy-loads the Cloudflare dashboard over AJAX when its tab is visible, range switch and refresh, `data-kitgenix-confirm` prompts for destructive actions; localized as `KitgenixTurnstileSecurityAdmin` |
| `assets/js/two-factor.js` | `profile.php`/`user-edit.php`, the 2FA second step and (with passkey sign-in on) `wp-login.php` (2.3.0) | WebAuthn create/get calls, TOTP/backup-code enrolment UI; localized as `KitgenixTurnstile2FA` with a `mode` of `profile`, `second-step` or `login` |
| `assets/js/kitgenix-admin-tabs.js` | Only the plugin's own settings screen | Shared, cross-plugin Kitgenix topbar/tab/search controller (URL hash + `?tab=` sync, `_wp_http_referer` rewriting so a tab is preserved across a settings save) — explicitly documented in-file as "keep identical between plugins" |
| `assets/js/kitgenix-admin-components.js` | Only the plugin's own settings screen | Shared, cross-plugin component library: toast notifications, modal open/close, collapsible sections, copy-to-clipboard, live table search/filter/pagination — also documented as kept identical across Kitgenix plugins |

### CSS

| File | Enqueued on | Purpose |
|---|---|---|
| `assets/css/public.css` | Every frontend page + login screens | Widget container styling, light/dark CSS custom-property tokens (`--kitgenix-*`), RTL support, reduced-motion fallback, minimal `!important` usage, small `min-height` to reduce CLS |
| `assets/css/admin.css` | Plugin settings screen | Plugin-specific additions layered on top of the shared design system |
| `assets/css/kitgenix-admin-ui.css` | Every Kitgenix admin screen (registered on `admin_enqueue_scripts` priority 5, so it's available even before the settings page itself enqueues it) | The full shared Kitgenix design system (cards, settings rows, toggles, tables, notices, stat tiles, topbar, tabs) — imports Google Fonts (`fonts.googleapis.com`/`fonts.gstatic.com`: Inter, Manrope) |
| `assets/css/kitgenix-hub.css` | Only the shared `kitgenix` top-level Hub page | Plugin-discovery grid styling |

## Internationalization

- **Text domain**: `kitgenix-captcha-for-cloudflare-turnstile` (matches the plugin slug; `Domain Path: /languages`).
- Translations are loaded automatically by WordPress.org's language-pack system — the main file explicitly notes "Translations are loaded automatically by WordPress.org; no manual call required" (no `load_plugin_textdomain()` call in the codebase).
- `wp_set_script_translations()` is called for both the public script (`kitgenix-captcha-for-cloudflare-turnstile-public`) and the admin script (`kitgenix-captcha-for-cloudflare-turnstile-admin`), pointing at the `languages/` directory, so JS-side strings can be translated via WordPress.org language packs too.
- **Translation files present**: only `languages/kitgenix-captcha-for-cloudflare-turnstile.pot` (123,762 bytes, 962 strings, `Project-Id-Version: ... 2.3.0`, `POT-Creation-Date: 2026-12-07`, generated by `WP-CLI 2.12.0`). The 2.3.0 scripts (`two-factor.js`, `security-admin.js`) receive their strings from PHP via `wp_localize_script()`, so they are covered by the PHP extraction. No `.po`/`.mo` files are bundled in the plugin directory — translations rely entirely on WordPress.org-hosted language packs at runtime.
- All user-facing strings throughout the codebase consistently use `__()`/`_e()`/`esc_html__()`/`esc_attr__()`/`_n()` with the correct text domain and translator comments on strings containing placeholders.

## Security

- **Nonces**: A single custom nonce action, `kitgenix_captcha_for_cloudflare_turnstile_action` (field name `kitgenix_captcha_for_cloudflare_turnstile_nonce`), is used across almost every integration's rendered form and verified inside `Turnstile_Validator::is_valid_submission()`/`get_token_from_request()`. Separate nonces are used for: settings save (`kitgenix_captcha_for_cloudflare_turnstile_settings_save`), AJAX secret reveal (`kitgenix_turnstile_reveal_secret`), AJAX setup verification (`kitgenix_turnstile_verify_setup`), settings export/import (`kitgenix_turnstile_export_settings`/`kitgenix_turnstile_import_settings`), CSV export/log-clear/log-retention (`kitgenix_turnstile_export_analytics`/`kitgenix_turnstile_clear_event_log`/`kitgenix_turnstile_save_log_retention`), performance reset (`kitgenix_turnstile_clear_performance`), and duplicate-loader-notice dismissal (`kitgenix_captcha_for_cloudflare_turnstile_ts_dismiss`). Integrations whose host plugin transports data as JSON rather than a classic form (Ninja Forms, WooCommerce Blocks, MailPoet's AJAX path) deliberately skip the WP nonce and rely on the Cloudflare token check itself plus (where applicable) a header-based transport that a cross-site request cannot forge without also solving Turnstile.
- **Capability checks**: every admin-facing action (settings page render, all AJAX handlers, all `admin-post.php` handlers, the duplicate-notice dismiss link) requires `current_user_can('manage_options')`; the shared Kitgenix Hub top-level menu additionally accepts `manage_woocommerce` as an alternate capability when WooCommerce is active.
- **Sanitization**: `Admin_Options::sanitize()` is the single choke point for the entire settings array — every field is cast/whitelisted against an explicit allowed-value set (radios/selects), booleans are coerced to `1`/`0`, IP/CIDR/wildcard patterns are validated character-by-character (`sanitize_ip_patterns()`, `is_valid_cidr_format()`), and the secret key has dedicated logic to avoid ever accidentally wiping a previously-saved value when the field is left blank on save. All `$_POST`/`$_SERVER`/`$_GET` superglobal reads throughout the codebase are consistently wrapped in `sanitize_text_field(wp_unslash())` (with `// phpcs:ignore` comments explaining why nonce verification is intentionally skipped for read-only presence checks).
- **Escaping**: output consistently uses `esc_html()`, `esc_attr()`, `esc_url()`, `esc_js()`, `esc_textarea()`, or `wp_kses()`/`wp_kses_post()` with explicit allowed-tag lists where raw HTML must be echoed (e.g. the Kitgenix Hub card markup, admin notice lists).
- **Enforcement audit (2.0.0)**: the changelog documents a "full hook-by-hook enforcement audit" that fixed several integrations where a failed Turnstile check was previously only *logged* rather than actually blocking the action — including Contact Form 7's shortcode-only mode, Easy Digital Downloads login (wrong hook), Fluent Forms (wrong hook), Kadence Forms (dead hooks), and Ninja Forms (wrong error-array key). A prior release (1.0.13) fixed a critical bypass where Elementor Pro Forms and Forminator accepted submissions with a missing/empty token instead of rejecting them.
- **Request-method gating removed as a security boundary**: several integrations (CF7, Elementor) deliberately do *not* gate validation on `$_SERVER['REQUEST_METHOD']`, since that value is attacker-controlled and using it to skip validation would be a fail-open bypass; validation instead runs unconditionally whenever the host plugin's own hook fires.
- **Secret key never printed to HTML** by default — the settings page renders an empty `<input type="password">` with a "Saved (hidden)" placeholder; the actual value is fetched only on demand via the authenticated, nonced `kitgenix_turnstile_get_secret` AJAX action.
- **Trusted-proxy hardening**: `Client_IP` only trusts forwarded-IP headers when `REMOTE_ADDR` itself matches a configured trusted proxy IP/CIDR, and further requires header-supplied IPs to be public/routable (`FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`), preventing a spoofed header from an untrusted source or a private/reserved address from being accepted as the "real" client IP.
- **2.3.0 secrets at rest**: the step-up secret key, Cloudflare API token, TOTP seeds and fleet secrets are encrypted with libsodium `crypto_secretbox` (`kgx1:` prefix, key derived with SHA-256 from `wp_salt('auth')`), so a database dump alone doesn't reveal them; rotating the auth salt makes them unreadable (users would re-enrol 2FA, the token and fleet pairings would need re-entering). The main Turnstile Secret Key keeps its existing storage.
- **2.3.0 risk/trust tokens**: the render stamp is HMAC-signed with `wp_salt('nonce')` and the trust cookie with `wp_salt('secure_auth')`; the trust cookie is bound to the visitor's network and User-Agent, expires, and is revoked by any failure; account-security integrations can never be skipped.
- **2.3.0 two-factor**: the second step is keyed to a random 256-bit token stored only as an HMAC, valid 10 minutes, single-use, 5 attempts; sessions issued by the password step are destroyed before the second step is shown; backup codes are stored as HMACs; WebAuthn checks type, challenge, origin, RP ID hash, user presence/verification flags, signature and sign-counter regression.
- **2.3.0 fleet**: pairing needs an opt-in on the child, a single-use 10-minute code (stored hashed) and HTTPS; signed requests are bound to method, route, timestamp, nonce and body, with a 5-minute window and nonce replay protection; children can refuse key changes; unsigned or replayed requests get 401.
- **CSV injection**: the changelog notes diagnostic/analytics CSV exports were confirmed not to introduce spreadsheet formula/DDE injection, since exported fields are plugin-generated labels/counters rather than raw user-submitted values.

## Uninstall / Cleanup

- **Deactivation** (`kitgenix_captcha_for_cloudflare_turnstile_deactivate_plugin()`): deletes the activation-redirect transient and clears the `kitgenix_turnstile_prune_event_log` cron event. No settings/data are removed on deactivation.
- **Uninstall** (`uninstall.php`, invoked by WordPress in preference to the `register_uninstall_hook()` callback in the main file, per WordPress's own uninstall-file precedence): see [Data Storage → Uninstall cleanup](#uninstall-cleanup) above for the complete list of options/transients removed and the multisite-wide loop.

## Known Limitations / TODOs

- **No automated tests ship in the plugin package** — the changelog (2.0.0) mentions "Added automated tests covering enforcement regressions" and "spoofed trusted-proxy headers and out-of-range CIDR scenarios," but no `tests/` directory exists anywhere under the plugin root reviewed here; these tests apparently live outside the distributed plugin.
- **`languages/` ships only a `.pot` template**, no compiled `.po`/`.mo` translations — non-English strings depend entirely on WordPress.org's hosted language-pack infrastructure being available and up to date for this specific plugin/version.
- **Kadence Forms**: by the integration's own in-code documentation, only the newer "Form (Adv)" block (`Kadence_Blocks_Advanced_Form_Block`) can be genuinely protected; Kadence's older/classic "Form" block has no pre-actions rejection filter in Kadence Blocks' current source, so that block type cannot be validated server-side by this plugin at all (only a caveat noted in code comments, not surfaced in the admin UI).
- **Action/hostname verification ships log-only**: a mismatched `action`/`hostname` on an otherwise-successful siteverify response is recorded as a notice, never blocked, until a site or integrator opts in via `kitgenix_turnstile_enforce_action_hostname` or a later release changes the default — see the "Action/hostname verification hardening" feature above and `ROADMAP.md`.
- **Login Lockout's invisible/execute Turnstile rendering is not implemented**: the roadmap's "lazy render" item shipped (`IntersectionObserver`-deferred rendering); an invisible, execute-on-submit widget mode (Cloudflare's `execution: 'execute'`) is explicitly deferred to a later release rather than shipped half-wired, since it requires calling `turnstile.execute()` at submit time and holding the form until the callback fires.
- **Login Lockout's counters are transient-based, not atomic**: two requests racing to increment the same bucket in the same instant could both read the same `count` before either writes it back, undercounting by one in that narrow window. Acceptable for a brute-force deterrent (the next request still trips it), but not a hard guarantee under extremely concurrent load the way a dedicated rate-limiter/table with atomic increments would be.
- **Ninja Forms honeypot field is rendered but non-functional**: the integration's own comment explains the honeypot `<input>` it appends to the DOM is never actually submitted (Ninja Forms posts a JSON blob assembled from its own Backbone field model, not the raw DOM form), so `Turnstile_Validator`'s honeypot check can never trip for Ninja Forms submissions specifically — the code leaves the field rendered anyway ("harmless either way to a real visitor") rather than removing it, relying on the primary Turnstile check for actual protection on this integration.
- **No Gutenberg block or widget** — custom forms outside the supported plugins need a developer to render the widget (shortcode or `kitgenix_turnstile_render_widget()`) and verify server-side (`kitgenix_turnstile_verify()` since 2.3.0); rendering alone is "not sufficient security" for a custom handler.
- **Edge rules survive uninstall** (2.3.0) — roll them back from the Cloudflare tab first; the plugin can't reach the zone during uninstall.
- **Risk engine without trusted proxy headers** (2.3.0) — country and Tor signals need Cloudflare's `CF-IPCountry` from a trusted proxy; without them the engine still works from failures, velocity, headers and timing.
- **Passkeys use attestation `none`** (2.3.0) — the authenticator's make/model isn't verified, which is the norm for consumer passkeys; the public key, origin, RP ID, flags and counter are verified.
- **Encrypted secrets depend on `AUTH_SALT`/`AUTH_KEY`** (2.3.0) — changing them invalidates stored TOTP seeds, the Cloudflare token, fleet secrets and the step-up secret.
- **Settings export/import covers the main settings only** — the 2.3.0 `kitgenix_turnstile_security_settings`, Cloudflare and fleet options aren't included in the Portability JSON (use fleet push to copy protection settings between sites).
- **Cloudflare dashboard history depends on the plan** — the 7-day view may be refused on plans with shorter security-event retention (the UI suggests the 24-hour view).
