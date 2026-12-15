<?php
/**
 * Quick pick: a product with sizes (or any options) chosen and added to the
 * cart from where it stands — Shop the Look's cards — without the trip to
 * the product page. The OC theme has a quick-pick panel of its own and keeps
 * it; everywhere else this one answers.
 *
 * Two WooCommerce ajax endpoints (wc-ajax=…, the storefront's own, outside
 * wp-admin and its page cache), both POST:
 *   oc_blocks_pick      the product's options and which of them can be bought, now
 *   oc_blocks_pick_add  one variation into the cart; answers with the cart's
 *                       fragments, as WooCommerce's own add does
 *   oc_blocks_pick_counts how much of each of the given products the cart holds
 *
 * @package OC_Blocks
 */

declare( strict_types = 1 );

namespace OC\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * The quick pick's back half.
 */
final class Pick {

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'wc_ajax_oc_blocks_pick', array( $this, 'options' ) );
		add_action( 'wc_ajax_oc_blocks_pick_add', array( $this, 'add' ) );
		add_action( 'wc_ajax_oc_blocks_pick_counts', array( $this, 'counts' ) );
	}

	/**
	 * How much of each of these products the cart holds now — the counts on
	 * Shop the Look's cards, set from the cart itself after anything changes
	 * it (a remove in the mini cart included), not added up in the page.
	 */
	public function counts(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the visitor's own cart, read only.
		$ids = isset( $_POST['ids'] ) ? array_slice( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['ids'] ) ) ) ) ), 0, 60 ) : array();
		$out = array_fill_keys( array_map( 'strval', $ids ), 0 );

		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				$id = (string) absint( $item['product_id'] ?? 0 );

				if ( isset( $out[ $id ] ) ) {
					$out[ $id ] += (float) ( $item['quantity'] ?? 0 );
				}
			}
		}

		wp_send_json_success( array( 'counts' => $out ) );
	}

	/**
	 * Does this site use the quick pick? Not under the OC theme, whose own
	 * panel answers the same buttons.
	 */
	public static function on(): bool {
		return class_exists( 'WooCommerce' ) && ! Host::is_oc();
	}

	/**
	 * A variable product a visitor may buy, or null.
	 *
	 * @param int $id Product id.
	 */
	private static function product( int $id ): ?\WC_Product_Variable {
		$product = $id > 0 ? wc_get_product( $id ) : null;

		if ( ! $product instanceof \WC_Product_Variable || 'publish' !== $product->get_status() || ! $product->is_visible() ) {
			return null;
		}

		return $product;
	}

	/**
	 * The product's options, each with its label and values in the shop's
	 * own order, and its variations with what each one is and whether it can
	 * be bought. A size that has sold out is in the list and marked so: the
	 * window shows it, struck through, rather than hiding that it exists.
	 */
	public function options(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public, read-only: what is for sale.
		$product = self::product( isset( $_POST['product'] ) ? absint( $_POST['product'] ) : 0 );

		if ( ! $product ) {
			wp_send_json_error( array(), 404 );
		}

		$attrs = array();

		foreach ( $product->get_variation_attributes() as $name => $values ) {
			$values = array_map( 'strval', (array) $values );
			$opts   = array();

			if ( taxonomy_exists( (string) $name ) ) {
				// The terms in the order the shop gave them (the attribute's
				// own ordering — custom, by name or by id).
				foreach ( wc_get_product_terms( $product->get_id(), (string) $name, array( 'fields' => 'all' ) ) as $term ) {
					if ( in_array( $term->slug, $values, true ) ) {
						$opts[] = array(
							'v' => $term->slug,
							'l' => $term->name,
						);
					}
				}
			} else {
				foreach ( $values as $value ) {
					$opts[] = array(
						'v' => $value,
						'l' => $value,
					);
				}
			}

			$attrs[] = array(
				'key'   => 'attribute_' . sanitize_title( (string) $name ),
				'label' => wc_attribute_label( (string) $name, $product ),
				'opts'  => $opts,
			);
		}

		$keys = array_column( $attrs, 'key' );
		$vars = array();

		foreach ( $product->get_children() as $child ) {
			$variation = wc_get_product( $child );

			if ( ! $variation instanceof \WC_Product_Variation || 'publish' !== $variation->get_status() ) {
				continue;
			}

			$vars[] = array(
				'id' => $variation->get_id(),
				'a'  => array_intersect_key( $variation->get_variation_attributes(), array_flip( $keys ) ),
				'in' => $variation->is_purchasable() && $variation->is_in_stock(),
				'p'  => $variation->get_price_html(),
			);
		}

		$image = $product->get_image_id() ? (string) wp_get_attachment_image_url( (int) $product->get_image_id(), 'woocommerce_thumbnail' ) : '';

		wp_send_json_success(
			array(
				'id'    => $product->get_id(),
				'name'  => $product->get_name(),
				'price' => $product->get_price_html(),
				'img'   => $image,
				'url'   => (string) $product->get_permalink(),
				'attrs' => $attrs,
				'vars'  => $vars,
			)
		);
	}

	/**
	 * One variation into the cart. Its options come from the variation
	 * itself; one it leaves open ("any size") comes from the visitor's
	 * choice, checked against the product's own values. WooCommerce's own
	 * validation runs, and its answer is its own: the cart's fragments.
	 */
	public function add(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the storefront's add to cart, like WooCommerce's own (no nonce: a cached page cannot carry one).
		$product = self::product( isset( $_POST['product'] ) ? absint( $_POST['product'] ) : 0 );
		$vid     = isset( $_POST['variation'] ) ? absint( $_POST['variation'] ) : 0;
		$posted  = isset( $_POST['attrs'] ) && is_array( $_POST['attrs'] ) ? map_deep( wp_unslash( $_POST['attrs'] ), 'sanitize_title' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_title on every value.
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$variation = $vid > 0 ? wc_get_product( $vid ) : null;

		if ( ! $product || ! $variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $product->get_id() ) {
			wp_send_json_error( array( 'msg' => __( 'This option is no longer available.', 'oc-blocks' ) ) );
		}

		$allowed = array();

		foreach ( $product->get_variation_attributes() as $name => $values ) {
			$allowed[ 'attribute_' . sanitize_title( (string) $name ) ] = array_map( 'strval', (array) $values );
		}

		// The product's own options only: a variation can carry the
		// attributes of an older setup (empty values under names the product
		// no longer has), and those are no choice of anyone's.
		$own   = $variation->get_variation_attributes();
		$attrs = array();

		foreach ( $allowed as $key => $values ) {
			$value = (string) ( $own[ $key ] ?? '' );

			if ( '' === $value ) {
				$value = (string) ( $posted[ $key ] ?? '' );

				if ( '' === $value || ! in_array( $value, $values, true ) ) {
					wp_send_json_error( array( 'msg' => __( 'Choose every option first.', 'oc-blocks' ) ) );
				}
			}

			$attrs[ $key ] = $value;
		}

		$id     = $product->get_id();
		$passed = (bool) apply_filters( 'woocommerce_add_to_cart_validation', true, $id, 1, $vid, $attrs );

		if ( $passed && false !== WC()->cart->add_to_cart( $id, 1, $vid, $attrs ) ) {
			do_action( 'woocommerce_ajax_added_to_cart', $id );
			\WC_AJAX::get_refreshed_fragments(); // Answers and ends the request.
		}

		$why = array();

		foreach ( wc_get_notices( 'error' ) as $notice ) {
			$why[] = wp_strip_all_tags( (string) ( is_array( $notice ) ? ( $notice['notice'] ?? '' ) : $notice ) );
		}

		wc_clear_notices();

		wp_send_json_error( array( 'msg' => '' !== implode( ' ', $why ) ? implode( ' ', $why ) : __( 'Could not add it to the cart.', 'oc-blocks' ) ) );
	}
}
