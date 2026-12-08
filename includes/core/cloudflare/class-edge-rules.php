<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core\Cloudflare;

defined('ABSPATH') || exit;

/**
 * Cloudflare-side enforcement (roadmap §7): deploy recommended WAF custom rules
 * and a rate-limiting rule for this WordPress site straight onto the zone, and
 * roll them back with one click.
 *
 * Safety rules:
 *  – every rule is scoped to this site's hostname and path prefix, so other
 *    sites on the same zone are never affected;
 *  – every rule carries a "kitgenix_ts_*" ref, and only rules with our refs are
 *    ever updated or deleted – the zone's other rules are never touched;
 *  – re-deploying updates our existing rules in place rather than duplicating them.
 */
class Edge_Rules {

    public const PHASE_CUSTOM    = 'http_request_firewall_custom';
    public const PHASE_RATELIMIT = 'http_ratelimit';

    /**
     * @return array{host:string,site_prefix:string,home_host:string,home_prefix:string}
     */
    public static function scope(): array {
        $site = \wp_parse_url(\site_url());
        $home = \wp_parse_url(\home_url());
        return [
            'host'        => strtolower((string) ($site['host'] ?? '')),
            'site_prefix' => rtrim((string) ($site['path'] ?? ''), '/'),
            'home_host'   => strtolower((string) ($home['host'] ?? '')),
            'home_prefix' => rtrim((string) ($home['path'] ?? ''), '/'),
        ];
    }

    private static function q(string $s): string {
        return '"' . str_replace([ '\\', '"' ], [ '\\\\', '\\"' ], $s) . '"';
    }

