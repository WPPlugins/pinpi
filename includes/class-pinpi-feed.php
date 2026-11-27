<?php
/**
 * Product catalog feed for Pinterest Catalogs (RSS 2.0 + g: namespace).
 *
 * Built in small batches by WP-Cron into part files (WordPress Filesystem
 * API), so big catalogs never block a request and there is no job flood.
 * Pinterest downloads it from a secret URL that is checked on every request,
 * so a regenerated key revokes the old address immediately.
 */

defined( 'ABSPATH' ) || exit;

class Pinpi_Feed {

	const BATCH      = 200;
	const STATE      = 'pinpi_feed_state';
	const HOOK_DAILY = 'pinpi_feed_daily';
	const HOOK_BATCH = 'pinpi_feed_batch';
	const QUERY_VAR  = 'pinpi_feed';

	public static function init() {
		add_action( self::HOOK_DAILY, array( __CLASS__, 'start' ) );
		add_action( self::HOOK_BATCH, array( __CLASS__, 'batch' ) );
		add_action( 'init', array( __CLASS__, 'serve' ), 1 );
		add_action( 'update_option_' . Pinpi_Settings::OPTION, array( __CLASS__, 'on_settings_saved' ), 10, 2 );
		if ( Pinpi_Settings::is_on( 'feed_enabled' ) && ! wp_next_scheduled( self::HOOK_DAILY ) ) {
			wp_schedule_event( time() + 60, 'daily', self::HOOK_DAILY );
		}
	}

	public static function activate() {
		if ( ! wp_next_scheduled( self::HOOK_DAILY ) ) {
			wp_schedule_event( time() + 60, 'daily', self::HOOK_DAILY );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK_DAILY );
		wp_clear_scheduled_hook( self::HOOK_BATCH );
	}

	/** The WordPress Filesystem API (direct method: builds run in cron, without credentials). */
	private static function fs() {
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		return $wp_filesystem;
	}

	/** Base folder for the feed parts: uploads/pinpi. */
	public static function base_dir() {
		$up = wp_upload_dir();
		return trailingslashit( $up['basedir'] ) . 'pinpi';
	}

	private static function build_dir( $build ) {
		return self::base_dir() . '/build-' . preg_replace( '/[^a-z0-9]/', '', (string) $build );
	}

	public static function public_url() {
		return add_query_arg( self::QUERY_VAR, Pinpi_Settings::feed_key(), home_url( '/' ) );
	}

	public static function state() {
		$s = get_option( self::STATE, array() );
		return is_array( $s ) ? $s : array();
	}

	public static function status() {
		$s = self::state();
		if ( ! empty( $s['building'] ) ) {
			/* translators: %d: number of products written to the feed so far. */
			return sprintf( __( 'Building… %d products so far.', 'pinpi' ), (int) $s['count'] );
		}
		if ( ! empty( $s['built_at'] ) ) {
			/* translators: 1: date and time of the last build, 2: number of products in the feed. */
			return sprintf( __( 'Last built: %1$s · %2$d products.', 'pinpi' ), $s['built_at'], (int) $s['last_count'] );
		}
		return __( 'Not built yet. It builds automatically within a few minutes.', 'pinpi' );
	}

	public static function on_settings_saved( $old, $new ) {
		if ( 'yes' === ( $new['feed_enabled'] ?? 'no' ) && empty( self::state()['current'] ) ) {
			self::start();
		}
	}

