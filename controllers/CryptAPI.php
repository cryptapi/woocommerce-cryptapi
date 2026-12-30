<?php

namespace CryptAPI\Controllers;

require_once CRYPTAPI_PLUGIN_PATH . 'utils/Api.php';
require_once CRYPTAPI_PLUGIN_PATH . 'utils/Helper.php';

use AllowDynamicProperties;
use Exception;

#[AllowDynamicProperties]
class WC_CryptAPI_Gateway extends \WC_Payment_Gateway
{
    private static $HAS_TRIGGERED = false;
    private $pending_early_thankyou_order_id = null;

    const BLOCKBEE_PLUGIN_URL = 'https://wordpress.org/plugins/blockbee-cryptocurrency-payment-gateway/';
    const VERIFY_DOMAIN_URL = 'https://cryptapi.io/verify_domain/';
    const VERIFY_DOMAIN_GUIDE_URL = 'https://docs.cryptapi.io/kb/developers/how-to-verify-your-callback-domain';

    public $id;
    public $enabled;
    public $title;
    public $description;
    public $api_key;
    public $qrcode_size;
    public $qrcode_setting;
    public $coins;
    public $show_branding;
    public $show_crypto_logos;
    public $color_scheme;
    public $refresh_value_interval;
    public $order_cancelation_timeout;
    public $add_blockchain_fee;
    public $fee_order_percentage;
    public $virtual_complete;
    public $disable_conversion;
    public $tolerance;
    public $icon;

    function __construct()
    {
        $this->id = 'cryptapi';
        $this->icon = CRYPTAPI_PLUGIN_URL . 'static/files/200_logo_ca.png';
        $this->has_fields = true;
        $this->method_title = 'CryptAPI';
        $this->method_description = esc_attr(__('CryptAPI allows customers to pay in cryptocurrency', 'cryptapi'));

        $this->supports = array(
            'products',
            'tokenization',
            'add_payment_method',
            'subscriptions',
            'subscription_cancellation',
            'subscription_amount_changes',
            'subscription_suspension',
            'subscription_reactivation',
            'subscription_date_changes',
            'multiple_subscriptions',
        );
        $this->init_form_fields();
        $this->init_settings();
        $this->ca_settings();

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        add_action('woocommerce_thankyou_' . $this->id, array($this, 'thankyou_page'));
        add_action('woocommerce_api_wc_gateway_' . $this->id, array($this, 'validate_payment'));

        add_action('woocommerce_scheduled_subscription_payment_' . $this->id, array($this, 'scheduled_subscription_mail'), 10, 2);

        add_action('wp_ajax_nopriv_' . $this->id . '_order_status', array($this, 'order_status'));
        add_action('wp_ajax_' . $this->id . '_order_status', array($this, 'order_status'));

        add_action('wp_ajax_' . $this->id . '_validate_logs', array($this, 'validate_logs'));

        add_action('cryptapi_cronjob', array($this, 'ca_cronjob'), 10, 3);

        add_action('woocommerce_cart_calculate_fees', array($this, 'handling_fee'));

        add_action('woocommerce_checkout_update_order_review', array($this, 'chosen_currency_value_to_wc_session'));

        add_action('wp_footer', array($this, 'refresh_checkout'));

        add_action('woocommerce_email_order_details', array($this, 'add_email_link'), 2, 4);

        add_filter('woocommerce_my_account_my_orders_actions', array($this, 'add_order_link'), 10, 2);

        add_action('woocommerce_admin_order_data_after_order_details', array($this, 'order_detail_validate_logs'));

        add_action('admin_post_cryptapi_refresh_coins', [$this, 'handle_admin_refresh_coins']);

        add_action('admin_post_cryptapi_hide_domain_notice', [$this, 'handle_hide_domain_notice']);
    }

    function reset_load_coins() {
        $now   = time();

        try {
            $coins = \CryptAPI\Utils\Api::get_supported_coins();
            if (empty($coins)) {
                throw new Exception('No cryptocurrencies available at the moment. Please choose a different payment method or try again later.');
            }

            update_option('cryptapi_coins_cache', [
                'coins'   => $coins,
                'expires' => $now + 3600,
            ], false);
        } catch (\Throwable $e) {
            // We don't want to reset the cache if we can't load the coins.
        }
    }

    static function load_coins() {
        $cache = get_option('cryptapi_coins_cache', []);

        try {
            // An empty list is a valid entry too: it means the last fetch failed.
            if (isset($cache['coins'], $cache['expires']) && is_array($cache['coins']) && $cache['expires'] > time()) {
                $coins = $cache['coins'];
            } else {
                $coins = \CryptAPI\Utils\Api::get_supported_coins();

                if (empty($coins)) {
                    throw new Exception('No cryptocurrencies available at the moment. Please choose a different payment method or try again later.');
                }

                update_option('cryptapi_coins_cache', [
                    'coins'   => $coins,
                    'expires' => time() + 3600,
                ], false);
            }
        } catch (\Throwable $e) {
            // This runs on every request, so never let it take the site down.
            // Keep the old list (or none) and wait 5 minutes before asking the
            // API again, so an outage doesn't send every page load to it.
            $coins = !empty($cache['coins']) && is_array($cache['coins']) ? $cache['coins'] : [];

            update_option('cryptapi_coins_cache', [
                'coins'   => $coins,
                'expires' => time() + 300,
            ], false);
        }

        return $coins;
    }