    /**
     * The rule catalogue.
     *
     * @return array<string,array{phase:string,label:string,help:string,default:bool,rule:array<string,mixed>}>
     */
    public static function definitions(): array {
        $s  = self::scope();
        $h  = self::q($s['host']);
        $hh = self::q($s['home_host']);
        $sp = $s['site_prefix'];
        $hp = $s['home_prefix'];
        $logged_out = 'not http.cookie contains "wordpress_logged_in_"';

        $defs = [
            'kitgenix_ts_xmlrpc' => [
                'phase'   => self::PHASE_CUSTOM,
                'label'   => \__('Block xmlrpc.php', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'help'    => \__('Stops XML-RPC brute-force and pingback amplification at the edge. Leave off if you use Jetpack or the WordPress mobile app.', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'default' => true,
                'rule'    => [
                    'action'      => 'block',
                    'expression'  => '(http.host eq ' . $h . ' and http.request.uri.path eq ' . self::q($sp . '/xmlrpc.php') . ')',
                    'description' => 'Kitgenix Turnstile: block xmlrpc.php',
                ],
            ],
            'kitgenix_ts_rest_users' => [
                'phase'   => self::PHASE_CUSTOM,
                'label'   => \__('Block REST API user enumeration', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'help'    => \__('Blocks logged-out requests to /wp-json/wp/v2/users (and the ?rest_route= form), which leak usernames.', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'default' => true,
                'rule'    => [
                    'action'      => 'block',
                    'expression'  => '(http.host eq ' . $hh . ' and (starts_with(lower(http.request.uri.path), ' . self::q(strtolower($hp) . '/wp-json/wp/v2/users') . ') or lower(http.request.uri.query) contains "rest_route=/wp/v2/users" or lower(http.request.uri.query) contains "rest_route=%2fwp%2fv2%2fusers") and ' . $logged_out . ')',
                    'description' => 'Kitgenix Turnstile: block REST user enumeration',
                ],
            ],
            'kitgenix_ts_author_enum' => [
                'phase'   => self::PHASE_CUSTOM,
                'label'   => \__('Block ?author= enumeration', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'help'    => \__('Blocks logged-out ?author=N requests, the classic way to discover usernames.', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'default' => true,
                'rule'    => [
                    'action'      => 'block',
                    'expression'  => '(http.host eq ' . $hh . ' and (starts_with(http.request.uri.query, "author=") or http.request.uri.query contains "&author=") and ' . $logged_out . ')',
                    'description' => 'Kitgenix Turnstile: block author enumeration',
                ],
            ],
            'kitgenix_ts_login_challenge' => [
                'phase'   => self::PHASE_CUSTOM,
                'label'   => \__('Managed Challenge on wp-login.php', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'help'    => \__('Cloudflare challenges every visitor to wp-login.php before the page loads (solved once per browser session). Strongest option, but an extra step for real users.', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'default' => false,
                'rule'    => [
                    'action'      => 'managed_challenge',
                    'expression'  => '(http.host eq ' . $h . ' and http.request.uri.path eq ' . self::q($sp . '/wp-login.php') . ' and not cf.client.bot)',
                    'description' => 'Kitgenix Turnstile: challenge wp-login.php',
                ],
            ],
            'kitgenix_ts_login_ratelimit' => [
                'phase'   => self::PHASE_RATELIMIT,
                'label'   => \__('Rate-limit login attempts', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'help'    => \__('Blocks an IP for 10 seconds after more than 5 login POSTs in 10 seconds. Uses settings allowed on Cloudflare\'s Free plan (one rate-limiting rule).', 'kitgenix-captcha-for-cloudflare-turnstile'),
                'default' => true,
                'rule'    => [
                    'action'      => 'block',
                    'expression'  => '(http.host eq ' . $h . ' and http.request.uri.path eq ' . self::q($sp . '/wp-login.php') . ' and http.request.method eq "POST")',
                    'description' => 'Kitgenix Turnstile: rate-limit wp-login.php',
                    'ratelimit'   => [
                        'characteristics'     => [ 'cf.colo.id', 'ip.src' ],
                        'period'              => 10,
                        'requests_per_period' => 5,
                        'mitigation_timeout'  => 10,
                    ],
                ],
            ],
        ];

        /**
         * Filter the edge rule catalogue (e.g. to raise rate limits on paid plans).
         *
         * @param array $defs
         * @param array $scope
         */
        $defs = (array) \apply_filters('kitgenix_turnstile_edge_rule_definitions', $defs, $s);
        foreach ($defs as $ref => &$d) {
            $d['rule']['ref']     = $ref;
            $d['rule']['enabled'] = true;
        }
        unset($d);
        return $defs;
    }

    /**
     * @return array<string,array{phase:string,ruleset_id:string,rule_id:string,deployed_at:int}>
     */
    public static function deployed(): array {
        $s = Cloudflare_Api::state();
        return is_array($s['edge_rules'] ?? null) ? $s['edge_rules'] : [];
    }

    /**
     * @param array<string,array<string,mixed>> $deployed
     */
    private static function save_deployed(array $deployed): void {
        Cloudflare_Api::update_state([ 'edge_rules' => $deployed ]);
    }

    private static function entrypoint_path(string $phase): string {
        return '/zones/' . rawurlencode(Cloudflare_Api::zone_id()) . '/rulesets/phases/' . rawurlencode($phase) . '/entrypoint';
    }

    /**
     * @param array<int,array<string,mixed>> $rules
     */
    private static function find_rule_id(array $rules, string $ref): string {
        foreach ($rules as $r) {
            if (is_array($r) && (string) ($r['ref'] ?? '') === $ref) {
                return (string) ($r['id'] ?? '');
            }
        }
        return '';
    }

    /**
     * Deploy (create or update) the given rules.
     *
     * @param string[] $refs
     * @return array{ok:bool,deployed:string[],errors:array<string,string>}
     */
    public static function deploy(array $refs): array {
        $defs     = self::definitions();
        $deployed = self::deployed();
        $result   = [ 'ok' => true, 'deployed' => [], 'errors' => [] ];
        if (!Cloudflare_Api::is_connected()) {
            return [ 'ok' => false, 'deployed' => [], 'errors' => [ '_' => \__('Connect a Cloudflare API token first.', 'kitgenix-captcha-for-cloudflare-turnstile') ] ];
        }

        $by_phase = [];
        foreach ($refs as $ref) {
            if (isset($defs[$ref])) {
                $by_phase[$defs[$ref]['phase']][] = $ref;
            }
        }

        foreach ($by_phase as $phase => $phase_refs) {
            $entry = Cloudflare_Api::request('GET', self::entrypoint_path($phase));
            if (!$entry['ok'] && (int) $entry['status'] === 404) {
                // No entrypoint ruleset for this phase yet: create it with our rules.
                $rules  = array_map(static function ($ref) use ($defs) {
                    return $defs[$ref]['rule'];
                }, $phase_refs);
                $create = Cloudflare_Api::request('PUT', self::entrypoint_path($phase), [ 'rules' => $rules ]);
                if (!$create['ok']) {
                    foreach ($phase_refs as $ref) {
                        $result['errors'][$ref] = Cloudflare_Api::error_text($create);
                    }
                    $result['ok'] = false;
                    continue;
                }
                $rs = (array) $create['result'];
                foreach ($phase_refs as $ref) {
                    $rid = self::find_rule_id((array) ($rs['rules'] ?? []), $ref);
                    if ($rid !== '') {
                        $deployed[$ref] = [ 'phase' => $phase, 'ruleset_id' => (string) ($rs['id'] ?? ''), 'rule_id' => $rid, 'deployed_at' => time() ];
                        $result['deployed'][] = $ref;
                    }
                }
                continue;
            }
            if (!$entry['ok']) {
                foreach ($phase_refs as $ref) {
                    $result['errors'][$ref] = Cloudflare_Api::error_text($entry);
                }
                $result['ok'] = false;
                continue;
            }

            $rs         = (array) $entry['result'];
            $ruleset_id = (string) ($rs['id'] ?? '');
            $existing   = (array) ($rs['rules'] ?? []);
            foreach ($phase_refs as $ref) {
                $rid  = self::find_rule_id($existing, $ref);
                $path = '/zones/' . rawurlencode(Cloudflare_Api::zone_id()) . '/rulesets/' . rawurlencode($ruleset_id) . '/rules';
                $res  = $rid !== ''
                    ? Cloudflare_Api::request('PATCH', $path . '/' . rawurlencode($rid), $defs[$ref]['rule'])
                    : Cloudflare_Api::request('POST', $path, $defs[$ref]['rule']);
                if (!$res['ok']) {
                    $result['errors'][$ref] = Cloudflare_Api::error_text($res);
                    $result['ok']           = false;
                    continue;
                }
                $rules = (array) (((array) $res['result'])['rules'] ?? []);
                $rid   = self::find_rule_id($rules, $ref) ?: $rid;
                $deployed[$ref] = [ 'phase' => $phase, 'ruleset_id' => $ruleset_id, 'rule_id' => $rid, 'deployed_at' => time() ];
                $result['deployed'][] = $ref;
                $existing = $rules ?: $existing;
            }
        }

        self::save_deployed($deployed);
        return $result;
    }

    /**
     * Remove our rules from the zone. Pass [] to roll back everything we deployed.
     *
     * @param string[] $refs
     * @return array{ok:bool,removed:string[],errors:array<string,string>}
     */
    public static function rollback(array $refs = []): array {
        $deployed = self::deployed();
        $refs     = $refs ?: array_keys($deployed);
        $result   = [ 'ok' => true, 'removed' => [], 'errors' => [] ];
        foreach ($refs as $ref) {
            if (!isset($deployed[$ref])) {
                continue;
            }
            $d   = $deployed[$ref];
            $res = Cloudflare_Api::request('DELETE', '/zones/' . rawurlencode(Cloudflare_Api::zone_id()) . '/rulesets/' . rawurlencode((string) $d['ruleset_id']) . '/rules/' . rawurlencode((string) $d['rule_id']));
            if ($res['ok'] || (int) $res['status'] === 404) {
                unset($deployed[$ref]);
                $result['removed'][] = $ref;
            } else {
                $result['errors'][$ref] = Cloudflare_Api::error_text($res);
                $result['ok']           = false;
            }
        }
        self::save_deployed($deployed);
        return $result;
    }

    /**
     * Compare what we think is deployed with what's actually on the zone
     * (rules removed by hand in the Cloudflare dashboard are forgotten).
     *
     * @return array<string,string> ref => 'active'|'missing'|'not_deployed'|'unknown' (phase couldn't be read)
     */
    public static function sync_status(): array {
        $deployed = self::deployed();
        $status   = [];
        $live     = [];
        $unknown  = []; // phases we couldn't read: keep our records, report 'unknown'.
        foreach ([ self::PHASE_CUSTOM, self::PHASE_RATELIMIT ] as $phase) {
            $entry = Cloudflare_Api::request('GET', self::entrypoint_path($phase));
            if (!$entry['ok'] && (int) $entry['status'] !== 404) {
                $unknown[$phase] = true;
                continue;
            }
            if ($entry['ok']) {
                $rs = (array) $entry['result'];
                foreach ((array) ($rs['rules'] ?? []) as $r) {
                    if (is_array($r) && strpos((string) ($r['ref'] ?? ''), 'kitgenix_ts_') === 0) {
                        $live[(string) $r['ref']] = [ 'phase' => $phase, 'ruleset_id' => (string) ($rs['id'] ?? ''), 'rule_id' => (string) ($r['id'] ?? '') ];
                    }
                }
            }
        }
        foreach (self::definitions() as $ref => $def) {
            if (isset($unknown[$def['phase']])) {
                $status[$ref] = isset($deployed[$ref]) ? 'unknown' : 'not_deployed';
                continue;
            }
            if (isset($live[$ref])) {
                $status[$ref] = 'active';
                // Adopt rules we created earlier but lost track of, so rollback still works.
                $deployed[$ref] = array_merge([ 'deployed_at' => (int) ($deployed[$ref]['deployed_at'] ?? time()) ], $live[$ref]);
            } elseif (isset($deployed[$ref])) {
                $status[$ref] = 'missing';
                unset($deployed[$ref]);
            } else {
                $status[$ref] = 'not_deployed';
            }
        }
        self::save_deployed($deployed);
        return $status;
    }
}
