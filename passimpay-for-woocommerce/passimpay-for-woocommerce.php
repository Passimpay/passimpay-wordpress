<?php
/*
 * Plugin Name: PassimPay for WooCommerce
 * Plugin URI: https://github.com/Passimpay/passimpay-wordpress
 * Description: Accept card and cryptocurrency payments through PassimPay.
 * Author: PassimPay
 * Version: 2.0.9
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.1
 * WC tested up to: 11.3
 * Requires Plugins: woocommerce
 * Text Domain: passimpay-for-woocommerce
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'init', function () {
    //load_plugin_textdomain( 'passimpay-for-woocommerce', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

add_action( 'before_woocommerce_init', function () {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
    }
} );

add_filter( 'woocommerce_payment_gateways', function( $gateways ) {
    $gateways[] = 'WC_Passimpay_Gateway';
    return $gateways;
}, 10, 1 );

function passimpay_remote_post( $url, $body_query, $is_json = false, $headers = array() ) {
    
    $headers['Content-Type'] = ( $is_json )?'application/json':'application/x-www-form-urlencoded';
	
	$body = $body_query;
    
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
        'timeout' => 5,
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
				 
			unset( $json['list'][ $index ] );
            continue;
        }
        
        $json['list'][$index]['rate_usd'] = $currency['rateUsd'];
        $json['list'][$index]['platform'] = $currency['network'];
        unset( $json['list'][$index]['rateUsd'], $json['list'][$index]['network'] );
    }
	$json['list'] = array_values( $json['list'] );
    return $json;
}

function passimpay_get_currencies_cached( $platform_id, $secret_key ) {
    $key    = 'passimpay_currencies_' . (int) $platform_id;
    $cached = get_transient( $key );
    if ( is_array( $cached ) ) {
        return $cached;
    }

    $fresh = passimpay_api_get_currencies( $platform_id, $secret_key );
    if ( ! empty( $fresh['list'] ) ) {
        set_transient( $key, $fresh, 2 * MINUTE_IN_SECONDS );
        set_transient( $key . '_stale', $fresh, 15 * MINUTE_IN_SECONDS );
        return $fresh;
    }

    $stale = get_transient( $key . '_stale' );
    return is_array( $stale ) ? $stale : $fresh;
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
            $this->icon         = $this->get_icon_url();

            add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
            add_action( 'woocommerce_api_passimpay', array( $this, 'webhook' ) );
            add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ), 10, 1 );
            add_action( 'wp_ajax_set_passimpay_id', array( $this, 'ajax_set_passimpay_id' ) );
            add_action( 'wp_ajax_nopriv_set_passimpay_id', array( $this, 'ajax_set_passimpay_id' ) );
        }
		
		public function is_available() {
			if ( ! parent::is_available() ) {
				return false;
			}
			if ( '' === (string) $this->secret_key || (int) $this->platform_id <= 0 ) {
				return false;
			}
			if ( 1 === (int) $this->mode && 'USD' !== get_woocommerce_currency() ) {
				return false;
			}
			return true;
		}

        /** Payment type: 0 = card + crypto, 1 = crypto only, 2 = card only (API createorder type) */
        public function get_default_title() {
            $t = 1;
            $titles = array(
                0 => __( 'Pay with card or crypto via Passimpay', 'passimpay-for-woocommerce' ),
                1 => __( 'Pay with cryptocurrency via Passimpay', 'passimpay-for-woocommerce' ),
                2 => __( 'Pay with bank card via Passimpay', 'passimpay-for-woocommerce' ),
            );
            return isset( $titles[ $t ] ) ? $titles[ $t ] : $titles[0];
        }

        public function get_default_description() {
            return __( 'You will be redirected to the secure payment page.', 'passimpay-for-woocommerce' );
        }

        /** Icon URL by payment type: img/logo.svg, img/logo_crypto.svg, img/logo_card.svg */
        public function get_icon_url() {
            $t   = 1;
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
                    'description' => $webhook_url ."<p>Copy this URL to your Passimpay platform settings</p>",
                    'default' => '',
                    'custom_attributes' => array('readonly' => 'readonly'),
                    'css' => 'display:none;'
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
                    'title' => 'API key',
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
                echo wp_kses_post( wpautop( wp_kses_post( $this->description ) ) );
                return;
            }

            $list = passimpay_get_currencies_cached( $this->platform_id, $this->secret_key );
            if ( empty( $list['list'] ) || ! is_array( $list['list'] ) ) {
                echo '<p>'.esc_html__( 'Unable to load currencies. Please try again later.', 'passimpay-for-woocommerce' ).'</p>';
                return;
            }

            $cart_total  = WC()->cart ? WC()->cart->total : 0;
            $current_id = WC()->session->get( 'passimpay_id' );

            echo '<fieldset id="wc-' . esc_attr( $this->id ) . '-form" class="wc-payment-form">';
            echo '<p>'.esc_html( $this->description ).'</p>';
            echo '<div class="form-row form-row-wide"><label>'.esc_html__( 'Choose currency / network', 'passimpay-for-woocommerce' ).' <span class="required">*</span></label>';
            echo '<select name="passimpay_id" onchange="jQuery(document.body).trigger(\'update_checkout\')">';

            foreach ( $list['list'] as $c ) {
                $cost  = $cart_total / floatval( $c['rate_usd'] ?: 1 );
				if ($cost < floatval($c['minDep'])) {
					continue;
				}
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
            
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce already verified by WooCommerce checkout process.
            if ( intval( $this->mode ) === 1 && empty( $_POST['passimpay_id'] ) && empty( WC()->session->get( 'passimpay_id' ) ) ) {
                wc_add_notice( __( 'Please choose a currency/network for Passimpay.', 'passimpay-for-woocommerce' ), 'error' );
                return false;
            }
            return true;
        }
		
		private function passimpay_amount_to_pay( $order_total, $rate_usd, $decimals = 6 ) {
			$scale = 10 ** $decimals;
			$x = round( (float) $order_total / (float) $rate_usd * $scale, 2 );
			if ( ! is_finite( $x ) || $x <= 0 || $x >= 9.0E15 ) {
				return false;
			}
			$units = (int) ceil( $x );
			return sprintf( '%d.%0' . $decimals . 'd', intdiv( $units, $scale ), $units % $scale );
		}

        public function process_payment( $order_id ) {
            
                        
            $order = wc_get_order( $order_id );
            if ( ! $order ) {
                wc_add_notice( __( 'Invalid WooCommerce order.', 'passimpay-for-woocommerce' ), 'error' );
                return;
            }

            if ( intval( $this->mode ) === 1 ) {
                $shop_currency = $order->get_currency();
				
				if (strtoupper($shop_currency) != 'USD') {
					wc_add_notice( __( 'Crypto payment is available only for orders in USD', 'passimpay-for-woocommerce' ), 'error' );
                    return;
				}
				
                $order_total   = floatval( $order->get_total() );
                
                $amount_for_calc = $order_total;
                
                $list = passimpay_get_currencies_cached( $this->platform_id, $this->secret_key );

                $payment_id = null;
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce already verified by WooCommerce checkout process.
                if ( ! empty( $_POST['passimpay_id'] ) ) {
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce already verified by WooCommerce checkout process.
                    $payment_id = sanitize_text_field( wp_unslash( $_POST['passimpay_id'] ) );
                }
                if ( ! $payment_id ) {
                    $payment_id = WC()->session->get( 'passimpay_id' );
                }
                if ( ! $payment_id ) {
                    wc_add_notice( __( 'Please choose a currency/network for Passimpay.', 'passimpay-for-woocommerce' ), 'error' );
                    return;
                }

                $c = null;
                if ( ! empty( $list['list'] ) ) {
                    foreach ( $list['list'] as $_c ) {
                        if ( strval( $_c['id'] ) === strval( $payment_id ) ) { $c = $_c; break; }
                    }
                }
                if ( ! $c ) {
                    wc_add_notice( __( 'Selected currency is not available. Try again.', 'passimpay-for-woocommerce' ), 'error' );
                    return;
                }
				
				$dp = min( 6, (int) $c['decimals'] );
				
                $cost = $this->passimpay_amount_to_pay( $amount_for_calc, $c['rate_usd'], $dp );
				if ( false === $cost ) {
					wc_add_notice( __( 'Unable to calculate the amount to pay. Please choose another currency.', 'passimpay-for-woocommerce' ), 'error' );
					return;
				}
				
				if (
					$this->passimpay_decimal_compare(
						$cost,
						$c['minDep'],
						$dp
					) < 0
				) {
					wc_add_notice(
						sprintf(
							/* translators: 1: currency code, 2: minimum deposit amount */
							__( 'The minimum payment in %1$s is %2$s.', 'passimpay-for-woocommerce' ),
							$c['currency'],
							$c['minDep']
						),
						'error'
					);
					return;
				}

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
                    wc_add_notice( 'Passimpay error', 'error' );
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
                        'amount_decimals' => $dp,
                    );
                    
                    if ( isset( $json['destinationTag'] ) ) {
                        $meta['destinationTag'] = $json['destinationTag'];
                    }
                    $order->update_meta_data( '_passimpay', $meta );
                    if ( ! $order->save() ) {
                        wc_add_notice( __( 'Unable to save PassimPay payment details. Please try again.', 'passimpay-for-woocommerce' ), 'error' );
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
                                
                $shop_currency = $order->get_currency();
                $order_total   = floatval( $order->get_total() );
                
                $request_data = array(
                    'platformId' => intval($this->platform_id),
                    'orderId'    => strval($order_id),
                    'amount'     => number_format( $order_total, 2, '.', '' ),
                    'symbol'     => strtoupper($shop_currency),
                    'type'       => 1,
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
                    $error_msg = 'Passimpay connection error';
                    wc_add_notice( $error_msg, 'error' );
                                        return;
                }
                
                $response_code = wp_remote_retrieve_response_code( $result );
                $response_body = wp_remote_retrieve_body( $result );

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
                        wc_add_notice( __( 'Unable to save PassimPay payment details. Please try again.', 'passimpay-for-woocommerce' ), 'error' );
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
                'timeout'     => 6,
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
			
			$expected = hash_hmac(
				'sha256',
				(int) $this->platform_id . ';' . $raw_body . ';' . $this->secret_key,
				$this->secret_key
			);

			if ( '' === (string) $this->secret_key || ! $received_signature || ! hash_equals( $expected, $received_signature ) ) {
				status_header( 403 );
				exit( 'Invalid signature' );
			}
			
			if (isset($json_data['type']) && $json_data['type'] !== 'deposit') {
				status_header( 200 );
				exit( 'Invalid deposit notification' );
			}

			if ( ! isset( $json_data['paymentId'], $json_data['amount'], $json_data['txhash'], $json_data['addressFrom'], $json_data['addressTo'] ) || ! is_string( $json_data['amount'] ) ||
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
				status_header( 200 );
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
			
			$platform_id = isset( $json_data['platformId'] ) ? intval( $json_data['platformId'] ) : 0;
			if ( $platform_id !== intval( $this->platform_id ) ) {
				status_header( 403 );
				exit( 'Platform ID mismatch' );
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
            

            $order_id = $data['order_id'];
            if (!$order_id) {
                status_header(200);
                exit('Order ID missing');
            }
            
            global $wpdb;
            $lock = 'passimpay_wc_' . md5( $wpdb->prefix . ':' . $order_id );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GET_LOCK() is a MySQL session-level advisory lock; caching is not applicable.
            if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) !== 1 ) {
                status_header( 503 );
                exit( 'Payment is being processed' );
            }
            
            register_shutdown_function( function () use ( $wpdb, $lock ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GET_LOCK() is a MySQL session-level advisory lock; caching is not applicable.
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
            if ( ! is_array( $meta ) || ! isset( $meta['mode'] ) ) {
				$order->add_order_note( 'PassimPay: a payment notification has been received, but the order lacks payment details. Manual verification is required.' );
				status_header( 200 );
				exit( 'OK - manual review required' );
			}
			
			$mode = (int) $meta['mode'];
			
			if ( $mode === 1 ) {
				
				if (isset($data['confirmations']) && $data['confirmations'] < 2)
				{
					status_header( 200 );
					exit( 'confirmations min 2' );
				}
				
				if (
					$order->get_currency() !== 'USD'
					|| ( isset( $meta['currency'] ) && $meta['currency'] !== 'USD' )
				) {
					status_header( 400 );
					exit( 'H2H supports USD orders only' );
				}
				
				$tag = array_key_exists( 'destinationTag', $json_data ) ? $json_data['destinationTag'] : null;
				$expected_tag = isset( $meta['destinationTag'] ) ? $meta['destinationTag'] : null;

				if (
					! isset( $meta['payment_id'], $meta['address'] )
					|| (string) $data['payment_id'] !== (string) $meta['payment_id']
					|| $data['address_to'] !== $meta['address']
					|| $tag !== $expected_tag
				) {
					status_header( 400 );
					exit( 'Payment details mismatch' );
				}
				
				$dp = isset( $meta['amount_decimals'] ) ? (int) $meta['amount_decimals'] : 6;
				
				$received_amount = $data['amount'];

				$received_amount = $this->passimpay_decimal_normalize( $received_amount, $dp );

				$expected_amount = isset( $meta['amount'] )
					? $this->passimpay_decimal_normalize( $meta['amount'], $dp  )
					: false;

				if (
					$received_amount === false
					|| $expected_amount === false
					|| $this->passimpay_decimal_compare( $received_amount, '0', $dp ) <= 0
					|| $this->passimpay_decimal_compare( $expected_amount, '0', $dp ) <= 0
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
						$transactions[ $transaction_key ]['amount'], $dp 
					);

					if (
						$old_amount === false
						|| $this->passimpay_decimal_compare(
							$old_amount,
							$received_amount, 
							$dp
						) !== 0
					) {
						status_header( 400 );
						exit( 'Transaction amount mismatch' );
					}
					
				}
				
				$total_received = '0';

				foreach ( $transactions as $transaction ) {
					if ( ! isset( $transaction['amount'] ) ) {
						continue;
					}

					$transaction_amount = $this->passimpay_decimal_normalize(
						$transaction['amount'], $dp 
					);

					if ( $transaction_amount === false ) {
						status_header( 503 );
						exit( 'Invalid stored transaction amount' );
					}

					$total_received = $this->passimpay_decimal_add(
						$total_received,
						$transaction_amount,
						$dp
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

					$network_name = isset( $meta['paysys']['platform'] )
						? $meta['paysys']['platform']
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
						$expected_amount,
						$dp
					) < 0
				) {
					status_header( 200 );
					exit( 'OK - partial payment' );
				}
				
				if ( $order->is_paid() ) {
					if ( $is_new_transaction ) {
						$this->add_payment_note( $order, 'PassimPay H2H: additional payment received for an already paid order. Manual review required.' );
					}
					status_header( 200 );
					exit( 'OK' );
				}
				
				if ($order->get_status() !== 'pending' && $order->get_status() !== 'on-hold') {
					$this->add_payment_note(
						$order,
						sprintf('PassimPay H2H: payment received for a %s order. Manual review required.', $order->get_status())
					);

					status_header( 200 );
					exit( 'OK - manual review required' );
				}

				if ( ! $order->is_paid() ) {
					
					if ($meta['amount_shop'] != $order->get_total()) {
						$this->add_payment_note( $order, 'PassimPay H2H: the invoice has been paid, but the order amount or currency differs from those on the invoice. Manual review is required.' );
						status_header( 200 );
						exit( 'OK - manual review required' );
					}
					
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
                    
					if ( $order->is_paid() ) {
						// repeat notification for an already paid invoice: do not change the status, no note needed
					} elseif ($order->has_status( array( 'pending', 'on-hold' ) )) {
						
						$invoiced_amount   = isset( $meta['amount'] ) ? number_format( (float) $meta['amount'], 2, '.', '' ) : null;
						$invoiced_currency = isset( $meta['currency'] ) ? $meta['currency'] : null;
						$current_amount    = number_format( (float) $order->get_total(), 2, '.', '' );

						if ( $invoiced_amount !== $current_amount
							|| $invoiced_currency !== $order->get_currency()
							|| $currency !== $invoiced_currency ) {
							$this->add_payment_note( $order, 'PassimPay: the invoice has been paid, but the order amount or currency differs from those on the invoice. Manual review is required.' );
							status_header( 200 );
							exit( 'OK - manual review required' );
						}
						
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
                    } else {
						$this->add_payment_note( $order, sprintf( 'PassimPay: invoice paid for an order in status %s. Manual review required.', $order->get_status() ) );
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
		
		private function passimpay_decimal_normalize( $value, $decimals = 6 ) {
			if ( ! is_scalar( $value ) || ! is_numeric( $value ) ) {
				return false;
			}

			if ( is_float( $value ) ) {
				$value = sprintf( '%.18F', $value );
			} else {
				$value = trim( (string) $value );
			}

			if ( ! preg_match( '/^[0-9]+(?:\.[0-9]{1,18})?$/D', $value ) ) {
				return false;
			}

			$parts = explode( '.', $value, 2 );

			$whole = ltrim( $parts[0], '0' );
			$whole = $whole === '' ? '0' : $whole;

			$fraction = isset( $parts[1] ) ? $parts[1] : '';

			$fraction = substr( $fraction, 0, $decimals );

			$fraction = rtrim( $fraction, '0' );

			return $fraction !== ''
				? $whole . '.' . $fraction
				: $whole;
		}

		private function passimpay_decimal_add( $left, $right, $decimals = 6 ) {
			$left  = $this->passimpay_decimal_normalize( $left, $decimals );
			$right = $this->passimpay_decimal_normalize( $right, $decimals );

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

			return $this->passimpay_decimal_normalize( $result, $decimals );
		}

		private function passimpay_decimal_compare( $left, $right, $decimals = 6 ) {
			$left  = $this->passimpay_decimal_normalize( $left, $decimals );
			$right = $this->passimpay_decimal_normalize( $right, $decimals );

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
            
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GET_LOCK() is a MySQL session-level advisory lock; caching is not applicable.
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
			$amount_text = is_string( $data['amount'] ) ? $data['amount'] : wc_format_decimal( $data['amount'], 8 );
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
                    <p style="margin:5px 0;"><strong>Amount:</strong> <?php echo esc_html( $amount_text ); ?> <?php echo esc_html( $data['paysys']['currency'] ); ?></p>
                    <p style="margin:5px 0;"><strong>Network:</strong> <?php echo esc_html( $data['paysys']['platform'] ); ?></p>
                    <p style="margin:10px 0 0 0;color:#666;font-size:13px;"><em>Scan the QR code with your crypto wallet or copy the address above.</em></p>
                </div>
            </div>
            <?php
        }

        public function ajax_set_passimpay_id() {
            check_ajax_referer( 'wc-passimpay', 'nonce' );

            if ( ! function_exists( 'WC' ) || ! WC()->session ) {
                wp_send_json_error( array( 'message' => __( 'Checkout session is unavailable.', 'passimpay-for-woocommerce' ) ), 400 );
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
		var useEffect = window.wp.element.useEffect;
        var el = window.wp.element.createElement;
        var currencies = settings.currencies || [];
        var estUsd = Number(settings.estUsdTotal || 0);

        var _state = window.wp.element.useState('');
        var selected = _state[0];
        var setSelected = _state[1];
		
		useEffect( function () {
			var unsubscribe = props.eventRegistration.onPaymentSetup( function () {
				if ( Number( settings.mode ) === 1 && ! selected ) {
					return {
						type: props.emitResponse.responseTypes.ERROR,
						message: 'Choose currency / network'
					};
				}
				return {
					type: props.emitResponse.responseTypes.SUCCESS,
					meta: { paymentMethodData: { passimpay_id: String( selected ) } }
				};
			} );
			return unsubscribe;
		}, [ selected ] );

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
			if (approx < c.minDep) return false;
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

                $currencies  = passimpay_get_currencies_cached( $platform_id, $secret_key );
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
