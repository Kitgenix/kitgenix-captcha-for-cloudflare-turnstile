<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core\Cloudflare;

use KitgenixCaptchaForCloudflareTurnstile\Core\Security_Settings;

defined('ABSPATH') || exit;

/**
 * Minimal Cloudflare API v4 client (roadmap §1 / §7).
 *
 * The API token is stored encrypted (Security_Settings::encrypt) in its own
 * option, never in the exported settings, and can instead be supplied by the
 * KITGENIX_TURNSTILE_CF_API_TOKEN constant / environment variable.
 *
 * Recommended token permissions (custom token, scoped to this zone):
 *   Zone → Zone → Read            (find the zone)
 *   Zone → Analytics → Read       (Security dashboard)
 *   Zone → Zone WAF → Edit        (only if you want to deploy edge rules)
 */
class Cloudflare_Api {

    public const OPTION = 'kitgenix_turnstile_cloudflare';
    public const BASE   = 'https://api.cloudflare.com/client/v4';

    /**
     * @return array<string,mixed>
     */
    public static function state(): array {
        $s = \get_option(self::OPTION, []);
        return is_array($s) ? $s : [];
    }

    /**
     * @param array<string,mixed> $changes
     */
    public static function update_state(array $changes): void {
        \update_option(self::OPTION, array_merge(self::state(), $changes), false);
    }

    public static function token_source(): string {
        if (defined('KITGENIX_TURNSTILE_CF_API_TOKEN') && (string) constant('KITGENIX_TURNSTILE_CF_API_TOKEN') !== '') {
            return 'constant';
        }
        if ((string) getenv('KITGENIX_TURNSTILE_CF_API_TOKEN') !== '') {
            return 'env';
        }
        return (string) (self::state()['token'] ?? '') !== '' ? 'option' : '';
    }

    public static function token(): string {
        switch (self::token_source()) {
            case 'constant':
                return (string) constant('KITGENIX_TURNSTILE_CF_API_TOKEN');
            case 'env':
                return (string) getenv('KITGENIX_TURNSTILE_CF_API_TOKEN');
            case 'option':
                return Security_Settings::decrypt((string) self::state()['token']);
        }
        return '';
    }

    public static function is_connected(): bool {
        $s = self::state();
        return self::token() !== '' && !empty($s['zone_id']);
    }

    public static function zone_id(): string {
        return (string) (self::state()['zone_id'] ?? '');
    }

