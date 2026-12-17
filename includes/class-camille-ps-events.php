<?php
/**
 * What a logged-in customer does in the chat, passed on to add-ons as the camille_ps_event action.
 *
 * The chat tells the page (message PINCI_CHAT_EVENT), camille-woo.js tells this site, and the
 * site runs do_action( 'camille_ps_event', $type, $data, $user_id ). Nothing is stored and nothing
 * is sent anywhere by the plugin itself. The data never holds chat text, photos or body data:
 * only the kind of action and the products involved. Guests send nothing.
 *
 * @package CamillePersonalShopper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bridge between the chat and the add-ons.
 */
class Camille_PS_Events {

	const ACTION = 'camille_ps_event';

	/** Kinds of action the chat reports. */
	const TYPES = array( 'chat_opened', 'look_created', 'tryon_completed', 'product_clicked' );

	/** Most actions passed on per customer and hour: a script cannot flood the add-ons. */
	const HOURLY_LIMIT = 120;

	/** Most products listed in one action. */
	const MAX_PRODUCTS = 12;

	/**
	 * Hooks the endpoint (logged-in customers only: there is no nopriv handler).
	 */
	public static function init() {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Whether the page should report the actions: a logged-in visitor and an add-on listening.
	 *
	 * @return bool
	 */
	public static function is_reporting() {
		$is_reporting = is_user_logged_in() && has_action( self::ACTION );
		/**
		 * Filters whether the chat actions of the current visitor are sent to this site.
		 *
		 * @param bool $is_reporting Default: logged in and an add-on listens to camille_ps_event.
		 */
		return (bool) apply_filters( 'camille_ps_should_report_events', $is_reporting );
	}

	/**
	 * Settings for camille-woo.js, null when nothing is reported.
	 *
	 * @return array{url:string,nonce:string,action:string}|null
	 */
	public static function script_config() {
		if ( ! self::is_reporting() ) {
			return null;
		}
		return array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'nonce'  => wp_create_nonce( self::ACTION ),
			'action' => self::ACTION,
		);
	}

	/**
	 * admin-ajax: checks the request and runs camille_ps_event.
	 */
	public static function handle() {
		if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		$user_id = get_current_user_id();
		$type    = isset( $_POST['event'] ) ? sanitize_key( wp_unslash( $_POST['event'] ) ) : '';
		if ( ! $user_id || ! in_array( $type, self::TYPES, true ) ) {
			wp_send_json_error( null, 400 );
		}
		if ( ! self::count_within_limit( $user_id ) ) {
			wp_send_json_error( null, 429 );
		}
		$data = self::clean_data(
			$type,
			isset( $_POST['productIds'] ) ? (string) wp_unslash( $_POST['productIds'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in clean_data().
			isset( $_POST['productUrl'] ) ? esc_url_raw( wp_unslash( $_POST['productUrl'] ) ) : ''
		);
		/**
		 * A logged-in customer did something in the chat.
		 *
		 * @param string $type    chat_opened, look_created, tryon_completed or product_clicked.
		 * @param array  $data    Keys: product_ids (Camille catalog ids), product_id (WooCommerce id of
		 *                        a clicked product, 0 when unknown), at (Unix time).
		 * @param int    $user_id Customer.
		 */
		do_action( self::ACTION, $type, $data, $user_id );
		wp_send_json_success();
	}

	/**
	 * Only short catalog ids and a WooCommerce product of this shop are kept.
	 *
	 * @param string $type        Kind of action.
	 * @param string $product_ids Comma-separated Camille catalog ids.
	 * @param string $product_url Address of the clicked product.
	 * @return array{product_ids:string[],product_id:int,at:int}
	 */
	public static function clean_data( $type, $product_ids, $product_url ) {
		$ids = array();
		foreach ( explode( ',', $product_ids ) as $id ) {
			$id = trim( $id );
			if ( 1 === preg_match( '/^[A-Za-z0-9_:.\-]{1,64}$/', $id ) ) {
				$ids[] = $id;
			}
		}
		$product_id = 0;
		if ( 'product_clicked' === $type && '' !== $product_url && wp_parse_url( $product_url, PHP_URL_HOST ) === wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) {
			$post_id    = url_to_postid( $product_url );
			$product_id = $post_id && 'product' === get_post_type( $post_id ) ? (int) $post_id : 0;
		}
		return array(
			'product_ids' => array_slice( array_values( array_unique( $ids ) ), 0, self::MAX_PRODUCTS ),
			'product_id'  => $product_id,
			'at'          => time(),
		);
	}

	/**
	 * Counts one action for the customer in the current hour.
	 *
	 * @param int $user_id Customer.
	 * @return bool False when the hourly limit is reached.
	 */
	private static function count_within_limit( $user_id ) {
		$key   = 'camille_ps_events_' . $user_id . '_' . gmdate( 'YmdH' );
		$count = (int) get_transient( $key );
		if ( $count >= self::HOURLY_LIMIT ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}
}
