<?php

namespace CryptAPI\Utils;

class Helper {
    public static function sig_fig($value, $digits): string
    {
        $value = (string) $value;
        if (strpos($value, '.') !== false) {
            if ($value[0] != '-') {
                return bcadd($value, '0.' . str_repeat('0', $digits) . '5', $digits);
            }

            return bcsub($value, '0.' . str_repeat('0', $digits) . '5', $digits);
        }

        return $value;
    }

    /**
     * Detect regular Checkout block pages without matching classic checkout,
     * order endpoints, or unrelated pages.
     *
     * @return bool
     */
    public static function is_checkout_block_page(): bool
    {
        if (function_exists('is_admin') && is_admin()) {
            return false;
        }

        if (
            (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url()) ||
            (function_exists('is_order_received_page') && is_order_received_page()) ||
            (function_exists('is_checkout_pay_page') && is_checkout_pay_page())
        ) {
            return false;
        }

        $is_checkout = function_exists('is_checkout') && is_checkout();
        $is_singular = function_exists('is_singular') && is_singular();

        if (!$is_checkout && !$is_singular) {
            return false;
        }

        $post = null;
        if (function_exists('get_queried_object')) {
            $queried = get_queried_object();
            if ($queried instanceof \WP_Post || (is_object($queried) && isset($queried->post_content))) {
                $post = $queried;
            }
        }
        if (!$post && function_exists('get_post')) {
            $current_post = get_post();
            if ($current_post instanceof \WP_Post || (is_object($current_post) && isset($current_post->post_content))) {
                $post = $current_post;
            }
        }

        if ($post && function_exists('has_block') && has_block('woocommerce/checkout', $post)) {
            return true;
        }

        if (
            $post &&
            is_string($post->post_content ?? null) &&
            function_exists('has_shortcode') &&
            has_shortcode($post->post_content, 'woocommerce_checkout')
        ) {
            return false;
        }

        if (
            $is_checkout &&
            class_exists('\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils') &&
            method_exists('\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils', 'is_checkout_block_default')
        ) {
            return (bool) \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::is_checkout_block_default();
        }

        return false;
    }
}
