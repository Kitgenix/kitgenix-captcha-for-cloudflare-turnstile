<?php
/**
 * Plugin Name:       Kitgenix CAPTCHA for Cloudflare Turnstile
 * Plugin URI:        https://wordpress.org/plugins/kitgenix-captcha-for-cloudflare-turnstile/
 * Author Plugin URI: https://kitgenix.com/plugins/kitgenix-captcha-for-cloudflare-turnstile
 * Documentation URI: https://kitgenix.com/plugins/kitgenix-captcha-for-cloudflare-turnstile/documentation
 * Support URI:       https://wordpress.org/support/plugin/kitgenix-captcha-for-cloudflare-turnstile/
 * Author Support URI: https://kitgenix.com/plugins/kitgenix-captcha-for-cloudflare-turnstile/support
 * Feature Request URI: https://kitgenix.com/plugins/kitgenix-captcha-for-cloudflare-turnstile/feature-request
 * Description:       Add Cloudflare Turnstile CAPTCHA to WordPress, WooCommerce, Elementor, and popular form plugins with privacy-first server-side verification.
 * Version:           2.3.0
 * Requires at least: 6.0
 * Requires PHP:      8.2
 * Author:            Kitgenix
 * Author URI:        https://kitgenix.com/
 * Donate link:       https://www.paypal.com/donate/?hosted_button_id=KALF36K6JJ9B2
 * License:           GPLv3 or later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       kitgenix-captcha-for-cloudflare-turnstile
 * Domain Path:       /languages
 */

defined('ABSPATH') || exit;

// Shared Kitgenix admin: the Kitgenix menu, the hub page and the shared admin UI
// strings. The newest copy among active Kitgenix plugins is the one that loads.
require_once __DIR__ . '/includes/kitgenix-hub.php';

if ( ! function_exists( 'kitgenix_captcha_for_cloudflare_turnstile_register_icons' ) ) {
    /**
     * Register this plugin's brand icon with WordPress 7.1's Icon Registration API
     * (wp_register_icon_collection()/wp_register_icon()), so it is discoverable via
     * wp_get_icon('kitgenix/mark') and the /wp-json/wp/v2/icons REST endpoint.
     *
     * This is unrelated to the wp-admin top-level menu icon (add_menu_page()'s
     * icon_url argument still only accepts a dashicon class, a URL, or a base64
     * data: URI – the Icon API does not feed into it), so the menu icon above keeps
     * using kitgenix_hub_menu_icon() (includes/kitgenix-hub-core.php), on every supported WP version.
     */
    function kitgenix_captcha_for_cloudflare_turnstile_register_icons(): void {
        if ( ! function_exists( 'wp_register_icon_collection' ) || ! function_exists( 'wp_register_icon' ) ) {
            return;
        }

        // Several Kitgenix plugins share this same collection/icon slug; only
        // the first one to run on `init` should register it, or every other
        // active Kitgenix plugin triggers an "already registered" notice.
        if ( ! WP_Icon_Collections_Registry::get_instance()->is_registered( 'kitgenix' ) ) {
            wp_register_icon_collection(
                'kitgenix',
                [
                    'label'       => __( 'Kitgenix', 'kitgenix-captcha-for-cloudflare-turnstile' ),
                    'description' => __( 'Brand icons shared across Kitgenix plugins.', 'kitgenix-captcha-for-cloudflare-turnstile' ),
                ]
            );
        }

        $icon_path = dirname( __FILE__ ) . '/assets/images/logos/kitgenix-wordpress-admin-menu-favicon.svg';
        if ( is_readable( $icon_path ) && ! WP_Icons_Registry::get_instance()->is_registered( 'kitgenix/mark' ) ) {
            wp_register_icon(
                'kitgenix/mark',
                [
                    'label'     => __( 'Kitgenix', 'kitgenix-captcha-for-cloudflare-turnstile' ),
                    'file_path' => $icon_path,
                ]
            );
        }
    }
}
add_action( 'init', 'kitgenix_captcha_for_cloudflare_turnstile_register_icons' );

