<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Integrations\Community;

use KitgenixCaptchaForCloudflareTurnstile\Core\Turnstile_Validator;
use KitgenixCaptchaForCloudflareTurnstile\Core\Whitelist;

defined( 'ABSPATH' ) || exit;

final class WpDiscuz {
    public static function init(): void {
        if ( Whitelist::is_whitelisted() ) {
            return;
        }

        $settings = self::get_settings();
        if ( empty( $settings['enable_wpdiscuz'] ) ) {
            return;
        }

        \add_action( 'wpdiscuz_submit_button_before', [ __CLASS__, 'render_widget' ], 10, 3 );

        // wpDiscuz posts comments to admin-ajax (action wpdAddComment) and fires
        // `wpdiscuz_before_wp_new_comment` just before it inserts the comment
        // (wpDiscuz 7.x). `wpdiscuz_before_comment_post` is kept for older
        // releases; validate_submission() only runs once per request either way.
        \add_action( 'wpdiscuz_before_wp_new_comment', [ __CLASS__, 'validate_submission' ], 10 );
        \add_action( 'wpdiscuz_before_comment_post', [ __CLASS__, 'validate_submission' ], 10 );
    }

    public static function render_widget( $current_user, $unique_id, $is_main_form ): void {
        $settings = self::get_settings();
        $site_key = $settings['site_key'] ?? '';
        if ( $site_key === '' ) {
            echo '<p class="kitgenix-captcha-for-cloudflare-turnstile-warning">'
                . \esc_html__( 'Cloudflare Turnstile site key is missing. Please configure it in plugin settings.', 'kitgenix-captcha-for-cloudflare-turnstile' )
                . '</p>';
            return;
        }

        \wp_nonce_field(
            'kitgenix_captcha_for_cloudflare_turnstile_action',
            'kitgenix_captcha_for_cloudflare_turnstile_nonce'
        );

        echo '<input type="hidden" name="cf-turnstile-response" value="" />';
        echo \KitgenixCaptchaForCloudflareTurnstile\Core\Script_Handler::render_honeypot_field(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped markup from Script_Handler.
        echo '<div class="cf-turnstile kitgenix-ts-wpdiscuz" style="display:flex;justify-content:flex-start;margin:10px 0;"'
            . \KitgenixCaptchaForCloudflareTurnstile\Core\Script_Handler::get_widget_data_attributes( 'wpdiscuz', $site_key ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped markup from Script_Handler.
            . ' data-kitgenix-captcha-for-cloudflare-turnstile-owner="wpdiscuz"></div>';
    }

    public static function validate_submission(): void {
        static $validated = false;
        if ( $validated ) {
            return;
        }
        $validated = true;

        if ( self::request_method() !== 'POST' || Whitelist::is_whitelisted() ) {
            return;
        }

        if ( Turnstile_Validator::is_valid_submission( true, 'wpdiscuz' ) ) {
            return;
        }

        // wpDiscuz submits over AJAX and shows `data.error` from a JSON error
        // response in its own comment-form message area.
        if ( \function_exists( 'wp_doing_ajax' ) && \wp_doing_ajax() ) {
            \wp_send_json_error( [
                'errorCode' => 'kitgenix_turnstile_failed',
                'error'     => Turnstile_Validator::get_error_message( 'wpdiscuz' ),
            ] );
        }

        \wp_die(
            \esc_html( Turnstile_Validator::get_error_message( 'wpdiscuz' ) ),
            \esc_html__( 'Comment submission blocked', 'kitgenix-captcha-for-cloudflare-turnstile' ),
            [
                'response'  => 403,
                'back_link' => true,
            ]
        );
    }

    private static function request_method(): string {
        $method = isset( $_SERVER['REQUEST_METHOD'] )
            ? \sanitize_text_field( \wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
            : '';

        return strtoupper( $method ?: 'GET' );
    }

    private static function get_settings(): array {
        $settings = \get_option( 'kitgenix_captcha_for_cloudflare_turnstile_settings', [] );
        return is_array( $settings ) ? $settings : [];
    }
}