	/**
	 * Serve the feed at ?pinpi_feed=SECRET. The key is checked on every request,
	 * and nothing is served when the feed is turned off.
	 */
	public static function serve() {
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public feed protected by its secret key.
			return;
		}
		$key = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		nocache_headers();
		if ( '' === $key || ! Pinpi_Settings::is_on( 'feed_enabled' ) || ! hash_equals( (string) Pinpi_Settings::get( 'feed_key' ), $key ) ) {
			status_header( 404 );
			exit;
		}
		$s = self::state();
		if ( empty( $s['current'] ) || empty( $s['parts'] ) ) {
			status_header( 503 );
			header( 'Retry-After: 600' );
			exit;
		}
		$dir = self::build_dir( $s['current'] );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		// The parts were written by this plugin with every value XML-escaped (see item()).
		echo self::header(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		for ( $i = 1; $i <= (int) $s['parts']; $i++ ) {
			$part = self::fs()->get_contents( $dir . '/part-' . $i . '.xml' );
			echo false === $part ? '' : $part; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo "</channel>\n</rss>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** Start a fresh build (or do nothing if one is running, unless forced). */
	public static function start( $force = false ) {
		if ( ! Pinpi_Settings::is_on( 'feed_enabled' ) ) {
			return;
		}
		$s = self::state();
		if ( ! $force && ! empty( $s['building'] ) && ( time() - (int) $s['started'] ) < HOUR_IN_SECONDS ) {
			return;
		}
		$fs   = self::fs();
		$base = self::base_dir();
		wp_mkdir_p( $base );
		if ( ! $fs->exists( $base . '/index.html' ) ) {
			$fs->put_contents( $base . '/index.html', '', FS_CHMOD_FILE ); // No directory listing.
		}
		if ( ! empty( $s['building'] ) && ! empty( $s['build'] ) ) {
			$fs->delete( self::build_dir( $s['build'] ), true ); // Abandoned build.
		}
		$build = strtolower( wp_generate_password( 12, false, false ) );
		wp_mkdir_p( self::build_dir( $build ) );
		$fs->put_contents( self::build_dir( $build ) . '/index.html', '', FS_CHMOD_FILE );
		update_option(
			self::STATE,
			array_merge( $s, array( 'building' => true, 'started' => time(), 'page' => 1, 'count' => 0, 'build' => $build ) ),
			false
		);
		wp_schedule_single_event( time(), self::HOOK_BATCH );
	}

	public static function batch() {
		$s = self::state();
		if ( empty( $s['building'] ) || empty( $s['build'] ) ) {
			return;
		}
		$ids = wc_get_products(
			array(
				'status'     => 'publish',
				'visibility' => 'catalog',
				'limit'      => self::BATCH,
				'page'       => (int) $s['page'],
				'orderby'    => 'ID',
				'order'      => 'ASC',
				'return'     => 'ids',
				'type'       => array( 'simple', 'variable', 'external' ),
			)
		);

		$xml = '';
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			if ( $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $vid ) {
					$v = wc_get_product( $vid );
					if ( $v && $v->get_status() === 'publish' ) {
						$xml .= self::item( $v, $product );
						$s['count']++;
					}
				}
			} else {
				$xml .= self::item( $product );
				$s['count']++;
			}
		}
		self::fs()->put_contents( self::build_dir( $s['build'] ) . '/part-' . (int) $s['page'] . '.xml', $xml, FS_CHMOD_FILE );

		if ( count( $ids ) === self::BATCH ) {
			$s['page']++;
			update_option( self::STATE, $s, false );
			wp_schedule_single_event( time() + 5, self::HOOK_BATCH );
			return;
		}

		// Done: switch to the new build and remove the previous one.
		if ( ! empty( $s['current'] ) && $s['current'] !== $s['build'] ) {
			self::fs()->delete( self::build_dir( $s['current'] ), true );
		}
		update_option(
			self::STATE,
			array(
				'building'   => false,
				'current'    => $s['build'],
				'parts'      => (int) $s['page'],
				'built_at'   => current_time( 'mysql' ),
				'last_count' => (int) $s['count'],
			),
			false
		);
	}

	private static function header() {
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n<channel>\n"
			. '<title>' . self::x( get_bloginfo( 'name' ) ) . "</title>\n"
			. '<link>' . self::x( home_url( '/' ) ) . "</link>\n"
			. "<description>Product catalog for Pinterest</description>\n";
	}