if ( ! function_exists( 'kitgenix_turnstile_register_admin_ui_style' ) ) {
    function kitgenix_turnstile_register_admin_ui_style(): void {
        if ( ! is_admin() ) {
            return;
        }

        if ( function_exists( 'wp_style_is' ) && wp_style_is( 'kitgenix-captcha-for-cloudflare-turnstile-admin-ui', 'registered' ) ) {
            return;
        }

        $ver      = defined( 'KITGENIX_CAPTCHA_FOR_CLOUDFLARE_TURNSTILE_VERSION' ) ? (string) KITGENIX_CAPTCHA_FOR_CLOUDFLARE_TURNSTILE_VERSION : '2.3.0';
        $css_file = plugin_dir_path( __FILE__ ) . 'assets/css/kitgenix-admin-ui.css';
        $css_ver  = file_exists( $css_file ) ? (string) filemtime( $css_file ) : $ver;

        wp_register_style( 'kitgenix-captcha-for-cloudflare-turnstile-admin-ui', plugins_url( 'assets/css/kitgenix-admin-ui.css', __FILE__ ), [], $css_ver );
    }
}
add_action( 'admin_enqueue_scripts', 'kitgenix_turnstile_register_admin_ui_style', 5 );

/**
 * Constants (guarded)
 */
if ( ! defined('KitgenixCaptchaForCloudflareTurnstile_Version') ) {
    define('KitgenixCaptchaForCloudflareTurnstile_Version', '2.3.0');
}

// Also expose a conventional uppercase version constant for shared Kitgenix hub assets.
if ( ! defined( 'KITGENIX_CAPTCHA_FOR_CLOUDFLARE_TURNSTILE_VERSION' ) ) {
    define( 'KITGENIX_CAPTCHA_FOR_CLOUDFLARE_TURNSTILE_VERSION', KitgenixCaptchaForCloudflareTurnstile_Version );
}
if ( ! defined('KitgenixCaptchaForCloudflareTurnstile_File') ) {
    define('KitgenixCaptchaForCloudflareTurnstile_File', __FILE__);
}
if ( ! defined('KitgenixCaptchaForCloudflareTurnstile_Path') ) {
    define('KitgenixCaptchaForCloudflareTurnstile_Path', plugin_dir_path(__FILE__));
}
if ( ! defined('KitgenixCaptchaForCloudflareTurnstile_URL') ) {
    define('KitgenixCaptchaForCloudflareTurnstile_URL', plugin_dir_url(__FILE__));
}
if ( ! defined('KitgenixCaptchaForCloudflareTurnstile_Includes_Path') ) {
    define('KitgenixCaptchaForCloudflareTurnstile_Includes_Path', KitgenixCaptchaForCloudflareTurnstile_Path . 'includes/');
}
if ( ! defined('KitgenixCaptchaForCloudflareTurnstile_Assets_URL') ) {
    define('KitgenixCaptchaForCloudflareTurnstile_Assets_URL', KitgenixCaptchaForCloudflareTurnstile_URL . 'assets/');
}

/**
 * Declare WooCommerce High-Performance Order Storage (HPOS / custom_order_tables)
 * compatibility. The only place this plugin touches order data is
 * WooCommerce::annotate_blocks_order(), which reads/writes exclusively through WC_Order's
 * own CRUD API (update_meta_data()/save()) – never direct $wpdb/postmeta queries – so it
 * works unmodified whether orders are stored in wp_posts or HPOS's custom tables.
 */
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'cart_checkout_blocks',
            __FILE__,
            true
        );
    }
} );

/**
 * Requires
 */
require_once KitgenixCaptchaForCloudflareTurnstile_Includes_Path . 'core/class-turnstile-loader.php';
require_once KitgenixCaptchaForCloudflareTurnstile_Includes_Path . 'core/class-security-settings.php';
require_once KitgenixCaptchaForCloudflareTurnstile_Includes_Path . 'functions-public-api.php';
require_once KitgenixCaptchaForCloudflareTurnstile_Includes_Path . 'core/class-setup-verification.php';
require_once KitgenixCaptchaForCloudflareTurnstile_Includes_Path . 'core/class-settings-overrides.php';
require_once KitgenixCaptchaForCloudflareTurnstile_Includes_Path . 'admin/class-admin-options.php';
require_once KitgenixCaptchaForCloudflareTurnstile_Includes_Path . 'admin/class-settings-transfer.php';
require_once KitgenixCaptchaForCloudflareTurnstile_Includes_Path . 'admin/class-settings-ui.php';

/**
 * Admin boot (menus/options)
 */
KitgenixCaptchaForCloudflareTurnstile\Core\Setup_Verification::init();
KitgenixCaptchaForCloudflareTurnstile\Core\Settings_Overrides::init();
KitgenixCaptchaForCloudflareTurnstile\Admin\Admin_Options::init();
KitgenixCaptchaForCloudflareTurnstile\Admin\Settings_Transfer::init();
KitgenixCaptchaForCloudflareTurnstile\Admin\Settings_UI::init();

