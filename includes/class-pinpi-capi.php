<?php
/**
 * Conversions API (server-side events).
 *
 * Design choice vs. the official plugin: no Action Scheduler job per event
 * (that is what floods the database there). Events of a page view are
 * collected in memory and sent in ONE request at shutdown, after the response
 * has been flushed to the visitor, so it never slows the page down.
 */

defined( 'ABSPATH' ) || exit;

class Pinpi_Capi {

	const ENDPOINT    = 'https://api.pinterest.com/v5/ad_accounts/%s/events';
	const LAST_OPTION = 'pinpi_capi_last';

	private static $queue = array();

	public static function init() {
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 20 );
	}

	public static function enabled() {
		return Pinpi_Settings::is_on( 'capi_enabled' )
			&& Pinpi_Settings::get( 'ad_account_id' )
			&& Pinpi_Settings::get( 'conv_token' );
	}

	/** Queue a neutral event (see Pinpi_Events::make) for this request. */
	public static function queue( array $event ) {
		if ( self::enabled() && Pinpi_Events::allowed() ) {
			self::$queue[] = $event;
		}
	}

	/**
	 * Queue a server-only event that has no visitor in front of it (e.g. the
	 * payment webhook marking an order as paid). Consent was checked by the caller.
	 */
	public static function queue_server( array $event ) {
		if ( self::enabled() ) {
			self::$queue[] = $event;
		}
	}

	/** Neutral event -> Pinterest API event. */
	public static function to_api( array $e ) {
		$user = array(
			'client_ip_address' => $e['ip'],
			'client_user_agent' => $e['ua'],
		);
		if ( ! empty( $e['email'] ) ) {
			$user['em'] = array( Pinpi_Events::hash_email( $e['email'] ) );
		}
		if ( ! empty( $e['external'] ) ) {
			$user['external_id'] = array( $e['external'] );
		}

		$custom = array( 'currency' => $e['currency'] );
		if ( null !== $e['value'] ) {
			$custom['value'] = (string) wc_format_decimal( $e['value'], 2 );
		}
		if ( $e['items'] ) {
			$custom['content_ids'] = array_values( array_map( static function ( $i ) { return (string) $i['product_id']; }, $e['items'] ) );
			$custom['contents']    = array_values( array_map(
				static function ( $i ) {
					return array(
						'id'         => (string) $i['product_id'],
						'item_price' => (string) $i['product_price'],
						'quantity'   => (int) $i['product_quantity'],
					);
				},
				$e['items']
			) );
			$custom['num_items'] = array_sum( array_map( static function ( $i ) { return (int) $i['product_quantity']; }, $e['items'] ) );
		}
		if ( $e['order_id'] ) {
			$custom['order_id'] = (string) $e['order_id'];
		}
		if ( ! empty( $e['search'] ) ) {
			$custom['search_string'] = (string) $e['search'];
		}

		return array(
			'event_name'       => Pinpi_Events::NAMES[ $e['name'] ],
			'action_source'    => 'web',
			'event_time'       => (int) $e['time'],
			'event_id'         => $e['id'],
			'event_source_url' => $e['source_url'],
			'user_data'        => $user,
			'custom_data'      => $custom,
		);
	}

	public static function flush() {
		if ( ! self::$queue ) {
			return;
		}
		$events      = self::$queue;
		self::$queue = array();

		// Let the visitor go first, then talk to Pinterest. Without PHP-FPM the
		// response can't be flushed early, so we don't wait for Pinterest at all
		// (non-blocking request) and the visitor never feels it.
		$blocking = false;
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
			$blocking = true;
		} elseif ( wp_doing_cron() ) {
			$blocking = true;
		}
		self::send( array_map( array( __CLASS__, 'to_api' ), $events ), false, $blocking );
	}

	/** Send one test page_visit event (always in Pinterest test mode). */
	public static function send_test() {
		$event = Pinpi_Events::make( 'pagevisit', array( 'source_url' => home_url( '/' ) ) );
		return self::send( array( self::to_api( $event ) ), true );
	}

	/** @return array{ok:bool,message:string} */
	public static function send( array $api_events, $force_test = false, $blocking = true ) {
		$url = sprintf( self::ENDPOINT, rawurlencode( Pinpi_Settings::get( 'ad_account_id' ) ) );
		if ( $force_test || Pinpi_Settings::is_on( 'test_mode' ) ) {
			$url = add_query_arg( 'test', 'true', $url );
		}
		$res = wp_remote_post(
			$url,
			array(
				'timeout'  => $blocking ? 5 : 1,
				'blocking' => $blocking,
				'headers' => array(
					'Authorization' => 'Bearer ' . Pinpi_Settings::get( 'conv_token' ),
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array( 'data' => $api_events ) ),
			)
		);

		if ( ! $blocking ) {
			return array( 'ok' => true, 'message' => 'sent' ); // No answer to read; the last result shown stays the last confirmed one.
		}
		if ( is_wp_error( $res ) ) {
			$result = array( 'ok' => false, 'message' => $res->get_error_message() );
		} else {
			$code   = wp_remote_retrieve_response_code( $res );
			$body   = json_decode( wp_remote_retrieve_body( $res ), true );
			$ok     = $code >= 200 && $code < 300;
			$detail = $ok
				? sprintf( '%d event(s) received', (int) ( $body['num_events_received'] ?? count( $api_events ) ) )
				: ( $body['message'] ?? ( 'HTTP ' . $code ) );
			$result = array( 'ok' => $ok, 'message' => ( $ok ? 'OK — ' : 'Error — ' ) . $detail );
		}

		// One small option, overwritten each time: no log tables, no growth.
		update_option(
			self::LAST_OPTION,
			array(
				'time'    => current_time( 'mysql' ),
				'ok'      => $result['ok'],
				'message' => $result['message'],
			),
			false
		);
		return $result;
	}

	public static function last_result() {
		$last = get_option( self::LAST_OPTION );
		return is_array( $last ) ? $last : null;
	}
}
