<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core;

defined('ABSPATH') || exit;

/**
 * Settings store for the 2.3.0 protection features (adaptive risk, content spam,
 * breached passwords, two-factor, fleet).
 *
 * These live in their own option rather than in the main settings array so that
 * (a) every card can be saved on its own without the main form's
 * rebuild-everything sanitizer wiping keys it doesn't know about, and (b) the
 * fleet can push one group at a time.
 *
 * Each group has a defaults() block and a sanitizer; save_section() only ever
 * touches the keys that belong to the submitted group.
 */
class Security_Settings {

    /** Keys stored encrypted (see encrypt()). */
    private const SECRET_KEYS = [ 'risk_stepup_secret_key' ];

    public const OPTION = 'kitgenix_turnstile_security_settings';

    /** @var array<string,mixed>|null */
    private static $cache = null;

    /**
     * Keys per settings group. Group names are also the fleet push groups.
     *
     * @return array<string,string[]>
     */
    public static function groups(): array {
        return [
            'risk'     => [ 'risk_enabled', 'risk_invisible_low', 'risk_low_threshold', 'risk_high_threshold', 'risk_trust_enabled', 'risk_trust_passes', 'risk_trust_days', 'risk_block_enabled', 'risk_block_threshold', 'risk_min_submit_seconds', 'risk_high_risk_countries', 'risk_trusted_countries', 'risk_stepup_site_key', 'risk_stepup_secret_key' ],
            'spam'     => [ 'spam_mode', 'spam_disposable', 'spam_custom_disposable', 'spam_allowed_domains', 'spam_max_links', 'spam_keywords', 'spam_use_wp_disallowed', 'spam_velocity_max', 'spam_velocity_minutes', 'spam_blocklist', 'spam_comment_action' ],
            'password' => [ 'pwned_mode', 'pwned_check_on_change', 'pwned_min_count' ],
            'twofactor'=> [ 'tfa_enabled', 'tfa_totp', 'tfa_passkeys', 'tfa_required_roles', 'tfa_grace_days', 'tfa_passkey_login', 'tfa_block_xmlrpc', 'tfa_remember_days' ],
            'fleet'    => [ 'fleet_child_enabled', 'fleet_allow_keys' ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function defaults(): array {
        return [
            // Adaptive risk (§3)
            'risk_enabled'             => 0,
            'risk_invisible_low'       => 1,
            'risk_low_threshold'       => 20,
            'risk_high_threshold'      => 60,
            'risk_trust_enabled'       => 0,
            'risk_trust_passes'        => 3,
            'risk_trust_days'          => 30,
            'risk_block_enabled'       => 0,
            'risk_block_threshold'     => 90,
            'risk_min_submit_seconds'  => 3,
            'risk_high_risk_countries' => '',
            'risk_trusted_countries'   => '',
            'risk_stepup_site_key'     => '',
            'risk_stepup_secret_key'   => '',
            // Content spam (§4)
            'spam_mode'                => 'off',
            'spam_disposable'          => 1,
            'spam_custom_disposable'   => '',
            'spam_allowed_domains'     => '',
            'spam_max_links'           => 3,
            'spam_keywords'            => '',
            'spam_use_wp_disallowed'   => 0,
            'spam_velocity_max'        => 5,
            'spam_velocity_minutes'    => 10,
            'spam_blocklist'           => '',
            'spam_comment_action'      => 'spam',
            // Breached passwords (§2)
            'pwned_mode'               => 'off',
            'pwned_check_on_change'    => 1,
            'pwned_min_count'          => 1,
            // Two-factor (§5)
            'tfa_enabled'              => 0,
            'tfa_totp'                 => 1,
            'tfa_passkeys'             => 1,
            'tfa_required_roles'       => [ 'administrator' ],
            'tfa_grace_days'           => 7,
            'tfa_passkey_login'        => 0,
            'tfa_block_xmlrpc'         => 1,
            'tfa_remember_days'        => 0,
            // Fleet (§6)
            'fleet_child_enabled'      => 0,
            'fleet_allow_keys'         => 1,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function all(): array {
        if (self::$cache === null) {
            $stored      = function_exists('get_option') ? \get_option(self::OPTION, []) : [];
            self::$cache = array_merge(self::defaults(), is_array($stored) ? $stored : []);
            // Secrets are encrypted at rest; callers always see the plain value.
            foreach (self::SECRET_KEYS as $k) {
                $v = (string) (self::$cache[$k] ?? '');
                self::$cache[$k] = strpos($v, 'kgx1:') === 0 ? self::decrypt($v) : $v;
            }
        }
        return self::$cache;
    }

    /**
     * @param mixed $fallback
     * @return mixed
     */
    public static function get(string $key, $fallback = null) {
        $all = self::all();
        return array_key_exists($key, $all) ? $all[$key] : $fallback;
    }

    public static function flush_cache(): void {
        self::$cache = null;
    }

    /**
     * Sanitize and persist one group from a raw (unslashed) payload. Keys that
     * don't belong to the group are ignored.
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed> The group's clean values.
     */
    public static function save_section(string $group, array $raw): array {
        $groups = self::groups();
        if (!isset($groups[$group])) {
            return [];
        }
        $clean  = self::sanitize_group($group, $raw);
        $stored = \get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        foreach ($clean as $k => $v) {
            $stored[$k] = $v;
        }
        \update_option(self::OPTION, $stored, false);
        self::flush_cache();
        return $clean;
    }

    /**
     * Replace several groups at once (fleet apply). Unknown groups are dropped.
     *
     * @param array<string,array<string,mixed>> $by_group
     * @return string[] Groups applied.
     */
    public static function apply_groups(array $by_group): array {
        $applied = [];
        foreach ($by_group as $group => $values) {
            if (is_array($values) && isset(self::groups()[$group])) {
                // Merge onto current values so partial payloads don't reset siblings.
                $current = [];
                foreach (self::groups()[$group] as $k) {
                    $current[$k] = self::get($k);
                }
                self::save_section($group, array_merge($current, $values));
                $applied[] = (string) $group;
            }
        }
        return $applied;
    }

    /**
     * Export one group (raw stored values merged with defaults).
     *
     * @return array<string,mixed>
     */
    public static function export_group(string $group, bool $include_secrets = false): array {
        $out = [];
        foreach (self::groups()[$group] ?? [] as $k) {
            if (!$include_secrets && $k === 'risk_stepup_secret_key') {
                continue;
            }
            $out[$k] = self::get($k);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function sanitize_group(string $group, array $raw): array {
        $d   = self::defaults();
        $out = [];
        $bool = static function (string $k) use ($raw): int {
            return !empty($raw[$k]) ? 1 : 0;
        };
        $int = static function (string $k, int $min, int $max) use ($raw, $d): int {
            $v = isset($raw[$k]) && is_numeric($raw[$k]) ? (int) $raw[$k] : (int) $d[$k];
            return max($min, min($max, $v));
        };
        $enum = static function (string $k, array $allowed) use ($raw, $d): string {
            $v = isset($raw[$k]) ? \sanitize_key((string) $raw[$k]) : (string) $d[$k];
            return in_array($v, $allowed, true) ? $v : (string) $d[$k];
        };

        switch ($group) {
            case 'risk':
                $out['risk_enabled']            = $bool('risk_enabled');
                $out['risk_invisible_low']      = $bool('risk_invisible_low');
                $out['risk_low_threshold']      = $int('risk_low_threshold', 0, 100);
                $out['risk_high_threshold']     = $int('risk_high_threshold', 1, 100);
                if ($out['risk_high_threshold'] <= $out['risk_low_threshold']) {
                    $out['risk_high_threshold'] = min(100, $out['risk_low_threshold'] + 1);
                }
                $out['risk_trust_enabled']      = $bool('risk_trust_enabled');
                $out['risk_trust_passes']       = $int('risk_trust_passes', 1, 50);
                $out['risk_trust_days']         = $int('risk_trust_days', 1, 365);
                $out['risk_block_enabled']      = $bool('risk_block_enabled');
                $out['risk_block_threshold']    = $int('risk_block_threshold', 50, 100);
                $out['risk_min_submit_seconds'] = $int('risk_min_submit_seconds', 0, 60);
                $out['risk_high_risk_countries'] = self::sanitize_country_list((string) ($raw['risk_high_risk_countries'] ?? ''));
                $out['risk_trusted_countries']   = self::sanitize_country_list((string) ($raw['risk_trusted_countries'] ?? ''));
                $out['risk_stepup_site_key']     = \sanitize_text_field((string) ($raw['risk_stepup_site_key'] ?? ''));
                $incoming_secret = \sanitize_text_field((string) ($raw['risk_stepup_secret_key'] ?? ''));
                if ($incoming_secret === '' && empty($raw['risk_stepup_secret_key_clear'])) {
                    // Blank field = keep the stored secret (it is never echoed back into the form).
                    $incoming_secret = (string) self::get('risk_stepup_secret_key', '');
                }
                $out['risk_stepup_secret_key'] = ($out['risk_stepup_site_key'] === '' || $incoming_secret === '') ? '' : self::encrypt($incoming_secret);
                break;

            case 'spam':
                $out['spam_mode']              = $enum('spam_mode', [ 'off', 'log', 'block' ]);
                $out['spam_disposable']        = $bool('spam_disposable');
                $out['spam_custom_disposable'] = self::sanitize_domain_list((string) ($raw['spam_custom_disposable'] ?? ''));
                $out['spam_allowed_domains']   = self::sanitize_domain_list((string) ($raw['spam_allowed_domains'] ?? ''));
                $out['spam_max_links']         = $int('spam_max_links', 0, 100);
                $out['spam_keywords']          = self::sanitize_lines((string) ($raw['spam_keywords'] ?? ''), 500);
                $out['spam_use_wp_disallowed'] = $bool('spam_use_wp_disallowed');
                $out['spam_velocity_max']      = $int('spam_velocity_max', 0, 1000);
                $out['spam_velocity_minutes']  = $int('spam_velocity_minutes', 1, 1440);
                $out['spam_blocklist']         = self::sanitize_blocklist((string) ($raw['spam_blocklist'] ?? ''));
                $out['spam_comment_action']    = $enum('spam_comment_action', [ 'spam', 'hold', 'reject' ]);
                break;

            case 'password':
                $out['pwned_mode']            = $enum('pwned_mode', [ 'off', 'notify', 'require' ]);
                $out['pwned_check_on_change'] = $bool('pwned_check_on_change');
                $out['pwned_min_count']       = $int('pwned_min_count', 1, 1000);
                break;

            case 'twofactor':
                $out['tfa_enabled']       = $bool('tfa_enabled');
                $out['tfa_totp']          = $bool('tfa_totp');
                $out['tfa_passkeys']      = $bool('tfa_passkeys');
                if (!$out['tfa_totp'] && !$out['tfa_passkeys']) {
                    $out['tfa_totp'] = 1; // at least one method must stay available
                }
                $roles     = isset($raw['tfa_required_roles']) && is_array($raw['tfa_required_roles']) ? $raw['tfa_required_roles'] : [];
                $editable  = function_exists('wp_roles') ? array_keys(\wp_roles()->roles) : [];
                $out['tfa_required_roles'] = array_values(array_filter(array_map('sanitize_key', $roles), static function ($r) use ($editable) {
                    return $r !== '' && (empty($editable) || in_array($r, $editable, true));
                }));
                $out['tfa_grace_days']    = $int('tfa_grace_days', 0, 90);
                $out['tfa_passkey_login'] = $bool('tfa_passkey_login');
                $out['tfa_block_xmlrpc']  = $bool('tfa_block_xmlrpc');
                $out['tfa_remember_days'] = $int('tfa_remember_days', 0, 90);
                break;

            case 'fleet':
                $out['fleet_child_enabled'] = $bool('fleet_child_enabled');
                $out['fleet_allow_keys']    = $bool('fleet_allow_keys');
                break;
        }

        return $out;
    }

    /* -------- list sanitizers -------- */

    public static function sanitize_country_list(string $text): string {
        $codes = preg_split('/[\s,;]+/', strtoupper($text)) ?: [];
        $codes = array_filter($codes, static function ($c) {
            return (bool) preg_match('/^[A-Z][A-Z0-9]$/', $c);
        });
        return implode(', ', array_values(array_unique($codes)));
    }

    public static function sanitize_domain_list(string $text): string {
        $out = [];
        foreach (preg_split('/[\r\n,]+/', strtolower($text)) ?: [] as $line) {
            $line = trim(ltrim(trim($line), '@'));
            if ($line !== '' && preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $line)) {
                $out[] = $line;
            }
        }
        return implode("\n", array_values(array_unique($out)));
    }

    public static function sanitize_lines(string $text, int $max_lines = 500): string {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim(\sanitize_text_field($line));
            if ($line !== '') {
                $out[] = $line;
            }
            if (count($out) >= $max_lines) {
                break;
            }
        }
        return implode("\n", array_values(array_unique($out)));
    }

    /**
     * Blocklist entries: IPs, CIDRs, full email addresses, "@domain" entries.
     */
    public static function sanitize_blocklist(string $text): string {
        $out = [];
        foreach (preg_split('/[\r\n]+/', $text) ?: [] as $line) {
            $line = strtolower(trim(\sanitize_text_field($line)));
            if ($line === '') {
                continue;
            }
            if (filter_var($line, FILTER_VALIDATE_IP)) {
                $out[] = $line;
            } elseif (strpos($line, '/') !== false) {
                [$net, $mask] = array_pad(explode('/', $line, 2), 2, '');
                $bits = strpos($net, ':') !== false ? 128 : 32;
                if (filter_var($net, FILTER_VALIDATE_IP) && ctype_digit($mask) && (int) $mask <= $bits) {
                    $out[] = $net . '/' . (int) $mask;
                }
            } elseif ($line[0] === '@') {
                $d = self::sanitize_domain_list(substr($line, 1));
                if ($d !== '') {
                    $out[] = '@' . $d;
                }
            } elseif (function_exists('is_email') && \is_email($line)) {
                $out[] = $line;
            }
            if (count($out) >= 5000) {
                break;
            }
        }
        return implode("\n", array_values(array_unique($out)));
    }

    /**
     * @return string[]
     */
    public static function list_from_text(string $text): array {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $text) ?: []), 'strlen'));
    }

    /* -------- secret storage -------- */

    /**
     * Encrypt a secret for storage in the options/usermeta tables. Uses libsodium
     * (bundled with PHP 7.2+, and WordPress ships sodium_compat) with a key derived
     * from this site's AUTH salts, so a database dump alone doesn't reveal API
     * tokens, TOTP seeds or fleet secrets.
     */
    public static function encrypt(string $plain): string {
        if ($plain === '') {
            return '';
        }
        if (!function_exists('sodium_crypto_secretbox')) {
            return 'kgx0:' . base64_encode($plain);
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'kgx1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(string $stored): string {
        if ($stored === '') {
            return '';
        }
        if (strpos($stored, 'kgx0:') === 0) {
            return (string) base64_decode(substr($stored, 5), true);
        }
        if (strpos($stored, 'kgx1:') !== 0 || !function_exists('sodium_crypto_secretbox_open')) {
            return '';
        }
        $bin = base64_decode(substr($stored, 5), true);
        if ($bin === false || strlen($bin) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $plain = sodium_crypto_secretbox_open(
            substr($bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::key()
        );
        return $plain === false ? '' : $plain;
    }

    private static function key(): string {
        $salt = function_exists('wp_salt') ? \wp_salt('auth') : (defined('AUTH_KEY') ? AUTH_KEY : 'kitgenix');
        return hash('sha256', 'kitgenix-turnstile-secretbox|' . $salt, true);
    }
}
