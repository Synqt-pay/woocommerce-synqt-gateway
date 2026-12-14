<?php
/**
 * Plugin Name:       SYNQT Payments for WooCommerce
 * Plugin URI:        https://github.com/Synqt-pay/woocommerce-synqt-gateway
 * Description:       Accept payments through the SYNQT hosted payment page.
 * Version:           0.1.0
 * Author:            SYNQT
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       synqt-gateway
 *
 * @package SynqtGateway
 */

defined( 'ABSPATH' ) || exit;

const SYNQT_GATEWAY_VERSION = '0.1.0';
const SYNQT_GATEWAY_FILE    = __FILE__;

// Declare compatibility with HPOS order storage and the Cart/Checkout blocks.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}

		require_once __DIR__ . '/includes/class-wc-gateway-synqt.php';

		add_filter(
			'woocommerce_payment_gateways',
			function ( $gateways ) {
				$gateways[] = 'WC_Gateway_Synqt';
				return $gateways;
			}
		);
	}
);

add_action(
	'woocommerce_blocks_payment_method_type_registration',
	function ( $registry ) {
		require_once __DIR__ . '/includes/class-synqt-blocks-integration.php';
		$registry->register( new Synqt_Blocks_Integration() );
	}
);
