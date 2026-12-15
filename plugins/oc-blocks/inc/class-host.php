<?php
/**
 * OC Blocks on a theme that is not OC's.
 *
 * Under the OC theme the composer leans on it: its design tokens colour
 * the sections, its page wrapper lets a section run edge to edge, its
 * cards carry the subgrid a product slider counts on. Any other theme has
 * none of that, so this class supplies what is missing — and stays silent
 * where the OC theme is active, which already does all of it.
 *
 *   - the page width: inside the theme's content column by default, or
 *     the "OC Blocks — full width" template (the theme's header and
 *     footer, no title, no sidebar), or the old edge-to-edge breakout;
 *   - the colours and corners, from Settings → OC Blocks;
 *   - body classes the stylesheet reads (ocb-host-other, ocb-contained,
 *     ocb-full).
 *
 * @package OC_Blocks
 */

declare( strict_types = 1 );

namespace OC\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * The host theme's stand-in.
 */
final class Host {

	/**
	 * Settings option.
	 */
	public const OPTION = 'oc_blocks_host';

	/**
	 * The plugin's own page template (a key, not a theme file).
	 */
	public const TEMPLATE = 'oc-blocks-full-width.php';

	/**
	 * Settings page slug.
	 */
	public const PAGE = 'oc-blocks-settings';

	/**
	 * The template of the first categories-only layout (0.3.329). Pages
	 * that already chose it keep working: it reads as the standard page
	 * with the cart closed. It is no longer offered.
	 */
	public const TEMPLATE_LEGACY = 'oc-blocks-deliz-cats.php';

	/**
	 * Deliz: a page's own choice of cart display ('open' | 'closed';
	 * empty follows the site setting).
	 */
	public const CART_META = '_ocb_cart';

	/**
	 * Deliz's "desktop settings" field group (where the cart display field is
	 * drawn) and the hidden group that registers the field for saving.
	 */
	public const DELIZ_DESKTOP_GROUP = 'group_site_settings_desktop';
	public const SETTINGS_GROUP      = 'group_ocb_deliz_cart';

	/**
	 * The theme's content column, measured on the site, per page template:
	 * array( template => array( 'w' => column px, 'vw' => screen px ) ).
	 */
	public const COLS = 'oc_blocks_cols';

	/**
	 * The one tips bar shown atop every category listing on Deliz:
	 * array( 'page_id' => int, 'uid' => string ).
	 */
	public const GLOBAL_TIPS = 'oc_blocks_global_tips';

	/**
	 * Is the OC theme carrying the composer?
	 */
	public static function is_oc(): bool {
		return defined( 'OC_THEME_VERSION' );
	}

	/**
	 * What a shop gets before it has chosen anything.
	 *
	 * @return array<string,string>
	 */
	public static function defaults(): array {
		return array(
			'width'   => 'contained',
			'title'   => 'hide',
			'primary' => '',
			'ink'     => '',
			'surface' => '',
			'radius'  => '',
			'btn_r'   => '',
		);
	}

	/**
	 * The settings, cleaned.
	 *
	 * @return array<string,string>
	 */
	public static function settings(): array {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$out = self::defaults();

		if ( isset( $raw['width'] ) && in_array( (string) $raw['width'], array( 'contained', 'full' ), true ) ) {
			$out['width'] = (string) $raw['width'];
		}

		if ( isset( $raw['title'] ) && in_array( (string) $raw['title'], array( 'hide', 'show' ), true ) ) {
			$out['title'] = (string) $raw['title'];
		}

		foreach ( array( 'primary', 'ink', 'surface' ) as $key ) {
			$out[ $key ] = (string) sanitize_hex_color( (string) ( $raw[ $key ] ?? '' ) );
		}

		foreach ( array( 'radius', 'btn_r' ) as $key ) {
			$v           = trim( (string) ( $raw[ $key ] ?? '' ) );
			$out[ $key ] = '' === $v ? '' : (string) min( 60, absint( $v ) );
		}

		return $out;
	}

