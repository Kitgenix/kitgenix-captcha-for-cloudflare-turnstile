<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Core\Cloudflare;

defined('ABSPATH') || exit;

/**
 * Cloudflare security dashboard data (roadmap §1).
 *
 * Pulls the zone's Security / Firewall Events from Cloudflare's GraphQL
 * Analytics API (available on every plan, including Free – retention and the
 * maximum query window vary by plan) and reduces it to what a WordPress admin
 * needs: totals, challenge pass/fail, blocks, top countries / ASNs / paths /
 * rule sources, an hourly series and the latest events. Cached for 5 minutes.
 */
class Security_Dashboard {

    private const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

    /**
     * @return array<string,int> Range key => seconds.
     */
    public static function ranges(): array {
        return [ '24h' => DAY_IN_SECONDS, '7d' => 7 * DAY_IN_SECONDS ];
    }

    public static function flush_cache(): void {
        foreach (array_keys(self::ranges()) as $r) {
            \delete_transient('kitgenix_turnstile_cf_dash_' . $r);
        }
    }

    public static function query(): string {
        $f = 'filter: { datetime_geq: $since, datetime_leq: $until }';
        return 'query KitgenixSecurity($zoneTag: string, $since: Time, $until: Time) {
  viewer {
    zones(filter: { zoneTag: $zoneTag }) {
      total: firewallEventsAdaptiveGroups(limit: 1, ' . $f . ') { count }
      byAction: firewallEventsAdaptiveGroups(limit: 25, ' . $f . ', orderBy: [count_DESC]) { count dimensions { action } }
      bySource: firewallEventsAdaptiveGroups(limit: 10, ' . $f . ', orderBy: [count_DESC]) { count dimensions { source } }
      byCountry: firewallEventsAdaptiveGroups(limit: 10, ' . $f . ', orderBy: [count_DESC]) { count dimensions { clientCountryName } }
      byAsn: firewallEventsAdaptiveGroups(limit: 10, ' . $f . ', orderBy: [count_DESC]) { count dimensions { clientAsn clientASNDescription } }
      byPath: firewallEventsAdaptiveGroups(limit: 10, ' . $f . ', orderBy: [count_DESC]) { count dimensions { clientRequestPath } }
      series: firewallEventsAdaptiveGroups(limit: 400, ' . $f . ', orderBy: [datetimeHour_ASC]) { count dimensions { datetimeHour } }
      recent: firewallEventsAdaptive(limit: 25, ' . $f . ', orderBy: [datetime_DESC]) { action source clientIP clientCountryName clientAsn clientRequestHTTPMethodName clientRequestPath datetime ruleId }
    }
  }
}';
    }

    /**
     * @return array{ok:bool,message?:string,range:string,fetched_at:int,cached?:bool,totals?:array<string,int>,actions?:array,sources?:array,countries?:array,asns?:array,paths?:array,series?:array,recent?:array}
     */
    public static function get(string $range = '24h', bool $force = false): array {
        $ranges = self::ranges();
        if (!isset($ranges[$range])) {
            $range = '24h';
        }
        if (!Cloudflare_Api::is_connected()) {
            return [ 'ok' => false, 'message' => \__('Connect a Cloudflare API token first.', 'kitgenix-captcha-for-cloudflare-turnstile'), 'range' => $range, 'fetched_at' => 0 ];
        }
        $key = 'kitgenix_turnstile_cf_dash_' . $range;
        if (!$force) {
            $cached = \get_transient($key);
            if (is_array($cached)) {
                $cached['cached'] = true;
                return $cached;
            }
        }

        $until = time();
        $since = $until - $ranges[$range];
        $res   = Cloudflare_Api::graphql(self::query(), [
            'zoneTag' => Cloudflare_Api::zone_id(),
            'since'   => gmdate('Y-m-d\TH:i:s\Z', $since),
            'until'   => gmdate('Y-m-d\TH:i:s\Z', $until),
        ]);
        if (!$res['ok']) {
            $msg = Cloudflare_Api::error_text($res);
            if (stripos($msg, 'limit') !== false || stripos($msg, 'time range') !== false || stripos($msg, 'too far') !== false) {
                $msg .= ' ' . \__('Your Cloudflare plan may not keep security events for this long – try the 24-hour view.', 'kitgenix-captcha-for-cloudflare-turnstile');
            } elseif (in_array($res['status'], [ 401, 403 ], true) || stripos($msg, 'authz') !== false || stripos($msg, 'not authorized') !== false) {
                $msg .= ' ' . \__('Make sure the token has Zone → Analytics → Read.', 'kitgenix-captcha-for-cloudflare-turnstile');
            }
            return [ 'ok' => false, 'message' => $msg, 'range' => $range, 'fetched_at' => time() ];
        }

        $zone = $res['result']['viewer']['zones'][0] ?? null;
        $data = self::reduce(is_array($zone) ? $zone : [], $since, $until, $range);
        \set_transient($key, $data, self::CACHE_TTL);
        return $data;
    }

    /**
     * Normalise an action name ("managed_challenge", "managedChallenge" → "managedchallenge").
     */
    private static function norm(string $action): string {
        return strtolower(preg_replace('/[^a-z]/i', '', $action));
    }

    /**
     * @return string blocked|challenged|solved|failed|other
     */
    public static function classify(string $action): string {
        $a = self::norm($action);
        if (strpos($a, 'failed') !== false) {
            return 'failed';
        }
        if (strpos($a, 'solved') !== false || strpos($a, 'bypassed') !== false || strpos($a, 'skipped') !== false) {
            return 'solved';
        }
        if (in_array($a, [ 'challenge', 'jschallenge', 'managedchallenge' ], true)) {
            return 'challenged';
        }
        if (in_array($a, [ 'block', 'connectionclose', 'drop' ], true)) {
            return 'blocked';
        }
        return 'other';
    }

    /**
     * Turn the raw GraphQL zone node into dashboard data (public for tests).
     *
     * @param array<string,mixed> $zone
     * @return array<string,mixed>
     */
    public static function reduce(array $zone, int $since, int $until, string $range): array {
        $count_of = static function ($rows, string $dim): array {
            $out = [];
            foreach ((array) $rows as $row) {
                $label = (string) ($row['dimensions'][$dim] ?? '');
                $out[] = [ 'label' => $label !== '' ? $label : '—', 'count' => (int) ($row['count'] ?? 0) ];
            }
            return $out;
        };

        $totals = [ 'events' => (int) ($zone['total'][0]['count'] ?? 0), 'blocked' => 0, 'challenged' => 0, 'solved' => 0, 'failed' => 0, 'other' => 0 ];
        $actions = [];
        foreach ((array) ($zone['byAction'] ?? []) as $row) {
            $action = (string) ($row['dimensions']['action'] ?? '');
            $n      = (int) ($row['count'] ?? 0);
            $totals[self::classify($action)] += $n;
            $actions[] = [ 'label' => $action, 'count' => $n, 'class' => self::classify($action) ];
        }
        // "Challenges issued" includes the ones that were later solved/failed.
        $issued = $totals['challenged'] + $totals['solved'] + $totals['failed'];
        $totals['challenge_issued']    = $issued;
        $totals['challenge_solve_pct'] = $issued > 0 ? (int) round(100 * $totals['solved'] / $issued) : 0;

        $asns = [];
        foreach ((array) ($zone['byAsn'] ?? []) as $row) {
            $asn  = (int) ($row['dimensions']['clientAsn'] ?? 0);
            $desc = (string) ($row['dimensions']['clientASNDescription'] ?? '');
            $asns[] = [ 'label' => ($asn ? 'AS' . $asn : '—') . ($desc !== '' ? ' · ' . $desc : ''), 'count' => (int) ($row['count'] ?? 0) ];
        }

        // Hourly series, zero-filled so gaps show as gaps rather than being skipped.
        $buckets = [];
        for ($t = $since - ($since % HOUR_IN_SECONDS); $t <= $until; $t += HOUR_IN_SECONDS) {
            $buckets[gmdate('Y-m-d\TH:00:00\Z', $t)] = 0;
        }
        foreach ((array) ($zone['series'] ?? []) as $row) {
            $k = (string) ($row['dimensions']['datetimeHour'] ?? '');
            $ts = strtotime($k);
            if ($ts !== false) {
                $k = gmdate('Y-m-d\TH:00:00\Z', $ts);
                if (array_key_exists($k, $buckets)) {
                    $buckets[$k] += (int) ($row['count'] ?? 0);
                }
            }
        }
        $series = [];
        foreach ($buckets as $k => $n) {
            $series[] = [ 't' => (int) strtotime($k), 'count' => $n ];
        }

        $recent = [];
        foreach ((array) ($zone['recent'] ?? []) as $e) {
            $recent[] = [
                'time'    => (int) strtotime((string) ($e['datetime'] ?? '')),
                'action'  => (string) ($e['action'] ?? ''),
                'class'   => self::classify((string) ($e['action'] ?? '')),
                'source'  => (string) ($e['source'] ?? ''),
                'ip'      => (string) ($e['clientIP'] ?? ''),
                'country' => (string) ($e['clientCountryName'] ?? ''),
                'asn'     => (int) ($e['clientAsn'] ?? 0),
                'method'  => (string) ($e['clientRequestHTTPMethodName'] ?? ''),
                'path'    => (string) ($e['clientRequestPath'] ?? ''),
                'rule'    => (string) ($e['ruleId'] ?? ''),
            ];
        }

        return [
            'ok'         => true,
            'range'      => $range,
            'fetched_at' => time(),
            'totals'     => $totals,
            'actions'    => $actions,
            'sources'    => $count_of($zone['bySource'] ?? [], 'source'),
            'countries'  => $count_of($zone['byCountry'] ?? [], 'clientCountryName'),
            'asns'       => $asns,
            'paths'      => $count_of($zone['byPath'] ?? [], 'clientRequestPath'),
            'series'     => $series,
            'recent'     => $recent,
        ];
    }
}
