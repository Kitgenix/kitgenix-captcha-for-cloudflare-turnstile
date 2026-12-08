<?php
/**
 * Public API for other plugins (Kitgenix ecosystem).
 *
 * Sister plugins (Order Tracking's public lookup, Document Manager's gated
 * downloads, Affiliate Link Manager's geo-targeting, …) can reuse this plugin's
 * trusted-IP resolution, country lookup, risk assessment, spam scoring and
 * Turnstile verification instead of re-implementing them.
 *
 * Always guard calls with function_exists() so your plugin keeps working when
 * this one isn't active:
 *
 *     if ( function_exists( 'kitgenix_turnstile_is_request_risky' ) && kitgenix_turnstile_is_request_risky() ) { … }
 *
 * @package Kitgenix CAPTCHA for Cloudflare Turnstile
 */

defined('ABSPATH') || exit;

use KitgenixCaptchaForCloudflareTurnstile\Core\Client_IP;
use KitgenixCaptchaForCloudflareTurnstile\Core\Risk_Engine;
use KitgenixCaptchaForCloudflareTurnstile\Core\Script_Handler;
use KitgenixCaptchaForCloudflareTurnstile\Core\Spam_Guard;
use KitgenixCaptchaForCloudflareTurnstile\Core\Turnstile_Validator;

if (!function_exists('kitgenix_turnstile_api_version')) {
    /**
     * API version, bumped when a function's contract changes.
     */
    function kitgenix_turnstile_api_version(): string {
        return '1.0';
    }
}

if (!function_exists('kitgenix_turnstile_is_ready')) {
    /**
     * True when the plugin is loaded and has a Site Key + Secret Key.
     */
    function kitgenix_turnstile_is_ready(): bool {
        $s = (array) get_option('kitgenix_captcha_for_cloudflare_turnstile_settings', []);
        return class_exists(Turnstile_Validator::class) && !empty($s['site_key']) && !empty($s['secret_key']);
    }
}

if (!function_exists('kitgenix_turnstile_get_client_ip')) {
    /**
     * The visitor's IP, honouring the plugin's trusted-proxy / Cloudflare settings
     * (CF-Connecting-IP is only believed when the request really came through a
     * trusted proxy).
     */
    function kitgenix_turnstile_get_client_ip(): string {
        return class_exists(Client_IP::class) ? Client_IP::get() : (isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '');
    }
}

if (!function_exists('kitgenix_turnstile_get_country')) {
    /**
     * Visitor country (ISO 3166-1 alpha-2) from Cloudflare's CF-IPCountry header,
     * only when proxy headers are trusted. '' when unknown; 'T1' for Tor.
     */
    function kitgenix_turnstile_get_country(): string {
        return class_exists(Client_IP::class) ? Client_IP::get_country() : '';
    }
}

if (!function_exists('kitgenix_turnstile_assess_request')) {
    /**
     * Risk assessment for the current request.
     *
     * Works even when the adaptive challenge feature itself is switched off – the
     * score is always computed from the same signals.
     *
     * @param array $context Optional: 'integration' => your feature key.
     * @return array{score:int,level:string,signals:array<string,int>,country:string,trusted:bool}
     *         level: low | medium | high | block
     */
    function kitgenix_turnstile_assess_request(array $context = []): array {
        if (!class_exists(Risk_Engine::class)) {
            return [ 'score' => 0, 'level' => 'low', 'signals' => [], 'country' => '', 'trusted' => false ];
        }
        $a = Risk_Engine::assess($context);
        return [
            'score'   => $a['score'],
            'level'   => $a['level'],
            'signals' => $a['signals'],
            'country' => $a['country'],
            'trusted' => $a['trusted'],
        ];
    }
}

if (!function_exists('kitgenix_turnstile_is_request_risky')) {
    /**
     * Shortcut: is the current request at or above the "high" threshold
     * (or a custom 0–100 threshold)?
     */
    function kitgenix_turnstile_is_request_risky(?int $threshold = null): bool {
        $a = kitgenix_turnstile_assess_request();
        if ($threshold !== null) {
            return $a['score'] >= $threshold;
        }
        return in_array($a['level'], [ 'high', 'block' ], true);
    }
}

if (!function_exists('kitgenix_turnstile_verify')) {
    /**
     * Verify a Turnstile token server-side (Cloudflare siteverify + replay
     * protection, honeypot, adaptive risk and spam layers).
     *
     * @param string|null $token   Token; null reads cf-turnstile-response from the request.
     * @param string      $context Your feature key, shown in the plugin's log (e.g. 'order-tracking-lookup').
     */
    function kitgenix_turnstile_verify(?string $token = null, string $context = 'kitgenix-ecosystem'): bool {
        if (!class_exists(Turnstile_Validator::class)) {
            return true; // fail open when the plugin isn't loaded
        }
        if ($token === null) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the token is verified with Cloudflare.
            $token = isset($_POST['cf-turnstile-response']) ? sanitize_text_field(wp_unslash($_POST['cf-turnstile-response'])) : '';
        }
        return Turnstile_Validator::validate_token($token, sanitize_key($context) ?: 'kitgenix-ecosystem');
    }
}

if (!function_exists('kitgenix_turnstile_last_error')) {
    /**
     * Friendly message for the last failed verification.
     */
    function kitgenix_turnstile_last_error(): string {
        return class_exists(Turnstile_Validator::class) ? Turnstile_Validator::get_last_error_message() : '';
    }
}

if (!function_exists('kitgenix_turnstile_render_widget')) {
    /**
     * Markup for a Turnstile widget (container + honeypot), enqueuing the scripts.
     * Pair it with kitgenix_turnstile_verify() on submit.
     */
    function kitgenix_turnstile_render_widget(string $context = 'kitgenix-ecosystem'): string {
        if (!kitgenix_turnstile_is_ready() || !class_exists(Script_Handler::class)) {
            return '';
        }
        if (method_exists(Script_Handler::class, 'enqueue_public_assets')) {
            Script_Handler::enqueue_public_assets();
        }
        $s    = (array) get_option('kitgenix_captcha_for_cloudflare_turnstile_settings', []);
        $html = '<div class="cf-turnstile" data-kitgenix-context="' . esc_attr(sanitize_key($context)) . '"'
            . Script_Handler::get_widget_data_attributes('general', (string) $s['site_key']) . '></div>';
        $html .= Script_Handler::render_honeypot_field();
        $html .= wp_nonce_field('kitgenix_captcha_for_cloudflare_turnstile_action', 'kitgenix_captcha_for_cloudflare_turnstile_nonce', false, false);
        return $html;
    }
}

if (!function_exists('kitgenix_turnstile_check_spam')) {
    /**
     * Score submitted content with the content-spam layer (disposable email,
     * links, keywords, velocity, blocklist) – whatever the Content Spam mode is set to.
     *
     * @param array $fields Form fields.
     * @return array{spam:bool,reasons:string[]}
     */
    function kitgenix_turnstile_check_spam(array $fields): array {
        if (!class_exists(Spam_Guard::class)) {
            return [ 'spam' => false, 'reasons' => [] ];
        }
        $r = Spam_Guard::evaluate($fields);
        return [ 'spam' => $r['spam'], 'reasons' => $r['reasons'] ];
    }
}
