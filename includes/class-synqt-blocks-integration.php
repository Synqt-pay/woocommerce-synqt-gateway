<?php
/**
 * Registers Synqt with the Cart and Checkout blocks.
 *
 * @package SynqtGateway
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Synqt payment method type for the Checkout block.
 */
final class Synqt_Blocks_Integration extends AbstractPaymentMethodType {

	/**
	 * Must match the gateway ID.
	 *
	 * @var string
	 */
	protected $name = 'synqt';

	/**
	 * Load the gateway settings.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_synqt_settings', array() );
	}

	/**
	 * Whether the payment method is enabled.
	 *
	 * @return bool
	 */
	public function is_active() {
		return filter_var( $this->get_setting( 'enabled', false ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Script that registers the method on the client.
	 *
	 * @return array
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'synqt-checkout-block',
			plugins_url( 'assets/js/checkout.js', SYNQT_GATEWAY_FILE ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			SYNQT_GATEWAY_VERSION,
			true
		);
		return array( 'synqt-checkout-block' );
	}

	/**
	 * Data exposed to the script as getSetting( 'synqt_data' ).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$gateways = WC()->payment_gateways()->payment_gateways();

		return array(
			'title'       => $this->get_setting( 'title' ),
			'icon'        => isset( $gateways['synqt'] ) ? $gateways['synqt']->icon : '',
			'description' => $this->get_setting( 'description' ),
			'supports'    => $this->get_supported_features(),
		);
	}
}
