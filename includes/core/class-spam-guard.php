<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core;

defined('ABSPATH') || exit;

/**
 * Content-spam layer (roadmap §4).
 *
 * Turnstile proves a submission wasn't automated; it says nothing about whether
 * a human typed spam. This runs *after* Turnstile has passed and scores the
 * submission's content:
 *
 *   – disposable / throwaway email domains (bundled list + your own)
 *   – link density
 *   – keyword / phrase rules (yours, and optionally WordPress' Disallowed Comment Keys)
 *   – per-visitor submission velocity
 *   – a blocklist of IPs / CIDRs / emails / @domains, which a fleet hub can push
 *     to every connected site (the "shared blocklist")
 *
 * Modes: off, log (record only) or block. Comments get their own handling via
 * pre_comment_approved so spam lands in the Spam queue (or is held, or rejected)
 * exactly as Akismet would, rather than throwing an error at the commenter.
 */
class Spam_Guard {

    /** @var string[]|null */
    private static $disposable = null;

    /** Integrations that carry no free-text content worth scoring. */
    private const NO_CONTENT = [
        'wordpress-login', 'wordpress-lostpassword', 'wordpress-resetpassword', 'woocommerce-login',
        'woocommerce-pay-order', 'setup-check', 'edd-checkout',
    ];

    /** Comment-style integrations, scored in pre_comment_approved instead. */
    private const COMMENT_INTEGRATIONS = [ 'wordpress-comment', 'woocommerce-review', 'wpdiscuz' ];

    public static function init(): void {
        if (self::mode() === 'off') {
            return;
        }
        \add_filter('pre_comment_approved', [ __CLASS__, 'filter_comment' ], 20, 2);
    }

    public static function mode(): string {
        $mode = (string) Security_Settings::get('spam_mode', 'off');
        return in_array($mode, [ 'off', 'log', 'block' ], true) ? $mode : 'off';
    }

    /* =========================================================
     * Core evaluation (also exposed to sister plugins)
     * ======================================================= */

    /**
     * Score a submission.
     *
     * @param array<string,mixed> $fields  Arbitrary form fields (nested arrays allowed).
     * @param array<string,mixed> $context 'ip' (defaults to the client IP), 'emails' (explicit list),
     *                                     'text' (explicit content), 'count_velocity' (default true).
     * @return array{spam:bool,reasons:string[],emails:string[],links:int}
     */
    public static function evaluate(array $fields, array $context = []): array {
        $ip      = isset($context['ip']) ? (string) $context['ip'] : Client_IP::get();
        $strings = [];
        self::flatten($fields, $strings);

        $emails = isset($context['emails']) ? array_map('strval', (array) $context['emails']) : [];
        foreach ($strings as $s) {
            if (strpos($s, '@') !== false && strlen($s) <= 254 && \is_email(trim($s))) {
                $emails[] = strtolower(trim($s));
            }
        }
        $emails = array_values(array_unique(array_filter($emails)));
        $text   = isset($context['text']) ? (string) $context['text'] : implode("\n", $strings);

        $reasons = [];

        // 1. Blocklist (IP / CIDR / email / @domain)
        $hit = self::blocklist_match($ip, $emails);
        if ($hit !== '') {
            $reasons[] = $hit;
        }

        // 2. Disposable email
        if (!empty(Security_Settings::get('spam_disposable'))) {
            foreach ($emails as $email) {
                if (self::is_disposable_email($email)) {
                    $reasons[] = 'spam_disposable_email';
                    break;
                }
            }
        }

        // 3. Link density
        $links     = self::count_links($text);
        $max_links = (int) Security_Settings::get('spam_max_links', 3);
        if ($max_links > 0 && $links > $max_links) {
            $reasons[] = 'spam_too_many_links';
        }

        // 4. Keywords
        if (self::keyword_match($text) !== '') {
            $reasons[] = 'spam_keyword';
        }

        // 5. Velocity
        if (!isset($context['count_velocity']) || $context['count_velocity']) {
            if (self::velocity_exceeded($ip)) {
                $reasons[] = 'spam_velocity';
            }
        }

        /**
         * Filter the spam verdict reasons for a submission.
         *
         * @param string[] $reasons
         * @param array    $fields
         * @param array    $context
         */
        $reasons = array_values(array_unique((array) \apply_filters('kitgenix_turnstile_spam_reasons', $reasons, $fields, $context)));

        return [ 'spam' => !empty($reasons), 'reasons' => $reasons, 'emails' => $emails, 'links' => $links ];
    }