    /**
     * @return array{ok:bool,status:int,result:mixed,errors:array<int,array{code:int,message:string}>,result_info:array<string,mixed>}
     */
    public static function request(string $method, string $path, ?array $body = null, array $query = [], string $token = ''): array {
        $token = $token !== '' ? $token : self::token();
        if ($token === '') {
            return self::error_result(0, 'no_token', \__('No Cloudflare API token is configured.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        }
        $url = self::BASE . $path;
        if ($query) {
            $url = \add_query_arg(array_map('rawurlencode', $query), $url);
        }
        $args = [
            'method'  => strtoupper($method),
            'timeout' => (int) \apply_filters('kitgenix_turnstile_cf_api_timeout', 15),
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
                'User-Agent'    => 'kitgenix-captcha-for-cloudflare-turnstile/' . (defined('KitgenixCaptchaForCloudflareTurnstile_Version') ? (string) constant('KitgenixCaptchaForCloudflareTurnstile_Version') : '2.3.0'),
            ],
        ];
        if ($body !== null) {
            $args['body'] = (string) \wp_json_encode($body);
        }
        $resp = \wp_remote_request($url, $args);
        if (\is_wp_error($resp)) {
            return self::error_result(0, 'http_error', $resp->get_error_message());
        }
        $status = (int) \wp_remote_retrieve_response_code($resp);
        $json   = json_decode((string) \wp_remote_retrieve_body($resp), true);
        if (!is_array($json)) {
            return self::error_result($status, 'bad_response', \__('Cloudflare returned an unexpected response.', 'kitgenix-captcha-for-cloudflare-turnstile'));
        }
        $errors = [];
        foreach ((array) ($json['errors'] ?? []) as $e) {
            if (is_array($e)) {
                $errors[] = [ 'code' => (int) ($e['code'] ?? 0), 'message' => (string) ($e['message'] ?? '') ];
            } elseif (is_string($e)) {
                $errors[] = [ 'code' => 0, 'message' => $e ];
            }
        }
        $ok = $status >= 200 && $status < 300 && (!array_key_exists('success', $json) || !empty($json['success']));
        return [
            'ok'          => $ok,
            'status'      => $status,
            'result'      => $json['result'] ?? ($json['data'] ?? null),
            'errors'      => $errors,
            'result_info' => (array) ($json['result_info'] ?? []),
        ];
    }

    /**
     * @return array{ok:bool,status:int,result:mixed,errors:array<int,array{code:int,message:string}>,result_info:array<string,mixed>}
     */
    private static function error_result(int $status, string $code, string $message): array {
        return [ 'ok' => false, 'status' => $status, 'result' => null, 'errors' => [ [ 'code' => 0, 'message' => $message !== '' ? $message : $code ] ], 'result_info' => [] ];
    }

    /**
     * @param array{errors:array<int,array{code:int,message:string}>} $res
     */
    public static function error_text(array $res): string {
        $msgs = array_filter(array_map(static function ($e) {
            return trim((string) ($e['message'] ?? ''));
        }, (array) ($res['errors'] ?? [])));
        return $msgs ? implode('; ', $msgs) : \__('Unknown Cloudflare API error.', 'kitgenix-captcha-for-cloudflare-turnstile');
    }

    /**
     * GraphQL Analytics API. GraphQL returns HTTP 200 with an "errors" array on
     * query errors, so that is mapped to ok=false here.
     *
     * @param array<string,mixed> $variables
     * @return array{ok:bool,status:int,result:mixed,errors:array<int,array{code:int,message:string}>,result_info:array<string,mixed>}
     */
    public static function graphql(string $query, array $variables = []): array {
        $res = self::request('POST', '/graphql', [ 'query' => $query, 'variables' => (object) $variables ]);
        if (!empty($res['errors'])) {
            $res['ok'] = false;
        }
        return $res;
    }

    /**
     * Validate a token and find this site's zone.
     *
     * @return array{ok:bool,message:string,zone_id?:string,zone_name?:string,account_id?:string,plan?:string}
     */
    public static function connect(string $token, string $host = ''): array {
        $token = trim($token);
        if ($token === '' || !preg_match('/^[A-Za-z0-9_\-]{20,200}$/', $token)) {
            return [ 'ok' => false, 'message' => \__('That doesn\'t look like a Cloudflare API token.', 'kitgenix-captcha-for-cloudflare-turnstile') ];
        }
        $host = $host !== '' ? $host : strtolower((string) \wp_parse_url(\home_url(), PHP_URL_HOST));

        $zone = self::find_zone($host, $token);
        if (!$zone['ok']) {
            return $zone;
        }
        return $zone;
    }

    /**
     * Walk up the host's labels until a zone matches (www.shop.example.co.uk →
     * shop.example.co.uk → example.co.uk → co.uk).
     *
     * @return array{ok:bool,message:string,zone_id?:string,zone_name?:string,account_id?:string,plan?:string}
     */
    public static function find_zone(string $host, string $token = ''): array {
        if (filter_var($host, FILTER_VALIDATE_IP) || strpos($host, '.') === false) {
            return [
                'ok'      => false,
                /* translators: %s: hostname */
                'message' => sprintf(\__('Cloudflare zones need a public domain name, and this site\'s address (%s) isn\'t one. Connect from the live site instead.', 'kitgenix-captcha-for-cloudflare-turnstile'), $host),
            ];
        }
        $labels = explode('.', $host);
        $last   = null;
        while (count($labels) >= 2) {
            $name = implode('.', $labels);
            $res  = self::request('GET', '/zones', null, [ 'name' => $name, 'per_page' => '5' ], $token);
            $last = $res;
            if (!$res['ok']) {
                if (in_array($res['status'], [ 401, 403 ], true)) {
                    return [ 'ok' => false, 'message' => \__('Cloudflare rejected the token (it is invalid, expired, or lacks Zone → Zone → Read).', 'kitgenix-captcha-for-cloudflare-turnstile') . ' ' . self::error_text($res) ];
                }
                return [ 'ok' => false, 'message' => self::error_text($res) ];
            }
            foreach ((array) $res['result'] as $z) {
                if (is_array($z) && strtolower((string) ($z['name'] ?? '')) === $name) {
                    return [
                        'ok'         => true,
                        'message'    => '',
                        'zone_id'    => (string) $z['id'],
                        'zone_name'  => (string) $z['name'],
                        'account_id' => (string) ($z['account']['id'] ?? ''),
                        'plan'       => (string) ($z['plan']['name'] ?? ''),
                    ];
                }
            }
            array_shift($labels);
        }
        return [
            'ok'      => false,
            /* translators: %s: hostname */
            'message' => sprintf(\__('No Cloudflare zone for %s is visible to this token. Check the token is scoped to the right zone.', 'kitgenix-captcha-for-cloudflare-turnstile'), $host),
        ];
    }

    /**
     * Store a token (encrypted) and the zone it resolved to.
     *
     * @param array{zone_id:string,zone_name:string,account_id?:string,plan?:string} $zone
     */
    public static function save_connection(string $token, array $zone): void {
        $changes = [
            'zone_id'      => $zone['zone_id'],
            'zone_name'    => $zone['zone_name'],
            'account_id'   => (string) ($zone['account_id'] ?? ''),
            'plan'         => (string) ($zone['plan'] ?? ''),
            'connected_at' => time(),
        ];
        if ($token !== '' && !in_array(self::token_source(), [ 'constant', 'env' ], true)) {
            $changes['token'] = Security_Settings::encrypt($token);
        }
        self::update_state($changes);
        Security_Dashboard::flush_cache();
    }

    public static function disconnect(): void {
        $s = self::state();
        // Keep the record of deployed edge rules so they can still be rolled back
        // after reconnecting.
        \update_option(self::OPTION, [ 'edge_rules' => $s['edge_rules'] ?? [] ], false);
        Security_Dashboard::flush_cache();
    }
}
