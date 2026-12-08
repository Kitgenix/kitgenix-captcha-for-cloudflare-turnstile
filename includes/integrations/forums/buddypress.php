<?php
namespace KitgenixCaptchaForCloudflareTurnstile\Integrations\Forums;

use KitgenixCaptchaForCloudflareTurnstile\Core\Turnstile_Validator;
use KitgenixCaptchaForCloudflareTurnstile\Core\Whitelist;

defined('ABSPATH') || exit;

class BuddyPress {

    public static function init() {
        if ( Whitelist::is_whitelisted() ) {
            return;
        }

        $settings = function_exists('get_option') ? (array) get_option('kitgenix_captcha_for_cloudflare_turnstile_settings', []) : [];
        if ( empty($settings['enable_buddypress']) ) {
            return;
        }

        if ( ! defined('BP_VERSION') ) {
            return;
        }

        // Render widget on BuddyPress registration forms
        add_action( 'bp_before_registration_submit_buttons', [ __CLASS__, 'render_widget' ] );

        // Also render on Activity post forms (activity stream / post update box).
        // Attach only to the "before" hook so the widget appears above the "Post Update" button
        // and to avoid duplicate insertions from multiple hook points.
        add_action( 'bp_before_activity_post_form', [ __CLASS__, 'render_widget' ] );

        // Validate registration submissions (server-side)
        add_action( 'bp_actions', [ __CLASS__, 'maybe_validate_registration' ], 1 );

        // Validate activity "Post Update" submissions. BuddyPress posts these to
        // admin-ajax (action=post_update, logged-in members only); public.js adds the
        // Turnstile token and nonce to that request. Priority 1 runs before BuddyPress's
        // own handler (priority 10), so a failed check never creates the activity.
        add_action( 'wp_ajax_post_update', [ __CLASS__, 'validate_activity_update' ], 1 );

        // Activity replies (comments on an activity or on another reply). Both template
        // packs fire bp_activity_entry_comments inside every reply form (Nouveau right
        // after the Post button, Legacy at the end of the form). One form is printed per
        // activity, so this outputs an inert placeholder rather than a live widget;
        // public.js renders it only when the member opens that form, instead of loading
        // one Cloudflare iframe per activity in the stream.
        add_action( 'bp_activity_entry_comments', [ __CLASS__, 'render_comment_widget' ] );

        // Reply submissions: admin-ajax (action=new_activity_comment), checked before
        // BuddyPress's own handler at priority 10, so a failed check never saves the reply.
        add_action( 'wp_ajax_new_activity_comment', [ __CLASS__, 'validate_activity_comment' ], 1 );

        // Non-AJAX fallbacks: the reply and "Post Update" forms also post straight to
        // /activity/reply/ and /activity/post/, which BuddyPress handles on bp_actions.
        // Without this a bot could skip the AJAX check by posting there instead.
        add_action( 'bp_actions', [ __CLASS__, 'maybe_validate_activity_form' ], 1 );
    }

    /**
     * Reject an activity update that did not pass Turnstile, in the reply format the
     * active BuddyPress template pack's script displays.
     */
    public static function validate_activity_update() {
        if ( Turnstile_Validator::is_valid_submission( true, 'buddypress' ) ) {
            return;
        }

        $message = Turnstile_Validator::get_error_message( 'buddypress' );

        // BP Nouveau (default template pack): bp.ajax shows response.message on failure.
        if ( function_exists( 'bp_nouveau' ) ) {
            wp_send_json_error( [ 'message' => $message ] );
        }

        // BP Legacy: its script treats a reply starting with "-1" as an error and shows
        // the markup that follows.
        self::legacy_ajax_error( $message );
    }

    /**
     * Reject an activity reply that did not pass Turnstile, in the reply format the
     * active BuddyPress template pack's script displays.
     */
    public static function validate_activity_comment() {
        if ( Turnstile_Validator::is_valid_submission( true, 'buddypress' ) ) {
            return;
        }

        $message = Turnstile_Validator::get_error_message( 'buddypress' );

        // BP Nouveau appends response.data.feedback (HTML) to the reply form on failure.
        if ( function_exists( 'bp_nouveau' ) ) {
            wp_send_json_error(
                [
                    'feedback' => '<div class="bp-feedback bp-messages error">' . esc_html( $message ) . '</div>',
                ]
            );
        }

        self::legacy_ajax_error( $message );
    }

    /**
     * BP Legacy's activity scripts treat a reply starting with "-1" as an error and
     * insert the markup that follows.
     */
    private static function legacy_ajax_error( string $message ) {
        wp_die( '-1<div id="message" class="error bp-ajax-message"><p>' . esc_html( $message ) . '</p></div>' );
    }

