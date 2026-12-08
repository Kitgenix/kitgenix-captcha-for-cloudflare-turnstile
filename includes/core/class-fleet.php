<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core;

use KitgenixCaptchaForCloudflareTurnstile\Admin\Admin_Options;

defined('ABSPATH') || exit;

/**
 * Agency & multisite management (roadmap §6).
 *
 * One site (the hub) manages many (the fleet). Two kinds of target:
 *  – paired sites anywhere on the internet, connected with a one-time pairing
 *    code and then talking over HMAC-signed REST requests (the same pairing /
 *    signing pattern as Kitgenix's multi-store plugins);
 *  – on WordPress Multisite, every site in the network, managed directly.
 *
 * The hub can push any of these groups to selected sites: Turnstile keys,
 * display, integrations, security, adaptive risk, content spam (including the
 * shared blocklist), breached passwords and the two-factor policy. Per-site
 * overrides let one site keep its own keys or skip groups.
 *
 * Signed request headers: X-Kitgenix-Fleet (hub id), X-Kitgenix-Timestamp,
 * X-Kitgenix-Nonce, X-Kitgenix-Signature = HMAC-SHA256(secret,
 * METHOD \n route \n timestamp \n nonce \n sha256(body)). 5-minute clock window,
 * nonces are single-use. HTTPS is required (filterable for local testing).
 */
class Fleet {

    public const OPTION    = 'kitgenix_turnstile_fleet';
    public const NS        = 'kitgenix-turnstile/v1';
    private const WINDOW   = 300;
    private const CODE_TTL = 600;

    public static function init(): void {
        \add_action('rest_api_init', [ __CLASS__, 'register_routes' ]);
    }

    /* =========================================================
     * State
     * ======================================================= */

    /**
     * @return array<string,mixed>
     */
    public static function state(): array {
        $s = \get_option(self::OPTION, []);
        $s = is_array($s) ? $s : [];
        if (empty($s['uuid'])) {
            $s['uuid'] = \wp_generate_uuid4();
            \update_option(self::OPTION, $s, false);
        }
        return $s;
    }

