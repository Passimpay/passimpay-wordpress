<?php
/*
 * Plugin Name: PassimPay for WooCommerce
 * Plugin URI: https://github.com/Passimpay/passimpay-wordpress
 * Description: Accept card and cryptocurrency payments through PassimPay.
 * Author: PassimPay
 * Version: 2.0.5
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Text Domain: passimpay
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'init', function () {
    load_plugin_textdomain( 'passimpay', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

add_action( 'before_woocommerce_init', function () {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
    }
} );

add_filter( 'woocommerce_payment_gateways', function( $gateways ) {
    $gateways[] = 'WC_Passimpay_Gateway';
    return $gateways;
}, 10, 1 );

function passimpay_remote_post( $url, $body_query, $is_json = false, $headers = array() ) {
    if ( $is_json ) {
        $headers['Content-Type'] = 'application/json';
        $body = $body_query;
    } else {
        $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        $body = $body_query;
    }
    
    $args = array(
        'timeout'     => 30, 
        'body'        => $body,
        'headers'     => $headers,
        'redirection' => 0,
        'httpversion' => '1.1',
        'user-agent'  => 'WooCommerce/' . WC()->version . '; ' . get_site_url()
    );
    
    // Request and response payloads are intentionally not logged.
    $response = wp_remote_post( $url, $args );

    return $response;
}

function passimpay_api_get_currencies( $platform_id, $secret_key ) {
    if ( empty( $platform_id ) || empty( $secret_key ) ) {
        return array( 'list' => array() );
    }
    $platform_id = filter_var( $platform_id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
    if ( $platform_id === false || ! is_string( $secret_key ) ) {
        return array( 'list' => array() );
    }
    $payload = json_encode( array( 'platformId' => $platform_id ) );
    $signature = hash_hmac( 'sha256', $platform_id . ';' . $payload . ';' . $secret_key, $secret_key );
    $result = wp_remote_post( 'https://api.passimpay.io/v2/currencies', array(
        'timeout' => 30,
        'body' => $payload,
        'headers' => array( 'Content-Type' => 'application/json', 'x-signature' => $signature ),
        'redirection' => 0,
    ) );
    if ( is_wp_error( $result ) || wp_remote_retrieve_response_code( $result ) !== 200 ) {
        return array( 'list' => array() );
    }
    $json = json_decode( wp_remote_retrieve_body( $result ), true );
    if ( ! is_array( $json ) || ! isset( $json['result'], $json['list'] ) || $json['result'] !== 1 || ! is_array( $json['list'] ) ) {
        return array( 'list' => array() );
    }
    foreach ( $json['list'] as $index => $currency ) {
        if ( ! is_array( $currency ) || ! isset( $currency['id'], $currency['name'], $currency['currency'], $currency['network'], $currency['rateUsd'] ) ||
             ! is_int( $currency['id'] ) || $currency['id'] <= 0 ||
             ! is_string( $currency['name'] ) || ! is_string( $currency['currency'] ) || ! is_string( $currency['network'] ) ||
             ! is_string( $currency['rateUsd'] ) || ! preg_match( '/^[0-9]+(?:\.[0-9]+)?$/D', $currency['rateUsd'] ) ||
             ! is_finite( (float) $currency['rateUsd'] ) || (float) $currency['rateUsd'] <= 0 ) {
            return array( 'list' => array() );
        }
        
        $json['list'][$index]['rate_usd'] = $currency['rateUsd'];
        $json['list'][$index]['platform'] = $currency['network'];
        unset( $json['list'][$index]['rateUsd'], $json['list'][$index]['network'] );
    }
    return $json;
}

add_action( 'plugins_loaded', function() {

    if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
        add_action( 'admin_notices', function() {
            echo '<div class="notice notice-error"><p><strong>Passimpay</strong> requires WooCommerce to be activated.</p></div>';
        } );
        return;
    }

    if ( class_exists( 'WC_Passimpay_Gateway' ) ) { return; }

    class WC_Passimpay_Gateway extends WC_Payment_Gateway {
        
        public $secret_key;
        public $platform_id;
        public $mode;
        public $payment_type;

        public function __construct() {
            $this->id                 = 'passimpay';
            $this->has_fields          = true;
            $this->method_title       = 'PassimPay for WooCommerce';
            $this->method_description = 'Accept card and cryptocurrency payments through PassimPay.';
            $this->supports           = array( 'products' );

            $this->init_form_fields();
            $this->init_settings();

            $this->title        = $this->get_option( 'title', $this->get_default_title() );
            $this->description  = $this->get_option( 'description', $this->get_default_description() );
            $this->enabled      = $this->get_option( 'enabled', 'no' );
            $this->secret_key   = $this->get_option( 'secret_key' );
            $this->platform_id  = $this->get_option( 'platform_id' );
            $this->mode         = intval( $this->get_option( 'mode', 1 ) );
            $this->payment_type = intval( $this->get_option( 'payment_type', 0 ) ); // 0=both, 1=crypto, 2=card
            $this->icon         = $this->get_icon_url();

            add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
            add_action( 'woocommerce_api_passimpay', array( $this, 'webhook' ) );
            add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ), 10, 1 );
            add_action( 'wp_ajax_set_passimpay_id', array( $this, 'ajax_set_passimpay_id' ) );
            add_action( 'wp_ajax_nopriv_set_passimpay_id', array( $this, 'ajax_set_passimpay_id' ) );
        }

        /** Payment type: 0 = card + crypto, 1 = crypto only, 2 = card only (API createorder type) */
        public function get_default_title() {
            $t = intval( $this->get_option( 'payment_type', 0 ) );
            $titles = array(
                0 => __( 'Pay with card or crypto via Passimpay', 'passimpay' ),
                1 => __( 'Pay with cryptocurrency via Passimpay', 'passimpay' ),
                2 => __( 'Pay with bank card via Passimpay', 'passimpay' ),
            );
            return isset( $titles[ $t ] ) ? $titles[ $t ] : $titles[0];
        }

        public function get_default_description() {
            return __( 'You will be redirected to the secure payment page.', 'passimpay' );
        }

        /** Icon URL by payment type: img/logo.svg, img/logo_crypto.svg, img/logo_card.svg */
        public function get_icon_url() {
            $t   = intval( $this->get_option( 'payment_type', 0 ) );
            $map = array( 0 => 'logo.svg', 1 => 'logo_crypto.svg', 2 => 'logo_card.svg' );
            $file = isset( $map[ $t ] ) ? $map[ $t ] : 'logo.svg';
            $img_dir = plugin_dir_path( __FILE__ ) . 'img/';
            $path = $img_dir . $file;
            if ( ! file_exists( $path ) ) {
                $file = 'logo.svg';
                if ( ! file_exists( $img_dir . $file ) ) {
                    return plugins_url( 'settings_logo_en.svg', __FILE__ );
                }
            }
            return plugins_url( 'img/' . $file, __FILE__ );
        }

        public function init_form_fields(){
            $webhook_url = add_query_arg('wc-api', 'passimpay', home_url('/'));
            $card_warning = __( 'Before enabling card payments, ensure that «Cards/Bank transfer» is turned on in your Passimpay platform settings.', 'passimpay' );
            
            $this->form_fields = array(
                'enabled' => array(
                    'title' => 'Enable/Disable',
                    'label' => 'Enable Passimpay Payment',
                    'type'  => 'checkbox',
                    'default' => 'no'
                ),
                'webhook_url' => array(
                    'title' => 'Notification URL',
                    'type'  => 'text',
                    'description' => 'Copy this URL to your Passimpay platform settings',
                    'default' => $webhook_url,
                    'custom_attributes' => array('readonly' => 'readonly'),
                    'css' => 'width: 100%; font-family: monospace; background: #f9f9f9;'
                ),
                'payment_type' => array(
                    'title'       => __( 'Payment options', 'passimpay' ),
                    'type'        => 'select',
                    'description' => __( 'What to show on the payment page: card, crypto, or both. Must match your Passimpay dashboard.', 'passimpay' ) . ' <br><br><strong style="color:#856404;">&#9432; ' . esc_html( $card_warning ) . '</strong>',
                    'options'     => array(
                        0 => __( 'Card and cryptocurrency', 'passimpay' ),
                        1 => __( 'Cryptocurrency only', 'passimpay' ),
                        2 => __( 'Bank card only', 'passimpay' ),
                    ),
                    'default'     => 0,
                ),
                'title' => array(
                    'title'       => 'Title',
                    'type'        => 'text',
                    'description' => 'Shown to the customer at checkout.',
                    'default'     => '',
                    'desc_tip'    => true,
                    'placeholder' => $this->get_default_title(),
                ),
                'description' => array(
                    'title'       => 'Description',
                    'type'        => 'textarea',
                    'description' => 'Shown to the customer at checkout.',
                    'default'     => $this->get_default_description(),
                ),
                'secret_key' => array(
                    'title' => 'Secret Key',
                    'type'  => 'password'
                ),
                'platform_id' => array(
                    'title' => 'Platform Id',
                    'type'  => 'text'
                ),
                'mode' => array(
                    'title'       => 'Mode',
                    'type'        => 'select',
                    'description' => '1 — generate address and show on Thank You; 2 — redirect to Passimpay order page.',
                    'options'     => array( 1 => 'Obtain address for payment', 2 => 'Redirect to Passimpay order page' ),
                    'default'     => 1,
                ),
            );
        }

        public function payment_fields() {
            if ( intval( $this->mode ) !== 1 ) {
                echo wpautop( wp_kses_post( $this->description ) );
                return;
            }

            $list = passimpay_api_get_currencies( $this->platform_id, $this->secret_key );
            if ( empty( $list['list'] ) || ! is_array( $list['list'] ) ) {
                echo '<p>'.esc_html__( 'Unable to load currencies. Please try again later.', 'passimpay' ).'</p>';
                return;
            }

            $cart_total  = WC()->cart ? WC()->cart->total : 0;
            $current_id = WC()->session->get( 'passimpay_id' );

            echo '<fieldset id="wc-' . esc_attr( $this->id ) . '-form" class="wc-payment-form">';
            echo '<p>'.esc_html( $this->description ).'</p>';
            echo '<div class="form-row form-row-wide"><label>'.esc_html__( 'Choose currency / network', 'passimpay' ).' <span class="required">*</span></label>';
            echo '<select name="passimpay_id" onchange="jQuery(document.body).trigger(\'update_checkout\')">';

            foreach ( $list['list'] as $c ) {
                $cost  = $cart_total / floatval( $c['rate_usd'] ?: 1 );
                $label = sprintf( '%s %s — ~%s %s', $c['name'], $c['platform'], wc_clean( wc_format_decimal( $cost, 8 ) ), $c['currency'] );
                printf(
                    '<option value="%s"%s>%s</option>',
                    esc_attr( $c['id'] ),
                    selected( $current_id, $c['id'], false ),
                    esc_html( $label )
                );
            }
            echo '</select></div></fieldset>';
        }

        public function validate_fields() {
            $chosen_payment_method = WC()->session->get('chosen_payment_method');
            if ( $chosen_payment_method !== $this->id ) {
                return true;
            }
            
            if ( intval( $this->mode ) === 1 && empty( $_POST['passimpay_id'] ) && empty( WC()->session->get( 'passimpay_id' ) ) ) {
                wc_add_notice( __( 'Please choose a currency/network for Passimpay.', 'passimpay' ), 'error' );
                return false;
            }
            return true;
        }

        public function process_payment( $order_id ) {
            
                        
            $order = wc_get_order( $order_id );
            if ( ! $order ) {
                wc_add_notice( __( 'Invalid WooCommerce order.', 'passimpay' ), 'error' );
                return;
            }

            if ( intval( $this->mode ) === 1 ) {
                $shop_currency = get_woocommerce_currency();
                $order_total   = floatval( $order->get_total() );
                
                $amount_for_calc = $order_total;
                
                $list = passimpay_api_get_currencies( $this->platform_id, $this->secret_key );

                $payment_id = null;
                if ( ! empty( $_POST['passimpay_id'] ) ) {
                    $payment_id = sanitize_text_field( wp_unslash( $_POST['passimpay_id'] ) );
                }
                if ( ! $payment_id ) {
                    $payment_id = WC()->session->get( 'passimpay_id' );
                }
                if ( ! $payment_id ) {
                    wc_add_notice( __( 'Please choose a currency/network for Passimpay.', 'passimpay' ), 'error' );
                    return;
                }

                $c = null;
                if ( ! empty( $list['list'] ) ) {
                    foreach ( $list['list'] as $_c ) {
                        if ( strval( $_c['id'] ) === strval( $payment_id ) ) { $c = $_c; break; }
                    }
                }
                if ( ! $c ) {
                    wc_add_notice( __( 'Selected currency is not available. Try again.', 'passimpay' ), 'error' );
                    return;
                }

                $cost = $amount_for_calc / floatval( $c['rate_usd'] ?: 1 );

                $platform_id = filter_var( $this->platform_id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
                $payment_id_value = filter_var( $payment_id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
                if ( $platform_id === false || $payment_id_value === false ) {
                    wc_add_notice( 'Invalid Passimpay platform or currency.', 'error' );
                    return;
                }
                $data = array(
                    'paymentId'  => $payment_id_value,
                    'platformId' => $platform_id,
                    'orderId'    => strval($order_id),
                );
                $payload = json_encode( $data );
                $signature = hash_hmac( 'sha256', $platform_id . ';' . $payload . ';' . $this->secret_key, $this->secret_key );
                $result = wp_remote_post( 'https://api.passimpay.io/v2/address', array(
                    'timeout' => 30,
                    'body' => $payload,
                    'headers' => array( 'Content-Type' => 'application/json', 'x-signature' => $signature ),
                    'redirection' => 0,
                    'httpversion' => '1.1',
                    'user-agent' => 'WooCommerce/' . WC()->version . '; ' . get_site_url(),
                ) );

                if ( is_wp_error( $result ) ) {
                    wc_add_notice( 'Passimpay error: '.$result->get_error_message(), 'error' );
                    return;
                }
                $json = json_decode( wp_remote_retrieve_body( $result ), true );

                if ( wp_remote_retrieve_response_code( $result ) === 200 && isset( $json['result'], $json['address'] ) &&
                     $json['result'] === 1 && is_string( $json['address'] ) && $json['address'] !== '' &&
                     strlen( $json['address'] ) <= 512 && ! preg_match( '/[\x00-\x20\x7f]/', $json['address'] ) &&
                     ( ! isset( $json['destinationTag'] ) || ( is_int( $json['destinationTag'] ) && $json['destinationTag'] >= 0 && $json['destinationTag'] <= 4294967295 ) ) ) {
                    $meta = array(
                        'amount'      => $cost,
                        'amount_shop' => $order_total,
                        'currency'    => $shop_currency,
                        'address'     => $json['address'],
                        'paysys'      => $c,
                        'mode'        => 1,
                        'payment_id'  => $payment_id,
                    );
                    
                    if ( isset( $json['destinationTag'] ) ) {
                        $meta['destinationTag'] = $json['destinationTag'];
                    }
                    $order->update_meta_data( '_passimpay', $meta );
                    if ( ! $order->save() ) {
                        wc_add_notice( __( 'Unable to save PassimPay payment details. Please try again.', 'passimpay' ), 'error' );
                        return;
                    }

                    $order->update_status( 'on-hold', 'Passimpay: awaiting crypto payment.' );
                    WC()->cart->empty_cart();

                    return array(
                        'result'   => 'success',
                        'redirect' => $this->get_return_url( $order ),
                    );
                } else {
                    $msg = isset( $json['message'] ) && is_string( $json['message'] ) ? $json['message'] : 'Unknown error';
                    wc_add_notice( 'Error in payment process! '.esc_html( $msg ), 'error' );
                    return;
                }

            } else {
                                
                $shop_currency = get_woocommerce_currency();
                $order_total   = floatval( $order->get_total() );
                
                $payment_type = intval( $this->get_option( 'payment_type', 0 ) ); // 0=both, 1=crypto, 2=card
                $request_data = array(
                    'platformId' => intval($this->platform_id),
                    'orderId'    => strval($order_id),
                    'amount'     => number_format( $order_total, 2, '.', '' ),
                    'symbol'     => strtoupper($shop_currency),
                    'type'       => $payment_type,
                );
                
                
                $payload = json_encode($request_data, JSON_UNESCAPED_SLASHES);
                
                
                $signature_string = intval($this->platform_id) . ';' . $payload . ';' . $this->secret_key;
                $signature = hash_hmac('sha256', $signature_string, $this->secret_key);
                
                $headers = array(
                    'x-signature' => $signature,
                    'Content-Type' => 'application/json'  
                );

                
                $result = passimpay_remote_post( 
                    'https://api.passimpay.io/v2/createorder', 
                    $payload, 
                    true, 
                    $headers 
                );
                
                
                if ( is_wp_error( $result ) ) {
                    $error_msg = 'Passimpay connection error: ' . $result->get_error_message();
                    wc_add_notice( $error_msg, 'error' );
                                        return;
                }
                
                $response_code = wp_remote_retrieve_response_code( $result );
                $response_body = wp_remote_retrieve_body( $result );
                $response_headers = wp_remote_retrieve_headers( $result );
                
                

                $json = json_decode( $response_body, true );
                
                if ( $response_code === 200 && is_array( $json ) && isset( $json['result'], $json['url'] ) && $json['result'] === 1 &&
                     is_string( $json['url'] ) && strlen( $json['url'] ) <= 2048 && filter_var( $json['url'], FILTER_VALIDATE_URL ) &&
                     wp_parse_url( $json['url'], PHP_URL_SCHEME ) === 'https' && wp_parse_url( $json['url'], PHP_URL_USER ) === null &&
                     wp_parse_url( $json['url'], PHP_URL_PASS ) === null ) {
                                        
                    $meta = array(
                        'url'      => esc_url_raw( $json['url'] ),
                        'mode'     => 2,
                        'amount'   => $order_total,
                        'currency' => $shop_currency,
                    );
                    $order->update_meta_data( '_passimpay', $meta );
                    if ( ! $order->save() ) {
                        wc_add_notice( __( 'Unable to save PassimPay payment details. Please try again.', 'passimpay' ), 'error' );
                        return;
                    }

                    $order->update_status( 'pending', 'Passimpay: redirecting to Passimpay payment page.' );
                    WC()->cart->empty_cart();

                    return array( 'result' => 'success', 'redirect' => $json['url'] );
                } else {
                    $msg = isset( $json['message'] ) && is_string( $json['message'] ) ? $json['message'] : 'Unknown error';
                    $full_error = 'Error in payment process: ' . $msg;
                    
                    
                                        
                    wc_add_notice( esc_html( $full_error ), 'error' );
                    return;
                }
            }
        }

        private function check_order_status( $woocommerce_order_id ) {
            $data = array(
                'platformId' => intval($this->platform_id),
                'orderId'    => strval($woocommerce_order_id),
            );
            
            $payload = json_encode($data, JSON_UNESCAPED_SLASHES);
            
            $signature_string = intval($this->platform_id) . ';' . $payload . ';' . $this->secret_key;
            $signature = hash_hmac('sha256', $signature_string, $this->secret_key);
            
            
            $response = wp_remote_post('https://api.passimpay.io/v2/orderstatus', array(
                'timeout'     => 20,
                'body'        => $payload,
                'headers'     => array(
                    'x-signature'  => $signature,
                    'Content-Type' => 'application/json',
                ),
                'redirection' => 0,
                'httpversion' => '1.1',
            ));
            
            if ( is_wp_error( $response ) ) {
                return false;
            }
            
            $response_body = wp_remote_retrieve_body($response);
            $response_code = wp_remote_retrieve_response_code($response);

            $json = json_decode($response_body, true);
            
            if ( $response_code !== 200 || ! is_array( $json ) || ! isset( $json['result'], $json['status'], $json['amountPaid'], $json['currency'] ) ||
                 (int) $json['result'] !== 1 || ! in_array( $json['status'], array( 'paid', 'wait', 'error' ), true ) ||
                 ! is_string( $json['amountPaid'] ) || ! preg_match( '/^[0-9]+(?:\.[0-9]+)?$/D', $json['amountPaid'] ) ||
                 ! is_string( $json['currency'] ) || ! preg_match( '/^[A-Z]{3}$/D', $json['currency'] ) ) {
                return false;
            }
            return $json;
        }

        public function webhook() {

            $raw_body     = file_get_contents( 'php://input' );
            $json_data    = json_decode( $raw_body, true );
            $is_v2_webhook = is_array( $json_data ) && isset( $json_data['platformId'] );

            if ( $is_v2_webhook ) {
                if ( ! isset( $json_data['type'], $json_data['paymentId'], $json_data['amount'], $json_data['txhash'], $json_data['addressFrom'], $json_data['addressTo'] ) ||
                     $json_data['type'] !== 'deposit' || ! is_string( $json_data['amount'] ) ||
                     ! preg_match( '/^[0-9]+(?:\.[0-9]+)?$/D', $json_data['amount'] ) ||
                     ( isset( $json_data['destinationTag'] ) && ( ! is_int( $json_data['destinationTag'] ) || $json_data['destinationTag'] < 0 || $json_data['destinationTag'] > 4294967295 ) ) ) {
                    status_header( 400 );
                    exit( 'Invalid deposit notification' );
                }
                
                $order_id_value = isset( $json_data['orderId'] ) ? $json_data['orderId'] : null;
                if ( ! is_int( $json_data['platformId'] ) || $json_data['platformId'] <= 0 ||
                     ( ! is_string( $order_id_value ) && ! is_int( $order_id_value ) ) ||
                     ! preg_match( '/^[1-9][0-9]*$/D', (string) $order_id_value ) ||
                     filter_var( $order_id_value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) === false ) {
                    status_header( 400 );
                    exit( 'Invalid platform or order ID' );
                }

                foreach ( array( 'amount', 'txhash', 'addressFrom', 'addressTo', 'feeService' ) as $field ) {
                    if ( array_key_exists( $field, $json_data ) && ( ! is_string( $json_data[ $field ] ) || strlen( $json_data[ $field ] ) > 512 ) ) {
                        status_header( 400 );
                        exit( 'Invalid webhook field' );
                    }
                }
                if ( ( isset( $json_data['paymentId'] ) && ( ! is_int( $json_data['paymentId'] ) || $json_data['paymentId'] <= 0 ) ) ||
                     ( isset( $json_data['confirmations'] ) && ( ! is_int( $json_data['confirmations'] ) || $json_data['confirmations'] < 0 ) ) ) {
                    status_header( 400 );
                    exit( 'Invalid webhook field' );
                }

                $received_signature = isset( $_SERVER['HTTP_X_SIGNATURE'] )
                    ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SIGNATURE'] ) )
                    : '';

                if ( ! $received_signature && function_exists( 'getallheaders' ) ) {
                    foreach ( getallheaders() as $header_name => $header_value ) {
                        if ( strtolower( $header_name ) === 'x-signature' ) {
                            $received_signature = sanitize_text_field( $header_value );
                            break;
                        }
                    }
                }

                $platform_id = isset( $json_data['platformId'] ) ? intval( $json_data['platformId'] ) : 0;
                if ( $platform_id !== intval( $this->platform_id ) ) {
                    status_header( 400 );
                    exit( 'Platform ID mismatch' );
                }

                
                $serialized_body = json_encode( $json_data );
                $signature_contract = intval( $this->platform_id ) . ';' . $serialized_body . ';' . $this->secret_key;
                $calculated_signature = hash_hmac( 'sha256', $signature_contract, $this->secret_key );

                if ( ! $received_signature || ! hash_equals( $calculated_signature, $received_signature ) ) {
                    status_header( 400 );
                    exit( 'Invalid signature' );
                }

                $data = array(
                    'platform_id'  => $platform_id,
                    'payment_id'   => isset( $json_data['paymentId'] ) ? intval( $json_data['paymentId'] ) : 0,
                    'order_id'     => isset( $json_data['orderId'] ) ? absint( $json_data['orderId'] ) : 0,
                    'amount'       => isset( $json_data['amount'] ) ? sanitize_text_field( $json_data['amount'] ) : '0',
                    'txhash'       => isset( $json_data['txhash'] ) ? sanitize_text_field( $json_data['txhash'] ) : '',
                    'address_from' => isset( $json_data['addressFrom'] ) ? sanitize_text_field( $json_data['addressFrom'] ) : '',
                    'address_to'   => isset( $json_data['addressTo'] ) ? sanitize_text_field( $json_data['addressTo'] ) : '',
                    'fee'          => isset( $json_data['feeService'] ) ? sanitize_text_field( $json_data['feeService'] ) : '',
                );

                if ( isset( $json_data['confirmations'] ) ) {
                    $data['confirmations'] = intval( $json_data['confirmations'] );
                }
            } else {
                
                $hash = isset( $_POST['hash'] ) ? sanitize_text_field( wp_unslash( $_POST['hash'] ) ) : '';
                $data = array(
                    'platform_id'  => isset( $_POST['platform_id'] ) ? intval( $_POST['platform_id'] ) : 0,
                    'payment_id'   => isset( $_POST['payment_id'] ) ? intval( $_POST['payment_id'] ) : 0,
                    'order_id'     => isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0,
                    'amount'       => isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '0',
                    'txhash'       => isset( $_POST['txhash'] ) ? sanitize_text_field( wp_unslash( $_POST['txhash'] ) ) : '',
                    'address_from' => isset( $_POST['address_from'] ) ? sanitize_text_field( wp_unslash( $_POST['address_from'] ) ) : '',
                    'address_to'   => isset( $_POST['address_to'] ) ? sanitize_text_field( wp_unslash( $_POST['address_to'] ) ) : '',
                    'fee'          => isset( $_POST['fee'] ) ? sanitize_text_field( wp_unslash( $_POST['fee'] ) ) : '',
                );

                if ( isset( $_POST['confirmations'] ) ) {
                    $data['confirmations'] = intval( $_POST['confirmations'] );
                }

                if ( $data['platform_id'] !== intval( $this->platform_id ) ) {
                    status_header( 400 );
                    exit( 'Platform ID mismatch' );
                }

                $legacy_payload = http_build_query( $data );
                $legacy_signature = hash_hmac( 'sha256', $legacy_payload, $this->secret_key );
                if ( ! $hash || ! hash_equals( $legacy_signature, $hash ) ) {
                    status_header( 400 );
                    exit( 'Invalid signature' );
                }
            }

            $order_id = $data['order_id'];
            if (!$order_id) {
                status_header(400);
                exit('Order ID missing');
            }
            
            global $wpdb;
            $lock = 'passimpay_wc_' . md5( $wpdb->prefix . ':' . $order_id );
            if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) !== 1 ) {
                status_header( 503 );
                exit( 'Payment is being processed' );
            }
            
            register_shutdown_function( function () use ( $wpdb, $lock ) {
                $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
            } );
            $order = wc_get_order($order_id);
            if (!$order) {
                status_header(404);
                exit('Order not found');
            }

            if ( $order->get_payment_method() !== $this->id ) {
                status_header( 400 );
                exit( 'Payment method mismatch' );
            }

            $meta = $order->get_meta( '_passimpay', true );
            if ( is_array( $meta ) && isset( $meta['mode'] ) && (int) $meta['mode'] === 1 ) {
                $tag = $is_v2_webhook && isset( $json_data['destinationTag'] ) ? $json_data['destinationTag'] : null;
                $expected_tag = isset( $meta['destinationTag'] ) ? $meta['destinationTag'] : null;
                if ( ! isset( $meta['payment_id'], $meta['address'] ) ||
                     (string) $data['payment_id'] !== (string) $meta['payment_id'] || $data['address_to'] !== $meta['address'] ||
                     $tag !== $expected_tag ) {
                    status_header( 400 );
                    exit( 'Payment details mismatch' );
                }
            }
			
			$mode = (int) $meta['mode'];
			
			if ( $mode === 1 ) {
				
				if ( ! $is_v2_webhook ) {
					status_header( 400 );
					exit( 'H2H requires v2 webhook' );
				}
				
				if (
					$order->get_currency() !== 'USD'
					|| ( isset( $meta['currency'] ) && $meta['currency'] !== 'USD' )
				) {
					status_header( 400 );
					exit( 'H2H supports USD orders only' );
				}
				
				$tag = $data['destination_tag'];
				$expected_tag = isset( $meta['destinationTag'] )
					? $meta['destinationTag']
					: null;

				if (
					! isset( $meta['payment_id'], $meta['address'] )
					|| (string) $data['payment_id'] !== (string) $meta['payment_id']
					|| $data['address_to'] !== $meta['address']
					|| $tag !== $expected_tag
				) {
					status_header( 400 );
					exit( 'Payment details mismatch' );
				}
				
				$received_amount = $data['amount'];

				$received_amount = $this->passimpay_decimal_normalize( $received_amount );

				$expected_amount = isset( $meta['amount'] )
					? $this->passimpay_decimal_normalize( $meta['amount'] )
					: false;

				if (
					$received_amount === false
					|| $expected_amount === false
					|| $this->passimpay_decimal_compare( $received_amount, '0' ) <= 0
					|| $this->passimpay_decimal_compare( $expected_amount, '0' ) <= 0
					|| empty( $data['txhash'] )
				) {
					status_header( 400 );
					exit( 'Invalid payment amount or transaction hash' );
				}
				
				$transactions = $order->get_meta(
					'_passimpay_h2h_transactions',
					true
				);

				if ( ! is_array( $transactions ) ) {
					$transactions = array();
				}

				$txhash = strtolower( trim( $data['txhash'] ) );

				$transaction_key = hash(
					'sha256',
					$data['payment_id'] . ':' . $txhash
				);

				$is_new_transaction = ! isset( $transactions[ $transaction_key ] );

				if ( $is_new_transaction ) {

					$transactions[ $transaction_key ] = array(
						'txhash'        => $data['txhash'],
						'payment_id'    => $data['payment_id'],
						'amount'        => $received_amount,
						'confirmations' => $data['confirmations'],
						'created_at'    => current_time( 'mysql', true ),
					);

				} else {
					
					$old_amount = $this->passimpay_decimal_normalize(
						$transactions[ $transaction_key ]['amount']
					);

					if (
						$old_amount === false
						|| $this->passimpay_decimal_compare(
							$old_amount,
							$received_amount
						) !== 0
					) {
						status_header( 400 );
						exit( 'Transaction amount mismatch' );
					}
					
					$transactions[ $transaction_key ]['confirmations'] = max(
						(int) $transactions[ $transaction_key ]['confirmations'],
						(int) $data['confirmations']
					);
				}
				
				$total_received = '0';

				foreach ( $transactions as $transaction ) {
					if ( ! isset( $transaction['amount'] ) ) {
						continue;
					}

					$transaction_amount = $this->passimpay_decimal_normalize(
						$transaction['amount']
					);

					if ( $transaction_amount === false ) {
						status_header( 503 );
						exit( 'Invalid stored transaction amount' );
					}

					$total_received = $this->passimpay_decimal_add(
						$total_received,
						$transaction_amount
					);

					if ( $total_received === false ) {
						status_header( 503 );
						exit( 'Cannot calculate received amount' );
					}
				}

				$order->update_meta_data(
					'_passimpay_h2h_transactions',
					$transactions
				);

				$order->update_meta_data(
					'_passimpay_h2h_amount_received',
					$total_received
				);

				if ( ! $order->save() ) {
					status_header( 503 );
					exit( 'Cannot save payment transactions' );
				}

				if ( $is_new_transaction ) {

					$currency_name = isset( $meta['paysys']['currency'] )
						? $meta['paysys']['currency']
						: 'Crypto';

					$network_name = isset( $meta['paysys']['network'] )
						? $meta['paysys']['network']
						: '';

					$transaction_msg = sprintf(
						'PassimPay H2H: received %s %s %s. Total received: %s. Transaction: %s',
						$received_amount,
						$currency_name,
						$network_name,
						$total_received,
						$data['txhash']
					);

					$this->add_payment_note( $order, $transaction_msg );
				}

				if (
					$this->passimpay_decimal_compare(
						$total_received,
						$expected_amount
					) < 0
				) {
					status_header( 200 );
					exit( 'OK - partial payment' );
				}

				if ( $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
					$this->add_payment_note(
						$order,
						'PassimPay H2H: payment received for a cancelled/refunded order. Manual review required.'
					);

					status_header( 200 );
					exit( 'OK - manual review required' );
				}

				if ( ! $order->is_paid() ) {

					$order->payment_complete( $data['txhash'] );

					$order = wc_get_order( $order_id );

					if ( ! $order || ! $order->is_paid() ) {
						status_header( 503 );
						exit( 'Cannot complete WooCommerce payment' );
					}

					$this->add_payment_note(
						$order,
						sprintf(
							'PassimPay H2H: order fully paid. Received %s, expected %s.',
							$total_received,
							$expected_amount
						)
					);
				}

				status_header( 200 );
				exit( 'OK' );
			}

            
            $status_response = $this->check_order_status($order_id);
            if ( $status_response === false ) {
                status_header( 503 );
                exit( 'Cannot verify payment status' );
            }
            $transaction_msg = sprintf(
                'Passimpay transaction: %s, tx: %s, from: %s to: %s',
                $data['amount'],
                $data['txhash'],
                $data['address_from'],
                $data['address_to']
            );
            $this->add_payment_note($order, $transaction_msg);
            
            if ($status_response['result'] === 1) {
                
                $payment_status = isset($status_response['status']) ? $status_response['status'] : '';
                $amount_paid = isset( $status_response['amountPaid'] ) ? (string) $status_response['amountPaid'] : '0';
                $currency = isset($status_response['currency']) ? $status_response['currency'] : 'USD';

                if ($payment_status === 'paid') {
                    
                    if ($order->get_status() !== 'completed' && $order->get_status() !== 'processing') {
                        if ( ! $order->payment_complete($data['txhash']) ) {
                            status_header( 503 );
                            exit( 'Cannot record payment' );
                        }
                        $success_msg = sprintf(
                            'Passimpay: Payment completed (API confirmed status: paid). Total paid: %s %s. Transaction: %s',
                            $amount_paid,
                            $currency,
                            $data['txhash']
                        );
                        $this->add_payment_note($order, $success_msg);
                    }
                } else if ($payment_status === 'wait') {
                    
                    $wait_msg = sprintf(
                        'Passimpay: Partial payment received (API status: wait). Paid so far: %s %s. Transaction: %s',
                        $amount_paid,
                        $currency,
                        $data['txhash']
                    );
                    $this->add_payment_note($order, $wait_msg);
                } else {
                    
                    $unknown_msg = sprintf(
                        'Passimpay: Unknown payment status: %s, Amount paid: %s %s. Transaction: %s',
                        $payment_status,
                        $amount_paid,
                        $currency,
                        $data['txhash']
                    );
                    $this->add_payment_note($order, $unknown_msg);
                }
            } else {
                
                $error_msg = 'Passimpay: Unable to verify payment status via API. Transaction recorded: ' . $data['txhash'];
                $order->add_order_note($error_msg);
            }
            
            status_header(200);
            exit('OK');
        }
		
		private function passimpay_decimal_normalize( $value ) {
			if ( ! is_scalar( $value ) || ! is_numeric( $value ) ) {
				return false;
			}

			if ( is_float( $value ) ) {
				$value = sprintf( '%.18F', $value );
			} else {
				$value = trim( (string) $value );

				if ( ! preg_match( '/^[0-9]+(?:\.[0-9]{1,18})?$/D', $value ) ) {
					return false;
				}
			}

			if ( ! preg_match( '/^[0-9]+(?:\.[0-9]{1,18})?$/D', $value ) ) {
				return false;
			}

			$parts = explode( '.', $value, 2 );

			$whole = ltrim( $parts[0], '0' );
			$whole = $whole === '' ? '0' : $whole;

			$fraction = isset( $parts[1] )
				? rtrim( $parts[1], '0' )
				: '';

			return $fraction !== ''
				? $whole . '.' . $fraction
				: $whole;
		}

		private function passimpay_decimal_add( $left, $right ) {
			$left  = $this->passimpay_decimal_normalize( $left );
			$right = $this->passimpay_decimal_normalize( $right );

			if ( $left === false || $right === false ) {
				return false;
			}

			$a = explode( '.', $left, 2 );
			$b = explode( '.', $right, 2 );

			$scale = max(
				strlen( $a[1] ?? '' ),
				strlen( $b[1] ?? '' )
			);

			$a_digits = ltrim(
				$a[0] . str_pad( $a[1] ?? '', $scale, '0' ),
				'0'
			);

			$b_digits = ltrim(
				$b[0] . str_pad( $b[1] ?? '', $scale, '0' ),
				'0'
			);

			$a_digits = $a_digits === '' ? '0' : $a_digits;
			$b_digits = $b_digits === '' ? '0' : $b_digits;

			$length = max( strlen( $a_digits ), strlen( $b_digits ) );

			$a_digits = str_pad( $a_digits, $length, '0', STR_PAD_LEFT );
			$b_digits = str_pad( $b_digits, $length, '0', STR_PAD_LEFT );

			$carry = 0;
			$result = '';

			for ( $i = $length - 1; $i >= 0; $i-- ) {
				$sum = (int) $a_digits[$i]
					+ (int) $b_digits[$i]
					+ $carry;

				$result = (string) ( $sum % 10 ) . $result;
				$carry = intdiv( $sum, 10 );
			}

			if ( $carry > 0 ) {
				$result = (string) $carry . $result;
			}

			$result = ltrim( $result, '0' );
			$result = $result === '' ? '0' : $result;

			if ( $scale > 0 ) {
				$result = str_pad( $result, $scale + 1, '0', STR_PAD_LEFT );

				$result = substr( $result, 0, -$scale )
					. '.'
					. substr( $result, -$scale );
			}

			return $this->passimpay_decimal_normalize( $result );
		}

		private function passimpay_decimal_compare( $left, $right ) {
			$left  = $this->passimpay_decimal_normalize( $left );
			$right = $this->passimpay_decimal_normalize( $right );

			if ( $left === false || $right === false ) {
				return null;
			}

			$a = explode( '.', $left, 2 );
			$b = explode( '.', $right, 2 );

			if ( strlen( $a[0] ) !== strlen( $b[0] ) ) {
				return strlen( $a[0] ) > strlen( $b[0] ) ? 1 : -1;
			}

			$whole_compare = strcmp( $a[0], $b[0] );

			if ( $whole_compare !== 0 ) {
				return $whole_compare > 0 ? 1 : -1;
			}

			$scale = max(
				strlen( $a[1] ?? '' ),
				strlen( $b[1] ?? '' )
			);

			$fraction_a = str_pad( $a[1] ?? '', $scale, '0' );
			$fraction_b = str_pad( $b[1] ?? '', $scale, '0' );

			$fraction_compare = strcmp( $fraction_a, $fraction_b );

			return $fraction_compare <=> 0;
		}

        private function add_payment_note( $order, $message ) {
            global $wpdb;
            
            $exists = $wpdb->get_var( $wpdb->prepare(
                "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = 'order_note' AND BINARY comment_content = BINARY %s LIMIT 1",
                $order->get_id(), $message
            ) );
            if ( ! $exists && ! $order->add_order_note( $message ) ) {
                status_header( 503 );
                exit( 'Cannot record payment note' );
            }
        }

        public function thankyou_page( $order_id ) {
            if ( ! $order_id ) {
                return;
            }
            
            $order = wc_get_order( $order_id );
            if ( ! $order ) {
                return;
            }
            
            $data = $order->get_meta( '_passimpay', true );
            
            if ( ! is_array( $data ) || empty( $data['address'] ) || empty( $data['paysys'] ) ) {
                return;
            }
            
            if ( ! isset( $data['paysys']['name'] ) || 
                 ! isset( $data['paysys']['currency'] ) || 
                 ! isset( $data['paysys']['platform'] ) ) {
                return;
            }
            
            
            static $rendered_orders = array();
            if ( isset( $rendered_orders[ $order->get_id() ] ) ) {
                return;
            }
            $rendered_orders[ $order->get_id() ] = true;

            $qr = 'https://payment.passimpay.io/qr-code/default/' . rawurlencode( $data['address'] );
            ?>
            <div style="display:flex;gap:20px;align-items:flex-start;margin:20px 0;padding:20px;border:2px solid #ddd;border-radius:8px;background:#f9f9f9;">
                <img src="<?php echo esc_url( $qr ); ?>" height="150" alt="QR Code" style="border:2px solid #fff;border-radius:4px;">
                <div>
                    <h3 style="margin-top:0;">Cryptocurrency Payment Details</h3>
                    <p style="margin:5px 0;"><strong>Payment Address:</strong><br><code style="background:#fff;padding:8px;display:inline-block;margin-top:5px;border-radius:4px;word-break:break-all;"><?php echo esc_html( $data['address'] ); ?></code></p>
                    <?php if ( isset( $data['destinationTag'] ) ) : ?>
                    <p style="margin:5px 0;"><strong>Destination Tag:</strong> <code><?php echo esc_html( $data['destinationTag'] ); ?></code></p>
                    <?php endif; ?>
                    <p style="margin:5px 0;"><strong>Payment System:</strong> <?php echo esc_html( $data['paysys']['name'] ); ?></p>
                    <p style="margin:5px 0;"><strong>Amount:</strong> <?php echo esc_html( wc_format_decimal( $data['amount'], 8 ) ); ?> <?php echo esc_html( $data['paysys']['currency'] ); ?></p>
                    <p style="margin:5px 0;"><strong>Network:</strong> <?php echo esc_html( $data['paysys']['platform'] ); ?></p>
                    <p style="margin:10px 0 0 0;color:#666;font-size:13px;"><em>Scan the QR code with your crypto wallet or copy the address above.</em></p>
                </div>
            </div>
            <?php
        }

        public function ajax_set_passimpay_id() {
            check_ajax_referer( 'wc-passimpay', 'nonce' );

            if ( ! function_exists( 'WC' ) || ! WC()->session ) {
                wp_send_json_error( array( 'message' => __( 'Checkout session is unavailable.', 'passimpay' ) ), 400 );
            }

            $val = isset( $_POST['value'] ) ? sanitize_text_field( wp_unslash( $_POST['value'] ) ) : '';
            WC()->session->set( 'passimpay_id', $val );
            wp_send_json_success( array( 'stored' => $val ) );
        }
		
    }
} );