// Translations are loaded automatically by WordPress.org; no manual call required.

/**
 * Initialize Plugin (after all plugins loaded)
 */
add_action('plugins_loaded', 'kitgenix_captcha_for_cloudflare_turnstile_init_plugin');
function kitgenix_captcha_for_cloudflare_turnstile_init_plugin() {
    if ( class_exists('KitgenixCaptchaForCloudflareTurnstile\\Core\\Turnstile_Loader') ) {
        \KitgenixCaptchaForCloudflareTurnstile\Core\Turnstile_Loader::init();
        return;
    }

    // Fail loudly in admin so issues are visible
    if ( is_admin() ) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>'
                . esc_html__( 'Kitgenix Turnstile: core loader not found. Please reinstall the plugin.', 'kitgenix-captcha-for-cloudflare-turnstile' )
                . '</p></div>';
        });
    }
}

/**
 * Activation: environment checks + post-activation redirect flag
 */
register_activation_hook(__FILE__, 'kitgenix_captcha_for_cloudflare_turnstile_activate_plugin');
function kitgenix_captcha_for_cloudflare_turnstile_activate_plugin() {
    $min_php = '8.2';
    $min_wp  = '5.0';

    if ( version_compare(PHP_VERSION, $min_php, '<') || version_compare(get_bloginfo('version'), $min_wp, '<') ) {
        deactivate_plugins(plugin_basename(__FILE__));
        $msg = sprintf(
            /* translators: 1: PHP version, 2: WordPress version */
            esc_html__( 'Kitgenix Turnstile requires PHP %1$s+ and WordPress %2$s+.', 'kitgenix-captcha-for-cloudflare-turnstile' ),
            esc_html($min_php),
            esc_html($min_wp)
        );
        wp_die(
            esc_html( $msg ),
            esc_html__( 'Plugin Activation Error', 'kitgenix-captcha-for-cloudflare-turnstile' ),
            ['back_link' => true]
        );
    }

    set_transient('kitgenix_captcha_for_cloudflare_turnstile_do_activation_redirect', 1, 30);
}

/**
 * Perform the activation redirect once
 */
add_action('admin_init', function () {
    if ( ! get_transient('kitgenix_captcha_for_cloudflare_turnstile_do_activation_redirect') ) {
        return;
    }
    delete_transient('kitgenix_captcha_for_cloudflare_turnstile_do_activation_redirect');

    // If bulk-activated, don't redirect.
    if ( isset($_GET['activate-multi']) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return;
    }

    $slug   = 'kitgenix-captcha-for-cloudflare-turnstile';
    $target = admin_url('admin.php?page=' . $slug);

    wp_safe_redirect( esc_url_raw( $target ) );
    exit;
});

/**
 * Deactivation
 */
register_deactivation_hook(__FILE__, 'kitgenix_captcha_for_cloudflare_turnstile_deactivate_plugin');
function kitgenix_captcha_for_cloudflare_turnstile_deactivate_plugin() {
    delete_transient('kitgenix_captcha_for_cloudflare_turnstile_do_activation_redirect');
    wp_clear_scheduled_hook('kitgenix_turnstile_prune_event_log');
    // Cached Cloudflare dashboard data is cheap to rebuild; don't leave it behind.
    delete_transient('kitgenix_turnstile_cf_dash_24h');
    delete_transient('kitgenix_turnstile_cf_dash_7d');
}

/**
 * Uninstall
 *
 * Note: If uninstall.php exists, WordPress will run it INSTEAD of this hook.
 */
register_uninstall_hook(__FILE__, 'kitgenix_captcha_for_cloudflare_turnstile_uninstall_plugin');
function kitgenix_captcha_for_cloudflare_turnstile_uninstall_plugin() {
    $uninstall = KitgenixCaptchaForCloudflareTurnstile_Path . 'uninstall.php';
    if ( file_exists($uninstall) ) {
        include $uninstall; // uninstall.php should check defined('WP_UNINSTALL_PLUGIN')
    }
}

/**
 * “Settings” link on the Plugins screen
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function (array $links): array {
    $slug = 'kitgenix-captcha-for-cloudflare-turnstile';
    $url  = admin_url('admin.php?page=' . $slug);
    $links[] = '<a href="' . esc_url($url) . '">' . esc_html__( 'Settings', 'kitgenix-captcha-for-cloudflare-turnstile' ) . '</a>';
    return $links;
});
