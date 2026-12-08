<?php
/**
 * Products without pictures, from the products list.
 *
 * A "Pictures" filter beside the category and type filters: products with
 * no picture at all, variable products with variations that show none of
 * their own, or either. A picture is anything the shop really shows — the
 * main image, the catalogue (card) picture, the gallery, the colour
 * galleries — so a product dressed only through its colour galleries
 * (eden) is not reported as bare. A variation is covered by its own image
 * or by the colour gallery of one of its attribute values.
 *
 * The scan reads ids and a handful of meta keys straight from the tables,
 * once, and is kept for half an hour or until a product is saved.
 *
 * @package OC_Theme
 */

declare( strict_types = 1 );

namespace OC\Theme;

defined( 'ABSPATH' ) || exit;

/**
 * The "Pictures" filter on the products list.
 */
final class Product_Pictures {

	const VAR   = 'oc_pics';
	const CACHE = 'oc_pics_scan2';

	/**
	 * Hook in.
	 */
	public function register(): void {
		if ( ! class_exists( 'WooCommerce' ) || ! is_admin() ) {
			return;
		}

		add_action( 'restrict_manage_posts', array( $this, 'dropdown' ), 20, 1 );
		add_action( 'pre_get_posts', array( $this, 'narrow' ) );

		foreach ( array( 'save_post_product', 'save_post_product_variation', 'woocommerce_update_product', 'woocommerce_save_product_variation', 'deleted_post', 'trashed_post', 'untrashed_post' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'forget' ) );
		}
	}

	/**
	 * Drop the cached scan.
	 */
	public static function forget(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * The filter's choices.
	 *
	 * @return array<string,string>
	 */
	private static function choices(): array {
		return array(
			'none' => __( 'No picture at all', 'oc-theme' ),
			'vars' => __( 'Variations without a picture', 'oc-theme' ),
			'any'  => __( 'Missing a picture (either)', 'oc-theme' ),
		);
	}

	/**
	 * The dropdown, with how many products each choice finds.
	 *
	 * @param string $post_type Post type of the list.
	 */
	public function dropdown( $post_type ): void {
		if ( 'product' !== $post_type ) {
			return;
		}

		$sets = self::scan();
		$now  = isset( $_GET[ self::VAR ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::VAR ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a list filter.

		echo '<select name="' . esc_attr( self::VAR ) . '" id="' . esc_attr( self::VAR ) . '">';
		echo '<option value="">' . esc_html__( 'Pictures: all', 'oc-theme' ) . '</option>';

		foreach ( self::choices() as $key => $label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s (%4$d)</option>',
				esc_attr( $key ),
				selected( $now, $key, false ),
				esc_html( $label ),
				count( $sets[ $key ] )
			);
		}

		echo '</select>';
	}

	/**
	 * Narrow the products list to the chosen set.
	 *
	 * @param \WP_Query $query The query.
	 */
	public function narrow( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) ) {
			return;
		}

		global $pagenow;

		if ( 'edit.php' !== $pagenow ) {
			return;
		}

		$want = isset( $_GET[ self::VAR ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::VAR ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a list filter.

		if ( ! isset( self::choices()[ $want ] ) ) {
			return;
		}

		$ids = self::scan()[ $want ];

		$query->set( 'post__in', $ids ? $ids : array( 0 ) );
	}

	/**
	 * Which products lack pictures: none = nothing to show at all,
	 * vars = the product has a picture but a variation has neither its own
	 * image nor a colour gallery, any = either.
	 *
	 * @return array{none:int[],vars:int[],any:int[]}
	 */
	public static function scan(): array {
		$hit = get_transient( self::CACHE );

		if ( is_array( $hit ) && isset( $hit['none'], $hit['vars'], $hit['any'] ) ) {
			return $hit;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a few columns of the shop's own tables, read once and cached for half an hour.
		$products = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status NOT IN ('trash','auto-draft','inherit')" );

		$meta = $wpdb->get_results(
			"SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m
			JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft','inherit')
			WHERE m.meta_key IN ('_thumbnail_id','_oc_tile_image','_product_image_gallery','_oc_color_galleries')",
			ARRAY_A
		);

		$variations = $wpdb->get_results(
			"SELECT v.ID, v.post_parent FROM {$wpdb->posts} v
			JOIN {$wpdb->posts} p ON p.ID = v.post_parent AND p.post_status NOT IN ('trash','auto-draft','inherit')
			WHERE v.post_type = 'product_variation' AND v.post_status IN ('publish','private')",
			ARRAY_A
		);

		$vmeta = $wpdb->get_results(
			"SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m
			JOIN {$wpdb->posts} v ON v.ID = m.post_id AND v.post_type = 'product_variation' AND v.post_status IN ('publish','private')
			WHERE m.meta_key = '_thumbnail_id' OR m.meta_key LIKE 'attribute\\_%'",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		// Every picture id the products and variations point at, so a
		// deleted attachment does not count as a picture.
		$pics   = array();
		$colour = array();
		$wanted = array();

		foreach ( (array) $meta as $row ) {
			$id = (int) $row['post_id'];

			if ( '_oc_color_galleries' === $row['meta_key'] ) {
				$raw = maybe_unserialize( (string) $row['meta_value'] );

				foreach ( is_array( $raw ) ? $raw : array() as $slug => $entry ) {
					$imgs = array_filter( array_map( 'absint', (array) ( is_array( $entry ) ? ( $entry['imgs'] ?? array() ) : array() ) ) );

					if ( $imgs ) {
						$colour[ $id ][ (string) $slug ] = $imgs;
						$wanted                          = array_merge( $wanted, $imgs );
					}
				}

				continue;
			}

			foreach ( explode( ',', (string) $row['meta_value'] ) as $one ) {
				$one = absint( $one );

				if ( $one > 0 ) {
					$pics[ $id ][] = $one;
					$wanted[]      = $one;
				}
			}
		}

		$vthumb = array();
		$vattrs = array();

		foreach ( (array) $vmeta as $row ) {
			$id = (int) $row['post_id'];

			if ( '_thumbnail_id' === $row['meta_key'] ) {
				$one = absint( $row['meta_value'] );

				if ( $one > 0 ) {
					$vthumb[ $id ] = $one;
					$wanted[]      = $one;
				}
			} elseif ( '' !== (string) $row['meta_value'] ) {
				$vattrs[ $id ][] = sanitize_title( (string) $row['meta_value'] );
			}
		}

		$real = self::attachments( array_values( array_unique( $wanted ) ) );

		// The shop's own "picture coming" placeholder is not a picture.
		unset( $real[ absint( get_option( 'woocommerce_placeholder_image', 0 ) ) ] );
		$any  = static function ( array $ids ) use ( $real ): bool {
			foreach ( $ids as $one ) {
				if ( isset( $real[ $one ] ) ) {
					return true;
				}
			}

			return false;
		};

		$none = array();

		foreach ( $products as $pid ) {
			$pid  = (int) $pid;
			$seen = $any( $pics[ $pid ] ?? array() );

			foreach ( $colour[ $pid ] ?? array() as $imgs ) {
				$seen = $seen || $any( $imgs );
			}

			if ( ! $seen ) {
				$none[] = $pid;
			}
		}

		$vars = array();
		$bare = array_flip( $none );

		foreach ( (array) $variations as $row ) {
			$vid    = (int) $row['ID'];
			$parent = (int) $row['post_parent'];

			// A product with no picture at all is already in "none".
			if ( isset( $bare[ $parent ] ) || ( isset( $vthumb[ $vid ] ) && isset( $real[ $vthumb[ $vid ] ] ) ) ) {
				continue;
			}

			$covered = false;

			foreach ( $vattrs[ $vid ] ?? array() as $slug ) {
				if ( $any( $colour[ $parent ][ $slug ] ?? array() ) ) {
					$covered = true;
					break;
				}
			}

			if ( ! $covered ) {
				$vars[ $parent ] = true;
			}
		}

		$vars = array_map( 'intval', array_keys( $vars ) );
		$out  = array(
			'none' => $none,
			'vars' => $vars,
			'any'  => array_values( array_unique( array_merge( $none, $vars ) ) ),
		);

		set_transient( self::CACHE, $out, 30 * MINUTE_IN_SECONDS );

		return $out;
	}

	/**
	 * Which of these ids are real attachments, as a set (id => true).
	 *
	 * @param int[] $ids Attachment ids.
	 * @return array<int,true>
	 */
	private static function attachments( array $ids ): array {
		global $wpdb;

		$real = array();

		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$in = implode( ',', array_map( 'absint', $chunk ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only, joined above.
			foreach ( (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID IN ({$in})" ) as $id ) {
				$real[ (int) $id ] = true;
			}
		}

		return $real;
	}
}
