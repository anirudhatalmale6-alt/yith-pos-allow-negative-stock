<?php
/**
 * Plugin Name: YITH POS - Allow Negative Stock
 * Plugin URI:  https://github.com/anirudhatalmale6-alt/yith-pos-allow-negative-stock
 * Description: Permite al POS de YITH vender productos con stock 0 o negativo. Solo afecta al POS; la tienda online mantiene su validacion normal de stock.
 * Version:     1.0.0
 * Author:      Anirudha Talmale
 * Requires PHP: 7.4
 * Requires at least: 5.8
 * WC requires at least: 6.0
 * License:     GPL-2.0-or-later
 *
 * --- HOW IT WORKS ---
 *
 * The YITH POS plugin blocks sales in three places when stock is 0 or negative:
 *
 * 1) REST API product response: products are reported as "outofstock" and the
 *    POS React app caps quantity to stock_quantity when backorders are disabled.
 *    -> Fix: override REST response data for POS requests only.
 *
 * 2) Product search query: the POS filters by stock status, excluding "outofstock".
 *    -> Fix: inject "outofstock" into the allowed statuses for POS queries.
 *
 * 3) Multi-stock reduction: when YITH multi-stock is enabled, the reduction logic
 *    skips store stock that is already at 0 or below.
 *    -> Fix: custom reduction handler that allows negative store stock.
 *
 * 4) Barcode scanning: JS filters block out-of-stock products when scanning.
 *    -> Fix: inline JS that overrides these filters in the POS app.
 *
 * None of these changes affect the frontend WooCommerce store.
 *
 * --- FUTURE YITH POS UPDATES ---
 *
 * This plugin uses WordPress/WooCommerce filters (not file edits), so YITH POS
 * updates will not overwrite it. However, if YITH changes filter names or the REST
 * response structure in a major version, you may need to update this plugin.
 * After updating YITH POS, test a POS sale of a zero-stock product to verify.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'YITH_POS_Allow_Negative_Stock' ) ) {

	final class YITH_POS_Allow_Negative_Stock {

		private static $instance = null;

		public static function init() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		private function __construct() {
			// 1. REST product response: force in-stock + backorders for POS.
			add_filter( 'woocommerce_rest_prepare_product_object', array( $this, 'force_pos_product_purchasable' ), 999, 3 );
			add_filter( 'woocommerce_rest_prepare_product_variation_object', array( $this, 'force_pos_product_purchasable' ), 999, 3 );

			// 2. Product query: include out-of-stock products in POS search.
			add_filter( 'woocommerce_rest_product_object_query', array( $this, 'include_outofstock_in_pos_query' ), 999, 2 );

			// 3. Multi-stock reduction: allow store stock to go negative.
			add_filter( 'woocommerce_can_reduce_order_stock', array( $this, 'reduce_pos_multistock_allowing_negative' ), 99, 2 );

			// 4. JS: allow out-of-stock products when scanning barcodes in POS.
			add_action( 'yith_pos_enqueue_scripts', array( $this, 'enqueue_pos_js_overrides' ), 999 );
		}

		/**
		 * 1. Override REST product response so the POS app sees every product as purchasable.
		 *
		 * The POS React app caps quantity at stock_quantity when manage_stock is true
		 * and backorders_allowed is false. By setting backorders_allowed to true and
		 * stock_status to "instock", the POS allows adding any quantity.
		 *
		 * This only modifies the HTTP response; the database is not changed.
		 */
		public function force_pos_product_purchasable( $response, $product, $request ) {
			if ( empty( $request['yith_pos_request'] ) ) {
				return $response;
			}

			$data = $response->get_data();

			$data['backorders_allowed'] = true;
			$data['backordered']        = false;

			if ( isset( $data['stock_status'] ) && 'outofstock' === $data['stock_status'] ) {
				$data['stock_status'] = 'instock';
			}
			if ( isset( $data['in_stock'] ) ) {
				$data['in_stock'] = true;
			}
			if ( isset( $data['purchasable'] ) && ! $data['purchasable'] ) {
				$data['purchasable'] = true;
			}

			$response->set_data( $data );
			return $response;
		}

		/**
		 * 2. Add "outofstock" to the allowed stock statuses in POS product queries.
		 *
		 * The POS sends yith_pos_stock_status with values like "instock,onbackorder"
		 * which excludes out-of-stock products from search results.
		 */
		public function include_outofstock_in_pos_query( $args, $request ) {
			if ( empty( $request['yith_pos_request'] ) ) {
				return $args;
			}

			if ( ! empty( $args['meta_query'] ) && is_array( $args['meta_query'] ) ) {
				foreach ( $args['meta_query'] as $key => $meta ) {
					if (
						is_array( $meta ) &&
						isset( $meta['key'] ) &&
						'_stock_status' === $meta['key'] &&
						'IN' === ( $meta['compare'] ?? '' ) &&
						is_array( $meta['value'] ) &&
						! in_array( 'outofstock', $meta['value'], true )
					) {
						$args['meta_query'][ $key ]['value'][] = 'outofstock';
					}
				}
			}

			return $args;
		}

		/**
		 * 3. Custom multi-stock reduction that allows store stock to go negative.
		 *
		 * YITH's reduce_stock_levels() only reduces store stock when the current
		 * amount is > 0. This handler removes that check so the stock can go negative.
		 *
		 * Runs at priority 99, before YITH's handler at priority 100. Returns false
		 * to prevent both YITH and WooCommerce from running their own reduction.
		 *
		 * Only activates for POS orders when multi-stock is enabled.
		 */
		public function reduce_pos_multistock_allowing_negative( $can_reduce, $order ) {
			if ( ! $can_reduce ) {
				return $can_reduce;
			}

			if ( ! function_exists( 'yith_pos_is_pos_order' ) || ! yith_pos_is_pos_order( $order ) ) {
				return $can_reduce;
			}

			if ( 'yes' !== get_option( 'yith_pos_multistock_enabled', 'no' ) ) {
				return $can_reduce;
			}

			$store_id = $order->get_meta( '_yith_pos_store' );
			if ( empty( $store_id ) ) {
				return $can_reduce;
			}

			if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) ) {
				return $can_reduce;
			}

			if ( ! apply_filters( 'yith_pos_can_reduce_order_stock', true, $order ) ) {
				return false;
			}

			$stock_mgr = function_exists( 'yith_pos_stock_management' ) ? yith_pos_stock_management() : null;
			if ( ! $stock_mgr ) {
				return $can_reduce;
			}

			$multi_stock_condition = get_option( 'yith_pos_multistock_condition', 'allowed' );
			$changes               = array();

			foreach ( $order->get_items() as $item ) {
				if ( ! $item->is_type( 'line_item' ) ) {
					continue;
				}

				$product            = $item->get_product();
				$item_stock_reduced = $item->get_meta( '_reduced_stock', true );

				if ( $item_stock_reduced || ! $product || ! $product->managing_stock() ) {
					continue;
				}

				$qty       = apply_filters( 'woocommerce_order_item_quantity', $item->get_quantity(), $order, $item );
				$item_name = $product->get_formatted_name();

				$product_id_with_stock = $product->get_stock_managed_by_id();
				if ( $product_id_with_stock !== $product->get_id() ) {
					$product = wc_get_product( $product_id_with_stock );
				}

				$stock_amount = $stock_mgr->get_stock_amount( $product, $store_id );
				$new_stock    = false;
				$reduced_by   = false;

				if ( false !== $stock_amount ) {
					// Store has a stock entry: reduce it even if 0 or negative.
					$new_stock  = $stock_mgr->update_product_stock( $product, $qty, $store_id, $stock_amount, 'decrease' );
					$reduced_by = 'store';
				} elseif ( 'yes' !== $product->get_meta( '_yith_pos_multistock_enabled' ) || 'general' === $multi_stock_condition ) {
					// No store-specific stock: fall back to general WooCommerce stock.
					$new_stock  = wc_update_product_stock( $product, $qty, 'decrease' );
					$reduced_by = 'general';
				}

				if ( is_wp_error( $new_stock ) ) {
					$order->add_order_note(
						sprintf( __( 'Unable to reduce stock for item %s.', 'woocommerce' ), $item_name )
					);
					continue;
				}

				if ( false !== $new_stock ) {
					$item->add_meta_data( '_reduced_stock', $qty, true );

					switch ( $reduced_by ) {
						case 'store':
							$item->add_meta_data( '_yith_pos_reduced_stock_by_store', $store_id, true );
							$item->add_meta_data( '_yith_pos_reduced_stock_by_store_qty', $qty, true );
							break;
						case 'general':
							$item->add_meta_data( '_yith_pos_reduced_stock_by_general', $qty, true );
							break;
					}

					$item->save();

					$changes[] = array(
						'product' => $product,
						'from'    => $new_stock + $qty,
						'to'      => $new_stock,
					);
				}
			}

			if ( $changes ) {
				wc_trigger_stock_change_notifications( $order, $changes );
				do_action( 'yith_pos_reduce_order_stock', $order );
			}

			return false;
		}

		/**
		 * 4. Override YITH POS JavaScript filters that block out-of-stock products.
		 *
		 * The POS React app uses wp.hooks filters to decide whether to allow
		 * adding out-of-stock products when scanning barcodes.
		 */
		public function enqueue_pos_js_overrides() {
			$script = "
				if ( typeof wp !== 'undefined' && wp.hooks && wp.hooks.addFilter ) {
					wp.hooks.addFilter(
						'yith_pos_allow_out_of_stock_products_when_scanning',
						'yith-pos-negative-stock',
						function() { return true; }
					);
					wp.hooks.addFilter(
						'yith_pos_allow_out_of_stock_condition_when_scanning',
						'yith-pos-negative-stock',
						function() { return true; }
					);
				}
			";
			wp_add_inline_script( 'yith-pos-frontend', $script, 'after' );
		}
	}

	add_action( 'plugins_loaded', array( 'YITH_POS_Allow_Negative_Stock', 'init' ), 20 );
}
