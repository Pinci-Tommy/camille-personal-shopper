<?php
/**
 * The Sales section of WooCommerce > Camille: what the paid orders owe to Camille.
 *
 * Reads only the hidden order meta written by Camille_PS_Sales. It is the one place where the
 * shop sees these figures: nothing is shown in the order screen, in the emails or on the shop.
 *
 * @package CamillePersonalShopper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Totals and latest orders of Camille.
 */
class Camille_PS_Sales_Report {

	const TAB          = 'sales';
	const PERIODS      = array( 30, 90, 365 );
	const CACHE_PREFIX = 'camille_ps_sales_v2_';
	const MAX_ORDERS   = 2000;
	const LATEST       = 20;

	/**
	 * Forgets the cached totals: a new order was attributed.
	 */
	public static function forget_totals() {
		foreach ( self::PERIODS as $days ) {
			delete_transient( self::CACHE_PREFIX . $days );
		}
	}

	/**
	 * Days of the chosen period.
	 *
	 * @return int
	 */
	private static function period() {
		$days = isset( $_GET['period'] ) ? absint( $_GET['period'] ) : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation.
		return in_array( $days, self::PERIODS, true ) ? $days : 30;
	}

	/**
	 * Paid orders of the period that hold products of Camille, newest first.
	 *
	 * @param int $days Period.
	 * @return WC_Order[]
	 */
	private static function orders( $days ) {
		$orders = wc_get_orders(
			array(
				'limit'        => self::MAX_ORDERS,
				'status'       => array( 'wc-processing', 'wc-completed' ),
				'date_created' => '>=' . ( time() - $days * DAY_IN_SECONDS ),
				'orderby'      => 'date',
				'order'        => 'DESC',
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin report, cached.
					array(
						'key'     => Camille_PS_Sales::META_TYPE,
						'value'   => array( 'direct', 'assisted' ),
						'compare' => 'IN',
					),
				),
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * Totals of the period, in the shop currency (orders in another currency are left out).
	 *
	 * @param int $days Period.
	 * @return array{direct:int,assisted:int,directValue:float,assistedValue:float,orderTotal:float,latest:array}
	 */
	private static function totals( $days ) {
		$cached = get_transient( self::CACHE_PREFIX . $days );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$totals   = array(
			'direct'        => 0,
			'assisted'      => 0,
			'directValue'   => 0.0,
			'assistedValue' => 0.0,
			'orderTotal'    => 0.0,
			'latest'        => array(),
		);
		$currency = get_woocommerce_currency();
		foreach ( self::orders( $days ) as $order ) {
			$sale = $order->get_meta( Camille_PS_Sales::META );
			$type = is_array( $sale ) ? (string) ( $sale['type'] ?? '' ) : '';
			// Some order stores ignore the meta_query: orders without a sale of Camille are skipped here too.
			if ( ! in_array( $type, array( 'direct', 'assisted' ), true ) || $currency !== ( $sale['currency'] ?? '' ) ) {
				continue;
			}
			++$totals[ $type ];
			$totals['directValue']   += (float) ( $sale['directValue'] ?? 0 );
			$totals['assistedValue'] += (float) ( $sale['assistedValue'] ?? 0 );
			$totals['orderTotal']    += (float) ( $sale['orderTotal'] ?? 0 );
			if ( count( $totals['latest'] ) < self::LATEST ) {
				$totals['latest'][] = self::row( $order, $sale, $type );
			}
		}
		set_transient( self::CACHE_PREFIX . $days, $totals, 10 * MINUTE_IN_SECONDS );
		return $totals;
	}

	/**
	 * One line of the latest orders.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $sale  Stored result.
	 * @param string   $type  direct or assisted.
	 * @return array
	 */
	private static function row( $order, array $sale, $type ) {
		return array(
			'id'     => (int) $order->get_id(),
			'number' => (string) $order->get_order_number(),
			'date'   => $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0,
			'type'   => $type,
			'value'  => (float) ( $sale['directValue'] ?? 0 ) + (float) ( $sale['assistedValue'] ?? 0 ),
			'total'  => (float) ( $sale['orderTotal'] ?? 0 ),
			'count'  => isset( $sale['products'] ) && is_array( $sale['products'] ) ? count( $sale['products'] ) : 0,
		);
	}

	/**
	 * Draws the section.
	 */
	public static function render() {
		$days   = self::period();
		$totals = self::totals( $days );
		echo '<p class="camille-ps-intro">' . esc_html__( 'The paid orders that hold products proposed by Camille. Only the value of those products counts; the total of the orders is shown apart.', 'pinci-fashion-shopping-assistant' ) . '</p>';
		self::render_periods( $days );
		echo '<div class="camille-ps-card"><h2>' . esc_html__( 'Sales of Camille', 'pinci-fashion-shopping-assistant' ) . '</h2>';
		echo '<table class="camille-ps-facts"><tbody>';
		self::render_fact( __( 'Direct sales', 'pinci-fashion-shopping-assistant' ), $totals['direct'], $totals['directValue'], __( 'Product opened from the chat and bought within 7 days.', 'pinci-fashion-shopping-assistant' ) );
		self::render_fact( __( 'Assisted sales', 'pinci-fashion-shopping-assistant' ), $totals['assisted'], $totals['assistedValue'], __( 'Product proposed by Camille, not opened, bought within 30 days.', 'pinci-fashion-shopping-assistant' ) );
		echo '<tr><th>' . esc_html__( 'Total of these orders', 'pinci-fashion-shopping-assistant' ) . '</th><td>' . wp_kses_post( wc_price( $totals['orderTotal'] ) ) . '<p class="description">' . esc_html__( 'With the other products, shipping and taxes of the same orders.', 'pinci-fashion-shopping-assistant' ) . '</p></td></tr>';
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Logged-in customers count fully. Guests count only for direct sales, and only if they accepted statistics cookies.', 'pinci-fashion-shopping-assistant' ) . '</p>';
		echo '</div>';
		self::render_latest( $totals['latest'] );
	}

	/**
	 * The links to the periods.
	 *
	 * @param int $days Chosen period.
	 */
	private static function render_periods( $days ) {
		$links = array();
		foreach ( self::PERIODS as $period ) {
			/* translators: %d: number of days. */
			$label   = sprintf( _n( 'Last %d day', 'Last %d days', $period, 'pinci-fashion-shopping-assistant' ), $period );
			$links[] = $period === $days
				? '<strong>' . esc_html( $label ) . '</strong>'
				: '<a href="' . esc_url( Camille_PS_Admin::tab_url( self::TAB, array( 'period' => $period ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '<p class="camille-ps-filter">' . wp_kses_post( implode( ' · ', $links ) ) . '</p>';
	}

	/**
	 * One line of the totals.
	 *
	 * @param string $label Title.
	 * @param int    $count Orders.
	 * @param float  $value Value of Camille's products.
	 * @param string $help  What it means.
	 */
	private static function render_fact( $label, $count, $value, $help ) {
		$orders = sprintf(
			/* translators: %s: number of orders. */
			_n( '%s order', '%s orders', $count, 'pinci-fashion-shopping-assistant' ),
			number_format_i18n( $count )
		);
		echo '<tr><th>' . esc_html( $label ) . '</th><td><strong>' . wp_kses_post( wc_price( $value ) ) . '</strong> · ' . esc_html( $orders ) . '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * The latest orders of the period.
	 *
	 * @param array $rows From row().
	 */
	private static function render_latest( array $rows ) {
		if ( ! $rows ) {
			echo '<div class="camille-ps-card camille-ps-empty"><p>' . esc_html__( 'No sales of Camille in this period yet. When a customer buys a product Camille proposed, the order appears here.', 'pinci-fashion-shopping-assistant' ) . '</p></div>';
			return;
		}
		echo '<h2>' . esc_html__( 'Latest orders', 'pinci-fashion-shopping-assistant' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Date', 'pinci-fashion-shopping-assistant' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Order', 'pinci-fashion-shopping-assistant' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Sale', 'pinci-fashion-shopping-assistant' ) . '</th>';
		echo '<th scope="col" class="num">' . esc_html__( 'Products of Camille', 'pinci-fashion-shopping-assistant' ) . '</th>';
		echo '<th scope="col" class="num">' . esc_html__( 'Order total', 'pinci-fashion-shopping-assistant' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$order = wc_get_order( $row['id'] );
			$url   = $order ? $order->get_edit_order_url() : '';
			echo '<tr><td>' . esc_html( $row['date'] ? wp_date( get_option( 'date_format' ), $row['date'] ) : '–' ) . '</td>';
			echo '<td>' . ( $url ? '<a href="' . esc_url( $url ) . '">#' . esc_html( $row['number'] ) . '</a>' : '#' . esc_html( $row['number'] ) ) . '</td>';
			echo '<td>' . ( 'direct' === $row['type'] ? esc_html__( 'Direct', 'pinci-fashion-shopping-assistant' ) : esc_html__( 'Assisted', 'pinci-fashion-shopping-assistant' ) ) . '</td>';
			echo '<td class="num">' . wp_kses_post( wc_price( $row['value'] ) ) . ' (' . esc_html( number_format_i18n( $row['count'] ) ) . ')</td>';
			echo '<td class="num">' . wp_kses_post( wc_price( $row['total'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
