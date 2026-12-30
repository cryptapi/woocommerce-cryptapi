<?php
/*
Plugin Name: CryptAPI – Crypto Payment Gateway for WooCommerce
Plugin URI: https://github.com/cryptapi/woocommerce-cryptapi
Description: Accept cryptocurrency payments on your WooCommerce website
Version: 6.0.1
Requires at least: 7.0
Tested up to: 7.2
WC requires at least: 11.2
WC tested up to: 11.4.1
Requires PHP: 7.4
Author: cryptapi
Author URI: https://cryptapi.io/
License: MIT
Text Domain: cryptapi
Domain Path: /languages
*/
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

define('CRYPTAPI_PLUGIN_VERSION', '6.0.1');
define('CRYPTAPI_PLUGIN_FILE', __FILE__);
define('CRYPTAPI_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('CRYPTAPI_PLUGIN_URL', plugin_dir_url(__FILE__));

spl_autoload_register(function ($class) {
    $prefix = 'CryptAPI\\';
    $base_dir = __DIR__ . '/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relative_class = substr($class, $len);

    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

    if (file_exists($file)) {
        require $file;
    }
});

add_action('init', function () {
    load_plugin_textdomain('cryptapi', false, dirname(plugin_basename(__FILE__)) . '/languages');
}, 1);

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            echo '<div class="error"><p><strong>' . sprintf(esc_html__('CryptAPI requires WooCommerce to be installed and active. You can download %s here.', 'cryptapi'), '<a href="https://woocommerce.com/" target="_blank">WooCommerce</a>') . '</strong></p></div>';
        });
        return;
    }

    if (!extension_loaded('bcmath')) {
        add_action('admin_notices', function () {
            echo '<div class="error"><p><strong>' . sprintf(esc_html__('CryptAPI requires PHP\'s BCMath extension. You can know more about it %s.', 'cryptapi'), '<a href="https://www.php.net/manual/en/book.bc.php" target="_blank">here</a>') . '</strong></p></div>';
        });
        return;
    }

    $register = new \CryptAPI\Register();
    $register->register();

    $initialize = new \CryptAPI\Initialize();
    $initialize->initialize();

    add_action('woocommerce_order_status_on-hold', [\CryptAPI\Controllers\WC_CryptAPI_Gateway::class, 'note_held_order'], 10, 2);

    // Instantiate the gateway on `init` (not `plugins_loaded`) so that __() calls
    // inside the constructor and init_form_fields() run after the textdomain is
    // available. WP 6.7+ refuses to JIT-load translations before `init`.
    add_action('init', function () {
        $gateway = new \CryptAPI\Controllers\WC_CryptAPI_Gateway();
        add_action('wp_enqueue_scripts', [$gateway, 'maybe_enqueue_receipt_styles']);
        add_action('wp_enqueue_scripts', [$gateway, 'maybe_enqueue_checkout_assets']);
        add_action('woocommerce_before_thankyou', [$gateway, 'prepare_early_thankyou'], 10, 1);
    }, 5);
});


add_filter('cron_schedules', function ($schedules) {
    // Frequent interval so the order-cancellation timeout (as short as 15 min)
    // is honoured promptly. The cron body is a single lightweight
    // wc_get_orders() query, so a 60s cadence is cheap.
    $schedules['cryptapi_interval'] = array(
        'interval' => 60,
        'display'  => esc_html__('CryptAPI Interval', 'cryptapi'),
    );

    return $schedules;
});

// "Update" on an order page opened before a payment would otherwise write the old values back.
add_filter('is_protected_meta', function ($protected, $meta_key) {
    return $protected || strpos((string) $meta_key, 'cryptapi_') === 0;
}, 10, 2);

register_activation_hook(__FILE__, function () {
    if (!wp_next_scheduled('cryptapi_cronjob')) {
        wp_schedule_event(time(), 'cryptapi_interval', 'cryptapi_cronjob');
    }
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('cryptapi_cronjob');
});

