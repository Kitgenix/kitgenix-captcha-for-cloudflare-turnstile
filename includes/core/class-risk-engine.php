<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core;

defined('ABSPATH') || exit;

/**
 * Adaptive, risk-based challenges (roadmap §3).
 *
 * Scores every visitor 0–100 from signals the plugin can see on the server:
 *   – failed / passed verifications and honeypot trips for this IP (rolling 24h)
 *   – failures from the same network (ASN when known, else the /24 or /48)
 *   – country (Cloudflare's CF-IPCountry header, only when proxy headers are trusted)
 *   – time-to-submit, from a signed render timestamp the page receives
 *   – submission velocity for the IP
 *   – request hygiene (missing/automation user agents, no Accept-Language)
 *   – a signed "trusted returning visitor" cookie
 *
 * …and turns the score into one of five challenge modes:
 *   skip      – trusted returning visitor on a non-sensitive form: no widget, no token
 *   invisible – low risk: Turnstile in interaction-only mode (only shows if Cloudflare needs it)
 *   managed   – the site's normal configured widget
 *   stepup    – high risk: always-visible widget, optionally on a stricter step-up site key
 *   block     – very high risk (opt-in): rejected outright
 *
 * The decision the server makes at verification time is authoritative; the
 * browser only asks the uncached REST route /kitgenix-turnstile/v1/risk which
 * mode to render, so full-page caching keeps working. Every verification
 * outcome is fed back into the counters (feedback loop).
 */
class Risk_Engine {

    public const COOKIE        = 'kitgenix_ts_trust';
    public const RT_FIELD      = 'kitgenix_ts_rt';
    public const VARIANT_FIELD = 'kitgenix_ts_variant';
    private const TTL          = DAY_IN_SECONDS;

    /** @var array<string,array<string,mixed>> */
    private static $memo = [];

    /** @var bool Whether the current request was allowed through the "skip" path. */
    private static $skipped = false;

    public static function init(): void {
        \add_action('rest_api_init', [ __CLASS__, 'register_routes' ]);
        \add_action('kitgenix_turnstile_verification_outcome', [ __CLASS__, 'record_feedback' ], 10, 3);
        \add_filter('kitgenix_turnstile_verify_secret', [ __CLASS__, 'filter_verify_secret' ], 10, 2);
        \add_action('wp_login_failed', [ __CLASS__, 'on_login_failed' ], 20);
    }

    public static function enabled(): bool {
        return (bool) \apply_filters('kitgenix_turnstile_risk_engine_enabled', !empty(Security_Settings::get('risk_enabled')));
    }

    /* =========================================================
     * Scoring
     * ======================================================= */

