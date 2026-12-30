<?php

namespace CryptAPI\Utils;

use Exception;

class Api {
    private static $base_url = "https://api.cryptapi.io";
    private static $pro_url = "https://api.blockbee.io";
    private $own_address = null;
    private $payment_address = null;
    private $callback_url = null;
    private $coin = null;
    private $pending = false;
    private $parameters = [];
    private $api_key = null;

    public function __construct($coin, $own_address, $api_key, $callback_url, $parameters = [], $pending = false)
    {
        $this->own_address = $own_address;
        $this->callback_url = $callback_url;
        $this->api_key = $api_key;
        $this->coin = $coin;
        $this->pending = $pending ? 1 : 0;
        $this->parameters = $parameters;
    }

    public function get_address()
    {

        if (empty($this->coin) || empty($this->callback_url)) {
            return null;
        }

        $api_key = $this->api_key;

        if (empty($api_key) && empty($this->own_address)) {
            return null;
        }

        $callback_url = $this->callback_url;
        if (!empty($this->parameters)) {
            $req_parameters = http_build_query($this->parameters);
            $callback_url = "{$this->callback_url}?{$req_parameters}";
        }

        if (!empty($api_key) && empty($this->own_address)) {
            $ca_params = [
                'apikey' => $api_key,
                'callback' => $callback_url,
                'pending' => $this->pending,
                'convert' => 1,
            ];
        } elseif (empty($api_key) && !empty($this->own_address)) {
            $ca_params = [
                'callback' => $callback_url,
                'address' => $this->own_address,
                'pending' => $this->pending,
                'convert' => 1,
            ];
        } elseif(!empty($api_key) && !empty($this->own_address)) {
            $ca_params = [
                'apikey' => $api_key,
                'callback' => $callback_url,
                'address' => $this->own_address,
                'pending' => $this->pending,
                'convert' => 1,
            ];
        }

        $response = self::_request($this->coin, 'create', $ca_params);

        if ($response->status == 'success') {
            $this->payment_address = $response->address_in;

            return $response->address_in;
        }

        return null;
    }

    public static function check_logs($callback, $coin, $api_key = '')
    {

        if (empty($coin) || empty($callback)) {
            return false;
        }

        $params = [
            'callback' => $callback,
        ];

        // Stores with a BlockBee API key ask BlockBee first; fall back to
        // CryptAPI in case the address was created before the key was added.
        if (!empty($api_key)) {
            $response = self::_request($coin, 'logs', array_merge($params, ['apikey' => $api_key]));

            if (isset($response->status) && $response->status == 'success') {
                return $response->callbacks;
            }
        }

        $response = self::_request($coin, 'logs', $params);

        if (isset($response->status) && $response->status == 'success') {
            return $response->callbacks;
        }

        return false;
    }

    public static function get_static_qrcode($address, $coin, $value, $size = 300, $tries = 3, $timeout = 30)
    {
        if (empty($address)) {
            return null;
        }

        if (!empty($value)) {
            $params = [
                'address' => $address,
                'value' => $value,
                'size' => $size,
            ];
        } else {
            $params = [
                'address' => $address,
                'size' => $size,
            ];
        }

        $response = self::_request($coin, 'qrcode', $params, false, $tries, $timeout);

        if ($response->status == 'success') {
            return ['qr_code' => $response->qr_code, 'uri' => $response->payment_uri];
        }

        return null;
    }

    public static function get_supported_coins()
    {
        $info = self::get_info(null, true);

        if (empty($info) || !is_array($info)) {
            return null;
        }

        unset($info['fee_tiers']);

        $coins = [];

        foreach ($info as $chain => $data) {
            // When the API fails, the reply holds strings such as
            // "status": "error" instead of coin lists. Skip them.
            if (!is_array($data)) {
                continue;
            }

            $is_base_coin = in_array('ticker', array_keys($data));
            if ($is_base_coin) {
                $coins[$chain] = [
                    'name' => $data['coin'],
                    'logo' => $data['logo'],
                ];
                continue;
            }

            $base_ticker = "{$chain}_";
            foreach ($data as $token => $subdata) {
                if (!is_array($subdata)) {
                    continue;
                }

                $chain_upper = strtoupper($chain);
                $coins[$base_ticker . $token] = [
                    'name' => "{$subdata['coin']} ({$chain_upper})",
                    'logo' => $subdata['logo']
                ];
            }
        }

        return $coins;
    }

