<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core;

defined('ABSPATH') || exit;

/**
 * Breached-password defense (roadmap §2).
 *
 * Checks passwords against Have I Been Pwned's Pwned Passwords range API using
 * k-anonymity: only the first 5 characters of the password's SHA-1 hash leave
 * the server, the response is padded (Add-Padding header) so its size doesn't
 * leak anything either, and the comparison of the remaining 35 characters
 * happens locally. The password itself, or its full hash, is never sent or stored.
 *
 * Checked:
 *   – at every successful login (only once per stored password hash, re-checked every 30 days)
 *   – when a password is changed: profile screen, reset-password form,
 *     WooCommerce My Account and WooCommerce registration
 *
 * Modes:
 *   notify  – let the user in, flag the account, nag them (and admins) to change it
 *   require – refuse the login, email a password-reset link, and refuse breached
 *             passwords at every password-change point
 *
 * Fails open: if the API can't be reached the login/password change proceeds.
 */
class Breached_Passwords {

    public const META_FLAG    = 'kitgenix_ts_pwned';
    public const META_CHECKED = 'kitgenix_ts_pwned_checked';
    private const RECHECK     = 30 * DAY_IN_SECONDS;

    public static function mode(): string {
        $m = (string) Security_Settings::get('pwned_mode', 'off');
        return in_array($m, [ 'off', 'notify', 'require' ], true) ? $m : 'off';
    }

    public static function init(): void {
        if (self::mode() === 'off') {
            return;
        }
        \add_filter('authenticate', [ __CLASS__, 'on_authenticate' ], 60, 3);
        if (!empty(Security_Settings::get('pwned_check_on_change'))) {
            \add_action('user_profile_update_errors', [ __CLASS__, 'on_profile_update' ], 20, 3);
            \add_action('validate_password_reset', [ __CLASS__, 'on_password_reset' ], 20, 2);
            \add_action('woocommerce_save_account_details_errors', [ __CLASS__, 'on_wc_account_details' ], 20, 2);
            \add_filter('woocommerce_registration_errors', [ __CLASS__, 'on_wc_registration' ], 20, 3);
        }
        \add_action('profile_update', [ __CLASS__, 'on_profile_saved' ], 10, 2);
        \add_action('after_password_reset', [ __CLASS__, 'clear_flag' ], 10, 1);
        \add_action('admin_notices', [ __CLASS__, 'user_notice' ]);
    }

    /* =========================================================
     * HIBP range API
     * ======================================================= */

    /**
     * How many times this password appears in known breaches.
     *
     * @return int|null Count (0 = not found); null when the API couldn't be reached.
     */
    public static function breach_count(string $password): ?int {
        if ($password === '') {
            return 0;
        }
        $sha1   = strtoupper(sha1($password));
        $prefix = substr($sha1, 0, 5);
        $suffix = substr($sha1, 5);

        $url  = (string) \apply_filters('kitgenix_turnstile_pwned_api_url', 'https://api.pwnedpasswords.com/range/' . $prefix, $prefix);
        $resp = \wp_remote_get($url, [
            'timeout' => (int) \apply_filters('kitgenix_turnstile_pwned_timeout', 5),
            'headers' => [
                'Add-Padding' => 'true',
                'User-Agent'  => 'kitgenix-captcha-for-cloudflare-turnstile/' . (defined('KitgenixCaptchaForCloudflareTurnstile_Version') ? (string) constant('KitgenixCaptchaForCloudflareTurnstile_Version') : '2.3.0'),
            ],
        ]);
        if (\is_wp_error($resp) || (int) \wp_remote_retrieve_response_code($resp) !== 200) {
            return null;
        }
        return self::count_in_range_body((string) \wp_remote_retrieve_body($resp), $suffix);
    }

