<?php
/**
 * Sales of Camille: which paid orders hold products that Camille proposed.
 *
 * A product opened from the chat and bought within 7 days is a direct sale. A product Camille
 * proposed but that was not opened, bought within 30 days, is an assisted sale. Only the value of
 * those products counts; the total of the order is kept apart. The result is stored in hidden
 * order meta (keys starting with an underscore): nothing appears in the order screen, in the
 * emails or on the shop. Only the Sales section of WooCommerce > Camille shows it.
 *
 * @package CamillePersonalShopper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Attributes paid orders to Camille, in the background.
 */
class Camille_PS_Sales {

	const HOOK      = 'camille_ps_attribute_sale';
	const META      = '_camille_ps_sale';
	const META_TYPE = '_camille_ps_sale_type';
	const META_TRY  = '_camille_ps_sale_tries';

	const DIRECT_DAYS   = 7;
	const ASSISTED_DAYS = 30;
	const MAX_TRIES     = 4;

	/** A click recorded a few minutes after the order (clocks, slow network) still counts. */
	const CLOCK_SKEW = 300;

	/**
	 * Hooks the order statuses and the background task.
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'queue' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'queue' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 2 );
	}

	/**
	 * A paid order: computed later, never during the checkout of the customer.
	 *
	 * @param int $order_id Order id.
	 */
	public static function queue( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || '' !== (string) $order->get_meta( self::META_TYPE ) || ! Camille_PS_Options::connection() ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( (int) $order_id, 1 ), Camille_PS_Catalog_Sync::GROUP );
			return;
		}
		self::run( $order_id, 1 );
	}

	/**
	 * Background task: reads what Camille proposed to the customer and stores the result.
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt  Attempt, from 1.
	 */
	public static function run( $order_id, $attempt = 1 ) {
		$order   = wc_get_order( absint( $order_id ) );
		$attempt = max( 1, absint( $attempt ) );
		if ( ! $order || '' !== (string) $order->get_meta( self::META_TYPE ) ) {
			return;
		}
		$order_time = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
		$history    = array(
			'proposed' => array(),
			'clicked'  => Camille_PS_Sales_Ref::order_clicks( $order ),
		);
		$customer   = (int) $order->get_customer_id();
		$is_partial = false;
		if ( $customer > 0 ) {
			$remote = self::fetch_history( $customer, $order_time );
			if ( null === $remote && $attempt < self::MAX_TRIES && function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 10 * MINUTE_IN_SECONDS * $attempt, self::HOOK, array( (int) $order->get_id(), $attempt + 1 ), Camille_PS_Catalog_Sync::GROUP );
				return;
			}
			$is_partial = null === $remote;
			if ( null !== $remote ) {
				$history['proposed'] = $remote['proposed'];
				$history['clicked']  = self::merge_times( $history['clicked'], $remote['clicked'] );
			}
		}
		$sale = self::compute( self::order_lines( $order ), $history, $order_time );
		self::save( $order, $sale, $is_partial );
	}

	/**
	 * What Camille proposed to the customer in the 30 days before the order, by product id.
	 *
	 * @param int $customer   WordPress user id.
	 * @param int $order_time Unix time of the order.
	 * @return array{proposed:array<int,int>,clicked:array<int,int>}|null Null when the service did not answer.
	 */
	private static function fetch_history( $customer, $order_time ) {
		$since  = gmdate( 'Y-m-d\TH:i:s\Z', $order_time - self::ASSISTED_DAYS * DAY_IN_SECONDS );
		$result = Camille_PS_API::signed( 'GET', '/v1/shop/customers/' . absint( $customer ) . '/proposed?since=' . rawurlencode( $since ) );
		if ( is_wp_error( $result ) || 200 !== $result['code'] ) {
			return null;
		}
		return array(
			'proposed' => self::times_by_product( $result['body']['proposed'] ?? array() ),
			'clicked'  => self::times_by_product( $result['body']['clicked'] ?? array() ),
		);
	}

	/**
	 * Product id => latest time, from the service's list ({externalId, at}). The shop id of a
	 * catalog item starts with the WooCommerce product id ("123" or "123-red").
	 *
	 * @param mixed $list Raw list.
	 * @return array<int,int>
	 */
	public static function times_by_product( $list ) {
		$times = array();
		foreach ( is_array( $list ) ? $list : array() as $entry ) {
			$external = is_array( $entry ) && isset( $entry['externalId'] ) ? (string) $entry['externalId'] : '';
			$at       = is_array( $entry ) && isset( $entry['at'] ) ? strtotime( (string) $entry['at'] ) : false;
			if ( ! preg_match( '/^(\d{1,20})(?:-|$)/', $external, $match ) || false === $at ) {
				continue;
			}
			$times = self::merge_times( $times, array( (int) $match[1] => $at ) );
		}
		return $times;
	}

	/**
	 * Keeps the latest time of each product.
	 *
	 * @param array<int,int> $a Times.
	 * @param array<int,int> $b Times.
	 * @return array<int,int>
	 */
	public static function merge_times( array $a, array $b ) {
		foreach ( $b as $product => $at ) {
			if ( ! isset( $a[ $product ] ) || $a[ $product ] < $at ) {
				$a[ $product ] = (int) $at;
			}
		}
		return $a;
	}

	/**
	 * The lines of the order: product (the parent of a variation) and what the customer paid.
	 *
	 * @param WC_Order $order Order.
	 * @return array{lines:array<int,array{product:int,value:float}>,total:float,currency:string}
	 */
	private static function order_lines( $order ) {
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = (int) $item->get_product_id();
			if ( $product > 0 ) {
				$lines[] = array(
					'product' => $product,
					'value'   => (float) $item->get_total() + (float) $item->get_total_tax(),
				);
			}
		}
		return array(
			'lines'    => $lines,
			'total'    => (float) $order->get_total(),
			'currency' => (string) $order->get_currency(),
		);
	}

	/**
	 * Direct and assisted products of one order.
	 *
	 * @param array $order      From order_lines().
	 * @param array $history    proposed and clicked: product id => latest Unix time.
	 * @param int   $order_time Unix time of the order.
	 * @return array The stored result.
	 */
	public static function compute( array $order, array $history, $order_time ) {
		$latest   = $order_time + self::CLOCK_SKEW;
		$products = array();
		$values   = array(
			'direct'   => 0.0,
			'assisted' => 0.0,
		);
		foreach ( $order['lines'] as $line ) {
			$type = self::line_type( $line['product'], $history, $order_time, $latest );
			if ( null === $type ) {
				continue;
			}
			$values[ $type ] += $line['value'];
			$products[]       = array(
				'id'    => $line['product'],
				'type'  => $type,
				'value' => round( $line['value'], 2 ),
			);
		}
		$type = 'none';
		if ( self::has_type( $products, 'direct' ) ) {
			$type = 'direct';
		} elseif ( $products ) {
			$type = 'assisted';
		}
		return array(
			'type'          => $type,
			'directValue'   => round( $values['direct'], 2 ),
			'assistedValue' => round( $values['assisted'], 2 ),
			'orderTotal'    => round( $order['total'], 2 ),
			'currency'      => $order['currency'],
			'products'      => $products,
		);
	}

	/**
	 * Direct, assisted or null for one product of the order.
	 *
	 * @param int   $product    Product id.
	 * @param array $history    proposed and clicked times.
	 * @param int   $order_time Unix time of the order.
	 * @param int   $latest     Latest time that still counts.
	 * @return string|null
	 */
	private static function line_type( $product, array $history, $order_time, $latest ) {
		$clicked  = $history['clicked'][ $product ] ?? null;
		$proposed = $history['proposed'][ $product ] ?? null;
		if ( null !== $clicked && $clicked <= $latest && $clicked >= $order_time - self::DIRECT_DAYS * DAY_IN_SECONDS ) {
			return 'direct';
		}
		$seen = max( (int) $clicked, (int) $proposed );
		if ( $seen > 0 && $seen <= $latest && $seen >= $order_time - self::ASSISTED_DAYS * DAY_IN_SECONDS ) {
			return 'assisted';
		}
		return null;
	}

	/**
	 * Whether a product of the list has this type.
	 *
	 * @param array  $products Attributed products.
	 * @param string $type     direct or assisted.
	 * @return bool
	 */
	private static function has_type( array $products, $type ) {
		foreach ( $products as $product ) {
			if ( $type === $product['type'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stores the result in hidden meta and tells add-ons about a sale of Camille.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $sale       From compute().
	 * @param bool     $is_partial The proposals could not be read: only the shop's own data counted.
	 */
	private static function save( $order, array $sale, $is_partial ) {
		$sale['at'] = time();
		if ( $is_partial ) {
			$sale['isPartial'] = true;
		}
		$order->update_meta_data( self::META_TYPE, $sale['type'] );
		$order->update_meta_data( self::META, $sale );
		$order->save();
		Camille_PS_Sales_Report::forget_totals();
		if ( 'none' === $sale['type'] ) {
			return;
		}
		/**
		 * A paid order holds products that Camille proposed.
		 *
		 * @param int   $order_id    Order id.
		 * @param array $sale        type (direct|assisted), directValue, assistedValue, orderTotal, currency, products.
		 * @param int   $customer_id WordPress user id, 0 for a guest.
		 */
		do_action( 'camille_ps_order_attributed', (int) $order->get_id(), $sale, (int) $order->get_customer_id() );
	}
}
