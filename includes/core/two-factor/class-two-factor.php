<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core\TwoFactor;

use KitgenixCaptchaForCloudflareTurnstile\Core\Security_Settings;

defined('ABSPATH') || exit;

/**
 * Two-factor authentication and passkeys for wp-login (roadmap §5).
 *
 *  – TOTP authenticator apps (QR code generated locally)
 *  – WebAuthn passkeys / security keys, as a second factor and (optionally) for
 *    passwordless "Sign in with a passkey"
 *  – 10 single-use backup codes
 *  – per-role enforcement with a grace period, after which required users are
 *    sent to their profile to enrol before they can use wp-admin
 *  – XML-RPC password logins refused for 2FA users (Application Passwords still work)
 *  – optional "remember this device" for N days
 *
 * Login flow: after the password is accepted, the session WordPress just
 * created is destroyed and the user is shown a second step at
 * wp-login.php?action=kitgenix_2fa, keyed to a single-use, 10-minute login
 * token (stored hashed). Five wrong codes invalidate the token and count as
 * failed logins for Login Lockout.
 */
class Two_Factor {

    public const META_TOTP        = 'kitgenix_ts_2fa_totp';
    public const META_TOTP_PEND   = 'kitgenix_ts_2fa_totp_pending';
    public const META_TOTP_LAST   = 'kitgenix_ts_2fa_totp_last';
    public const META_BACKUP      = 'kitgenix_ts_2fa_backup';
    public const META_PASSKEYS    = 'kitgenix_ts_2fa_passkeys';
    public const META_HANDLE      = 'kitgenix_ts_2fa_handle';
    public const META_CHALLENGE   = 'kitgenix_ts_2fa_challenge';
    public const META_LOGIN       = 'kitgenix_ts_2fa_login';
    public const META_GRACE       = 'kitgenix_ts_2fa_grace_start';
    public const DEVICE_COOKIE    = 'kitgenix_ts_2fa_device';
    public const PENDING_COOKIE   = 'kitgenix_ts_2fa_pending';
    private const MAX_ATTEMPTS    = 5;
    private const LOGIN_TTL       = 600;

    /** @var string[] Session tokens issued during this request's password login. */
    private static $issued_tokens = [];

    /** @var bool Set when a passkey sign-in already satisfied both factors. */
    private static $strong_login = false;

    public static function enabled(): bool {
        return !empty(Security_Settings::get('tfa_enabled'));
    }

    public static function totp_allowed(): bool {
        return !empty(Security_Settings::get('tfa_totp'));
    }

    public static function passkeys_allowed(): bool {
        return !empty(Security_Settings::get('tfa_passkeys'));
    }

    public static function init(): void {
        if (!self::enabled()) {
            return;
        }
        \add_action('set_logged_in_cookie', [ __CLASS__, 'capture_session_token' ], 10, 6);
        \add_action('wp_login', [ __CLASS__, 'maybe_interrupt_login' ], PHP_INT_MAX, 2);
        \add_action('login_form_kitgenix_2fa', [ __CLASS__, 'handle_second_step' ]);
        \add_action('login_form_kitgenix_passkey', [ __CLASS__, 'handle_passkey_login' ]);
        \add_filter('authenticate', [ __CLASS__, 'block_xmlrpc_for_2fa_users' ], 99990, 3);
        \add_filter('wp_login_errors', [ __CLASS__, 'login_errors' ]);

        if (self::passkeys_allowed() && !empty(Security_Settings::get('tfa_passkey_login'))) {
            \add_action('login_form', [ __CLASS__, 'render_passkey_login_button' ]);
            \add_action('login_enqueue_scripts', [ __CLASS__, 'enqueue_login_assets' ]);
        }
        \add_action('wp_ajax_nopriv_kitgenix_ts_passkey_login_options', [ __CLASS__, 'ajax_passkey_login_options' ]);
        \add_action('wp_ajax_kitgenix_ts_passkey_login_options', [ __CLASS__, 'ajax_passkey_login_options' ]);

        // Profile screen
        \add_action('show_user_profile', [ __CLASS__, 'render_profile_section' ]);
        \add_action('edit_user_profile', [ __CLASS__, 'render_profile_section' ]);
        \add_action('admin_enqueue_scripts', [ __CLASS__, 'enqueue_profile_assets' ]);
        foreach ([ 'totp_setup', 'totp_enable', 'totp_disable', 'backup_generate', 'passkey_options', 'passkey_register', 'passkey_delete', 'reset_user' ] as $a) {
            \add_action('wp_ajax_kitgenix_ts_2fa_' . $a, [ __CLASS__, 'ajax_' . $a ]);
        }

        // Enforcement
        \add_action('admin_init', [ __CLASS__, 'enforce_enrollment' ], 1);
        \add_action('admin_notices', [ __CLASS__, 'enrollment_notice' ]);
        \add_filter('manage_users_columns', [ __CLASS__, 'users_column' ]);
        \add_filter('manage_users_custom_column', [ __CLASS__, 'users_column_value' ], 10, 3);
    }

    /* =========================================================
     * State helpers
     * ======================================================= */