	/**
	 * Hook in — only where the OC theme is not.
	 */
	public function register(): void {
		if ( self::is_oc() ) {
			return;
		}

		add_filter( 'body_class', array( $this, 'body_class' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'tokens' ), 20 );

		foreach ( Render::composable_types() as $type ) {
			add_filter( 'theme_' . $type . '_templates', array( $this, 'templates' ) );
		}

		add_filter( 'template_include', array( $this, 'template' ), 99 );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_oc_blocks_host_save', array( $this, 'save' ) );
		add_action( 'admin_post_oc_blocks_template', array( $this, 'switch_template' ) );
		add_action( 'wp_footer', array( $this, 'measure' ), 99 );
		add_action( 'wp_ajax_oc_blocks_col', array( $this, 'save_col' ) );

		if ( self::is_deliz() ) {
			add_filter( 'oc_blocks_product_cards', array( $this, 'deliz_cards' ) );
			add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'deliz_count_fragment' ) );
			add_action( 'acf/init', array( $this, 'deliz_settings' ) );
			add_action( 'oc_header_icons', array( $this, 'deliz_header_cart' ) );
			add_action( 'wp_enqueue_scripts', array( $this, 'deliz_assets' ), 30 );
			add_action( 'wp_footer', array( $this, 'deliz_footer' ), 5 );
			add_filter( 'deliz_critical_extract_js_classes', array( $this, 'deliz_js_classes' ) );
			add_action( 'deliz_short_slot_category_top', array( $this, 'deliz_tips' ) );
		}
	}

	/**
	 * The tips bar a composer page lent to every category listing, printed
	 * in the place Deliz keeps under the category's title (the shop on the
	 * home page too). Deliz wraps it, and leaves the place out when nothing
	 * is printed.
	 *
	 * @param \WP_Term|null $term The category, or null on the home page.
	 */
	public function deliz_tips( $term = null ): void {
		unset( $term );

		$at   = get_option( self::GLOBAL_TIPS );
		$page = is_array( $at ) ? absint( $at['page_id'] ?? 0 ) : 0;

		if ( ! $page || 'publish' !== get_post_status( $page ) ) {
			return;
		}

		foreach ( Registry::sections( $page ) as $section ) {
			if ( 'tips' === (string) ( $section['type'] ?? '' ) && (string) ( $section[ Registry::UID ] ?? '' ) === (string) ( $at['uid'] ?? '' ) ) {
				if ( ! empty( $section['global'] ) && ! empty( $section['on'] ) ) {
					echo Render::tips_alone( $section ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
				}

				return;
			}
		}
	}

	/**
	 * Forget the cached listings — the home page and every category — when
	 * the bar they all carry changed.
	 */
	public static function forget_listings(): void {
		$urls  = array( home_url( '/' ) );
		$terms = taxonomy_exists( 'product_cat' ) ? get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 300,
			)
		) : array();

		foreach ( is_array( $terms ) ? $terms : array() as $one ) {
			$link = get_term_link( $one );

			if ( is_string( $link ) ) {
				$urls[] = $link;
			}
		}

		Render::forget_urls( $urls );
	}

	/**
	 * Deliz paints its first frame from the rules its page's own classes
	 * need, and fetches the full stylesheets (ours too) only after load.
	 * What our script builds once the page is there — the banner's dots and
	 * pause button, the quiet copies, the states it lights — has no class in
	 * the page yet, so until the late file arrived the dots stood as plain
	 * grey theme buttons. These are named for the first frame.
	 *
	 * @param mixed $classes The theme's list.
	 * @return string[]
	 */
	public function deliz_js_classes( $classes ): array {
		return array_merge(
			(array) $classes,
			array(
				'ocb-dots__dot',
				'ocb-dots__pp',
				'ocpp',
				'ocpp__p',
				'ocpp__g',
				'ocpp--corner',
				'ocpp--clean',
				'ocpp--inline',
				'ocpp--top',
				'ocb-cats__pp',
				'ocb-mq__pp',
				'ocb-ico__dots',
				'is-on',
				'is-built',
				'is-live',
				'is-leave',
				'is-paused',
				'is-ready',
				'is-in',
				'is-off',
				'is-open',
				'is-closing',
				'ocb--in-now',
				'ocb--still',
				'ocb-anim',
				'oc-shelf-empty',
			)
		);
	}

	/**
	 * The count on the cart button of the categories-only layout follows
	 * the cart the way Deliz's own panel does: through WooCommerce's
	 * fragments, on every add, remove and change of quantity.
	 *
	 * @param array<string,string> $fragments Fragments.
	 * @return array<string,string>
	 */
	public function deliz_count_fragment( $fragments ): array {
		$fragments = (array) $fragments;

		$fragments['.ocb-dz-cartbtn__n'] = self::cart_count_html();
		$fragments['.ocb-dz-cartbtn__t'] = self::cart_total_html();

		return $fragments;
	}

	/**
	 * How many lines the cart has — products, not units. A product sold by
	 * weight sits in the cart as 0.4 (kg), and a sum of quantities, cut to a
	 * whole number, said 0 for a cart that held it. A bundle's own items
	 * ride inside their bundle's line and are not counted again.
	 */
	public static function cart_lines(): int {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0;
		}

		$lines = 0;

		foreach ( WC()->cart->get_cart() as $item ) {
			if ( empty( $item['bundled_by'] ) && empty( $item['composite_parent'] ) ) {
				++$lines;
			}
		}

		return $lines;
	}

	/**
	 * The badge with the cart's line count (hidden while the cart is empty).
	 */
	private static function cart_count_html(): string {
		$lines = self::cart_lines();

		return '<span class="ocb-dz-cartbtn__n"' . ( $lines > 0 ? '' : ' hidden' ) . '>' . esc_html( (string) $lines ) . '</span>';
	}

	/**
	 * The cart's total — the products, before delivery — in small letters
	 * under the button's words (hidden while the cart is empty).
	 */
	private static function cart_total_html(): string {
		$total = function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ? (string) WC()->cart->get_cart_subtotal() : '';

		// Isolated the way WooCommerce wraps its own prices (wc_price's <bdi>):
		// on a right-to-left page the subtotal, which comes without it, put a
		// "left, with a space" symbol on the right of the number.
		return '<span class="ocb-dz-cartbtn__t"' . ( '' === $total ? ' hidden' : '' ) . '>' . ( '' === $total ? '' : '<bdi>' . wp_kses_post( $total ) . '</bdi>' ) . '</span>';
	}

	/**
	 * The site's cart display on a wide screen: 'open_all' (categories and
	 * cart on the sides everywhere — how Deliz shows a page by itself),
	 * 'open_home' (the same, but the home page runs wide with the cart
	 * behind a button in the header) or 'closed' (the cart behind that
	 * button everywhere). Set under הגדרות אתר, in the cart and checkout
	 * area.
	 */
	public static function cart_mode(): string {
		$mode = function_exists( 'get_field' ) ? (string) get_field( 'ocb_cart_mode', 'option' ) : '';

		return in_array( $mode, array( 'open_home', 'closed' ), true ) ? $mode : 'open_all';
	}

	/**
	 * Is the cart closed (a drawer opened from the header) on this page as it
	 * first loads?
	 */
	public static function cart_closed(): bool {
		$views = self::cart_views();

		return self::in_shop_view() ? $views['shop'] : $views['page'];
	}

	/**
	 * Deliz serves a category address (/cat/…) from the front page, and a
	 * click in its category menu switches the same page over to the products:
	 * that is the shop view, as against the page's own content.
	 */
	public static function in_shop_view(): bool {
		return is_front_page() && '' !== (string) get_query_var( 'mp_cat', '' );
	}

	/**
	 * Whether the cart is closed in each of the two views a Deliz page can
	 * show. A page's own choice speaks for the page's own content only; the
	 * shop view (the front page showing a category) follows the site: the
	 * home page may run wide while the shop beside it keeps the cart open.
	 *
	 * @return array{page:bool,shop:bool}
	 */
	public static function cart_views(): array {
		if ( ! self::is_deliz() ) {
			return array(
				'page' => false,
				'shop' => false,
			);
		}

		$mode = self::cart_mode();
		$page = 'closed' === $mode || ( 'open_home' === $mode && is_front_page() );
		$shop = 'closed' === $mode;
		$id   = (int) get_queried_object_id();

		if ( $id > 0 && is_singular() ) {
			if ( self::TEMPLATE_LEGACY === get_page_template_slug( $id ) ) {
				return array(
					'page' => true,
					'shop' => true,
				);
			}

			$own = (string) get_post_meta( $id, self::CART_META, true );

			if ( 'closed' === $own ) {
				$page = true;
			} elseif ( 'open' === $own ) {
				$page = false;
			}
		}

		// The shop view always follows the site. Any Deliz page carries it —
		// a category chosen from the menu on "About" opens in place, in the
		// same page — so a page that closed its own cart closed it for every
		// category opened from there too.
		return array(
			'page' => $page,
			'shop' => $shop,
		);
	}

	/**
	 * The settings box under הגדרות אתר, right after "הגדרות קופה".
	 */
	public function deliz_settings(): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}

		$field = array(
			'key'           => 'field_ocb_cart_mode',
			'label'         => __( 'How the cart is shown on a wide screen', 'oc-blocks' ),
			'name'          => 'ocb_cart_mode',
			'type'          => 'radio',
			'layout'        => 'vertical',
			'default_value' => 'open_all',
			'instructions'  => __( 'Does not touch phones. A single page can choose differently: in the OC Blocks composer, "Page layout".', 'oc-blocks' ),
			'choices'       => array(
				'open_all'  => __( 'Categories and cart on the sides, on every page — the home page too', 'oc-blocks' ),
				'open_home' => __( 'Categories and cart on the sides — but the home page itself runs full width, with a cart button in the header (the cart opens beside the categories)', 'oc-blocks' ),
				'closed'    => __( 'Cart closed on every page: a button in the header opens it', 'oc-blocks' ),
			),
		);

		// The field is registered in a group that is never shown, so that ACF
		// can find it by key when the page is saved; where it is drawn is
		// decided below. A field added to a stored group by a local
		// registration would hide the group's own fields, so it is added to the
		// list the screen draws instead.
		acf_add_local_field_group(
			array(
				'key'      => self::SETTINGS_GROUP,
				'title'    => __( 'Cart display (desktop)', 'oc-blocks' ),
				'location' => array(),
				'fields'   => array( array_merge( $field, array( 'parent' => self::SETTINGS_GROUP ) ) ),
			)
		);

		// The value is stored from the request as well: the drawn field is not one
		// of the stored group's own, and ACF is not relied on to save it (it has
		// checked the nonce before it fires this action).
		add_action(
			'acf/save_post',
			static function ( $post_id ): void {
				if ( 'options' !== $post_id || ! current_user_can( 'manage_options' ) ) {
					return;
				}

				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- ACF verifies the nonce before acf/save_post.
				$mode = isset( $_POST['acf']['field_ocb_cart_mode'] ) ? sanitize_key( wp_unslash( $_POST['acf']['field_ocb_cart_mode'] ) ) : '';

				if ( in_array( $mode, array( 'open_all', 'open_home', 'closed' ), true ) ) {
					update_option( 'options_ocb_cart_mode', $mode );
					update_option( '_options_ocb_cart_mode', 'field_ocb_cart_mode' );
				}
			},
			20
		);

		add_filter(
			'acf/load_fields',
			static function ( $fields, $group ) use ( $field ) {
				if ( ! is_array( $fields ) || ! isset( $group['key'] ) || self::DELIZ_DESKTOP_GROUP !== $group['key'] || ! is_admin() ) {
					return $fields;
				}

				$out   = array();
				$added = false;

				foreach ( $fields as $f ) {
					$out[] = $f;

					// After the main header's last field (the logo position), where the
					// cart button lives.
					if ( ! $added && isset( $f['key'] ) && 'field_logo_position' === $f['key'] ) {
						$out[] = array(
							'key'    => 'field_ocb_cart_head',
							'label'  => __( 'Cart display', 'oc-blocks' ),
							'name'   => '',
							'type'   => 'message',
							'prefix' => 'acf',
							'parent' => self::DELIZ_DESKTOP_GROUP,
						);
						$out[] = array_merge(
							$field,
							array(
								'prefix' => 'acf',
								'parent' => self::DELIZ_DESKTOP_GROUP,
							)
						);
						$added = true;
					}
				}

				return $out;
			},
			10,
			2
		);
	}

	/**
	 * The cart button in Deliz's header, through the theme's own icons hook:
	 * the first thing in the header's left box, so it stands to the left of
	 * the sign-in button. Shown on a wide screen where the cart is closed.
	 */
	public function deliz_header_cart(): void {
		?>
		<button type="button" class="ocb-dz-cartbtn" data-ocb-dz-cart aria-expanded="false" aria-controls="ed-float-cart">
			<span class="ocb-dz-cartbtn__w">
				<span><?php esc_html_e( 'My cart', 'oc-blocks' ); ?></span>
				<?php echo self::cart_total_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped. ?>
			</span>
			<?php echo self::cart_count_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped. ?>
		</button>
		<?php
	}

	/**
	 * The header button's and the drawer's stylesheet (and the corner of
	 * the newsletter field), on every page of a Deliz site. A few KB, so it
	 * goes into the page itself rather than a request that blocks the paint.
	 */
	public function deliz_assets(): void {
		$css = (string) file_get_contents( OC_BLOCKS_DIR . oc_blocks_asset( 'assets/deliz.css' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		wp_register_style( 'oc-blocks-deliz', false, array(), OC_BLOCKS_VERSION );
		wp_enqueue_style( 'oc-blocks-deliz' );
		wp_add_inline_style( 'oc-blocks-deliz', $css );
	}

	/**
	 * Where the cart is a drawer: the dimmed backdrop, and the little script
	 * that opens and closes it. Deliz's own drawer toggles the same body
	 * class on a phone; here it is the header button that does.
	 */
	public function deliz_footer(): void {
		$views = self::cart_views();

		if ( ! $views['page'] && ! $views['shop'] ) {
			return;
		}

		?>
		<div class="ocb-dz-backdrop" data-ocb-dz-cart></div>
		<button type="button" class="ocb-dz-cartfab" data-ocb-dz-cart aria-expanded="false" aria-controls="ed-float-cart" aria-label="<?php esc_attr_e( 'My cart', 'oc-blocks' ); ?>">
			<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9h18l-1.7 9.2a2 2 0 0 1-2 1.8H6.7a2 2 0 0 1-2-1.8L3 9zM8 9l3-5M16 9l-3-5"/></svg>
			<?php echo self::cart_total_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped. ?>
			<?php echo self::cart_count_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped. ?>
		</button>
		<?php

		wp_print_inline_script_tag(
			'( function () {' .
			'function set( open ) {' .
			'document.body.classList.toggle( "basket-open", open );' .
			'document.querySelectorAll( ".ocb-dz-cartbtn, .ocb-dz-cartfab" ).forEach( function ( b ) { b.setAttribute( "aria-expanded", open ? "true" : "false" ); } );' .
			'}' .
			'document.addEventListener( "click", function ( e ) {' .
			'if ( e.target.closest( "[data-ocb-dz-cart]" ) ) { e.preventDefault(); set( ! document.body.classList.contains( "basket-open" ) ); }' .
			'} );' .
			'document.addEventListener( "keydown", function ( e ) {' .
			'if ( "Escape" === e.key && document.body.classList.contains( "basket-open" ) ) { set( false ); }' .
			'} );' .
			'var hd = document.querySelector( ".site-header" );' .
			// The home page and the shop view it turns into can differ: follow the
			// layer Deliz shows.
			( $views['page'] !== $views['shop']
				? 'var wrap = document.querySelector( ".ed-page-products-wrap" );' .
					'function view() {' .
					'var closed = wrap.hidden ? ' . wp_json_encode( $views['page'] ) . ' : ' . wp_json_encode( $views['shop'] ) . ';' .
					'document.body.classList.toggle( "ocb-cart-closed", closed );' .
					'if ( ! closed ) { set( false ); }' .
					'}' .
					'if ( wrap ) { new MutationObserver( view ).observe( wrap, { attributes: true, attributeFilter: [ "hidden" ] } ); view(); }'
				: '' ) .
			'function float() { document.body.classList.toggle( "ocb-cart-float", !! hd && hd.getBoundingClientRect().bottom < 0 ); }' .
			'window.addEventListener( "scroll", float, { passive: true } );' .
			'float();' .
			'}() );'
		);
	}

	/* ------------------------------------------------------- host themes */

	/**
	 * The kinds of post whose cards the host theme draws itself — Deliz's
	 * recipes, with their own card and grid. A posts section may hand its
	 * cards to the theme, so a recipe on the front page looks exactly like
	 * one on the recipes page.
	 *
	 * @return string[]
	 */
	public static function theme_card_types(): array {
		if ( self::is_deliz() && post_type_exists( 'deliz_recipe' ) && '' !== locate_template( 'template-parts/recipe/card.php' ) ) {
			return array( 'deliz_recipe' );
		}

		return array();
	}

	/**
	 * The theme's own cards for these posts, in the theme's own grid (its
	 * cards-per-row and card style settings). Empty when the theme has no
	 * cards of its own for this kind.
	 *
	 * @param string     $type  Post type.
	 * @param \WP_Post[] $posts The posts.
	 */
	public static function theme_cards( string $type, array $posts ): string {
		if ( ! in_array( $type, self::theme_card_types(), true ) || empty( $posts ) ) {
			return '';
		}

		$per   = function_exists( 'deliz_recipes_per_row' ) ? (string) deliz_recipes_per_row() : '3';
		$style = function_exists( 'deliz_recipes_card_style' ) ? (string) deliz_recipes_card_style() : 'classic';

		self::theme_card_assets();

		ob_start();

		foreach ( $posts as $one ) {
			$GLOBALS['post'] = $one; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the theme's card template reads the loop's post.
			setup_postdata( $one );
			get_template_part( 'template-parts/recipe/card' );
		}

		wp_reset_postdata();

		return '<div class="deliz-recipes-grid deliz-recipes-grid--' . esc_attr( $per ) . ' deliz-recipes-grid--' . esc_attr( $style ) . '">' . (string) ob_get_clean() . '</div>';
	}

	/**
	 * The stylesheet the theme's recipe cards wear. Deliz loads it only on
	 * its recipe pages; a composed page with recipe cards asks for it too.
	 */
	public static function theme_card_assets(): void {
		if ( ! self::is_deliz() || wp_style_is( 'deliz-recipes', 'enqueued' ) ) {
			return;
		}

		$rel = function_exists( 'deliz_asset_min' ) ? (string) deliz_asset_min( 'assets/css/recipes.css' ) : 'assets/css/recipes.css';

		if ( ! file_exists( get_template_directory() . '/' . $rel ) ) {
			return;
		}

		wp_enqueue_style(
			'deliz-recipes',
			get_template_directory_uri() . '/' . $rel,
			array(),
			(string) filemtime( get_template_directory() . '/' . $rel )
		);
	}

	/**
	 * Is the host Deliz (OC's restaurant theme)?
	 */
	public static function is_deliz(): bool {
		return 0 === strpos( (string) get_template(), 'deliz' );
	}

	/**
	 * The picture Deliz's categories menu shows beside a category (an ACF
	 * image on the menu item, "menu_item_icon"), for a category that has no
	 * picture of its own. A shop builds that menu first and seldom fills in
	 * the category's own image, so without this a categories section on a
	 * Deliz site stood as a row of grey circles beside a menu full of
	 * pictures. Read once per request.
	 *
	 * @param int $term_id Category.
	 */
	public static function deliz_cat_icon( int $term_id ): int {
		static $map = null;

		if ( null === $map ) {
			$map  = array();
			$menu = wp_get_nav_menu_object( (string) apply_filters( 'ed_default_menu_name', 'תפריט קטגוריות' ) );
			$rows = $menu ? wp_get_nav_menu_items( $menu->term_id ) : array();

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$item = (int) $row->ID;
				$term = absint( get_post_meta( $item, '_menu_item_object_id', true ) );

				if ( 'product_cat' !== (string) get_post_meta( $item, '_menu_item_object', true ) || isset( $map[ $term ] ) ) {
					continue;
				}

				// ACF keeps an image as its attachment id; an address is
				// what an older field setup left behind.
				$raw = get_post_meta( $item, 'menu_item_icon', true );
				$id  = is_numeric( $raw ) ? absint( $raw ) : ( is_string( $raw ) && '' !== $raw ? attachment_url_to_postid( $raw ) : 0 );

				if ( $id > 0 ) {
					$map[ $term ] = $id;
				}
			}
		}

		return (int) ( $map[ $term_id ] ?? 0 );
	}

	/**
	 * Deliz draws its product cards (white, a soft shadow, centred words)
	 * only inside its own products box. Its brands page reaches the same
	 * look with the box's classes and data-ed-no-menu-products, which
	 * tells its script this is not the box a category loads into — the
	 * same here, so a products section shows Deliz's cards exactly.
	 *
	 * @param string $cards The products loop.
	 */
	public function deliz_cards( $cards ): string {
		return '<div class="ed-mp-products-wrap ocb-hostcards"><div class="ed-mp__products" data-ed-no-menu-products="1">' . (string) $cards . '</div></div>';
	}

	/* -------------------------------------------------- the column width */

	/**
	 * The key a page's measurement is kept under: its template.
	 *
	 * @param int $page_id Page.
	 */
	private static function col_key( int $page_id ): string {
		$slug = (string) get_page_template_slug( $page_id );

		return sanitize_key( '' === $slug ? 'default' : $slug );
	}

	/**
	 * The column a page's sections stand in, as last measured on the site
	 * (empty until an editor has opened a page on that template).
	 *
	 * @param int $page_id Page.
	 * @return array<string,int>
	 */
	public static function col( int $page_id ): array {
		if ( self::is_oc() || $page_id < 1 ) {
			return array();
		}

		$all = get_option( self::COLS, array() );
		$one = is_array( $all ) ? ( $all[ self::col_key( $page_id ) ] ?? null ) : null;

		if ( ! is_array( $one ) || empty( $one['w'] ) ) {
			return array();
		}

		return array(
			'w'  => (int) $one['w'],
			'vw' => (int) ( $one['vw'] ?? 0 ),
		);
	}

	/**
	 * On a composed page an editor is looking at, at desktop width: measure
	 * the column the sections stand in, for the composer's preview. Only
	 * for editors — a visitor's browser never sends anything.
	 */
	public function measure(): void {
		$id = (int) get_queried_object_id();

		if ( ! is_page() || $id < 1 || ! Render::is_composed( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return;
		}

		$was = self::col( $id );
		$cfg = array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'oc_blocks_col' ),
			'page'  => $id,
			'w'     => (int) ( $was['w'] ?? 0 ),
			'vw'    => (int) ( $was['vw'] ?? 0 ),
		);
		?>
		<script>
		( function ( cfg ) {
			window.addEventListener( 'load', function () {
				var box = document.querySelector( '.oc-compose' );
				var vw = window.innerWidth;
				var w = box ? Math.round( box.getBoundingClientRect().width ) : 0;

				if ( vw < 1100 || w < 200 || ( Math.abs( w - cfg.w ) < 4 && vw === cfg.vw ) ) {
					return;
				}

				var body = new FormData();
				body.append( 'action', 'oc_blocks_col' );
				body.append( 'nonce', cfg.nonce );
				body.append( 'page', cfg.page );
				body.append( 'w', w );
				body.append( 'vw', vw );
				fetch( cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' } ).catch( function () {} );
			} );
		}( <?php echo wp_json_encode( $cfg ); ?> ) );
		</script>
		<?php
	}

	/**
	 * Keep a measurement.
	 */
	public function save_col(): void {
		check_ajax_referer( 'oc_blocks_col', 'nonce' );

		$id = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 0;

		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array(), 403 );
		}

		$w  = isset( $_POST['w'] ) ? absint( $_POST['w'] ) : 0;
		$vw = isset( $_POST['vw'] ) ? absint( $_POST['vw'] ) : 0;

		if ( $w < 200 || $vw < 1100 || $w > $vw ) {
			wp_send_json_error( array(), 400 );
		}

		$all = get_option( self::COLS, array() );
		$all = is_array( $all ) ? $all : array();

		$all[ self::col_key( $id ) ] = array(
			'w'  => min( 4000, $w ),
			'vw' => min( 4000, $vw ),
		);

		update_option( self::COLS, $all, false );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------- front */

	/**
	 * Does the current page use the full-width template?
	 */
	private static function full_template(): bool {
		$id = (int) get_queried_object_id();

		return $id > 0 && is_singular() && self::TEMPLATE === get_page_template_slug( $id );
	}

	/**
	 * The classes the stylesheet reads — none under the OC theme. The
	 * composer's preview frame asks for them too: it is a document of its
	 * own, and without them a host theme's product grid rules would reach
	 * the sections there the way they never do on the page.
	 *
	 * @return array<int,string>
	 */
	public static function classes(): array {
		if ( self::is_oc() ) {
			return array();
		}

		$out = array( 'ocb-host-other' );

		if ( self::full_template() ) {
			$out[] = 'ocb-full';
		} elseif ( 'contained' === self::settings()['width'] ) {
			$out[] = 'ocb-contained';
		}

		if ( self::cart_closed() ) {
			$out[] = 'ocb-cart-closed';
		}

		// A page built with the composer opens with its own sections — the
		// theme's page title above them ("Home") is noise. Kept in the page
		// for screen readers and search engines, only not drawn.
		if ( 'hide' === self::settings()['title'] ) {
			$out[] = 'ocb-no-title';
		}

		return $out;
	}

	/**
	 * Classes the stylesheet reads.
	 *
	 * @param array<int,string> $classes Body classes.
	 * @return array<int,string>
	 */
	public function body_class( array $classes ): array {
		return array_merge( $classes, self::classes() );
	}

	/**
	 * Does the template this page is drawn with leave its content out?
	 *
	 * Some themes give the home page a template of their own that prints
	 * the theme's sliders and product boxes and never the page's content —
	 * there the sections are saved, shown in the preview, and missing from
	 * the page. Read from the template file itself: a file that neither
	 * prints the content nor hands off to another file (a template part,
	 * an include) cannot be showing it. Block themes are left alone; their
	 * templates are blocks, not files to read.
	 *
	 * @param int $page_id Page.
	 */
	public static function hides_content( int $page_id ): bool {
		if ( self::is_oc() || $page_id < 1 || wp_is_block_theme() ) {
			return false;
		}

		$slug = (string) get_page_template_slug( $page_id );

		if ( self::TEMPLATE === $slug || self::TEMPLATE_LEGACY === $slug ) {
			return false;
		}

		$file = '';

		if ( (int) get_option( 'page_on_front' ) === $page_id && 'page' === get_option( 'show_on_front' ) ) {
			$file = (string) locate_template( 'front-page.php' );
		}

		if ( '' === $file && '' !== $slug && 'default' !== $slug ) {
			$file = (string) locate_template( $slug );
		}

		if ( '' === $file ) {
			return ! self::shows_content( (string) locate_template( array( 'page.php', 'singular.php', 'index.php' ) ) );
		}

		return ! self::shows_content( $file );
	}

	/**
	 * Would the theme's plain page template show this page's content? (The
	 * way back offered when a page's own template does not.)
	 *
	 * Not on a front page whose theme has a front-page.php: WordPress draws
	 * the front page with that file whatever template the page names, so the
	 * standard page cannot help there unless that file prints the content
	 * itself. A shop whose home is built from the theme's own fields (ACF
	 * rows, sliders) was offered "the theme's standard page", chose it, and
	 * still saw no sections; only the full-width template, which the plugin
	 * draws itself, gets past that file.
	 *
	 * @param int $page_id Page (0: any page).
	 */
	public static function standard_shows_content( int $page_id = 0 ): bool {
		if ( $page_id > 0 && (int) get_option( 'page_on_front' ) === $page_id && 'page' === get_option( 'show_on_front' ) ) {
			$front = (string) locate_template( 'front-page.php' );

			if ( '' !== $front ) {
				return self::shows_content( $front );
			}
		}

		return self::shows_content( (string) locate_template( array( 'page.php', 'singular.php', 'index.php' ) ) );
	}

	/**
	 * Does a template file print the content, or might it (it hands off)?
	 *
	 * @param string $file Template file.
	 */
	private static function shows_content( string $file ): bool {
		if ( '' === $file || ! is_readable( $file ) ) {
			return true;
		}

		$src = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local theme file, read to look at, not to run.

		return (bool) preg_match( '/the_content|get_template_part|woocommerce_content|locate_template|load_template|\b(?:include|require)(?:_once)?\b/', $src );
	}

	/**
	 * The shop's colours and corners, as the tokens the sections read. A
	 * value left empty is not printed, so the stylesheet's fallback (or the
	 * theme's own variable, if it happens to define one) stands.
	 */
	public function tokens(): void {
		if ( ! wp_style_is( 'oc-blocks', 'enqueued' ) ) {
			return;
		}

		$s   = self::settings();
		$css = '';

		if ( '' !== $s['primary'] ) {
			$css .= '--oc-primary:' . $s['primary'] . ';--oc-cta:' . $s['primary'] . ';';
		}

		if ( '' !== $s['ink'] ) {
			$css .= '--oc-ink:' . $s['ink'] . ';';
		}

		if ( '' !== $s['surface'] ) {
			$css .= '--oc-surface:' . $s['surface'] . ';';
		}

		if ( '' !== $s['radius'] ) {
			$css .= '--oc-radius:' . $s['radius'] . 'px;';
		}

		if ( '' !== $s['btn_r'] ) {
			$css .= '--oc-cta-r:' . $s['btn_r'] . 'px;';
		}

		if ( '' !== $css ) {
			wp_add_inline_style( 'oc-blocks', ':root{' . $css . '}' );
		}
	}

	/**
	 * The template in the page's Template menu.
	 *
	 * @param array<string,string> $templates Templates.
	 * @return array<string,string>
	 */
	public function templates( $templates ): array {
		$templates                   = (array) $templates;
		$templates[ self::TEMPLATE ] = __( 'OC Blocks — full width', 'oc-blocks' );

		return $templates;
	}

	/**
	 * The plugin's template for a page that chose it.
	 *
	 * @param string $template Template file.
	 */
	public function template( $template ): string {
		if ( self::full_template() ) {
			return OC_BLOCKS_DIR . 'templates/full-width.php';
		}

		$id = (int) get_queried_object_id();

		if ( $id > 0 && is_singular() && self::TEMPLATE_LEGACY === get_page_template_slug( $id ) ) {
			$std = (string) locate_template( array( 'page.php' ) );

			return '' !== $std ? $std : (string) $template;
		}

		return (string) $template;
	}

	/* ------------------------------------------------------------- admin */

	/**
	 * Settings → OC Blocks.
	 */
	public function menu(): void {
		add_options_page(
			__( 'OC Blocks', 'oc-blocks' ),
			__( 'OC Blocks', 'oc-blocks' ),
			'manage_options',
			self::PAGE,
			array( $this, 'screen' )
		);
	}

	/**
	 * Save.
	 */
	public function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'oc-blocks' ) );
		}

		check_admin_referer( 'oc_blocks_host_save' );

		$in = isset( $_POST['ocb'] ) && is_array( $_POST['ocb'] ) ? map_deep( wp_unslash( $_POST['ocb'] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by map_deep.

		update_option( self::OPTION, $in, false );
		update_option( self::OPTION, self::settings(), false );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::PAGE,
					'ocb_saved' => 1,
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * The composer's "this template leaves the content out" notice, one
	 * click from a template that shows it.
	 */
	public function switch_template(): void {
		$page_id = isset( $_GET['page_id'] ) ? absint( $_GET['page_id'] ) : 0;
		$to      = isset( $_GET['to'] ) ? sanitize_key( wp_unslash( $_GET['to'] ) ) : '';

		if ( ! $page_id || ! current_user_can( 'edit_post', $page_id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'oc-blocks' ) );
		}

		check_admin_referer( 'oc_blocks_template_' . $page_id );

		update_post_meta( $page_id, '_wp_page_template', 'full' === $to ? self::TEMPLATE : 'default' );

		// Deliz: the page's own choice of cart display.
		if ( 'open' === $to || 'closed' === $to ) {
			update_post_meta( $page_id, self::CART_META, $to );
		} elseif ( 'auto' === $to ) {
			delete_post_meta( $page_id, self::CART_META );
		}

		wp_safe_redirect( Editor::url( $page_id ) );
		exit;
	}

	/**
	 * The page's layout for the composer: which one it has, the way to the
	 * others, and — when its template leaves the content out — the warning.
	 * Empty under the OC theme, which has one layout of its own.
	 *
	 * @param int $page_id Page.
	 * @return array<string,string>
	 */
	public static function notice( int $page_id ): array {
		if ( self::is_oc() || $page_id < 1 ) {
			return array();
		}

		// A raw URL, not wp_nonce_url(): that one is escaped for HTML
		// (&amp;), and handed to the script as an href it reached the server
		// as "amp;page_id" — no page, so "Not allowed".
		$go = static function ( string $to ) use ( $page_id ): string {
			return add_query_arg(
				array(
					'action'   => 'oc_blocks_template',
					'page_id'  => $page_id,
					'to'       => $to,
					'_wpnonce' => wp_create_nonce( 'oc_blocks_template_' . $page_id ),
				),
				admin_url( 'admin-post.php' )
			);
		};

		$slug = (string) get_page_template_slug( $page_id );
		$now  = 'other';
		$opts = array();

		if ( self::TEMPLATE === $slug ) {
			$now = 'full';
		} elseif ( self::is_deliz() && self::TEMPLATE_LEGACY === $slug ) {
			$now = 'closed';
		} elseif ( '' === $slug || 'default' === $slug ) {
			$now = 'std';
		}

		if ( self::is_deliz() ) {
			if ( 'std' === $now || 'closed' === $now ) {
				$own = (string) get_post_meta( $page_id, self::CART_META, true );
				$now = in_array( $own, array( 'open', 'closed' ), true ) ? $own : ( 'closed' === $now ? 'closed' : 'auto' );
			}

			if ( self::standard_shows_content( $page_id ) ) {
				$opts[] = array(
					'key'   => 'auto',
					'url'   => $go( 'auto' ),
					'label' => __( 'Standard page — the cart as the site setting says', 'oc-blocks' ),
				);
				$opts[] = array(
					'key'   => 'open',
					'url'   => $go( 'open' ),
					'label' => __( 'Standard page — categories and cart on the sides', 'oc-blocks' ),
				);
				$opts[] = array(
					'key'   => 'closed',
					'url'   => $go( 'closed' ),
					'label' => __( 'Standard page — cart closed (a button in the header)', 'oc-blocks' ),
				);
			}

			$opts[] = array(
				'key'   => 'full',
				'url'   => $go( 'full' ),
				'label' => __( 'OC Blocks — full width', 'oc-blocks' ),
			);
		} else {
			if ( self::standard_shows_content( $page_id ) ) {
				$opts[] = array(
					'key'   => 'std',
					'url'   => $go( 'default' ),
					'label' => __( 'The theme\'s standard page (with its menus and cart)', 'oc-blocks' ),
				);
			}

			$opts[] = array(
				'key'   => 'full',
				'url'   => $go( 'full' ),
				'label' => __( 'OC Blocks — full width', 'oc-blocks' ),
			);
		}

		$other = '';

		// The page stands on a layout the menu does not offer — a front page
		// the theme draws with its own front-page.php. Named as what it is,
		// so the menu does not seem to say "full width" while it is not.
		if ( 'other' !== $now && ! in_array( $now, array_column( $opts, 'key' ), true ) ) {
			$now   = 'other';
			$other = __( 'The theme\'s home page', 'oc-blocks' );
		} elseif ( 'other' === $now ) {
			$names = wp_get_theme()->get_page_templates( get_post( $page_id ) );
			$other = (string) ( $names[ $slug ] ?? $slug );
		}

		return array(
			'text'   => self::hides_content( $page_id ) ? __( 'The template this page uses does not show the page content — the sections below will not appear on the site. Choose a template that shows them:', 'oc-blocks' ) : '',
			'label'  => __( 'Page layout', 'oc-blocks' ),
			'now'    => $now,
			'opts'   => $opts,
			'otherT' => $other,
		);
	}

	/**
	 * The screen.
	 */
	public function screen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$s = self::settings();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'OC Blocks', 'oc-blocks' ); ?></h1>
			<?php if ( isset( $_GET['ocb_saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display flag. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Saved.', 'oc-blocks' ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="oc_blocks_host_save">
				<?php wp_nonce_field( 'oc_blocks_host_save' ); ?>

				<h2><?php esc_html_e( 'Page width', 'oc-blocks' ); ?></h2>
				<p>
					<label><input type="radio" name="ocb[width]" value="contained" <?php checked( 'contained', $s['width'] ); ?>> <?php esc_html_e( 'Inside the theme\'s content area (safe with any theme, sidebars included)', 'oc-blocks' ); ?></label><br>
					<label><input type="radio" name="ocb[width]" value="full" <?php checked( 'full', $s['width'] ); ?>> <?php esc_html_e( 'Edge to edge of the screen (for themes with one centred content column)', 'oc-blocks' ); ?></label>
				</p>
				<p class="description"><?php esc_html_e( 'For a page that should run edge to edge with no title, choose the "OC Blocks — full width" template on that page: the theme\'s header and footer stay, the page title and sidebars go.', 'oc-blocks' ); ?></p>

				<h2><?php esc_html_e( 'Page title', 'oc-blocks' ); ?></h2>
				<p>
					<label><input type="radio" name="ocb[title]" value="hide" <?php checked( 'hide', $s['title'] ); ?>> <?php esc_html_e( 'Hide the theme\'s page title on pages built with OC Blocks', 'oc-blocks' ); ?></label><br>
					<label><input type="radio" name="ocb[title]" value="show" <?php checked( 'show', $s['title'] ); ?>> <?php esc_html_e( 'Show it', 'oc-blocks' ); ?></label>
				</p>

				<h2><?php esc_html_e( 'Colours and corners', 'oc-blocks' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Left empty, each one keeps the sections\' neutral default.', 'oc-blocks' ); ?></p>
				<table class="form-table" role="presentation">
					<?php
					$rows = array(
						'primary' => __( 'Brand colour (buttons, accents)', 'oc-blocks' ),
						'ink'     => __( 'Text colour', 'oc-blocks' ),
						'surface' => __( 'Section background', 'oc-blocks' ),
					);

					foreach ( $rows as $key => $label ) :
						?>
						<tr>
							<th scope="row"><label for="ocb-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
							<td><input type="text" id="ocb-<?php echo esc_attr( $key ); ?>" name="ocb[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $s[ $key ] ); ?>" placeholder="#000000" pattern="#[0-9a-fA-F]{3,6}" class="regular-text" style="inline-size:9em"></td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<th scope="row"><label for="ocb-radius"><?php esc_html_e( 'Corner of pictures and boxes (px)', 'oc-blocks' ); ?></label></th>
						<td><input type="number" min="0" max="60" id="ocb-radius" name="ocb[radius]" value="<?php echo esc_attr( $s['radius'] ); ?>" style="inline-size:6em"></td>
					</tr>
					<tr>
						<th scope="row"><label for="ocb-btn"><?php esc_html_e( 'Corner of buttons (px)', 'oc-blocks' ); ?></label></th>
						<td><input type="number" min="0" max="60" id="ocb-btn" name="ocb[btn_r]" value="<?php echo esc_attr( $s['btn_r'] ); ?>" style="inline-size:6em"></td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