function passimpay_checkout_field_process( $serialized_post ) {
    if ( ! function_exists( 'WC' ) || ! WC()->session ) {
        return;
    }
    
    parse_str( $serialized_post, $data );
    
    if ( ! isset( $data['payment_method'] ) ) {
        return;
    }
    
    if ( $data['payment_method'] === 'passimpay' && ! empty( $data['passimpay_id'] ) ) {
        WC()->session->set( 'passimpay_id', sanitize_text_field( $data['passimpay_id'] ) );
    } 
    elseif ( $data['payment_method'] !== 'passimpay' && WC()->session->get( 'passimpay_id' ) ) {
        WC()->session->set( 'passimpay_id', null );
    }
}

add_action( 'woocommerce_checkout_update_order_review', 'passimpay_checkout_field_process', 10 );

add_action( 'woocommerce_blocks_loaded', function () {

    if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
        return;
    }

    if ( ! class_exists( 'WC_Passimpay_Blocks_Integration' ) ) {
        class WC_Passimpay_Blocks_Integration extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
            protected $name = 'passimpay';
            /** @var WC_Passimpay_Gateway */
            private $gateway;

            public function initialize() {
                $this->settings = get_option( 'woocommerce_passimpay_settings', array() );
                
                if ( class_exists( 'WC_Passimpay_Gateway' ) ) {
                    $this->gateway = new \WC_Passimpay_Gateway();
                }
            }

            public function is_active() {
                return $this->gateway ? $this->gateway->is_available() : false;
            }

            public function get_payment_method_script_handles() {
                wp_register_script(
                    'wc-passimpay-blocks',
                    false,
                    array( 'wc-blocks-registry', 'wp-element', 'wp-i18n', 'wc-settings' ),
                    '1.2.1',
                    true
                );

                $inline = <<<'JS'
(function(){
    var reg = (window.wc && window.wc.wcBlocksRegistry) ? window.wc.wcBlocksRegistry : null;
    if (!reg || typeof reg.registerPaymentMethod !== 'function') { return; }

    var settings = (window.wc && window.wc.wcSettings && window.wc.wcSettings.getSetting) ? window.wc.wcSettings.getSetting('passimpay_data', {}) : {};
    if (!settings || !settings.gatewayId) { return; }

    function SelectField( props ) {
        var el = window.wp.element.createElement;
        var currencies = settings.currencies || [];
        var estUsd = Number(settings.estUsdTotal || 0);

        var _state = window.wp.element.useState('');
        var selected = _state[0];
        var setSelected = _state[1];

        function persist(value){
            if (!value || !settings.ajaxUrl) return;
            try {
                var form = new FormData();
                form.append('action','set_passimpay_id');
                form.append('value', value);
                form.append('nonce', settings.nonce || '');
                fetch(settings.ajaxUrl, {method:'POST', body: form, credentials:'same-origin'});
            } catch(e){}
        }

        function onChange(e){
            var value = e.target.value;
            setSelected(value);
            persist(value);
        }

        var options = currencies.map(function(c){
            var rate = Number(c.rate_usd || 1) || 1;
            var approx = rate ? (estUsd / rate) : 0;
            var label = c.name + " " + c.platform + (estUsd ? (" — ~" + approx.toFixed(8) + " " + c.currency) : "");
            return el('option', { key: String(c.id), value: String(c.id) }, label);
        });

        return el('div', { className: 'wc-passimpay-fields', style: { marginTop: '8px' } },
            settings.description ? el('p', null, settings.description) : null,
            Number(settings.mode) === 1
                ? el('label', null,
                    'Choose currency / network',
                    el('select', { onChange: onChange, required: true, style: { display:'block', marginTop:'6px', width: '100%' } },
                        el('option', { value: '' }, '— Select —'),
                        options
                    )
                  )
                : null
        );
    }

    var Label = (function(){
        var el = window.wp.element.createElement;
        var img = settings.icon ? el('img', { src: settings.icon, alt: '', style: { height: '18px', marginRight: '8px' } }) : null;
        return el('span', { style: { display: 'inline-flex', alignItems: 'center' } }, img, (settings.title || 'Passimpay'));
    })();

reg.registerPaymentMethod({
  name: settings.gatewayId,
  ariaLabel: settings.title || 'Passimpay',
  label: Label,
  content: window.wp.element.createElement( SelectField ),
  edit: window.wp.element.createElement( SelectField ),
  canMakePayment: function(){ return true; },
  supports: { features: (settings.supports && settings.supports.features) ? settings.supports.features : ['products'] }
});
})();
JS;
                wp_add_inline_script( 'wc-passimpay-blocks', $inline );

                return array( 'wc-passimpay-blocks' );
            }

            public function get_payment_method_script_handles_for_admin() {
                return $this->get_payment_method_script_handles();
            }

            public function get_payment_method_data() {
                $title       = $this->gateway ? $this->gateway->title       : 'Passimpay';
                $description = $this->gateway ? $this->gateway->description : '';
                $icon        = $this->gateway && method_exists( $this->gateway, 'get_icon_url' ) ? $this->gateway->get_icon_url() : plugins_url( 'img/logo.svg', __FILE__ );
                $mode        = $this->gateway ? intval( $this->gateway->mode ) : 1;

                $platform_id = isset( $this->settings['platform_id'] ) ? $this->settings['platform_id'] : '';
                $secret_key  = isset( $this->settings['secret_key'] )  ? $this->settings['secret_key']  : '';

                $currencies  = passimpay_api_get_currencies( $platform_id, $secret_key );
                $list        = isset( $currencies['list'] ) ? $currencies['list'] : array();

                $cart_total = 0;
                if ( function_exists( 'WC' ) && WC()->cart ) {
                    $cart_total = WC()->cart->total;
                }

                return array(
                    'gatewayId'    => 'passimpay',
                    'title'        => wp_kses_post( $title ),
                    'description'  => wp_kses_post( $description ),
                    'icon'         => $icon,
                    'mode'         => $mode,
                    'supports'     => array( 'features' => array( 'products' ) ),
                    'currencies'   => $list,
                    'estUsdTotal'  => $cart_total,
                    'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
                    'nonce'        => wp_create_nonce( 'wc-passimpay' ),
                );
            }
        }
    }

    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function( \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry ) {
            $payment_method_registry->register( new \WC_Passimpay_Blocks_Integration() );
        }
    );
} );
