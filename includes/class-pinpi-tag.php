<?php
/**
 * Browser tag (pintrk) + the matching server events.
 *
 * - Page-level events (page visit, category, search) are browser-only and get
 *   their event_id in the browser, so full-page caches can't make every
 *   visitor share the same id.
 * - Add to cart and checkout are sent by the browser AND the server with the
 *   same event_id, so Pinterest deduplicates them.
 * - The checkout is sent from the server as soon as the order is paid, even
 *   if the customer never comes back to the thank-you page (PayPal & co.).
 */

defined( 'ABSPATH' ) || exit;

class Pinpi_Tag {

	const SESSION_KEY = 'pinpi_pending';
	const META_SENT   = '_pinpi_checkout_sent';  // event_id, set when the server event is queued.
	const META_TAG    = '_pinpi_checkout_tag';   // set once the browser tag fired on the thank-you page.

	/** Tag events to print on this page. */
	private static $page_events = array();

	/** Order shown on the thank-you page, for enhanced match in the tag. */
	private static $thankyou_order = null;

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'page_events' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'print_head' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'save_button_attributes' ), 10, 2 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add_to_cart' ), 10, 6 );
		add_filter( 'woocommerce_add_to_cart_fragments', array( __CLASS__, 'cart_fragment' ) );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'on_thankyou' ), 20 );
		// Server-side checkout as soon as the order is paid.
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_order_paid' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_order_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_order_paid' ) );
	}

	private static function active() {
		return Pinpi_Settings::get( 'tag_id' ) && Pinpi_Events::allowed();
	}

	/** Domain verification meta tag, and the no-JavaScript fallback image of the tag. */
	public static function print_head() {
		if ( is_admin() ) {
			return;
		}
		$code = Pinpi_Settings::get( 'domain_verify' );
		if ( $code ) {
			printf( '<meta name="p:domain_verify" content="%s"/>' . "\n", esc_attr( $code ) );
		}
		if ( self::active() ) {
			printf( '<noscript><img height="1" width="1" style="display:none;" alt="" src="%s"></noscript>' . "\n", esc_url( 'https://ct.pinterest.com/v3/?event=init&tid=' . rawurlencode( (string) Pinpi_Settings::get( 'tag_id' ) ) . '&noscript=1' ) );
		}
	}

	/** Pinterest's Save button reads these data attributes from its own script tag. */
	public static function save_button_attributes( $tag, $handle ) {
		if ( 'pinpi-save-button' === $handle ) {
			$tag = str_replace( ' src=', ' data-pin-hover="true" data-pin-tall="true" src=', $tag );
		}
		return $tag;
	}

	public static function page_events() {
		if ( is_admin() || wp_doing_ajax() || ! self::active() ) {
			return;
		}
		// Add-to-cart events left in the session by a non-AJAX add (form post + redirect).
		if ( function_exists( 'WC' ) && WC()->session ) {
			$pending = WC()->session->get( self::SESSION_KEY );
			if ( $pending ) {
				self::$page_events = array_merge( self::$page_events, $pending ); // Server side was already sent.
				WC()->session->set( self::SESSION_KEY, null );
			}
		}

		if ( is_order_received_page() ) {
			// Works for both the classic and the block checkout: the block
			// order confirmation page doesn't run the woocommerce_thankyou hook.
			$order_id = absint( get_query_var( 'order-received' ) );
			$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check against the order key.
			$order    = $order_id ? wc_get_order( $order_id ) : null;
			if ( $order && $key && hash_equals( $order->get_order_key(), $key ) ) {
				self::on_thankyou( $order_id );
			}
			return;
		}
		// Page-level events: browser only, id created in the browser (cache safe).
		if ( is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				self::$page_events[] = self::browser_event( 'pagevisit', array( 'items' => array( Pinpi_Events::line_item( $product ) ) ) );
				return;
			}
		}
		if ( is_product_category() ) {
			self::$page_events[] = self::browser_event( 'viewcategory' );
			return;
		}
		if ( is_search() ) {
			self::$page_events[] = self::browser_event( 'search', array( 'search' => get_search_query() ) );
			return;
		}
		self::$page_events[] = self::browser_event( 'pagevisit' );
	}

	private static function browser_event( $name, array $data = array() ) {
		$event       = Pinpi_Events::make( $name, $data );
		$event['id'] = null; // Filled in by the browser.
		return $event;
	}

	public static function on_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
		if ( ! self::active() ) {
			return;
		}
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product ) {
			return;
		}
		$item  = Pinpi_Events::line_item( $product, $quantity );
		$event = Pinpi_Events::make(
			'addtocart',
			array(
				'items' => array( $item ),
				'value' => $item['product_price'] * (int) $quantity,
			)
		);
		Pinpi_Capi::queue( $event );
		// The tag part is printed on the next page (form post) or via the AJAX fragment.
		if ( WC()->session ) {
			$pending   = (array) WC()->session->get( self::SESSION_KEY );
			$pending[] = $event;
			WC()->session->set( self::SESSION_KEY, array_filter( $pending ) );
		}
	}

	/** AJAX add to cart: hand the pending tag events to the page through the cart fragments. */
	public static function cart_fragment( $fragments ) {
		if ( function_exists( 'WC' ) && WC()->session ) {
			$pending = WC()->session->get( self::SESSION_KEY );
			if ( $pending ) {
				$calls = array_map( array( __CLASS__, 'tag_call' ), $pending );
				$fragments['div.pinpi-ajax'] = '<div class="pinpi-ajax" data-events="' . esc_attr( wp_json_encode( $calls ) ) . '"></div>';
				WC()->session->set( self::SESSION_KEY, null );
			}
		}
		return $fragments;
	}

	/** The checkout event of an order (same data for browser and server). */
	private static function checkout_event( WC_Order $order, $event_id = null ) {
		$items = array();
		foreach ( $order->get_items() as $line ) {
			$product = $line->get_product();
			if ( $product ) {
				$qty     = max( 1, (int) $line->get_quantity() );
				$items[] = Pinpi_Events::line_item( $product, $qty, (float) $order->get_line_total( $line, true ) / $qty );
			}
		}
		$created = $order->get_date_created();
		$event   = Pinpi_Events::make(
			'checkout',
			array(
				'items'      => $items,
				'value'      => (float) $order->get_total(),
				'currency'   => $order->get_currency(),
				'order_id'   => $order->get_order_number(),
				'email'      => Pinpi_Settings::is_on( 'enhanced_match' ) ? $order->get_billing_email() : '',
				'ip'         => $order->get_customer_ip_address() ? $order->get_customer_ip_address() : WC_Geolocation::get_ip_address(),
				'ua'         => $order->get_customer_user_agent() ? $order->get_customer_user_agent() : '',
				'source_url' => remove_query_arg( 'key', $order->get_checkout_order_received_url() ),
				'time'       => $created ? min( time(), $created->getTimestamp() ) : time(),
			)
		);
		if ( $event_id ) {
			$event['id'] = $event_id;
		}
		return $event;
	}

	/** Server side: the order is paid. Runs once per order. */
	public static function on_order_paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! Pinpi_Settings::get( 'tag_id' ) || $order->get_meta( self::META_SENT ) ) {
			return;
		}
		if ( Pinpi_Settings::is_on( 'require_consent' ) ) {
			return; // No consent signal on the server for this order: stay silent.
		}
		$event = self::checkout_event( $order );
		Pinpi_Capi::queue_server( $event );
		$order->update_meta_data( self::META_SENT, $event['id'] );
		$order->save();
	}

	/** Thank-you page: fire the browser tag once, with the same event_id as the server event. */
	public static function on_thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::active() || $order->get_meta( self::META_TAG ) ) {
			return;
		}
		self::$thankyou_order = $order;
		$sent_id              = $order->get_meta( self::META_SENT );
		$event                = self::checkout_event( $order, $sent_id ? $sent_id : null );
		if ( ! $sent_id ) {
			// Not paid yet (e.g. bank transfer, cash on delivery) or paid before
			// Pinpi was active: send it now from the server as well.
			Pinpi_Capi::queue( $event );
			$order->update_meta_data( self::META_SENT, $event['id'] );
		}
		self::$page_events[] = $event;
		$order->update_meta_data( self::META_TAG, 1 );
		$order->save();
	}

	/** Neutral event -> arguments for pintrk('track', name, data). */
	public static function tag_call( array $e ) {
		$data = array(
			'event_id' => $e['id'],
			'currency' => $e['currency'],
		);
		if ( null !== $e['value'] ) {
			$data['value'] = (float) $e['value'];
		}
		if ( $e['items'] ) {
			$data['line_items']     = $e['items'];
			$data['order_quantity'] = array_sum( array_column( $e['items'], 'product_quantity' ) );
		}
		if ( $e['order_id'] ) {
			$data['order_id'] = (string) $e['order_id'];
		}
		if ( ! empty( $e['search'] ) ) {
			$data['search_query'] = (string) $e['search'];
		}
		return array( $e['name'], $data );
	}

	/**
	 * Enqueue the tag (head) and the page events (footer) as inline scripts,
	 * and the optional Save button script. Nothing is printed directly.
	 */
	public static function enqueue() {
		if ( is_admin() ) {
			return;
		}
		// Pinterest "Save" button on product images: optional, and only with marketing consent.
		if ( Pinpi_Settings::is_on( 'save_button' ) && Pinpi_Events::allowed() && ( is_product() || is_shop() || is_product_taxonomy() ) ) {
			wp_enqueue_script( 'pinpi-save-button', 'https://assets.pinterest.com/js/pinit.js', array(), null, array( 'in_footer' => true, 'strategy' => 'defer' ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Pinterest's own script, versioned by Pinterest.
		}
		if ( ! self::active() ) {
			return;
		}
		$load = array();
		$mail = Pinpi_Events::current_email();
		if ( ! $mail && self::$thankyou_order && Pinpi_Settings::is_on( 'enhanced_match' ) ) {
			$mail = self::$thankyou_order->get_billing_email(); // Guest checkout.
		}
		if ( $mail ) {
			$load['em'] = Pinpi_Events::hash_email( $mail );
		}

		// Pinterest's base tag code (it loads https://s.pinimg.com/ct/core.js asynchronously).
		wp_register_script( 'pinpi-tag', false, array(), PINPI_VERSION, false );
		wp_enqueue_script( 'pinpi-tag' );
		wp_add_inline_script(
			'pinpi-tag',
			'!function(e){if(!window.pintrk){window.pintrk=function(){window.pintrk.queue.push(Array.prototype.slice.call(arguments))};var n=window.pintrk;n.queue=[],n.version="3.0";var t=document.createElement("script");t.async=!0,t.src=e;var r=document.getElementsByTagName("script")[0];r.parentNode.insertBefore(t,r)}}("https://s.pinimg.com/ct/core.js");'
			. 'pintrk("load",' . wp_json_encode( (string) Pinpi_Settings::get( 'tag_id' ) ) . ( $load ? ',' . wp_json_encode( $load ) : '' ) . ');pintrk("page");'
		);

		// Events of this page, plus the AJAX add-to-cart listener.
		$calls = array_map( array( __CLASS__, 'tag_call' ), self::$page_events );
		wp_register_script( 'pinpi-events', false, array( 'pinpi-tag' ), PINPI_VERSION, true );
		wp_enqueue_script( 'pinpi-events' );
		wp_add_inline_script(
			'pinpi-events',
			'(function(){'
			. 'function uid(){return(window.crypto&&crypto.randomUUID)?crypto.randomUUID():"pp-"+Date.now().toString(36)+Math.random().toString(36).slice(2);}'
			. 'function fire(calls){(calls||[]).forEach(function(c){if(!c[1].event_id){c[1].event_id=uid();}window.pintrk&&pintrk("track",c[0],c[1]);});}'
			. 'fire(' . wp_json_encode( $calls ) . ');'
			. 'if(window.jQuery){jQuery(document.body).on("added_to_cart",function(e,fragments){var html=fragments&&fragments["div.pinpi-ajax"];if(!html)return;var box=document.createElement("div");box.innerHTML=html;try{fire(JSON.parse(box.firstChild.getAttribute("data-events")));}catch(err){}});}'
			. '})();'
		);
	}
}