    /**
     * Assess the current request.
     *
     * @param array<string,mixed> $context Optional: 'integration', 'ip', 'at_submit' (bool – include time-to-submit).
     * @return array{score:int,level:string,signals:array<string,int>,ip:string,country:string,asn:int,trusted:bool}
     */
    public static function assess(array $context = []): array {
        $ip        = isset($context['ip']) ? (string) $context['ip'] : Client_IP::get();
        $at_submit = !empty($context['at_submit']);
        $memo_key  = $ip . '|' . ($at_submit ? '1' : '0');
        if (isset(self::$memo[$memo_key])) {
            return self::$memo[$memo_key];
        }

        $signals = [];
        $ip_row  = self::get_row('ip', $ip);
        $country = Client_IP::get_country();
        $asn     = Client_IP::get_asn();
        $net_id  = $asn > 0 ? 'asn:' . $asn : Client_IP::network_of($ip);
        $net_row = $net_id !== '' ? self::get_row('net', $net_id) : self::empty_row();

        if ($ip_row['f'] > 0) {
            $signals['ip_failures'] = min(40, 8 * (int) $ip_row['f']);
        }
        if ($ip_row['h'] > 0) {
            $signals['honeypot_trips'] = min(50, 25 * (int) $ip_row['h']);
        }
        if ($ip_row['p'] > 0 && $ip_row['f'] === 0) {
            $signals['recent_passes'] = -min(15, 5 * (int) $ip_row['p']);
        }
        // Other addresses on the same network/ASN failing counts, but less.
        $net_other_fails = max(0, (int) $net_row['f'] - (int) $ip_row['f']);
        if ($net_other_fails > 0) {
            $signals['network_failures'] = min(20, 2 * $net_other_fails);
        }

        $high_risk = array_map('strtoupper', Security_Settings::list_from_text((string) Security_Settings::get('risk_high_risk_countries', '')));
        $trusted_c = array_map('strtoupper', Security_Settings::list_from_text((string) Security_Settings::get('risk_trusted_countries', '')));
        if ($country !== '') {
            if ($country === 'T1') {
                $signals['tor_exit'] = 30;
            } elseif (in_array($country, $high_risk, true)) {
                $signals['high_risk_country'] = 25;
            } elseif (in_array($country, $trusted_c, true)) {
                $signals['trusted_country'] = -10;
            }
        }

        $recent = self::recent_count($ip_row['v'], 600);
        if ($recent >= 10) {
            $signals['velocity'] = min(30, 15 + ($recent - 10) * 3);
        }

        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? \sanitize_text_field(\wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
        if ($ua === '') {
            $signals['no_user_agent'] = 20;
        } elseif (preg_match('/curl|wget|python|httpclient|okhttp|go-http|java\/|libwww|scrapy|headlesschrome|phantomjs|selenium|puppeteer|playwright|httpie|axios|node-fetch/i', $ua)) {
            $signals['automation_user_agent'] = 30;
        }
        if (empty($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            $signals['no_accept_language'] = 10;
        }

        if ($at_submit) {
            $tts = self::time_to_submit();
            $min = (int) Security_Settings::get('risk_min_submit_seconds', 3);
            if ($tts === -1) {
                $signals['render_stamp_tampered'] = 15;
            } elseif ($tts !== null && $min > 0 && $tts < $min) {
                $signals['too_fast'] = 30;
            }
        }

        $trusted = self::trust_level() >= (int) Security_Settings::get('risk_trust_passes', 3);
        if ($trusted) {
            $signals['trusted_visitor'] = -20;
        }

        /**
         * Filter the individual risk signals before they're summed.
         *
         * @param array<string,int> $signals  signal => points
         * @param string            $ip
         * @param array             $context
         */
        $signals = (array) \apply_filters('kitgenix_turnstile_risk_signals', $signals, $ip, $context);
        $score   = (int) max(0, min(100, array_sum(array_map('intval', $signals))));

        $low   = (int) Security_Settings::get('risk_low_threshold', 20);
        $high  = (int) Security_Settings::get('risk_high_threshold', 60);
        $block = (int) Security_Settings::get('risk_block_threshold', 90);
        if ($score >= $block && !empty(Security_Settings::get('risk_block_enabled'))) {
            $level = 'block';
        } elseif ($score >= $high) {
            $level = 'high';
        } elseif ($score < $low) {
            $level = 'low';
        } else {
            $level = 'medium';
        }

        return self::$memo[$memo_key] = [
            'score'   => $score,
            'level'   => $level,
            'signals' => $signals,
            'ip'      => $ip,
            'country' => $country,
            'asn'     => $asn,
            'trusted' => $trusted,
        ];
    }

    /**
     * Turn an assessment into a challenge mode for an integration.
     *
     * @return array{mode:string,score:int,level:string,signals:array<string,int>}
     */
    public static function decide(string $integration = '', bool $at_submit = false): array {
        $a = self::assess([ 'integration' => $integration, 'at_submit' => $at_submit ]);
        $mode = 'managed';
        if (self::enabled()) {
            if ($a['level'] === 'block') {
                $mode = 'block';
            } elseif ($a['level'] === 'high') {
                $mode = 'stepup';
            } elseif ($a['level'] === 'low' && $a['trusted'] && !empty(Security_Settings::get('risk_trust_enabled')) && !self::is_never_skip($integration)) {
                $mode = 'skip';
            } elseif ($a['level'] === 'low' && !empty(Security_Settings::get('risk_invisible_low'))) {
                $mode = 'invisible';
            }
        }
        $mode = (string) \apply_filters('kitgenix_turnstile_risk_mode', $mode, $a, $integration);

        return [ 'mode' => $mode, 'score' => $a['score'], 'level' => $a['level'], 'signals' => $a['signals'] ];
    }

    /**
     * Login/registration/password/membership flows are never skipped: a returning
     * visitor's cookie must not be enough to bypass the challenge on account-security
     * forms. Mirrors the validator's hard-nonce list.
     */
    public static function is_never_skip(string $integration): bool {
        if ($integration === '') {
            return false;
        }
        $list = (array) \apply_filters('kitgenix_turnstile_risk_never_skip_integrations', [
            'wordpress-login', 'wordpress-register', 'wordpress-lostpassword', 'wordpress-resetpassword',
            'woocommerce-login', 'woocommerce-account', 'memberpress', 'memberpress-signup',
            'paid-memberships-pro', 'paid-memberships-pro-checkout', 'ultimate-member', 'buddypress',
            'setup-check', 'edd-account',
        ]);
        $norm = strtolower(str_replace('_', '-', $integration));
        return in_array($norm, $list, true);
    }

    /* =========================================================
     * Validator gates
     * ======================================================= */

    /**
     * Runs before the token is checked.
     *
     * @return array{action:string,code?:string,message?:string,score?:int}
     *   action: 'continue' (normal verification), 'allow' (trusted skip), 'block'.
     */
    public static function gate_before(string $integration): array {
        self::$skipped = false;
        if (!self::enabled()) {
            return [ 'action' => 'continue' ];
        }
        self::count_submission(Client_IP::get());
        $d = self::decide($integration, true);

        if ($d['mode'] === 'block') {
            return [
                'action'  => 'block',
                'code'    => 'risk_blocked',
                'message' => \__('Your request was blocked because it looks automated. Please try again later.', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'score'   => $d['score'],
            ];
        }
        if ($d['mode'] === 'skip' && self::submitted_token() === '') {
            self::$skipped = true;
            return [ 'action' => 'allow', 'code' => 'risk_trusted_skip', 'score' => $d['score'] ];
        }
        return [ 'action' => 'continue', 'score' => $d['score'] ];
    }

    /**
     * Runs after Cloudflare accepted the token. Enforces the step-up variant.
     *
     * @return array{action:string,code?:string,message?:string}
     */
    public static function gate_after(string $integration): array {
        // Only classic form posts can carry the variant field; JSON/REST submissions
        // (e.g. WooCommerce Blocks checkout) render the normal key, see public.js.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence check only.
        if (!self::enabled() || !self::stepup_keys_configured() || empty($_POST)) {
            return [ 'action' => 'continue' ];
        }
        $d = self::decide($integration, true);
        if ($d['mode'] === 'stepup' && self::posted_variant() !== 'stepup') {
            return [
                'action'  => 'block',
                'code'    => 'risk_stepup_required',
                'message' => \__('Additional verification is required. Please complete the challenge again.', 'kitgenix-captcha-for-cloudflare-turnstile'),
            ];
        }
        return [ 'action' => 'continue' ];
    }

    public static function was_skipped(): bool {
        return self::$skipped;
    }

    public static function stepup_keys_configured(): bool {
        return (string) Security_Settings::get('risk_stepup_site_key', '') !== ''
            && (string) Security_Settings::get('risk_stepup_secret_key', '') !== '';
    }

    /**
     * Use the step-up secret when the browser rendered the step-up site key.
     *
     * @param string $secret
     */
    public static function filter_verify_secret($secret, string $integration = ''): string {
        if (self::posted_variant() === 'stepup' && self::stepup_keys_configured()) {
            return (string) Security_Settings::get('risk_stepup_secret_key', '');
        }
        return (string) $secret;
    }

    private static function posted_variant(): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only hint; the token itself is verified with Cloudflare.
        return isset($_POST[self::VARIANT_FIELD]) ? \sanitize_key(\wp_unslash($_POST[self::VARIANT_FIELD])) : '';
    }

    private static function submitted_token(): string {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- presence check only.
        foreach ([ 'cf-turnstile-response', 'cf_turnstile_response' ] as $k) {
            if (!empty($_POST[$k]) && is_string($_POST[$k])) {
                return \sanitize_text_field(\wp_unslash($_POST[$k]));
            }
        }
        // phpcs:enable
        return '';
    }

    /* =========================================================
     * Feedback loop
     * ======================================================= */

    /**
     * Fed by Turnstile_Validator::record_outcome() on every verification.
     *
     * @param string   $integration
     * @param bool     $ok
     * @param string[] $codes
     */
    public static function record_feedback($integration, $ok, $codes = []): void {
        if (!self::enabled()) {
            return;
        }
        $codes = is_array($codes) ? $codes : [];
        $ip    = Client_IP::get();

        if (in_array('risk_trusted_skip', $codes, true) || in_array('cloudflare_failsafe_bypass', $codes, true)) {
            return; // not a real challenge outcome
        }

        if ($ok) {
            self::bump($ip, 'p');
            self::grant_trust();
            return;
        }

        $honeypot = in_array('honeypot_tripped', $codes, true);
        self::bump($ip, $honeypot ? 'h' : 'f');
        self::bump_network($ip);

        // A failure that wasn't merely "no token yet" also costs any earned trust,
        // and a missing token on a trusted visitor means the browser skipped a form
        // the server wouldn't – drop the cookie so the next page load renders.
        self::revoke_trust();
    }

    /**
     * @param string $username
     */
    public static function on_login_failed($username = ''): void {
        if (!self::enabled()) {
            return;
        }
        $ip = Client_IP::get();
        self::bump($ip, 'f');
        self::bump_network($ip);
    }

    /* =========================================================
     * Counters
     * ======================================================= */

    /**
     * @return array{f:int,h:int,p:int,v:int[]}
     */
    private static function empty_row(): array {
        return [ 'f' => 0, 'h' => 0, 'p' => 0, 'v' => [] ];
    }

    private static function key(string $type, string $id): string {
        return 'kitgenix_turnstile_risk_' . substr(hash_hmac('sha256', $type . '|' . $id, \wp_salt('nonce')), 0, 24);
    }

    /**
     * @return array{f:int,h:int,p:int,v:int[]}
     */
    private static function get_row(string $type, string $id): array {
        if ($id === '' || $id === '0.0.0.0') {
            return self::empty_row();
        }
        $row = \get_transient(self::key($type, $id));
        return is_array($row) ? array_merge(self::empty_row(), $row) : self::empty_row();
    }

    /**
     * @param array{f:int,h:int,p:int,v:int[]} $row
     */
    private static function put_row(string $type, string $id, array $row): void {
        if ($id === '' || $id === '0.0.0.0') {
            return;
        }
        \set_transient(self::key($type, $id), $row, self::TTL);
        self::$memo = [];
    }

    private static function bump(string $ip, string $field): void {
        $row = self::get_row('ip', $ip);
        // Cap so a flood from one address stops writing once it's maxed out.
        if ($row[$field] >= 50) {
            return;
        }
        $row[$field]++;
        if ($field === 'p' && $row['f'] > 0) {
            $row['f']--; // a genuine pass slowly earns back an address's reputation
        }
        self::put_row('ip', $ip, $row);
    }

    private static function bump_network(string $ip): void {
        $asn    = Client_IP::get_asn();
        $net_id = $asn > 0 ? 'asn:' . $asn : Client_IP::network_of($ip);
        if ($net_id === '') {
            return;
        }
        $row = self::get_row('net', $net_id);
        if ($row['f'] >= 200) {
            return;
        }
        $row['f']++;
        self::put_row('net', $net_id, $row);
    }

    private static function count_submission(string $ip): void {
        $row   = self::get_row('ip', $ip);
        $now   = time();
        $times = array_values(array_filter(array_map('intval', $row['v']), static function ($t) use ($now) {
            return $t > $now - 3600;
        }));
        $times[] = $now;
        $row['v'] = array_slice($times, -50);
        self::put_row('ip', $ip, $row);
    }

    /**
     * @param int[] $times
     */
    private static function recent_count(array $times, int $window): int {
        $cut = time() - $window;
        return count(array_filter(array_map('intval', $times), static function ($t) use ($cut) {
            return $t > $cut;
        }));
    }

    /**
     * Reset one address's counters (admin action / tests).
     */
    public static function forget_ip(string $ip): void {
        \delete_transient(self::key('ip', $ip));
        $net = Client_IP::network_of($ip);
        if ($net !== '') {
            \delete_transient(self::key('net', $net));
        }
        self::$memo = [];
    }

    /* =========================================================
     * Render timestamp (time-to-submit)
     * ======================================================= */

    public static function issue_render_stamp(): string {
        $t = (string) time();
        return $t . '.' . substr(hash_hmac('sha256', 'rt|' . $t, \wp_salt('nonce')), 0, 32);
    }

    /**
     * @return int|null Seconds between render and submit; null when no stamp was
     *                  posted; -1 when the stamp was forged or from the future.
     */
    public static function time_to_submit(): ?int {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- signed value, verified below.
        $raw = isset($_POST[self::RT_FIELD]) ? \sanitize_text_field(\wp_unslash($_POST[self::RT_FIELD])) : '';
        if ($raw === '') {
            return null;
        }
        $parts = explode('.', $raw, 2);
        if (count($parts) !== 2 || !ctype_digit($parts[0])) {
            return -1;
        }
        $expect = substr(hash_hmac('sha256', 'rt|' . $parts[0], \wp_salt('nonce')), 0, 32);
        if (!hash_equals($expect, $parts[1])) {
            return -1;
        }
        $elapsed = time() - (int) $parts[0];
        if ($elapsed < -5) {
            return -1;
        }
        return max(0, $elapsed);
    }

    /* =========================================================
     * Trusted-visitor cookie
     * ======================================================= */

    private static function cookie_secret(): string {
        return \wp_salt('secure_auth') . '|kitgenix-ts-trust';
    }

    private static function binding(): array {
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? \sanitize_text_field(\wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
        return [
            'n' => substr(hash('sha256', Client_IP::network_of(Client_IP::get())), 0, 16),
            'u' => substr(hash('sha256', $ua), 0, 16),
        ];
    }

    /**
     * Verified passes recorded in the visitor's trust cookie (0 when absent,
     * expired, tampered with or presented from another network/browser).
     */
    public static function trust_level(): int {
        $data = self::read_trust_cookie();
        return $data ? (int) $data['p'] : 0;
    }

    /**
     * @return array{p:int,i:int,x:int,n:string,u:string}|null
     */
    private static function read_trust_cookie(): ?array {
        if (empty($_COOKIE[self::COOKIE])) {
            return null;
        }
        $raw   = \sanitize_text_field(\wp_unslash($_COOKIE[self::COOKIE]));
        $parts = explode('.', $raw, 2);
        if (count($parts) !== 2) {
            return null;
        }
        if (!hash_equals(hash_hmac('sha256', $parts[0], self::cookie_secret()), $parts[1])) {
            return null;
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || !isset($data['p'], $data['x'], $data['n'], $data['u'])) {
            return null;
        }
        $bind = self::binding();
        if ((int) $data['x'] < time() || !hash_equals($bind['n'], (string) $data['n']) || !hash_equals($bind['u'], (string) $data['u'])) {
            return null;
        }
        return [ 'p' => (int) $data['p'], 'i' => (int) ($data['i'] ?? 0), 'x' => (int) $data['x'], 'n' => (string) $data['n'], 'u' => (string) $data['u'] ];
    }

    /**
     * Build a signed cookie value (public for tests).
     */
    public static function build_trust_value(int $passes, int $issued, int $expires): string {
        $payload = array_merge([ 'p' => $passes, 'i' => $issued, 'x' => $expires ], self::binding());
        $b64     = rtrim(strtr(base64_encode((string) \wp_json_encode($payload)), '+/', '-_'), '=');
        return $b64 . '.' . hash_hmac('sha256', $b64, self::cookie_secret());
    }

    private static function grant_trust(): void {
        if (empty(Security_Settings::get('risk_trust_enabled'))) {
            return;
        }
        $current = self::read_trust_cookie();
        $now     = time();
        $issued  = $current ? $current['i'] : $now;
        $expires = $current ? $current['x'] : $now + DAY_IN_SECONDS * (int) Security_Settings::get('risk_trust_days', 30);
        $passes  = min(100, ($current ? $current['p'] : 0) + 1);
        self::send_cookie(self::build_trust_value($passes, $issued, $expires), $expires);
    }

    private static function revoke_trust(): void {
        if (!empty($_COOKIE[self::COOKIE])) {
            self::send_cookie('', time() - YEAR_IN_SECONDS);
        }
    }

    private static function send_cookie(string $value, int $expires): void {
        $_COOKIE[self::COOKIE] = $value;
        if (headers_sent() || (defined('WP_CLI') && WP_CLI)) {
            return;
        }
        setcookie(self::COOKIE, $value, [
            'expires'  => $expires,
            'path'     => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'domain'   => defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
            'secure'   => \is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /* =========================================================
     * REST: what should this browser render?
     * ======================================================= */

    public static function register_routes(): void {
        \register_rest_route('kitgenix-turnstile/v1', '/risk', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'rest_risk' ],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Public, uncached. Deliberately does not reveal the score or signals – only
     * what to render – so it can't be used as a scoring oracle.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public static function rest_risk($request) {
        $d    = self::decide('', false);
        $data = [
            'mode'    => $d['mode'] === 'block' ? 'stepup' : $d['mode'],
            'rt'      => self::issue_render_stamp(),
            'sitekey' => '',
            'variant' => '',
        ];
        if ($data['mode'] === 'stepup' && self::stepup_keys_configured()) {
            $data['sitekey'] = (string) Security_Settings::get('risk_stepup_site_key', '');
            $data['variant'] = 'stepup';
        }
        $response = new \WP_REST_Response($data, 200);
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
        $response->header('CDN-Cache-Control', 'no-store');
        $response->header('X-Robots-Tag', 'noindex');
        return $response;
    }
}
