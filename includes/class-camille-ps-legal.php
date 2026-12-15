<?php
/**
 * Camille Terms of Service and Data Processing Agreement: the box the merchant ticks to connect the
 * shop, and the blocking panel shown when a connected shop has not accepted the current version.
 *
 * @package CamillePersonalShopper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Acceptance of the Camille terms and DPA.
 */
class Camille_PS_Legal {

	const FIELD = 'camille_ps_accept_legal';

	/**
	 * Hooks the form of the blocking panel.
	 */
	public static function init() {
		add_action( 'admin_post_camille_ps_accept_legal', array( __CLASS__, 'handle_accept' ) );
	}

	/**
	 * Whether the merchant ticked the box in the posted form.
	 *
	 * @param array $post Posted fields.
	 * @return bool
	 */
	public static function is_ticked( array $post ) {
		return isset( $post[ self::FIELD ] ) && '1' === (string) $post[ self::FIELD ];
	}

	/**
	 * Proof of the acceptance, read from the merchant's own request to wp-admin: the service sees only
	 * the address of this server, so the browser's address and user agent travel in the payload.
	 *
	 * @return array{accepted:bool,ip:string,userAgent:string,wpUserId:int}
	 */
	public static function evidence() {
		$ip         = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return array(
			'accepted'  => true,
			'ip'        => false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '',
			'userAgent' => substr( $user_agent, 0, 512 ),
			'wpUserId'  => get_current_user_id(),
		);
	}

	/**
	 * Whether the last known status says the current version still has to be accepted.
	 * An unknown status (older service, no answer) does not block the panel.
	 *
	 * @param array $status Last known status.
	 * @return bool
	 */
	public static function needs_acceptance( array $status ) {
		return isset( $status['legal'] ) && is_array( $status['legal'] ) && empty( $status['legal']['isAccepted'] );
	}

	/**
	 * Whether the service refused the acceptance (box not received, or no valid address of the merchant).
	 *
	 * @param array|WP_Error $result Answer.
	 * @return bool
	 */
	public static function is_refused( $result ) {
		return ! is_wp_error( $result ) && 400 === $result['code'] && isset( $result['body']['error'] ) && 'legal_acceptance_required' === $result['body']['error'];
	}

	/**
	 * Whether the chat is paused: not accepted and no grace period left. A shop connected before the
	 * acceptance went live keeps Camille on until the grace ends, so updating the plugin stops nothing.
	 *
	 * @param array $status Last known status.
	 * @return bool
	 */
	public static function is_chat_paused( array $status ) {
		if ( ! self::needs_acceptance( $status ) ) {
			return false;
		}
		$grace_until = isset( $status['legal']['graceUntil'] ) ? strtotime( (string) $status['legal']['graceUntil'] ) : false;
		return false === $grace_until || $grace_until <= time();
	}

	/**
	 * The legal status reported by the service, with only the fields the plugin uses.
	 *
	 * @param mixed $raw Answer field.
	 * @return array{isAccepted:bool,currentVersion:string,acceptedVersion:string,graceUntil:string}|null
	 */
	public static function clean_status( $raw ) {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		return array(
			'isAccepted'      => ! empty( $raw['isAccepted'] ),
			'currentVersion'  => isset( $raw['currentVersion'] ) ? sanitize_text_field( (string) $raw['currentVersion'] ) : '',
			'acceptedVersion' => isset( $raw['acceptedVersion'] ) ? sanitize_text_field( (string) $raw['acceptedVersion'] ) : '',
			'graceUntil'      => isset( $raw['graceUntil'] ) ? sanitize_text_field( (string) $raw['graceUntil'] ) : '',
		);
	}

	/**
	 * The documents exist in Italian and English: Italian admins get the Italian address.
	 *
	 * @return array{terms:string,dpa:string,privacy:string}
	 */
	private static function urls() {
		$is_italian = 0 === strpos( get_user_locale(), 'it' );
		return array(
			'terms'   => $is_italian ? 'https://pinci.ai/termini-camille' : 'https://pinci.ai/terms-camille',
			'dpa'     => 'https://pinci.ai/dpa',
			'privacy' => 'https://pinci.ai/privacy#camille',
		);
	}

	/**
	 * A link that opens in a new tab.
	 *
	 * @param string $url  Address.
	 * @param string $text Text.
	 * @return string
	 */
	private static function link( $url, $text ) {
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . '</a>';
	}

