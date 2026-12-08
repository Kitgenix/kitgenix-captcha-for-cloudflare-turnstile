<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Admin;

use KitgenixCaptchaForCloudflareTurnstile\Core\Breached_Passwords;
use KitgenixCaptchaForCloudflareTurnstile\Core\Client_IP;
use KitgenixCaptchaForCloudflareTurnstile\Core\Cloudflare\Cloudflare_Api;
use KitgenixCaptchaForCloudflareTurnstile\Core\Cloudflare\Edge_Rules;
use KitgenixCaptchaForCloudflareTurnstile\Core\Cloudflare\Security_Dashboard;
use KitgenixCaptchaForCloudflareTurnstile\Core\Fleet;
use KitgenixCaptchaForCloudflareTurnstile\Core\Risk_Engine;
use KitgenixCaptchaForCloudflareTurnstile\Core\Security_Settings;
use KitgenixCaptchaForCloudflareTurnstile\Core\Spam_Guard;
use KitgenixCaptchaForCloudflareTurnstile\Core\TwoFactor\Two_Factor;

defined('ABSPATH') || exit;

/**
 * Settings screens for the 2.3.0 features: Cloudflare (dashboard, API, edge
 * rules), Adaptive Risk, Content Spam, Two-Factor & Passwords, Agency & Fleet.
 *
 * Every card is its own form posting to admin-post.php (action
 * kitgenix_turnstile_feature + an "op"), outside the main options.php form, so
 * saving one card never touches the main settings.
 */
class Feature_UI {

    public const ACTION = 'kitgenix_turnstile_feature';
    private const SLUG  = 'kitgenix-captcha-for-cloudflare-turnstile';

    public static function init(): void {
        \add_action('admin_post_' . self::ACTION, [ __CLASS__, 'handle' ]);
        \add_action('admin_notices', [ __CLASS__, 'render_notice' ]);
        \add_action('admin_enqueue_scripts', [ __CLASS__, 'enqueue' ], 30);
        \add_action('wp_ajax_kitgenix_ts_cf_dashboard', [ __CLASS__, 'ajax_dashboard' ]);
    }

    /**
     * Tabs added by this class (used for the main save row's hide-on list).
     *
     * @return string[]
     */
    public static function tabs(): array {
        return [ 'cloudflare', 'risk', 'spam', 'account', 'fleet' ];
    }

    private static function page_url(string $tab, array $args = []): string {
        return \add_query_arg(array_merge([ 'page' => self::SLUG, 'tab' => $tab ], $args), \admin_url('admin.php')) . '#kitgenix-tab-' . $tab;
    }

