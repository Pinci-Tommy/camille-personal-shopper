<?php
/**
 * Products a guest opened from the chat, for the sales report.
 *
 * Pinci never follows guests. Only when the visitor accepted statistics cookies (WP Consent API or
 * iubenda), camille-woo.js keeps in a first-party cookie of this shop the pages of the products she
 * opened from the chat, for 7 days. At checkout the plugin copies the matching products into a
 * hidden order meta. The cookie never leaves this shop and holds no personal data.
 *
 * @package CamillePersonalShopper
 */

defined( 'ABSPATH' ) || exit;

/**
 * The guest cookie and its copy in the order.
 */
class Camille_PS_Sales_Ref {

	const COOKIE     = 'camille_ps_ref';
	const META       = '_camille_ps_clicks';
	const MAX_CLICKS = 10;

	/**
	 * Hooks the classic and the block checkout.
	 */
	public static function init() {
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'save_order_clicks' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'save_order_clicks' ) );
		add_action( 'init', array( __CLASS__, 'register_cookie_info' ) );
	}

	/**
	 * Settings for camille-woo.js: only for guests (customers are matched by their account).
	 *
	 * @return array{cookie:string,days:int}|null
	 */
	public static function script_config() {
		if ( is_user_logged_in() || ! Camille_PS_Options::connection() ) {
			return null;
		}
		return array(
			'cookie' => self::COOKIE,
			'days'   => Camille_PS_Sales::DIRECT_DAYS,
		);
	}

	/**
	 * Describes the cookie to consent plugins that read the WP Consent API.
	 */
	public static function register_cookie_info() {
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}
		wp_add_cookie_info(
			self::COOKIE,
			'Camille',
			'statistics',
			__( '7 days', 'pinci-fashion-shopping-assistant' ),
			__( 'Remembers the products you opened from the Camille chat, so the shop knows which sales came from it. It stays on this shop.', 'pinci-fashion-shopping-assistant' ),
			false,
			false,
			false
		);
	}

	/**
	 * Copies the opened products of the cookie into the new order (hidden meta).
	 *
	 * @param WC_Order $order New order.
	 */
	public static function save_order_clicks( $order ) {
		if ( ! $order instanceof WC_Order || ! isset( $_COOKIE[ self::COOKIE ] ) ) {
			return;
		}
		// Not sanitize_text_field: it would strip the %xx of the paths. parse_cookie() checks every part.
		$clicks = self::parse_cookie( (string) wp_unslash( $_COOKIE[ self::COOKIE ] ), time() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! $clicks ) {
			return;
		}
		$order->update_meta_data( self::META, $clicks );
		$order->save();
	}

	/**
	 * Product id => Unix time, from the cookie ("path|time~path|time"), last 7 days only.
	 *
	 * @param string $raw Cookie value.
	 * @param int    $now Unix time.
	 * @return array<int,int>
	 */
	public static function parse_cookie( $raw, $now ) {
		$clicks  = array();
		$entries = array_slice( explode( '~', (string) $raw ), -self::MAX_CLICKS );
		foreach ( $entries as $entry ) {
			$parts = explode( '|', $entry );
			if ( 2 !== count( $parts ) || ! preg_match( '#^/[A-Za-z0-9/%._\-]{0,300}$#', $parts[0] ) || ! ctype_digit( $parts[1] ) ) {
				continue;
			}
			$at = (int) $parts[1];
			if ( $at > $now + Camille_PS_Sales::CLOCK_SKEW || $at < $now - Camille_PS_Sales::DIRECT_DAYS * DAY_IN_SECONDS ) {
				continue;
			}
			$product = self::product_of_path( $parts[0] );
			if ( $product > 0 ) {
				$clicks = Camille_PS_Sales::merge_times( $clicks, array( $product => $at ) );
			}
		}
		return $clicks;
	}

	/**
	 * The product of a page of this shop, 0 if the page is not a product.
	 *
	 * @param string $path Path of the page.
	 * @return int
	 */
	private static function product_of_path( $path ) {
		// The path is the whole path of the page: a site in a subfolder already has it in the path.
		$home    = wp_parse_url( home_url() );
		$origin  = ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		$post_id = url_to_postid( $origin . $path );
		if ( $post_id <= 0 || 'product' !== get_post_type( $post_id ) ) {
			return 0;
		}
		return (int) $post_id;
	}

	/**
	 * The opened products stored in the order at checkout.
	 *
	 * @param WC_Order $order Order.
	 * @return array<int,int> Product id => Unix time.
	 */
	public static function order_clicks( $order ) {
		$stored = $order->get_meta( self::META );
		$clicks = array();
		foreach ( is_array( $stored ) ? $stored : array() as $product => $at ) {
			if ( absint( $product ) > 0 && is_numeric( $at ) ) {
				$clicks[ absint( $product ) ] = (int) $at;
			}
		}
		return $clicks;
	}
}
