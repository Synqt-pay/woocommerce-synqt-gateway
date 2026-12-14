<?php
/**
 * SYNQT Payment Web App (hosted redirect) gateway.
 *
 * Flow (https://developers.synqt.io/api/payin-webapp.html):
 * 1. process_payment() picks a unique idPayin, requests an auth token limited
 *    to that payin and the exact order amount, and redirects the shopper to
 *    the Payment Web App.
 * 2. The shopper pays and is sent back to the order-received page.
 * 3. SYNQT POSTs {"idEntity": "<idPayin>"} to /wc-api/synqt/ on each status
 *    change. Callbacks are unsigned, so neither the callback nor the browser
 *    return is trusted: both only trigger sync_payin(), which reads the
 *    authoritative status from GET /payins/{idPayin}.
 *
 * @package SynqtGateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * SYNQT payment gateway.
 */
class WC_Gateway_Synqt extends WC_Payment_Gateway {

	const ID = 'synqt';

	// Keyed by the saved "testmode" value, which was a yes/no checkbox before Stable was added.
	const ENVIRONMENTS = array(
		'yes'    => array(
			'api'    => 'https://api.sandbox.synqt.io',
			'webapp' => 'https://payment.sandbox.synqt.io/',
		),
		'stable' => array(
			'api'    => 'https://api.stable.aopay.io',
			'webapp' => 'https://payment.stable.aopay.io/',
		),
		// TODO: confirm the live Payment Web App domain with SYNQT; the docs only show the sandbox one.
		'no'     => array(
			'api'    => 'https://api.synqt.io',
			'webapp' => 'https://payment.synqt.io/',
		),
	);

	const API_VERSION = '2';

	const ID_PAYIN_META = '_synqt_id_payin';

	// One entry per attempt. Callbacks are only honoured for IDs this site issued for that order.
	const ATTEMPT_META = '_synqt_attempt';

	const SECRET_FIELDS = array( 'private_key', 'secret' );