    /**
     * Parse a range-API body ("SUFFIX:COUNT" per line). Padding rows have count 0.
     */
    public static function count_in_range_body(string $body, string $suffix): int {
        $suffix = strtoupper($suffix);
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            $parts = explode(':', trim($line), 2);
            if (count($parts) === 2 && hash_equals($suffix, strtoupper($parts[0]))) {
                return (int) $parts[1];
            }
        }
        return 0;
    }

    public static function is_breached(string $password): ?bool {
        $count = self::breach_count($password);
        if ($count === null) {
            return null;
        }
        return $count >= max(1, (int) Security_Settings::get('pwned_min_count', 1));
    }

    /* =========================================================
     * Login
     * ======================================================= */

    /**
     * @param \WP_User|\WP_Error|null $user
     * @param string                  $username
     * @param string                  $password
     * @return \WP_User|\WP_Error|null
     */
    public static function on_authenticate($user, $username, $password) {
        if (!($user instanceof \WP_User) || !is_string($password) || $password === '') {
            return $user;
        }
        // Application passwords are random and API-only – nothing to check.
        if (\did_action('application_password_did_authenticate')) {
            return $user;
        }

        $marker = self::password_marker($user);
        $last   = \get_user_meta($user->ID, self::META_CHECKED, true);
        $last   = is_array($last) ? $last : [];
        $fresh  = isset($last['m'], $last['t']) && hash_equals((string) $last['m'], $marker) && ((int) $last['t'] > time() - self::RECHECK);

        if ($fresh) {
            $breached = !empty(\get_user_meta($user->ID, self::META_FLAG, true));
        } else {
            $result = self::is_breached($password);
            if ($result === null) {
                return $user; // fail open
            }
            $breached = $result;
            \update_user_meta($user->ID, self::META_CHECKED, [ 'm' => $marker, 't' => time() ]);
            if ($breached) {
                \update_user_meta($user->ID, self::META_FLAG, time());
            } else {
                \delete_user_meta($user->ID, self::META_FLAG);
            }
        }

        if (!$breached) {
            return $user;
        }

        /**
         * Fires when a user signs in with a password found in a known breach.
         *
         * @param \WP_User $user
         * @param string   $mode notify|require
         */
        \do_action('kitgenix_turnstile_breached_password_login', $user, self::mode());

        if (self::mode() !== 'require') {
            return $user;
        }

        self::send_reset_email($user);
        return new \WP_Error(
            'kitgenix_breached_password',
            '<strong>' . \esc_html__('Password reset required:', 'kitgenix-captcha-for-cloudflare-turnstile') . '</strong> '
            . \esc_html__('The password for this account has appeared in a public data breach, so it can no longer be used to sign in. We have emailed you a link to choose a new password.', 'kitgenix-captcha-for-cloudflare-turnstile')
        );
    }

    /**
     * A per-user marker that changes whenever the stored password hash changes,
     * without storing anything derived from the plain-text password.
     */
    private static function password_marker(\WP_User $user): string {
        return hash_hmac('sha256', (string) $user->user_pass, \wp_salt('auth'));
    }

    private static function send_reset_email(\WP_User $user): void {
        // Don't spam the inbox if an attacker keeps trying the leaked password.
        $key = 'kitgenix_turnstile_pwned_mail_' . $user->ID;
        if (\get_transient($key)) {
            return;
        }
        \set_transient($key, 1, HOUR_IN_SECONDS);
        if (function_exists('retrieve_password')) {
            \retrieve_password($user->user_login);
        }
    }

    /* =========================================================
     * Password changes
     * ======================================================= */

    private static function change_error(): string {
        return \__('That password has appeared in a known data breach and can\'t be used. Please choose a different password.', 'kitgenix-captcha-for-cloudflare-turnstile');
    }

    /**
     * @param \WP_Error $errors
     * @param bool      $update
     * @param \stdClass $user
     */
    public static function on_profile_update($errors, $update, $user): void {
        if (!($errors instanceof \WP_Error) || empty($user->user_pass) || $errors->has_errors()) {
            return;
        }
        if (self::is_breached((string) $user->user_pass) === true) {
            $errors->add('kitgenix_breached_password', self::change_error(), [ 'form-field' => 'pass1' ]);
        }
    }

    /**
     * @param \WP_Error         $errors
     * @param \WP_User|\WP_Error $user
     */
    public static function on_password_reset($errors, $user): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- core verifies the reset key before this hook; a password is checked exactly as typed, never altered.
        $pass = isset($_POST['pass1']) ? (string) \wp_unslash($_POST['pass1']) : '';
        if ($pass === '' || !($errors instanceof \WP_Error) || $errors->has_errors()) {
            return;
        }
        if (self::is_breached($pass) === true) {
            $errors->add('kitgenix_breached_password', self::change_error());
        }
    }

    /**
     * @param \WP_Error $errors
     * @param \stdClass $user
     */
    public static function on_wc_account_details($errors, $user): void {
        if (!($errors instanceof \WP_Error) || empty($user->user_pass)) {
            return;
        }
        if (self::is_breached((string) $user->user_pass) === true) {
            $errors->add('kitgenix_breached_password', self::change_error());
        }
    }

    /**
     * @param \WP_Error $errors
     * @param string    $username
     * @param string    $email
     * @return \WP_Error
     */
    public static function on_wc_registration($errors, $username, $email) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verifies its own nonce before this filter; a password is checked exactly as typed, never altered.
        $pass = isset($_POST['password']) ? (string) \wp_unslash($_POST['password']) : '';
        if ($pass !== '' && $errors instanceof \WP_Error && self::is_breached($pass) === true) {
            $errors->add('kitgenix_breached_password', self::change_error());
        }
        return $errors;
    }

    /**
     * @param int      $user_id
     * @param \WP_User $old
     */
    public static function on_profile_saved($user_id, $old = null): void {
        $new = \get_userdata((int) $user_id);
        if ($new && $old instanceof \WP_User && $new->user_pass !== $old->user_pass) {
            self::clear_flag($new);
        }
    }

    /**
     * @param \WP_User $user
     */
    public static function clear_flag($user): void {
        if ($user instanceof \WP_User) {
            \delete_user_meta($user->ID, self::META_FLAG);
            \delete_user_meta($user->ID, self::META_CHECKED);
        }
    }

    /* =========================================================
     * Notices & report
     * ======================================================= */

    public static function user_notice(): void {
        $uid = \get_current_user_id();
        if (!$uid || empty(\get_user_meta($uid, self::META_FLAG, true))) {
            return;
        }
        $url = \admin_url('profile.php#password');
        echo '<div class="notice notice-error"><p><strong>'
            . \esc_html__('Your password has appeared in a public data breach.', 'kitgenix-captcha-for-cloudflare-turnstile')
            . '</strong> '
            . \esc_html__('Anyone with that breach list can try it against your account. Please change it now.', 'kitgenix-captcha-for-cloudflare-turnstile')
            . ' <a href="' . \esc_url($url) . '">' . \esc_html__('Change password', 'kitgenix-captcha-for-cloudflare-turnstile') . '</a></p></div>';
    }

    /**
     * Site-wide report: users checked vs. users currently flagged.
     *
     * @return array{total:int,checked:int,flagged:int,flagged_users:array<int,array{id:int,login:string,roles:string[],since:int}>}
     */
    public static function report(int $limit = 50): array {
        $total   = (int) (\count_users()['total_users'] ?? 0);
        $checked = (new \WP_User_Query([ 'meta_key' => self::META_CHECKED, 'fields' => 'ID', 'count_total' => true, 'number' => 1 ]))->get_total(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
        $q       = new \WP_User_Query([ 'meta_key' => self::META_FLAG, 'number' => $limit, 'count_total' => true, 'orderby' => 'login' ]); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
        $rows    = [];
        foreach ($q->get_results() as $u) {
            $rows[] = [
                'id'    => (int) $u->ID,
                'login' => (string) $u->user_login,
                'roles' => array_values((array) $u->roles),
                'since' => (int) \get_user_meta($u->ID, self::META_FLAG, true),
            ];
        }
        return [ 'total' => $total, 'checked' => (int) $checked, 'flagged' => (int) $q->get_total(), 'flagged_users' => $rows ];
    }

    /**
     * Force a password reset for one flagged user (admin action).
     */
    public static function force_reset(int $user_id): bool {
        $user = \get_userdata($user_id);
        if (!$user) {
            return false;
        }
        // Scramble the current password so the breached one stops working, end
        // every session, then send the standard reset email.
        \wp_set_password(\wp_generate_password(32, true, true), $user_id);
        \WP_Session_Tokens::get_instance($user_id)->destroy_all();
        \delete_transient('kitgenix_turnstile_pwned_mail_' . $user_id);
        self::send_reset_email($user);
        \update_user_meta($user_id, self::META_FLAG, time());
        return true;
    }
}