    public static function has_totp(int $user_id): bool {
        return self::totp_allowed() && (string) \get_user_meta($user_id, self::META_TOTP, true) !== '';
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public static function get_passkeys(int $user_id): array {
        $keys = \get_user_meta($user_id, self::META_PASSKEYS, true);
        return is_array($keys) ? $keys : [];
    }

    public static function has_passkeys(int $user_id): bool {
        return self::passkeys_allowed() && !empty(self::get_passkeys($user_id));
    }

    public static function is_configured(int $user_id): bool {
        return self::has_totp($user_id) || self::has_passkeys($user_id);
    }

    public static function backup_codes_left(int $user_id): int {
        $codes = \get_user_meta($user_id, self::META_BACKUP, true);
        return is_array($codes) ? count($codes) : 0;
    }

    public static function is_required(\WP_User $user): bool {
        $roles    = (array) Security_Settings::get('tfa_required_roles', []);
        $required = (bool) array_intersect($roles, (array) $user->roles);
        return (bool) \apply_filters('kitgenix_turnstile_2fa_required', $required, $user);
    }

    private static function totp_secret(int $user_id): string {
        return Totp::base32_decode(Security_Settings::decrypt((string) \get_user_meta($user_id, self::META_TOTP, true)));
    }

    public static function user_handle(int $user_id): string {
        $h = (string) \get_user_meta($user_id, self::META_HANDLE, true);
        if ($h === '') {
            $h = Webauthn::b64url_encode(random_bytes(32));
            \update_user_meta($user_id, self::META_HANDLE, $h);
        }
        return $h;
    }

    public static function rp_id(): string {
        $host = strtolower((string) \wp_parse_url(\site_url(), PHP_URL_HOST));
        return (string) \apply_filters('kitgenix_turnstile_webauthn_rp_id', $host);
    }

    /**
     * @return string[]
     */
    public static function origins(): array {
        $rp  = self::rp_id();
        $out = [];
        foreach ([ \site_url(), \home_url(), \admin_url() ] as $url) {
            $p = \wp_parse_url($url);
            if (empty($p['host']) || empty($p['scheme'])) {
                continue;
            }
            $host = strtolower($p['host']);
            if ($host !== $rp && substr($host, -strlen('.' . $rp)) !== '.' . $rp) {
                continue;
            }
            $out[] = $p['scheme'] . '://' . $host . (isset($p['port']) ? ':' . $p['port'] : '');
        }
        return array_values(array_unique((array) \apply_filters('kitgenix_turnstile_webauthn_origins', $out)));
    }

    /* =========================================================
     * Backup codes
     * ======================================================= */

    private static function hash_backup(string $code): string {
        $norm = strtolower(preg_replace('/[^a-z0-9]/i', '', $code));
        return hash_hmac('sha256', $norm, \wp_salt('auth') . '|kitgenix-2fa-backup');
    }

    /**
     * @return string[] The plain codes, shown once.
     */
    public static function generate_backup_codes(int $user_id, int $count = 10): array {
        $plain  = [];
        $hashes = [];
        $alpha  = 'abcdefghjkmnpqrstuvwxyz23456789';
        for ($i = 0; $i < $count; $i++) {
            $c = '';
            for ($j = 0; $j < 10; $j++) {
                $c .= $alpha[random_int(0, strlen($alpha) - 1)];
            }
            $code     = substr($c, 0, 5) . '-' . substr($c, 5);
            $plain[]  = $code;
            $hashes[] = self::hash_backup($code);
        }
        \update_user_meta($user_id, self::META_BACKUP, $hashes);
        return $plain;
    }

    public static function use_backup_code(int $user_id, string $code): bool {
        $codes = \get_user_meta($user_id, self::META_BACKUP, true);
        if (!is_array($codes) || trim($code) === '') {
            return false;
        }
        $hash = self::hash_backup($code);
        foreach ($codes as $i => $stored) {
            if (hash_equals((string) $stored, $hash)) {
                unset($codes[$i]);
                \update_user_meta($user_id, self::META_BACKUP, array_values($codes));
                return true;
            }
        }
        return false;
    }

    /* =========================================================
     * Code verification (TOTP or backup)
     * ======================================================= */

    public static function verify_code(int $user_id, string $code): bool {
        $code = trim($code);
        if (self::has_totp($user_id) && preg_match('/^\d{3}\s?\d{3}$/', $code)) {
            $last = (int) \get_user_meta($user_id, self::META_TOTP_LAST, true);
            $step = Totp::verify(self::totp_secret($user_id), $code, $last);
            if ($step !== false) {
                \update_user_meta($user_id, self::META_TOTP_LAST, $step);
                return true;
            }
            return false;
        }
        return self::use_backup_code($user_id, $code);
    }

    /* =========================================================
     * Login interception
     * ======================================================= */

    /**
     * @param string $cookie
     * @param int    $expire
     * @param int    $expiration
     * @param int    $user_id
     * @param string $scheme
     * @param string $token
     */
    public static function capture_session_token($cookie, $expire, $expiration, $user_id, $scheme, $token = ''): void {
        if (is_string($token) && $token !== '') {
            self::$issued_tokens[] = $token;
        }
    }

    /**
     * @param string   $user_login
     * @param \WP_User $user
     */
    public static function maybe_interrupt_login($user_login, $user): void {
        if (!($user instanceof \WP_User) || self::$strong_login || !self::is_configured($user->ID)) {
            return;
        }
        if (self::device_remembered($user)) {
            return;
        }
        if (\wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            // Non-interactive contexts can't show a second step: refuse the session.
            self::destroy_new_sessions($user->ID);
            \wp_clear_auth_cookie();
            return;
        }

        self::destroy_new_sessions($user->ID);
        \wp_clear_auth_cookie();

        // phpcs:disable WordPress.Security.NonceVerification -- reading where wp-login.php was told to go next; validated by wp_validate_redirect.
        $redirect = isset($_REQUEST['redirect_to']) && is_string($_REQUEST['redirect_to']) ? \esc_url_raw(\wp_unslash($_REQUEST['redirect_to'])) : \admin_url();
        $remember = !empty($_REQUEST['rememberme']);
        // phpcs:enable

        $token = self::start_login_session($user->ID, $remember, $redirect);
        if (function_exists('login_header')) {
            self::render_second_step($user, $token, $redirect, '');
            exit;
        }
        // Signed in from somewhere other than wp-login.php (e.g. WooCommerce My
        // Account): hand over to wp-login.php's second step via a short-lived cookie
        // rather than putting the login token in a URL.
        self::set_pending_cookie($user->ID . '|' . $token, time() + self::LOGIN_TTL);
        \wp_safe_redirect(\add_query_arg('action', 'kitgenix_2fa', \wp_login_url()));
        exit;
    }

    private static function set_pending_cookie(string $value, int $expires): void {
        if (headers_sent()) {
            return;
        }
        setcookie(self::PENDING_COOKIE, $value, [
            'expires'  => $expires,
            'path'     => '/',
            'domain'   => defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
            'secure'   => \is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * @param \WP_Error $errors
     * @return \WP_Error
     */
    public static function login_errors($errors) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $flag = isset($_GET['kitgenix_2fa']) ? \sanitize_key(\wp_unslash($_GET['kitgenix_2fa'])) : '';
        if (!($errors instanceof \WP_Error) || $flag === '') {
            return $errors;
        }
        $messages = [
            'expired'        => \__('Your two-factor sign-in expired. Please sign in again.', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'locked'         => \__('Too many incorrect codes. Please sign in again.', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'passkey_failed' => \__('Passkey sign-in failed. Try again, or sign in with your password.', 'kitgenix-captcha-for-cloudflare-turnstile'),
        ];
        if (isset($messages[$flag])) {
            $errors->add('kitgenix_2fa_' . $flag, $messages[$flag]);
        }
        return $errors;
    }

    private static function destroy_new_sessions(int $user_id): void {
        $manager = \WP_Session_Tokens::get_instance($user_id);
        foreach (self::$issued_tokens as $t) {
            $manager->destroy($t);
        }
        self::$issued_tokens = [];
    }

    private static function start_login_session(int $user_id, bool $remember, string $redirect): string {
        $token = bin2hex(random_bytes(32));
        \update_user_meta($user_id, self::META_LOGIN, [
            'hash'      => hash_hmac('sha256', $token, \wp_salt('auth')),
            'expires'   => time() + self::LOGIN_TTL,
            'attempts'  => 0,
            'remember'  => $remember ? 1 : 0,
            'redirect'  => $redirect,
            'challenge' => Webauthn::new_challenge(),
        ]);
        return $token;
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function get_login_session(int $user_id, string $token): ?array {
        $s = \get_user_meta($user_id, self::META_LOGIN, true);
        if (!is_array($s) || empty($s['hash']) || (int) ($s['expires'] ?? 0) < time()) {
            return null;
        }
        if (!hash_equals((string) $s['hash'], hash_hmac('sha256', $token, \wp_salt('auth')))) {
            return null;
        }
        return $s;
    }

    public static function handle_second_step(): void {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(\sanitize_key(\wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if ($method !== 'POST') {
            // Arrived via redirect from a non-wp-login.php sign-in: show the form.
            $raw     = isset($_COOKIE[self::PENDING_COOKIE]) ? \sanitize_text_field(\wp_unslash($_COOKIE[self::PENDING_COOKIE])) : '';
            $parts   = explode('|', $raw, 2);
            $user_id = count($parts) === 2 ? (int) $parts[0] : 0;
            $user    = $user_id ? \get_userdata($user_id) : false;
            $session = $user ? self::get_login_session($user_id, (string) $parts[1]) : null;
            if (!$user || !$session) {
                \wp_safe_redirect(\add_query_arg('kitgenix_2fa', 'expired', \wp_login_url()));
                exit;
            }
            self::render_second_step($user, (string) $parts[1], (string) $session['redirect'], '');
            exit;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the single-use login token is the CSRF/state check here.
        $user_id = isset($_POST['kitgenix_2fa_user']) ? (int) $_POST['kitgenix_2fa_user'] : 0;
        $token   = isset($_POST['kitgenix_2fa_token']) ? \sanitize_text_field(\wp_unslash($_POST['kitgenix_2fa_token'])) : '';
        $user    = $user_id ? \get_userdata($user_id) : false;
        $session = ($user && $token !== '') ? self::get_login_session($user_id, $token) : null;

        if (!$user || !$session) {
            \wp_safe_redirect(\add_query_arg('kitgenix_2fa', 'expired', \wp_login_url()));
            exit;
        }

        $ok = false;
        if (!empty($_POST['kitgenix_pk_id']) && self::has_passkeys($user_id)) {
            $ok = self::verify_passkey_for_user($user_id, (string) $session['challenge'], $_POST);
        } elseif (isset($_POST['kitgenix_2fa_code'])) {
            $ok = self::verify_code($user_id, \sanitize_text_field(\wp_unslash($_POST['kitgenix_2fa_code'])));
        }
        $remember_device = !empty($_POST['kitgenix_2fa_remember_device']);
        // phpcs:enable

        if (!$ok) {
            $session['attempts'] = (int) $session['attempts'] + 1;
            \do_action('wp_login_failed', $user->user_login, new \WP_Error('kitgenix_2fa_invalid', 'Invalid two-factor code')); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core login hook, fired as wp-login.php does.
            if ($session['attempts'] >= self::MAX_ATTEMPTS) {
                \delete_user_meta($user_id, self::META_LOGIN);
                \wp_safe_redirect(\add_query_arg('kitgenix_2fa', 'locked', \wp_login_url()));
                exit;
            }
            $session['challenge'] = Webauthn::new_challenge();
            \update_user_meta($user_id, self::META_LOGIN, $session);
            self::render_second_step($user, $token, (string) $session['redirect'], \__('That code didn\'t work. Please try again.', 'kitgenix-captcha-for-cloudflare-turnstile'));
            exit;
        }

        \delete_user_meta($user_id, self::META_LOGIN);
        if (!empty($_COOKIE[self::PENDING_COOKIE])) {
            self::set_pending_cookie('', time() - YEAR_IN_SECONDS);
        }
        self::complete_login($user, !empty($session['remember']), (string) $session['redirect'], $remember_device);
    }

    private static function complete_login(\WP_User $user, bool $remember, string $redirect, bool $remember_device = false): void {
        \wp_set_auth_cookie($user->ID, $remember);
        if ($remember_device) {
            self::remember_device($user);
        }
        \do_action('kitgenix_turnstile_2fa_login', $user);
        $requested = $redirect;
        $redirect  = \apply_filters('login_redirect', $redirect !== '' ? $redirect : \admin_url(), $requested, $user); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core login hook, fired as wp-login.php does.
        \wp_safe_redirect(\wp_validate_redirect($redirect, \admin_url()));
        exit;
    }

    private static function render_second_step(\WP_User $user, string $token, string $redirect, string $error): void {
        $has_totp = self::has_totp($user->ID);
        $has_pk   = self::has_passkeys($user->ID);
        $session  = \get_user_meta($user->ID, self::META_LOGIN, true);
        $errors   = new \WP_Error();
        if ($error !== '') {
            $errors->add('kitgenix_2fa', $error);
        }
        if ($has_pk) {
            self::enqueue_script();
            \wp_localize_script('kitgenix-turnstile-two-factor', 'KitgenixTurnstile2FA', self::js_config([
                'mode'       => 'second-step',
                'challenge'  => is_array($session) ? (string) $session['challenge'] : '',
                'rpId'       => self::rp_id(),
                'allow'      => array_values(array_map(static function ($k) {
                    return [ 'id' => (string) $k['id'], 'type' => 'public-key' ];
                }, self::get_passkeys($user->ID))),
            ]));
        }
        \login_header(\__('Two-factor authentication', 'kitgenix-captcha-for-cloudflare-turnstile'), '', $errors);
        ?>
        <form name="kitgenix_2fa_form" id="kitgenix-2fa-form" action="<?php echo \esc_url(\add_query_arg('action', 'kitgenix_2fa', \wp_login_url())); ?>" method="post" autocomplete="off">
            <input type="hidden" name="kitgenix_2fa_user" value="<?php echo \esc_attr((string) $user->ID); ?>" />
            <input type="hidden" name="kitgenix_2fa_token" value="<?php echo \esc_attr($token); ?>" />
            <input type="hidden" name="redirect_to" value="<?php echo \esc_attr($redirect); ?>" />
            <?php if ($has_totp) : ?>
                <p><?php \esc_html_e('Enter the 6-digit code from your authenticator app, or one of your backup codes.', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></p>
            <?php else : ?>
                <p><?php \esc_html_e('Use your passkey to finish signing in, or enter one of your backup codes.', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></p>
            <?php endif; ?>
            <p>
                <label for="kitgenix_2fa_code"><?php \esc_html_e('Verification code', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></label>
                <input type="text" name="kitgenix_2fa_code" id="kitgenix_2fa_code" class="input" value="" size="20" inputmode="text" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" <?php echo $has_totp ? 'autofocus' : ''; ?> />
            </p>
            <?php if ((int) Security_Settings::get('tfa_remember_days', 0) > 0) : ?>
                <p class="forgetmenot"><label><input type="checkbox" name="kitgenix_2fa_remember_device" value="1" />
                <?php
                /* translators: %d: number of days */
                echo \esc_html(sprintf(\__('Don\'t ask again on this device for %d days', 'kitgenix-captcha-for-cloudflare-turnstile'), (int) Security_Settings::get('tfa_remember_days', 0)));
                ?>
                </label></p>
            <?php endif; ?>
            <p class="submit">
                <input type="submit" class="button button-primary button-large" value="<?php \esc_attr_e('Verify', 'kitgenix-captcha-for-cloudflare-turnstile'); ?>" />
            </p>
            <?php if ($has_pk) : ?>
                <p style="clear:both;padding-top:12px;"><button type="button" class="button button-large" id="kitgenix-2fa-passkey" style="width:100%"><?php \esc_html_e('Use a passkey or security key', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></button></p>
                <p class="description" id="kitgenix-2fa-passkey-msg" role="status" aria-live="polite"></p>
            <?php endif; ?>
        </form>
        <?php
        \login_footer('kitgenix_2fa_code');
    }

    /* =========================================================
     * Remember device
     * ======================================================= */

    private static function device_value(\WP_User $user, int $expires): string {
        return $user->ID . '|' . $expires . '|' . hash_hmac('sha256', $user->ID . '|' . $expires . '|' . substr((string) $user->user_pass, -10), \wp_salt('logged_in') . '|kitgenix-2fa-device');
    }

    private static function remember_device(\WP_User $user): void {
        $days = (int) Security_Settings::get('tfa_remember_days', 0);
        if ($days <= 0 || headers_sent()) {
            return;
        }
        $expires = time() + $days * DAY_IN_SECONDS;
        setcookie(self::DEVICE_COOKIE, self::device_value($user, $expires), [
            'expires'  => $expires,
            'path'     => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'domain'   => defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
            'secure'   => \is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function device_remembered(\WP_User $user): bool {
        if ((int) Security_Settings::get('tfa_remember_days', 0) <= 0 || empty($_COOKIE[self::DEVICE_COOKIE])) {
            return false;
        }
        $raw   = \sanitize_text_field(\wp_unslash($_COOKIE[self::DEVICE_COOKIE]));
        $parts = explode('|', $raw);
        if (count($parts) !== 3 || (int) $parts[0] !== $user->ID || (int) $parts[1] < time()) {
            return false;
        }
        return hash_equals(self::device_value($user, (int) $parts[1]), $raw);
    }

    /* =========================================================
     * XML-RPC
     * ======================================================= */

    /**
     * @param \WP_User|\WP_Error|null $user
     * @return \WP_User|\WP_Error|null
     */
    public static function block_xmlrpc_for_2fa_users($user, $username = '', $password = '') {
        if (!($user instanceof \WP_User) || empty(Security_Settings::get('tfa_block_xmlrpc'))) {
            return $user;
        }
        if (!(defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            return $user;
        }
        if (\did_action('application_password_did_authenticate')) {
            return $user; // App passwords are a deliberate per-app credential
        }
        if (self::is_configured($user->ID)) {
            return new \WP_Error('kitgenix_2fa_xmlrpc', \__('Two-factor authentication is enabled for this account. Use an Application Password for XML-RPC.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        }
        return $user;
    }

    /* =========================================================
     * Passkeys
     * ======================================================= */

    /**
     * @param array<string,mixed> $post Raw (slashed) POST data.
     */
    private static function verify_passkey_for_user(int $user_id, string $challenge, array $post): bool {
        $id   = \sanitize_text_field(\wp_unslash((string) ($post['kitgenix_pk_id'] ?? '')));
        $keys = self::get_passkeys($user_id);
        if ($id === '' || !isset($keys[$id])) {
            return false;
        }
        try {
            $count = Webauthn::verify_assertion(
                $keys[$id],
                \sanitize_text_field(\wp_unslash((string) ($post['kitgenix_pk_client'] ?? ''))),
                \sanitize_text_field(\wp_unslash((string) ($post['kitgenix_pk_auth'] ?? ''))),
                \sanitize_text_field(\wp_unslash((string) ($post['kitgenix_pk_sig'] ?? ''))),
                $challenge,
                self::rp_id(),
                self::origins(),
                false
            );
        } catch (\RuntimeException $e) {
            return false;
        }
        $keys[$id]['sign_count'] = $count;
        $keys[$id]['last_used']  = time();
        \update_user_meta($user_id, self::META_PASSKEYS, $keys);
        return true;
    }

    public static function render_passkey_login_button(): void {
        echo '<div class="kitgenix-passkey-login" style="clear:both;margin:0 0 16px;">'
            . '<button type="button" class="button button-large" id="kitgenix-passkey-login" style="width:100%">' . \esc_html__('Sign in with a passkey', 'kitgenix-captcha-for-cloudflare-turnstile') . '</button>'
            . '<p class="description" id="kitgenix-passkey-login-msg" role="status" aria-live="polite" style="margin-top:6px"></p>'
            . '</div>';
    }

    public static function enqueue_login_assets(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $action = isset($_REQUEST['action']) ? \sanitize_key(\wp_unslash($_REQUEST['action'])) : 'login';
        if ($action !== 'login') {
            return;
        }
        self::enqueue_script();
        \wp_localize_script('kitgenix-turnstile-two-factor', 'KitgenixTurnstile2FA', self::js_config([
            'mode'     => 'login',
            'loginUrl' => \add_query_arg('action', 'kitgenix_passkey', \wp_login_url()),
        ]));
    }

    public static function ajax_passkey_login_options(): void {
        $state     = bin2hex(random_bytes(16));
        $challenge = Webauthn::new_challenge();
        \set_transient('kitgenix_turnstile_pk_' . $state, $challenge, 5 * MINUTE_IN_SECONDS);
        \wp_send_json_success([
            'state'     => $state,
            'publicKey' => [
                'challenge'        => $challenge,
                'rpId'             => self::rp_id(),
                'timeout'          => 60000,
                'userVerification' => 'required',
                'allowCredentials' => [],
            ],
        ]);
    }

    public static function handle_passkey_login(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- single-use server challenge is the state check.
        $state  = isset($_POST['kitgenix_pk_state']) && is_string($_POST['kitgenix_pk_state']) ? preg_replace('/[^a-f0-9]/', '', \sanitize_key(\wp_unslash($_POST['kitgenix_pk_state']))) : '';
        $handle = isset($_POST['kitgenix_pk_handle']) ? \sanitize_text_field(\wp_unslash($_POST['kitgenix_pk_handle'])) : '';
        $id     = isset($_POST['kitgenix_pk_id']) ? \sanitize_text_field(\wp_unslash($_POST['kitgenix_pk_id'])) : '';
        $redirect = isset($_POST['redirect_to']) && is_string($_POST['redirect_to']) ? \esc_url_raw(\wp_unslash($_POST['redirect_to'])) : \admin_url();
        $remember = !empty($_POST['rememberme']);
        $post     = $_POST;
        // phpcs:enable

        $fail = static function (): void {
            \do_action('wp_login_failed', '', new \WP_Error('kitgenix_passkey_failed', 'Passkey sign-in failed')); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core login hook, fired as wp-login.php does.
            \wp_safe_redirect(\add_query_arg('kitgenix_2fa', 'passkey_failed', \wp_login_url()));
            exit;
        };

        if ($state === '' || $handle === '' || $id === '' || !self::passkeys_allowed() || empty(Security_Settings::get('tfa_passkey_login'))) {
            $fail();
        }
        $challenge = \get_transient('kitgenix_turnstile_pk_' . $state);
        \delete_transient('kitgenix_turnstile_pk_' . $state);
        if (!is_string($challenge) || $challenge === '') {
            $fail();
        }

        $users = \get_users([ 'meta_key' => self::META_HANDLE, 'meta_value' => $handle, 'number' => 2, 'fields' => 'ID' ]); // phpcs:ignore WordPress.DB.SlowDBQuery
        if (count($users) !== 1) {
            $fail();
        }
        $user_id = (int) $users[0];
        $keys    = self::get_passkeys($user_id);
        if (!isset($keys[$id])) {
            $fail();
        }
        try {
            $count = Webauthn::verify_assertion(
                $keys[$id],
                \sanitize_text_field(\wp_unslash((string) ($post['kitgenix_pk_client'] ?? ''))),
                \sanitize_text_field(\wp_unslash((string) ($post['kitgenix_pk_auth'] ?? ''))),
                \sanitize_text_field(\wp_unslash((string) ($post['kitgenix_pk_sig'] ?? ''))),
                (string) $challenge,
                self::rp_id(),
                self::origins(),
                true // passwordless: the passkey must verify the user (PIN/biometric)
            );
        } catch (\RuntimeException $e) {
            $fail();
            return;
        }
        $keys[$id]['sign_count'] = $count;
        $keys[$id]['last_used']  = time();
        \update_user_meta($user_id, self::META_PASSKEYS, $keys);

        $user = \get_userdata($user_id);
        if (!$user) {
            $fail();
            return;
        }
        self::$strong_login = true;
        \wp_set_auth_cookie($user_id, $remember);
        \do_action('wp_login', $user->user_login, $user); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core login hook, fired as wp-login.php does.
        $redirect = \apply_filters('login_redirect', $redirect, $redirect, $user); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core login hook, fired as wp-login.php does.
        \wp_safe_redirect(\wp_validate_redirect($redirect, \admin_url()));
        exit;
    }

    /* =========================================================
     * Profile UI + AJAX
     * ======================================================= */

    private static function enqueue_script(): void {
        $ver = defined('KitgenixCaptchaForCloudflareTurnstile_Version') ? (string) constant('KitgenixCaptchaForCloudflareTurnstile_Version') : '2.3.0';
        \wp_enqueue_script('kitgenix-turnstile-two-factor', constant('KitgenixCaptchaForCloudflareTurnstile_Assets_URL') . 'js/two-factor.js', [], $ver, true);
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private static function js_config(array $extra): array {
        return array_merge([
            'ajax' => \admin_url('admin-ajax.php'),
            'i18n' => [
                'unsupported' => \__('This browser doesn\'t support passkeys.', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'cancelled'   => \__('Passkey request was cancelled or timed out.', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'working'     => \__('Waiting for your passkey…', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'error'       => \__('Something went wrong. Please try again.', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'confirm'     => \__('Are you sure?', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'name'        => \__('Name this passkey (e.g. "MacBook Touch ID")', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'saved'       => \__('Saved.', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'badCode'     => \__('That code didn\'t match. Check your device clock and try again.', 'kitgenix-captcha-for-cloudflare-turnstile'),
            ],
        ], $extra);
    }

    /**
     * @param string $hook
     */
    public static function enqueue_profile_assets($hook): void {
        if (!in_array($hook, [ 'profile.php', 'user-edit.php' ], true)) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $user_id = ($hook === 'user-edit.php' && isset($_GET['user_id'])) ? (int) $_GET['user_id'] : \get_current_user_id();
        self::enqueue_script();
        \wp_localize_script('kitgenix-turnstile-two-factor', 'KitgenixTurnstile2FA', self::js_config([
            'mode'   => 'profile',
            'userId' => $user_id,
            'nonce'  => \wp_create_nonce('kitgenix_ts_2fa_' . $user_id),
        ]));
    }

    private static function ajax_guard(bool $self_only = true): int {
        $user_id = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified next line
        \check_ajax_referer('kitgenix_ts_2fa_' . $user_id, 'nonce');
        if (!$user_id || !\current_user_can('edit_user', $user_id)) {
            \wp_send_json_error([ 'message' => \__('You are not allowed to change this user.', 'kitgenix-captcha-for-cloudflare-turnstile') ], 403);
        }
        // Enrolment is only ever done by the account owner (it binds their device).
        if ($self_only && $user_id !== \get_current_user_id()) {
            \wp_send_json_error([ 'message' => \__('Only the account owner can set this up.', 'kitgenix-captcha-for-cloudflare-turnstile') ], 403);
        }
        return $user_id;
    }

    public static function ajax_totp_setup(): void {
        $user_id = self::ajax_guard();
        $user    = \get_userdata($user_id);
        $secret  = Totp::generate_secret();
        \update_user_meta($user_id, self::META_TOTP_PEND, [ 's' => Security_Settings::encrypt($secret), 't' => time() ]);
        $issuer  = (string) \apply_filters('kitgenix_turnstile_totp_issuer', \wp_specialchars_decode(\get_bloginfo('name'), ENT_QUOTES) ?: (string) \wp_parse_url(\home_url(), PHP_URL_HOST));
        $uri     = Totp::provisioning_uri($issuer, $user ? $user->user_login : 'user', $secret);
        \wp_send_json_success([
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'uri'    => $uri,
            'svg'    => Qr_Code::encode($uri)->to_svg(200, \__('Authenticator setup QR code', 'kitgenix-captcha-for-cloudflare-turnstile')),
        ]);
    }

    public static function ajax_totp_enable(): void {
        $user_id = self::ajax_guard();
        $pend    = \get_user_meta($user_id, self::META_TOTP_PEND, true);
        $code    = isset($_POST['code']) ? \sanitize_text_field(\wp_unslash($_POST['code'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ajax_guard()
        if (!is_array($pend) || (int) ($pend['t'] ?? 0) < time() - HOUR_IN_SECONDS) {
            \wp_send_json_error([ 'message' => \__('Setup expired. Please start again.', 'kitgenix-captcha-for-cloudflare-turnstile') ]);
        }
        $secret = Security_Settings::decrypt((string) $pend['s']);
        $step   = Totp::verify(Totp::base32_decode($secret), $code, 0, 1);
        if ($step === false) {
            \wp_send_json_error([ 'message' => \__('That code didn\'t match. Check your device clock and try again.', 'kitgenix-captcha-for-cloudflare-turnstile') ]);
        }
        \update_user_meta($user_id, self::META_TOTP, Security_Settings::encrypt($secret));
        \update_user_meta($user_id, self::META_TOTP_LAST, $step);
        \delete_user_meta($user_id, self::META_TOTP_PEND);
        $codes = self::backup_codes_left($user_id) > 0 ? [] : self::generate_backup_codes($user_id);
        \wp_send_json_success([ 'backup_codes' => $codes ]);
    }

    public static function ajax_totp_disable(): void {
        $user_id = self::ajax_guard(false);
        \delete_user_meta($user_id, self::META_TOTP);
        \delete_user_meta($user_id, self::META_TOTP_LAST);
        \wp_send_json_success();
    }

    public static function ajax_backup_generate(): void {
        $user_id = self::ajax_guard();
        \wp_send_json_success([ 'backup_codes' => self::generate_backup_codes($user_id) ]);
    }

    public static function ajax_passkey_options(): void {
        $user_id = self::ajax_guard();
        $user    = \get_userdata($user_id);
        $challenge = Webauthn::new_challenge();
        \update_user_meta($user_id, self::META_CHALLENGE, [ 'c' => $challenge, 't' => time() ]);
        $exclude = array_values(array_map(static function ($k) {
            return [ 'id' => (string) $k['id'], 'type' => 'public-key' ];
        }, self::get_passkeys($user_id)));
        \wp_send_json_success([
            'publicKey' => [
                'challenge' => $challenge,
                'rp'        => [ 'id' => self::rp_id(), 'name' => \wp_specialchars_decode(\get_bloginfo('name'), ENT_QUOTES) ?: self::rp_id() ],
                'user'      => [ 'id' => self::user_handle($user_id), 'name' => $user ? $user->user_login : 'user', 'displayName' => $user ? $user->display_name : 'user' ],
                'pubKeyCredParams' => [
                    [ 'type' => 'public-key', 'alg' => Webauthn::ALG_ES256 ],
                    [ 'type' => 'public-key', 'alg' => Webauthn::ALG_EDDSA ],
                    [ 'type' => 'public-key', 'alg' => Webauthn::ALG_RS256 ],
                ],
                'timeout'                => 60000,
                'attestation'            => 'none',
                'excludeCredentials'     => $exclude,
                'authenticatorSelection' => [ 'residentKey' => 'preferred', 'requireResidentKey' => false, 'userVerification' => 'preferred' ],
            ],
        ]);
    }

    public static function ajax_passkey_register(): void {
        $user_id = self::ajax_guard();
        $ch      = \get_user_meta($user_id, self::META_CHALLENGE, true);
        \delete_user_meta($user_id, self::META_CHALLENGE);
        if (!is_array($ch) || (int) ($ch['t'] ?? 0) < time() - 300) {
            \wp_send_json_error([ 'message' => \__('Setup expired. Please start again.', 'kitgenix-captcha-for-cloudflare-turnstile') ]);
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- ajax_guard()
        $client = isset($_POST['clientDataJSON']) ? \sanitize_text_field(\wp_unslash($_POST['clientDataJSON'])) : '';
        $att    = isset($_POST['attestationObject']) ? \sanitize_text_field(\wp_unslash($_POST['attestationObject'])) : '';
        $name   = isset($_POST['name']) ? \sanitize_text_field(\wp_unslash($_POST['name'])) : '';
        // phpcs:enable
        try {
            $cred = Webauthn::verify_registration($client, $att, (string) $ch['c'], self::rp_id(), self::origins(), false);
        } catch (\RuntimeException $e) {
            \wp_send_json_error([ 'message' => \__('The passkey could not be verified.', 'kitgenix-captcha-for-cloudflare-turnstile') . ' (' . $e->getMessage() . ')' ]);
            return;
        }
        $keys = self::get_passkeys($user_id);
        if (isset($keys[$cred['id']])) {
            \wp_send_json_error([ 'message' => \__('This passkey is already registered.', 'kitgenix-captcha-for-cloudflare-turnstile') ]);
        }
        $cred['name']      = $name !== '' ? mb_substr($name, 0, 60) : \__('Passkey', 'kitgenix-captcha-for-cloudflare-turnstile');
        $cred['created']   = time();
        $cred['last_used'] = 0;
        $keys[$cred['id']] = $cred;
        \update_user_meta($user_id, self::META_PASSKEYS, $keys);
        $codes = self::backup_codes_left($user_id) > 0 ? [] : self::generate_backup_codes($user_id);
        \wp_send_json_success([ 'backup_codes' => $codes ]);
    }

    public static function ajax_passkey_delete(): void {
        $user_id = self::ajax_guard(false);
        $id      = isset($_POST['id']) ? \sanitize_text_field(\wp_unslash($_POST['id'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ajax_guard()
        $keys    = self::get_passkeys($user_id);
        unset($keys[$id]);
        \update_user_meta($user_id, self::META_PASSKEYS, $keys);
        \wp_send_json_success();
    }

    public static function ajax_reset_user(): void {
        $user_id = self::ajax_guard(false);
        if (!\current_user_can('promote_users') && $user_id !== \get_current_user_id()) {
            \wp_send_json_error([], 403);
        }
        self::reset_user($user_id);
        \wp_send_json_success();
    }

    public static function reset_user(int $user_id): void {
        foreach ([ self::META_TOTP, self::META_TOTP_PEND, self::META_TOTP_LAST, self::META_BACKUP, self::META_PASSKEYS, self::META_CHALLENGE, self::META_LOGIN ] as $k) {
            \delete_user_meta($user_id, $k);
        }
        \update_user_meta($user_id, self::META_GRACE, time()); // fresh grace period
    }

    /**
     * @param \WP_User $user
     */
    public static function render_profile_section($user): void {
        if (!($user instanceof \WP_User)) {
            return;
        }
        $is_self  = $user->ID === \get_current_user_id();
        $has_totp = self::has_totp($user->ID);
        $passkeys = self::get_passkeys($user->ID);
        $backup   = self::backup_codes_left($user->ID);
        $required = self::is_required($user);
        ?>
        <h2 id="kitgenix-two-factor"><?php \esc_html_e('Two-Factor Authentication', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></h2>
        <?php if ($required && !self::is_configured($user->ID)) : ?>
            <div class="notice notice-warning inline"><p><?php \esc_html_e('Your role requires two-factor authentication. Set up an authenticator app or a passkey below.', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></p></div>
        <?php endif; ?>
        <table class="form-table kitgenix-2fa" role="presentation">
            <?php if (self::totp_allowed()) : ?>
            <tr>
                <th scope="row"><?php \esc_html_e('Authenticator app', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></th>
                <td>
                    <?php if ($has_totp) : ?>
                        <p><span class="dashicons dashicons-yes-alt" style="color:#00a32a" aria-hidden="true"></span> <?php \esc_html_e('Enabled', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></p>
                        <p><button type="button" class="button" data-kitgenix-2fa="totp-disable"><?php \esc_html_e('Turn off authenticator app', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></button></p>
                    <?php elseif ($is_self) : ?>
                        <p class="description"><?php \esc_html_e('Use Google Authenticator, Microsoft Authenticator, 1Password, Bitwarden, Authy or any TOTP app.', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></p>
                        <p><button type="button" class="button button-secondary" data-kitgenix-2fa="totp-setup"><?php \esc_html_e('Set up authenticator app', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></button></p>
                        <div id="kitgenix-2fa-totp-setup" hidden>
                            <div id="kitgenix-2fa-qr"></div>
                            <p><?php \esc_html_e('Can\'t scan? Enter this key manually:', 'kitgenix-captcha-for-cloudflare-turnstile'); ?> <code id="kitgenix-2fa-secret"></code></p>
                            <p><label for="kitgenix-2fa-code"><?php \esc_html_e('Then enter the 6-digit code it shows:', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></label><br />
                            <input type="text" id="kitgenix-2fa-code" inputmode="numeric" autocomplete="one-time-code" class="regular-text" style="max-width:10em" />
                            <button type="button" class="button button-primary" data-kitgenix-2fa="totp-enable"><?php \esc_html_e('Verify and turn on', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></button></p>
                        </div>
                    <?php else : ?>
                        <p class="description"><?php \esc_html_e('Not set up. Only the user can set up an authenticator app.', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></p>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endif; ?>
            <?php if (self::passkeys_allowed()) : ?>
            <tr>
                <th scope="row"><?php \esc_html_e('Passkeys & security keys', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></th>
                <td>
                    <?php if (!empty($passkeys)) : ?>
                        <ul class="kitgenix-2fa-passkeys">
                        <?php foreach ($passkeys as $pk) : ?>
                            <li>
                                <strong><?php echo \esc_html((string) ($pk['name'] ?? '')); ?></strong>
                                <span class="description">
                                <?php
                                /* translators: 1: date added, 2: date last used */
                                echo \esc_html(sprintf(\__('added %1$s · last used %2$s', 'kitgenix-captcha-for-cloudflare-turnstile'),
                                    \wp_date(\get_option('date_format'), (int) ($pk['created'] ?? 0)),
                                    !empty($pk['last_used']) ? \wp_date(\get_option('date_format'), (int) $pk['last_used']) : \__('never', 'kitgenix-captcha-for-cloudflare-turnstile')
                                ));
                                ?>
                                </span>
                                <button type="button" class="button-link button-link-delete" data-kitgenix-2fa="passkey-delete" data-id="<?php echo \esc_attr((string) $pk['id']); ?>"><?php \esc_html_e('Remove', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></button>
                            </li>
                        <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($is_self) : ?>
                        <p><button type="button" class="button button-secondary" data-kitgenix-2fa="passkey-add"><?php \esc_html_e('Add a passkey', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></button></p>
                        <?php if (!empty(Security_Settings::get('tfa_passkey_login'))) : ?>
                            <p class="description"><?php \esc_html_e('Passkeys can also be used to sign in without a password from the login screen.', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></p>
                        <?php endif; ?>
                    <?php elseif (empty($passkeys)) : ?>
                        <p class="description"><?php \esc_html_e('None registered.', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></p>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endif; ?>
            <tr>
                <th scope="row"><?php \esc_html_e('Backup codes', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></th>
                <td>
                    <p>
                    <?php
                    /* translators: %d: number of unused backup codes */
                    echo \esc_html(sprintf(\_n('%d unused backup code.', '%d unused backup codes.', $backup, 'kitgenix-captcha-for-cloudflare-turnstile'), $backup));
                    ?>
                    </p>
                    <?php if ($is_self && self::is_configured($user->ID)) : ?>
                        <p><button type="button" class="button" data-kitgenix-2fa="backup-generate"><?php \esc_html_e('Generate new backup codes', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></button></p>
                    <?php endif; ?>
                    <div id="kitgenix-2fa-backup-codes" hidden>
                        <p><strong><?php \esc_html_e('Save these codes somewhere safe. Each works once, and they won\'t be shown again.', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></strong></p>
                        <pre style="font-size:14px;line-height:1.7;background:#f6f7f7;padding:10px;display:inline-block"></pre>
                    </div>
                </td>
            </tr>
            <?php if (!$is_self && \current_user_can('promote_users') && (self::is_configured($user->ID) || $backup > 0)) : ?>
            <tr>
                <th scope="row"><?php \esc_html_e('Reset', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></th>
                <td><button type="button" class="button button-link-delete" data-kitgenix-2fa="reset-user"><?php \esc_html_e('Remove all two-factor methods for this user', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></button>
                <p class="description"><?php \esc_html_e('Use this if the user lost their device. They\'ll get a fresh grace period to set it up again.', 'kitgenix-captcha-for-cloudflare-turnstile'); ?></p></td>
            </tr>
            <?php endif; ?>
        </table>
        <p class="description" id="kitgenix-2fa-status" role="status" aria-live="polite"></p>
        <?php
    }

    /* =========================================================
     * Enforcement
     * ======================================================= */

    /**
     * Days left in the user's grace period (0 = expired).
     */
    public static function grace_days_left(\WP_User $user): int {
        $start = (int) \get_user_meta($user->ID, self::META_GRACE, true);
        if (!$start) {
            $start = time();
            \update_user_meta($user->ID, self::META_GRACE, $start);
        }
        $end = $start + DAY_IN_SECONDS * (int) Security_Settings::get('tfa_grace_days', 7);
        return (int) max(0, ceil(($end - time()) / DAY_IN_SECONDS));
    }

    public static function enforce_enrollment(): void {
        if (\wp_doing_ajax() || (defined('DOING_CRON') && DOING_CRON)) {
            return;
        }
        $user = \wp_get_current_user();
        if (!$user->exists() || !self::is_required($user) || self::is_configured($user->ID)) {
            return;
        }
        if (self::grace_days_left($user) > 0) {
            return;
        }
        global $pagenow;
        if (in_array($pagenow, [ 'profile.php', 'admin-ajax.php' ], true)) {
            return;
        }
        \wp_safe_redirect(\add_query_arg('kitgenix_2fa_setup', '1', \admin_url('profile.php')) . '#kitgenix-two-factor');
        exit;
    }

    public static function enrollment_notice(): void {
        $user = \wp_get_current_user();
        if (!$user->exists() || !self::is_required($user) || self::is_configured($user->ID)) {
            return;
        }
        $days = self::grace_days_left($user);
        $url  = \admin_url('profile.php') . '#kitgenix-two-factor';
        $msg  = $days > 0
            /* translators: %d: days left */
            ? sprintf(\_n('Two-factor authentication is required for your account. Set it up within %d day to keep access to the dashboard.', 'Two-factor authentication is required for your account. Set it up within %d days to keep access to the dashboard.', $days, 'kitgenix-captcha-for-cloudflare-turnstile'), $days)
            : \__('Two-factor authentication is required for your account. Set it up now to continue using the dashboard.', 'kitgenix-captcha-for-cloudflare-turnstile');
        echo '<div class="notice notice-warning"><p>' . \esc_html($msg) . ' <a href="' . \esc_url($url) . '">' . \esc_html__('Set up two-factor', 'kitgenix-captcha-for-cloudflare-turnstile') . '</a></p></div>';
    }

    /**
     * @param array<string,string> $cols
     * @return array<string,string>
     */
    public static function users_column($cols): array {
        $cols['kitgenix_2fa'] = \__('2FA', 'kitgenix-captcha-for-cloudflare-turnstile');
        return $cols;
    }

    /**
     * @param string $out
     * @param string $col
     * @param int    $user_id
     */
    public static function users_column_value($out, $col, $user_id): string {
        if ($col !== 'kitgenix_2fa') {
            return (string) $out;
        }
        $parts = [];
        if (self::has_totp((int) $user_id)) {
            $parts[] = \__('App', 'kitgenix-captcha-for-cloudflare-turnstile');
        }
        $n = count(self::get_passkeys((int) $user_id));
        if ($n && self::passkeys_allowed()) {
            /* translators: %d: number of passkeys */
            $parts[] = sprintf(\_n('%d passkey', '%d passkeys', $n, 'kitgenix-captcha-for-cloudflare-turnstile'), $n);
        }
        if ($parts) {
            return \esc_html(implode(', ', $parts));
        }
        $user = \get_userdata((int) $user_id);
        return ($user && self::is_required($user)) ? '<span style="color:#b32d2e">' . \esc_html__('Required – not set up', 'kitgenix-captcha-for-cloudflare-turnstile') . '</span>' : '—';
    }

    /**
     * Adoption report for the settings screen.
     *
     * @return array{required:int,enrolled:int,missing:int,missing_users:array<int,array{id:int,login:string,days_left:int}>}
     */
    public static function report(int $limit = 50): array {
        $roles = (array) Security_Settings::get('tfa_required_roles', []);
        $out   = [ 'required' => 0, 'enrolled' => 0, 'missing' => 0, 'missing_users' => [] ];
        if (empty($roles)) {
            return $out;
        }
        $users = \get_users([ 'role__in' => $roles, 'number' => 1000, 'fields' => 'all' ]);
        foreach ($users as $u) {
            $out['required']++;
            if (self::is_configured($u->ID)) {
                $out['enrolled']++;
            } else {
                $out['missing']++;
                if (count($out['missing_users']) < $limit) {
                    $start = (int) \get_user_meta($u->ID, self::META_GRACE, true);
                    $left  = $start ? (int) max(0, ceil(($start + DAY_IN_SECONDS * (int) Security_Settings::get('tfa_grace_days', 7) - time()) / DAY_IN_SECONDS)) : (int) Security_Settings::get('tfa_grace_days', 7);
                    $out['missing_users'][] = [ 'id' => (int) $u->ID, 'login' => (string) $u->user_login, 'days_left' => $left ];
                }
            }
        }
        return $out;
    }
}