    /**
     * @param mixed    $value
     * @param string[] $out
     */
    private static function flatten($value, array &$out, string $key = '', int $depth = 0): void {
        if ($depth > 5 || count($out) > 300) {
            return;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                self::flatten($v, $out, (string) $k, $depth + 1);
            }
            return;
        }
        if (!is_scalar($value)) {
            return;
        }
        // Never read credentials, tokens or our own fields as "content".
        if ($key !== '' && preg_match('/pass(word)?|pwd|token|nonce|secret|cf-turnstile|kitgenix|_wp_http_referer|^action$|card|cvv|cvc/i', $key)) {
            return;
        }
        $s = trim((string) $value);
        if ($s !== '' && strlen($s) < 20000) {
            $out[] = $s;
        }
    }

    public static function count_links(string $text): int {
        $n  = preg_match_all('~(?:https?://|ftp://|www\.)[^\s<>"\']+~i', $text);
        $n += preg_match_all('~\[url[=\]]~i', $text);
        $n += preg_match_all('~<a\s[^>]*href~i', $text);
        return (int) $n;
    }

    /**
     * @return string The first matching rule, or '' when nothing matched.
     */
    public static function keyword_match(string $text): string {
        if ($text === '') {
            return '';
        }
        $rules = Security_Settings::list_from_text((string) Security_Settings::get('spam_keywords', ''));
        if (!empty(Security_Settings::get('spam_use_wp_disallowed'))) {
            $rules = array_merge($rules, Security_Settings::list_from_text((string) \get_option('disallowed_keys', '')));
        }
        $haystack = function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
        foreach ($rules as $rule) {
            $rule = trim($rule);
            if ($rule === '' || strlen($rule) < 2) {
                continue;
            }
            $needle = function_exists('mb_strtolower') ? mb_strtolower($rule) : strtolower($rule);
            // Whole-word match for plain words, substring for anything with punctuation/spaces.
            if (preg_match('/^[\p{L}\p{N}]+$/u', $needle)) {
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/u', $haystack)) {
                    return $rule;
                }
            } elseif (strpos($haystack, $needle) !== false) {
                return $rule;
            }
        }
        return '';
    }

    /**
     * @return string[]
     */
    public static function disposable_domains(): array {
        if (self::$disposable === null) {
            $bundled = include __DIR__ . '/../data/disposable-domains.php';
            $custom  = Security_Settings::list_from_text((string) Security_Settings::get('spam_custom_disposable', ''));
            $list    = array_merge(is_array($bundled) ? $bundled : [], $custom);
            /**
             * Filter the disposable email domain list.
             *
             * @param string[] $list
             */
            $list = (array) \apply_filters('kitgenix_turnstile_disposable_domains', $list);
            self::$disposable = array_fill_keys(array_map('strtolower', array_map('strval', $list)), true);
        }
        return array_keys(self::$disposable);
    }

    public static function is_disposable_email(string $email): bool {
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }
        $domain = strtolower(trim(substr($email, $at + 1), " .\t"));
        if ($domain === '') {
            return false;
        }
        $allowed = array_map('strtolower', Security_Settings::list_from_text((string) Security_Settings::get('spam_allowed_domains', '')));
        self::disposable_domains();
        // Match the domain and each parent (sub.mailinator.com → mailinator.com).
        $labels = explode('.', $domain);
        while (count($labels) >= 2) {
            $candidate = implode('.', $labels);
            if (in_array($candidate, $allowed, true)) {
                return false;
            }
            if (isset(self::$disposable[$candidate])) {
                return true;
            }
            array_shift($labels);
        }
        return false;
    }

    /**
     * @param string[] $emails
     * @return string Reason code or ''.
     */
    public static function blocklist_match(string $ip, array $emails): string {
        $entries = Security_Settings::list_from_text((string) Security_Settings::get('spam_blocklist', ''));
        $entries = (array) \apply_filters('kitgenix_turnstile_spam_blocklist', $entries);
        if (empty($entries)) {
            return '';
        }
        foreach ($entries as $entry) {
            $entry = strtolower(trim((string) $entry));
            if ($entry === '') {
                continue;
            }
            if ($entry[0] === '@') {
                $domain = substr($entry, 1);
                foreach ($emails as $email) {
                    $ed = strtolower((string) substr((string) strrchr($email, '@'), 1));
                    if ($ed === $domain || ($ed !== '' && substr($ed, -strlen('.' . $domain)) === '.' . $domain)) {
                        return 'spam_blocklist_email';
                    }
                }
            } elseif (strpos($entry, '@') !== false) {
                if (in_array($entry, $emails, true)) {
                    return 'spam_blocklist_email';
                }
            } elseif ($ip !== '' && Client_IP::matches($ip, $entry)) {
                return 'spam_blocklist_ip';
            }
        }
        return '';
    }

    private static function velocity_key(string $ip): string {
        return 'kitgenix_turnstile_spamv_' . substr(hash_hmac('sha256', $ip, \wp_salt('nonce')), 0, 24);
    }

    /**
     * Record one submission for $ip and report whether it exceeds the limit.
     */
    public static function velocity_exceeded(string $ip): bool {
        $max = (int) Security_Settings::get('spam_velocity_max', 5);
        if ($max <= 0 || $ip === '' || $ip === '0.0.0.0') {
            return false;
        }
        $window = 60 * max(1, (int) Security_Settings::get('spam_velocity_minutes', 10));
        $now    = time();
        $times  = \get_transient(self::velocity_key($ip));
        $times  = is_array($times) ? array_values(array_filter(array_map('intval', $times), static function ($t) use ($now, $window) {
            return $t > $now - $window;
        })) : [];
        $times[] = $now;
        \set_transient(self::velocity_key($ip), array_slice($times, -($max + 5)), $window);
        return count($times) > $max;
    }

    /* =========================================================
     * Validator hook (non-comment integrations)
     * ======================================================= */

    /**
     * Called by Turnstile_Validator after Cloudflare accepted the token.
     *
     * @return array{action:string,codes:string[],message?:string}
     */
    public static function gate_after(string $integration): array {
        $mode = self::mode();
        $norm = strtolower(str_replace('_', '-', $integration));
        if ($mode === 'off' || in_array($norm, self::NO_CONTENT, true) || in_array($norm, self::COMMENT_INTEGRATIONS, true)) {
            return [ 'action' => 'continue', 'codes' => [] ];
        }
        if (!(bool) \apply_filters('kitgenix_turnstile_spam_check_integration', true, $norm)) {
            return [ 'action' => 'continue', 'codes' => [] ];
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only content scoring after Turnstile verification.
        $fields = \wp_unslash($_POST);
        $result = self::evaluate(is_array($fields) ? $fields : []);
        if (!$result['spam']) {
            return [ 'action' => 'continue', 'codes' => [] ];
        }
        if ($mode === 'log') {
            return [ 'action' => 'log', 'codes' => $result['reasons'] ];
        }
        return [
            'action'  => 'block',
            'codes'   => $result['reasons'],
            'message' => self::block_message(),
        ];
    }

    public static function block_message(): string {
        return (string) \apply_filters(
            'kitgenix_turnstile_spam_message',
            \__('Your submission looks like spam and was not accepted. If this is a mistake, please contact the site owner.', 'kitgenix-captcha-for-cloudflare-turnstile')
        );
    }

    /* =========================================================
     * Comments
     * ======================================================= */

    /**
     * @param int|string|\WP_Error $approved
     * @param array<string,mixed>  $commentdata
     * @return int|string|\WP_Error
     */
    public static function filter_comment($approved, $commentdata) {
        if (\is_wp_error($approved) || $approved === 'spam' || $approved === 'trash') {
            return $approved;
        }
        if (!empty($commentdata['user_id']) && \user_can((int) $commentdata['user_id'], 'moderate_comments')) {
            return $approved;
        }
        $type = (string) ($commentdata['comment_type'] ?? 'comment');
        if (in_array($type, [ 'pingback', 'trackback' ], true)) {
            return $approved;
        }

        $email  = (string) ($commentdata['comment_author_email'] ?? '');
        $fields = [
            'author'  => (string) ($commentdata['comment_author'] ?? ''),
            'url'     => (string) ($commentdata['comment_author_url'] ?? ''),
            'content' => (string) ($commentdata['comment_content'] ?? ''),
        ];
        $ip     = (string) ($commentdata['comment_author_IP'] ?? Client_IP::get());
        $result = self::evaluate($fields, [
            'ip'     => $ip,
            'emails' => $email !== '' ? [ strtolower($email) ] : [],
            'text'   => $fields['content'] . "\n" . $fields['url'],
        ]);
        if (!$result['spam']) {
            return $approved;
        }

        $integration = ($type === 'review') ? 'woocommerce-review' : 'wordpress-comment';
        Turnstile_Validator::log_event($integration, self::mode() === 'log', $result['reasons']);
        \do_action('kitgenix_turnstile_verification_outcome', $integration, false, $result['reasons']);

        if (self::mode() === 'log') {
            return $approved;
        }
        switch ((string) Security_Settings::get('spam_comment_action', 'spam')) {
            case 'reject':
                return new \WP_Error('kitgenix_turnstile_spam', self::block_message(), 403);
            case 'hold':
                return 0;
            default:
                return 'spam';
        }
    }

    /* =========================================================
     * Admin helpers
     * ======================================================= */

    /**
     * Code => human label, for the event log and the settings UI.
     *
     * @return array<string,string>
     */
    public static function reason_labels(): array {
        return [
            'spam_blocklist_ip'     => \__('IP address is on the spam blocklist', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'spam_blocklist_email'  => \__('Email address or domain is on the spam blocklist', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'spam_disposable_email' => \__('Disposable (throwaway) email address', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'spam_too_many_links'   => \__('Too many links', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'spam_keyword'          => \__('Matched a spam keyword rule', 'kitgenix-captcha-for-cloudflare-turnstile'),
            'spam_velocity'         => \__('Too many submissions from this visitor in a short time', 'kitgenix-captcha-for-cloudflare-turnstile'),
        ];
    }

    /**
     * Add an entry to the local blocklist (used by fleet sync and the admin UI).
     */
    public static function add_to_blocklist(string $entry): bool {
        $current = (string) Security_Settings::get('spam_blocklist', '');
        $clean   = Security_Settings::sanitize_blocklist($entry);
        if ($clean === '') {
            return false;
        }
        $merged = Security_Settings::sanitize_blocklist($current . "\n" . $clean);
        $all    = Security_Settings::export_group('spam', true);
        $all['spam_blocklist'] = $merged;
        Security_Settings::save_section('spam', $all);
        return true;
    }
}