    public function handle_admin_refresh_coins() {
        if ( ! current_user_can('manage_woocommerce') ) {
            wp_die(__('You do not have permission to do this.', 'cryptapi'));
        }

        check_admin_referer('cryptapi_refresh_coins');

        $this->reset_load_coins();

        $back = wp_get_referer();
        if (!$back) {
            $back = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . $this->id);
        }
        $back = add_query_arg('cryptapi_refreshed', '1', $back);
        wp_safe_redirect($back);
        exit;
    }

    // The domain CryptAPI sends callbacks to, so the one the store must verify.
    private static function store_domain() {
        $domain = wp_parse_url(home_url(), PHP_URL_HOST);

        return $domain ? $domain : home_url();
    }

    public function handle_hide_domain_notice() {
        if ( ! current_user_can('manage_woocommerce') ) {
            wp_die(__('You do not have permission to do this.', 'cryptapi'));
        }

        check_admin_referer('cryptapi_hide_domain_notice');

        // The store owner says they verified: record when, and never show the
        // domain notice again.
        update_option('cryptapi_domain_verified_at', time(), false);

        $back = wp_get_referer();
        if (!$back) {
            $back = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . $this->id);
        }
        wp_safe_redirect($back);
        exit;
    }

    function admin_options()
    {
        // CryptAPI only creates payment addresses for callbacks on a verified
        // domain, and the callbacks go to home_url(). Stores with a BlockBee
        // API key call BlockBee instead, so they get the BlockBee notice.
        // The domain notice stays until the store owner clicks the button to
        // say they have verified.
        if ($this->has_blockbee_api_key()) {
            echo '<div class="notice notice-warning"><p>' .
                sprintf(
                    esc_html__('You are using a BlockBee API key. BlockBee now has its own WooCommerce plugin, and we recommend you move to it: %1$sBlockBee Cryptocurrency Payment Gateway%2$s.', 'cryptapi'),
                    '<a href="' . esc_url(self::BLOCKBEE_PLUGIN_URL) . '" target="_blank" rel="noopener">',
                    '</a>'
                ) .
                '</p></div>';
        } elseif (!get_option('cryptapi_domain_verified_at')) {
            $domain = self::store_domain();
            $hide_url = wp_nonce_url(
                admin_url('admin-post.php?action=cryptapi_hide_domain_notice'),
                'cryptapi_hide_domain_notice'
            );
            echo '<div class="notice notice-warning">' .
                '<p><strong>' . esc_html__('Verify your domain so customers can pay', 'cryptapi') . '</strong></p>' .
                '<p>' .
                sprintf(
                    /* translators: %s: the store's domain, e.g. example.com */
                    esc_html__('CryptAPI only creates payment addresses for verified domains. Until you verify %s, customers can\'t pay with CryptAPI. You only need to do this once, with a DNS TXT record or an HTTPS file. Payment addresses you already created keep working.', 'cryptapi'),
                    '<code>' . esc_html($domain) . '</code>'
                ) .
                '</p>' .
                '<p>' .
                '<a class="button button-primary" href="' . esc_url(self::VERIFY_DOMAIN_URL) . '" target="_blank" rel="noopener">' . esc_html__('Verify your domain', 'cryptapi') . '</a> ' .
                '<a class="button" href="' . esc_url(self::VERIFY_DOMAIN_GUIDE_URL) . '" target="_blank" rel="noopener">' . esc_html__('Step-by-step guide', 'cryptapi') . '</a> ' .
                '<a class="button" href="' . esc_url($hide_url) . '">' . esc_html__('I\'ve verified my domain, hide this notice', 'cryptapi') . '</a>' .
                '</p>' .
                '</div>';
        }
        parent::admin_options();
        if (!empty($_GET['cryptapi_refreshed'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Cryptocurrency cache refreshed successfully', 'cryptapi') .
                '</p></div>';
        }
        $refresh_url = wp_nonce_url(
            admin_url('admin-post.php?action=cryptapi_refresh_coins'),
            'cryptapi_refresh_coins'
        );
        ?>
        <div style="margin-top:1rem; display:flex; gap:.5rem; align-items:center; flex-wrap:wrap;">
            <a href="<?php echo esc_url($refresh_url); ?>" class="button button-secondary">
                <?php echo esc_html__('Refresh Cryptocurrencies', 'cryptapi'); ?>
            </a>
            <span class="description">
            <?php echo esc_html__('Update the cryptocurrency cache fetching the latest cryptocurrencies. Use this if there is a new token on CryptAPI and you can\'t find in the plugin.', 'cryptapi'); ?>
        </span>
        </div>
        <div style='margin-top: 2rem;'>
            <?php echo __("If you need any help or have any suggestion, contact us via the <b>live chat</b> on our <b><a href='https://cryptapi.io' target='_blank'>website</a></b> or join our <b><a href='https://discord.gg/cryptapi' target='_blank'>Discord server</a></b>", "cryptapi"); ?>
        </div>
        <div style='margin-top: .5rem;'>
            <?php echo __("If you enjoy this plugin please <b><a href='https://wordpress.org/support/plugin/cryptapi-payment-gateway-for-woocommerce/reviews/#new-post' target='_blank'>rate and review it</a></b>!", "cryptapi") ?>
        </div>
        <?php
        $tolerance_config = array(
            'invalidMsg' => __('Tolerance must be an integer between 0 and 10.', 'cryptapi'),
            'alertMsg' => __('Please enter a valid tolerance percentage (0-10).', 'cryptapi'),
        );
        $encoded_tolerance_config = function_exists('wp_json_encode')
            ? wp_json_encode($tolerance_config, JSON_HEX_TAG | JSON_HEX_AMP)
            : json_encode($tolerance_config, JSON_HEX_TAG | JSON_HEX_AMP);
        ?>
        <script>
            (function (cfg) {
                function isValidTolerance(field) {
                    if (field && field.validity && field.validity.badInput) {
                        return false;
                    }
                    var raw = field && field.value != null ? String(field.value) : '';
                    if (raw === '') {
                        return true;
                    }
                    if (!/^\d+$/.test(raw)) {
                        return false;
                    }
                    var num = parseInt(raw, 10);
                    return num >= 0 && num <= 10;
                }

                function init() {
                    var toleranceField = document.getElementById('woocommerce_cryptapi_tolerance');
                    if (!toleranceField || toleranceField.dataset.cryptapiBound === '1') {
                        return;
                    }
                    toleranceField.dataset.cryptapiBound = '1';

                    var updateToleranceFeedback = function () {
                        var valid = isValidTolerance(toleranceField);
                        var next = toleranceField.nextElementSibling;
                        var hasError = Boolean(next && next.classList && next.classList.contains('tolerance-error'));
                        if (!valid) {
                            toleranceField.style.borderColor = 'red';
                            if (!hasError) {
                                var err = document.createElement('p');
                                err.className = 'tolerance-error';
                                err.style.color = 'red';
                                err.style.marginTop = '5px';
                                err.textContent = cfg.invalidMsg;
                                toleranceField.insertAdjacentElement('afterend', err);
                            }
                        } else {
                            toleranceField.style.borderColor = '';
                            if (hasError) {
                                next.remove();
                            }
                        }
                        return valid;
                    };

                    toleranceField.addEventListener('input', updateToleranceFeedback);
                    toleranceField.addEventListener('change', updateToleranceFeedback);

                    var owningForm = toleranceField.form || toleranceField.closest('form');
                    if (owningForm) {
                        owningForm.addEventListener('submit', function (e) {
                            if (!updateToleranceFeedback()) {
                                e.preventDefault();
                                toleranceField.focus();
                                if (typeof window.alert === 'function') {
                                    window.alert(cfg.alertMsg);
                                }
                            }
                        });
                    }
                }

                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', init, { once: true });
                } else {
                    init();
                }
            })(<?php echo is_string($encoded_tolerance_config) ? $encoded_tolerance_config : '{}'; ?>);
        </script>
        <div style="margin-top: 1.5rem">
            <a href="https://uk.trustpilot.com/review/cryptapi.io" target="_blank">
                <svg width="145" viewBox="0 0 200 39" xmlns="http://www.w3.org/2000/svg"
                     xmlns:xlink="http://www.w3.org/1999/xlink"
                     style="fill-rule:evenodd;clip-rule:evenodd;stroke-linecap:square;stroke-linejoin:round;stroke-miterlimit:1.5;">
                    <g id="Trustpilot" transform="matrix(1,0,0,0.065,0,0)">
                        <rect x="0" y="0" width="200" height="600" style="fill:none;"></rect>
                        <g transform="matrix(0.98251,0,0,66.8611,-599.243,-59226.5)">
                            <g>
                                <g transform="matrix(1,0,0,1,487.904,8.98364)">
                                    <g transform="matrix(0.695702,0,0,0.695702,-619.165,278.271)">
                                        <g transform="matrix(1,0,0,0.226074,1213.4,863.302)">
                                            <path d="M33.064,11.07L45.818,11.07L45.818,13.434L40.807,13.434L40.807,26.725L38.052,26.725L38.052,13.434L33.064,13.434L33.064,11.07ZM45.274,15.39L47.629,15.39L47.629,17.577L47.673,17.577C47.751,17.268 47.896,16.969 48.107,16.682C48.318,16.395 48.573,16.119 48.873,15.887C49.173,15.644 49.507,15.456 49.873,15.301C50.24,15.158 50.618,15.08 50.995,15.08C51.284,15.08 51.495,15.091 51.606,15.102C51.718,15.113 51.829,15.136 51.951,15.147L51.951,17.555C51.773,17.522 51.595,17.5 51.406,17.478C51.218,17.456 51.04,17.445 50.862,17.445C50.44,17.445 50.04,17.533 49.662,17.699C49.284,17.864 48.962,18.118 48.684,18.439C48.407,18.77 48.185,19.168 48.018,19.654C47.851,20.14 47.773,20.693 47.773,21.322L47.773,26.714L45.263,26.714L45.263,15.39L45.274,15.39ZM63.494,26.725L61.028,26.725L61.028,25.145L60.983,25.145C60.672,25.719 60.217,26.172 59.606,26.515C58.995,26.857 58.372,27.034 57.739,27.034C56.239,27.034 55.151,26.669 54.484,25.929C53.817,25.189 53.484,24.073 53.484,22.582L53.484,15.39L55.995,15.39L55.995,22.339C55.995,23.333 56.184,24.04 56.573,24.449C56.95,24.858 57.495,25.067 58.184,25.067C58.717,25.067 59.15,24.99 59.506,24.824C59.861,24.659 60.15,24.449 60.361,24.173C60.583,23.907 60.739,23.576 60.839,23.2C60.939,22.825 60.983,22.416 60.983,21.974L60.983,15.401L63.494,15.401L63.494,26.725ZM67.772,23.09C67.849,23.819 68.127,24.327 68.605,24.626C69.094,24.913 69.671,25.067 70.349,25.067C70.582,25.067 70.849,25.045 71.149,25.012C71.449,24.979 71.738,24.902 71.993,24.802C72.26,24.703 72.471,24.548 72.649,24.349C72.816,24.15 72.893,23.896 72.882,23.576C72.871,23.256 72.749,22.99 72.527,22.792C72.305,22.582 72.027,22.427 71.682,22.294C71.338,22.173 70.949,22.062 70.505,21.974C70.06,21.886 69.616,21.786 69.16,21.687C68.694,21.587 68.238,21.455 67.805,21.311C67.372,21.168 66.983,20.969 66.638,20.715C66.294,20.472 66.016,20.151 65.816,19.765C65.605,19.378 65.505,18.903 65.505,18.328C65.505,17.71 65.661,17.201 65.961,16.782C66.261,16.362 66.65,16.03 67.105,15.776C67.572,15.522 68.083,15.345 68.649,15.235C69.216,15.136 69.76,15.08 70.271,15.08C70.86,15.08 71.427,15.147 71.96,15.268C72.493,15.39 72.982,15.589 73.416,15.876C73.849,16.152 74.204,16.517 74.493,16.958C74.782,17.4 74.96,17.942 75.038,18.571L72.416,18.571C72.293,17.975 72.027,17.566 71.593,17.367C71.16,17.157 70.66,17.058 70.105,17.058C69.927,17.058 69.716,17.069 69.471,17.102C69.227,17.135 69.005,17.19 68.783,17.268C68.572,17.345 68.394,17.467 68.238,17.621C68.094,17.776 68.016,17.975 68.016,18.229C68.016,18.538 68.127,18.781 68.338,18.969C68.549,19.157 68.827,19.312 69.171,19.444C69.516,19.566 69.905,19.676 70.349,19.765C70.794,19.853 71.249,19.952 71.716,20.052C72.171,20.151 72.616,20.284 73.06,20.427C73.504,20.571 73.893,20.77 74.238,21.024C74.582,21.278 74.86,21.587 75.071,21.963C75.282,22.339 75.393,22.814 75.393,23.366C75.393,24.04 75.238,24.603 74.927,25.078C74.615,25.542 74.215,25.929 73.727,26.216C73.238,26.504 72.682,26.725 72.082,26.857C71.482,26.99 70.882,27.056 70.294,27.056C69.571,27.056 68.905,26.979 68.294,26.813C67.683,26.647 67.149,26.404 66.705,26.084C66.261,25.752 65.905,25.344 65.65,24.858C65.394,24.371 65.261,23.786 65.239,23.112L67.772,23.112L67.772,23.09ZM76.06,15.39L77.96,15.39L77.96,11.987L80.47,11.987L80.47,15.39L82.737,15.39L82.737,17.257L80.47,17.257L80.47,23.311C80.47,23.576 80.482,23.797 80.504,23.996C80.526,24.184 80.582,24.349 80.659,24.482C80.737,24.614 80.859,24.714 81.026,24.78C81.193,24.846 81.404,24.88 81.693,24.88C81.87,24.88 82.048,24.88 82.226,24.869C82.404,24.858 82.581,24.835 82.759,24.791L82.759,26.725C82.481,26.758 82.204,26.78 81.948,26.813C81.681,26.846 81.415,26.857 81.137,26.857C80.47,26.857 79.937,26.791 79.537,26.669C79.137,26.548 78.815,26.36 78.593,26.117C78.36,25.874 78.215,25.576 78.126,25.211C78.048,24.846 77.993,24.427 77.982,23.963L77.982,17.279L76.082,17.279L76.082,15.39L76.06,15.39ZM84.515,15.39L86.892,15.39L86.892,16.925L86.937,16.925C87.292,16.262 87.781,15.798 88.414,15.511C89.047,15.224 89.725,15.08 90.47,15.08C91.369,15.08 92.147,15.235 92.814,15.555C93.48,15.865 94.036,16.296 94.48,16.848C94.925,17.4 95.247,18.041 95.469,18.77C95.691,19.499 95.802,20.284 95.802,21.112C95.802,21.875 95.702,22.615 95.502,23.322C95.302,24.04 95.002,24.67 94.603,25.222C94.203,25.774 93.691,26.205 93.069,26.537C92.447,26.868 91.725,27.034 90.881,27.034C90.514,27.034 90.147,27.001 89.781,26.934C89.414,26.868 89.059,26.758 88.725,26.614C88.392,26.47 88.07,26.283 87.792,26.051C87.503,25.819 87.27,25.554 87.07,25.255L87.025,25.255L87.025,30.912L84.515,30.912L84.515,15.39ZM93.292,21.068C93.292,20.56 93.225,20.063 93.092,19.577C92.958,19.091 92.758,18.671 92.492,18.295C92.225,17.92 91.892,17.621 91.503,17.4C91.103,17.179 90.647,17.058 90.136,17.058C89.081,17.058 88.281,17.422 87.748,18.152C87.214,18.881 86.948,19.853 86.948,21.068C86.948,21.643 87.014,22.173 87.159,22.659C87.303,23.145 87.503,23.565 87.792,23.918C88.07,24.272 88.403,24.548 88.792,24.747C89.181,24.957 89.636,25.056 90.147,25.056C90.725,25.056 91.203,24.935 91.603,24.703C92.003,24.471 92.325,24.162 92.58,23.797C92.836,23.421 93.025,23.002 93.136,22.526C93.236,22.051 93.292,21.565 93.292,21.068ZM97.724,11.07L100.235,11.07L100.235,13.434L97.724,13.434L97.724,11.07ZM97.724,15.39L100.235,15.39L100.235,26.725L97.724,26.725L97.724,15.39ZM102.48,11.07L104.99,11.07L104.99,26.725L102.48,26.725L102.48,11.07ZM112.69,27.034C111.779,27.034 110.968,26.879 110.257,26.581C109.546,26.283 108.946,25.863 108.446,25.344C107.957,24.813 107.579,24.184 107.324,23.454C107.068,22.725 106.935,21.919 106.935,21.046C106.935,20.184 107.068,19.389 107.324,18.66C107.579,17.931 107.957,17.301 108.446,16.771C108.935,16.24 109.546,15.832 110.257,15.533C110.968,15.235 111.779,15.08 112.69,15.08C113.601,15.08 114.412,15.235 115.123,15.533C115.834,15.832 116.434,16.251 116.934,16.771C117.423,17.301 117.8,17.931 118.056,18.66C118.311,19.389 118.445,20.184 118.445,21.046C118.445,21.919 118.311,22.725 118.056,23.454C117.8,24.184 117.423,24.813 116.934,25.344C116.445,25.874 115.834,26.283 115.123,26.581C114.412,26.879 113.601,27.034 112.69,27.034ZM112.69,25.056C113.245,25.056 113.734,24.935 114.145,24.703C114.556,24.471 114.89,24.162 115.156,23.786C115.423,23.41 115.612,22.979 115.745,22.504C115.867,22.029 115.934,21.543 115.934,21.046C115.934,20.56 115.867,20.085 115.745,19.599C115.623,19.113 115.423,18.693 115.156,18.317C114.89,17.942 114.556,17.643 114.145,17.411C113.734,17.179 113.245,17.058 112.69,17.058C112.134,17.058 111.645,17.179 111.234,17.411C110.823,17.643 110.49,17.953 110.223,18.317C109.957,18.693 109.768,19.113 109.634,19.599C109.512,20.085 109.446,20.56 109.446,21.046C109.446,21.543 109.512,22.029 109.634,22.504C109.757,22.979 109.957,23.41 110.223,23.786C110.49,24.162 110.823,24.471 111.234,24.703C111.645,24.946 112.134,25.056 112.69,25.056ZM119.178,15.39L121.078,15.39L121.078,11.987L123.589,11.987L123.589,15.39L125.855,15.39L125.855,17.257L123.589,17.257L123.589,23.311C123.589,23.576 123.6,23.797 123.622,23.996C123.644,24.184 123.7,24.349 123.778,24.482C123.855,24.614 123.978,24.714 124.144,24.78C124.311,24.846 124.522,24.88 124.811,24.88C124.989,24.88 125.166,24.88 125.344,24.869C125.522,24.858 125.7,24.835 125.877,24.791L125.877,26.725C125.6,26.758 125.322,26.78 125.066,26.813C124.8,26.846 124.533,26.857 124.255,26.857C123.589,26.857 123.055,26.791 122.656,26.669C122.256,26.548 121.933,26.36 121.711,26.117C121.478,25.874 121.333,25.576 121.245,25.211C121.167,24.846 121.111,24.427 121.1,23.963L121.1,17.279L119.2,17.279L119.2,15.39L119.178,15.39Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(1,0,0,0.226074,1213.4,863.302)">
                                            <path d="M30.142,11.07L18.632,11.07L15.076,0.177L11.51,11.07L0,11.059L9.321,17.798L5.755,28.68L15.076,21.952L24.387,28.68L20.831,17.798L30.142,11.07L30.142,11.07Z"
                                                  style="fill:rgb(0,182,122);fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(1,0,0,0.226074,1213.4,863.302)">
                                            <path d="M21.631,20.262L20.831,17.798L15.076,21.952L21.631,20.262Z"
                                                  style="fill:rgb(0,81,40);fill-rule:nonzero;"></path>
                                        </g>
                                    </g>
                                    <g transform="matrix(1.12388,0,0,0.0893092,-1103.52,543.912)">
                                        <g transform="matrix(10.6773,0,0,30.3763,1102,3793.54)">
                                            <path d="M0.552,0L0.409,-0.205C0.403,-0.204 0.394,-0.204 0.382,-0.204L0.224,-0.204L0.224,0L0.094,0L0.094,-0.7L0.382,-0.7C0.443,-0.7 0.496,-0.69 0.541,-0.67C0.586,-0.65 0.62,-0.621 0.644,-0.584C0.668,-0.547 0.68,-0.502 0.68,-0.451C0.68,-0.398 0.667,-0.353 0.642,-0.315C0.616,-0.277 0.579,-0.249 0.531,-0.23L0.692,0L0.552,0ZM0.549,-0.451C0.549,-0.496 0.534,-0.53 0.505,-0.554C0.476,-0.578 0.433,-0.59 0.376,-0.59L0.224,-0.59L0.224,-0.311L0.376,-0.311C0.433,-0.311 0.476,-0.323 0.505,-0.347C0.534,-0.372 0.549,-0.406 0.549,-0.451Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(10.6773,0,0,30.3763,1109.81,3793.54)">
                                            <path d="M0.584,-0.264C0.584,-0.255 0.583,-0.243 0.582,-0.227L0.163,-0.227C0.17,-0.188 0.19,-0.157 0.221,-0.134C0.252,-0.111 0.29,-0.099 0.336,-0.099C0.395,-0.099 0.443,-0.118 0.481,-0.157L0.548,-0.08C0.524,-0.051 0.494,-0.03 0.457,-0.015C0.42,0 0.379,0.007 0.333,0.007C0.274,0.007 0.223,-0.005 0.178,-0.028C0.133,-0.051 0.099,-0.084 0.075,-0.126C0.05,-0.167 0.038,-0.214 0.038,-0.267C0.038,-0.319 0.05,-0.366 0.074,-0.407C0.097,-0.449 0.13,-0.482 0.172,-0.505C0.214,-0.528 0.261,-0.54 0.314,-0.54C0.366,-0.54 0.412,-0.529 0.454,-0.505C0.495,-0.483 0.527,-0.45 0.55,-0.408C0.573,-0.367 0.584,-0.319 0.584,-0.264ZM0.314,-0.44C0.274,-0.44 0.24,-0.428 0.213,-0.405C0.185,-0.381 0.168,-0.349 0.162,-0.31L0.465,-0.31C0.46,-0.349 0.443,-0.38 0.416,-0.404C0.389,-0.428 0.355,-0.44 0.314,-0.44Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(10.6773,0,0,30.3763,1116.34,3793.54)">
                                            <path d="M0.582,-0.534L0.353,0L0.224,0L-0.005,-0.534L0.125,-0.534L0.291,-0.138L0.462,-0.534L0.582,-0.534Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(10.6773,0,0,30.3763,1122.51,3793.54)">
                                            <path d="M0.082,-0.534L0.207,-0.534L0.207,0L0.082,0L0.082,-0.534ZM0.145,-0.622C0.122,-0.622 0.103,-0.629 0.088,-0.644C0.073,-0.658 0.065,-0.676 0.065,-0.697C0.065,-0.718 0.073,-0.736 0.088,-0.75C0.103,-0.765 0.122,-0.772 0.145,-0.772C0.168,-0.772 0.187,-0.765 0.202,-0.751C0.217,-0.738 0.225,-0.721 0.225,-0.7C0.225,-0.678 0.218,-0.66 0.203,-0.645C0.188,-0.629 0.168,-0.622 0.145,-0.622Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(10.6773,0,0,30.3763,1125.6,3793.54)">
                                            <path d="M0.584,-0.264C0.584,-0.255 0.583,-0.243 0.582,-0.227L0.163,-0.227C0.17,-0.188 0.19,-0.157 0.221,-0.134C0.252,-0.111 0.29,-0.099 0.336,-0.099C0.395,-0.099 0.443,-0.118 0.481,-0.157L0.548,-0.08C0.524,-0.051 0.494,-0.03 0.457,-0.015C0.42,0 0.379,0.007 0.333,0.007C0.274,0.007 0.223,-0.005 0.178,-0.028C0.133,-0.051 0.099,-0.084 0.075,-0.126C0.05,-0.167 0.038,-0.214 0.038,-0.267C0.038,-0.319 0.05,-0.366 0.074,-0.407C0.097,-0.449 0.13,-0.482 0.172,-0.505C0.214,-0.528 0.261,-0.54 0.314,-0.54C0.366,-0.54 0.412,-0.529 0.454,-0.505C0.495,-0.483 0.527,-0.45 0.55,-0.408C0.573,-0.367 0.584,-0.319 0.584,-0.264ZM0.314,-0.44C0.274,-0.44 0.24,-0.428 0.213,-0.405C0.185,-0.381 0.168,-0.349 0.162,-0.31L0.465,-0.31C0.46,-0.349 0.443,-0.38 0.416,-0.404C0.389,-0.428 0.355,-0.44 0.314,-0.44Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(10.6773,0,0,30.3763,1132.13,3793.54)">
                                            <path d="M0.915,-0.534L0.718,0L0.598,0L0.46,-0.368L0.32,0L0.2,0L0.004,-0.534L0.122,-0.534L0.263,-0.14L0.41,-0.534L0.515,-0.534L0.659,-0.138L0.804,-0.534L0.915,-0.534Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(10.6773,0,0,30.3763,1144.89,3793.54)">
                                            <path d="M0.599,-0.534L0.599,0L0.48,0L0.48,-0.068C0.46,-0.044 0.435,-0.025 0.405,-0.013C0.375,0 0.343,0.007 0.308,0.007C0.237,0.007 0.181,-0.013 0.14,-0.053C0.099,-0.092 0.078,-0.151 0.078,-0.229L0.078,-0.534L0.203,-0.534L0.203,-0.246C0.203,-0.198 0.214,-0.162 0.235,-0.139C0.257,-0.115 0.288,-0.103 0.328,-0.103C0.373,-0.103 0.408,-0.117 0.435,-0.145C0.461,-0.172 0.474,-0.212 0.474,-0.264L0.474,-0.534L0.599,-0.534Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(10.6773,0,0,30.3763,1152.16,3793.54)">
                                            <path d="M0.247,0.007C0.204,0.007 0.161,0.001 0.12,-0.01C0.079,-0.021 0.046,-0.036 0.021,-0.053L0.069,-0.148C0.093,-0.132 0.122,-0.119 0.156,-0.11C0.189,-0.1 0.222,-0.095 0.255,-0.095C0.33,-0.095 0.367,-0.115 0.367,-0.154C0.367,-0.173 0.358,-0.186 0.339,-0.193C0.32,-0.2 0.289,-0.207 0.247,-0.214C0.203,-0.221 0.167,-0.228 0.14,-0.237C0.112,-0.246 0.088,-0.261 0.068,-0.282C0.047,-0.304 0.037,-0.334 0.037,-0.373C0.037,-0.424 0.058,-0.464 0.101,-0.495C0.143,-0.525 0.2,-0.54 0.272,-0.54C0.309,-0.54 0.345,-0.536 0.382,-0.528C0.419,-0.519 0.449,-0.508 0.472,-0.494L0.424,-0.399C0.379,-0.426 0.328,-0.439 0.271,-0.439C0.234,-0.439 0.206,-0.434 0.188,-0.423C0.169,-0.411 0.159,-0.397 0.159,-0.379C0.159,-0.359 0.169,-0.345 0.19,-0.337C0.21,-0.328 0.241,-0.32 0.284,-0.313C0.327,-0.306 0.362,-0.299 0.389,-0.29C0.416,-0.281 0.44,-0.267 0.46,-0.246C0.479,-0.225 0.489,-0.196 0.489,-0.158C0.489,-0.108 0.467,-0.068 0.424,-0.038C0.381,-0.008 0.322,0.007 0.247,0.007Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(10.6773,0,0,30.3763,1160.61,3793.54)">
                                            <path d="M0.322,0.007C0.268,0.007 0.219,-0.005 0.176,-0.028C0.133,-0.051 0.099,-0.084 0.075,-0.126C0.05,-0.167 0.038,-0.214 0.038,-0.267C0.038,-0.32 0.05,-0.367 0.075,-0.408C0.099,-0.449 0.133,-0.482 0.176,-0.505C0.219,-0.528 0.268,-0.54 0.322,-0.54C0.377,-0.54 0.426,-0.528 0.469,-0.505C0.512,-0.482 0.546,-0.449 0.571,-0.408C0.595,-0.367 0.607,-0.32 0.607,-0.267C0.607,-0.214 0.595,-0.167 0.571,-0.126C0.546,-0.084 0.512,-0.051 0.469,-0.028C0.426,-0.005 0.377,0.007 0.322,0.007ZM0.322,-0.1C0.368,-0.1 0.406,-0.115 0.436,-0.146C0.466,-0.177 0.481,-0.217 0.481,-0.267C0.481,-0.317 0.466,-0.357 0.436,-0.388C0.406,-0.419 0.368,-0.434 0.322,-0.434C0.276,-0.434 0.238,-0.419 0.209,-0.388C0.179,-0.357 0.164,-0.317 0.164,-0.267C0.164,-0.217 0.179,-0.177 0.209,-0.146C0.238,-0.115 0.276,-0.1 0.322,-0.1Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                        <g transform="matrix(10.6773,0,0,30.3763,1167.49,3793.54)">
                                            <path d="M0.385,-0.54C0.452,-0.54 0.506,-0.52 0.547,-0.481C0.588,-0.442 0.608,-0.383 0.608,-0.306L0.608,0L0.483,0L0.483,-0.29C0.483,-0.337 0.472,-0.372 0.45,-0.396C0.428,-0.419 0.397,-0.431 0.356,-0.431C0.31,-0.431 0.274,-0.417 0.247,-0.39C0.22,-0.362 0.207,-0.322 0.207,-0.27L0.207,0L0.082,0L0.082,-0.534L0.201,-0.534L0.201,-0.465C0.222,-0.49 0.248,-0.508 0.279,-0.521C0.31,-0.534 0.346,-0.54 0.385,-0.54Z"
                                                  style="fill-rule:nonzero;"></path>
                                        </g>
                                    </g>
                                </g>
                                <g transform="matrix(1.21212,0,0,0.215332,142.599,49.6458)">
                                    <rect x="387" y="3885" width="165" height="38"
                                          style="fill:none;stroke:rgb(0,182,122);stroke-width:2px;"></rect>
                                </g>
                            </g>
                        </g>
                    </g>
                </svg>
            </a>
        </div>
        <div style="margin-top: .5rem">
            <a href="https://cryptwerk.com/company/cryptapi/" target="_blank" rel="noopener">
                <img src="https://widget.cryptwerk.com/cryptapi/?shape=rectangle" width="145"
                     alt="CryptAPI rating on Cryptwerk" border="0">
            </a>
        </div>
        <?php
    }

    private function ca_settings()
    {
        $load_coins = [];
        try {
            $load_coins = self::load_coins();
        } catch (Exception $e) {
            //
        }

        $this->enabled = $this->get_option('enabled');
        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');
        $this->api_key = $this->get_option('api_key');
        $this->qrcode_size = $this->get_option('qrcode_size');
        $this->qrcode_setting = $this->get_option('qrcode_setting');
        $this->coins = $this->get_option('coins');
        $this->show_branding = $this->get_option('show_branding') === 'yes';
        $this->show_crypto_logos = $this->get_option('show_crypto_logos') === 'yes';
        $this->color_scheme = $this->get_option('color_scheme');
        $this->refresh_value_interval = $this->get_option('refresh_value_interval');
        $this->order_cancelation_timeout = $this->get_option('order_cancelation_timeout');
        $this->add_blockchain_fee = $this->get_option('add_blockchain_fee') === 'yes';
        $this->fee_order_percentage = $this->get_option('fee_order_percentage');
        $this->virtual_complete = $this->get_option('virtual_complete') === 'yes';
        $this->disable_conversion = $this->get_option('disable_conversion') === 'yes';
        $this->tolerance = min(10, max(0, (int) $this->get_option('tolerance'))); // clamp 0-10% server-side
        $this->icon = '';

        if (!empty($load_coins)) {
            foreach (array_keys($load_coins) as $coin) {
                $this->{$coin . '_address'} = $this->get_option($coin . '_address');
            }
        }
    }

    function init_form_fields()
    {
        $load_coins = [];
        try {
            $load_coins = self::load_coins();
        } catch (Exception $e) {
            //
        }

        if (!empty($load_coins)) {
            $this->form_fields = array(
                'enabled' => array(
                    'title' => esc_attr(__('Enabled', 'cryptapi')),
                    'type' => 'checkbox',
                    'label' => esc_attr(__('Enable CryptAPI Payments', 'cryptapi')),
                    'default' => 'yes'
                ),
                'title' => array(
                    'title' => esc_attr(__('Title', 'cryptapi')),
                    'type' => 'text',
                    'description' => esc_attr(__('This controls the title which the user sees during checkout.', 'cryptapi')),
                    'default' => esc_attr(__('Cryptocurrency', 'cryptapi')),
                    'desc_tip' => true,
                ),
                'description' => array(
                    'title' => esc_attr(__('Description', 'cryptapi')),
                    'type' => 'textarea',
                    'default' => '',
                    'description' => esc_attr(__('Payment method description that the customer will see on your checkout', 'cryptapi'))
                ),
                'show_branding' => array(
                    'title' => esc_attr(__('Show CryptAPI branding', 'cryptapi')),
                    'type' => 'checkbox',
                    'label' => esc_attr(__('Show CryptAPI logo and credits below the QR code', 'cryptapi')),
                    'default' => 'yes'
                ),
                'show_crypto_logos' => array(
                    'title' => esc_attr(__('Show crypto logos in checkout', 'cryptapi')),
                    'type' => 'checkbox',
                    'label' => sprintf(esc_attr(__('Enable this to show the cryptocurrencies logos in the checkout %1$s %2$s Notice: %3$s It may break in some templates. Use at your own risk.', 'cryptapi')), '<br/>', '<strong>', '</strong>'),
                    'default' => 'no'
                ),
                'add_blockchain_fee' => array(
                    'title' => esc_attr(__('Add the blockchain fee to the order', 'cryptapi')),
                    'type' => 'checkbox',
                    'label' => esc_attr(__("This will add an estimation of the blockchain fee to the order value", 'cryptapi')),
                    'default' => 'no'
                ),
                'tolerance' => array(
                    'title' => __('Payment tolerance (%)', 'cryptapi'),
                    'type' => 'number',
                    'description' => __('Set the payment tolerance percentage to handle minor payment discrepancies. <strong>Recommended: 1% is the safest option to prevent payment failures when customers miss a decimal, make small errors, or when exchanges deduct withdrawal fees from the sent amount.</strong><br/><strong>Warning:</strong> This allows the system to accept underpayments. For example, with 5% tolerance on a $100 order, payments of $95 or more will be accepted as complete. <strong>Higher percentages may result in fund loss if customers underpay.</strong> Set to 0 to require exact payment amounts. Range: 0-10%.', 'cryptapi'),
                    'default' => 0,
                    'placeholder' => '0',
                    'custom_attributes' => array(
                        'min' => '0',
                        'max' => '10',
                        'step' => '1',
                    ),
                ),
                'fee_order_percentage' => array(
                    'title' => esc_attr(__('Service fee manager', 'cryptapi')),
                    'type' => 'select',
                    'default' => 'none',
                    'options' => array(
                        '0.05' => '5%',
                        '0.048' => '4.8%',
                        '0.045' => '4.5%',
                        '0.042' => '4.2%',
                        '0.04' => '4%',
                        '0.038' => '3.8%',
                        '0.035' => '3.5%',
                        '0.032' => '3.2%',
                        '0.03' => '3%',
                        '0.028' => '2.8%',
                        '0.025' => '2.5%',
                        '0.022' => '2.2%',
                        '0.02' => '2%',
                        '0.018' => '1.8%',
                        '0.015' => '1.5%',
                        '0.012' => '1.2%',
                        '0.01' => '1%',
                        '0.0090' => '0.90%',
                        '0.0085' => '0.85%',
                        '0.0080' => '0.80%',
                        '0.0075' => '0.75%',
                        '0.0070' => '0.70%',
                        '0.0065' => '0.65%',
                        '0.0060' => '0.60%',
                        '0.0055' => '0.55%',
                        '0.0050' => '0.50%',
                        '0.0040' => '0.40%',
                        '0.0030' => '0.30%',
                        '0.0025' => '0.25%',
                        'none' => '0%',
                    ),
                    'description' => sprintf(esc_attr(__('Set the CryptAPI service fee you want to charge the costumer. %1$s %2$s Note: %3$s Fee you want to charge your costumers (to cover CryptAPI\'s fees fully or partially).', 'cryptapi')), '<br/>', '<strong>', '</strong>')
                ),
                'qrcode_size' => array(
                    'title' => esc_attr(__('QR Code size', 'cryptapi')),
                    'type' => 'number',
                    'default' => 300,
                    'description' => esc_attr(__('QR code image size', 'cryptapi'))
                ),
                'qrcode_setting' => array(
                    'title' => esc_attr(__('QR Code to show', 'cryptapi')),
                    'type' => 'select',
                    'default' => 'without_ammount',
                    'options' => array(
                        'without_ammount' => esc_attr(__('Default Without Amount', 'cryptapi')),
                        'ammount' => esc_attr(__('Default Amount', 'cryptapi')),
                        'hide_ammount' => esc_attr(__('Hide Amount', 'cryptapi')),
                        'hide_without_ammount' => esc_attr(__('Hide Without Amount', 'cryptapi')),
                    ),
                    'description' => esc_attr(__('Select how you want to show the QR Code to the user. Either select a default to show first, or hide one of them.', 'cryptapi'))
                ),
                'color_scheme' => array(
                    'title' => esc_attr(__('Color Scheme', 'cryptapi')),
                    'type' => 'select',
                    'default' => 'light',
                    'description' => esc_attr(__('Selects the color scheme of the plugin to match your website (Light, Dark and Auto to automatically detect it)', 'cryptapi')),
                    'options' => array(
                        'light' => esc_attr(__('Light', 'cryptapi')),
                        'dark' => esc_attr(__('Dark', 'cryptapi')),
                        'auto' => esc_attr(__('Auto', 'cryptapi')),
                    ),
                ),
                'refresh_value_interval' => array(
                    'title' => esc_attr(__('Refresh converted value', 'cryptapi')),
                    'type' => 'select',
                    'default' => '300',
                    'options' => array(
                        '0' => esc_attr(__('Never', 'cryptapi')),
                        '300' => esc_attr(__('Every 5 Minutes', 'cryptapi')),
                        '600' => esc_attr(__('Every 10 Minutes', 'cryptapi')),
                        '900' => esc_attr(__('Every 15 Minutes', 'cryptapi')),
                        '1800' => esc_attr(__('Every 30 Minutes', 'cryptapi')),
                        '2700' => esc_attr(__('Every 45 Minutes', 'cryptapi')),
                        '3600' => esc_attr(__('Every 60 Minutes', 'cryptapi')),
                    ),
                    'description' => sprintf(esc_attr(__('The system will automatically update the conversion value of the invoices (with real-time data), every X minutes. %1$s This feature is helpful whenever a customer takes long time to pay a generated invoice and the selected crypto a volatile coin/token (not stable coin). %1$s %4$s Warning: %3$s Setting this setting to none might create conversion issues, as we advise you to keep it at 5 minutes. %3$s', 'cryptapi')), '<br/>', '<strong>', '</strong>', '<strong style="color: #f44336;">'),
                ),
                'order_cancelation_timeout' => array(
                    'title' => esc_attr(__('Order cancelation timeout', 'cryptapi')),
                    'type' => 'select',
                    'default' => '3600',
                    'options' => array(
                        '0' => esc_attr(__('Never', 'cryptapi')),
                        '900' => esc_attr(__('15 Minutes', 'cryptapi')),
                        '1800' => esc_attr(__('30 Minutes', 'cryptapi')),
                        '2700' => esc_attr(__('45 Minutes', 'cryptapi')),
                        '3600' => esc_attr(__('1 Hour', 'cryptapi')),
                        '21600' => esc_attr(__('6 Hours', 'cryptapi')),
                        '43200' => esc_attr(__('12 Hours', 'cryptapi')),
                        '64800' => esc_attr(__('18 Hours', 'cryptapi')),
                        '86400' => esc_attr(__('24 Hours', 'cryptapi')),
                    ),
                    'description' => sprintf(esc_attr(__('Set how long customers have to pay for an order. %1$s When the time runs out, the order is marked as "Cancelled" and any payments are ignored. %1$s %2$s Notice: %3$s Funds sent to the generated address are still forwarded to you. %1$s %4$s Warning: %3$s We do not recommend a timeout longer than 1 hour.', 'cryptapi')), '<br/>', '<strong>', '</strong>', '<strong style="color: #f44336;">')
                        . '<br/>' . esc_html__('A partly paid order is not cancelled: its price stops updating and it waits for your review. With "Never", customers can wait for a better rate before paying the rest, at your own risk.', 'cryptapi'),
                ),
                'virtual_complete' => array(
                    'title' => esc_attr(__('Completed status for virtual products', 'cryptapi')),
                    'type' => 'checkbox',
                    'label' => sprintf(__('When this setting is enabled, the plugin will mark the order as "completed" then payment is received. %1$s Only for virtual products %2$s.', 'cryptapi'), '<strong>', '</strong>'),
                    'default' => 'no'
                ),
                'disable_conversion' => array(
                    'title' => esc_attr(__('Disable price conversion', 'cryptapi')),
                    'type' => 'checkbox',
                    'label' => sprintf(__('%2$s Attention: This option will disable the price conversion for ALL cryptocurrencies! %3$s %1$s If you check this, pricing will not be converted from the currency of your shop to the cryptocurrency selected by the user, and users will be requested to pay the same value as shown on your shop, regardless of the cryptocurrency selected', 'cryptapi'), '<br/>', '<strong>', '</strong>'),
                    'default' => 'no'
                ),
            );

            // The BlockBee API key is deprecated. Only show the field to stores
            // that already saved one, so they can still edit or clear it.
            if ($this->has_blockbee_api_key()) {
                $this->form_fields['api_key'] = array(
                    'title' => esc_attr(__('API Key', 'cryptapi')),
                    'type' => 'text',
                    'default' => '',
                    'description' => sprintf(esc_attr(__('(Deprecated) BlockBee API keys belong in the %1$sBlockBee plugin%2$s, please move to it. If you clear this field, it will be hidden for good and each enabled cryptocurrency will need its own address below.', 'cryptapi')), '<a href="' . esc_url(self::BLOCKBEE_PLUGIN_URL) . '" target="_blank" rel="noopener">', '</a>')
                );
            }

            $coin_description = esc_attr(__('Insert your %s address here. Leave the checkbox unselected if you want to skip this cryptocurrency', 'cryptapi'));

            $c = 0;
            foreach ($load_coins as $ticker => $coin) {
                $this->form_fields["{$ticker}_address"] = array(
                    'title' => is_array($coin) ? $coin['name'] : $coin,
                    'type' => 'cryptocurrency',
                    'description' => sprintf($coin_description, is_array($coin) ? $coin['name'] : $coin),
                    'desc_tip' => true,
                    'custom_attributes' => array(
                        'counter' => $c++,
                    )
                );

            }

        }
    }

    // Reads the saved option directly: init_form_fields() runs before
    // init_settings(), so $this->api_key is not set yet at that point.
    private function has_blockbee_api_key()
    {
        $settings = get_option($this->get_option_key(), []);

        return is_array($settings) && !empty($settings['api_key']);
    }

    function needs_setup()
    {
        if (empty($this->coins) || !is_array($this->coins)) {
            return true;
        }

        foreach ($this->coins as $val) {
            if (!empty($this->{$val . '_address'})) {
                return false;
            }
        }

        return true;
    }

    public function get_icon()
    {

        $icon = $this->show_branding ? '<img style="top: -5px; position:relative" width="120" src="' . esc_url(plugin_dir_url(dirname(__FILE__))) . 'static/files/200_logo_ca.png' . '" alt="' . esc_attr($this->get_title()) . '" />' : '';

        return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
    }

    function payment_fields()
    {
        try {
            $load_coins = self::load_coins();
        } catch (Exception $e) {
            ?>
            <div class="woocommerce-error">
                <?php echo __('Sorry, there has been an error.', 'woocommerce'); ?>
            </div>
            <?php
            return;
        }

        $has_picker = !empty($this->coins) && is_array($this->coins);
        $rendered_coins = [];
        if ($has_picker && is_array($load_coins)) {
            $apikey = $this->api_key;
            foreach ($this->coins as $val) {
                if (!isset($load_coins[$val]) || !is_array($load_coins[$val])) {
                    continue;
                }
                $addr = $this->{$val . '_address'};
                if (!empty($addr) || !empty($apikey)) {
                    $rendered_coins[$val] = $load_coins[$val];
                }
            }
        }

        $selected = (function_exists('WC') && WC() && WC()->session) ? (string) WC()->session->get('cryptapi_coin') : '';
        $show_logos = (bool) $this->show_crypto_logos;
        $selected_logo = '';
        if ($show_logos && $selected !== '' && isset($rendered_coins[$selected]['logo'])) {
            $selected_logo = esc_url($rendered_coins[$selected]['logo']);
        }

        $is_order_pay = function_exists('is_checkout_pay_page') && is_checkout_pay_page();
        if ($has_picker) {
            $this->enqueue_picker_style();
            if (!$is_order_pay || $show_logos) {
                $this->enqueue_checkout_script();
            }
        } elseif ($this->has_checkout_fee() && !$is_order_pay) {
            $this->enqueue_checkout_script();
        }
        ?>
        <div class="form-row form-row-wide cryptapi-payment-selection">
            <p class="cryptapi-picker-description"><?php echo esc_html($this->description); ?></p>
            <?php
            if ($has_picker) {
                $wrap_classes = 'cryptapi-coin-select-wrap';
                if ($show_logos) {
                    $wrap_classes .= ' has-logos';
                    if ($selected_logo !== '') {
                        $wrap_classes .= ' has-selected-logo';
                    }
                }
                ?>
                <ul class="cryptapi-coin-list">
                    <li>
                        <label class="cryptapi-sr-only" for="payment_cryptapi_coin">
                            <?php echo esc_html__('Please select a Cryptocurrency', 'cryptapi'); ?>
                        </label>
                        <div class="<?php echo esc_attr($wrap_classes); ?>"<?php echo $show_logos ? ' data-show-logos="1"' : ''; ?>>
                            <?php if ($show_logos) : ?>
                                <span class="cryptapi-coin-preview" aria-hidden="true"<?php echo $selected_logo === '' ? ' hidden' : ''; ?>>
                                    <img class="cryptapi-coin-preview-img"<?php echo $selected_logo !== '' ? ' src="' . esc_url($selected_logo) . '"' : ''; ?> alt="" width="20" height="20" />
                                </span>
                            <?php endif; ?>
                            <select name="cryptapi_coin" id="payment_cryptapi_coin" class="input-control cryptapi-coin-select">
                                <option value="none"<?php selected($selected === '' || $selected === 'none', true); ?>><?php echo esc_html__('Please select a Cryptocurrency', 'cryptapi'); ?></option>
                                <?php
                                foreach ($rendered_coins as $val => $coin_data) {
                                    $logo_url = isset($coin_data['logo']) ? esc_url($coin_data['logo']) : '';
                                    $crypto_name = isset($coin_data['name']) ? (string) $coin_data['name'] : strtoupper((string) $val);
                                    $option_label = __('Pay with', 'cryptapi') . ' ' . $crypto_name;
                                    ?>
                                    <option<?php echo ($show_logos && $logo_url !== '') ? ' data-image="' . $logo_url . '"' : ''; ?> value="<?php echo esc_attr($val); ?>"<?php selected($selected, $val); ?>><?php echo esc_html($option_label); ?></option>
                                    <?php
                                }
                                ?>
                            </select>
                        </div>
                    </li>
                </ul>
                <?php
            }
            ?>
        </div>
        <?php
    }

    function validate_fields()
    {
        $load_coins = self::load_coins();
        return array_key_exists(sanitize_text_field($_POST['cryptapi_coin'] ?? ''), $load_coins);
    }

    function process_payment($order_id)
    {
        global $woocommerce;

        $selected = sanitize_text_field($_POST['cryptapi_coin'] ?? '');

        if ($selected === 'none' || $selected === '') {
            wc_add_notice(__('Payment error: ', 'woocommerce') . ' ' . __('Please choose a cryptocurrency', 'cryptapi'), 'error');

            return null;
        }

        // Whitelist the submitted coin. validate_fields() only runs on the
        // classic checkout; the Blocks/Store-API path reaches process_payment
        // directly, so this is the single server-side check covering both flows
        // before $selected is used as a dynamic property and in outbound API URLs.
        if (!array_key_exists($selected, self::load_coins())) {
            wc_add_notice(__('Payment error: ', 'woocommerce') . ' ' . __('Please choose a cryptocurrency', 'cryptapi'), 'error');

            return null;
        }

        $api_key = $this->api_key;
        $addr = $this->{$selected . '_address'};

        if (!empty($addr) || !empty($api_key)) {
            $nonce = $this->generate_nonce();

            $callback_url = add_query_arg(array(
                'wc-api' => 'WC_Gateway_CryptAPI',
                'order_id' => $order_id,
                'nonce' => $nonce,
            ), trailingslashit(home_url('')));

            try {
                $order = new \WC_Order($order_id);

                if (in_array('woocommerce-subscriptions/woocommerce-subscriptions.php', apply_filters('active_plugins', get_option('active_plugins')))) {

                    if (wcs_order_contains_subscription($order_id)) {

                        $sign_up_fee = (\WC_Subscriptions_Order::get_sign_up_fee($order)) ? 0 : \WC_Subscriptions_Order::get_sign_up_fee($order);
                        $initial_payment = (\WC_Subscriptions_Order::get_total_initial_payment($order)) ? 0 : \WC_Subscriptions_Order::get_total_initial_payment($order);
                        $price_per_period = (\WC_Subscriptions_Order::get_recurring_total($order)) ? 0 : \WC_Subscriptions_Order::get_recurring_total($order);

                        $total = $sign_up_fee + $initial_payment + $price_per_period + $order->get_total('edit');

                        if ($total == 0) {
                            $order->add_meta_data('cryptapi_currency', $selected);
                            $order->save_meta_data();
                            $order->payment_complete();
                            $woocommerce->cart->empty_cart();

                            return array(
                                'result' => 'success',
                                'redirect' => $this->get_return_url($order)
                            );
                        }
                    }
                }

                // The blockchain fee was estimated from the session coin during
                // cart calculation; re-assert it here for the coin actually being
                // charged so a mismatched session coin cannot underpay it (P2).
                $this->reconcile_blockchain_fee($order, $selected);

                $total = $order->get_total('edit');

                $currency = $order->get_currency() ?: get_woocommerce_currency();

                $info = \CryptAPI\Utils\Api::get_info($selected);
                $min_tx = (is_object($info) && isset($info->minimum_transaction_coin))
                    ? self::positive_amount($info->minimum_transaction_coin)
                    : null;

                $crypto_total = self::positive_amount(\CryptAPI\Utils\Api::get_conversion($currency, $selected, $total, $this->disable_conversion));

                // Refuse the order when the minimum or the quote is missing. A
                // loose `null < ""` check let such orders through with an empty
                // total, which later counted as zero.
                if ($min_tx === null || $crypto_total === null) {
                    wc_add_notice(__('Payment error:', 'woocommerce') . ' ' . __('There was an error with the payment. Please try again.', 'cryptapi'), 'error');

                    return null;
                }

                if (bccomp($crypto_total, $min_tx, 8) < 0) {
                    wc_add_notice(__('Payment error:', 'woocommerce') . ' ' . __('Value too low, minimum is', 'cryptapi') . ' ' . $min_tx . ' ' . strtoupper($selected), 'error');

                    return null;
                }

                $ca = new \CryptAPI\Utils\Api($selected, $addr, $api_key, $callback_url, [], true);

                $addr_in = $ca->get_address();

                if (empty($addr_in)) {
                    wc_add_notice(__('Payment error:', 'woocommerce') . ' ' . __('There was an error with the payment. Please try again.', 'cryptapi'));

                    return null;
                }

                $qr_code_data_value = \CryptAPI\Utils\Api::get_static_qrcode($addr_in, $selected, $crypto_total, $this->qrcode_size);
                $qr_code_data = \CryptAPI\Utils\Api::get_static_qrcode($addr_in, $selected, '', $this->qrcode_size);

                $this->clear_last_attempt($order);
                $order->add_meta_data('cryptapi_version', CRYPTAPI_PLUGIN_VERSION);
                $order->add_meta_data('cryptapi_php_version', PHP_VERSION);
                $order->add_meta_data('cryptapi_nonce', $nonce);
                $order->add_meta_data('cryptapi_address', $addr_in);
                $order->add_meta_data('cryptapi_total', \CryptAPI\Utils\Helper::sig_fig($crypto_total, 8));
                $order->add_meta_data('cryptapi_order_total', $total);
                $order->add_meta_data('cryptapi_total_fiat', $total);
                $order->add_meta_data('cryptapi_currency', $selected);
                $order->add_meta_data('cryptapi_qr_code_value', $qr_code_data_value['qr_code']);
                $order->add_meta_data('cryptapi_qr_code', $qr_code_data['qr_code']);
                $order->add_meta_data('cryptapi_last_price_update', time());
                $order->update_meta_data('cryptapi_started_at', time());
                $order->add_meta_data('cryptapi_timeout', (int)$this->order_cancelation_timeout);
                $order->add_meta_data('cryptapi_cancelled', '0');
                $order->add_meta_data('cryptapi_min', $min_tx);
                $order->add_meta_data('cryptapi_history', json_encode([]));
                $order->add_meta_data('cryptapi_tolerance', $this->tolerance);
                $order->add_meta_data('cryptapi_callback_url', $callback_url);
                $order->add_meta_data('cryptapi_last_checked', $order->get_date_created()->getTimestamp());
                $order->save_meta_data();

                $load_coins = self::load_coins();

                // Each coin is ['name' => ..., 'logo' => ...]; fall back to the ticker.
                $coin_name = isset($load_coins[$selected]['name']) ? $load_coins[$selected]['name'] : strtoupper($selected);

                $order->update_status('on-hold', __('Awaiting payment', 'cryptapi') . ': ' . $coin_name);
                $woocommerce->cart->empty_cart();

                return array(
                    'result' => 'success',
                    'redirect' => $this->get_return_url($order)
                );

            } catch (Exception $e) {
                wc_add_notice(__('Payment error:', 'cryptapi') . 'Unknown coin', 'error');

                return null;
            }
        }

        wc_add_notice(__('Payment error:', 'woocommerce') . __('Payment could not be processed, please try again', 'cryptapi'), 'error');

        return null;
    }

    /**
     * Drops what an earlier attempt to pay this order left on it. get_meta()
     * returns the oldest value, so the new address, nonce and total would be
     * ignored, and with them the new payment. The order notes keep the payments
     * already received.
     */
    private function clear_last_attempt($order)
    {
        // A payment to an earlier address may still come in: keep what identifies it.
        $old = json_decode((string)$order->get_meta('cryptapi_old_nonces'), true) ?: [];
        $keys = [];

        // Collect values before deleting: delete_meta_data() clears every row
        // of the same key in place, which would hide duplicate rows still ahead
        // in the loop.
        foreach ($order->get_meta_data() as $meta) {
            // 'cryptapi_paid' only records that the renewal email was sent.
            if (strpos((string)$meta->key, 'cryptapi_') !== 0 || $meta->key === 'cryptapi_paid') {
                continue;
            }

            if ($meta->key === 'cryptapi_nonce' && (string)$meta->value !== '') {
                $old[] = (string)$meta->value;
            }

            $keys[$meta->key] = true;
        }

        foreach (array_keys($keys) as $key) {
            $order->delete_meta_data($key);
        }

        if ($old) {
            $order->add_meta_data('cryptapi_old_nonces', json_encode(array_values(array_unique($old))));
        }
    }

    /**
     * Whether a callback belongs to an earlier attempt to pay this order.
     */
    private function is_old_attempt($order, $nonce)
    {
        return $nonce !== '' && in_array($nonce, json_decode((string)$order->get_meta('cryptapi_old_nonces'), true) ?: [], true);
    }

    /**
     * Tells the store owner, once per transaction, about money that came in but
     * doesn't count towards the order.
     */
    private function note_uncounted_payment($order, $text, $amount, $coin, $txid)
    {
        $txid = (string)$txid;
        $noted = json_decode((string)$order->get_meta('cryptapi_late_txid'), true) ?: [];

        if (in_array($txid, $noted, true)) {
            return;
        }

        $order->add_order_note($text . ' ' . $amount . ' ' . strtoupper((string)$coin) . '. TXID: ' . $txid, false);
        $noted[] = $txid;
        $order->update_meta_data('cryptapi_late_txid', json_encode($noted));
        $order->save_meta_data();
    }

    function validate_payment()
    {
        $data = \CryptAPI\Utils\Api::process_callback($_GET);

        if (!$this->verify_signature($_SERVER)) {
            die('Sig not valid');
        }

        // Serialize concurrent callbacks for the same order so the
        // read-modify-write on cryptapi_history / cryptapi_total cannot race
        // and clobber a payment record. The named lock is released
        // automatically when this request ends (every exit below is a die(),
        // which closes the DB connection and releases the lock).
        global $wpdb;
        $lock_name = 'cryptapi_order_' . (int) $data['order_id'];
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 10));

        // '0' = timed out behind another callback for this order. Confirmed
        // callbacks get a 503 so the provider re-sends them. Pending ones carry
        // on as before: they are never re-sent, and a 503 would lose their
        // history entry. NULL (no lock function, e.g. a non-MySQL database
        // layer) also keeps the old behaviour.
        if ((string) $locked === '0' && (int) ($data['pending'] ?? 0) === 0) {
            status_header(503);
            die('*retry*');
        }

        $order = new \WC_Order($data['order_id']);

        $expected_nonce = (string) $order->get_meta('cryptapi_nonce');
        $given_nonce = isset($data['nonce']) ? (string) $data['nonce'] : '';

        if ($this->is_old_attempt($order, $given_nonce)) {
            if ((int) ($data['pending'] ?? 0) === 0) {
                $this->note_uncounted_payment($order, __('A payment was sent to the address of an earlier attempt to pay this order, so it was not counted. Please review it.', 'cryptapi'), $data['value_coin'], $data['coin'], $data['txid_in']);
            }

            die("*ok*");
        }

        // Constant-time compare; reject when the order has no stored nonce so
        // an empty/absent nonce can never satisfy a loose comparison.
        if ($expected_nonce === '' || !hash_equals($expected_nonce, $given_nonce)) {
            die("*ok*");
        }

        if ($order->is_paid()) {
            $history = json_decode((string) $order->get_meta('cryptapi_history'), true) ?: [];
            $uuid = isset($data['uuid']) ? (string) $data['uuid'] : '';
            $known_confirmed = $uuid !== '' && !empty($history[$uuid]) && (int) ($history[$uuid]['pending'] ?? 1) === 0;

            if ((int) ($data['pending'] ?? 0) === 0 && !$known_confirmed) {
                $this->note_uncounted_payment($order, __('A payment was confirmed after this order was already paid. Please review it.', 'cryptapi'), $data['value_coin'], $data['coin'], $data['txid_in']);
            }

            die("*ok*");
        }

        if ($order->get_status() === 'cancelled') {
            // The order stays cancelled, but the store owner must know that
            // money came in.
            if ((int) ($data['pending'] ?? 0) === 0) {
                $this->note_uncounted_payment($order, __('A payment was confirmed after this order was cancelled. Please review it.', 'cryptapi'), $data['value_coin'], $data['coin'], $data['txid_in']);
            }

            die("*ok*");
        }

        $order->update_meta_data('cryptapi_last_checked', time());
        $order->save_meta_data();

        // Actually process the callback data
        $this->process_callback_data($data, $order);
    }

    static function load_pubkey() {
        $transient = get_transient('cryptapi_pubkey');

        if (!empty($transient)) {
            $pubkey = $transient;
        } else {
            $pubkey = \CryptAPI\Utils\Api::get_pubkey();
            set_transient('cryptapi_pubkey', $pubkey, 86400);

            if (empty($pubkey)) {
                throw new Exception('Failed fetching the pubkey.');
            }
        }

        return $pubkey;
    }

    function verify_signature($server) {
        $pubkey = $this->load_pubkey();

        if (empty($pubkey) || !array_key_exists('HTTP_X_CA_SIGNATURE', $server)) {
            return false;
        }

        $signature = base64_decode($server['HTTP_X_CA_SIGNATURE'], true);

        if ($signature === false) {
            return false;
        }

        $algo = OPENSSL_ALGO_SHA256;

        $home_url = home_url('');

        $data = "$home_url$server[REQUEST_URI]";

        // openssl_verify() returns 1 (valid), 0 (invalid) or -1 (error).
        // Only 1 is a valid signature; 0 and -1 must both fail closed.
        // NOTE: never cast to (bool) here — (bool)(-1) === true would treat
        // a verification error as a valid signature.
        return openssl_verify($data, $signature, $pubkey, $algo) === 1;
    }

    function order_status()
    {
        $order_id = absint($_REQUEST['order_id'] ?? 0);
        $order_key = isset($_REQUEST['key']) ? sanitize_text_field(wp_unslash($_REQUEST['key'])) : '';

        $order = $order_id ? wc_get_order($order_id) : false;

        // This endpoint is unauthenticated (nopriv). Require the order key from
        // the customer's order-received URL as proof of ownership so it cannot
        // be used to enumerate and read arbitrary orders' payment data or to
        // force refresh_value() writes / outbound API calls on other orders.
        // Nor may it touch an order that was moved to another payment method.
        if (!$order instanceof \WC_Order || $order->get_payment_method() !== $this->id
            || $order_key === '' || !hash_equals((string) $order->get_order_key(), $order_key)) {
            echo json_encode(['status' => 'error', 'error' => 'Not a valid order_id']);
            die();
        }

        // Set while a callback holds the order: it may be paying it right now.
        $busy = false;

        try {
            $counter_calc = (int)$order->get_meta('cryptapi_last_price_update') + (int)$this->refresh_value_interval - time();

            if (!$order->is_paid()) {
                $updated = $this->refresh_value($order);

                if ($updated) {
                    $order = $this->fresh_order($order_id) ?: new \WC_Order($order_id);
                    $counter_calc = (int)$order->get_meta('cryptapi_last_price_update') + (int)$this->refresh_value_interval - time();
                }

                if ($this->settle_from_poll($order)) {
                    $order = wc_get_order($order_id);
                }

                // The page stops checking once the time to pay runs out, so cancel
                // here instead of waiting for the cron job.
                if ($this->is_expired($order)) {
                    $busy = !$this->expire_order($order_id);
                    $order = $this->fresh_order($order_id) ?: $order;
                }
            }

            $showMinFee = '0';

            $history = json_decode($order->get_meta('cryptapi_history'), true);

            $cryptapi_total = $order->get_meta('cryptapi_total');
            $order_total = $order->get_total('edit');

            $calc = $this->calc_order($history, $cryptapi_total, $order_total);

            $already_paid = $calc['already_paid'];
            $already_paid_fiat = $calc['already_paid_fiat'];

            $min_tx = (float)$order->get_meta('cryptapi_min');

            $remaining_pending = $calc['remaining_pending'];
            $remaining_fiat = $calc['remaining_fiat'];

            $cryptapi_pending = 0;

            // Payments that came after the time limit don't count here.
            $due = $this->calc_in_time($order);
            $covered = $due !== null ? $due['remaining_pending'] <= 0 : $remaining_pending <= 0;
            $expired = !$busy && $this->is_expired($order);
            $cancelled = $order->has_status(['cancelled', 'refunded', 'failed']);

            if ($covered && !$expired && !$cancelled && !$order->is_paid() && !empty($history)) {
                $cryptapi_pending = 1;
            }

            if ($remaining_pending <= $min_tx && $remaining_pending > 0) {
                $remaining_pending = $min_tx;
                $showMinFee = 1;
            }

            // Match the crypto amount shown on the page at the current rate.
            if ((float)$cryptapi_total > 0) {
                $remaining_fiat = round((float)$order_total * (float)$remaining_pending / (float)$cryptapi_total, wc_get_price_decimals());
            }

            $data = [
                'is_paid' => $order->is_paid(),
                'is_pending' => $cryptapi_pending,
                'prompt_order_eligible' => $order->has_status(array('pending', 'on-hold')) && (float)$order_total > 0,
                'qr_code_value' => $order->get_meta('cryptapi_qr_code_value'),
                'cancelled' => $cancelled ? 1 : 0,
                'expired' => $expired ? 1 : 0,
                'expired_message' => self::expired_message(),
                'coin' => strtoupper($order->get_meta('cryptapi_currency')),
                'show_min_fee' => $showMinFee,
                'order_history' => json_decode($order->get_meta('cryptapi_history'), true),
                'counter' => (string) max(0, $counter_calc),
                'crypto_total' => (float)$order->get_meta('cryptapi_total'),
                'already_paid' => $already_paid,
                'remaining' => (float)$remaining_pending <= 0 ? 0 : $remaining_pending,
                'fiat_remaining' => (float)$remaining_fiat <= 0 ? 0 : $remaining_fiat,
                'already_paid_fiat' => (float)$already_paid_fiat <= 0 ? 0 : $already_paid_fiat,
                'fiat_symbol' => get_woocommerce_currency_symbol($order->get_currency()),
            ];

            echo json_encode($data);
            die();

        } catch (Exception $e) {
            //
        }

        echo json_encode(['status' => 'error', 'error' => 'Not a valid order_id']);
        die();
    }

    /**
     * Earliest UTC timestamp reported in a callback's logs, or null if unreadable.
     * Logs arrive newest first in d/m/Y H:i:s UTC.
     */
    private static function log_first_seen($logs)
    {
        $oldest = end($logs);
        $dt = \DateTimeImmutable::createFromFormat('!d/m/Y H:i:s', (string)($oldest->timestamp ?? ''), new \DateTimeZone('UTC'));

        return $dt ? $dt->getTimestamp() : null;
    }

    function validate_logs()
    {
        check_ajax_referer('cryptapi_validate_logs');

        if (!current_user_can('edit_shop_orders')) {
            wp_send_json_error('forbidden', 403);
        }

        $order_id = absint($_REQUEST['order_id'] ?? 0);
        $order = $order_id ? wc_get_order($order_id) : false;

        if (!$order) {
            wp_send_json_error('invalid order', 404);
        }

        try {

            $callbacks = \CryptAPI\Utils\Api::check_logs($order->get_meta('cryptapi_callback_url'), $order->get_meta('cryptapi_currency'), $this->api_key);

            if ($callbacks === false) {
                wp_send_json_error(__('The payments could not be checked. Please try again. If it keeps failing, check the plugin settings.', 'cryptapi'));
            }

            $order->update_meta_data('cryptapi_last_checked', time());
            $order->save_meta_data();

            if ($callbacks) {
                $shop_cancelled = $order->get_status() === 'cancelled' && $order->get_meta('cryptapi_cancelled') !== '1';

                foreach ($callbacks as $callback) {
                    $logs = $callback->logs ?? [];
                    if (empty($logs) || empty($logs[0]->request_url)) {
                        continue;
                    }

                    $request_url = parse_url($logs[0]->request_url);
                    parse_str($request_url['query'] ?? '', $data);

                    // Read the history afresh: the previous replay may have changed it.
                    $history = json_decode($order->get_meta('cryptapi_history'), true) ?: [];
                    $uuid = $data['uuid'] ?? '';

                    if ($shop_cancelled) {
                        $known_confirmed = $uuid !== '' && !empty($history[$uuid]) && (int)($history[$uuid]['pending'] ?? 1) === 0;
                        if ((int)($data['pending'] ?? 0) === 0 && !$known_confirmed) {
                            $this->note_uncounted_payment(
                                $order,
                                __('A payment was confirmed after this order was cancelled. Please review it.', 'cryptapi'),
                                $data['value_coin'] ?? '',
                                $data['coin'] ?? '',
                                $data['txid_in'] ?? ''
                            );
                        }
                        continue;
                    }

                    // Replay new payments and every confirmed one. A confirmed
                    // payment can be recorded without the order completing (its
                    // total was unavailable, or the callback crashed), and a
                    // replay is safe: notes are matched by TXID. Skip a pending
                    // log for a payment already recorded, so a replay never
                    // marks a confirmed payment as pending again.
                    if ($uuid !== '' && (empty($history[$uuid]) || (int)($data['pending'] ?? 0) === 0)) {
                        $this->process_callback_data($data, $order, true, self::log_first_seen($logs));
                    }
                }
            }
            die();
        } catch (Exception $e) {
            //
        }
        die();
    }

    function process_callback_data($data, $order, $validation = false, $seen_at = null)
    {
        $coin = $data['coin'];

        $saved_coin = $order->get_meta('cryptapi_currency');

        $paid = $data['value_coin'];

        $min_tx = (float)$order->get_meta('cryptapi_min');

        $crypto_coin = strtoupper($order->get_meta('cryptapi_currency'));

        $history = json_decode($order->get_meta('cryptapi_history'), true);

        if ($coin !== $saved_coin) {
            $order->add_order_note(
                '[MISSMATCHED PAYMENT] Registered a ' . $paid . ' ' . strtoupper($coin) . '. Order not confirmed because requested currency is ' . $crypto_coin . '. If you wish, you may confirm it manually. (Funds were already forwarded to you).'
            );

            die("*ok*");
        }

        if (!$data['uuid']) {
            if (!$validation) {
                die("*ok*");
            } else {
                return;
            }
        }

        if (empty($history) && $order->get_meta('cryptapi_timeout') === '') {
            // An order still unpaid at upgrade keeps the current timeout once
            // its first payment arrives; orders paid before the update stay unlimited.
            $order->update_meta_data('cryptapi_timeout', (int)$this->order_cancelation_timeout);
        }

        $was_confirmed = !empty($history[$data['uuid']]) && (int)($history[$data['uuid']]['pending'] ?? 1) === 0;

        if (empty($history[$data['uuid']])) {
            $conversion = json_decode(stripcslashes($data['value_coin_convert']), true);

            $history[$data['uuid']] = [
                'timestamp' => time(),
                'value_paid' => \CryptAPI\Utils\Helper::sig_fig($paid, 8),
                'value_paid_fiat' => $conversion[strtoupper($order->get_currency())],
                'pending' => $data['pending']
            ];
        } elseif ((int)$data['pending'] === 0) {
            // Never back to pending: a late pending notice may follow the confirmed one.
            $history[$data['uuid']]['pending'] = $data['pending'];
        }

        if ($seen_at !== null) {
            // On a replay, keep the earlier of the stored time and the provider's first report.
            $stored = !empty($history[$data['uuid']]['timestamp']) ? (int)$history[$data['uuid']]['timestamp'] : $seen_at;
            $history[$data['uuid']]['timestamp'] = min($stored, $seen_at);
        }

        $order->update_meta_data('cryptapi_history', json_encode($history));
        $this->sync_order_total($order);
        $order->save_meta_data();

        // A failed rate refresh in <= 5.2.6 could store a total of "0", and the
        // next notification then completed the order. Never compute payment
        // state on an invalid total.
        $crypto_total = self::positive_amount($order->get_meta('cryptapi_total'));

        // Confirmed callbacks (and admin replays of them) try one re-quote.
        // Pending ones don't: they are never re-sent, and the next poll repairs
        // the total (see refresh_value()).
        if ($crypto_total === null && (int)$data['pending'] === 0) {
            $crypto_total = $this->requote_total($order);

            if ($crypto_total !== null) {
                $order->save_meta_data();
            }
        }

        if ($crypto_total === null) {
            if ($order->get_meta('cryptapi_total_unavailable') !== '1') {
                $order->add_order_note(
                    sprintf(
                        /* translators: 1: amount paid, 2: coin, 3: transaction ID */
                        __('Crypto total unavailable: payment of %1$s %2$s (TXID: %3$s) recorded, order not completed yet. It completes once a valid total is available and confirmed payments cover it, which may need another confirmed callback or the "Check for Callbacks" button.', 'cryptapi'),
                        $paid,
                        $crypto_coin,
                        $data['txid_in']
                    ),
                    false
                );
                $order->update_meta_data('cryptapi_total_unavailable', '1');
                $order->save_meta_data();
            }

            if ($validation) {
                return;
            }

            if ((int)$data['pending'] === 0) {
                status_header(503); // the provider re-sends confirmed callbacks that don't get HTTP 200
                die('*retry*');
            }

            die('*ok*');
        }

        // Only payments that came within the time limit complete the order.
        $calc = $this->calc_in_time($order);
        $expired = $this->is_expired($order);

        $remaining = $calc['remaining'];
        $remaining_pending = $calc['remaining_pending'];

        $order_notes = $this->get_private_order_notes($order);

        $has_pending = false;
        $has_confirmed = false;

        foreach ($order_notes as $note) {
            $note_content = $note['note_content'];

            if (strpos((string)$note_content, 'PENDING') !== false && strpos((string)$note_content, (string)$data['txid_in']) !== false) {
                $has_pending = true;
            }

            if (strpos((string)$note_content, 'CONFIRMED') !== false && strpos((string)$note_content, (string)$data['txid_in']) !== false) {
                $has_confirmed = true;
            }
        }

        if (!$has_pending) {
            $order->add_order_note(
                '[PENDING] ' .
                __('User sent a payment of', 'cryptapi') . ' ' .
                $paid . ' ' . $crypto_coin .
                '. TXID: ' . $data['txid_in']
            );
        }

        if (!$has_confirmed && (int)$data['pending'] === 0) {
            $order->add_order_note(
                '[CONFIRMED] ' . __('User sent a payment of', 'cryptapi') . ' ' .
                $paid . ' ' . $crypto_coin .
                '. TXID: ' . $data['txid_in']
            );

            if ($remaining > 0 && !$expired && !$order->has_status('cancelled')) {
                if ($remaining <= $min_tx) {
                    $order->add_order_note(__('Payment detected and confirmed. Customer still need to send', 'cryptapi') . ' ' . $min_tx . ' ' . $crypto_coin, false);
                } else {
                    $order->add_order_note(__('Payment detected and confirmed. Customer still need to send', 'cryptapi') . ' ' . $remaining . ' ' . $crypto_coin, false);
                }
            }
        }

        if ($remaining <= 0) {
            if (self::is_held($order) || (!$order->is_paid() && self::was_paid($order) && ($was_confirmed || (int)$data['pending'] !== 0))) {
                $paid_now = $history[$data['uuid']]['value_paid'] ?? '0';
                $counted = !empty($this->payments_in_time($order, [$history[$data['uuid']]]));
                if (!$was_confirmed && (int)$data['pending'] === 0 && $counted
                    && bccomp(bcadd(number_format($remaining, 8, '.', ''), (string)$paid_now, 8), '0', 8) > 0) {
                    $order->add_order_note(__('The crypto payments received cover this order in full. It stays on hold until you change its status.', 'cryptapi'), false);
                }
                $order->save();
                if (!$validation) {
                    die("*ok*");
                }
                return;
            }

            /**
             * Changes the order Status to Paid
             */
            $was_paid = $order->is_paid();
            if ($order->get_meta('cryptapi_cancelled') === '1') {
                $order->update_meta_data('cryptapi_cancelled', '0');
            }
            $this->refresh_date_paid($order);
            $order->payment_complete($data['address_in']);
            $this->maybe_complete_virtual_order($order);

            if (!$was_paid && $order->is_paid() && self::is_overpaid($history, $crypto_total, $order->get_meta('cryptapi_min'))) {
                $order->add_order_note(__('The customer paid more than the order total. Please review the payments received.', 'cryptapi'), false);
            }

            $order->save();

            if (!$validation) {
                die("*ok*");
            } else {
                return;
            }
        }

        if ($expired) {
            $this->note_expired($order);
            $order->save();

            if (!$validation) {
                die("*ok*");
            }

            return;
        }

        /**
         * Refreshes the QR Code. If payment is marked as completed, it won't get here.
         */
        if ($remaining <= $min_tx) {
            $order->update_meta_data('cryptapi_qr_code_value', \CryptAPI\Utils\Api::get_static_qrcode($order->get_meta('cryptapi_address'), $order->get_meta('cryptapi_currency'), $min_tx, $this->qrcode_size)['qr_code']);
        } else {
            $order->update_meta_data('cryptapi_qr_code_value', \CryptAPI\Utils\Api::get_static_qrcode($order->get_meta('cryptapi_address'), $order->get_meta('cryptapi_currency'), $remaining_pending, $this->qrcode_size)['qr_code']);
        }

        $order->save();

        if (!$validation) {
            die("*ok*");
        }
    }

    private function asset_url($relative_path)
    {
        if (function_exists('plugins_url') && defined('CRYPTAPI_PLUGIN_FILE')) {
            return plugins_url($relative_path, CRYPTAPI_PLUGIN_FILE);
        }

        return CRYPTAPI_PLUGIN_URL . ltrim($relative_path, '/');
    }

    public function enqueue_receipt_style()
    {
        wp_enqueue_style(
            'ca-loader-css',
            $this->asset_url('static/cryptapi.css'),
            array(),
            CRYPTAPI_PLUGIN_VERSION
        );
    }

    public function maybe_enqueue_receipt_styles()
    {
        if (!function_exists('is_order_received_page') || !is_order_received_page()) {
            return;
        }

        $raw_order_id = function_exists('get_query_var') ? get_query_var('order-received', '') : '';
        if (($raw_order_id === '' || $raw_order_id === null) && isset($GLOBALS['wp']->query_vars['order-received'])) {
            $raw_order_id = $GLOBALS['wp']->query_vars['order-received'];
        }

        if ((!is_int($raw_order_id) && !is_string($raw_order_id)) || preg_match('/\A[0-9]+\z/', (string) $raw_order_id) !== 1) {
            return;
        }

        $order_id = (int) $raw_order_id;
        if ($order_id <= 0) {
            return;
        }

        if (!isset($_GET['key']) || !is_string($_GET['key'])) {
            return;
        }

        $order_key = function_exists('wp_unslash') ? wp_unslash($_GET['key']) : $_GET['key'];
        $order_key = function_exists('wc_clean') ? wc_clean($order_key) : sanitize_text_field($order_key);
        if (!is_string($order_key) || $order_key === '') {
            return;
        }

        if (!function_exists('wc_get_order')) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return;
        }

        if (!$order->key_is_valid($order_key)) {
            return;
        }

        if ($order->get_payment_method() !== $this->id) {
            return;
        }

        $this->enqueue_receipt_style();
    }

    private function receipt_init_script($ajax_url)
    {
        $encoded_url = function_exists('wp_json_encode')
            ? wp_json_encode($ajax_url, JSON_HEX_TAG | JSON_HEX_AMP)
            : json_encode($ajax_url, JSON_HEX_TAG | JSON_HEX_AMP);

        if (!is_string($encoded_url)) {
            return '';
        }

        return '(function(u){function r(){if(window.cryptapiReceipt&&typeof window.cryptapiReceipt.init==="function"){window.cryptapiReceipt.init(u);}else{window.__cryptapiReceiptUrl=u;}}if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",r,{once:true});}else{r();}})(' . $encoded_url . ');';
    }

    private static function is_zero_amount($value): bool
    {
        if (is_int($value)) {
            return $value === 0;
        }

        if (is_float($value)) {
            return is_finite($value) && $value === 0.0;
        }

        if (!is_string($value)) {
            return false;
        }

        return preg_match('/\A0+(?:\.0+)?\z/', $value) === 1;
    }

    private function disarm_early_thankyou()
    {
        $this->pending_early_thankyou_order_id = null;
        remove_action('woocommerce_after_template_part', array($this, 'render_classic_early_thankyou'), 10);
        remove_filter('render_block_woocommerce/order-confirmation-status', array($this, 'append_blocks_early_thankyou'), 10);
    }

    public function prepare_early_thankyou($order_id)
    {
        $this->disarm_early_thankyou();

        if (WC_CryptAPI_Gateway::$HAS_TRIGGERED || !is_order_received_page()) {
            return;
        }

        $raw_query_id = get_query_var('order-received', '');
        if (($raw_query_id === '' || $raw_query_id === null) && isset($GLOBALS['wp']->query_vars['order-received'])) {
            $raw_query_id = $GLOBALS['wp']->query_vars['order-received'];
        }

        if (
            (!is_int($order_id) && !is_string($order_id)) ||
            (!is_int($raw_query_id) && !is_string($raw_query_id)) ||
            preg_match('/\A[0-9]+\z/', (string) $order_id) !== 1 ||
            preg_match('/\A[0-9]+\z/', (string) $raw_query_id) !== 1 ||
            (int) $order_id <= 0 ||
            (int) $raw_query_id !== (int) $order_id
        ) {
            return;
        }

        $order_id = (int) $order_id;
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order || $order->get_payment_method() !== $this->id || $order->has_status('failed')) {
            return;
        }

        $this->pending_early_thankyou_order_id = $order_id;
        add_action('woocommerce_after_template_part', array($this, 'render_classic_early_thankyou'), 10, 4);
        add_filter('render_block_woocommerce/order-confirmation-status', array($this, 'append_blocks_early_thankyou'), 10, 1);
    }

    public function render_classic_early_thankyou($template_name, $template_path = '', $located = '', $args = array())
    {
        if ($template_name !== 'checkout/order-received.php') {
            return;
        }

        if ($this->pending_early_thankyou_order_id === null || WC_CryptAPI_Gateway::$HAS_TRIGGERED) {
            $this->disarm_early_thankyou();
            return;
        }

        if (
            !is_array($args) ||
            !isset($args['order']) ||
            !$args['order'] instanceof \WC_Order ||
            (int) $args['order']->get_id() !== $this->pending_early_thankyou_order_id
        ) {
            return;
        }

        $this->thankyou_page($this->pending_early_thankyou_order_id);
    }

    public function append_blocks_early_thankyou($block_content)
    {
        if (
            $this->pending_early_thankyou_order_id === null ||
            WC_CryptAPI_Gateway::$HAS_TRIGGERED ||
            !is_string($block_content) ||
            trim($block_content) === ''
        ) {
            $this->disarm_early_thankyou();
            return $block_content;
        }

        ob_start();
        try {
            $this->thankyou_page($this->pending_early_thankyou_order_id);
            $panel_html = ob_get_clean();
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            throw $e;
        }

        return is_string($panel_html) && trim($panel_html) !== ''
            ? $block_content . '<div class="alignwide">' . $panel_html . '</div>'
            : $block_content;
    }

    function thankyou_page($order_id)
    {
        $this->disarm_early_thankyou();

        if (WC_CryptAPI_Gateway::$HAS_TRIGGERED) {
            return;
        }
        WC_CryptAPI_Gateway::$HAS_TRIGGERED = true;

        $order = new \WC_Order($order_id);

        if (!$order->is_paid() && !$order->has_status(['pending', 'on-hold', 'cancelled'])) {
            return;
        }

        // run value conversion
        $updated = $this->refresh_value($order);

        if ($updated) {
            $order = $this->fresh_order($order_id) ?: new \WC_Order($order_id);
        }

        $total = $order->get_total();
        $is_paid = $order->is_paid();
        $is_cancelled = !$is_paid && $order->has_status('cancelled');
        $is_expired = !$is_paid && !$is_cancelled && $this->is_expired($order);
        $is_processing = false;
        if (!$is_paid && !$is_cancelled && !$is_expired
            && !empty(json_decode((string)$order->get_meta('cryptapi_history'), true))) {
            $due = $this->calc_in_time($order);
            $is_processing = $due !== null && $due['remaining_pending'] <= 0;
        }
        $show_payment_details = $total > 0 && !$is_paid && !$is_cancelled && !$is_expired && !$is_processing;

        $coins = self::load_coins();
        $currency_symbol = get_woocommerce_currency_symbol($order->get_currency());
        $address_in = $order->get_meta('cryptapi_address');
        $crypto_value = $order->get_meta('cryptapi_total');
        $crypto_coin = $order->get_meta('cryptapi_currency');
        $qr_code_img_value = $order->get_meta('cryptapi_qr_code_value');
        $qr_code_img = $order->get_meta('cryptapi_qr_code');
        $qr_code_setting = $this->get_option('qrcode_setting');
        $color_scheme = $this->get_option('color_scheme');
        $min_tx = $order->get_meta('cryptapi_min');

        $ajax_url = add_query_arg(array(
            'action' => 'cryptapi_order_status',
            'order_id' => $order_id,
            'key' => $order->get_order_key(),
        ), home_url('/wp-admin/admin-ajax.php'));

        wp_enqueue_script('ca-payment', $this->asset_url('static/payment.js'), array(), CRYPTAPI_PLUGIN_VERSION, true);
        wp_add_inline_script('ca-payment', $this->receipt_init_script($ajax_url));
        $this->enqueue_receipt_style();

        $allowed_to_value = array(
            'btc',
            'eth',
            'bch',
            'ltc',
            'miota',
            'xmr',
        );

        $crypto_allowed_value = false;

        $conversion_timer = max(0, ((int)$order->get_meta('cryptapi_last_price_update') + (int)$this->refresh_value_interval) - time());
        $cancel_timer = max(0, (int)$this->payment_deadline($order) - time());

        if (in_array($crypto_coin, $allowed_to_value, true)) {
            $crypto_allowed_value = true;
        }

        $coin_name = (isset($coins[$crypto_coin]['name']) && is_string($coins[$crypto_coin]['name']))
            ? $coins[$crypto_coin]['name']
            : strtoupper((string) $crypto_coin);
        $qr_size = (int) $this->qrcode_size > 0 ? (int) $this->qrcode_size : 300;
        $show_payment_prompt = $order->has_status(array('pending', 'on-hold'))
            && !$order->is_paid()
            && !(int) $order->get_meta('cryptapi_cancelled')
            && is_string($address_in)
            && trim($address_in) !== '';
        ?>
        <div id="ca_payment_section" class="ca_payment-panel <?php echo esc_attr($color_scheme) ?>">
            <div class="ca_payment_details">
                <?php
                if ($show_payment_details) {
                    ?>
                    <div class="ca_payments_wrapper">
                        <?php if ($show_payment_prompt) { ?>
                            <p class="ca_payment_prompt" hidden><?php echo esc_html__('Please complete your payment using the details below.', 'cryptapi'); ?></p>
                        <?php } ?>
                        <div class="ca_payments_main">
                            <div class="ca_details_box">
                                <div class="ca_details_heading">
                                    <h2 class="ca_coin_heading"><?php echo esc_html($coin_name); ?></h2>
                                    <div class="ca_loader" aria-hidden="true"></div>
                                </div>
                                <div class="ca_details_text">
                                    <button type="button" class="ca_copy ca_details_copy"
                                            data-tocopy="<?php echo esc_attr($crypto_value); ?>">
                                        <span><b class="ca_value"><?php echo esc_html($crypto_value); ?></b></span>
                                        <span class="ca_ticker"><b><?php echo esc_html(strtoupper($crypto_coin)); ?></b></span>
                                        <span class="ca_copy_affordance" aria-hidden="true">
                                            <svg class="ca_icon_svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <g class="ca_copy_glyph">
                                                    <rect width="14" height="14" x="8" y="8" rx="2" ry="2"/>
                                                    <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>
                                                </g>
                                                <path class="ca_check_glyph" d="M4 12l5 5L20 6" pathLength="1" opacity="0"/>
                                            </svg>
                                        </span>
                                        <span class="ca_tooltip ca_copy_icon_tooltip tip"><?php echo esc_html__('COPY', 'cryptapi'); ?></span>
                                        <span class="ca_tooltip ca_copy_icon_tooltip success" role="status"
                                              style="display: none"><?php echo esc_html__('COPIED!', 'cryptapi'); ?></span>
                                    </button>
                                    <div class="ca_fiat_equiv">&#8776; <?php echo esc_html($currency_symbol); ?><span class="ca_fiat_total"><?php echo esc_html($total); ?></span></div>
                                </div>
                                <div class="ca_payment_notification ca_notification_payment_received"
                                     style="display: none;">
                                    <?php echo sprintf(esc_attr(__('So far you sent %1s. Please send a new payment to complete the order, as requested above', 'cryptapi')),
                                        '<strong><span class="ca_notification_ammount"></span></strong>'
                                    ); ?>
                                </div>
                                <div class="ca_payment_notification ca_notification_remaining" style="display: none">
                                    <?php echo '<strong>' . esc_attr(__('Notice', 'cryptapi')) . '</strong>: ' . sprintf(esc_attr(__('For technical reasons, the minimum amount for each transaction is %1s, so we adjusted the value by adding the remaining to it.', 'cryptapi')),
                                            $min_tx . ' ' . esc_attr(strtoupper($coin_name)),
                                            '<span class="ca_notification_remaining"></span>'
                                        ); ?>
                                </div>
                                <div class="ca_address_section">
                                    <div class="ca_address_label"><?php echo esc_html__('ADDRESS', 'cryptapi'); ?></div>
                                    <div class="ca_details_input">
                                        <span class="ca_address_value"><?php echo esc_html($address_in); ?></span>
                                        <button type="button" class="ca_copy ca_copy_icon"
                                                aria-label="<?php echo esc_attr(__('COPY', 'cryptapi')); ?>"
                                                data-tocopy="<?php echo esc_attr($address_in); ?>">
                                            <svg class="ca_icon_svg" aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <g class="ca_copy_glyph">
                                                    <rect width="14" height="14" x="8" y="8" rx="2" ry="2"/>
                                                    <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>
                                                </g>
                                                <path class="ca_check_glyph" d="M4 12l5 5L20 6" pathLength="1" opacity="0"/>
                                            </svg>
                                            <span class="ca_tooltip ca_copy_icon_tooltip tip"><?php echo esc_html__('COPY', 'cryptapi'); ?></span>
                                            <span class="ca_tooltip ca_copy_icon_tooltip success" role="status"
                                                  style="display: none"><?php echo esc_html__('COPIED!', 'cryptapi'); ?></span>
                                        </button>
                                    </div>
                                </div>
                                <?php
                                if (!empty($min_tx) && (float)$min_tx > 0) {
                                    $min_tx_display = (strpos($min_tx, '.') !== false)
                                        ? rtrim(rtrim($min_tx, '0'), '.')
                                        : $min_tx;
                                    ?>
                                    <div class="ca_min_amount">
                                        <?php echo sprintf(
                                            esc_html__('Minimum amount per transaction: %s', 'cryptapi'),
                                            '<strong>' . esc_html($min_tx_display) . ' ' . esc_html(strtoupper($coin_name)) . '</strong>'
                                        ); ?>
                                    </div>
                                    <?php
                                }
                                if ((int)$this->refresh_value_interval != 0) {
                                    ?>
                                    <div class="ca_time_refresh">
                                        <?php echo sprintf(esc_attr(__('The %1s conversion rate will be adjusted in', 'cryptapi')),
                                            esc_attr(strtoupper($coin_name))
                                        ); ?>
                                        <span class="ca_time_seconds_count"
                                              data-soon="<?php echo esc_attr(__('a moment', 'cryptapi')); ?>"
                                              data-seconds="<?php echo esc_attr($conversion_timer); ?>"><?php echo esc_html($conversion_timer >= 3600 ? sprintf('%02d:%02d:%02d', intdiv($conversion_timer, 3600), intdiv($conversion_timer % 3600, 60), $conversion_timer % 60) : sprintf('%02d:%02d', intdiv($conversion_timer, 60), $conversion_timer % 60)); ?></span>
                                    </div>
                                    <?php
                                }
                                if ($this->payment_deadline($order) !== null) {
                                    ?>
                                    <span class="ca_notification_cancel"
                                          data-text="<?php echo esc_attr__('Order will be cancelled in less than a minute.', 'cryptapi'); ?>">
                                        <?php echo sprintf(esc_attr(__('This order will be valid for %s', 'cryptapi')), '<strong><span class="ca_cancel_timer" data-timestamp="' . esc_attr($cancel_timer) . '">' . date('H:i', $cancel_timer) . '</span></strong>'); ?>
                                    </span>
                                    <?php
                                }
                                ?>
                                <div class="ca_send_warning">
                                    <?php echo esc_attr(__('Note: If using an exchange please add the exchange fee to the sent amount. Exchanges usually deduct the fee from the sent amount.', 'cryptapi')); ?>
                                </div>
                            </div>

                            <div class="ca_qr_column" style="--ca-qr-size: <?php echo (int) $qr_size; ?>px;">
                                <div class="ca_qrcode_wrapper" style="--ca-qr-size: <?php echo (int) $qr_size; ?>px;">
                                    <?php
                                    if ($crypto_allowed_value == true) {
                                        ?>
                                        <div class="inner-wrapper">
                                            <figure>
                                                <div class="ca_qrcode_frame">
                                                    <?php
                                                    if ($qr_code_setting != 'hide_ammount') {
                                                        ?>
                                                        <img class="ca_qrcode no_value" <?php
                                                        if ($qr_code_setting == 'ammount') {
                                                            echo 'style="display:none;"';
                                                        }
                                                        ?> src="data:image/png;base64,<?php echo esc_attr($qr_code_img); ?>"
                                                             alt="<?php echo esc_attr(__('QR Code without value', 'cryptapi')); ?>"/>
                                                        <?php
                                                    }
                                                    if ($qr_code_setting != 'hide_without_ammount') {
                                                        ?>
                                                        <img class="ca_qrcode value" <?php
                                                        if ($qr_code_setting == 'without_ammount') {
                                                            echo 'style="display:none;"';
                                                        }
                                                        ?> src="data:image/png;base64,<?php echo esc_attr($qr_code_img_value); ?>"
                                                             alt="<?php echo esc_attr(__('QR Code with value', 'cryptapi')); ?>"/>
                                                        <?php
                                                    }
                                                    ?>
                                                </div>
                                            </figure>
                                            <?php
                                            if ($qr_code_setting != 'hide_ammount' && $qr_code_setting != 'hide_without_ammount') {
                                                ?>
                                                <div class="ca_qrcode_buttons">
                                                <?php
                                                if ($qr_code_setting != 'hide_without_ammount') {
                                                    $no_val_active = ($qr_code_setting == 'without_ammount');
                                                    ?>
                                                    <button type="button" class="ca_qrcode_btn no_value<?php echo $no_val_active ? ' active' : ''; ?>"
                                                            aria-pressed="<?php echo $no_val_active ? 'true' : 'false'; ?>"
                                                            aria-label="<?php echo esc_attr(__('Show QR Code without value', 'cryptapi')); ?>">
                                                        <?php echo esc_attr(__('ADDRESS', 'cryptapi')); ?>
                                                    </button>
                                                    <?php
                                                }
                                                if ($qr_code_setting != 'hide_ammount') {
                                                    $val_active = ($qr_code_setting == 'ammount');
                                                    ?>
                                                    <button type="button" class="ca_qrcode_btn value<?php echo $val_active ? ' active' : ''; ?>"
                                                            aria-pressed="<?php echo $val_active ? 'true' : 'false'; ?>"
                                                            aria-label="<?php echo esc_attr(__('Show QR Code with value', 'cryptapi')); ?>">
                                                        <?php echo esc_attr(__('WITH AMOUNT', 'cryptapi')); ?>
                                                    </button>
                                                    </div>
                                                    <?php
                                                }
                                            }
                                            ?>
                                        </div>
                                        <?php
                                    } else {
                                        ?>
                                        <div class="inner-wrapper">
                                            <figure>
                                                <div class="ca_qrcode_frame">
                                                    <img class="ca_qrcode no_value"
                                                         src="data:image/png;base64,<?php echo esc_attr($qr_code_img); ?>"
                                                         alt="<?php echo esc_attr(__('QR Code without value', 'cryptapi')); ?>"/>
                                                </div>
                                            </figure>
                                            <div class="ca_qrcode_buttons">
                                                <button type="button" class="ca_qrcode_btn no_value active"
                                                        aria-pressed="true"
                                                        aria-label="<?php echo esc_attr(__('Show QR Code without value', 'cryptapi')); ?>">
                                                    <?php echo esc_attr(__('ADDRESS', 'cryptapi')); ?>
                                                </button>
                                            </div>
                                        </div>
                                        <?php
                                    }
                                    ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php
                }
                if (self::is_zero_amount($total) && !$is_cancelled && !$is_expired) {
                    ?>
                    <style>
                        .ca_payment_confirmed {
                            display: block !important;
                            height: 100% !important;
                        }
                    </style>
                    <?php
                }
                ?>
                <div class="ca_payment_processing"<?php echo $is_processing ? '' : ' style="display: none;"'; ?>>
                    <div class="ca_payment_processing_icon">
                        <div class="ca_loader_payment_processing"></div>
                    </div>
                    <h2><?php echo esc_attr(__('Your payment is being processed!', 'cryptapi')); ?></h2>
                    <h5><?php echo esc_attr(__('Processing can take some time depending on the blockchain.', 'cryptapi')); ?></h5>
                </div>

                <div class="ca_payment_confirmed"<?php echo $is_paid ? '' : ' style="display: none;"'; ?>>
                    <div class="ca_payment_confirmed_icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
                            <path fill="#66BB6A"
                                  d="M504 256c0 136.967-111.033 248-248 248S8 392.967 8 256 119.033 8 256 8s248 111.033 248 248zM227.314 387.314l184-184c6.248-6.248 6.248-16.379 0-22.627l-22.627-22.627c-6.248-6.249-16.379-6.249-22.628 0L216 308.118l-70.059-70.059c-6.248-6.248-16.379-6.248-22.628 0l-22.627 22.627c-6.248 6.248-6.248 16.379 0 22.627l104 104c6.249 6.249 16.379 6.249 22.628.001z"></path>
                        </svg>
                    </div>
                    <h2><?php echo esc_attr(__('Your payment has been confirmed!', 'cryptapi')); ?></h2>
                </div>

                <div class="ca_payment_cancelled"<?php echo ($is_cancelled || $is_expired) ? '' : ' style="display: none;"'; ?>>
                    <div class="ca_payment_cancelled_icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
                            <path fill="#c62828"
                                  d="M504 256c0 136.997-111.043 248-248 248S8 392.997 8 256C8 119.083 119.043 8 256 8s248 111.083 248 248zm-248 50c-25.405 0-46 20.595-46 46s20.595 46 46 46 46-20.595 46-46-20.595-46-46-46zm-43.673-165.346l7.418 136c.347 6.364 5.609 11.346 11.982 11.346h48.546c6.373 0 11.635-4.982 11.982-11.346l7.418-136c.375-6.874-5.098-12.654-11.982-12.654h-63.383c-6.884 0-12.356 5.78-11.981 12.654z"></path>
                        </svg>
                    </div>
                    <h2><?php echo esc_attr($is_expired ? self::expired_message() : __('This order has been cancelled. Please don\'t send any payment to the address.', 'cryptapi')); ?></h2>
                </div>
                <div class="ca_history" style="display: none;">
                    <table class="ca_history_fill">
                        <tr class="ca_history_header">
                            <th><strong><?php echo esc_attr(__('Time', 'cryptapi')); ?></strong></th>
                            <th><strong><?php echo esc_attr(__('Value Paid', 'cryptapi')); ?></strong></th>
                            <th><strong><?php echo esc_attr(__('FIAT Value', 'cryptapi')); ?></strong></th>
                        </tr>
                    </table>
                </div>
                <?php
                if ($total > 0 && !$is_cancelled && !$is_expired) {
                    ?>
                    <div class="ca_progress">
                        <div class="ca_progress_icon waiting_payment done">
                            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="9"/>
                                <path d="M12 7v5l3 2"/>
                            </svg>
                            <p><?php echo esc_attr(__('Waiting for payment', 'cryptapi')); ?></p>
                        </div>
                        <div class="ca_progress_icon waiting_network<?php echo ($is_paid || $is_processing) ? ' done' : ''; ?>">
                            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="5" r="2.5"/>
                                <circle cx="5.5" cy="18" r="2.5"/>
                                <circle cx="18.5" cy="18" r="2.5"/>
                                <path d="M10.9 7.2 6.6 15.8M13.1 7.2l4.3 8.6M8 18h8"/>
                            </svg>
                            <p><?php echo esc_attr(__('Waiting for network confirmation', 'cryptapi')); ?></p>
                        </div>
                        <div class="ca_progress_icon payment_done<?php echo $is_paid ? ' done' : ''; ?>">
                            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M5 12.5 9.5 17 19 7.5"/>
                            </svg>
                            <p><?php echo esc_attr(__('Payment confirmed', 'cryptapi')); ?></p>
                        </div>
                    </div>
                    <?php
                    if ($this->show_branding) {
                        ?>
                        <div class="ca_branding">
                            <a href="https://cryptapi.io/" target="_blank" rel="noopener noreferrer">
                                <span>Powered by</span>
                                <img width="94" class="img-fluid"
                                     src="<?php echo esc_attr(CRYPTAPI_PLUGIN_URL . 'static/files/200_logo_ca.png') ?>"
                                     alt="Cryptapi Logo"/>
                            </a>
                        </div>
                        <?php
                    }
                }
                ?>
            </div>
        </div>
        <?php
    }

    /**
     *  Cronjob
     */
    function ca_cronjob()
    {
        $order_timeout = (int)$this->order_cancelation_timeout;

        // Always check open orders that carry their own limit, even when the
        // setting is now "Never" or longer than before.
        $order_ids = wc_get_orders(array(
            'status' => array('wc-on-hold'),
            'payment_method' => 'cryptapi',
            'meta_key' => 'cryptapi_timeout',
            'meta_value' => '0',
            'meta_compare' => '>',
            'meta_type' => 'NUMERIC',
            'limit' => -1,
            'return' => 'ids',
        ));

        // Orders placed before this version have no cryptapi_timeout meta:
        // keep checking them against the current setting when it is not "Never".
        if ($order_timeout > 0) {
            $legacy_ids = wc_get_orders(array(
                'status' => array('wc-on-hold'),
                'payment_method' => 'cryptapi',
                'date_created' => '<' . (time() - $order_timeout),
                'meta_key' => 'cryptapi_timeout',
                'meta_compare' => 'NOT EXISTS',
                'limit' => -1,
                'return' => 'ids',
            ));

            if (!empty($legacy_ids)) {
                $order_ids = array_merge($order_ids, $legacy_ids);
            }
        }

        if (empty($order_ids)) {
            return;
        }

        foreach ($order_ids as $order_id) {
            $order = $this->fresh_order($order_id);
            if ($order && $this->sync_order_total($order, false)) {
                $this->refresh_value($order);
            }
            $this->expire_order($order_id);
        }
    }

    /**
     * Cancels an order nobody paid in time, or asks the store owner to review
     * one that was only partly paid. Under the callback's lock, so a payment
     * being recorded right now isn't cancelled; if the lock is taken, it returns
     * false and the next poll or cron run tries again.
     */
    private function expire_order($order_id)
    {
        global $wpdb;
        $lock_name = 'cryptapi_order_' . (int)$order_id;
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 0));

        if ((string)$locked === '0') {
            return false;
        }

        try {
            $order = $this->fresh_order($order_id);

            if (!$order || $order->get_payment_method() !== $this->id
                || !$order->has_status('on-hold') || !$this->deadline_passed($order)) {
                return true;
            }

            // WooCommerce keeps date_paid when a paid order goes back on hold.
            if ($order->get_date_paid()) {
                return true;
            }

            // Do not cancel an order that already received a (pending or
            // confirmed) crypto payment: the customer paid and funds were
            // forwarded, so it must not be silently killed. Only orders with
            // no recorded payment at all are timed out.
            $history = json_decode($order->get_meta('cryptapi_history'), true);
            if (!empty($history)) {
                if ($this->is_expired($order)) {
                    $this->note_expired($order);
                }

                return true;
            }

            $order->update_status('cancelled', __('Order cancelled due to lack of payment.', 'cryptapi'));
            $order->update_meta_data('cryptapi_cancelled', '1');
            $order->save();

            return true;
        } finally {
            if ((string)$locked === '1') {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            }
        }
    }

    /**
     * When the time to pay for an order runs out, or null without a limit.
     * Counts from when the customer chose to pay with crypto, not from when the
     * order was made: an invoice may be paid days after the store sends it.
     */
    private function payment_deadline($order)
    {
        // The limit in force when the customer chose to pay: changing the setting
        // must not change what an open order was promised.
        $timeout = $order->get_meta('cryptapi_timeout');

        // Orders that already received a payment before this version keep the old
        // rules (no deadline), while unpaid ones still expire as before.
        if ($timeout === '' && !empty(json_decode((string)$order->get_meta('cryptapi_history'), true))) {
            return null;
        }

        $timeout = (int)($timeout === '' ? $this->order_cancelation_timeout : $timeout);

        if ($timeout <= 0) {
            return null;
        }

        $start = (int)$order->get_meta('cryptapi_started_at');

        // Orders placed before this version.
        if ($start <= 0) {
            $created = $order->get_date_created();
            $start = $created ? $created->getTimestamp() : time();
        }

        return $start + $timeout;
    }

    private function deadline_passed($order)
    {
        $deadline = $this->payment_deadline($order);

        return $deadline !== null && time() > $deadline;
    }

    /**
     * The payments that count towards the order: those first seen within the
     * time limit, even if they confirm later. Without this, a customer could
     * pay a part, wait for a better rate and pay less than the order's value.
     */
    private function payments_in_time($order, $history)
    {
        $deadline = $this->payment_deadline($order);

        if (empty($history)) {
            return [];
        }

        if ($deadline === null) {
            return $history;
        }

        return array_filter($history, function ($item) use ($deadline) {
            return (int)($item['timestamp'] ?? 0) <= $deadline;
        });
    }

    /**
     * calc_order() over the payments that count and the total less the
     * tolerance, or null when the order has no valid total.
     */
    private function calc_in_time($order)
    {
        $crypto_total = self::positive_amount($order->get_meta('cryptapi_total'));

        if ($crypto_total === null) {
            return null;
        }

        $tolerance = min(10, max(0, (int)$order->get_meta('cryptapi_tolerance')));
        $in_time = $this->payments_in_time($order, json_decode($order->get_meta('cryptapi_history'), true));
        $total_fiat = $order->get_meta('cryptapi_total_fiat');

        $current = $this->calc_order(
            $in_time,
            self::amount_due($crypto_total, $tolerance),
            $total_fiat
        );

        $previous_total = self::positive_amount($order->get_meta('cryptapi_previous_total'));
        $until = (int)$order->get_meta('cryptapi_previous_total_until');

        // Accept the previous price for 5 minutes after an update, only when
        // payments seen up to that time cover it.
        if ($previous_total !== null && $until > 0 && !empty($in_time)) {
            $grace = array_filter($in_time, function ($item) use ($until) {
                return (int)($item['timestamp'] ?? 0) <= $until;
            });
            $prev = $this->calc_order(
                $grace,
                self::amount_due($previous_total, $tolerance),
                $total_fiat
            );

            if ($prev['remaining_pending'] <= 0 && $prev['remaining'] < $current['remaining']) {
                return $prev;
            }
        }

        return $current;
    }

    /**
     * Whether confirmed payments exceed the current total (without tolerance)
     * by more than 5% of it and by more than the coin's minimum.
     */
    private static function is_overpaid($history, $crypto_total, $min_tx)
    {
        if (empty($history)) {
            return false;
        }

        $confirmed = '0';
        foreach ($history as $item) {
            if ((int)($item['pending'] ?? 1) === 0) {
                $paid = self::positive_amount($item['value_paid'] ?? null);
                if ($paid !== null) {
                    $confirmed = bcadd($confirmed, $paid, 8);
                }
            }
        }

        $over = bcsub($confirmed, $crypto_total, 8);
        $min = self::positive_amount($min_tx);

        return bccomp($over, bcmul($crypto_total, '0.05', 10), 10) > 0
            && bccomp($over, $min !== null ? $min : '0', 8) > 0;
    }

    /**
     * Whether the time ran out before enough was paid. Not while payments that
     * came in time, confirmed or not, cover the total.
     */
    private function is_expired($order)
    {
        if ($order->is_paid() || !$order->has_status(['on-hold', 'pending']) || !$this->deadline_passed($order)) {
            return false;
        }

        $calc = $this->calc_in_time($order);

        return $calc !== null && $calc['remaining_pending'] > 0;
    }

    private static function expired_message()
    {
        return __('The time to pay for this order has run out. Please don\'t send any more payments. If you already sent one, please contact the store.', 'cryptapi');
    }

    /**
     * Tells the store owner, once, that a partly paid order needs a decision.
     */
    private function note_expired($order)
    {
        if ($order->get_meta('cryptapi_expired') === '1') {
            return;
        }

        $order->add_order_note(__('The time to pay ran out before the order was fully paid, so it was not marked as paid. Please review the payments received.', 'cryptapi'), false);
        $order->update_meta_data('cryptapi_expired', '1');
        $order->save();
    }

    /**
     * A strictly positive crypto amount as a plain decimal string, or null.
     * Strings keep their form ('100' stays '100'; fractions are rounded to 8
     * decimals, as sig_fig() does); ints and finite floats are formatted with
     * 8 decimals. Rejects null, '', negatives, whitespace and exponent form
     * ("1E-7"; such amounts are below every coin's minimum).
     */
    private static function positive_amount($value)
    {
        if (is_int($value) || is_float($value)) {
            if (!is_finite((float) $value)) {
                return null;
            }
            $value = number_format((float) $value, 8, '.', '');
        }

        if (!is_string($value) || !preg_match('/\A[0-9]+(\.[0-9]+)?\z/', $value)) {
            return null;
        }

        $value = \CryptAPI\Utils\Helper::sig_fig($value, 8);

        return bccomp($value, '0', 8) > 0 ? $value : null;
    }

    /**
     * Re-quote the order in its own currency. Stores and returns the new
     * total, or returns null and leaves the stored total untouched.
     * $tries / $timeout are passed to the API request (3 x 30 s by default).
     */
    private function requote_total($order, $tries = 3, $timeout = 30)
    {
        // The order's currency, not get_woocommerce_currency(): with a currency
        // switcher that is the shopper's current pick, and a callback request
        // has no shopper session at all.
        $currency = $order->get_currency();
        if (empty($currency)) {
            $currency = get_woocommerce_currency();
        }

        $order_total = $order->get_total('edit');

        $total = self::positive_amount(\CryptAPI\Utils\Api::get_conversion(
            $currency,
            $order->get_meta('cryptapi_currency'),
            $order_total,
            $this->disable_conversion,
            $tries,
            $timeout
        ));

        if ($total !== null) {
            $previous = self::positive_amount($order->get_meta('cryptapi_total'));
            if ($previous !== null) {
                $order->update_meta_data('cryptapi_previous_total', $previous);
                $order->update_meta_data('cryptapi_previous_total_until', time() + 300);
            }
            $order->update_meta_data('cryptapi_total', $total);
            $order->update_meta_data('cryptapi_order_total', $order_total);
        }

        return $total;
    }

    /**
     * Scales stored crypto totals when the order's fiat total changed, keeping
     * the existing rate. Pass $apply = false to only check.
     */
    private function sync_order_total($order, $apply = true)
    {
        if ($order->is_paid()) {
            return false;
        }

        $saved = self::positive_amount($order->get_meta('cryptapi_order_total'));
        $raw_total = $order->get_total('edit');
        $current = self::positive_amount($raw_total);
        $crypto_total = self::positive_amount($order->get_meta('cryptapi_total'));

        if ($saved === null || $current === null || $crypto_total === null || bccomp($current, $saved, 8) === 0) {
            return false;
        }

        $scaled = self::positive_amount(bcdiv(bcmul($crypto_total, $current, 16), $saved, 8));
        if ($scaled === null) {
            return false;
        }

        if (!$apply) {
            return true;
        }

        $order->update_meta_data('cryptapi_total', $scaled);

        $previous = self::positive_amount($order->get_meta('cryptapi_previous_total'));
        if ($previous !== null) {
            $scaled_previous = self::positive_amount(bcdiv(bcmul($previous, $current, 16), $saved, 8));
            if ($scaled_previous !== null) {
                $order->update_meta_data('cryptapi_previous_total', $scaled_previous);
            }
        }

        $order->update_meta_data('cryptapi_order_total', $raw_total);

        return true;
    }

    /**
     * The crypto total less the tolerance (0-10%), rounded up to 8 decimals.
     * Rounding down could turn a tiny total into 0, which any payment, even one
     * still pending, would cover.
     */
    private static function amount_due($crypto_total, $tolerance)
    {
        $scaled = bcmul($crypto_total, (string)(100 - $tolerance), 10);
        $due = bcdiv($scaled, '100', 8);

        if (bccomp(bcmul($due, '100', 10), $scaled, 10) < 0) {
            $due = bcadd($due, '0.00000001', 8);
        }

        return $due;
    }

    function calc_order($history, $total, $total_fiat)
    {
        $already_paid = 0;
        $already_paid_fiat = 0;
        $remaining = $total;
        $remaining_pending = $total;
        $remaining_fiat = $total_fiat;

        if (!empty($history)) {
            foreach ($history as $uuid => $item) {
                if ((int)$item['pending'] === 0) {
                    $remaining = bcsub(\CryptAPI\Utils\Helper::sig_fig($remaining, 8), $item['value_paid'], 8);
                }

                $remaining_pending = bcsub(\CryptAPI\Utils\Helper::sig_fig($remaining_pending, 8), $item['value_paid'], 8);
                $remaining_fiat = bcsub(\CryptAPI\Utils\Helper::sig_fig($remaining_fiat, 8), $item['value_paid_fiat'], 8);

                $already_paid = bcadd(\CryptAPI\Utils\Helper::sig_fig($already_paid, 8), $item['value_paid'], 8);
                $already_paid_fiat = bcadd(\CryptAPI\Utils\Helper::sig_fig($already_paid_fiat, 8), $item['value_paid_fiat'], 8);
            }
        }

        return [
            'already_paid' => (float)$already_paid,
            'already_paid_fiat' => (float)$already_paid_fiat,
            'remaining' => (float)$remaining,
            'remaining_pending' => (float)$remaining_pending,
            'remaining_fiat' => (float)$remaining_fiat
        ];
    }

    /**
     * WooCommerce Subscriptions Integration
     */
    function scheduled_subscription_mail($amount, $renewal_order)
    {

        $order = $renewal_order;

        if (empty($order->get_meta('cryptapi_paid'))) {
            $mailer = WC()->mailer();

            // HPOS-safe recipient resolution. get_post_meta('_customer_user')
            // is empty under authoritative HPOS (orders are not posts), which
            // previously sent the reminder to an empty address.
            $recipient = $order->get_billing_email();
            if (empty($recipient)) {
                $customer = new \WC_Customer($order->get_customer_id());
                $recipient = $customer->get_email();
            }

            $subject = sprintf('[%s] %s', get_bloginfo('name'), __('Please renew your subscription', 'cryptapi'));
            $headers = 'From: ' . get_bloginfo('name') . ' <' . get_option('admin_email') . '>';

            $content = wc_get_template_html('emails/renewal-email.php', array(
                'order' => $order,
                'email_heading' => get_bloginfo('name'),
                'sent_to_admin' => false,
                'plain_text' => false,
                'email' => $mailer
            ), plugin_dir_path(dirname(__FILE__)), plugin_dir_path(dirname(__FILE__)));

            $mailer->send($recipient, $subject, $content, $headers);

            $order->add_meta_data('cryptapi_paid', '1');
            $order->save_meta_data();
        }
    }

    public function generate_cryptocurrency_html($key, $data)
    {
        $field_key = $this->get_field_key($key);
        $defaults = array(
            'title' => '',
            'disabled' => false,
            'class' => '',
            'css' => '',
            'placeholder' => '',
            'type' => 'text',
            'desc_tip' => false,
            'description' => '',
            'custom_attributes' => array(),
        );

        $data = wp_parse_args($data, $defaults);

        ob_start();

        $token = str_replace('_address', '', $key);
        $token_option = $this->get_option('coins');
        if (!empty($token_option)) {
            $token_search = array_search($token, $token_option);
        }

        if ($data['custom_attributes']['counter'] === 0) {
            ?>
            <tr valign="top">
                <th scope="row" class="titledesc"></th>
                <td class="forminp forminp-<?php echo esc_attr($data['type']) ?>">
                    <p>
                        <strong>
                            <?php echo esc_attr(__('Addresses', 'cryptapi')); ?>
                        </strong>
                        <?php if ($this->has_blockbee_api_key()) { ?>
                            <br/>
                            <?php echo sprintf(esc_attr(__('If you are using BlockBee you can choose if setting the receiving addresses here bellow or in your BlockBee settings page. %1$s - In order to set the addresses on plugin settings, you need to select “Address Override” while creating the API key. %1$s - In order to set the addresses on BlockBee settings, you need to NOT select “Address Override” while creating the API key.', 'cryptapi')), '<br/>'); ?>
                        <?php } ?>
                    </p>
                </td>
            </tr>
            <?php
        }
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <input style="display: inline-block; margin-bottom: -4px;" type="checkbox"
                       name="coins[]" id="<?php echo esc_attr('coins_' . $token); ?>"
                       value="<?php echo esc_attr(str_replace('_address', '', $key)); ?>"
                    <?php if (!empty($token_option) && $this->get_option('coins')[$token_search] === $token) {
                        echo 'checked="true" ';
                    } ?> />
                <label style="display: inline-block; width: 80%;" for="<?php echo esc_attr('coins_' . $token); ?>">
                    <?php echo esc_html($data['title']); ?>
                    <span class="woocommerce-help-tip" data-tip="<?php echo esc_html($data['description']); ?>"></span>
                </label>
            </th>
            <td class="forminp forminp-<?php echo esc_attr($data['type']) ?>">
                <input class="input-text regular-input <?php echo esc_attr($data['class']); ?>" type="text"
                       name="<?php echo esc_attr($field_key); ?>"
                       id="<?php echo esc_attr($field_key); ?>" style="<?php echo esc_attr($data['css']); ?>"
                       value="<?php echo esc_attr($this->get_option($key)); ?>"
                       placeholder="<?php echo esc_attr($data['placeholder']); ?>" <?php disabled($data['disabled'], true); ?> <?php echo $this->get_custom_attribute_html($data); // WPCS: XSS ok.
                ?> />
            </td>
        </tr>

        <?php
        return ob_get_clean();
    }

    private function generate_nonce($len = 32)
    {
        $data = str_split('abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789');

        $nonce = [];
        for ($i = 0; $i < $len; $i++) {
            $nonce[] = $data[random_int(0, count($data) - 1)];
        }

        return implode('', $nonce);
    }

    function handling_fee()
    {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        $chosen_payment_id = WC()->session->get('chosen_payment_method');

        if ($chosen_payment_id != 'cryptapi') {
            return;
        }

        $total_fee = $this->get_option('fee_order_percentage') === 'none' ? 0 : (float)$this->get_option('fee_order_percentage');

        $fee_order = 0;

        if ($total_fee !== 0 || $this->add_blockchain_fee) {

            if ($total_fee !== 0) {
                $fee_order = (float)WC()->cart->subtotal * $total_fee;
            }

            $selected = WC()->session->get('cryptapi_coin');

            // The blockchain fee needs a concretely-selected coin, but the flat
            // percentage fee above must still apply when no coin is chosen yet —
            // so do NOT early-return on 'none' here.
            if (!empty($selected) && $selected != 'none' && $this->add_blockchain_fee) {
                $est = \CryptAPI\Utils\Api::get_estimate($selected);

                // get_estimate() returns null on API error; guard before deref.
                $currency = get_woocommerce_currency();
                if (is_object($est) && isset($est->{$currency})) {
                    $fee_order += (float)$est->{$currency};
                }
            }

            if (empty($fee_order)) {
                return;
            }

            WC()->cart->add_fee(__('Service Fee', 'cryptapi'), $fee_order, true);
        }
    }

    /**
     * Re-assert the CryptAPI "Service Fee" on the order for the coin actually
     * being charged. handling_fee() estimates the blockchain portion from the
     * session coin during cart calculation, which a shopper can set to a
     * different (cheaper-fee) coin than the one they submit (P2). This recomputes
     * the fee from $coin and rewrites the fee line so the order total is correct.
     */
    private function reconcile_blockchain_fee($order, $coin)
    {
        if (!$this->add_blockchain_fee) {
            // Only the coin-independent percentage fee applies; nothing to reconcile.
            return;
        }

        $fee_name = __('Service Fee', 'cryptapi');

        $fee_item = null;
        foreach ($order->get_items('fee') as $item) {
            if ($item->get_name() === $fee_name) {
                $fee_item = $item;
                break;
            }
        }

        // Percentage portion (coin-independent), recomputed from the order subtotal.
        $total_fee = $this->get_option('fee_order_percentage') === 'none' ? 0 : (float)$this->get_option('fee_order_percentage');
        $percentage_fee = $total_fee !== 0 ? (float)$order->get_subtotal() * $total_fee : 0;

        // Blockchain portion for the coin actually being charged.
        $blockchain_fee = 0;
        $est = \CryptAPI\Utils\Api::get_estimate($coin);
        $currency = $order->get_currency() ?: get_woocommerce_currency();
        if (is_object($est) && isset($est->{$currency})) {
            $blockchain_fee = (float)$est->{$currency};
        }

        $correct_fee = round($percentage_fee + $blockchain_fee, wc_get_price_decimals());

        if ($fee_item) {
            if ($correct_fee > 0) {
                $fee_item->set_amount($correct_fee);
                $fee_item->set_total($correct_fee);
                $fee_item->save();
            } else {
                $order->remove_item($fee_item->get_id());
            }
        } elseif ($correct_fee > 0) {
            // No fee line existed (e.g. session coin was 'none' at cart time);
            // add the correct one now.
            $fee_item = new \WC_Order_Item_Fee();
            $fee_item->set_name($fee_name);
            $fee_item->set_amount($correct_fee);
            $fee_item->set_total($correct_fee);
            $fee_item->set_tax_status('taxable');
            $order->add_item($fee_item);
        }

        // Recompute order totals so $order->get_total('edit') reflects the fee.
        $order->calculate_totals();
    }

    private function is_gateway_active(): bool
    {
        return $this->enabled === 'yes';
    }

    private function is_picker_enabled(): bool
    {
        return $this->is_gateway_active() && !empty($this->coins) && is_array($this->coins);
    }

    private function has_checkout_fee(): bool
    {
        return $this->fee_order_percentage !== 'none' && (float) $this->fee_order_percentage > 0;
    }

    public function enqueue_picker_style()
    {
        wp_enqueue_style(
            'cryptapi-blocks-styles',
            $this->asset_url('static/blocks-styles.css'),
            array(),
            CRYPTAPI_PLUGIN_VERSION
        );
    }

    public function enqueue_checkout_script()
    {
        wp_enqueue_script(
            'cryptapi-checkout',
            $this->asset_url('static/checkout.js'),
            array(),
            CRYPTAPI_PLUGIN_VERSION,
            true
        );
    }

    public function maybe_enqueue_checkout_assets()
    {
        if (function_exists('is_admin') && is_admin()) {
            return;
        }

        if (!$this->is_gateway_active()) {
            return;
        }

        if (function_exists('is_order_received_page') && is_order_received_page()) {
            return;
        }

        $is_order_pay = function_exists('is_checkout_pay_page') && is_checkout_pay_page();
        if ($is_order_pay) {
            if ($this->is_picker_enabled()) {
                $this->enqueue_picker_style();
                if ($this->show_crypto_logos) {
                    $this->enqueue_checkout_script();
                }
            }
            return;
        }

        if (
            !function_exists('is_checkout') ||
            !is_checkout() ||
            (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url()) ||
            \CryptAPI\Utils\Helper::is_checkout_block_page()
        ) {
            return;
        }

        if ($this->is_picker_enabled()) {
            $this->enqueue_picker_style();
            $this->enqueue_checkout_script();
        } elseif ($this->has_checkout_fee()) {
            $this->enqueue_checkout_script();
        }
    }

    function refresh_checkout()
    {
        $this->maybe_enqueue_checkout_assets();
    }

    function chosen_currency_value_to_wc_session($posted_data)
    {
        parse_str($posted_data, $fields);

        if (isset($fields['cryptapi_coin'])) {
            $coin = sanitize_text_field($fields['cryptapi_coin']);

            // Mirror the REST /update-coin validation: only store 'none' or a
            // currently-supported coin, so an arbitrary string cannot reach
            // handling_fee() -> get_estimate() and outbound API URLs.
            if ($coin === 'none' || array_key_exists($coin, self::load_coins())) {
                WC()->session->set('cryptapi_coin', $coin);
            }
        }
    }

    public function process_admin_options()
    {
        $submitted = isset($_POST['coins']) ? (array) wp_unslash($_POST['coins']) : [];
        $submitted = array_map('sanitize_text_field', $submitted);

        $valid_coins = array_keys(self::load_coins());
        if (!empty($valid_coins)) {
            $submitted = array_values(array_intersect($submitted, $valid_coins));
        }

        parent::update_option('coins', $submitted);
        parent::process_admin_options();
        $this->reset_load_coins();
    }

    function add_email_link($order, $sent_to_admin, $plain_text, $email)
    {
        if ($order->get_meta('_cryptapi_email_link_added') === 'yes') {
            return;
        }

        if ($email->id == 'customer_on_hold_order') {
            echo '<a style="display:block;text-align:center;margin: 40px auto; font-size: 16px; font-weight: bold;" href="' . esc_url($order->get_checkout_order_received_url()) . '" target="_blank">' . __('Check your payment status', 'cryptapi') . '</a>';

            $order->update_meta_data('_cryptapi_email_link_added', 'yes');
            $order->save();
        }
    }

    function add_order_link($actions, $order)
    {
        if ($order->has_status('on-hold') && $order->get_payment_method() === 'cryptapi' && $order->get_meta('cryptapi_expired') !== '1') {
            $action_slug = 'ca_payment_url';

            $actions[$action_slug] = array(
                'url' => esc_url($order->get_checkout_order_received_url()),
                'name' => __('Pay', 'cryptapi'),
            );
        }

        return $actions;
    }

    function get_private_order_notes($order)
    {
        $results = wc_get_order_notes([
            'order_in' => $order->get_id(),
            'order__in' => $order->get_id()
        ]);

        foreach ($results as $note) {
            if (!$note->customer_note) {
                $order_note[] = array(
                    'note_id' => $note->id,
                    'note_date' => $note->date_created,
                    'note_content' => $note->content,
                );
            }
        }

        return $order_note;
    }

    private function render_order_payment_details($order)
    {
        $coin = strtoupper(trim((string) $order->get_meta('cryptapi_currency')));
        $format = trim(get_option('date_format') . ' ' . get_option('time_format')) ?: 'Y-m-d H:i';
        $total = $this->sync_order_total($order, false) ? '' : (string) $order->get_meta('cryptapi_total');
        $rows = array_filter([
            [__('Cryptocurrency', 'cryptapi'), $coin],
            [__('Payment address', 'cryptapi'), (string) $order->get_meta('cryptapi_address')],
            [__('Order total in crypto', 'cryptapi'), $total !== '' ? trim($total . ' ' . $coin) : ''],
        ], function ($r) {
            return $r[1] !== '';
        });

        $history = json_decode((string) $order->get_meta('cryptapi_history'), true);
        $payments = [];
        foreach (is_array($history) ? $history : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $amount = isset($item['value_paid']) && is_scalar($item['value_paid']) ? (string) $item['value_paid'] : '';
            $parts = array_filter([
                trim($amount . ' ' . $coin),
                isset($item['timestamp']) && is_numeric($item['timestamp']) && (int) $item['timestamp'] > 0 ? wp_date($format, (int) $item['timestamp']) : '',
                !empty($item['pending']) ? __('Waiting for network confirmation', 'cryptapi') : '',
            ], 'strlen');
            if ($parts) {
                $payments[] = implode(' — ', $parts);
            }
        }
        if ($payments) {
            $rows[] = [__('Payments received', 'cryptapi'), $payments];
        }
        if (!$order->get_date_paid() && (string) $order->get_meta('cryptapi_version') !== '') {
            $deadline = $this->payment_deadline($order);
            $rows[] = [__('Payment deadline', 'cryptapi'), $deadline !== null ? wp_date($format, $deadline) : __('Never', 'cryptapi')];
        }

        foreach ($rows as [$label, $value]) {
            echo '<p class="form-field form-field-wide" style="overflow-wrap:anywhere"><strong>' . esc_html($label) . ':</strong>';
            echo is_array($value) ? '<br/>' . implode('<br/>', array_map('esc_html', $value)) : ' ' . esc_html($value);
            echo "</p>\n";
        }
    }

    function order_detail_validate_logs($order)
    {
        if (WC_CryptAPI_Gateway::$HAS_TRIGGERED) {
            return;
        }

        if ($order->get_payment_method() !== 'cryptapi') {
            return;
        }

        $this->render_order_payment_details($order);
        WC_CryptAPI_Gateway::$HAS_TRIGGERED = true;

        if ($order->is_paid()) {
            return;
        }

        $ajax_url = add_query_arg(array(
            'action' => 'cryptapi_validate_logs',
            'order_id' => $order->get_ID(),
            '_wpnonce' => wp_create_nonce('cryptapi_validate_logs'),
        ), home_url('/wp-admin/admin-ajax.php'));
        $validate_config = array(
            'url' => $ajax_url,
            'checkingText' => __('Checking', 'cryptapi'),
        );
        $encoded_validate_config = function_exists('wp_json_encode')
            ? wp_json_encode($validate_config, JSON_HEX_TAG | JSON_HEX_AMP)
            : json_encode($validate_config, JSON_HEX_TAG | JSON_HEX_AMP);
        ?>
        <p class="form-field form-field-wide wc-customer-user">
            <small style="display: block;">
                <?php echo sprintf(esc_attr(__('If the order is not being updated, your ISP is probably blocking our IPs (%1$s and %2$s): please try to get them whitelisted and feel free to contact us anytime to get support (link to our contact page). In the meantime you can refresh the status of any payment by clicking this button below:', 'cryptapi')), '51.77.105.132', '135.125.112.47'); ?>
            </small>
        </p>
        <a style="margin-top: 1rem;margin-bottom: 1rem;" id="validate_callbacks" class="button action" href="#">
            <?php echo esc_attr(__('Check for Callbacks', 'cryptapi')); ?>
        </a>
        <script>
            (function (cfg) {
                function init() {
                    var btn = document.getElementById('validate_callbacks');
                    if (!btn || btn.dataset.cryptapiBound === '1') {
                        return;
                    }
                    btn.dataset.cryptapiBound = '1';
                    var inFlight = false;

                    btn.addEventListener('click', function (e) {
                        e.preventDefault();
                        if (inFlight) {
                            return;
                        }
                        inFlight = true;
                        btn.textContent = cfg.checkingText;
                        btn.setAttribute('aria-disabled', 'true');
                        btn.setAttribute('aria-busy', 'true');

                        var reloaded = false;
                        var reload = function () {
                            if (reloaded) {
                                return;
                            }
                            reloaded = true;
                            if (window.location && typeof window.location.reload === 'function') {
                                window.location.reload();
                            }
                        };

                        if (typeof window.fetch === 'function') {
                            try {
                                Promise.resolve(window.fetch(cfg.url, {
                                    method: 'GET',
                                    credentials: 'same-origin',
                                    cache: 'no-store',
                                    headers: {
                                        'Accept': 'application/json',
                                        'X-Requested-With': 'XMLHttpRequest'
                                    }
                                })).then(function (res) {
                                    return res && typeof res.text === 'function' ? res.text() : null;
                                }).then(function (body) {
                                    if (typeof body === 'string' && body) {
                                        try {
                                            var parsed = JSON.parse(body);
                                            if (parsed && parsed.success === false && typeof parsed.data === 'string' && parsed.data && typeof window.alert === 'function') {
                                                window.alert(parsed.data);
                                            }
                                        } catch (err) {
                                            // Non-JSON reply only reloads.
                                        }
                                    }
                                    reload();
                                }, reload);
                            } catch (err) {
                                reload();
                            }
                        } else if (typeof window.XMLHttpRequest === 'function') {
                            try {
                                var xhr = new window.XMLHttpRequest();
                                xhr.open('GET', cfg.url, true);
                                xhr.setRequestHeader('Accept', 'application/json');
                                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                                xhr.onloadend = reload;
                                xhr.onerror = reload;
                                xhr.send();
                            } catch (err) {
                                reload();
                            }
                        } else {
                            reload();
                        }
                    });
                }

                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', init, { once: true });
                } else {
                    init();
                }
            })(<?php echo is_string($encoded_validate_config) ? $encoded_validate_config : '{}'; ?>);
        </script>
        <?php
    }

    private function maybe_complete_virtual_order($order)
    {
        // payment_complete() leaves e.g. a refunded order as it is: so must this.
        if (!$this->virtual_complete || !$order->is_paid()) {
            return;
        }

        $count_products = count($order->get_items());
        $count_virtual = 0;

        foreach ($order->get_items() as $order_item) {
            $item = wc_get_product($order_item->get_product_id());

            if (!$item) {
                continue;
            }

            $variation_id = $order_item->get_variation_id();
            $item_obj = ($item->get_type() === 'variable' && $variation_id)
                ? wc_get_product($variation_id)
                : $item;

            if ($item_obj && $item_obj->is_virtual()) {
                $count_virtual += 1;
            }
        }

        if ($count_products > 0 && $count_virtual === $count_products) {
            $order->update_status('completed');
        }
    }

    /**
     * The order as the database holds it now. WordPress keeps orders it has
     * loaded in an in-request cache, so a plain wc_get_order() after taking the
     * lock could return the state from before a callback finished.
     */
    private function fresh_order($order_id)
    {
        if (function_exists('clean_post_cache')) {
            clean_post_cache($order_id);
        }

        // The order cache WooCommerce adds with HPOS.
        $cache_class = 'Automattic\\WooCommerce\\Caches\\OrderCache';

        if (function_exists('wc_get_container') && class_exists($cache_class)) {
            try {
                wc_get_container()->get($cache_class)->remove($order_id);
            } catch (\Throwable $e) {
                // No order cache to clear.
            }
        }

        // WooCommerce's optional HPOS datastore cache (order data and meta).
        if (class_exists('\\WC_Data_Store')) {
            try {
                \WC_Data_Store::load('order')->clear_cached_data([$order_id]);
            } catch (\Throwable $e) {
                // No datastore cache to clear.
            }
        }

        $order = wc_get_order($order_id);

        // With orders stored as posts, WooCommerce keeps the order's meta in one
        // more cache, which clean_post_cache() doesn't clear.
        if ($order) {
            $order->read_meta_data(true);
        }

        return $order;
    }

    /**
     * Whether the order was already paid in the current attempt (a newer
     * payment attempt sets a later cryptapi_started_at), whatever its status.
     */
    private static function was_paid($order)
    {
        $paid = $order->get_date_paid();

        return $paid && $paid->getTimestamp() >= (int) $order->get_meta('cryptapi_started_at');
    }

    /**
     * Whether the order is on hold after already being paid in the current
     * attempt (a newer payment attempt sets a later cryptapi_started_at).
     */
    private static function is_held($order)
    {
        return $order->has_status('on-hold') && self::was_paid($order);
    }

    public static function note_held_order($order_id, $order = null)
    {
        $order = $order instanceof \WC_Order ? $order : wc_get_order($order_id);

        if ($order instanceof \WC_Order && $order->get_payment_method() === 'cryptapi' && self::is_held($order)) {
            $unpaid = empty(json_decode((string) $order->get_meta('cryptapi_history'), true))
                && empty(json_decode((string) $order->get_meta('cryptapi_late_txid'), true));
            $order->add_order_note(
                $unpaid
                    ? __('This order was marked as paid, but no crypto payment has been received. It stays on hold, even if the customer pays, until you change its status.', 'cryptapi')
                    : __('This order was already paid. It stays on hold until you change its status.', 'cryptapi'),
                false
            );
        }
    }

    /**
     * Whether the order's confirmed payments cover its total due, tolerance
     * included. Only reads: the history holds signed callback data only.
     */
    private function is_covered($order)
    {
        // Only an order still waiting for payment: never one that was already
        // paid in this attempt (even if put back on hold or pending), or closed.
        if ($order->is_paid() || !$order->has_status(['on-hold', 'pending']) || self::was_paid($order)) {
            return false;
        }

        if (empty(json_decode($order->get_meta('cryptapi_history'), true))) {
            return false;
        }

        $calc = $this->calc_in_time($order);

        return $calc !== null && $calc['remaining'] <= 0;
    }

    /**
     * Refreshes an older payment date from an earlier attempt right before
     * payment_complete(), so the new attempt can still be held later.
     */
    private function refresh_date_paid($order)
    {
        $valid = apply_filters('woocommerce_valid_order_statuses_for_payment_complete', ['on-hold', 'pending', 'failed', 'cancelled'], $order);
        $paid = $order->get_date_paid();
        if ($order->has_status($valid) && $paid && $paid->getTimestamp() < (int) $order->get_meta('cryptapi_started_at')) {
            $order->set_date_paid(time());
        }
    }

    /**
     * Marks the order paid when its confirmed payments already cover the total
     * due. The callback normally does this, but a re-quote can lower the total
     * below what was paid after the last callback, and then no callback comes
     * to settle the order. The caller holds the order lock.
     */
    private function settle_if_covered($order)
    {
        if (!$this->is_covered($order)) {
            return false;
        }

        $order->add_order_note(__('Confirmed payments cover the updated total. Order marked as paid.', 'cryptapi'), false);
        $this->refresh_date_paid($order);
        $order->payment_complete($order->get_meta('cryptapi_address'));
        $this->maybe_complete_virtual_order($order);
        $order->save();

        return true;
    }

    /**
     * settle_if_covered() for the status poll. Takes the order lock without
     * waiting (if a callback or re-quote holds it, the next poll tries again)
     * and re-reads the order under it.
     */
    private function settle_from_poll($order)
    {
        if (!$this->is_covered($order)) {
            return false;
        }

        global $wpdb;
        $lock_name = 'cryptapi_order_' . (int)$order->get_id();
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 0));

        if ((string)$locked === '0') {
            return false;
        }

        try {
            $fresh = $this->fresh_order($order->get_id());

            return $fresh ? $this->settle_if_covered($fresh) : false;
        } finally {
            if ((string)$locked === '1') {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            }
        }
    }

    function refresh_value($order)
    {
        // thankyou_page() calls this unconditionally; paid and cancelled orders stay as they are.
        if ($order->is_paid() || !$order->has_status(['on-hold', 'pending'])) {
            return false;
        }

        $value_refresh = (int)$this->refresh_value_interval;
        $last_price_update = $order->get_meta('cryptapi_last_price_update');
        $interval_elapsed = $value_refresh > 0
            && !empty($last_price_update)
            && (int)$last_price_update + $value_refresh < time();

        // Nothing to do until a refresh interval elapsed or the order total changed.
        if (!$interval_elapsed && !$this->sync_order_total($order, false)) {
            return false;
        }

        // The payment page polls every 2 s without waiting for the previous
        // answer, so during a slow /convert/ each poll would start its own
        // re-quote and tie up a PHP worker. Allow one re-quote per order at a
        // time, with the same lock as validate_payment() so it can't race a
        // callback either. '0' = busy: this poll just reads the current state.
        // NULL (no lock function, e.g. a non-MySQL database layer) carries on;
        // claiming the slot early in refresh_value_locked() still stops most
        // of the overlap.
        global $wpdb;
        $lock_name = 'cryptapi_order_' . (int)$order->get_id();
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 0));

        if ((string)$locked === '0') {
            return false;
        }

        try {
            return $this->refresh_value_locked($order->get_id(), $value_refresh);
        } finally {
            if ((string)$locked === '1') {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            }
        }
    }

    /**
     * The re-quote itself. refresh_value() holds the order lock around it.
     * Returns true when the order may have changed, so the caller reloads it.
     */
    private function refresh_value_locked($order_id, $value_refresh)
    {
        // Re-read under the lock: another request may have just refreshed.
        $order = $this->fresh_order($order_id);

        // It may have been paid or cancelled meanwhile.
        if (!$order || $order->is_paid() || !$order->has_status(['on-hold', 'pending'])) {
            return false;
        }

        $last_price_update = $order->get_meta('cryptapi_last_price_update');
        $interval_elapsed = $value_refresh > 0
            && !empty($last_price_update)
            && (int)$last_price_update + $value_refresh < time();

        // Scale first so any price quote after it records the scaled total as
        // the previous price, and a failed quote cannot lose the change.
        $scaled = $this->sync_order_total($order);

        if (!$scaled && !$interval_elapsed) {
            return true;
        }

        if ($interval_elapsed) {
            // Claim the slot before any API call, so polls that arrive during a
            // slow /convert/ don't start their own re-quote. This also resets the
            // on-page countdown, whether or not the quote below succeeds.
            $order->update_meta_data('cryptapi_last_price_update', time());
        }
        $order->save_meta_data();

        $min_tx = (float)$order->get_meta('cryptapi_min');
        $history = json_decode($order->get_meta('cryptapi_history'), true);
        $order_total = $order->get_total('edit');
        $stored_total = self::positive_amount($order->get_meta('cryptapi_total'));

        $tries = 1;
        $timeout = 10;
        $renew_qr = $scaled;
        $crypto_total = $stored_total;

        if ($interval_elapsed) {
            if ($stored_total === null) {
                // No valid quote stored (5.2.6 and earlier saved "0" after a failed
                // refresh): nothing to protect, so always try to re-quote, even
                // with a payment in flight.
                $requote = true;
            } else {
                // Re-quote only when it is safe to change the amount owed, i.e. no
                // unconfirmed payment is in flight. $remaining counts confirmed txs
                // only; $remaining_pending counts pending ones too, so they differ
                // exactly while a payment is unconfirmed.
                $calc = $this->calc_order($history, $stored_total, $order_total);
                // Never after the time limit or on a held paid order: the last price stands.
                $requote = !$this->deadline_passed($order) && !self::is_held($order)
                    && $calc['remaining'] === $calc['remaining_pending'] && $calc['remaining_pending'] > 0;
            }

            if ($requote) {
                // This runs inside a shopper's request (the status poll or the
                // thank-you page), so each API call gets one 10 s try instead of
                // 3 x 30 s. A failed quote just waits for the next interval.
                // null = the quote failed: keep the previous total and QR code.
                $quoted = $this->requote_total($order, $tries, $timeout);

                if ($quoted !== null) {
                    $crypto_total = $quoted;
                    $renew_qr = true;
                }
            }
        }

        if ($renew_qr && $crypto_total !== null) {
            $calc_new = $this->calc_order($history, $crypto_total, $order_total);
            $remaining_new = $calc_new['remaining_pending'];

            if ($remaining_new > 0) {
                $qr_value = $remaining_new <= $min_tx ? $min_tx : $remaining_new;
                $qr = \CryptAPI\Utils\Api::get_static_qrcode($order->get_meta('cryptapi_address'), $order->get_meta('cryptapi_currency'), number_format($qr_value, 8, '.', ''), $this->qrcode_size, $tries, $timeout);

                if (is_array($qr) && !empty($qr['qr_code'])) {
                    $order->update_meta_data('cryptapi_qr_code_value', $qr['qr_code']);
                } elseif ($scaled) {
                    // Never keep a QR code with the old amount; fall back to the address-only code.
                    $plain_qr = $order->get_meta('cryptapi_qr_code');
                    if (!empty($plain_qr)) {
                        $order->update_meta_data('cryptapi_qr_code_value', $plain_qr);
                    }
                }
            }
        }

        $order->save_meta_data();

        // A re-quote or lowered total can put the total below what was already
        // paid, and no callback may come after it: settle the order here.
        $this->settle_if_covered($order);

        return true;
    }
}