	private static function x( $text ) {
		return htmlspecialchars( (string) $text, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/** Attribute names (any language) that mean color / size. */
	const COLOR_NAMES = array( 'color', 'colour', 'colore', 'couleur', 'farbe', 'cor', 'kleur' );
	const SIZE_NAMES  = array( 'size', 'talla', 'taille', 'taglia', 'grosse', 'tamanho', 'maat', 'tamano' );

	/**
	 * Optional fields Pinterest uses to show and group products better:
	 * brand, gtin, color and size (from the variation or product attributes).
	 */
	private static function extra_fields( WC_Product $p, WC_Product $base ) {
		$out = array();

		// Brand: WooCommerce Brands (core since 9.6) or a "brand" attribute.
		$brands = taxonomy_exists( 'product_brand' ) ? get_the_terms( $base->get_id(), 'product_brand' ) : false;
		if ( $brands && ! is_wp_error( $brands ) ) {
			$out['brand'] = $brands[0]->name;
		} elseif ( $base->get_attribute( 'brand' ) ) {
			$out['brand'] = $base->get_attribute( 'brand' );
		}

		// GTIN / EAN / UPC / ISBN field (core since WooCommerce 9.2).
		if ( method_exists( $p, 'get_global_unique_id' ) && $p->get_global_unique_id() ) {
			$out['gtin'] = $p->get_global_unique_id();
		}

		foreach ( array( 'color' => self::COLOR_NAMES, 'size' => self::SIZE_NAMES ) as $field => $names ) {
			$value = self::attribute_value( $p, $base, $names );
			if ( '' !== $value ) {
				$out[ $field ] = $value;
			}
		}
		return $out;
	}

	/** Value of the first attribute whose label matches one of $names (accent and case insensitive). */
	private static function attribute_value( WC_Product $p, WC_Product $base, array $names ) {
		$sources = $p->get_id() !== $base->get_id() ? array( $p, $base ) : array( $p );
		foreach ( $sources as $product ) {
			foreach ( array_keys( $product->get_attributes() ) as $key ) {
				$label = strtolower( remove_accents( wc_attribute_label( $key, $product ) ) );
				$label = str_replace( 'ß', 'ss', $label );
				if ( in_array( $label, $names, true ) ) {
					$value = $product->get_attribute( $key );
					if ( '' !== $value ) {
						return wp_strip_all_tags( $value );
					}
				}
			}
		}
		return '';
	}

	/** One <item>. $parent is set for variations. */
	private static function item( WC_Product $p, WC_Product $parent = null ) {
		$base  = $parent ? $parent : $p;
		$price = $p->get_regular_price() !== '' ? $p->get_regular_price() : $p->get_price();
		if ( '' === $price || null === $price ) {
			return ''; // Pinterest rejects items without a price.
		}
		$cur   = get_woocommerce_currency();
		$desc  = $p->get_description() ? $p->get_description() : $base->get_description();
		$desc  = $desc ? $desc : $base->get_short_description();
		$desc  = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( $desc ) ) ) );
		$desc  = $desc ? mb_substr( $desc, 0, 9900 ) : $base->get_name();
		$image = wp_get_attachment_image_url( $p->get_image_id() ? $p->get_image_id() : $base->get_image_id(), 'full' );
		if ( ! $image ) {
			return ''; // An image is required.
		}
		$id    = $p->get_sku() ? $p->get_sku() : (string) $p->get_id();
		$stock = $p->is_in_stock() ? ( 'onbackorder' === $p->get_stock_status() ? 'preorder' : 'in stock' ) : 'out of stock';
		$title = $p->get_name();

		$out  = "<item>\n";
		$out .= '<g:id>' . self::x( $id ) . "</g:id>\n";
		$out .= '<title>' . self::x( mb_substr( wp_strip_all_tags( $title ), 0, 500 ) ) . "</title>\n";
		$out .= '<description>' . self::x( $desc ) . "</description>\n";
		$out .= '<link>' . self::x( $p->get_permalink() ) . "</link>\n";
		$out .= '<g:image_link>' . self::x( $image ) . "</g:image_link>\n";
		foreach ( array_slice( $base->get_gallery_image_ids(), 0, 10 ) as $gid ) {
			$g = wp_get_attachment_image_url( $gid, 'full' );
			if ( $g ) {
				$out .= '<g:additional_image_link>' . self::x( $g ) . "</g:additional_image_link>\n";
			}
		}
		$out .= '<g:price>' . self::x( wc_format_decimal( $price, 2 ) . ' ' . $cur ) . "</g:price>\n";
		if ( $p->is_on_sale() && $p->get_sale_price() !== '' ) {
			$out .= '<g:sale_price>' . self::x( wc_format_decimal( $p->get_sale_price(), 2 ) . ' ' . $cur ) . "</g:sale_price>\n";
		}
		$out .= '<g:availability>' . $stock . "</g:availability>\n";
		$out .= "<g:condition>new</g:condition>\n";
		foreach ( self::extra_fields( $p, $base ) as $tag => $value ) {
			$out .= '<g:' . $tag . '>' . self::x( $value ) . '</g:' . $tag . ">\n";
		}
		if ( $parent ) {
			$out .= '<g:item_group_id>' . self::x( $parent->get_sku() ? $parent->get_sku() : (string) $parent->get_id() ) . "</g:item_group_id>\n";
		}
		$terms = get_the_terms( $base->get_id(), 'product_cat' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			$out .= '<g:product_type>' . self::x( implode( ' > ', wp_list_pluck( array_slice( $terms, 0, 3 ), 'name' ) ) ) . "</g:product_type>\n";
		}
		$out .= "</item>\n";
		return $out;
	}
}