    public static function get_info($coin = null, $assoc = false)
    {

        $params = [];

        if (empty($coin)) {
            $params['prices'] = '0';
        }

        $response = self::_request($coin, 'info', $params, $assoc);

        if (empty($coin) || $response->status == 'success') {
            return $response;
        }

        return null;
    }

    public static function get_conversion($from, $to, $value, $disable_conversion, $tries = 3, $timeout = 30)
    {

        if ($disable_conversion) {
            return $value;
        }

        $params = [
            'from' => $from,
            'to' => $to,
            'value' => $value,
        ];

        $response = self::_request('', 'convert', $params, false, $tries, $timeout);

        if ($response->status == 'success') {
            return $response->value_coin;
        }

        return null;
    }

    public static function get_estimate($coin)
    {
        $params = [
            'addresses' => 1,
            'priority' => 'default',
        ];

        $response = self::_request($coin, 'estimate', $params);

        if ($response->status == 'success') {
            return $response->estimated_cost_currency;
        }

        return null;
    }

    public static function get_pubkey() {
        $response = self::_request(null, 'pubkey', []);

        if ($response->status == 'success') {
            return $response->pubkey;
        }

        return null;
    }

    public static function process_callback($_get)
    {
        $params = [
            'address_in' => $_get['address_in'],
            'address_out' => $_get['address_out'],
            'txid_in' => $_get['txid_in'],
            'txid_out' => isset($_get['txid_out']) ? $_get['txid_out'] : null,
            'confirmations' => $_get['confirmations'],
            'value' => $_get['value'],
            'value_coin' => $_get['value_coin'],
            'value_forwarded' => isset($_get['value_forwarded']) ? $_get['value_forwarded'] : null,
            'value_forwarded_coin' => isset($_get['value_forwarded_coin']) ? $_get['value_forwarded_coin'] : null,
            'coin' => $_get['coin'],
            'pending' => isset($_get['pending']) ? $_get['pending'] : false,
        ];

        foreach ($_get as $k => $v) {
            if (isset($params[$k])) {
                continue;
            }
            $params[$k] = $_get[$k];
        }

        foreach ($params as &$val) {
            $val = sanitize_text_field($val);
        }

        return $params;
    }

    /**
     * @param int $tries   attempts before giving up (3 by default)
     * @param int $timeout seconds allowed for each attempt (30 by default);
     *                     the payment page's rate refresh uses 1 x 10 s so a
     *                     slow API never keeps a shopper waiting long.
     */
    private static function _request($coin, $endpoint, $params = [], $assoc = false, $tries = 3, $timeout = 30)
    {
        $base_url = self::$base_url;
        if (!empty($params['apikey']) && $endpoint !== 'info') {
            $base_url = self::$pro_url;
        }

        if (!empty($params)) {
            $data = http_build_query($params);
        }

        if (!empty($coin)) {
            $coin = str_replace('_', '/', $coin);
            $url = "{$base_url}/{$coin}/{$endpoint}/";
        } else {
            $url = "{$base_url}/{$endpoint}/";
        }

        if (!empty($data)) {
            $url .= "?{$data}";
        }

        $tries = max(1, (int) $tries);
        $timeout = max(1, (int) $timeout);

        for ($y = 0; $y < $tries; $y++) {
            try {
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                // Bound each attempt so a slow/unresponsive upstream cannot
                // hang a PHP worker indefinitely (retried up to $tries times).
                // The 30s default gives CryptAPI headroom when it is slow; the
                // connect timeout stays tight since connecting is fast.
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(5, $timeout));
                curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
                $response = curl_exec($ch);
                // curl_close() does nothing since PHP 8.0 (the handle is freed
                // when $ch goes away) and is deprecated in 8.5, where the notice
                // could end up inside an AJAX JSON reply.
                if (PHP_VERSION_ID < 80000) {
                    curl_close($ch);
                }

                $response_json = json_decode($response, $assoc);

                if (isset($response_json->status) && $response_json->status === 'error') {
                    // If API is giving error, no point is keeping retrying since result will be the same.
                    return $response_json;
                }

                if ($assoc && !empty($response_json['btc'])) {
                    return $response_json;
                }

                if ($response_json && $response_json->status === 'success') {
                    return $response_json;
                }
            } catch (Exception $e) {
                //
            }
        }

        return json_decode('{"status": "error"}', $assoc);
    }
}
