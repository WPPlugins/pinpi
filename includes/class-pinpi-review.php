<?php
/**
 * A polite review request, shown only on the Pinpi settings page, only once
 * Pinpi is actually working for the store (Pinterest accepted server events,
 * or the catalog is built) and at least 2 days after install.
 *
 * "Maybe later" asks again after 14 days. "Don't ask again" and "Leave a
 * review" never show it again. No incentives, same message for everyone.
 */

defined( 'ABSPATH' ) || exit;

class Pinpi_Review {

	const OPTION     = 'pinpi_review';
	const REVIEW_URL = 'https://wordpress.org/support/plugin/pinpi/reviews/#new-post';

	public static function init() {
		add_action( 'admin_post_pinpi_review', array( __CLASS__, 'handle' ) );
	}

	private static function state() {
		$s = get_option( self::OPTION );
		if ( ! is_array( $s ) ) {
			$s = array(
				'installed' => time(),
				'snooze'    => 0,
				'done'      => 0,
			);
			update_option( self::OPTION, $s, false );
		}
		return $s;
	}

	/** Is Pinpi already doing its job for this store? */
	private static function working() {
		$last = Pinpi_Capi::last_result();
		$feed = Pinpi_Feed::state();
		return ( $last && ! empty( $last['ok'] ) ) || ( ! empty( $feed['built_at'] ) && (int) ( $feed['last_count'] ?? 0 ) > 0 );
	}

	public static function should_show() {
		$s = self::state();
		return ! $s['done']
			&& time() >= (int) $s['snooze']
			&& time() - (int) $s['installed'] >= 2 * DAY_IN_SECONDS
			&& Pinpi_Settings::get( 'tag_id' )
			&& self::working();
	}

	private static function action_url( $choice ) {
		return wp_nonce_url( add_query_arg( array( 'action' => 'pinpi_review', 'choice' => $choice ), admin_url( 'admin-post.php' ) ), 'pinpi_review' );
	}

	public static function render_card() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::should_show() ) {
			return;
		}
		?>
		<div class="pp-review">
			<div class="pp-stars" aria-hidden="true">★★★★★</div>
			<div>
				<p><strong><?php esc_html_e( 'Is Pinpi working well for your store?', 'pinpi' ); ?></strong></p>
				<p><?php esc_html_e( 'A short review on WordPress.org helps other store owners find it, and helps me keep improving it. It takes one minute.', 'pinpi' ); ?></p>
				<div class="pp-actions">
					<a class="button button-primary" href="<?php echo esc_url( self::action_url( 'review' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'pinpi' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::action_url( 'later' ) ); ?>"><?php esc_html_e( 'Maybe later', 'pinpi' ); ?></a>
					<a class="button-link" href="<?php echo esc_url( self::action_url( 'never' ) ); ?>"><?php esc_html_e( 'Don\'t ask again', 'pinpi' ); ?></a>
				</div>
			</div>
		</div>
		<?php
	}

	public static function handle() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pinpi' ) );
		}
		check_admin_referer( 'pinpi_review' );
		$choice = isset( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : '';
		$s      = self::state();
		if ( 'later' === $choice ) {
			$s['snooze'] = time() + 14 * DAY_IN_SECONDS;
		} else {
			$s['done'] = 1; // Reviewed, or asked not to be asked again.
		}
		update_option( self::OPTION, $s, false );
		if ( 'review' === $choice ) {
			wp_redirect( self::REVIEW_URL ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Fixed wordpress.org URL.
			exit;
		}
		wp_safe_redirect( Pinpi_Settings::page_url() );
		exit;
	}
}