    /**
     * @param array<string,mixed> $changes
     */
    private static function update_state(array $changes): void {
        \update_option(self::OPTION, array_merge(self::state(), $changes), false);
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public static function sites(): array {
        $s = self::state();
        return is_array($s['sites'] ?? null) ? $s['sites'] : [];
    }

    /**
     * @param array<string,array<string,mixed>> $sites
     */
    private static function save_sites(array $sites): void {
        self::update_state([ 'sites' => $sites ]);
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function hub(): ?array {
        $h = self::state()['hub'] ?? null;
        return is_array($h) && !empty($h['uuid']) ? $h : null;
    }

    public static function require_https(): bool {
        return (bool) \apply_filters('kitgenix_turnstile_fleet_require_https', true);
    }

    /* =========================================================
     * Settings groups
     * ======================================================= */

    /**
     * @return array<string,string> group => label
     */
    public static function group_labels(): array {
        return [
            'keys'         => \__('Turnstile Site Key & Secret Key', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'display'      => \__('Display', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'integrations' => \__('Integrations', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'security'     => \__('Security (lockout, XML-RPC, whitelist, proxies)', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'risk'         => \__('Adaptive risk', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'spam'         => \__('Content spam (incl. blocklist)', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'password'     => \__('Breached passwords', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'twofactor'    => \__('Two-factor policy', 'kitgenix-captcha-for-cloudflare-turnstile'),
        ];
    }

    /**
     * Which group a main-settings key belongs to ('' = never synced).
     */
    public static function main_key_group(string $key): string {
        if (in_array($key, [ 'site_key', 'secret_key' ], true)) {
            return 'keys';
        }
        if (in_array($key, [ 'theme', 'widget_size', 'appearance', 'language', 'disable_submit', 'defer_scripts', 'lazy_render_widgets', 'error_message', 'extra_message' ], true)) {
            return 'display';
        }
        if (preg_match('/^(enable_|wp_.*_form$|wc_.*_form$|edd_.*_form$|mode_|theme_override_|size_override_|language_override_)/', $key)) {
            return 'integrations';
        }
        if (preg_match('/^(login_lockout_|whitelist_|trusted_prox|trust_proxy|respect_proxy_headers)/', $key)
            || in_array($key, [ 'replay_protection', 'dev_mode_warn_only', 'cf_failsafe_enabled', 'disable_xmlrpc', 'block_user_enumeration', 'honeypot_enabled', 'test_mode_integrations' ], true)) {
            return 'security';
        }
        return '';
    }

    /**
     * Build the payload for a push from this (hub) site's own settings.
     *
     * @param string[]            $groups
     * @param array<string,mixed> $overrides Per-site overrides: site_key, secret_key (enc), exclude_groups[].
     * @return array<string,mixed>
     */
    public static function build_payload(array $groups, array $overrides = []): array {
        $exclude = array_map('strval', (array) ($overrides['exclude_groups'] ?? []));
        $groups  = array_values(array_diff(array_intersect($groups, array_keys(self::group_labels())), $exclude));
        $main    = Settings_Overrides::get_stored_settings();
        $payload = [ 'main' => [], 'security' => [], 'groups' => $groups ];

        foreach ($main as $k => $v) {
            $g = self::main_key_group((string) $k);
            if ($g !== '' && in_array($g, $groups, true)) {
                $payload['main'][$k] = $v;
            }
        }
        if (in_array('keys', $groups, true)) {
            // Effective keys (including host-level overrides) unless this site has its own.
            $effective = (array) \get_option('kitgenix_captcha_for_cloudflare_turnstile_settings', []);
            $payload['main']['site_key']   = (string) ($overrides['site_key'] ?? '') !== '' ? (string) $overrides['site_key'] : (string) ($effective['site_key'] ?? '');
            $payload['main']['secret_key'] = (string) ($overrides['secret_key'] ?? '') !== '' ? Security_Settings::decrypt((string) $overrides['secret_key']) : (string) ($effective['secret_key'] ?? '');
        }
        foreach ([ 'risk', 'spam', 'password', 'twofactor' ] as $g) {
            if (in_array($g, $groups, true)) {
                $payload['security'][$g] = Security_Settings::export_group($g, true);
            }
        }
        return $payload;
    }

    /**
     * Apply a pushed payload to the current site.
     *
     * @param array<string,mixed> $payload
     * @return array{applied:string[],skipped:string[]}
     */
    public static function apply_payload(array $payload): array {
        $groups  = array_map('strval', (array) ($payload['groups'] ?? []));
        $skipped = [];
        $main_in = is_array($payload['main'] ?? null) ? $payload['main'] : [];

        if (in_array('keys', $groups, true) && empty(Security_Settings::get('fleet_allow_keys'))) {
            unset($main_in['site_key'], $main_in['secret_key']);
            $skipped[] = 'keys';
        }
        // Only accept keys belonging to the announced groups.
        $main_in = array_filter($main_in, static function ($k) use ($groups) {
            $g = self::main_key_group((string) $k);
            return $g !== '' && in_array($g, $groups, true);
        }, ARRAY_FILTER_USE_KEY);

        if (!empty($main_in) && class_exists(Admin_Options::class)) {
            $stored = Settings_Overrides::get_stored_settings();
            $merged = array_merge($stored, $main_in);
            // Booleans absent from the incoming group mean "off" on the hub.
            foreach ($stored as $k => $v) {
                $g = self::main_key_group((string) $k);
                if ($g !== '' && $g !== 'keys' && in_array($g, $groups, true) && !array_key_exists($k, $main_in)) {
                    $merged[$k] = is_int($v) ? 0 : $v;
                }
            }
            if (!array_key_exists('secret_key', $main_in)) {
                $merged['secret_key'] = (string) ($stored['secret_key'] ?? '');
            }
            Admin_Options::save_trusted(Admin_Options::sanitize_imported_settings($merged));
        }

        $sec = is_array($payload['security'] ?? null) ? $payload['security'] : [];
        $sec = array_intersect_key($sec, array_flip(array_intersect($groups, [ 'risk', 'spam', 'password', 'twofactor' ])));
        Security_Settings::apply_groups($sec);

        $applied = array_values(array_diff($groups, $skipped));
        self::update_state([ 'last_applied' => [ 'time' => time(), 'groups' => $applied ] ]);
        \do_action('kitgenix_turnstile_fleet_applied', $applied, $payload);
        return [ 'applied' => $applied, 'skipped' => $skipped ];
    }

    /**
     * Health/status snapshot this site reports to its hub.
     *
     * @return array<string,mixed>
     */
    public static function build_status(): array {
        $settings = (array) \get_option('kitgenix_captcha_for_cloudflare_turnstile_settings', []);
        $metrics  = class_exists(Turnstile_Validator::class) ? Turnstile_Validator::get_metrics_snapshot() : [];
        $setup    = class_exists(Setup_Verification::class) ? Setup_Verification::get_status() : [];
        return [
            'uuid'          => (string) self::state()['uuid'],
            'name'          => \wp_specialchars_decode((string) \get_bloginfo('name'), ENT_QUOTES),
            'url'           => \home_url('/'),
            'version'       => defined('KitgenixCaptchaForCloudflareTurnstile_Version') ? (string) constant('KitgenixCaptchaForCloudflareTurnstile_Version') : '',
            'wp'            => (string) \get_bloginfo('version'),
            'php'           => PHP_VERSION,
            'keys'          => !empty($settings['site_key']) && !empty($settings['secret_key']),
            'setup_ok'      => !empty($setup['ok']) || (($setup['status'] ?? '') === 'success'),
            'checks_total'  => (int) ($metrics['checks_total'] ?? $metrics['total'] ?? 0),
            'checks_failed' => (int) ($metrics['checks_failed'] ?? $metrics['failed'] ?? 0),
            'risk'          => !empty(Security_Settings::get('risk_enabled')),
            'spam'          => (string) Security_Settings::get('spam_mode', 'off'),
            'pwned'         => (string) Security_Settings::get('pwned_mode', 'off'),
            'twofactor'     => !empty(Security_Settings::get('tfa_enabled')),
            'lockout'       => !empty($settings['login_lockout_enabled']),
            'last_applied'  => self::state()['last_applied'] ?? null,
            'time'          => time(),
        ];
    }

    /* =========================================================
     * Signing
     * ======================================================= */

    public static function canonical(string $method, string $route, string $timestamp, string $nonce, string $body): string {
        return strtoupper($method) . "\n" . $route . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $body);
    }

    public static function sign(string $secret, string $method, string $route, string $timestamp, string $nonce, string $body): string {
        return hash_hmac('sha256', self::canonical($method, $route, $timestamp, $nonce, $body), $secret);
    }

    /* =========================================================
     * Child side: pairing code + REST routes
     * ======================================================= */

    public static function generate_pairing_code(): string {
        $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code  = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alpha[random_int(0, strlen($alpha) - 1)];
        }
        \set_transient('kitgenix_turnstile_fleet_code', hash('sha256', $code), self::CODE_TTL);
        return $code;
    }

    public static function register_routes(): void {
        \register_rest_route(self::NS, '/fleet/pair', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_pair' ],
            'permission_callback' => '__return_true',
        ]);
        foreach ([ 'status' => 'GET', 'apply' => 'POST', 'unpair' => 'POST' ] as $route => $method) {
            \register_rest_route(self::NS, '/fleet/' . $route, [
                'methods'             => $method,
                'callback'            => [ __CLASS__, 'rest_' . $route ],
                'permission_callback' => [ __CLASS__, 'verify_signed_request' ],
            ]);
        }
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function rest_pair($request) {
        if (empty(Security_Settings::get('fleet_child_enabled'))) {
            return new \WP_Error('kitgenix_fleet_disabled', 'This site does not accept fleet management.', [ 'status' => 403 ]);
        }
        if (self::require_https() && !\is_ssl()) {
            return new \WP_Error('kitgenix_fleet_https', 'HTTPS is required.', [ 'status' => 400 ]);
        }
        $ip     = Client_IP::get();
        $rl_key = 'kitgenix_turnstile_fleet_rl_' . md5($ip);
        $tries  = (int) \get_transient($rl_key);
        if ($tries >= 15) {
            return new \WP_Error('kitgenix_fleet_rate_limited', 'Too many pairing attempts.', [ 'status' => 429 ]);
        }
        \set_transient($rl_key, $tries + 1, 10 * MINUTE_IN_SECONDS);

        $code     = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $request->get_param('code')));
        $expected = (string) \get_transient('kitgenix_turnstile_fleet_code');
        if ($expected === '' || $code === '' || !hash_equals($expected, hash('sha256', $code))) {
            return new \WP_Error('kitgenix_fleet_bad_code', 'Invalid or expired pairing code.', [ 'status' => 403 ]);
        }
        $secret = (string) $request->get_param('secret');
        $hub    = (array) $request->get_param('hub');
        $raw    = base64_decode($secret, true);
        if ($raw === false || strlen($raw) < 32 || empty($hub['uuid']) || !\wp_is_uuid((string) $hub['uuid'])) {
            return new \WP_Error('kitgenix_fleet_bad_request', 'Invalid pairing request.', [ 'status' => 400 ]);
        }
        \delete_transient('kitgenix_turnstile_fleet_code');
        self::update_state([
            'hub' => [
                'uuid'      => (string) $hub['uuid'],
                'name'      => \sanitize_text_field((string) ($hub['name'] ?? '')),
                'url'       => \esc_url_raw((string) ($hub['url'] ?? '')),
                'secret'    => Security_Settings::encrypt($secret),
                'paired_at' => time(),
            ],
        ]);
        return new \WP_REST_Response(array_merge(self::build_status(), [ 'rest' => \rest_url() ]), 200);
    }

    /**
     * permission_callback for signed routes.
     *
     * @param \WP_REST_Request $request
     * @return true|\WP_Error
     */
    public static function verify_signed_request($request) {
        $hub = self::hub();
        if (!$hub) {
            return new \WP_Error('kitgenix_fleet_unpaired', 'Not paired.', [ 'status' => 401 ]);
        }
        $id    = (string) $request->get_header('x-kitgenix-fleet');
        $ts    = (string) $request->get_header('x-kitgenix-timestamp');
        $nonce = (string) $request->get_header('x-kitgenix-nonce');
        $sig   = (string) $request->get_header('x-kitgenix-signature');
        if (!hash_equals((string) $hub['uuid'], $id) || !ctype_digit($ts) || abs(time() - (int) $ts) > self::WINDOW || !preg_match('/^[A-Za-z0-9_\-]{16,64}$/', $nonce)) {
            return new \WP_Error('kitgenix_fleet_bad_signature', 'Bad signature.', [ 'status' => 401 ]);
        }
        $secret = Security_Settings::decrypt((string) $hub['secret']);
        $expect = self::sign($secret, $request->get_method(), $request->get_route(), $ts, $nonce, (string) $request->get_body());
        if ($secret === '' || !hash_equals($expect, strtolower($sig))) {
            return new \WP_Error('kitgenix_fleet_bad_signature', 'Bad signature.', [ 'status' => 401 ]);
        }
        $nonce_key = 'kitgenix_turnstile_fleet_n_' . md5($id . '|' . $nonce);
        if (\get_transient($nonce_key)) {
            return new \WP_Error('kitgenix_fleet_replay', 'Replayed request.', [ 'status' => 401 ]);
        }
        \set_transient($nonce_key, 1, 2 * self::WINDOW);
        return true;
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function rest_status($request): \WP_REST_Response {
        return new \WP_REST_Response(self::build_status(), 200);
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function rest_apply($request): \WP_REST_Response {
        $payload = json_decode((string) $request->get_body(), true);
        $result  = self::apply_payload(is_array($payload) ? $payload : []);
        return new \WP_REST_Response(array_merge($result, [ 'status' => self::build_status() ]), 200);
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function rest_unpair($request): \WP_REST_Response {
        $s = self::state();
        unset($s['hub']);
        \update_option(self::OPTION, $s, false);
        return new \WP_REST_Response([ 'ok' => true ], 200);
    }

    public static function leave_hub(): void {
        $s = self::state();
        unset($s['hub']);
        \update_option(self::OPTION, $s, false);
    }

    /* =========================================================
     * Hub side
     * ======================================================= */

    /**
     * @return string[] Candidate REST URLs for a route on a remote site.
     */
    private static function endpoint_candidates(string $site_url, string $rest_base, string $route): array {
        $out = [];
        if ($rest_base !== '') {
            $out[] = rtrim($rest_base, '/') . '/' . self::NS . $route;
        }
        $site  = rtrim($site_url, '/');
        $out[] = $site . '/wp-json/' . self::NS . $route;
        $out[] = $site . '/?rest_route=/' . self::NS . $route;
        return array_values(array_unique($out));
    }

    /**
     * Pair with a remote site using the code shown on that site.
     *
     * @return array{ok:bool,message:string,site?:array<string,mixed>}
     */
    public static function pair_remote(string $url, string $code): array {
        $url = \esc_url_raw(trim($url));
        $scheme = (string) \wp_parse_url($url, PHP_URL_SCHEME);
        if ($url === '' || !\wp_http_validate_url($url)) {
            return [ 'ok' => false, 'message' => \__('Enter the site\'s full URL.', 'kitgenix-captcha-for-cloudflare-turnstile') ];
        }
        if (self::require_https() && $scheme !== 'https') {
            return [ 'ok' => false, 'message' => \__('The site must use HTTPS.', 'kitgenix-captcha-for-cloudflare-turnstile') ];
        }
        $secret = base64_encode(random_bytes(32));
        $body   = (string) \wp_json_encode([
            'code'   => strtoupper(trim($code)),
            'secret' => $secret,
            'hub'    => [ 'uuid' => self::state()['uuid'], 'name' => \get_bloginfo('name'), 'url' => \home_url('/') ],
        ]);
        $last_error = '';
        foreach (self::endpoint_candidates($url, '', '/fleet/pair') as $endpoint) {
            $resp = \wp_remote_post($endpoint, [
                'timeout' => 20,
                'headers' => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
                'body'    => $body,
            ]);
            if (\is_wp_error($resp)) {
                $last_error = $resp->get_error_message();
                continue;
            }
            $status = (int) \wp_remote_retrieve_response_code($resp);
            $json   = json_decode((string) \wp_remote_retrieve_body($resp), true);
            if ($status === 404 && (!is_array($json) || ($json['code'] ?? '') === 'rest_no_route')) {
                $last_error = \__('The Turnstile plugin (2.3.0 or later) was not found on that site, or its fleet option is off.', 'kitgenix-captcha-for-cloudflare-turnstile');
                continue;
            }
            if (!is_array($json)) {
                // Not the REST API (e.g. /wp-json/ served the home page on a site
                // with plain permalinks): try the next URL form.
                $last_error = \__('That site did not answer like a WordPress REST API. Check the URL.', 'kitgenix-captcha-for-cloudflare-turnstile');
                continue;
            }
            if ($status !== 200 || !is_array($json) || empty($json['uuid'])) {
                $last_error = is_array($json) && !empty($json['message']) ? (string) $json['message'] : sprintf('HTTP %d', $status);
                break;
            }
            $sites = self::sites();
            $uuid  = (string) $json['uuid'];
            $site  = [
                'uuid'        => $uuid,
                'type'        => 'remote',
                'name'        => \sanitize_text_field((string) ($json['name'] ?? $url)),
                'url'         => \esc_url_raw((string) ($json['url'] ?? $url)),
                'rest'        => \esc_url_raw((string) ($json['rest'] ?? '')),
                'secret'      => Security_Settings::encrypt($secret),
                'paired_at'   => time(),
                'last_status' => $json,
                'last_seen'   => time(),
                'overrides'   => $sites[$uuid]['overrides'] ?? [],
            ];
            $sites[$uuid] = $site;
            self::save_sites($sites);
            return [ 'ok' => true, 'message' => '', 'site' => $site ];
        }
        return [ 'ok' => false, 'message' => $last_error !== '' ? $last_error : \__('Pairing failed.', 'kitgenix-captcha-for-cloudflare-turnstile') ];
    }

    /**
     * Signed request from the hub to a paired site.
     *
     * @param array<string,mixed> $site
     * @return array{ok:bool,status:int,data:mixed,error:string}
     */
    public static function signed_request(array $site, string $method, string $route, ?array $payload = null): array {
        $secret = Security_Settings::decrypt((string) ($site['secret'] ?? ''));
        if ($secret === '') {
            return [ 'ok' => false, 'status' => 0, 'data' => null, 'error' => 'missing secret' ];
        }
        $body  = $payload === null ? '' : (string) \wp_json_encode($payload);
        $error = '';
        foreach (self::endpoint_candidates((string) $site['url'], (string) ($site['rest'] ?? ''), $route) as $endpoint) {
            $ts    = (string) time();
            $nonce = Fleet_Nonce::make();
            $resp  = \wp_remote_request($endpoint, [
                'method'  => $method,
                'timeout' => 20,
                'headers' => [
                    'Content-Type'         => 'application/json',
                    'Accept'               => 'application/json',
                    'X-Kitgenix-Fleet'     => (string) self::state()['uuid'],
                    'X-Kitgenix-Timestamp' => $ts,
                    'X-Kitgenix-Nonce'     => $nonce,
                    'X-Kitgenix-Signature' => self::sign($secret, $method, '/' . self::NS . $route, $ts, $nonce, $body),
                    'X-Kitgenix-Version'   => defined('KitgenixCaptchaForCloudflareTurnstile_Version') ? (string) constant('KitgenixCaptchaForCloudflareTurnstile_Version') : '',
                ],
                'body'    => $method === 'GET' ? null : $body,
            ]);
            if (\is_wp_error($resp)) {
                $error = $resp->get_error_message();
                continue;
            }
            $status = (int) \wp_remote_retrieve_response_code($resp);
            $json   = json_decode((string) \wp_remote_retrieve_body($resp), true);
            if (($status === 404 && is_array($json) && ($json['code'] ?? '') === 'rest_no_route') || !is_array($json)) {
                $error = is_array($json) ? 'route not found' : 'HTTP ' . $status . ' (not a REST response)';
                continue;
            }
            return [
                'ok'     => $status >= 200 && $status < 300,
                'status' => $status,
                'data'   => $json,
                'error'  => ($status >= 200 && $status < 300) ? '' : (is_array($json) && isset($json['message']) ? (string) $json['message'] : 'HTTP ' . $status),
            ];
        }
        return [ 'ok' => false, 'status' => 0, 'data' => null, 'error' => $error ];
    }

    /**
     * Multisite network sites as fleet targets (excluding the current site).
     *
     * @return array<string,array<string,mixed>>
     */
    public static function network_sites(): array {
        if (!\is_multisite() || !\current_user_can('manage_network_options')) {
            return [];
        }
        $out = [];
        foreach (\get_sites([ 'number' => 500, 'deleted' => 0, 'archived' => 0 ]) as $site) {
            if ((int) $site->blog_id === (int) \get_current_blog_id()) {
                continue;
            }
            $key       = 'blog-' . (int) $site->blog_id;
            $overrides = self::sites()[$key]['overrides'] ?? [];
            $out[$key] = [
                'uuid'      => $key,
                'type'      => 'network',
                'blog_id'   => (int) $site->blog_id,
                'name'      => (string) \get_blog_option((int) $site->blog_id, 'blogname'),
                'url'       => \get_home_url((int) $site->blog_id, '/'),
                'overrides' => $overrides,
            ];
        }
        return $out;
    }

    /**
     * All targets (paired remote sites + network sites).
     *
     * @return array<string,array<string,mixed>>
     */
    public static function targets(): array {
        $remote = array_filter(self::sites(), static function ($s) {
            return ($s['type'] ?? 'remote') === 'remote';
        });
        return array_merge($remote, self::network_sites());
    }

    /**
     * Push groups to targets.
     *
     * @param string[] $target_ids
     * @param string[] $groups
     * @return array<string,array{ok:bool,message:string}>
     */
    public static function push(array $target_ids, array $groups): array {
        $targets = self::targets();
        $sites   = self::sites();
        $results = [];
        foreach ($target_ids as $id) {
            if (!isset($targets[$id])) {
                continue;
            }
            $t       = $targets[$id];
            $payload = self::build_payload($groups, (array) ($t['overrides'] ?? []));
            if (($t['type'] ?? '') === 'network') {
                \switch_to_blog((int) $t['blog_id']);
                try {
                    Security_Settings::flush_cache();
                    $r = self::apply_payload($payload);
                } finally {
                    \restore_current_blog();
                    Security_Settings::flush_cache();
                }
                $results[$id] = [ 'ok' => true, 'message' => implode(', ', $r['applied']) . ($r['skipped'] ? ' (' . \__('skipped', 'kitgenix-captcha-for-cloudflare-turnstile') . ': ' . implode(', ', $r['skipped']) . ')' : '') ];
                $sites[$id]   = array_merge($sites[$id] ?? [ 'uuid' => $id, 'type' => 'network' ], [ 'last_push' => time() ]);
                continue;
            }
            $res = self::signed_request($t, 'POST', '/fleet/apply', $payload);
            if ($res['ok'] && is_array($res['data'])) {
                $sites[$id]['last_push']   = time();
                $sites[$id]['last_status'] = $res['data']['status'] ?? ($sites[$id]['last_status'] ?? []);
                $sites[$id]['last_seen']   = time();
                $results[$id] = [ 'ok' => true, 'message' => implode(', ', (array) ($res['data']['applied'] ?? [])) . (!empty($res['data']['skipped']) ? ' (' . \__('skipped', 'kitgenix-captcha-for-cloudflare-turnstile') . ': ' . implode(', ', (array) $res['data']['skipped']) . ')' : '') ];
            } else {
                $results[$id] = [ 'ok' => false, 'message' => $res['error'] ];
            }
        }
        self::save_sites($sites);
        return $results;
    }

    /**
     * Refresh status for every paired remote site.
     *
     * @return array<string,array{ok:bool,message:string}>
     */
    public static function refresh_all(): array {
        $sites   = self::sites();
        $results = [];
        foreach ($sites as $id => $site) {
            if (($site['type'] ?? 'remote') !== 'remote') {
                continue;
            }
            $res = self::signed_request($site, 'GET', '/fleet/status');
            if ($res['ok'] && is_array($res['data'])) {
                $sites[$id]['last_status'] = $res['data'];
                $sites[$id]['last_seen']   = time();
                $results[$id] = [ 'ok' => true, 'message' => '' ];
            } else {
                $sites[$id]['last_error'] = $res['error'];
                $results[$id] = [ 'ok' => false, 'message' => $res['error'] ];
            }
        }
        self::save_sites($sites);
        return $results;
    }

    public static function remove_site(string $id): void {
        $sites = self::sites();
        if (isset($sites[$id]) && ($sites[$id]['type'] ?? 'remote') === 'remote') {
            self::signed_request($sites[$id], 'POST', '/fleet/unpair', []); // best effort
        }
        unset($sites[$id]);
        self::save_sites($sites);
    }

    /**
     * @param array{site_key?:string,secret_key?:string,clear_secret?:bool,exclude_groups?:string[]} $input
     */
    public static function save_overrides(string $id, array $input): void {
        $sites = self::sites();
        $base  = $sites[$id] ?? (self::network_sites()[$id] ?? null);
        if (!$base) {
            return;
        }
        $o = (array) ($base['overrides'] ?? []);
        $o['site_key'] = \sanitize_text_field((string) ($input['site_key'] ?? ''));
        $secret        = \sanitize_text_field((string) ($input['secret_key'] ?? ''));
        if (!empty($input['clear_secret']) || $o['site_key'] === '') {
            $o['secret_key'] = '';
        } elseif ($secret !== '') {
            $o['secret_key'] = Security_Settings::encrypt($secret);
        }
        $o['exclude_groups'] = array_values(array_intersect(array_map('sanitize_key', (array) ($input['exclude_groups'] ?? [])), array_keys(self::group_labels())));
        $sites[$id] = array_merge($base, [ 'overrides' => $o ]);
        unset($sites[$id]['secret_cache']);
        self::save_sites($sites);
    }
}

/**
 * Small helper for request nonces (kept separate so tests can stub it).
 */
class Fleet_Nonce {
    public static function make(): string {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }
}