	/**
	 * Selected environment from ENVIRONMENTS.
	 *
	 * @var array
	 */
	private $environment;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = __( 'SYNQT', 'synqt-gateway' );
		$this->method_description = __( 'Redirects shoppers to the SYNQT Payment Web App.', 'synqt-gateway' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->icon               = file_exists( dirname( SYNQT_GATEWAY_FILE ) . '/assets/images/icon.png' ) ? plugins_url( 'assets/images/icon.png', SYNQT_GATEWAY_FILE ) : '';

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );
		$mode              = $this->get_option( 'testmode' );
		$is_dev_only       = 'stable' === $mode && 'local' !== wp_get_environment_type();
		$this->environment = $is_dev_only ? self::ENVIRONMENTS['yes'] : ( self::ENVIRONMENTS[ $mode ] ?? self::ENVIRONMENTS['yes'] );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_filter( 'pre_update_option_woocommerce_synqt_settings', array( $this, 'protect_credentials' ), 10, 2 );
		add_filter( 'woocommerce_rest_prepare_payment_gateway', array( $this, 'redact_rest_credentials' ), 10, 2 );
		add_action( 'woocommerce_api_' . $this->id, array( $this, 'handle_callback' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'handle_return' ) );
	}

	/**
	 * Admin settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'checkout'      => array(
				'title'       => __( 'Checkout', 'synqt-gateway' ),
				'type'        => 'title',
				'description' => __( 'How SYNQT appears to shoppers.', 'synqt-gateway' ),
			),
			'enabled'       => array(
				'title'   => __( 'Enable/Disable', 'synqt-gateway' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable SYNQT payments', 'synqt-gateway' ),
				'default' => 'no',
			),
			'title'         => array(
				'title'   => __( 'Title', 'synqt-gateway' ),
				'type'    => 'text',
				'default' => __( 'Pay with SYNQT', 'synqt-gateway' ),
			),
			'description'   => array(
				'title'   => __( 'Description', 'synqt-gateway' ),
				'type'    => 'textarea',
				'default' => __( 'You will be redirected to SYNQT to complete your payment securely.', 'synqt-gateway' ),
			),
			'connection'    => array(
				'title'       => __( 'Connection', 'synqt-gateway' ),
				'type'        => 'title',
				'description' => __( 'Enter the credentials SYNQT issued for the selected environment. When you switch environment, replace them with that environment\'s credentials.', 'synqt-gateway' ),
			),
			'testmode'      => array(
				'title'   => __( 'Environment', 'synqt-gateway' ),
				'type'    => 'select',
				// Stable is only for developing this plugin, so it is only offered when WP_ENVIRONMENT_TYPE is "local".
				'options' => array(
					'yes' => __( 'Sandbox', 'synqt-gateway' ),
					'no'  => __( 'Live', 'synqt-gateway' ),
				) + ( 'local' === wp_get_environment_type() ? array( 'stable' => __( 'Stable (development only)', 'synqt-gateway' ) ) : array() ),
				'default' => 'yes',
			),
			'merchant_code' => array(
				'title' => __( 'Merchant ID', 'synqt-gateway' ),
				'type'  => 'text',
			),
			'private_key'   => array(
				'title'       => __( 'Private key', 'synqt-gateway' ),
				'type'        => 'textarea',
				'description' => __( 'PEM RSA private key whose public key is registered with SYNQT. Preferred over the secret key.', 'synqt-gateway' ),
			),
			'secret'        => array(
				'title'       => __( 'Merchant secret key', 'synqt-gateway' ),
				'type'        => 'password',
				'description' => __( 'Deprecated by SYNQT. Only used when no private key is set.', 'synqt-gateway' ),
			),
			'callbacks'     => array(
				'title' => __( 'Payment status callbacks', 'synqt-gateway' ),
				'type'  => 'title',
			),
			'callback_url'  => array(
				'title'             => __( 'Callback URL', 'synqt-gateway' ),
				'type'              => 'url',
				'placeholder'       => WC()->api_request_url( self::ID ),
				'description'       => sprintf(
					/* translators: %s: default callback URL */
					__( 'Where SYNQT sends payment status callbacks. It must be reachable from the internet. Leave blank to use %s. A custom URL, such as a tunnel, must forward to that address.', 'synqt-gateway' ),
					'<code>' . esc_html( WC()->api_request_url( self::ID ) ) . '</code>'
				),
				'sanitize_callback' => fn( $value ) => esc_url_raw( trim( stripslashes( (string) $value ) ), array( 'https', 'http' ) ),
			),
			'troubleshooting' => array(
				'title' => __( 'Troubleshooting', 'synqt-gateway' ),
				'type'  => 'title',
			),
			'logging'         => array(
				'title'       => __( 'Transaction logging', 'synqt-gateway' ),
				'type'        => 'checkbox',
				'label'       => __( 'Log SYNQT API requests, callbacks and payment statuses', 'synqt-gateway' ),
				'default'     => 'no',
				'description' => sprintf(
					/* translators: %s: link to the WooCommerce logs page */
					__( 'Entries appear under %s with the source "synqt". Errors are always logged. Keys, tokens and shopper details are never logged.', 'synqt-gateway' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=synqt' ) ) . '">' . esc_html__( 'WooCommerce > Status > Logs', 'synqt-gateway' ) . '</a>'
				),
			),
		);

		// A blank submission keeps the saved value, as admin_options() never prints it.
		foreach ( self::SECRET_FIELDS as $key ) {
			$this->form_fields[ $key ]['sanitize_callback'] = fn( $value ) => '' === trim( (string) $value ) ? $this->get_option( $key ) : trim( stripslashes( $value ) );
		}
	}

	/**
	 * Shop managers hold manage_woocommerce but must not read or change the
	 * credentials: keep the saved ones when anyone else saves the settings
	 * (settings page or REST API).
	 *
	 * @param mixed $value     New settings.
	 * @param mixed $old_value Old settings.
	 * @return mixed
	 */
	public function protect_credentials( $value, $old_value ) {
		if ( ! is_user_logged_in() || current_user_can( 'manage_options' ) || ! is_array( $value ) ) {
			return $value;
		}
		foreach ( array_merge( self::SECRET_FIELDS, array( 'merchant_code', 'testmode' ) ) as $key ) {
			if ( isset( $old_value[ $key ] ) ) {
				$value[ $key ] = $old_value[ $key ];
			} else {
				unset( $value[ $key ] );
			}
		}
		return $value;
	}

	/**
	 * WooCommerce's gateway REST endpoint returns saved values as they are, so blank the secrets.
	 *
	 * @param WP_REST_Response   $response Response.
	 * @param WC_Payment_Gateway $gateway  Gateway.
	 * @return WP_REST_Response
	 */
	public function redact_rest_credentials( $response, $gateway ) {
		if ( ! $gateway instanceof self || ! $response instanceof WP_REST_Response ) {
			return $response;
		}
		$data = $response->get_data();
		foreach ( self::SECRET_FIELDS as $key ) {
			if ( isset( $data['settings'][ $key ]['value'] ) ) {
				$data['settings'][ $key ]['value'] = '';
			}
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Settings page, with saved keys and secrets left out of the HTML.
	 */
	public function admin_options() {
		$settings = $this->settings;
		foreach ( self::SECRET_FIELDS as $key ) {
			if ( '' !== $this->get_option( $key ) ) {
				$this->form_fields[ $key ]['placeholder'] = __( 'Saved. Paste a new value to replace it.', 'synqt-gateway' );
			}
			$this->settings[ $key ] = '';
		}

		parent::admin_options();

		$this->settings = $settings;
	}

	/**
	 * Only offer the gateway once credentials are set.
	 *
	 * @return bool
	 */
	public function is_available() {
		return parent::is_available()
			&& '' !== $this->get_option( 'merchant_code' )
			&& ( '' !== $this->get_option( 'private_key' ) || '' !== $this->get_option( 'secret' ) );
	}

	/**
	 * Read by WooCommerce's Payments settings page to show its "Test mode"
	 * badge. Everything except Live is a test environment.
	 *
	 * @return bool
	 */
	public function is_test_mode() {
		return 'no' !== $this->get_option( 'testmode' );
	}

	/**
	 * Get a restricted token and redirect the shopper to the Payment Web App.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || $order->get_total() <= 0 ) {
			wc_add_notice( __( 'We could not start your payment. Please try again or choose another payment method.', 'synqt-gateway' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// A new idPayin per attempt, so a shopper can retry after a failed payment.
		$id_payin = 'wc-' . $order->get_id() . '-' . wp_generate_password( 12, false );
		$amount   = wc_format_decimal( $order->get_total(), wc_get_price_decimals() );

		// The token travels in the redirect URL, so lock it to this payin and amount.
		$token = $this->get_token(
			array(
				'POST /payins/!availablePaymentOptions',
				"POST /payins/{$id_payin}",
				"GET /payins/{$id_payin}",
			),
			array(
				'money' => array(
					'amount'       => (float) $amount,
					'currencyCode' => $order->get_currency(),
				),
			)
		);

		if ( is_wp_error( $token ) ) {
			$this->log( 'Auth token request failed for order ' . $order->get_id() . ': ' . $token->get_error_message() );
			wc_add_notice( __( 'We could not start your payment. Please try again or choose another payment method.', 'synqt-gateway' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( self::ID_PAYIN_META, $id_payin );
		$order->add_meta_data( self::ATTEMPT_META, $id_payin );
		$order->add_order_note( sprintf( 'Redirected to SYNQT with idPayin %s.', $id_payin ) );
		$order->save();
		$this->log( sprintf( 'Order %1$d: redirecting to %2$s with idPayin %3$s for %4$s %5$s.', $order->get_id(), $this->environment['webapp'], $id_payin, $amount, $order->get_currency() ), 'info' );

		$redirect = $this->environment['webapp'] . '?' . http_build_query(
			array(
				'merchantCode' => $this->get_option( 'merchant_code' ),
				'idPayin'      => $id_payin,
				'token'        => $token,
				'amount'       => $amount,
				'currencyCode' => $order->get_currency(),
				'callbackUrl'  => $this->get_option( 'callback_url' ) ?: WC()->api_request_url( self::ID ),
				'returnUrl'    => $this->get_return_url( $order ),
				'emailAddress' => $order->get_billing_email(),
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);

		return array(
			'result'   => 'success',
			'redirect' => $redirect,
		);
	}

	/**
	 * Callback handler at /wc-api/synqt/. Responds and exits.
	 *
	 * SYNQT retries non-200 responses 4 times at 2 minute intervals.
	 */
	public function handle_callback() {
		// The callback body is a one-field JSON object, so 4 KB is plenty.
		$event    = json_decode( (string) file_get_contents( 'php://input', false, null, 0, 4096 ), true );
		$id_payin = is_array( $event ) ? (string) ( $event['idEntity'] ?? '' ) : '';
		$order    = preg_match( '/^wc-(\d+)-[A-Za-z0-9]{12}$/', $id_payin, $matches ) ? wc_get_order( absint( $matches[1] ) ) : false;
		// Unsigned callback: only an ID this site issued for this order may cost an API call.
		$attempts = $order ? array_map( fn( $meta ) => $meta->value, $order->get_meta( self::ATTEMPT_META, false ) ) : array();
		$known    = $order && $order->get_payment_method() === $this->id && in_array( $id_payin, $attempts, true );

		// The ID is untrusted input, so it is length-limited and JSON-quoted in the log.
		$this->log( sprintf( 'Callback for idPayin %1$s: %2$s.', wp_json_encode( substr( $id_payin, 0, 250 ) ), $known ? 'checking status' : 'no matching SYNQT order, replied 404' ), 'info' );

		if ( ! $known ) {
			status_header( 404 );
			exit;
		}

		status_header( $this->sync_payin( $order, $id_payin ) ? 200 : 500 );
		exit;
	}

	/**
	 * Check the status when the shopper lands on the order-received page, in
	 * case the callback has not arrived yet (or cannot reach a local site).
	 *
	 * @param int $order_id Order ID.
	 */
	public function handle_return( $order_id ) {
		$order    = wc_get_order( $order_id );
		$id_payin = $order ? $order->get_meta( self::ID_PAYIN_META ) : '';

		// Throttled per order so refreshing the page cannot flood the SYNQT API.
		if ( $id_payin && $order->has_status( 'pending' ) && ! get_transient( 'synqt_sync_' . $order->get_id() ) ) {
			set_transient( 'synqt_sync_' . $order->get_id(), 1, 10 );
			$this->sync_payin( $order, $id_payin );
		}
	}

	/**
	 * Update the order from the authoritative payin status.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $id_payin Payin ID; may be an earlier attempt for this order.
	 * @return bool False if the status could not be fetched.
	 */
	private function sync_payin( $order, $id_payin ) {
		$token = $this->get_token( array( "GET /payins/{$id_payin}" ) );
		$payin = is_wp_error( $token ) ? $token : $this->api_request( 'GET', '/payins/' . rawurlencode( $id_payin ), $token );

		if ( is_wp_error( $payin ) ) {
			$this->log( "Status check failed for {$id_payin}: " . $payin->get_error_message() );
			return false;
		}

		$status       = $payin['process']['status'] ?? '';
		$is_current   = $order->get_meta( self::ID_PAYIN_META ) === $id_payin;
		$this->log(
			sprintf(
				'Payin %1$s (order %2$d): status %3$s, requested %4$s %5$s, test %6$s, failure reasons %7$s.',
				$id_payin,
				$order->get_id(),
				$status ?: 'missing',
				$payin['paymentRequested']['money']['amount'] ?? '?',
				$payin['paymentRequested']['money']['currencyCode'] ?? '?',
				empty( $payin['process']['isTest'] ) ? 'no' : 'yes',
				wp_json_encode( $payin['process']['failureReasons'] ?? array() )
			),
			'info'
		);
		$matches      = fn( $money ) => wc_format_decimal( $money['amount'] ?? 0, wc_get_price_decimals() ) === wc_format_decimal( $order->get_total(), wc_get_price_decimals() )
			&& ( $money['currencyCode'] ?? '' ) === $order->get_currency();
		// moneyRequired is what the shopper actually owed, and can be lower than requested (e.g. a short payment).
		// shortcut: a moneyRequired in another currency also puts the order on hold, revisit if SYNQT converts currency.
		$money_ok     = $matches( $payin['paymentRequested']['money'] ?? array() )
			&& ( ! isset( $payin['paymentMethodResponse']['moneyRequired'] ) || $matches( $payin['paymentMethodResponse']['moneyRequired'] ) );
		$wrong_system = 'no' === $this->get_option( 'testmode' ) && ! empty( $payin['process']['isTest'] );

		switch ( $status ) {
			case 'SUCCESS':
				if ( $order->is_paid() ) {
					if ( $order->get_transaction_id() !== $id_payin ) {
						$order->add_order_note( sprintf( 'SYNQT payin %s also succeeded after this order was already paid. Check for a duplicate payment and refund it in the SYNQT back-office.', $id_payin ) );
					}
				} elseif ( ! $money_ok || $wrong_system ) {
					$order->update_status( 'on-hold', sprintf( 'SYNQT payin %s succeeded but its amount, currency or test flag does not match this order. Check before fulfilling.', $id_payin ) );
				} else {
					$order->update_meta_data( self::ID_PAYIN_META, $id_payin );
					$order->payment_complete( $id_payin );
				}
				break;
			case 'FAILED':
			case 'REFUSED':
				// Ignore failures of earlier attempts; the shopper may have retried.
				if ( $is_current && ! $order->is_paid() ) {
					$reasons = wp_json_encode( $payin['process']['failureReasons'] ?? array() );
					$order->update_status( 'failed', sprintf( 'SYNQT payin %1$s %2$s: %3$s', $id_payin, strtolower( $status ), $reasons ) );
				}
				break;
		}

		return true;
	}

	/**
	 * Get an auth token limited to the given operations.
	 *
	 * @param string[] $operations Allowed endpoints, "METHOD /path".
	 * @param array    $extra      Extra request fields, e.g. money.
	 * @return string|WP_Error
	 */
	private function get_token( $operations, $extra = array() ) {
		$request = array_merge(
			array(
				'merchantCode' => $this->get_option( 'merchant_code' ),
				'validitySecs' => 1800,
				'operations'   => $operations,
			),
			$extra
		);
		$headers = array();

		$private_key = $this->get_option( 'private_key' );
		if ( '' !== $private_key ) {
			$request['timestamp'] = time();
			$body                 = wp_json_encode( $request );
			if ( ! openssl_sign( $body, $signature, $private_key, OPENSSL_ALGO_SHA256 ) ) {
				return new WP_Error( 'synqt_signature', 'Could not sign the token request. Check the private key.' );
			}
			$headers['X-Signature'] = base64_encode( $signature ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		} else {
			$request['secret'] = $this->get_option( 'secret' );
			$body              = wp_json_encode( $request );
		}

		$response = $this->api_request( 'POST', '/auth-tokens', null, $body, $headers );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return empty( $response['token'] ) ? new WP_Error( 'synqt_api', 'No token in /auth-tokens response.' ) : $response['token'];
	}

	/**
	 * Call the SYNQT API.
	 *
	 * @param string      $method  HTTP method.
	 * @param string      $path    Path below the API base URL.
	 * @param string|null $token   Bearer token.
	 * @param string|null $body    JSON body, sent exactly as given (it may be signed).
	 * @param array       $headers Extra headers.
	 * @return array|WP_Error Decoded response body.
	 */
	private function api_request( $method, $path, $token = null, $body = null, $headers = array() ) {
		$headers += array(
			'X-API-Version' => self::API_VERSION,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		);
		if ( $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		// A 429 from SYNQT slows every call from this site, not just the one that got it.
		if ( get_transient( 'synqt_backoff' ) ) {
			return new WP_Error( 'synqt_rate_limited', 'SYNQT asked us to slow down; try again shortly.' );
		}

		$response = wp_remote_request(
			$this->environment['api'] . $path,
			array(
				'method'  => $method,
				'timeout' => 30,
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		// Bodies are not logged: they carry tokens and shopper details.
		$this->log( sprintf( 'API %1$s %2$s%3$s: HTTP %4$d.', $method, $this->environment['api'], $path, $code ), 'info' );

		if ( 429 === $code ) {
			set_transient( 'synqt_backoff', 1, min( max( (int) wp_remote_retrieve_header( $response, 'retry-after' ), 5 ), 300 ) );
		}

		// The body is left out of the error: it can echo shopper details.
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'synqt_api', sprintf( 'SYNQT API %1$s %2$s returned HTTP %3$d.', $method, $path, $code ) );
		}

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Log to WooCommerce > Status > Logs under the "synqt" source. Errors are
	 * always logged; other levels only with transaction logging enabled.
	 *
	 * @param string $message Message.
	 * @param string $level   WC_Log_Levels level.
	 */
	private function log( $message, $level = 'error' ) {
		if ( 'error' === $level || 'yes' === $this->get_option( 'logging' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => self::ID ) );
		}
	}
}
