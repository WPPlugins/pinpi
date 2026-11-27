<?php
/**
 * Builds the shopping events once, in a neutral shape, so the browser tag and
 * the Conversions API always describe the same thing with the same event_id
 * (that shared id is what lets Pinterest deduplicate them).
 */

defined( 'ABSPATH' ) || exit;

class Pinpi_Events {

	/** Tag event name => Conversions API event name. */
	const NAMES = array(
		'pagevisit'    => 'page_visit',
		'viewcategory' => 'view_category',
		'addtocart'    => 'add_to_cart',
		'checkout'     => 'checkout',
		'search'       => 'search',
	);

	public static function new_id() {
		return wp_generate_uuid4();
	}

	/** Consent gate shared by tag and server events. */
	public static function allowed() {
		if ( ! Pinpi_Settings::is_on( 'require_consent' ) ) {
			return true;
		}
		if ( function_exists( 'wp_has_consent' ) ) {
			return (bool) wp_has_consent( 'marketing' );
		}
		return false; // Consent required but no consent tool: stay silent.
	}

	/** Product line in Pinterest's line_items shape. */
	public static function line_item( WC_Product $product, $qty = 1, $price = null ) {
		$id = $product->get_sku() ? $product->get_sku() : (string) $product->get_id();
		return array(
			'product_id'       => $id,
			'product_name'     => wp_strip_all_tags( $product->get_name() ),
			'product_price'    => (float) wc_format_decimal( null === $price ? wc_get_price_to_display( $product ) : $price, 2 ),
			'product_quantity' => (int) $qty,
			'product_category' => self::first_category( $product ),
		);
	}

	private static function first_category( WC_Product $product ) {
		$pid   = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$terms = get_the_terms( $pid, 'product_cat' );
		return ( $terms && ! is_wp_error( $terms ) ) ? $terms[0]->name : '';
	}

	/**
	 * Event in neutral shape:
	 * name (tag name), id, value, currency, items[], order_id, email, source_url.
	 */
	public static function make( $name, array $data = array() ) {
		return array_merge(
			array(
				'name'       => $name,
				'id'         => self::new_id(),
				'time'       => time(),
				'currency'   => get_woocommerce_currency(),
				'value'      => null,
				'items'      => array(),
				'order_id'   => null,
				'search'     => '',
				'email'      => self::current_email(),
				'source_url' => self::current_url(),
				'ip'         => WC_Geolocation::get_ip_address(),
				'ua'         => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
				'external'   => self::external_id(),
			),
			$data
		);
	}

	public static function current_email() {
		if ( ! Pinpi_Settings::is_on( 'enhanced_match' ) ) {
			return '';
		}
		$user = wp_get_current_user();
		return ( $user && $user->exists() ) ? $user->user_email : '';
	}

	private static function current_url() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : wp_parse_url( home_url(), PHP_URL_HOST );
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		// Never send the order key (it gives access to the order page) to a third party.
		return remove_query_arg( 'key', ( is_ssl() ? 'https://' : 'http://' ) . $host . $uri );
	}

	/** Stable per-browser id (the WooCommerce session customer id), hashed. */
	private static function external_id() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			$cid = WC()->session->get_customer_id();
			if ( $cid ) {
				return hash( 'sha256', (string) $cid );
			}
		}
		return '';
	}

	/** Normalised sha256, as Pinterest requires for emails. */
	public static function hash_email( $email ) {
		$email = strtolower( trim( (string) $email ) );
		return '' === $email ? '' : hash( 'sha256', $email );
	}
}
