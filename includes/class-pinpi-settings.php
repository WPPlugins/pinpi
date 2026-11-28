<?php
/**
 * Settings page: a status summary on top, then three numbered steps written
 * for store owners (not developers), with buttons that open the right
 * Pinterest page, a "send test event" check and a copy button for the feed.
 *
 * Setup needs no Pinterest app approval: the merchant pastes their Tag ID,
 * ad account ID and a conversion access token from Pinterest Ads Manager.
 */

defined( 'ABSPATH' ) || exit;

class Pinpi_Settings {

	const OPTION = 'pinpi_settings';
	const NOTICE = 'pinpi_admin_notice';

	private static $defaults = array(
		'tag_id'          => '',
		'ad_account_id'   => '',
		'conv_token'      => '',
		'capi_enabled'    => 'yes',
		'test_mode'       => 'no',
		'enhanced_match'  => 'yes',
		'require_consent' => 'no',
		'feed_enabled'    => 'yes',
		'feed_key'        => '',
		'domain_verify'   => '',
		'save_button'     => 'no',
	);

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_pinpi_test_event', array( __CLASS__, 'handle_test_event' ) );
		add_action( 'admin_post_pinpi_rebuild_feed', array( __CLASS__, 'handle_rebuild_feed' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PINPI_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
	}

	/** Suggested text for the site's privacy policy (Settings > Privacy). */
	public static function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Pinpi',
			wp_kses_post(
				'<p>' . __( 'This store uses the Pinterest tag and the Pinterest Conversions API to measure visits and purchases that come from Pinterest. When you visit the store, view products, add them to your cart or buy, Pinterest receives information about these actions: the products, their price and quantity, the order value and number, the page address, your IP address and browser user agent, and, if available, your email address as a one-way SHA-256 hash. The Pinterest privacy policy is available at https://policy.pinterest.com/privacy-policy.', 'pinpi' ) . '</p>'
			)
		);
	}

	/** All settings, merged with defaults. */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::$defaults );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function is_on( $key ) {
		return 'yes' === self::get( $key );
	}

	/** Secret part of the public feed URL, created on first use. */
	public static function feed_key() {
		$key = self::get( 'feed_key' );
		if ( '' === $key ) {
			$all             = self::all();
			$key             = wp_generate_password( 20, false, false );
			$all['feed_key'] = $key;
			update_option( self::OPTION, $all );
		}
		return $key;
	}

	public static function page_url() {
		return admin_url( 'admin.php?page=pinpi' );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'pinpi' ) . '</a>' );
		return $links;
	}

	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Pinpi', 'pinpi' ),
			__( 'Pinpi', 'pinpi' ),
			'manage_woocommerce',
			'pinpi',
			array( __CLASS__, 'render' )
		);
	}

	public static function register() {
		register_setting(
			'pinpi',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	public static function sanitize( $input ) {
		$old = self::all();
		$out = $old;
		$out['tag_id']        = preg_replace( '/[^0-9]/', '', (string) ( $input['tag_id'] ?? '' ) );
		$out['ad_account_id'] = preg_replace( '/[^0-9]/', '', (string) ( $input['ad_account_id'] ?? '' ) );
		// Keep the stored token when the field is left blank (we never echo it back).
		$token = trim( (string) ( $input['conv_token'] ?? '' ) );
		if ( '' !== $token ) {
			$out['conv_token'] = sanitize_text_field( $token );
		}
		// Accept the code alone or the whole <meta name="p:domain_verify" content="..."> tag.
		$verify = (string) ( $input['domain_verify'] ?? '' );
		if ( preg_match( '/content\s*=\s*["\']([^"\']+)["\']/i', $verify, $m ) ) {
			$verify = $m[1];
		}
		$out['domain_verify'] = preg_replace( '/[^A-Za-z0-9_-]/', '', $verify );
		foreach ( array( 'capi_enabled', 'test_mode', 'enhanced_match', 'require_consent', 'feed_enabled', 'save_button' ) as $flag ) {
			$out[ $flag ] = ! empty( $input[ $flag ] ) ? 'yes' : 'no';
		}
		if ( ! empty( $input['regen_feed_key'] ) ) {
			$out['feed_key'] = wp_generate_password( 20, false, false );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Buttons (admin-post handlers)                                       */
	/* ------------------------------------------------------------------ */

	private static function notice( $ok, $message ) {
		set_transient( self::NOTICE . '_' . get_current_user_id(), array( 'ok' => $ok, 'message' => $message ), 60 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function handle_test_event() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pinpi' ) );
		}
		check_admin_referer( 'pinpi_test_event' );
		if ( ! self::get( 'ad_account_id' ) || ! self::get( 'conv_token' ) ) {
			self::notice( false, __( 'Add your ad account ID and access token first, then save.', 'pinpi' ) );
		}
		$result = Pinpi_Capi::send_test();
		self::notice(
			$result['ok'],
			$result['ok']
				? __( 'Pinterest received the test event. Your server connection works.', 'pinpi' )
				/* translators: %s: error message returned by Pinterest. */
				: sprintf( __( 'Pinterest rejected the test event: %s. Check the ad account ID and the access token.', 'pinpi' ), $result['message'] )
		);
	}

	public static function handle_rebuild_feed() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pinpi' ) );
		}
		check_admin_referer( 'pinpi_rebuild_feed' );
		Pinpi_Feed::start( true );
		self::notice( true, __( 'Rebuilding your catalog. It takes a few seconds per 200 products.', 'pinpi' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                                */
	/* ------------------------------------------------------------------ */

	public static function assets( $hook ) {
		if ( 'woocommerce_page_pinpi' !== $hook ) {
			return;
		}
		wp_register_style( 'pinpi-admin', false, array(), PINPI_VERSION );
		wp_enqueue_style( 'pinpi-admin' );
		wp_add_inline_style(
			'pinpi-admin',
			'.pp-wrap{max-width:900px}
			.pp-head{display:flex;align-items:center;gap:14px;margin:18px 0 6px}
			.pp-head img{width:48px;height:48px;border-radius:12px}
			.pp-head h1{margin:0;padding:0}
			.pp-sub{color:#50575e;margin:0 0 18px;font-size:14px}
			.pp-status{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin:0 0 24px}
			.pp-pill{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:14px 16px}
			.pp-pill b{display:block;font-size:14px;margin-bottom:4px}
			.pp-pill span{color:#50575e;font-size:13px}
			.pp-ok{border-left:5px solid #00a32a}.pp-warn{border-left:5px solid #dba617}.pp-off{border-left:5px solid #c3c4c7}
			.pp-card{background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:6px 22px 18px;margin:0 0 18px}
			.pp-card h2{display:flex;align-items:center;gap:10px;font-size:17px}
			.pp-num{display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;border-radius:50%;background:#E8473F;color:#fff;font-size:14px}
			.pp-why{color:#50575e;margin:-4px 0 6px;font-size:13px}
			.pp-link{margin-left:6px}
			.pp-feed{display:flex;gap:8px;align-items:center}
			.pp-feed input{flex:1;font-family:monospace}
			.pp-review{display:flex;gap:16px;align-items:center;background:#fff;border:1px solid #dcdcde;border-left:5px solid #E8473F;border-radius:10px;padding:14px 18px;margin:0 0 22px}
			.pp-review .pp-stars{font-size:26px;color:#dba617;letter-spacing:2px;white-space:nowrap}
			.pp-review p{margin:2px 0}
			.pp-review .pp-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}
			@media (max-width:782px){.pp-status{grid-template-columns:1fr}}'
		);
		wp_register_script( 'pinpi-admin', false, array(), PINPI_VERSION, true );
		wp_enqueue_script( 'pinpi-admin' );
		wp_add_inline_script(
			'pinpi-admin',
			'document.addEventListener("click",function(e){var b=e.target.closest(".pp-copy");if(!b)return;e.preventDefault();var i=document.getElementById(b.dataset.target);i.select();(navigator.clipboard?navigator.clipboard.writeText(i.value):Promise.resolve(document.execCommand("copy"))).then(function(){var t=b.textContent;b.textContent=b.dataset.done;setTimeout(function(){b.textContent=t},1500)});});'
		);
	}

	/** One status box: [class, title, detail]. */
	private static function status_boxes() {
		$s    = self::all();
		$last = Pinpi_Capi::last_result();
		$feed = Pinpi_Feed::state();

		$tag = $s['tag_id']
			? array( 'pp-ok', __( '✅ Tag active', 'pinpi' ), __( 'Pinterest sees visits and sales in your store.', 'pinpi' ) )
			: array( 'pp-warn', __( '⚠️ Tag not set up', 'pinpi' ), __( 'Add your Tag ID in step 1.', 'pinpi' ) );

		if ( ! Pinpi_Capi::enabled() ) {
			$capi = array( 'pp-off', __( '⭕ Server events off', 'pinpi' ), __( 'Optional. Recovers sales hidden by ad blockers (step 2).', 'pinpi' ) );
		} elseif ( $last && ! $last['ok'] ) {
			$capi = array( 'pp-warn', __( '⚠️ Server events failing', 'pinpi' ), $last['message'] );
		} elseif ( 'yes' === $s['test_mode'] ) {
			$capi = array( 'pp-warn', __( '🧪 Server events in test mode', 'pinpi' ), __( 'Turn test mode off when you are ready.', 'pinpi' ) );
		} else {
			$capi = array( 'pp-ok', __( '✅ Server events on', 'pinpi' ), $last ? $last['message'] : __( 'Waiting for the first event.', 'pinpi' ) );
		}

		if ( 'yes' !== $s['feed_enabled'] ) {
			$cat = array( 'pp-off', __( '⭕ Catalog off', 'pinpi' ), __( 'Turn it on to show your products on Pinterest (step 3).', 'pinpi' ) );
		} elseif ( ! empty( $feed['building'] ) ) {
			$cat = array( 'pp-warn', __( '⏳ Catalog building', 'pinpi' ), Pinpi_Feed::status() );
		} elseif ( ! empty( $feed['built_at'] ) ) {
			/* translators: %d: number of products in the catalog feed. */
			$cat = array( 'pp-ok', __( '✅ Catalog ready', 'pinpi' ), sprintf( _n( '%d product. Add the feed URL in Pinterest once.', '%d products. Add the feed URL in Pinterest once.', (int) $feed['last_count'], 'pinpi' ), (int) $feed['last_count'] ) );
		} else {
			$cat = array( 'pp-warn', __( '⏳ Catalog not built yet', 'pinpi' ), __( 'It builds automatically in a few minutes.', 'pinpi' ) );
		}
		if ( 'yes' === $s['feed_enabled'] && ! $s['domain_verify'] && 'pp-ok' === $cat[0] ) {
			$cat = array( 'pp-warn', __( '⚠️ Verify your website', 'pinpi' ), __( 'Pinterest needs it before it can use your catalog (step 3).', 'pinpi' ) );
		}
		return array( $tag, $capi, $cat );
	}

	/** Pinterest page links (Pinterest may move things around; these are the stable entry points). */
	private static function pinterest_link( $where ) {
		$ad = self::get( 'ad_account_id' );
		switch ( $where ) {
			case 'conversions':
				return $ad ? 'https://ads.pinterest.com/advertiser/' . rawurlencode( $ad ) . '/conversions/' : 'https://ads.pinterest.com/';
			case 'catalogs':
				return 'https://www.pinterest.com/business/catalogs/';
			default:
				return 'https://ads.pinterest.com/';
		}
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$s      = self::all();
		$name   = self::OPTION;
		$feed   = Pinpi_Feed::public_url();
		$notice = get_transient( self::NOTICE . '_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( self::NOTICE . '_' . get_current_user_id() );
		}
		$check = static function ( $key, $label ) use ( $s, $name ) {
			printf(
				'<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label>',
				esc_attr( $name ),
				esc_attr( $key ),
				checked( 'yes', $s[ $key ], false ),
				esc_html( $label )
			);
		};
		$open = static function ( $url, $label ) {
			printf( '<a class="button button-small pp-link" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s ↗</a>', esc_url( $url ), esc_html( $label ) );
		};
		?>
		<div class="wrap pp-wrap">
			<div class="pp-head">
				<img src="<?php echo esc_url( PINPI_URL . 'assets/icon.svg' ); ?>" alt="">
				<h1><?php esc_html_e( 'Pinpi', 'pinpi' ); ?></h1>
			</div>
			<hr class="wp-header-end">
			<p class="pp-sub"><?php esc_html_e( 'Sell on Pinterest from your store. Three steps, about 10 minutes. You need a free Pinterest business account.', 'pinpi' ); ?></p>

			<?php if ( $notice ) : ?>
				<div class="notice <?php echo $notice['ok'] ? 'notice-success' : 'notice-error'; ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>

			<div class="pp-status">
				<?php foreach ( self::status_boxes() as $box ) : ?>
					<div class="pp-pill <?php echo esc_attr( $box[0] ); ?>"><b><?php echo esc_html( $box[1] ); ?></b><span><?php echo esc_html( $box[2] ); ?></span></div>
				<?php endforeach; ?>
			</div>

			<?php Pinpi_Review::render_card(); ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'pinpi' ); ?>

				<div class="pp-card">
					<h2><span class="pp-num">1</span><?php esc_html_e( 'Connect the Pinterest tag', 'pinpi' ); ?></h2>
					<p class="pp-why"><?php esc_html_e( 'Lets Pinterest see which visits and sales come from your Pins and ads.', 'pinpi' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="pp-tag"><?php esc_html_e( 'Tag ID', 'pinpi' ); ?></label></th>
							<td><input id="pp-tag" class="regular-text" name="<?php echo esc_attr( $name ); ?>[tag_id]" value="<?php echo esc_attr( $s['tag_id'] ); ?>" placeholder="2612345678901">
							<?php $open( self::pinterest_link( 'conversions' ), __( 'Find it in Pinterest', 'pinpi' ) ); ?>
							<p class="description"><?php esc_html_e( 'In Pinterest Ads: Conversions → Tag manager. It is a long number starting with 26.', 'pinpi' ); ?></p></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Better sale matching', 'pinpi' ); ?></th>
							<td><?php $check( 'enhanced_match', __( 'Recommended. Helps Pinterest match sales to your Pins (the customer email is sent as a one-way SHA-256 hash, never in plain text).', 'pinpi' ) ); ?></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Cookie consent', 'pinpi' ); ?></th>
							<td><?php $check( 'require_consent', __( 'Only track visitors who accepted marketing cookies (works with cookie plugins that support the WP Consent API).', 'pinpi' ) ); ?></td>
						</tr>
					</table>
				</div>

				<div class="pp-card">
					<h2><span class="pp-num">2</span><?php esc_html_e( 'Send sales from your server (recommended)', 'pinpi' ); ?></h2>
					<p class="pp-why"><?php esc_html_e( 'Ad blockers hide part of your sales from Pinterest. This sends them from your server too, and Pinterest counts each sale only once.', 'pinpi' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th><?php esc_html_e( 'Turn on', 'pinpi' ); ?></th>
							<td><?php $check( 'capi_enabled', __( 'Send events from my server (Pinterest Conversions API).', 'pinpi' ) ); ?></td>
						</tr>
						<tr>
							<th><label for="pp-ad"><?php esc_html_e( 'Ad account ID', 'pinpi' ); ?></label></th>
							<td><input id="pp-ad" class="regular-text" name="<?php echo esc_attr( $name ); ?>[ad_account_id]" value="<?php echo esc_attr( $s['ad_account_id'] ); ?>" placeholder="549755885175">
							<?php $open( 'https://ads.pinterest.com/', __( 'Open Pinterest Ads', 'pinpi' ) ); ?>
							<p class="description"><?php esc_html_e( 'It is the number in the address bar when you open Pinterest Ads: ads.pinterest.com/advertiser/NUMBER/', 'pinpi' ); ?></p></td>
						</tr>
						<tr>
							<th><label for="pp-token"><?php esc_html_e( 'Access token', 'pinpi' ); ?></label></th>
							<td><input id="pp-token" type="password" autocomplete="off" class="regular-text" name="<?php echo esc_attr( $name ); ?>[conv_token]" value="" placeholder="<?php echo $s['conv_token'] ? esc_attr__( 'Saved (leave empty to keep it)', 'pinpi' ) : ''; ?>">
							<?php $open( self::pinterest_link( 'conversions' ), __( 'Create a token', 'pinpi' ) ); ?>
							<p class="description"><?php esc_html_e( 'In Pinterest Ads: Conversions → Conversions API → Generate token. Treat it like a password.', 'pinpi' ); ?></p></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Test mode', 'pinpi' ); ?></th>
							<td><?php $check( 'test_mode', __( 'Pinterest checks the events but does not count them. Turn it off when everything works.', 'pinpi' ) ); ?></td>
						</tr>
					</table>
				</div>

				<div class="pp-card">
					<h2><span class="pp-num">3</span><?php esc_html_e( 'Show your products on Pinterest', 'pinpi' ); ?></h2>
					<p class="pp-why"><?php esc_html_e( 'Pinpi keeps an up-to-date list of your products. Add its address to Pinterest once and your products become shoppable Pins, updated every day.', 'pinpi' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="pp-verify"><?php esc_html_e( 'Verify your website', 'pinpi' ); ?></label></th>
							<td><input id="pp-verify" class="regular-text" name="<?php echo esc_attr( $name ); ?>[domain_verify]" value="<?php echo esc_attr( $s['domain_verify'] ); ?>" placeholder="<?php esc_attr_e( 'Paste the code or the whole HTML tag', 'pinpi' ); ?>">
							<?php $open( 'https://www.pinterest.com/settings/claim', __( 'Get the code', 'pinpi' ) ); ?>
							<p class="description"><?php esc_html_e( 'Pinterest needs this before you can use catalogs. In Pinterest: Settings → Claimed accounts → Websites → Claim → Add HTML tag. Paste it here, save, then press "Continue" in Pinterest.', 'pinpi' ); ?></p></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Turn on', 'pinpi' ); ?></th>
							<td><?php $check( 'feed_enabled', __( 'Keep a product catalog for Pinterest.', 'pinpi' ) ); ?></td>
						</tr>
						<tr>
							<th><label for="pp-feed"><?php esc_html_e( 'Catalog address', 'pinpi' ); ?></label></th>
							<td><div class="pp-feed"><input id="pp-feed" type="text" readonly value="<?php echo esc_attr( $feed ); ?>">
								<button type="button" class="button pp-copy" data-target="pp-feed" data-done="<?php esc_attr_e( 'Copied ✓', 'pinpi' ); ?>"><?php esc_html_e( 'Copy', 'pinpi' ); ?></button>
								<?php $open( self::pinterest_link( 'catalogs' ), __( 'Open Pinterest Catalogs', 'pinpi' ) ); ?></div>
							<p class="description"><?php esc_html_e( 'In Pinterest: Catalogs → Add data source → Provide URL. Paste this address and choose XML.', 'pinpi' ); ?></p>
							<p class="description"><?php echo esc_html( Pinpi_Feed::status() ); ?></p>
							<?php $check( 'regen_feed_key', __( 'Create a new secret address (the old one stops working).', 'pinpi' ) ); ?></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Save button', 'pinpi' ); ?></th>
							<td><?php $check( 'save_button', __( 'Show the Pinterest "Save" button when visitors hover over product images, so they can pin your products.', 'pinpi' ) ); ?></td>
						</tr>
					</table>
				</div>

				<?php submit_button( __( 'Save settings', 'pinpi' ) ); ?>
			</form>

			<div class="pp-card">
				<h2><?php esc_html_e( 'Check that it works', 'pinpi' ); ?></h2>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=pinpi_test_event' ), 'pinpi_test_event' ) ); ?>"><?php esc_html_e( 'Send a test event to Pinterest', 'pinpi' ); ?></a>
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=pinpi_rebuild_feed' ), 'pinpi_rebuild_feed' ) ); ?>"><?php esc_html_e( 'Rebuild catalog now', 'pinpi' ); ?></a>
				</p>
				<p class="description"><?php esc_html_e( 'The test event never counts as a real sale. Save your settings first.', 'pinpi' ); ?></p>
			</div>
		</div>
		<?php
	}
}