    /**
     * Placeholder for the Turnstile widget inside an activity reply form. It carries the
     * widget's settings but not the `cf-turnstile` class, so it isn't rendered with the
     * rest of the page; public.js turns it into a widget when the form is opened.
     */
    public static function render_comment_widget() {
        if ( ! is_user_logged_in() ) {
            return;
        }

        $settings = function_exists('get_option') ? (array) get_option('kitgenix_captcha_for_cloudflare_turnstile_settings', []) : [];
        $site_key = $settings['site_key'] ?? '';
        if ( ! $site_key ) {
            return;
        }

        // A form is printed per activity, so no id attributes here (wp_nonce_field() would
        // repeat the same id on every form).
        echo '<input type="hidden" name="kitgenix_captcha_for_cloudflare_turnstile_nonce" value="' . esc_attr( wp_create_nonce( 'kitgenix_captcha_for_cloudflare_turnstile_action' ) ) . '" />';
        echo '<input type="hidden" name="cf-turnstile-response" value="" />';

        echo '<div class="kitgenix-captcha-for-cloudflare-turnstile-bp-comment"'
            . \KitgenixCaptchaForCloudflareTurnstile\Core\Script_Handler::get_widget_data_attributes( 'buddypress', $site_key ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped markup from Script_Handler.
            . ' data-placement="buddypress-activity-comment"'
            . '></div>';
    }

    /**
     * Check the non-AJAX activity forms: replies posted to /activity/reply/ and updates
     * posted to /activity/post/. Runs before BuddyPress's own handlers on bp_actions.
     */
    public static function maybe_validate_activity_form() {
        if ( self::request_method() !== 'POST' || ! is_user_logged_in() ) {
            return;
        }

        if ( ! function_exists( 'bp_is_activity_component' ) || ! bp_is_activity_component() ) {
            return;
        }

        if ( ! bp_is_current_action( 'reply' ) && ! bp_is_current_action( 'post' ) ) {
            return;
        }

        if ( Turnstile_Validator::is_valid_submission( true, 'buddypress' ) ) {
            return;
        }

        if ( function_exists( 'bp_core_add_message' ) ) {
            bp_core_add_message( Turnstile_Validator::get_error_message( 'buddypress' ), 'error' );
        }

        $redirect = wp_get_referer() ?: ( function_exists( 'bp_get_activity_directory_permalink' ) ? bp_get_activity_directory_permalink() : home_url() );
        if ( function_exists( 'bp_core_redirect' ) ) {
            bp_core_redirect( $redirect );
        } else {
            wp_safe_redirect( $redirect );
            exit;
        }
    }

    public static function render_widget() {
        $settings = function_exists('get_option') ? (array) get_option('kitgenix_captcha_for_cloudflare_turnstile_settings', []) : [];
        $site_key = $settings['site_key'] ?? '';
        if ( ! $site_key ) {
            echo '<p class="kitgenix-captcha-for-cloudflare-turnstile-warning">' . esc_html__( 'Cloudflare Turnstile site key is missing. Please configure it in plugin settings.', 'kitgenix-captcha-for-cloudflare-turnstile' ) . '</p>';
            return;
        }

        if ( function_exists('wp_nonce_field') ) {
            wp_nonce_field( 'kitgenix_captcha_for_cloudflare_turnstile_action', 'kitgenix_captcha_for_cloudflare_turnstile_nonce' );
        }

        echo '<input type="hidden" name="cf-turnstile-response" value="" />';
        echo \KitgenixCaptchaForCloudflareTurnstile\Core\Script_Handler::render_honeypot_field(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped markup from Script_Handler.

        // Default to left-aligned so the activity stream widget matches other forms
        $inline_style = (string) apply_filters( 'kitgenix_turnstile_inline_style', 'display: flex; justify-content: flex-start;', 'buddypress' );

          // Mark this container so our JS can relocate it to just before the Post Update button
          echo '<div class="cf-turnstile"'
              . \KitgenixCaptchaForCloudflareTurnstile\Core\Script_Handler::get_widget_data_attributes( 'buddypress', $site_key ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped markup from Script_Handler.
              . ' data-placement="buddypress-post-update"'
              . '></div>';
    }

    public static function maybe_validate_registration() {
        if ( self::request_method() !== 'POST' ) {
            return;
        }

        if ( function_exists('bp_is_register_page') && ! bp_is_register_page() ) {
            return;
        }

        if ( ! Turnstile_Validator::is_valid_submission( true, 'buddypress' ) ) {
            $message = Turnstile_Validator::get_error_message( 'buddypress' );
            if ( function_exists('bp_core_add_message') ) {
                bp_core_add_message( $message, 'error' );
            }

            $redirect = wp_get_referer() ?: home_url();
            if ( function_exists('bp_core_redirect') ) {
                bp_core_redirect( $redirect );
            } else {
                wp_safe_redirect( $redirect );
                exit;
            }
        }
    }

    private static function request_method(): string {
        $method = isset($_SERVER['REQUEST_METHOD'])
            ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
            : '';
        return strtoupper( $method ?: 'GET' );
    }
}