use Automattic\WooCommerce\Utilities\FeaturesUtil;
// Declare compatibility with WooCommerce features
add_action('before_woocommerce_init', function () {
    if (class_exists(FeaturesUtil::class)) {
        FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

// Register minimum endpoint to be used in the blocks

add_action('rest_api_init', function () {
    register_rest_route('cryptapi/v1', '/get-minimum', array(
        'methods' => 'POST',
        'callback' => 'cryptapi_get_minimum',
        'permission_callback' => 'cryptapi_verify_nonce',
    ));
    register_rest_route('cryptapi/v1', '/update-coin', array(
        'methods' => 'POST',
        'callback' => 'cryptapi_update_coin',
        'permission_callback' => 'cryptapi_verify_nonce',
    ));
});

function cryptapi_verify_nonce(WP_REST_Request $request) {
    // The wp_rest nonce is the real CSRF control here. The previous
    // Origin === home_url() check was dropped: it was spoofable (non-browser
    // clients set any Origin) and it broke sub-directory installs, where the
    // browser Origin (scheme+host, no path) never equals home_url().
    $nonce = $request->get_header('X-WP-Nonce');
    return (bool) wp_verify_nonce($nonce, 'wp_rest');
}

function cryptapi_get_minimum(WP_REST_Request $request) {
    $coin = sanitize_text_field($request->get_param('coin'));
    $fiat = sanitize_text_field($request->get_param('fiat'));
    $value = sanitize_text_field($request->get_param('value'));

    // Only allow currently-supported coins: $coin flows into an outbound API
    // URL path, so never forward an arbitrary caller-supplied string.
    if (!$coin || !array_key_exists($coin, \CryptAPI\Controllers\WC_CryptAPI_Gateway::load_coins())) {
        return new WP_REST_Response(['status' => 'error'], 400);
    }

    try {
        $convert = (float) \CryptAPI\Utils\Api::get_conversion($fiat, $coin, (string) $value, false);
        $info = \CryptAPI\Utils\Api::get_info($coin);
        $minimum = (is_object($info) && isset($info->minimum_transaction_coin))
            ? (float) $info->minimum_transaction_coin
            : 0.0;

        if ($minimum > 0 && $convert >= $minimum) {
            return new WP_REST_Response(['status' => 'success'], 200);
        } else {
            return new WP_REST_Response(['status' => 'error'], 200);
        }
    } catch (Exception $e) {
        return new WP_REST_Response(['status' => 'error'], 500);
    }
}

function cryptapi_update_coin(WP_REST_Request $request) {
    $coin = sanitize_text_field($request->get_param('coin'));
    $selected = $request->get_param('selected', false);

    // Ensure WooCommerce session is available
    if (!WC()->session) {
        $session_handler = new \WC_Session_Handler();
        $session_handler->init();
        WC()->session = $session_handler;
    }

    if (!$selected) {
        if (WC()->session->get('chosen_payment_method') === 'cryptapi') {
            WC()->session->set('cryptapi_coin', 'none');
            WC()->session->set('chosen_payment_method', '');
        }
        return new WP_REST_Response(['success' => true, 'coin' => $coin], 200);
    }

    // Only accept 'none' or a currently-supported coin; never store an
    // arbitrary caller-supplied string in the session — it later flows into
    // fee estimation (handling_fee) and outbound API calls.
    if ($coin !== 'none' && !array_key_exists($coin, \CryptAPI\Controllers\WC_CryptAPI_Gateway::load_coins())) {
        return new WP_REST_Response(['error' => 'Invalid coin'], 400);
    }

    // Set the session value
    WC()->session->set('cryptapi_coin', $coin);
    WC()->session->set('chosen_payment_method', 'cryptapi');

    return new WP_REST_Response(['success' => true, 'coin' => $coin], 200);
}