    /**
     * @param string $hook
     */
    public static function enqueue($hook): void {
        if (strpos((string) $hook, self::SLUG) === false) {
            return;
        }
        $ver = defined('KitgenixCaptchaForCloudflareTurnstile_Version') ? (string) constant('KitgenixCaptchaForCloudflareTurnstile_Version') : '2.3.0';
        \wp_enqueue_script('kitgenix-turnstile-security-admin', constant('KitgenixCaptchaForCloudflareTurnstile_Assets_URL') . 'js/security-admin.js', [], $ver, true);
        \wp_localize_script('kitgenix-turnstile-security-admin', 'KitgenixTurnstileSecurityAdmin', [
            'ajax'    => \admin_url('admin-ajax.php'),
            'nonce'   => \wp_create_nonce('kitgenix_ts_cf_dashboard'),
            'loading' => \__('Loading Cloudflare security data…', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'error'   => \__('Could not load the Cloudflare dashboard.', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'confirm' => \__('Are you sure?', 'kitgenix-captcha-for-cloudflare-turnstile'),
        ]);
    }

    /* =========================================================
     * Notices (flash messages carried across the admin-post redirect)
     * ======================================================= */

    /**
     * @param string[] $details
     */
    private static function flash(string $type, string $message, array $details = []): void {
        \set_transient('kitgenix_turnstile_notice_' . \get_current_user_id(), [ 'type' => $type, 'msg' => $message, 'details' => $details ], 120);
    }

    public static function render_notice(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        if (!isset($_GET['page']) || \sanitize_key(\wp_unslash($_GET['page'])) !== self::SLUG) {
            return;
        }
        $key = 'kitgenix_turnstile_notice_' . \get_current_user_id();
        $n   = \get_transient($key);
        if (!is_array($n)) {
            return;
        }
        \delete_transient($key);
        $class = $n['type'] === 'error' ? 'notice-error' : ($n['type'] === 'warning' ? 'notice-warning' : 'notice-success');
        echo '<div class="notice ' . \esc_attr($class) . ' is-dismissible"><p>' . \esc_html((string) $n['msg']) . '</p>';
        if (!empty($n['details'])) {
            echo '<ul style="list-style:disc;margin-left:20px">';
            foreach ((array) $n['details'] as $d) {
                echo '<li>' . \esc_html((string) $d) . '</li>';
            }
            echo '</ul>';
        }
        echo '</div>';
    }

    /* =========================================================
     * Request handling
     * ======================================================= */

    public static function handle(): void {
        if (!\current_user_can('manage_options')) {
            \wp_die(\esc_html__('You do not have permission to do that.', 'kitgenix-captcha-for-cloudflare-turnstile'), 403);
        }
        $op = isset($_POST['op']) ? \sanitize_key(\wp_unslash($_POST['op'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified next line.
        // "Roll back selected" is a second submit button inside the deploy form.
        \check_admin_referer(self::ACTION . '_' . ($op === 'edge_rollback' ? 'edge_deploy' : $op));
        $in  = isset($_POST['kgx']) && is_array($_POST['kgx']) ? \wp_unslash($_POST['kgx']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per key by Security_Settings / each op.
        $tab = 'risk';

        switch ($op) {
            case 'save_risk':
            case 'save_spam':
            case 'save_password':
            case 'save_twofactor':
            case 'save_fleet':
                $group = substr($op, 5);
                Security_Settings::save_section($group, (array) $in);
                $tab = [ 'risk' => 'risk', 'spam' => 'spam', 'password' => 'account', 'twofactor' => 'account', 'fleet' => 'fleet' ][$group];
                self::flash('success', \__('Settings saved.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                break;

            case 'risk_forget_me':
                Risk_Engine::forget_ip(Client_IP::get());
                $tab = 'risk';
                self::flash('success', \__('Risk counters for your IP address were reset.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                break;

            case 'cf_connect':
                $tab   = 'cloudflare';
                $token = trim((string) ($in['token'] ?? ''));
                if ($token === '' && in_array(Cloudflare_Api::token_source(), [ 'constant', 'env' ], true)) {
                    $token = Cloudflare_Api::token();
                }
                $res = Cloudflare_Api::connect($token);
                if ($res['ok']) {
                    Cloudflare_Api::save_connection($token, $res);
                    /* translators: %s: Cloudflare zone name */
                    self::flash('success', sprintf(\__('Connected to Cloudflare zone %s.', 'kitgenix-captcha-for-cloudflare-turnstile'), $res['zone_name']));
                } else {
                    self::flash('error', $res['message']);
                }
                break;

            case 'cf_disconnect':
                $tab = 'cloudflare';
                Cloudflare_Api::disconnect();
                self::flash('success', \__('Cloudflare API token removed. Rules already deployed stay on the zone until you roll them back.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                break;

            case 'edge_deploy':
            case 'edge_rollback':
            case 'edge_rollback_all':
            case 'edge_sync':
                $tab  = 'cloudflare';
                $refs = array_values(array_intersect(array_map('sanitize_key', (array) ($in['refs'] ?? [])), array_keys(Edge_Rules::definitions())));
                if ($op === 'edge_sync') {
                    $st = Edge_Rules::sync_status();
                    if (in_array('unknown', $st, true)) {
                        self::flash('warning', \__('Cloudflare could not be reached for some rules, so their status was left unchanged. Try again shortly.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                    } else {
                        self::flash('success', \__('Edge rule status refreshed from Cloudflare.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                    }
                    break;
                }
                if ($op === 'edge_deploy') {
                    if (!$refs) {
                        self::flash('warning', \__('Select at least one rule.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                        break;
                    }
                    $r = Edge_Rules::deploy($refs);
                    $details = [];
                    foreach ($r['errors'] as $ref => $err) {
                        $details[] = $ref . ': ' . $err;
                    }
                    /* translators: %d: number of rules */
                    self::flash($r['ok'] ? 'success' : ($r['deployed'] ? 'warning' : 'error'), sprintf(\_n('%d rule deployed to Cloudflare.', '%d rules deployed to Cloudflare.', count($r['deployed']), 'kitgenix-captcha-for-cloudflare-turnstile'), count($r['deployed'])), $details);
                    break;
                }
                $r = Edge_Rules::rollback($op === 'edge_rollback_all' ? [] : $refs);
                $details = [];
                foreach ($r['errors'] as $ref => $err) {
                    $details[] = $ref . ': ' . $err;
                }
                /* translators: %d: number of rules */
                self::flash($r['ok'] ? 'success' : 'warning', sprintf(\_n('%d rule removed from Cloudflare.', '%d rules removed from Cloudflare.', count($r['removed']), 'kitgenix-captcha-for-cloudflare-turnstile'), count($r['removed'])), $details);
                break;

            case 'pwned_force_reset':
                $tab = 'account';
                $uid = (int) ($in['user_id'] ?? 0);
                if ($uid === \get_current_user_id()) {
                    self::flash('warning', \__('Change your own password from your profile instead.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                } elseif ($uid && \current_user_can('edit_user', $uid) && Breached_Passwords::force_reset($uid)) {
                    self::flash('success', \__('Password reset forced: the old password no longer works, the user was signed out everywhere and emailed a reset link.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                } else {
                    self::flash('error', \__('Could not reset that user.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                }
                break;

            case 'fleet_code':
                $tab = 'fleet';
                if (empty(Security_Settings::get('fleet_child_enabled'))) {
                    self::flash('warning', \__('Turn on "Allow a fleet hub to manage this site" first.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                    break;
                }
                \set_transient('kitgenix_turnstile_fleet_code_plain_' . \get_current_user_id(), Fleet::generate_pairing_code(), 10 * MINUTE_IN_SECONDS);
                break;

            case 'fleet_leave':
                $tab = 'fleet';
                Fleet::leave_hub();
                self::flash('success', \__('This site is no longer managed by a hub.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                break;

            case 'fleet_add':
                $tab = 'fleet';
                $r   = Fleet::pair_remote((string) ($in['url'] ?? ''), (string) ($in['code'] ?? ''));
                if ($r['ok']) {
                    /* translators: %s: site name */
                    self::flash('success', sprintf(\__('Paired with %s.', 'kitgenix-captcha-for-cloudflare-turnstile'), (string) $r['site']['name']));
                } else {
                    self::flash('error', \__('Pairing failed:', 'kitgenix-captcha-for-cloudflare-turnstile') . ' ' . $r['message']);
                }
                break;

            case 'fleet_remove':
                $tab = 'fleet';
                Fleet::remove_site(\sanitize_text_field((string) ($in['id'] ?? '')));
                self::flash('success', \__('Site removed from the fleet.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                break;

            case 'fleet_push':
                $tab     = 'fleet';
                $targets = array_map('sanitize_text_field', (array) ($in['targets'] ?? []));
                $groups  = array_map('sanitize_key', (array) ($in['groups'] ?? []));
                if (!$targets || !$groups) {
                    self::flash('warning', \__('Choose at least one site and one settings group.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                    break;
                }
                $res     = Fleet::push($targets, $groups);
                $all     = Fleet::targets();
                $details = [];
                $ok      = 0;
                foreach ($res as $id => $r) {
                    $ok       += $r['ok'] ? 1 : 0;
                    $details[] = ($all[$id]['name'] ?? $id) . ': ' . ($r['ok'] ? \__('applied', 'kitgenix-captcha-for-cloudflare-turnstile') . ' – ' . $r['message'] : \__('failed', 'kitgenix-captcha-for-cloudflare-turnstile') . ' – ' . $r['message']);
                }
                /* translators: 1: successful sites, 2: total sites */
                self::flash($ok === count($res) ? 'success' : 'warning', sprintf(\__('Pushed to %1$d of %2$d sites.', 'kitgenix-captcha-for-cloudflare-turnstile'), $ok, count($res)), $details);
                break;

            case 'fleet_refresh':
                $tab     = 'fleet';
                $res     = Fleet::refresh_all();
                $bad     = array_filter($res, static function ($r) {
                    return !$r['ok'];
                });
                $details = [];
                foreach ($bad as $id => $r) {
                    $details[] = (Fleet::sites()[$id]['name'] ?? $id) . ': ' . $r['message'];
                }
                self::flash($bad ? 'warning' : 'success', \__('Fleet status refreshed.', 'kitgenix-captcha-for-cloudflare-turnstile'), $details);
                break;

            case 'fleet_overrides':
                $tab = 'fleet';
                Fleet::save_overrides(\sanitize_text_field((string) ($in['id'] ?? '')), [
                    'site_key'       => (string) ($in['site_key'] ?? ''),
                    'secret_key'     => (string) ($in['secret_key'] ?? ''),
                    'clear_secret'   => !empty($in['clear_secret']),
                    'exclude_groups' => (array) ($in['exclude_groups'] ?? []),
                ]);
                self::flash('success', \__('Site overrides saved.', 'kitgenix-captcha-for-cloudflare-turnstile'));
                break;

            default:
                self::flash('error', \__('Unknown action.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        }

        \wp_safe_redirect(self::page_url($tab));
        exit;
    }

    public static function ajax_dashboard(): void {
        \check_ajax_referer('kitgenix_ts_cf_dashboard', 'nonce');
        if (!\current_user_can('manage_options')) {
            \wp_send_json_error([], 403);
        }
        $range = isset($_POST['range']) ? \sanitize_key(\wp_unslash($_POST['range'])) : '24h';
        $force = !empty($_POST['force']);
        if ($force) {
            Security_Dashboard::flush_cache();
        }
        ob_start();
        self::render_dashboard_body(Security_Dashboard::get($range, $force));
        \wp_send_json_success([ 'html' => (string) ob_get_clean() ]);
    }

    /* =========================================================
     * Rendering helpers
     * ======================================================= */

    private static function form_open(string $op, string $id = ''): void {
        echo '<form method="post" action="' . \esc_url(\admin_url('admin-post.php')) . '"' . ($id !== '' ? ' id="' . \esc_attr($id) . '"' : '') . '>';
        echo '<input type="hidden" name="action" value="' . \esc_attr(self::ACTION) . '" />';
        echo '<input type="hidden" name="op" value="' . \esc_attr($op) . '" />';
        \wp_nonce_field(self::ACTION . '_' . $op);
    }

    private static function card_open(string $id, string $tab, string $title, string $intro = ''): void {
        echo '<div class="kitgenix-card" id="' . \esc_attr($id) . '" data-section data-kitgenix-tab-panel="' . \esc_attr($tab) . '">';
        echo '<div class="kitgenix-card-head"><div class="kitgenix-card-head-main"><div class="kitgenix-card-head-text"><h2>' . \esc_html($title) . '</h2></div></div></div>';
        echo '<div class="kitgenix-card-body">';
        if ($intro !== '') {
            echo '<p class="description">' . \esc_html($intro) . '</p>';
        }
    }

    private static function card_close(): void {
        echo '</div></div>';
    }

    private static function row(string $for, string $label, string $desc, callable $control, bool $stacked = false): void {
        echo '<div class="kitgenix-setting-row' . ($stacked ? ' kitgenix-setting-row-stacked' : '') . '"><div class="kitgenix-setting-row-label">';
        echo $for !== '' ? '<label for="' . \esc_attr($for) . '">' . \esc_html($label) . '</label>' : '<span>' . \esc_html($label) . '</span>';
        if ($desc !== '') {
            echo '<p class="kitgenix-setting-row-desc">' . \esc_html($desc) . '</p>';
        }
        echo '</div><div class="kitgenix-setting-row-control">';
        $control();
        echo '</div></div>';
    }

    private static function toggle(string $key, $value): void {
        $id = 'kgx_' . $key;
        echo '<input type="hidden" name="kgx[' . \esc_attr($key) . ']" value="0" />';
        echo '<label class="kitgenix-toggle"><input type="checkbox" class="kitgenix-toggle-input" id="' . \esc_attr($id) . '" name="kgx[' . \esc_attr($key) . ']" value="1"' . \checked(!empty($value), true, false) . ' />';
        echo '<span class="kitgenix-toggle-track"><span class="kitgenix-toggle-thumb"></span></span></label>';
    }

    private static function number(string $key, $value, int $min, int $max): void {
        echo '<input type="number" class="small-text" id="kgx_' . \esc_attr($key) . '" name="kgx[' . \esc_attr($key) . ']" min="' . (int) $min . '" max="' . (int) $max . '" step="1" value="' . \esc_attr((string) $value) . '" />';
    }

    /**
     * @param array<string,string> $options
     */
    private static function select(string $key, $value, array $options): void {
        echo '<select id="kgx_' . \esc_attr($key) . '" name="kgx[' . \esc_attr($key) . ']">';
        foreach ($options as $v => $label) {
            echo '<option value="' . \esc_attr($v) . '"' . \selected((string) $value, (string) $v, false) . '>' . \esc_html($label) . '</option>';
        }
        echo '</select>';
    }

    private static function textarea(string $key, $value, int $rows = 5, string $placeholder = ''): void {
        echo '<textarea class="large-text code" rows="' . (int) $rows . '" id="kgx_' . \esc_attr($key) . '" name="kgx[' . \esc_attr($key) . ']" placeholder="' . \esc_attr($placeholder) . '">' . \esc_textarea((string) $value) . '</textarea>';
    }

    private static function text(string $key, $value, string $type = 'text', string $placeholder = ''): void {
        echo '<input type="' . \esc_attr($type) . '" class="regular-text" id="kgx_' . \esc_attr($key) . '" name="kgx[' . \esc_attr($key) . ']" value="' . \esc_attr((string) $value) . '" placeholder="' . \esc_attr($placeholder) . '" autocomplete="off" />';
    }

    private static function submit(string $label, string $class = 'primary'): void {
        \submit_button($label, $class, 'submit', false);
    }

    private static function date_label(int $ts): string {
        if ($ts <= 0) {
            return '—';
        }
        return \wp_date(\get_option('date_format') . ' ' . \get_option('time_format'), $ts);
    }

    /* =========================================================
     * Menu
     * ======================================================= */

    /**
     * Top-level menu items (rendered inside Settings_UI's top bar, after
     * Forms and Appearance): the Protection dropdown – Login & Access (the
     * core "security" tab) plus the feature tabs – then Cloudflare.
     */
    public static function render_menu_items(): void {
        $base = 'admin.php?page=' . self::SLUG;
        echo '<li class="kitgenix-menu-item kitgenix-has-dropdown">';
        echo '<button type="button" class="kitgenix-menu-link kitgenix-menu-toggle" aria-haspopup="true" aria-expanded="false">' . \esc_html__('Protection', 'kitgenix-captcha-for-cloudflare-turnstile') . '<span class="kitgenix-menu-caret"><svg width="12" height="12" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M9.99999 10.879L13.7125 7.1665L14.773 8.227L9.99999 13L5.22699 8.227L6.28749 7.1665L9.99999 10.879Z" fill="currentColor"></path></svg></span></button>';
        echo '<div class="kitgenix-submenu">';
        $items = [
            'security' => [ \__('Login & Access', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Login protection, rate limiting, allowlists and proxy IPs', 'kitgenix-captcha-for-cloudflare-turnstile'), '<path d="M10 2.5 16.5 5.5v4c0 4-2.7 6.9-6.5 8-3.8-1.1-6.5-4-6.5-8v-4L10 2.5Z" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"></path>' ],
            'risk'    => [ \__('Adaptive Risk', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Challenge only when risk signals call for it', 'kitgenix-captcha-for-cloudflare-turnstile'), '<path d="M3 15.5 8 10l3 3 6-7" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"></path>' ],
            'spam'    => [ \__('Content Spam', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Disposable emails, links, keywords, blocklist', 'kitgenix-captcha-for-cloudflare-turnstile'), '<path d="M3.5 5.5h13v9h-13z" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"></path><path d="m3.5 5.5 6.5 5 6.5-5" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"></path>' ],
            'account' => [ \__('Two-Factor & Passwords', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('2FA, passkeys and breached-password checks', 'kitgenix-captcha-for-cloudflare-turnstile'), '<rect x="4.5" y="9" width="11" height="8" rx="1.5" stroke="currentColor" stroke-width="1.3"></rect><path d="M7 9V6.5a3 3 0 0 1 6 0V9" stroke="currentColor" stroke-width="1.3"></path>' ],
        ];
        foreach ($items as $tab => [$title, $desc, $svg]) {
            echo '<a class="kitgenix-submenu-item kitgenix-tab-trigger" href="' . \esc_attr($base . '&tab=' . $tab . '#kitgenix-tab-' . $tab) . '" data-kitgenix-tab="' . \esc_attr($tab) . '">';
            echo '<span class="kitgenix-submenu-icon"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg">' . $svg . '</svg></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
            echo '<span class="kitgenix-submenu-text"><span class="kitgenix-submenu-title">' . \esc_html($title) . '</span><span class="kitgenix-submenu-desc">' . \esc_html($desc) . '</span></span></a>';
        }
        echo '</div></li>';
        echo '<li class="kitgenix-menu-item"><a class="kitgenix-menu-link kitgenix-tab-trigger" href="' . \esc_attr($base . '&tab=cloudflare#kitgenix-tab-cloudflare') . '" data-kitgenix-tab="cloudflare">' . \esc_html__('Cloudflare', 'kitgenix-captcha-for-cloudflare-turnstile') . '</a></li>';
    }

    /**
     * Extra item for the "Tools" dropdown.
     */
    public static function render_advanced_menu_items(): void {
        $base = 'admin.php?page=' . self::SLUG;
        echo '<a class="kitgenix-submenu-item kitgenix-tab-trigger" href="' . \esc_attr($base . '&tab=fleet#kitgenix-tab-fleet') . '" data-kitgenix-tab="fleet">';
        echo '<span class="kitgenix-submenu-icon"><svg width="18" height="18" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="2.5" y="3.5" width="6" height="5" rx="1" stroke="currentColor" stroke-width="1.3"></rect><rect x="11.5" y="3.5" width="6" height="5" rx="1" stroke="currentColor" stroke-width="1.3"></rect><rect x="7" y="12" width="6" height="5" rx="1" stroke="currentColor" stroke-width="1.3"></rect><path d="M5.5 8.5v1.5h9V8.5M10 10v2" stroke="currentColor" stroke-width="1.3"></path></svg></span>';
        echo '<span class="kitgenix-submenu-text"><span class="kitgenix-submenu-title">' . \esc_html__('Agency & Fleet', 'kitgenix-captcha-for-cloudflare-turnstile') . '</span><span class="kitgenix-submenu-desc">' . \esc_html__('Manage many sites from one place', 'kitgenix-captcha-for-cloudflare-turnstile') . '</span></span></a>';
    }

    /* =========================================================
     * Panels
     * ======================================================= */

    public static function render_panels(): void {
        self::render_cloudflare();
        self::render_risk();
        self::render_spam();
        self::render_account();
        self::render_fleet();
    }

    /* ---------------- Cloudflare ---------------- */

    private static function render_cloudflare(): void {
        $state     = Cloudflare_Api::state();
        $connected = Cloudflare_Api::is_connected();
        $source    = Cloudflare_Api::token_source();

        self::card_open('section-cloudflare-api', 'cloudflare', \__('Cloudflare API Connection', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Connect a Cloudflare API token to see your zone\'s security events here and to deploy edge rules. The token is stored encrypted and is never included in settings exports.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        echo '<div class="kitgenix-settings-group">';
        if ($connected) {
            echo '<p><span class="dashicons dashicons-yes-alt" style="color:var(--kitgenix-success,#00a32a)" aria-hidden="true"></span> ';
            /* translators: 1: zone name, 2: plan name */
            echo \esc_html(sprintf(\__('Connected to zone %1$s (%2$s plan).', 'kitgenix-captcha-for-cloudflare-turnstile'), (string) ($state['zone_name'] ?? ''), (string) ($state['plan'] ?? '?')));
            if (in_array($source, [ 'constant', 'env' ], true)) {
                echo ' ' . \esc_html__('Token supplied by the KITGENIX_TURNSTILE_CF_API_TOKEN constant/environment variable.', 'kitgenix-captcha-for-cloudflare-turnstile');
            }
            echo '</p>';
        }
        self::form_open('cf_connect');
        self::row('kgx_token', \__('API Token', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Create a custom token at dash.cloudflare.com → My Profile → API Tokens with: Zone → Zone → Read, Zone → Analytics → Read, and (only for edge rules) Zone → Zone WAF → Edit, limited to this site\'s zone.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($connected, $source) { // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A link to the Cloudflare dashboard for the admin; nothing is loaded from it.
            if (in_array($source, [ 'constant', 'env' ], true)) {
                echo '<p class="description">' . \esc_html__('Set in wp-config.php / environment.', 'kitgenix-captcha-for-cloudflare-turnstile') . '</p>';
                return;
            }
            self::text('token', '', 'password', $connected ? \__('•••••••• (saved – paste a new token to replace it)', 'kitgenix-captcha-for-cloudflare-turnstile') : '');
        });
        echo '<p><a href="' . \esc_url('https://dash.cloudflare.com/profile/api-tokens') . '" target="_blank" rel="noopener noreferrer">' . \esc_html__('Open Cloudflare API Tokens', 'kitgenix-captcha-for-cloudflare-turnstile') . '</a></p>'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A link to the Cloudflare dashboard for the admin; nothing is loaded from it.
        self::submit($connected ? \__('Reconnect', 'kitgenix-captcha-for-cloudflare-turnstile') : \__('Connect', 'kitgenix-captcha-for-cloudflare-turnstile'));
        echo '</form>';
        if ($connected || $source === 'option') {
            self::form_open('cf_disconnect');
            echo '<p style="margin-top:12px">';
            self::submit(\__('Disconnect', 'kitgenix-captcha-for-cloudflare-turnstile'), 'secondary');
            echo '</p></form>';
        }
        echo '</div>';
        self::card_close();

        // Dashboard (loaded over AJAX when the tab is opened).
        self::card_open('section-cloudflare-dashboard', 'cloudflare', \__('Cloudflare Security Dashboard', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('What Cloudflare stopped at the edge before it ever reached WordPress: challenges, blocks, WAF and rate-limit hits, where attacks come from and what they target. Data is cached for 5 minutes.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        if (!$connected) {
            echo '<p>' . \esc_html__('Connect an API token above to see this dashboard.', 'kitgenix-captcha-for-cloudflare-turnstile') . '</p>';
        } else {
            echo '<div class="kitgenix-cf-dash-toolbar" role="group" aria-label="' . \esc_attr__('Time range', 'kitgenix-captcha-for-cloudflare-turnstile') . '">';
            foreach ([ '24h' => \__('Last 24 hours', 'kitgenix-captcha-for-cloudflare-turnstile'), '7d' => \__('Last 7 days', 'kitgenix-captcha-for-cloudflare-turnstile') ] as $r => $label) {
                echo '<button type="button" class="button' . ($r === '24h' ? ' button-primary' : '') . '" data-kitgenix-cf-range="' . \esc_attr($r) . '">' . \esc_html($label) . '</button> ';
            }
            echo '<button type="button" class="button" data-kitgenix-cf-refresh>' . \esc_html__('Refresh', 'kitgenix-captcha-for-cloudflare-turnstile') . '</button>';
            echo '</div>';
            echo '<div id="kitgenix-cf-dashboard" data-kitgenix-cf-dashboard aria-live="polite"><p class="description">' . \esc_html__('Open this tab to load the dashboard.', 'kitgenix-captcha-for-cloudflare-turnstile') . '</p></div>';
        }
        self::card_close();

        // Edge rules
        self::card_open('section-cloudflare-edge', 'cloudflare', \__('Cloudflare Edge Rules', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Deploy the recommended WordPress hardening rules straight onto your Cloudflare zone, so attacks are stopped before they reach your server. Every rule is limited to this site\'s hostname, only rules created here are ever changed, and you can roll back at any time.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        $defs     = Edge_Rules::definitions();
        $deployed = Edge_Rules::deployed();
        self::form_open('edge_deploy', 'kgx-edge-form');
        echo '<table class="widefat striped kitgenix-edge-table"><thead><tr><td class="check-column"></td><th>' . \esc_html__('Rule', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('Action', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('Status', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th></tr></thead><tbody>';
        foreach ($defs as $ref => $d) {
            $is_on = isset($deployed[$ref]);
            echo '<tr><th scope="row" class="check-column"><input type="checkbox" name="kgx[refs][]" value="' . \esc_attr($ref) . '"' . \checked($is_on || (!$deployed && $d['default']), true, false) . ' aria-label="' . \esc_attr($d['label']) . '" /></th>';
            echo '<td><strong>' . \esc_html($d['label']) . '</strong><br /><span class="description">' . \esc_html($d['help']) . '</span>';
            echo '<details><summary>' . \esc_html__('Expression', 'kitgenix-captcha-for-cloudflare-turnstile') . '</summary><code style="white-space:pre-wrap;word-break:break-all">' . \esc_html((string) $d['rule']['expression']) . '</code></details></td>';
            $action = (string) $d['rule']['action'] . ($d['phase'] === Edge_Rules::PHASE_RATELIMIT ? ' (' . \__('rate limit', 'kitgenix-captcha-for-cloudflare-turnstile') . ')' : '');
            echo '<td>' . \esc_html($action) . '</td>';
            echo '<td>' . ($is_on
                /* translators: %s: date */
                ? '<span style="color:var(--kitgenix-success,#00a32a)">' . \esc_html(sprintf(\__('Deployed %s', 'kitgenix-captcha-for-cloudflare-turnstile'), self::date_label((int) $deployed[$ref]['deployed_at']))) . '</span>'
                : \esc_html__('Not deployed', 'kitgenix-captcha-for-cloudflare-turnstile')) . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<p class="description">' . \esc_html__('Cloudflare Free allows 5 custom rules and 1 rate-limiting rule per zone; if a limit is reached, Cloudflare\'s error is shown and nothing else on the zone is changed.', 'kitgenix-captcha-for-cloudflare-turnstile') . '</p>';
        echo '<p>';
        if ($connected) {
            self::submit(\__('Deploy selected rules', 'kitgenix-captcha-for-cloudflare-turnstile'));
            echo ' <button type="submit" class="button" name="op" value="edge_rollback" formaction="' . \esc_url(\admin_url('admin-post.php')) . '" data-kitgenix-confirm>' . \esc_html__('Roll back selected', 'kitgenix-captcha-for-cloudflare-turnstile') . '</button>';
        } else {
            echo '<em>' . \esc_html__('Connect an API token with Zone WAF → Edit to deploy rules.', 'kitgenix-captcha-for-cloudflare-turnstile') . '</em>';
        }
        echo '</p></form>';
        if ($connected) {
            echo '<div style="display:flex;gap:8px;flex-wrap:wrap">';
            self::form_open('edge_sync');
            self::submit(\__('Check status on Cloudflare', 'kitgenix-captcha-for-cloudflare-turnstile'), 'secondary');
            echo '</form>';
            if ($deployed) {
                self::form_open('edge_rollback_all');
                echo '<button type="submit" class="button button-link-delete" data-kitgenix-confirm>' . \esc_html__('Roll back all rules', 'kitgenix-captcha-for-cloudflare-turnstile') . '</button></form>';
            }
            echo '</div>';
        }
        self::card_close();
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function render_dashboard_body(array $data): void {
        if (empty($data['ok'])) {
            echo '<div class="notice notice-error inline"><p>' . \esc_html((string) ($data['message'] ?? \__('Could not load data.', 'kitgenix-captcha-for-cloudflare-turnstile'))) . '</p></div>';
            return;
        }
        $t = (array) $data['totals'];
        $tiles = [
            [ \__('Security events', 'kitgenix-captcha-for-cloudflare-turnstile'), number_format_i18n((int) $t['events']) ],
            [ \__('Blocked', 'kitgenix-captcha-for-cloudflare-turnstile'), number_format_i18n((int) $t['blocked']) ],
            [ \__('Challenges issued', 'kitgenix-captcha-for-cloudflare-turnstile'), number_format_i18n((int) $t['challenge_issued']) ],
            [ \__('Challenges solved', 'kitgenix-captcha-for-cloudflare-turnstile'), (int) $t['challenge_issued'] > 0 ? (int) $t['challenge_solve_pct'] . '%' : '—' ],
            [ \__('Challenges failed', 'kitgenix-captcha-for-cloudflare-turnstile'), number_format_i18n((int) $t['failed']) ],
        ];
        echo '<div class="kitgenix-cf-tiles">';
        foreach ($tiles as [$label, $value]) {
            echo '<div class="kitgenix-cf-tile"><span class="kitgenix-cf-tile-value">' . \esc_html($value) . '</span><span class="kitgenix-cf-tile-label">' . \esc_html($label) . '</span></div>';
        }
        echo '</div>';

        self::render_series_chart((array) $data['series'], (string) $data['range']);

        echo '<div class="kitgenix-cf-grid">';
        self::render_top_table(\__('Top countries', 'kitgenix-captcha-for-cloudflare-turnstile'), (array) $data['countries']);
        self::render_top_table(\__('Top networks (ASN)', 'kitgenix-captcha-for-cloudflare-turnstile'), (array) $data['asns']);
        self::render_top_table(\__('Most targeted paths', 'kitgenix-captcha-for-cloudflare-turnstile'), (array) $data['paths']);
        self::render_top_table(\__('Triggered by', 'kitgenix-captcha-for-cloudflare-turnstile'), (array) $data['sources']);
        self::render_top_table(\__('Actions taken', 'kitgenix-captcha-for-cloudflare-turnstile'), (array) $data['actions']);
        echo '</div>';

        echo '<h3>' . \esc_html__('Latest events', 'kitgenix-captcha-for-cloudflare-turnstile') . '</h3>';
        if (empty($data['recent'])) {
            echo '<p class="description">' . \esc_html__('No security events in this period.', 'kitgenix-captcha-for-cloudflare-turnstile') . '</p>';
        } else {
            echo '<div class="kitgenix-table-scroll"><table class="widefat striped"><thead><tr><th>' . \esc_html__('Time', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('Action', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('Source', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('IP / country', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('Request', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th></tr></thead><tbody>';
            foreach ((array) $data['recent'] as $e) {
                echo '<tr><td>' . \esc_html(self::date_label((int) $e['time'])) . '</td><td><span class="kitgenix-cf-badge kitgenix-cf-badge-' . \esc_attr((string) $e['class']) . '">' . \esc_html((string) $e['action']) . '</span></td><td>' . \esc_html((string) $e['source']) . '</td>';
                echo '<td>' . \esc_html((string) $e['ip']) . '<br /><span class="description">' . \esc_html((string) $e['country'] . ($e['asn'] ? ' · AS' . (int) $e['asn'] : '')) . '</span></td>';
                echo '<td><code>' . \esc_html((string) $e['method'] . ' ' . (string) $e['path']) . '</code></td></tr>';
            }
            echo '</tbody></table></div>';
        }
        /* translators: %s: date/time */
        echo '<p class="description">' . \esc_html(sprintf(\__('Fetched %s from Cloudflare.', 'kitgenix-captcha-for-cloudflare-turnstile'), self::date_label((int) $data['fetched_at']))) . (!empty($data['cached']) ? ' ' . \esc_html__('(cached)', 'kitgenix-captcha-for-cloudflare-turnstile') : '') . '</p>';
    }

    /**
     * Hourly security events as an SVG bar chart (single series, so no legend;
     * every bar has a hover tooltip and the table below carries the detail).
     *
     * @param array<int,array{t:int,count:int}> $series
     */
    private static function render_series_chart(array $series, string $range): void {
        if (!$series) {
            return;
        }
        $max   = max(1, max(array_column($series, 'count')));
        $n     = count($series);
        $w     = 720;
        $h     = 160;
        $pad_l = 36;
        $pad_b = 22;
        $plot_w = $w - $pad_l - 4;
        $plot_h = $h - $pad_b - 8;
        $slot   = $plot_w / $n;
        $bar_w  = max(1.0, $slot - 2); // 2px surface gap between bars
        $nice   = (int) (10 ** floor(log10($max)));
        $top    = (int) (ceil($max / $nice) * $nice);

        echo '<figure class="kitgenix-cf-chart"><figcaption>' . \esc_html__('Security events per hour', 'kitgenix-captcha-for-cloudflare-turnstile') . '</figcaption>';
        echo '<svg viewBox="' . \esc_attr('0 0 ' . $w . ' ' . $h) . '" role="img" aria-label="' . \esc_attr__('Security events per hour', 'kitgenix-captcha-for-cloudflare-turnstile') . '" preserveAspectRatio="none">';
        foreach ([ 0, 0.5, 1 ] as $f) {
            $y = 8 + $plot_h - $plot_h * $f;
            echo '<line x1="' . \esc_attr((string) $pad_l) . '" x2="' . \esc_attr((string) $w) . '" y1="' . \esc_attr((string) round($y, 1)) . '" y2="' . \esc_attr((string) round($y, 1)) . '" class="kitgenix-cf-grid-line" />';
            echo '<text x="' . \esc_attr((string) ($pad_l - 6)) . '" y="' . \esc_attr((string) round($y + 4, 1)) . '" text-anchor="end" class="kitgenix-cf-axis">' . \esc_html(number_format_i18n((int) round($top * $f))) . '</text>';
        }
        foreach ($series as $i => $pt) {
            $bh = $pt['count'] > 0 ? max(2.0, $plot_h * $pt['count'] / $top) : 0;
            $x  = $pad_l + $i * $slot + 1;
            $y  = 8 + $plot_h - $bh;
            $label = \wp_date($range === '7d' ? 'D j M, H:00' : 'H:00', (int) $pt['t']) . ' — ' . number_format_i18n((int) $pt['count']);
            echo '<g class="kitgenix-cf-bar"><rect class="kitgenix-cf-hit" x="' . \esc_attr((string) round($pad_l + $i * $slot, 2)) . '" y="8" width="' . \esc_attr((string) round($slot, 2)) . '" height="' . \esc_attr((string) $plot_h) . '"><title>' . \esc_html($label) . '</title></rect>';
            if ($bh > 0) {
                echo '<rect class="kitgenix-cf-mark" x="' . \esc_attr((string) round($x, 2)) . '" y="' . \esc_attr((string) round($y, 2)) . '" width="' . \esc_attr((string) round($bar_w, 2)) . '" height="' . \esc_attr((string) round($bh, 2)) . '" rx="' . ($bar_w >= 8 ? '2' : '0') . '"><title>' . \esc_html($label) . '</title></rect>';
            }
            echo '</g>';
        }
        // x-axis labels: first, middle, last
        foreach ([ 0, intdiv($n - 1, 2), $n - 1 ] as $i) {
            $x = $pad_l + $i * $slot + $slot / 2;
            echo '<text x="' . \esc_attr((string) round($x, 1)) . '" y="' . \esc_attr((string) ($h - 6)) . '" text-anchor="middle" class="kitgenix-cf-axis">' . \esc_html(\wp_date($range === '7d' ? 'j M' : 'H:00', (int) $series[$i]['t'])) . '</text>';
        }
        echo '</svg></figure>';
    }

    /**
     * @param array<int,array{label:string,count:int}> $rows
     */
    private static function render_top_table(string $title, array $rows): void {
        echo '<div class="kitgenix-cf-top"><h3>' . \esc_html($title) . '</h3>';
        if (!$rows) {
            echo '<p class="description">—</p></div>';
            return;
        }
        $max = max(1, max(array_column($rows, 'count')));
        echo '<table class="widefat"><tbody>';
        foreach ($rows as $r) {
            $pct = (int) round(100 * $r['count'] / $max);
            echo '<tr><td><span class="kitgenix-cf-top-label">' . \esc_html((string) $r['label']) . '</span><span class="kitgenix-cf-meter" style="--kitgenix-meter:' . (int) $pct . '%"></span></td><td class="num">' . \esc_html(number_format_i18n((int) $r['count'])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    /* ---------------- Adaptive risk ---------------- */

    private static function render_risk(): void {
        $s = Security_Settings::all();
        self::card_open('section-risk', 'risk', \__('Adaptive Risk-Based Challenges', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Instead of the same challenge for everyone, score each visitor from signals this plugin already sees – failed checks from the IP or its network, honeypot trips, country, how fast the form was submitted, submission velocity and request hygiene – then render Turnstile invisibly for low risk, skip it for trusted returning visitors, and step up to a visible (or stricter) challenge only when risk is high. Every outcome feeds back into the score.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        self::form_open('save_risk');
        echo '<div class="kitgenix-settings-group">';
        self::row('kgx_risk_enabled', \__('Enable Adaptive Risk', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Works with full-page caching: the browser asks an uncached endpoint which challenge to show.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('risk_enabled', $s['risk_enabled']);
        });
        self::row('kgx_risk_invisible_low', \__('Invisible for Low Risk', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Low-risk visitors get the widget in "interaction-only" mode – nothing is shown unless Cloudflare needs the visitor to interact.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('risk_invisible_low', $s['risk_invisible_low']);
        });
        self::row('kgx_risk_low_threshold', \__('Low-Risk Threshold', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Scores below this (0–100) count as low risk.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::number('risk_low_threshold', $s['risk_low_threshold'], 0, 100);
        });
        self::row('kgx_risk_high_threshold', \__('High-Risk Threshold', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Scores at or above this get the step-up challenge.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::number('risk_high_threshold', $s['risk_high_threshold'], 1, 100);
        });
        self::row('kgx_risk_trust_enabled', \__('Skip for Trusted Returning Visitors', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('After a visitor passes several challenges, a signed cookie (tied to their network and browser) lets them submit non-sensitive forms without a widget while their score stays low. Login, registration, password and membership forms are always challenged.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('risk_trust_enabled', $s['risk_trust_enabled']);
        });
        self::row('kgx_risk_trust_passes', \__('Passes Before Trusted', 'kitgenix-captcha-for-cloudflare-turnstile'), '', static function () use ($s) {
            self::number('risk_trust_passes', $s['risk_trust_passes'], 1, 50);
        });
        self::row('kgx_risk_trust_days', \__('Trust Lasts (days)', 'kitgenix-captcha-for-cloudflare-turnstile'), '', static function () use ($s) {
            self::number('risk_trust_days', $s['risk_trust_days'], 1, 365);
        });
        self::row('kgx_risk_min_submit_seconds', \__('Minimum Time to Submit (seconds)', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Forms submitted faster than this after the page loaded add to the score. 0 turns the signal off.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::number('risk_min_submit_seconds', $s['risk_min_submit_seconds'], 0, 60);
        });
        self::row('kgx_risk_high_risk_countries', \__('High-Risk Countries', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Two-letter country codes (e.g. RU, CN) that add to the score. Needs Cloudflare\'s CF-IPCountry header and "Trust proxy headers" switched on under Security. Tor exits (T1) always add to it.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::text('risk_high_risk_countries', $s['risk_high_risk_countries'], 'text', 'RU, CN');
        });
        self::row('kgx_risk_trusted_countries', \__('Trusted Countries', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Country codes where most of your real visitors are; they lower the score slightly.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::text('risk_trusted_countries', $s['risk_trusted_countries'], 'text', 'GB, IE');
        });
        self::row('kgx_risk_stepup_site_key', \__('Step-Up Site Key (optional)', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('A second Turnstile widget (for example one set to "Managed" while your main one is "Invisible") used only for high-risk visitors. Leave empty to step up with your normal key shown as always-visible.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::text('risk_stepup_site_key', $s['risk_stepup_site_key']);
        });
        self::row('kgx_risk_stepup_secret_key', \__('Step-Up Secret Key', 'kitgenix-captcha-for-cloudflare-turnstile'), (string) $s['risk_stepup_secret_key'] !== '' ? \__('Saved. Leave blank to keep it.', 'kitgenix-captcha-for-cloudflare-turnstile') : '', static function () {
            self::text('risk_stepup_secret_key', '', 'password');
        });
        self::row('kgx_risk_block_enabled', \__('Hard-Block Very High Risk', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Reject submissions outright (before Turnstile) when the score reaches the block threshold. Off by default – step-up is usually enough.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('risk_block_enabled', $s['risk_block_enabled']);
        });
        self::row('kgx_risk_block_threshold', \__('Block Threshold', 'kitgenix-captcha-for-cloudflare-turnstile'), '', static function () use ($s) {
            self::number('risk_block_threshold', $s['risk_block_threshold'], 50, 100);
        });
        echo '</div>';
        self::submit(\__('Save Adaptive Risk', 'kitgenix-captcha-for-cloudflare-turnstile'));
        echo '</form>';
        self::card_close();

        // Self-test
        $a = Risk_Engine::assess();
        self::card_open('section-risk-test', 'risk', \__('Your Current Risk Score', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('How the engine sees your own browser right now – useful for checking the signals work behind your proxy/CDN.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        /* translators: 1: score, 2: level */
        echo '<p><strong>' . \esc_html(sprintf(\__('Score %1$d / 100 (%2$s)', 'kitgenix-captcha-for-cloudflare-turnstile'), $a['score'], $a['level'])) . '</strong>';
        echo ' · ' . \esc_html__('IP', 'kitgenix-captcha-for-cloudflare-turnstile') . ' <code>' . \esc_html($a['ip']) . '</code>';
        echo ' · ' . \esc_html__('Country', 'kitgenix-captcha-for-cloudflare-turnstile') . ' <code>' . \esc_html($a['country'] !== '' ? $a['country'] : '—') . '</code>';
        echo ' · ' . \esc_html__('ASN', 'kitgenix-captcha-for-cloudflare-turnstile') . ' <code>' . \esc_html($a['asn'] ? 'AS' . $a['asn'] : '—') . '</code></p>';
        if ($a['signals']) {
            echo '<ul class="kitgenix-risk-signals">';
            foreach ($a['signals'] as $k => $v) {
                echo '<li><code>' . \esc_html((string) $k) . '</code> ' . \esc_html(($v > 0 ? '+' : '') . (int) $v) . '</li>';
            }
            echo '</ul>';
        } else {
            echo '<p class="description">' . \esc_html__('No risk signals.', 'kitgenix-captcha-for-cloudflare-turnstile') . '</p>';
        }
        if ($a['country'] === '') {
            echo '<p class="description">' . \esc_html__('No country detected: either the site isn\'t behind Cloudflare, or "Trust proxy headers" (Security tab) isn\'t on with Cloudflare\'s IP ranges as trusted proxies.', 'kitgenix-captcha-for-cloudflare-turnstile') . '</p>';
        }
        self::form_open('risk_forget_me');
        self::submit(\__('Reset counters for my IP', 'kitgenix-captcha-for-cloudflare-turnstile'), 'secondary');
        echo '</form>';
        self::card_close();
    }

    /* ---------------- Spam ---------------- */

    private static function render_spam(): void {
        $s = Security_Settings::all();
        self::card_open('section-spam', 'spam', \__('Content Spam Filter', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Turnstile proves a submission didn\'t come from a script; it can\'t tell whether a human typed spam. This layer scores the content of forms and comments after Turnstile passes. Nothing is sent to an external service.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        self::form_open('save_spam');
        echo '<div class="kitgenix-settings-group">';
        self::row('kgx_spam_mode', \__('Mode', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Start with "Log only" to see what would be caught in the Log tab, then switch to "Block".', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::select('spam_mode', $s['spam_mode'], [ 'off' => \__('Off', 'kitgenix-captcha-for-cloudflare-turnstile'), 'log' => \__('Log only', 'kitgenix-captcha-for-cloudflare-turnstile'), 'block' => \__('Block', 'kitgenix-captcha-for-cloudflare-turnstile') ]);
        });
        self::row('kgx_spam_comment_action', \__('Spam Comments', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('What happens to comments and product reviews flagged as spam in Block mode.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::select('spam_comment_action', $s['spam_comment_action'], [ 'spam' => \__('Send to the Spam folder', 'kitgenix-captcha-for-cloudflare-turnstile'), 'hold' => \__('Hold for moderation', 'kitgenix-captcha-for-cloudflare-turnstile'), 'reject' => \__('Reject with an error', 'kitgenix-captcha-for-cloudflare-turnstile') ]);
        });
        $count = count(Spam_Guard::disposable_domains());
        /* translators: %d: number of domains */
        self::row('kgx_spam_disposable', \__('Block Disposable Email Addresses', 'kitgenix-captcha-for-cloudflare-turnstile'), sprintf(\__('Checks email fields against %d known throwaway-inbox domains (plus your own list below).', 'kitgenix-captcha-for-cloudflare-turnstile'), $count), static function () use ($s) {
            self::toggle('spam_disposable', $s['spam_disposable']);
        });
        self::row('kgx_spam_custom_disposable', \__('Extra Disposable Domains', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('One domain per line.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::textarea('spam_custom_disposable', $s['spam_custom_disposable'], 3, 'example-throwaway.com');
        }, true);
        self::row('kgx_spam_allowed_domains', \__('Never Treat as Disposable', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('One domain per line – overrides the lists above.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::textarea('spam_allowed_domains', $s['spam_allowed_domains'], 2);
        }, true);
        self::row('kgx_spam_max_links', \__('Maximum Links', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Submissions with more links than this are spam. 0 turns the check off.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::number('spam_max_links', $s['spam_max_links'], 0, 100);
        });
        self::row('kgx_spam_keywords', \__('Spam Keywords', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('One word or phrase per line, case-insensitive. Single words match whole words only.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::textarea('spam_keywords', $s['spam_keywords'], 4, "casino\nseo services");
        }, true);
        self::row('kgx_spam_use_wp_disallowed', \__('Also Use "Disallowed Comment Keys"', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Include the list from Settings → Discussion.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('spam_use_wp_disallowed', $s['spam_use_wp_disallowed']);
        });
        self::row('kgx_spam_velocity_max', \__('Submissions Allowed per Visitor', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Across all protected forms. 0 turns the check off.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::number('spam_velocity_max', $s['spam_velocity_max'], 0, 1000);
        });
        self::row('kgx_spam_velocity_minutes', \__('…Within (minutes)', 'kitgenix-captcha-for-cloudflare-turnstile'), '', static function () use ($s) {
            self::number('spam_velocity_minutes', $s['spam_velocity_minutes'], 1, 1440);
        });
        self::row('kgx_spam_blocklist', \__('Blocklist', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('One per line: IP addresses, CIDR ranges, full email addresses or @domain.com. A fleet hub can push this list to every connected site.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::textarea('spam_blocklist', $s['spam_blocklist'], 6, "203.0.113.7\n198.51.100.0/24\nspammer@example.com\n@spam-domain.example");
        }, true);
        echo '</div>';
        self::submit(\__('Save Content Spam', 'kitgenix-captcha-for-cloudflare-turnstile'));
        echo '</form>';
        self::card_close();
    }

    /* ---------------- Two-factor & passwords ---------------- */

    private static function render_account(): void {
        $s = Security_Settings::all();
        self::card_open('section-two-factor', 'account', \__('Two-Factor Authentication & Passkeys', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Authenticator-app codes (TOTP) and passkeys / security keys for wp-login, with backup codes, per-role enforcement and a grace period. Users set it up from their Profile page.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        self::form_open('save_twofactor');
        echo '<div class="kitgenix-settings-group">';
        self::row('kgx_tfa_enabled', \__('Enable Two-Factor', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Turns on the Profile setup screen and the second sign-in step for users who have set it up.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('tfa_enabled', $s['tfa_enabled']);
        });
        self::row('kgx_tfa_totp', \__('Authenticator Apps (TOTP)', 'kitgenix-captcha-for-cloudflare-turnstile'), '', static function () use ($s) {
            self::toggle('tfa_totp', $s['tfa_totp']);
        });
        self::row('kgx_tfa_passkeys', \__('Passkeys & Security Keys', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('WebAuthn – Touch ID / Face ID / Windows Hello, phones, YubiKeys. Needs HTTPS.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('tfa_passkeys', $s['tfa_passkeys']);
        });
        self::row('kgx_tfa_passkey_login', \__('Passwordless "Sign in with a passkey"', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Adds a button to wp-login.php. A passkey sign-in with user verification counts as both factors.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('tfa_passkey_login', $s['tfa_passkey_login']);
        });
        self::row('', \__('Required for Roles', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Users with these roles must set up two-factor. After the grace period they are sent to their profile until they do.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            $roles = function_exists('wp_roles') ? \wp_roles()->get_names() : [];
            echo '<input type="hidden" name="kgx[tfa_required_roles][]" value="" />';
            foreach ($roles as $key => $name) {
                echo '<label style="display:inline-block;margin:0 14px 6px 0"><input type="checkbox" name="kgx[tfa_required_roles][]" value="' . \esc_attr($key) . '"' . \checked(in_array($key, (array) $s['tfa_required_roles'], true), true, false) . ' /> ' . \esc_html(\translate_user_role($name)) . '</label>';
            }
        });
        self::row('kgx_tfa_grace_days', \__('Grace Period (days)', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('0 = enforce immediately.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::number('tfa_grace_days', $s['tfa_grace_days'], 0, 90);
        });
        self::row('kgx_tfa_remember_days', \__('"Remember This Device" (days)', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Let users skip the second step on a trusted browser for this many days. 0 = always ask.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::number('tfa_remember_days', $s['tfa_remember_days'], 0, 90);
        });
        self::row('kgx_tfa_block_xmlrpc', \__('Block XML-RPC Password Logins for 2FA Users', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('XML-RPC can\'t ask for a second factor. Application Passwords keep working.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('tfa_block_xmlrpc', $s['tfa_block_xmlrpc']);
        });
        echo '</div>';
        self::submit(\__('Save Two-Factor', 'kitgenix-captcha-for-cloudflare-turnstile'));
        echo '</form>';

        if (!empty($s['tfa_enabled'])) {
            $r = Two_Factor::report();
            echo '<h3>' . \esc_html__('Adoption', 'kitgenix-captcha-for-cloudflare-turnstile') . '</h3>';
            /* translators: 1: enrolled users, 2: required users */
            echo '<p>' . \esc_html(sprintf(\__('%1$d of %2$d users in required roles have set up two-factor.', 'kitgenix-captcha-for-cloudflare-turnstile'), $r['enrolled'], $r['required'])) . '</p>';
            if ($r['missing_users']) {
                echo '<table class="widefat striped"><thead><tr><th>' . \esc_html__('User', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('Grace period left', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th></tr></thead><tbody>';
                foreach ($r['missing_users'] as $u) {
                    /* translators: %d: days */
                    echo '<tr><td><a href="' . \esc_url(\get_edit_user_link($u['id'])) . '">' . \esc_html($u['login']) . '</a></td><td>' . \esc_html($u['days_left'] > 0 ? sprintf(\_n('%d day', '%d days', $u['days_left'], 'kitgenix-captcha-for-cloudflare-turnstile'), $u['days_left']) : \__('Expired – locked to profile', 'kitgenix-captcha-for-cloudflare-turnstile')) . '</td></tr>';
                }
                echo '</tbody></table>';
            }
        }
        self::card_close();

        // Breached passwords
        self::card_open('section-breached-passwords', 'account', \__('Breached Password Protection', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Checks passwords against Have I Been Pwned\'s list of over a billion passwords from real data breaches – at sign-in and whenever a password is changed. Uses k-anonymity: only the first 5 characters of the password\'s SHA-1 hash ever leave your server, never the password.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        self::form_open('save_password');
        echo '<div class="kitgenix-settings-group">';
        self::row('kgx_pwned_mode', \__('Mode', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('"Warn" lets the user in and asks them to change it. "Require reset" refuses the sign-in and emails a reset link. Either way, breached passwords can\'t be chosen as new passwords.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::select('pwned_mode', $s['pwned_mode'], [ 'off' => \__('Off', 'kitgenix-captcha-for-cloudflare-turnstile'), 'notify' => \__('Warn', 'kitgenix-captcha-for-cloudflare-turnstile'), 'require' => \__('Require reset', 'kitgenix-captcha-for-cloudflare-turnstile') ]);
        });
        self::row('kgx_pwned_check_on_change', \__('Check New Passwords', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Profile screen, password reset, WooCommerce account details and registration.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('pwned_check_on_change', $s['pwned_check_on_change']);
        });
        self::row('kgx_pwned_min_count', \__('Minimum Breach Count', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Treat a password as breached once it appears this many times. 1 is safest.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::number('pwned_min_count', $s['pwned_min_count'], 1, 1000);
        });
        echo '</div>';
        self::submit(\__('Save Breached Passwords', 'kitgenix-captcha-for-cloudflare-turnstile'));
        echo '</form>';

        $rep = Breached_Passwords::report();
        echo '<h3>' . \esc_html__('Compromised passwords right now', 'kitgenix-captcha-for-cloudflare-turnstile') . '</h3>';
        /* translators: 1: flagged users, 2: checked users, 3: total users */
        echo '<p>' . \esc_html(sprintf(\__('%1$d flagged · %2$d of %3$d users checked so far (each user is checked the next time they sign in or change their password).', 'kitgenix-captcha-for-cloudflare-turnstile'), $rep['flagged'], $rep['checked'], $rep['total'])) . '</p>';
        if ($rep['flagged_users']) {
            echo '<table class="widefat striped"><thead><tr><th>' . \esc_html__('User', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('Role', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('Flagged', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th></th></tr></thead><tbody>';
            foreach ($rep['flagged_users'] as $u) {
                echo '<tr><td><a href="' . \esc_url(\get_edit_user_link($u['id'])) . '">' . \esc_html($u['login']) . '</a></td><td>' . \esc_html(implode(', ', $u['roles'])) . '</td><td>' . \esc_html(self::date_label($u['since'])) . '</td><td>';
                if ($u['id'] !== \get_current_user_id()) {
                    self::form_open('pwned_force_reset');
                    echo '<input type="hidden" name="kgx[user_id]" value="' . (int) $u['id'] . '" /><button type="submit" class="button button-small" data-kitgenix-confirm>' . \esc_html__('Force password reset', 'kitgenix-captcha-for-cloudflare-turnstile') . '</button></form>';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }
        self::card_close();
    }

    /* ---------------- Fleet ---------------- */

    private static function render_fleet(): void {
        $s   = Security_Settings::all();
        $hub = Fleet::hub();

        self::card_open('section-fleet-member', 'fleet', \__('This Site in a Fleet', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Let an agency or host manage this site\'s Turnstile settings from their own "hub" site. Pairing uses a one-time code; after that every request is signed and time-limited.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        self::form_open('save_fleet');
        echo '<div class="kitgenix-settings-group">';
        self::row('kgx_fleet_child_enabled', \__('Allow a Fleet Hub to Manage This Site', 'kitgenix-captcha-for-cloudflare-turnstile'), '', static function () use ($s) {
            self::toggle('fleet_child_enabled', $s['fleet_child_enabled']);
        });
        self::row('kgx_fleet_allow_keys', \__('Accept Site Key & Secret Key from the Hub', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Turn off to keep this site\'s own Turnstile keys whatever the hub pushes.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () use ($s) {
            self::toggle('fleet_allow_keys', $s['fleet_allow_keys']);
        });
        echo '</div>';
        self::submit(\__('Save', 'kitgenix-captcha-for-cloudflare-turnstile'));
        echo '</form>';

        if ($hub) {
            /* translators: 1: hub name, 2: hub URL, 3: date */
            echo '<p><strong>' . \esc_html(sprintf(\__('Managed by %1$s (%2$s) since %3$s.', 'kitgenix-captcha-for-cloudflare-turnstile'), (string) $hub['name'], (string) $hub['url'], self::date_label((int) $hub['paired_at']))) . '</strong></p>';
            $last = Fleet::state()['last_applied'] ?? null;
            if (is_array($last)) {
                /* translators: 1: date, 2: list of groups */
                echo '<p class="description">' . \esc_html(sprintf(\__('Last update from the hub: %1$s (%2$s).', 'kitgenix-captcha-for-cloudflare-turnstile'), self::date_label((int) $last['time']), implode(', ', (array) $last['groups']))) . '</p>';
            }
            self::form_open('fleet_leave');
            echo '<button type="submit" class="button button-link-delete" data-kitgenix-confirm>' . \esc_html__('Disconnect from hub', 'kitgenix-captcha-for-cloudflare-turnstile') . '</button></form>';
        } elseif (!empty($s['fleet_child_enabled'])) {
            $code = \get_transient('kitgenix_turnstile_fleet_code_plain_' . \get_current_user_id());
            if (is_string($code) && $code !== '') {
                echo '<p>' . \esc_html__('Pairing code (valid for 10 minutes, single use):', 'kitgenix-captcha-for-cloudflare-turnstile') . '</p>';
                echo '<p class="kitgenix-fleet-code"><code>' . \esc_html(substr($code, 0, 4) . '-' . substr($code, 4)) . '</code></p>';
                /* translators: %s: this site's URL */
                echo '<p class="description">' . \esc_html(sprintf(\__('On the hub site, open Agency & Fleet → Add a site and enter %s with this code.', 'kitgenix-captcha-for-cloudflare-turnstile'), \home_url('/'))) . '</p>';
            }
            self::form_open('fleet_code');
            self::submit(\__('Generate pairing code', 'kitgenix-captcha-for-cloudflare-turnstile'), 'secondary');
            echo '</form>';
        }
        self::card_close();

        // Hub
        $targets = Fleet::targets();
        self::card_open('section-fleet-hub', 'fleet', \__('Managed Sites', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('Push this site\'s settings to other sites. Pair any site running this plugin (2.3.0+), and on Multisite every site in the network is listed automatically.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        self::form_open('fleet_add');
        echo '<div class="kitgenix-settings-group">';
        self::row('kgx_url', \__('Add a Site', 'kitgenix-captcha-for-cloudflare-turnstile'), \__('The site\'s URL and the pairing code shown on it. HTTPS is required.', 'kitgenix-captcha-for-cloudflare-turnstile'), static function () {
            self::text('url', '', 'url', 'https://client-site.example');
            echo ' ';
            echo '<input type="text" class="regular-text" style="max-width:12em" name="kgx[code]" placeholder="ABCD-EFGH" autocomplete="off" aria-label="' . \esc_attr__('Pairing code', 'kitgenix-captcha-for-cloudflare-turnstile') . '" /> ';
            self::submit(\__('Pair', 'kitgenix-captcha-for-cloudflare-turnstile'), 'secondary');
        });
        echo '</div></form>';

        if (!$targets) {
            echo '<p class="description">' . \esc_html__('No sites yet.', 'kitgenix-captcha-for-cloudflare-turnstile') . '</p>';
            self::card_close();
            return;
        }

        echo '<div class="kitgenix-table-scroll"><table class="widefat striped kitgenix-fleet-table"><thead><tr><td class="check-column"></td><th>' . \esc_html__('Site', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('Status', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th>' . \esc_html__('Last push', 'kitgenix-captcha-for-cloudflare-turnstile') . '</th><th></th></tr></thead><tbody>';
        $labels = Fleet::group_labels();
        foreach ($targets as $id => $t) {
            $st = (array) ($t['last_status'] ?? []);
            echo '<tr><th scope="row" class="check-column"><input type="checkbox" form="kgx-fleet-push" name="kgx[targets][]" value="' . \esc_attr((string) $id) . '" aria-label="' . \esc_attr((string) $t['name']) . '" /></th>';
            echo '<td><strong>' . \esc_html((string) $t['name']) . '</strong><br /><a href="' . \esc_url((string) $t['url']) . '" target="_blank" rel="noopener noreferrer">' . \esc_html((string) $t['url']) . '</a>';
            echo '<br /><span class="description">' . \esc_html(($t['type'] ?? '') === 'network' ? \__('Network site', 'kitgenix-captcha-for-cloudflare-turnstile') : \__('Paired site', 'kitgenix-captcha-for-cloudflare-turnstile')) . '</span></td><td>';
            if (($t['type'] ?? '') === 'network') {
                echo '—';
            } elseif ($st) {
                $bits = [];
                $bits[] = !empty($st['keys']) ? \__('keys set', 'kitgenix-captcha-for-cloudflare-turnstile') : \__('no keys', 'kitgenix-captcha-for-cloudflare-turnstile');
                $bits[] = 'v' . (string) ($st['version'] ?? '?');
                if (!empty($st['twofactor'])) {
                    $bits[] = \__('2FA on', 'kitgenix-captcha-for-cloudflare-turnstile');
                }
                if (!empty($st['risk'])) {
                    $bits[] = \__('adaptive risk', 'kitgenix-captcha-for-cloudflare-turnstile');
                }
                if (($st['spam'] ?? 'off') !== 'off') {
                    /* translators: %s: spam mode */
                    $bits[] = sprintf(\__('spam: %s', 'kitgenix-captcha-for-cloudflare-turnstile'), (string) $st['spam']);
                }
                echo \esc_html(implode(' · ', $bits));
                /* translators: %s: date */
                echo '<br /><span class="description">' . \esc_html(sprintf(\__('seen %s', 'kitgenix-captcha-for-cloudflare-turnstile'), self::date_label((int) ($t['last_seen'] ?? 0)))) . '</span>';
                if (!empty($t['last_error'])) {
                    echo '<br /><span style="color:var(--kitgenix-danger,#b32d2e)">' . \esc_html((string) $t['last_error']) . '</span>';
                }
            }
            echo '</td><td>' . \esc_html(self::date_label((int) (Fleet::sites()[$id]['last_push'] ?? 0))) . '</td><td>';
            // Per-site overrides
            $o = (array) ($t['overrides'] ?? []);
            echo '<details><summary>' . \esc_html__('Overrides', 'kitgenix-captcha-for-cloudflare-turnstile') . '</summary>';
            self::form_open('fleet_overrides');
            echo '<input type="hidden" name="kgx[id]" value="' . \esc_attr((string) $id) . '" />';
            echo '<p><label>' . \esc_html__('Site Key for this site', 'kitgenix-captcha-for-cloudflare-turnstile') . '<br /><input type="text" class="regular-text" name="kgx[site_key]" value="' . \esc_attr((string) ($o['site_key'] ?? '')) . '" /></label></p>';
            echo '<p><label>' . \esc_html__('Secret Key for this site', 'kitgenix-captcha-for-cloudflare-turnstile') . '<br /><input type="password" class="regular-text" name="kgx[secret_key]" value="" placeholder="' . \esc_attr(!empty($o['secret_key']) ? \__('saved – leave blank to keep', 'kitgenix-captcha-for-cloudflare-turnstile') : '') . '" autocomplete="off" /></label></p>';
            echo '<p class="description">' . \esc_html__('Leave both empty to push this hub\'s own keys.', 'kitgenix-captcha-for-cloudflare-turnstile') . '</p>';
            echo '<fieldset><legend>' . \esc_html__('Never push these groups to this site:', 'kitgenix-captcha-for-cloudflare-turnstile') . '</legend>';
            foreach ($labels as $g => $label) {
                echo '<label style="display:block"><input type="checkbox" name="kgx[exclude_groups][]" value="' . \esc_attr($g) . '"' . \checked(in_array($g, (array) ($o['exclude_groups'] ?? []), true), true, false) . ' /> ' . \esc_html($label) . '</label>';
            }
            echo '</fieldset><p>';
            self::submit(\__('Save overrides', 'kitgenix-captcha-for-cloudflare-turnstile'), 'secondary small');
            echo '</p></form></details>';
            if (($t['type'] ?? '') !== 'network') {
                self::form_open('fleet_remove');
                echo '<input type="hidden" name="kgx[id]" value="' . \esc_attr((string) $id) . '" /><button type="submit" class="button-link button-link-delete" data-kitgenix-confirm>' . \esc_html__('Remove', 'kitgenix-captcha-for-cloudflare-turnstile') . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';

        self::form_open('fleet_push', 'kgx-fleet-push');
        echo '<fieldset class="kitgenix-fleet-groups"><legend><strong>' . \esc_html__('Push these settings groups to the ticked sites:', 'kitgenix-captcha-for-cloudflare-turnstile') . '</strong></legend>';
        foreach ($labels as $g => $label) {
            echo '<label style="display:inline-block;margin:6px 16px 0 0"><input type="checkbox" name="kgx[groups][]" value="' . \esc_attr($g) . '" /> ' . \esc_html($label) . '</label>';
        }
        echo '</fieldset><p>';
        self::submit(\__('Push to selected sites', 'kitgenix-captcha-for-cloudflare-turnstile'));
        echo '</p></form>';
        self::form_open('fleet_refresh');
        self::submit(\__('Refresh status', 'kitgenix-captcha-for-cloudflare-turnstile'), 'secondary');
        echo '</form>';
        self::card_close();
    }
}
