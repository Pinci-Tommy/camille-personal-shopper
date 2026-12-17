<?php
/**
 * Suggested text for the shop's privacy policy (Settings > Privacy), and the erasure of a
 * customer's data at Pinci.
 *
 * The plugin keeps no personal data in WordPress. Chats, try-ons and the "My outfits" archive of a
 * logged-in customer are kept by Pinci under the WordPress user number. When that user is deleted,
 * or the shop erases her personal data (Tools > Erase Personal Data), the plugin asks Pinci to
 * delete them. Pinci also answers access and erasure requests directly (privacy@pinci.ai).
 *
 * @package CamillePersonalShopper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Privacy policy content.
 */
class Camille_PS_Privacy {

	const DELETE_HOOK  = 'camille_ps_delete_customer_data';
	const MAX_ATTEMPTS = 6;

	/**
	 * Hooks the privacy text and the erasure of deleted users.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'add_policy_text' ) );
		add_action( 'deleted_user', array( __CLASS__, 'queue_customer_delete' ) );
		add_action( self::DELETE_HOOK, array( __CLASS__, 'run_customer_delete' ), 10, 2 );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * A WordPress user was deleted: her data at Pinci goes too, in the background, so deleting
	 * many users at once does not wait for the service.
	 *
	 * @param int $user_id Deleted user.
	 */
	public static function queue_customer_delete( $user_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id || ! Camille_PS_Options::connection() ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::DELETE_HOOK, array( $user_id, 1 ), Camille_PS_Catalog_Sync::GROUP );
			return;
		}
		self::delete_customer_data( $user_id );
	}

	/**
	 * Background task: asks Pinci to delete the data, and tries again later when the service
	 * does not answer (after 10 minutes, then longer, at most 6 times).
	 *
	 * @param int $user_id Deleted user.
	 * @param int $attempt Attempt number, from 1.
	 */
	public static function run_customer_delete( $user_id, $attempt = 1 ) {
		$user_id = absint( $user_id );
		$attempt = max( 1, absint( $attempt ) );
		if ( ! $user_id || true === self::delete_customer_data( $user_id ) ) {
			return;
		}
		if ( $attempt < self::MAX_ATTEMPTS && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 10 * MINUTE_IN_SECONDS * $attempt * $attempt, self::DELETE_HOOK, array( $user_id, $attempt + 1 ), Camille_PS_Catalog_Sync::GROUP );
		}
	}

	/**
	 * Deletes at Pinci the chats, try-ons, outfit archive and share links of one WordPress user.
	 *
	 * @param int $user_id WordPress user id.
	 * @return true|null True when done (or nothing to delete), null when the service did not answer.
	 */
	public static function delete_customer_data( $user_id ) {
		if ( ! Camille_PS_Options::connection() ) {
			return true;
		}
		$result = Camille_PS_API::signed( 'POST', '/v1/shop/customers/' . absint( $user_id ) . '/delete-data', (object) array(), 60 );
		if ( is_wp_error( $result ) || $result['code'] >= 500 || 429 === $result['code'] || 401 === $result['code'] ) {
			return null;
		}
		return true;
	}

	/**
	 * Adds Camille to Tools > Erase Personal Data.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['camille-personal-shopper'] = array(
			'eraser_friendly_name' => __( 'Pinci AI Fashion Shopping Assistant', 'pinci-fashion-shopping-assistant' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Eraser: Pinci knows a customer only by the user number, so an email without an account
	 * has nothing at Pinci.
	 *
	 * @param string $email_address Email of the request.
	 * @return array
	 */
	public static function erase_personal_data( $email_address ) {
		$answer = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		$user   = get_user_by( 'email', $email_address );
		if ( ! $user || ! Camille_PS_Options::connection() ) {
			return $answer;
		}
		if ( true === self::delete_customer_data( $user->ID ) ) {
			$answer['items_removed'] = true;
			$answer['messages'][]    = __( 'The chats, virtual try-ons and saved outfits of this customer were deleted from Camille.', 'pinci-fashion-shopping-assistant' );
			return $answer;
		}
		$answer['items_retained'] = true;
		$answer['messages'][]     = __( 'Camille could not be reached. Try again in a few minutes.', 'pinci-fashion-shopping-assistant' );
		return $answer;
	}

	/**
	 * Adds the suggested text to the privacy policy guide.
	 */
	public static function add_policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p class="privacy-policy-tutorial">' . esc_html__( 'Camille is provided by Pinci (Instamark S.r.l.). The text below is a suggestion: adapt it to your shop.', 'pinci-fashion-shopping-assistant' ) . '</p>';
		$text .= '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'pinci-fashion-shopping-assistant' ) . ' </strong>';
		$text .= esc_html__( 'This shop offers Camille, an AI personal shopper provided by Pinci (Instamark S.r.l., Italy). When you open the chat, it is loaded from pinci.ai and what you write, the photos you choose to upload for the virtual try-on and the products you look at are processed by Pinci to answer you and to show the products on your photo. The chat does not receive your name, email or orders from this shop. If you are logged in to your account, it receives only the number of the account, so that the usage limits of this shop follow you on every device.', 'pinci-fashion-shopping-assistant' ) . '</p>';
		$text .= '<p>' . esc_html__( 'If you are logged in, the outfits you try on are kept for 4 months under "My outfits" in the chat, with the links to the products, and you can delete each of them there. When your account on this shop is deleted, your chats and outfits are deleted by Pinci too.', 'pinci-fashion-shopping-assistant' ) . '</p>';
		$text .= '<p>' . esc_html__( 'To know which sales come from Camille, the shop compares your orders with the products Camille proposed to you in the chat. If you are not logged in and you accept statistics cookies, a cookie of this shop (camille_ps_ref) remembers for 7 days the products you opened from the chat. This information stays on this shop and is not sent to Pinci.', 'pinci-fashion-shopping-assistant' ) . '</p>';
		$text .= '<p>' . wp_kses(
			sprintf(
				/* translators: %s: link to the Pinci privacy policy. */
				__( 'How Pinci processes these data, how long it keeps them and how to ask for access or erasure: %s.', 'pinci-fashion-shopping-assistant' ),
				'<a href="https://pinci.ai/privacy#camille">pinci.ai/privacy</a>'
			),
			array( 'a' => array( 'href' => array() ) )
		) . '</p>';
		wp_add_privacy_policy_content( __( 'Pinci AI Fashion Shopping Assistant', 'pinci-fashion-shopping-assistant' ), wp_kses_post( $text ) );
	}
}