	/**
	 * The required box, with the links to the documents and to the privacy policy.
	 */
	public static function render_checkbox() {
		$urls  = self::urls();
		$label = sprintf(
			/* translators: 1: link to the Camille Terms of Service, 2: link to the Data Processing Agreement. */
			__( 'I accept the %1$s and the %2$s.', 'pinci-fashion-shopping-assistant' ),
			self::link( $urls['terms'], __( 'Camille Terms of Service', 'pinci-fashion-shopping-assistant' ) ),
			self::link( $urls['dpa'], __( 'Data Processing Agreement', 'pinci-fashion-shopping-assistant' ) )
		);
		$allowed = array(
			'a' => array(
				'href'   => array(),
				'target' => array(),
				'rel'    => array(),
			),
		);
		echo '<p class="camille-ps-legal"><label><input type="checkbox" name="' . esc_attr( self::FIELD ) . '" value="1" required> ' . wp_kses( $label, $allowed ) . '</label></p>';
		echo '<p class="description">' . wp_kses(
			sprintf(
				/* translators: %s: link to the Camille section of the Pinci privacy policy. */
				__( 'How Pinci handles your data and your customers\' data: %s.', 'pinci-fashion-shopping-assistant' ),
				self::link( $urls['privacy'], __( 'privacy policy', 'pinci-fashion-shopping-assistant' ) )
			),
			$allowed
		) . '</p>';
	}

	/**
	 * Shown instead of the settings while the current version is not accepted.
	 *
	 * @param string $action_url Address of admin-post.php.
	 */
	public static function render_panel( $action_url, array $status = array() ) {
		echo '<div class="camille-ps-card camille-ps-legal-panel">';
		echo '<h2>' . esc_html__( 'Accept the Camille terms to continue', 'pinci-fashion-shopping-assistant' ) . '</h2>';
		if ( self::is_chat_paused( $status ) ) {
			echo '<p>' . esc_html__( 'Camille is paused on your shop until you accept the Camille Terms of Service and the Data Processing Agreement. Your catalog and settings are kept.', 'pinci-fashion-shopping-assistant' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Camille stays on in your shop. To keep using her, accept the Camille Terms of Service and the Data Processing Agreement.', 'pinci-fashion-shopping-assistant' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( $action_url ) . '">';
		echo '<input type="hidden" name="action" value="camille_ps_accept_legal">';
		wp_nonce_field( 'camille_ps_accept_legal' );
		self::render_checkbox();
		submit_button( __( 'Accept and continue', 'pinci-fashion-shopping-assistant' ), 'primary', 'submit', false );
		echo '</form>';
		echo '</div>';
	}

	/**
	 * The blocking panel's form: sends the acceptance and refreshes the status.
	 */
	public static function handle_accept() {
		if ( ! current_user_can( Camille_PS_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'pinci-fashion-shopping-assistant' ), 403 );
		}
		check_admin_referer( 'camille_ps_accept_legal' );
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only the box is read, compared to '1'.
		if ( ! self::is_ticked( (array) $post ) ) {
			Camille_PS_Admin::add_notice( 'error', esc_html__( 'Tick the box to accept the Camille Terms of Service and the Data Processing Agreement.', 'pinci-fashion-shopping-assistant' ) );
			wp_safe_redirect( Camille_PS_Admin::page_url() );
			exit;
		}
		$result = Camille_PS_API::signed( 'POST', '/v1/shop/legal-acceptance', array( 'legalAcceptance' => self::evidence() ) );
		if ( self::is_refused( $result ) ) {
			Camille_PS_Admin::add_notice( 'error', esc_html__( 'Pinci could not record your acceptance of the terms. Try again from the same browser, or contact support@pinci.ai.', 'pinci-fashion-shopping-assistant' ) );
		} elseif ( is_wp_error( $result ) || 200 !== $result['code'] ) {
			Camille_PS_Admin::add_notice( 'error', esc_html( Camille_PS_API::error_message( $result ) ) );
		} else {
			Camille_PS_API::remember_status( array( 'legal' => self::clean_status( $result['body']['legal'] ?? null ) ) );
			Camille_PS_API::refresh_status( true );
			Camille_PS_Admin::add_notice( 'success', esc_html__( 'Thank you, you accepted the Camille terms.', 'pinci-fashion-shopping-assistant' ) );
		}
		wp_safe_redirect( Camille_PS_Admin::page_url() );
		exit;
	}
}
