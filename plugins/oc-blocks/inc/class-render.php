<?php
/**
 * Front rendering: sections into HTML, assets only where they are needed.
 *
 * A composed page replaces its own content with its sections. Rendering is
 * plain server HTML — no builder runtime travels to the visitor, and the
 * only JavaScript is the small shared behaviour file (sliders, entrances,
 * the marquee), written once for every block.
 *
 * @package OC_Blocks
 */

declare( strict_types = 1 );

namespace OC\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Sections on the page.
 */
final class Render {

	/**
	 * Which of a category's products a shelf shows.
	 *
	 * @var string[]
	 */
	const PICKS = array( 'new', 'order', 'sales', 'viewed', 'sale', 'manual' );

	/**
	 * The cookie that remembers the products a visitor viewed.
	 */
	const VIEWED = 'ocb_viewed';

	/**
	 * True while rendering the page's first visible section — its hero
	 * image is the likely LCP and deserves fetchpriority over lazy.
	 *
	 * @var bool
	 */
	private static $first_section = false;

	/**
	 * A transparent pixel: what a banner shown on one device only hands the
	 * other device instead of its picture, so the hidden banner costs nothing.
	 */
	private const BLANK = 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';

	/**
	 * Index of the section being rendered, for blocks that need to name
	 * themselves back to the server (the contact form).
	 *
	 * @var int
	 */
	private static $at = -1;

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'the_content', array( $this, 'compose' ), 9 );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		add_action( 'wp_head', array( $this, 'preload_hero' ), 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'integration_assets' ), 15 );

		// Deferred shelves (recently-viewed, catalogue sliders): filled in
		// after load so the page itself stays cacheable.
		add_action( 'wp_ajax_oc_shelf', array( $this, 'ajax_shelf' ) );
		add_action( 'wp_ajax_nopriv_oc_shelf', array( $this, 'ajax_shelf' ) );
		add_action( 'wp_footer', array( $this, 'viewed_tracker' ), 99 );

		// A category may nominate a composed page as its lobby, shown above
		// the products: "the women's front page" is just another page.
		add_action( 'product_cat_edit_form_fields', array( $this, 'lobby_field' ), 15 );
		add_action( 'edited_product_cat', array( $this, 'save_lobby' ) );
		add_action( 'woocommerce_archive_description', array( $this, 'lobby' ), 5 );

		add_action( 'save_post', array( $this, 'flush' ) );

		// Category edits change what the categories block and product sliders
		// show (e.g. a new card image), so they must turn the cache too.
		add_action( 'edited_product_cat', array( $this, 'flush' ) );
		add_action( 'edited_category', array( $this, 'flush' ) );
		add_action( 'wp_update_nav_menu', array( $this, 'flush' ) );

		// So does a picture changing underneath a page that already names it.
		// Converting the library to WebP rewrites every address a block had
		// cached, and without this the composed markup goes on asking for the
		// .png for a whole day while the file it points at is the old one.
		// This one is a filter, not an action: it must hand the metadata
		// back untouched, or every attachment it passes through is emptied.
		add_filter( 'wp_update_attachment_metadata', array( $this, 'flush_media' ), 10, 2 );
		add_action( 'delete_attachment', array( $this, 'flush' ) );

		// And a shop setting that is printed into the markup — the currency
		// and how a price is written. Moving the symbol to the other side
		// changed the product page at once and left the home page's slider
		// saying it the old way for a day.
		add_action( 'updated_option', array( $this, 'flush_setting' ), 10, 1 );

		// And a product changing under a shelf: back in stock, a new price,
		// a new picture. WooCommerce writes a stock change straight to the
		// product's data, without the save a page cache or this cache hears
		// of — a product put back in stock went on wearing its "out of
		// stock" label in the home page's slider.
		add_action( 'woocommerce_update_product', array( $this, 'product_changed' ) );
		add_action( 'woocommerce_product_set_stock_status', array( $this, 'product_changed' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( $this, 'product_changed' ) );
	}

	/**
	 * A product changed: turn the cache, and once the request is done ask
	 * the page cache to forget every composed page. Once per request,
	 * however many products an import or a bulk edit touches.
	 */
	public function product_changed(): void {
		static $done = false;

		if ( $done ) {
			return;
		}

		$done = true;
		$this->flush();
		add_action( 'shutdown', array( __CLASS__, 'forget_composed' ) );
	}

	/**
	 * Ask the page cache to forget every page that has sections.
	 */
	public static function forget_composed(): void {
		$ids = get_posts(
			array(
				'post_type'   => 'any',
				'post_status' => 'publish',
				'numberposts' => 100,
				'fields'      => 'ids',
				'meta_key'    => Registry::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a bounded lookup after a product change.
			)
		);

		foreach ( array_map( 'intval', $ids ) as $id ) {
			self::forget_page( $id );
		}
	}

	/**
	 * Turn the cache for the settings whose value is baked into a page.
	 *
	 * @param string $option Option name.
	 */
	public function flush_setting( $option ): void {
		static $watched = array(
			'woocommerce_currency',
			'woocommerce_currency_pos',
			'woocommerce_price_thousand_sep',
			'woocommerce_price_decimal_sep',
			'woocommerce_price_num_decimals',
			'woocommerce_calc_taxes',
			'woocommerce_tax_display_shop',
			'woocommerce_prices_include_tax',
		);

		// Anything saved in the Customizer arrives as one theme_mods_* option:
		// card ratio, card height, gallery sizes — all of it printed into the
		// composed markup or the tokens around it.
		if ( in_array( (string) $option, $watched, true ) || 0 === strpos( (string) $option, 'theme_mods_' ) ) {
			$this->flush();
		}
	}

	/**
	 * Turn the cache when a picture is rebuilt, and change nothing else.
	 *
	 * @param mixed $data Attachment metadata, returned untouched.
	 * @param int   $id   Attachment id.
	 * @return mixed The metadata exactly as it arrived.
	 */
	public function flush_media( $data, $id = 0 ) {
		unset( $id );

		$this->flush();

		return $data;
	}

	/**
	 * A class on the body of a composed page — the hero is the title there,
	 * so the theme's own heading and breadcrumb step aside (see blocks.css).
	 *
	 * @param array<int,string> $classes Body classes.
	 * @return array<int,string>
	 */
	public function body_class( array $classes ): array {
		// Only a composed PAGE takes over its title/breadcrumb — a post keeps
		// its heading, and a product keeps its whole layout (the sections land
		// inside the description).
		if ( is_page() && self::is_composed( (int) get_queried_object_id() ) ) {
			$classes[] = 'oc-composed';
		}

		return $classes;
	}

	/**
	 * Whether a page was built with the composer.
	 *
	 * @param int $page_id Page id.
	 */
	public static function is_composed( int $page_id ): bool {
		$raw = get_post_meta( $page_id, Registry::META, true );

		return is_array( $raw ) && ! empty( $raw );
	}

	/**
	 * The post types the composer may build. Pages, posts and products —
	 * a product's sections take over its full description (the_content).
	 *
	 * @return array<int,string>
	 */
	public static function composable_types(): array {
		return array_values( (array) apply_filters( 'oc_blocks_post_types', array( 'page', 'post', 'product' ) ) );
	}

	/**
	 * A composed page shows its sections in place of its content.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public function compose( $content ) {
		// A composed page must never compose itself from inside itself.
		// WordPress runs the content filter for other reasons while a page
		// is being built — an excerpt with no hand-written text is made by
		// filtering the post's content — and the loop still points at the
		// page, so without this guard the page draws the page draws the
		// page until PHP gives up.
		static $composing = false;

		if ( $composing || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$page_id = get_the_ID();

		if ( ! $page_id
			|| ! in_array( get_post_type( $page_id ), self::composable_types(), true )
			|| ! self::is_composed( (int) $page_id ) ) {
			return $content;
		}

		$composing = true;
		$html      = self::page_html( (int) $page_id );
		$composing = false;

		// wpautop runs right after this (priority 10) and treats a linked
		// slide — an <a> at the top level — as a line of text: it wrapped
		// the slides in <p> and closed them in the wrong places, which
		// broke the banner's markup and its accessibility tree. Composed
		// markup is finished HTML; hold wpautop off for this one run and
		// hand it back for whatever content the page filters next.
		if ( false !== has_filter( 'the_content', 'wpautop' ) ) {
			remove_filter( 'the_content', 'wpautop' );
			add_filter( 'the_content', array( __CLASS__, 'restore_autop' ), 11 );
		}

		return $html;
	}

	/**
	 * Puts wpautop back after a composed run (see compose()).
	 *
	 * @param string $content The content, untouched.
	 * @return string
	 */
	public static function restore_autop( $content ) {
		remove_filter( 'the_content', array( __CLASS__, 'restore_autop' ), 11 );
		add_filter( 'the_content', 'wpautop' );

		return $content;
	}

	/**
	 * A page's sections, rendered and cached.
	 *
	 * @param int $page_id Page id.
	 * @return string
	 */
	public static function page_html( int $page_id ): string {
		// One cache per language: the sections carry their translations, so
		// the page /en/ serves is not the page / serves.
		$key    = 'oc_compose_' . $page_id . '_' . determine_locale() . '_' . self::version();
		$cached = get_transient( $key );

		if ( is_string( $cached ) ) {
			return self::personalise( $cached );
		}

		$html = self::sections_html( Registry::sections( $page_id ) );

		set_transient( $key, $html, DAY_IN_SECONDS );

		return self::personalise( $html );
	}

	/**
	 * What the cached HTML must never carry, added per request: a signed-in
	 * visitor's own name, phone and email in the contact form. The form
	 * marks the inputs (`data-ocb-me`) and the values ride in here, after
	 * the shared cache.
	 *
	 * @param string $html Composed page.
	 */
	private static function personalise( string $html ): string {
		if ( false === strpos( $html, 'data-ocb-me="' ) ) {
			return $html;
		}

		$me = self::visitor();

		if ( empty( $me ) ) {
			return $html;
		}

		return (string) preg_replace_callback(
			'/data-ocb-me="(name|phone|email)"/',
			static function ( array $m ) use ( $me ): string {
				$value = (string) ( $me[ $m[1] ] ?? '' );

				return '' === $value ? '' : 'value="' . esc_attr( $value ) . '"';
			},
			$html
		);
	}

	/**
	 * Deploys and edits both start a fresh cache generation.
	 */
	private static function version(): string {
		// The plugin's version belongs in here as well as this file's own
		// timestamp. Keyed on the timestamp alone, anything that changes what
		// a block says without changing THIS file leaves a day of cached
		// markup saying the old thing — a translation, most obviously, which
		// is how a Hebrew site went on reading "Chapter 1 of 2".
		return (string) get_option( 'oc_blocks_ver', 0 )
			. '-' . ( defined( 'OC_BLOCKS_VERSION' ) ? OC_BLOCKS_VERSION : '0' )
			. '-' . (string) filemtime( __FILE__ );
	}

	/**
	 * Saving a composed page turns the cache generation.
	 */
	public function flush(): void {
		update_option( 'oc_blocks_ver', (int) get_option( 'oc_blocks_ver', 0 ) + 1, false );
	}

	/**
	 * Sections into HTML.
	 *
	 * @param array<int,array<string,mixed>> $sections Sections.
	 * @return string
	 */
	public static function sections_html( array $sections ): string {
		$out = '';

		foreach ( array_values( $sections ) as $at => $section ) {
			if ( empty( $section['on'] ) ) {
				continue;
			}

			self::$first_section = ( '' === $out );
			self::$at            = $at;

			$inner = self::block( $section );

			if ( '' === trim( $inner ) ) {
				continue;
			}

			$out .= self::wrap( $section, $inner, $at );
		}

		return '' === $out ? '' : '<div class="oc-compose">' . $out . '</div>';
	}

	/**
	 * The shell around one section: width, background, spacing, entrance.
	 *
	 * @param array<string,mixed> $s     Section.
	 * @param string              $inner Block HTML.
	 * @param int                 $at    The section's index, printed as data-ocb-n; -1 leaves it off.
	 * @return string
	 */
	private static function wrap( array $s, string $inner, int $at = -1 ): string {
		$type    = (string) $s['type'];
		$classes = array(
			'ocb',
			'ocb--' . sanitize_html_class( $type ),
			'ocb--w-' . sanitize_html_class( (string) $s['w'] ),
			'ocb--pt-' . sanitize_html_class( (string) $s['pt'] ),
			'ocb--pb-' . sanitize_html_class( (string) $s['pb'] ),
			'ocb--dev-' . sanitize_html_class( (string) $s['dev'] ),
		);

		// An entrance animation is for a section scrolled into view. The
		// page's first section is in view before anything runs, and a
		// fade on it only holds the largest paint back until the script
		// has loaded and the fade has finished — measured at three
		// seconds of LCP on a phone.
		if ( 'none' !== $s['enter'] && ! self::$first_section ) {
			$classes[] = 'ocb--in-' . sanitize_html_class( (string) $s['enter'] );
		}

		$style = '';

		if ( 'custom' === $s['w'] ) {
			$style .= '--ocb-w:' . absint( $s['wpx'] ) . 'px;';
		}

		// A phone may lay the section out otherwise: its own width and
		// spacing, each following the desktop until it is set.
		$shell = Registry::shell();
		$wm    = (string) ( $s['wm'] ?? '' );
		$wm    = isset( $shell['wm']['choices'][ $wm ] ) ? $wm : '';
		$wpxm  = absint( $s['wpxm'] ?? 0 );

		if ( '' === $wm && $wpxm > 0 && 'custom' === $s['w'] ) {
			$wm = 'custom';
		}

		if ( '' !== $wm && ( $wm !== $s['w'] || 'custom' === $wm ) ) {
			$classes[] = 'ocb--mw-' . $wm;

			if ( 'custom' === $wm ) {
				$style .= '--ocb-wm:' . ( $wpxm > 0 ? $wpxm : absint( $s['wpx'] ) ) . 'px;';
			}
		}

		foreach ( array( 'pt', 'pb' ) as $side ) {
			$own = (string) ( $s[ $side . 'm' ] ?? '' );

			if ( '' !== $own && isset( $shell[ $side ]['choices'][ $own ] ) && $own !== (string) $s[ $side ] ) {
				$classes[] = 'ocb--m' . $side . '-' . sanitize_html_class( $own );
			}
		}

		// The section's own text colour, set beside its background.
		if ( '' !== (string) ( $s['ink'] ?? '' ) ) {
			$style    .= '--ocb-ink:' . $s['ink'] . ';';
			$classes[] = 'ocb--ink';
		}

		$bg = '';

		switch ( (string) $s['bg'] ) {
			case 'color':
				if ( '' !== $s['bg1'] ) {
					$style    .= '--ocb-bg:' . $s['bg1'] . ';';
					$classes[] = 'ocb--bg';
				}
				break;

			case 'gradient':
				if ( '' !== $s['bg1'] && '' !== $s['bg2'] ) {
					$style    .= '--ocb-bg:linear-gradient(' . absint( $s['bga'] ) . 'deg,' . $s['bg1'] . ',' . $s['bg2'] . ');';
					$classes[] = 'ocb--bg';
				}
				break;

			case 'image':
				$url = $s['bgimg'] > 0 ? (string) wp_get_attachment_image_url( (int) $s['bgimg'], 'full' ) : '';

				if ( '' !== $url ) {
					$bg = '<div class="ocb__bg" style="background-image:url(' . esc_url( $url ) . ')"></div>';
				}
				break;

			case 'video':
				if ( '' !== $s['bgvid'] ) {
					$bg = '<div class="ocb__bg"><video src="' . esc_url( (string) $s['bgvid'] ) . '" autoplay muted loop playsinline preload="metadata"></video></div>';
				}
				break;
		}

		if ( '' !== $bg && $s['overlay'] > 0 ) {
			$bg .= '<div class="ocb__shade" style="opacity:' . ( absint( $s['overlay'] ) / 100 ) . '"></div>';
		}

		return '<section class="' . esc_attr( implode( ' ', $classes ) ) . '"'
			. ( $at < 0 ? '' : ' data-ocb-n="' . $at . '"' )
			. ( empty( $s[ Registry::UID ] ) ? '' : ' data-ocb-uid="' . esc_attr( (string) $s[ Registry::UID ] ) . '"' )
			. ( '' === $style ? '' : ' style="' . esc_attr( $style ) . '"' ) . '>'
			. $bg
			. '<div class="ocb__in">' . $inner . '</div>'
			. '</section>';
	}

	/**
	 * One block's inner HTML, by type.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function block( array $s ): string {
		switch ( (string) $s['type'] ) {
			case 'hero':
				return self::hero( $s );
			case 'content':
				return self::content( $s );
			case 'products':
				return self::products( $s );
			case 'categories':
				return self::categories( $s );
			case 'marquee':
				return self::marquee( $s );
			case 'brands':
				return self::brands( $s );
			case 'posts':
				return self::posts( $s );
			case 'look':
				return self::look( $s );
			case 'media':
				return self::media( $s );
			case 'scrolly':
				return self::scrolly( $s );
			case 'story':
				return self::story( $s );
			case 'reviews':
				return self::reviews( $s );
			case 'faq':
				return self::faq( $s );
			case 'tips':
				return self::tips( $s );
			case 'tiles':
				return self::tiles( $s );
			case 'logos':
				return self::logos( $s );
			case 'news':
				return self::news( $s );
			case 'countdown':
				return self::countdown( $s );
			case 'branches':
				return self::branches( $s );
			case 'contact':
				return self::contact( $s );
			case 'icons':
				return self::icons( $s );
			case 'code':
				return self::code( $s );
		}

		/**
		 * Markup for a section type this class does not know.
		 *
		 * @param string              $html Markup.
		 * @param array<string,mixed> $s    Section.
		 */
		return (string) apply_filters( 'oc_blocks_html', '', $s );
	}

	/**
	 * A shared heading over a shelf.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function heading( array $s ): string {
		$text = trim( (string) ( $s['heading'] ?? '' ) );

		$tag = Registry::heading_tag( $s );

		return '' === $text ? '' : '<' . $tag . ' class="ocb__title">' . esc_html( $text ) . '</' . $tag . '>';
	}

	/**
	 * A `sizes` string for a card in a row of N: what share of the window
	 * the picture really covers, phone and desktop apart. Slider layouts
	 * pass the peek count, which is what a card measures there too.
	 *
	 * @param int $cols  Columns on a wide screen.
	 * @param int $mcols Columns on a phone (a slider counts its peek).
	 */
	private static function slot_sizes( int $cols, int $mcols ): string {
		$cols  = max( 1, $cols );
		$mcols = max( 1, $mcols );

		return '(max-width: 782px) ' . round( 100 / $mcols ) . 'vw, ' . round( 100 / $cols ) . 'vw';
	}

	/*
	 * ------------------------------------------------------------- blocks
	 */

	/**
	 * Banner / slider. The pictures travel in the strip; the words and the
	 * clock live in an overlay of their own, one set per slide, entering
	 * with a small rise instead of scrolling along.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function hero( array $s ): string {
		$slides = array();
		$sets   = array();
		$rows   = self::hero_rows( (array) $s['slides'] );
		$htag   = Registry::heading_tag( $s, array( 'h2', 'h3', 'p' ) );
		// Plain words wear the heading's look in a div: the banner's own
		// rules for <p> (the line under the heading) would reach a <p>.
		$htag = 'p' === $htag ? 'div' : $htag;

		// How the slides stand: one at a time (the classic banner), one
		// with the next peeking in from the side, or — on a desktop — one
		// in the middle with its neighbours dimmed on either side. Any
		// layout but the classic one carries each slide's words inside
		// the slide itself, since they travel with it.
		$layd = in_array( (string) ( $s['layd'] ?? 'one' ), array( 'peek', 'center' ), true ) ? (string) $s['layd'] : 'one';
		$laym = 'peek' === (string) ( $s['laym'] ?? 'one' ) ? 'peek' : 'one';
		$deck = count( $rows ) > 1 && ( 'one' !== $layd || 'one' !== $laym );

		$mb = 'bottom' === (string) ( $s['mtext'] ?? 'over' );

		// Neighbours in view leave no room for a crossfade.
		if ( $deck ) {
			$s['effect'] = 'slide';
		}

		foreach ( $rows as $slide ) {
			$media  = '';
			$arrive = '';

			// How this slide's picture meets the banner — set per slide,
			// since every picture has its own shape. Fills: covers the
			// banner and trims what does not fit. Edge to edge: always the
			// full width, never a side trimmed; only top or bottom give way.
			// Whole: nothing trimmed at all. A banner saved before the
			// choice moved to the slide keeps its old banner-wide one.
			$fit = (string) ( $slide['fit'] ?? '' );
			$fit = '' !== $fit ? $fit : ( 'contain' === (string) ( $s['fit'] ?? '' ) ? 'contain' : 'cover' );
			$fit = in_array( $fit, array( 'cover', 'width', 'contain' ), true ) ? $fit : 'cover';
			$fy  = isset( $slide['fy'] ) && '' !== (string) $slide['fy'] ? max( 0, min( 100, (int) $slide['fy'] ) ) : 50;

			// Phones may sit the picture otherwise — a wide desktop picture
			// in a narrow, taller frame. "As on the desktop" follows it.
			$fitm = (string) ( $slide['fitm'] ?? 'same' );
			$same = ! in_array( $fitm, array( 'cover', 'width', 'contain' ), true );
			$fitm = $same ? $fit : $fitm;
			$fym  = $same ? $fy : ( isset( $slide['fym'] ) && '' !== (string) $slide['fym'] ? max( 0, min( 100, (int) $slide['fym'] ) ) : 50 );

			$fbg = (string) ( $slide['fbg'] ?? '' );
			$fbg = '' !== $fbg ? $fbg : ( 'cover' !== $fit || 'cover' !== $fitm ? (string) ( $s['fitbg'] ?? '' ) : '' );

			if ( '' !== $slide['vid'] ) {
				// A poster is the banner's first paint: without one the
				// browser shows nothing until enough of the film has
				// arrived to decode a frame, and on a phone that is the
				// page's largest paint arriving many seconds late.
				$poster = absint( $slide['poster'] ?? 0 ) > 0 ? (string) wp_get_attachment_image_url( (int) $slide['poster'], 'full' ) : '';
				$media  = '<video src="' . esc_url( (string) $slide['vid'] ) . '"' . ( '' === $poster ? '' : ' poster="' . esc_url( $poster ) . '"' ) . ' autoplay muted loop playsinline preload="metadata"></video>';
			} elseif ( $slide['img'] > 0 ) {
				$meta = wp_get_attachment_image_src( (int) $slide['img'], 'full' );
				$dsk  = is_array( $meta ) ? (string) $meta[0] : '';

				if ( '' === $dsk ) {
					continue;
				}

				// Responsive candidates, so a phone never pays for the
				// desktop original; the first slide of the page's first
				// section is the LCP and asks for priority.
				$set  = (string) wp_get_attachment_image_srcset( (int) $slide['img'], 'full' );
				$dims = ' width="' . absint( $meta[1] ) . '" height="' . absint( $meta[2] ) . '"';
				$lcp  = self::$first_section && 0 === count( $slides );

				$mob     = '';
				$mob_set = '';

				if ( $slide['imgm'] > 0 ) {
					$mob     = (string) wp_get_attachment_image_url( (int) $slide['imgm'], 'large' );
					$mob_set = (string) wp_get_attachment_image_srcset( (int) $slide['imgm'], 'full' );
				}

				// The first picture fades in the moment it has arrived — the
				// way things further down the page appear as they scroll into
				// view — instead of popping in whole. The handler rides on the
				// element itself, so it works before any script has loaded
				// and costs the largest paint nothing but the first frame.
				$arrive = 0 === count( $slides )
					? ' onload="this.closest(\'.ocb-hero__media\').classList.add(\'is-ready\')" onerror="this.closest(\'.ocb-hero__media\').classList.add(\'is-ready\')"'
					: '';

				// Slides after the first stand a screen's width to the side,
				// which a browser counts as "nearly visible": lazy or not,
				// their pictures were fetched alongside the first one and on
				// a phone line took half its bandwidth during the largest
				// paint. So they carry their addresses in data attributes and
				// the script hands them over once the page has loaded (or
				// the moment the strip is asked to turn).
				$later = count( $slides ) > 0;
				$src_a = $later ? 'data-ocb-src' : 'src';
				$set_a = $later ? 'data-ocb-srcset' : 'srcset';

				// A banner for one device only is hidden on the other by CSS,
				// and a browser fetches a hidden picture all the same — the
				// first one with priority, during the page's largest paint.
				// The other device is handed a blank pixel instead.
				$dev   = (string) ( $s['dev'] ?? 'both' );
				$blank = 'desktop' === $dev ? '<source media="(max-width: 782px)" srcset="' . self::BLANK . '">'
					: ( 'mobile' === $dev ? '<source media="(min-width: 783px)" srcset="' . self::BLANK . '">' : '' );

				$media = '<picture>'
					. $blank
					. ( '' === $mob || 'desktop' === $dev ? '' : '<source media="(max-width: 782px)" ' . $set_a . '="' . esc_attr( '' !== $mob_set ? $mob_set : esc_url( $mob ) ) . '"' . ( '' === $mob_set ? '' : ' sizes="100vw"' ) . '>' )
					. '<img ' . $src_a . '="' . esc_url( $dsk ) . '"'
					. ( '' === $set ? '' : ' ' . $set_a . '="' . esc_attr( $set ) . '" sizes="100vw"' )
					. $dims
					. ( $lcp ? ' fetchpriority="high"' : '' )
					. ( $later ? ' loading="lazy" fetchpriority="low"' : '' )
					. $arrive
					. ' decoding="async" alt="' . esc_attr( (string) $slide['heading'] ) . '">'
					. '</picture>';
			} else {
				continue;
			}

			$at = count( $slides );

			// A slide may carry a ticking clock — under the words, or held
			// in the middle of the banner's other half.
			$cd = '';

			if ( '' !== trim( (string) ( $slide['cd'] ?? '' ) ) ) {
				$moment = date_create( trim( (string) $slide['cd'] ), wp_timezone() );

				if ( $moment && $moment->getTimestamp() > time() ) {
					$cells = '';

					foreach ( array(
						'd' => __( 'Days', 'oc-blocks' ),
						'h' => __( 'Hours', 'oc-blocks' ),
						'm' => __( 'Minutes', 'oc-blocks' ),
						's' => __( 'Seconds', 'oc-blocks' ),
					) as $unit => $label ) {
						$cells .= '<span class="ocb-hero__cd-cell"><b data-ocb-cd-u="' . esc_attr( $unit ) . '">&nbsp;</b><i>' . esc_html( $label ) . '</i></span>';
					}

					$cd = '<div class="ocb-hero__cd ocb-hero__cd--' . esc_attr( (string) $s['cdpos'] ) . '" data-ocb-cd="' . esc_attr( (string) $moment->getTimestamp() ) . '" data-ocb-cd-in>' . $cells . '</div>';
				}
			}

			$words = '';

			if ( '' !== $slide['heading'] || '' !== $slide['text'] || '' !== $slide['cta'] || '' !== $cd ) {
				$under = 'under' === (string) $s['cdpos'] ? $cd : '';
				$aside = 'under' === (string) $s['cdpos'] ? '' : $cd;

				$words = '<div class="ocb-hero__set' . ( 0 === $at ? ' is-on' : '' ) . '" data-ocb-set="' . $at . '">'
					. '<div class="ocb-hero__words">'
					. ( '' === $slide['heading'] ? '' : '<' . $htag . ' class="ocb-hero__h">' . esc_html( (string) $slide['heading'] ) . '</' . $htag . '>' )
					. ( '' === $slide['text'] ? '' : '<p>' . esc_html( (string) $slide['text'] ) . '</p>' )
				. self::hero_ctas( $slide )
					. $under
					. '</div>'
					. $aside
					. '</div>';
			}

			// Travelling with its slide, the set is always lit.
			if ( $deck && '' !== $words ) {
				$words = str_replace( array( ' is-on" data-ocb-set="' . $at . '"', '" data-ocb-set="' . $at . '"' ), array( ' is-on"', ' is-on"' ), $words );
			}

			$sets[] = $words;

			// At full strength the picture stands still and the page glides
			// over it: a fixed layer, clipped to its own slide. Not in fade
			// mode — browsers refuse to paint a fixed layer inside a parent
			// whose opacity is animating, and the slide went blank.
			// Only a picture that fills the banner can drift: the drift
			// needs a picture larger than its frame, and enlarges it.
			$lax   = 'cover' !== $fit || 'cover' !== $fitm || $deck ? 0 : Registry::snap( (int) $s['parallax'], array( 0, 30, 100 ) );
			$fixed = 100 === $lax && 'fade' !== (string) $s['effect'];

			// A linked slide is a link with only a picture in it: it needs
			// a name a screen reader can say.
			$name = trim( (string) $slide['heading'] );

			if ( '' === $name && $slide['img'] > 0 ) {
				$name = trim( (string) get_post_meta( (int) $slide['img'], '_wp_attachment_image_alt', true ) );
			}

			if ( '' === $name ) {
				/* translators: %d: slide number. */
				$name = sprintf( __( 'Slide %d', 'oc-blocks' ), $at + 1 );
			}

			// The whole slide is the link when it has no button of its own
			// (a slide carrying its words must not nest one link in another).
			$whole_link = '' !== $slide['url'] && '' === $slide['cta'] && ( ! $deck || '' === trim( (string) ( $slide['cta2'] ?? '' ) ) );

			$pop   = $whole_link ? self::popup_product( (string) $slide['url'], (int) ( $slide['__pid'] ?? 0 ) ) : 0;
			$cls   = 'ocb-hero__slide' . ( 'cover' !== $fit ? ' ocb-hero__slide--d-' . $fit : '' ) . ( 'cover' !== $fitm ? ' ocb-hero__slide--m-' . $fitm : '' ) . ( $fixed ? ' ocb-hero__slide--fixedbg' : '' ) . ( 0 === $at ? ' is-on' : '' );
			$look  = ( 50 !== $fy ? '--ocb-fy:' . $fy . '%;' : '' ) . ( 50 !== $fym ? '--ocb-fym:' . $fym . '%;' : '' ) . ( '' !== $fbg && ( 'cover' !== $fit || 'cover' !== $fitm ) ? '--ocb-hero-fitbg:' . $fbg . ';' : '' );
			$look  = '' === $look ? '' : ' style="' . esc_attr( $look ) . '"';
			$open  = $whole_link
				? '<a class="' . $cls . ( $pop > 0 ? ' product' : '' ) . '"' . $look . ' href="' . esc_url( (string) $slide['url'] ) . '" aria-label="' . esc_attr( $name ) . '"' . ( $pop > 0 ? ' data-product-id="' . $pop . '"' : '' ) . '>'
				: '<div class="' . $cls . '"' . $look . '>';
			$close = $whole_link ? '</a>' : '</div>';

			// Words at the bottom on a phone go without buttons: the whole
			// slide answers a tap and leads where the first button would.
			$tap = '';

			if ( $mb && ! $whole_link ) {
				$tap_url = '' !== $slide['cta'] && '' !== $slide['url'] ? (string) $slide['url'] : ( '' !== trim( (string) ( $slide['cta2'] ?? '' ) ) ? (string) ( $slide['url2'] ?? '' ) : '' );

				if ( '' !== $tap_url ) {
					$tap_pop = self::popup_product( $tap_url, $tap_url === (string) $slide['url'] ? (int) ( $slide['__pid'] ?? 0 ) : 0 );
					$tap     = '<a class="ocb-hero__tap' . ( $tap_pop > 0 ? ' product' : '' ) . '" href="' . esc_url( $tap_url ) . '" aria-hidden="true" tabindex="-1"' . ( $tap_pop > 0 ? ' data-product-id="' . $tap_pop . '"' : '' ) . '></a>';
				}
			}

			// Edge to edge and whole leave room around a picture of another
			// shape than the banner's. Unless a colour was chosen for it,
			// that room shows the same picture, enlarged and blurred: the
			// page's own colour there read as the picture standing cut at
			// the top, and the words' dark fade over it as a grey band.
			// A small copy is plenty for a blur.
			$blur = '';

			if ( '' === $fbg && '' === $slide['vid'] && $slide['img'] > 0 && ( 'cover' !== $fit || 'cover' !== $fitm ) ) {
				$blur_d = (string) wp_get_attachment_image_url( (int) $slide['img'], 'medium' );
				$blur_m = $slide['imgm'] > 0 ? (string) wp_get_attachment_image_url( (int) $slide['imgm'], 'medium' ) : $blur_d;

				if ( '' !== $blur_d ) {
					$blur = '<span class="ocb-hero__blur" aria-hidden="true" style="' . esc_attr( '--ocb-blur:url("' . esc_url( $blur_d ) . '");--ocb-blur-m:url("' . esc_url( '' !== $blur_m ? $blur_m : $blur_d ) . '")' ) . '"></span>';
				}
			}

			$slides[] = $open
				. $blur
				. '<div class="ocb-hero__media' . ( $fixed ? ' ocb-hero__media--fixed' : '' ) . ( '' !== $arrive ? ' ocb-hero__media--first' : '' ) . '"' . ( 0 === $lax || $fixed ? '' : ' data-ocb-parallax="' . $lax . '"' ) . '>' . $media . '</div>'
				. ( $s['shade'] > 0 ? '<div class="ocb-hero__shade" style="opacity:' . ( absint( $s['shade'] ) / 100 ) . '"></div>' : '' )
				. $tap
				. ( $deck ? $words : '' )
				. $close;
		}

		if ( empty( $slides ) ) {
			return '';
		}

		$one = count( $slides ) < 2;

		// The fixed layer is honest only on a single-slide banner: in a
		// moving strip every slide's fixed picture holds the same spot on
		// the screen, and sliding between them reads as a broken crossfade.
		// A slider at full strength gets the strong drift instead.
		if ( ! $one ) {
			$slides = str_replace(
				array( ' ocb-hero__slide--fixedbg', 'ocb-hero__media ocb-hero__media--fixed"' ),
				array( '', 'ocb-hero__media" data-ocb-parallax="100"' ),
				$slides
			);
		}

		// "Natural height" means the first picture's own proportions: the
		// banner takes that ratio and every other slide is cropped to it,
		// so the strip never inherits a stray tall video's height.
		$ratio  = '';
		$ratiom = '';

		foreach ( $rows as $slide ) {
			// A video slide has proportions too. The slide keeps a URL, not
			// an id, so it is looked up in the library; a film hosted
			// elsewhere leaves this empty and the script measures it once
			// its metadata arrives.
			if ( '' !== (string) ( $slide['vid'] ?? '' ) && '' === $ratio ) {
				$vid = attachment_url_to_postid( (string) $slide['vid'] );
				$vm  = $vid > 0 ? (array) wp_get_attachment_metadata( $vid ) : array();

				if ( ! empty( $vm['width'] ) && ! empty( $vm['height'] ) ) {
					$ratio = absint( $vm['width'] ) . ' / ' . absint( $vm['height'] );
				}
			}

			if ( absint( $slide['img'] ?? 0 ) > 0 && '' === $ratio ) {
				$src = wp_get_attachment_image_src( absint( $slide['img'] ), 'full' );

				if ( $src && $src[1] > 0 && $src[2] > 0 ) {
					$ratio = $src[1] . ' / ' . $src[2];
				}
			}

			if ( absint( $slide['imgm'] ?? 0 ) > 0 && '' === $ratiom ) {
				$srcm = wp_get_attachment_image_src( absint( $slide['imgm'] ), 'full' );

				if ( $srcm && $srcm[1] > 0 && $srcm[2] > 0 ) {
					$ratiom = $srcm[1] . ' / ' . $srcm[2];
				}
			}
		}

		if ( '' === $ratiom ) {
			$ratiom = $ratio;
		}

		$style = '--ocb-hero-h:' . absint( $s['h'] ) . 'px;--ocb-hero-hm:' . absint( $s['hm'] ) . 'px;'
			. ( '' === $ratio ? '' : '--ocb-hero-ratio:' . $ratio . ';' )
			. ( '' === $ratiom ? '' : '--ocb-hero-ratio-m:' . $ratiom . ';' )
			. ( '' === (string) ( $s['fadebg'] ?? '' ) ? '' : '--ocb-hero-fadebg:' . $s['fadebg'] . ';' )
			. ( absint( $s['hsm'] ?? 0 ) > 0 ? '--ocb-hero-hsm:' . absint( $s['hsm'] ) . 'px;' : '' )
			. ( '' === (string) ( $s['txtc'] ?? '' ) ? '' : '--ocb-hero-txt:' . $s['txtc'] . ';' )
			. ( '' === (string) ( $s['ctac'] ?? '' ) ? '' : '--ocb-hero-ctabg:' . $s['ctac'] . ';' )
			. ( '' === (string) ( $s['ctat'] ?? '' ) ? '' : '--ocb-hero-ctaink:' . $s['ctat'] . ';' );

		// The toggle arrived after sites already carried video slides, so an
		// absent value means the old behaviour: the video covers the area.
		$vcontain = isset( $s['vcover'] ) && ! $s['vcover'];

		// Corners, apart for the desktop and the phone; a phone left on "as
		// on the desktop" follows it.
		$corner_d = 'soft' === (string) ( $s['corners'] ?? '' ) ? 'soft' : 'sharp';
		$corner_m = (string) ( $s['cornersm'] ?? 'same' );
		$corner_m = in_array( $corner_m, array( 'sharp', 'soft' ), true ) ? $corner_m : $corner_d;
		$corners  = ( 'soft' === $corner_d ? ' ocb-hero--c-soft' : '' ) . ( 'soft' === $corner_m ? ' ocb-hero--cm-soft' : '' );

		$html = '<div class="ocb-hero ocb-hero--' . esc_attr( (string) $s['effect'] ) . ' ocb-hero--pos-' . esc_attr( (string) $s['pos'] ) . ' ocb-hero--' . esc_attr( (string) $s['tone'] ) . ( $one ? ' ocb-hero--one' : '' ) . ( $vcontain ? ' ocb-hero--vcontain' : '' ) . ( 0 === absint( $s['h'] ) ? ' ocb-hero--hauto' : '' ) . ( 0 === absint( $s['hm'] ) ? ' ocb-hero--hmauto' : '' ) . $corners
			. ( $deck ? ' ocb-hero--deck ocb-hero--d-' . $layd . ' ocb-hero--m-' . $laym : '' )
			. ( $mb ? ' ocb-hero--mb' : '' ) . '"'
			. ' style="' . esc_attr( $style ) . '"'
			. ( $one || empty( $s['auto'] ) ? '' : ' data-ocb-auto="' . absint( $s['auto'] ) . '"' ) . '>'
			. '<div class="ocb-hero__strip">' . implode( '', $slides ) . '</div>'
			. ( $deck ? '' : '<div class="ocb-hero__sets">' . implode( '', $sets ) . '</div>' );

		if ( ! $one && ! empty( $s['arrows'] ) ) {
			$html .= '<button type="button" class="ocb-arr ocb-arr--prev" data-ocb-go="-1" aria-label="' . esc_attr__( 'Previous', 'oc-blocks' ) . '"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 5l-7 7 7 7"/></svg></button>'
				. '<button type="button" class="ocb-arr ocb-arr--next" data-ocb-go="1" aria-label="' . esc_attr__( 'Next', 'oc-blocks' ) . '"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9.5 5l7 7-7 7"/></svg></button>';
		}

		if ( ! $one && ! empty( $s['dots'] ) ) {
			/* translators: %d: slide number. */
			$html .= '<div class="ocb-dots' . ( 'below' === (string) ( $s['dotsd'] ?? 'on' ) ? ' ocb-dots--below-d' : '' ) . ( 'below' === (string) ( $s['dotsm'] ?? 'on' ) ? ' ocb-dots--below-m' : '' ) . '" data-ocb-dots data-ocb-dot-label="' . esc_attr( __( 'Slide %d', 'oc-blocks' ) ) . '"></div>';
		}

		$html .= '</div>';

		// The gentle parallax gives the picture extra height and a small
		// shift, worked out from the viewport. Left to blocks.js, which
		// runs after the parse, that arrived as a jump on a warm cache: the
		// picture stood at its plain size for a moment, then grew a fifth.
		// A line run right here, while the page is still being parsed,
		// draws the first frame the way the script will keep it.
		$drift = $deck ? 0 : Registry::snap( (int) $s['parallax'], array( 0, 30, 100 ) );

		if ( $drift > 0 && ( 100 !== $drift || 'fade' === (string) $s['effect'] ) ) {
			$html .= '<script>(function(h){if(!h||matchMedia("(prefers-reduced-motion: reduce)").matches){return;}h.querySelectorAll("[data-ocb-parallax]").forEach(function(m){if("fixed"===getComputedStyle(m).position){return;}var b=m.parentElement.getBoundingClientRect();if(b.height<4){return;}var f=(parseInt(m.dataset.ocbParallax,10)||30)/100,F=b.height+f*(innerHeight-b.height),H=Math.round(Math.min(F,b.height*1.25)),y=(H<F?(b.height-H)*(b.top+b.height)/(innerHeight+b.height):-f*b.top).toFixed(1),mv=m.firstElementChild||m;mv.__ocbH=H;mv.style.blockSize=H+"px";mv.__ocbY=y;mv.style.transform="translate3d(0,"+y+"px,0)";});})(document.currentScript.previousElementSibling);</script>';
		}

		return $html;
	}


	/**
	 * The slide's one or two calls, side by side in a row of their own —
	 * the words column stacks its children, so two buttons left loose in it
	 * stood one under the other.
	 *
	 * @param array<string,mixed> $slide Slide.
	 */
	private static function hero_ctas( array $slide ): string {
		$one = '' === $slide['cta'] || '' === $slide['url']
			? ''
			: self::hero_cta( (string) $slide['url'], (string) $slide['cta'], 'ocb-hero__cta', (int) ( $slide['__pid'] ?? 0 ) );
		$two = '' === trim( (string) ( $slide['cta2'] ?? '' ) ) || '' === (string) ( $slide['url2'] ?? '' )
			? ''
			: self::hero_cta( (string) $slide['url2'], (string) $slide['cta2'], 'ocb-hero__cta ocb-hero__cta--ghost', 0 );

		return '' === $one . $two ? '' : '<div class="ocb-hero__ctas">' . $one . $two . '</div>';
	}

	/**
	 * One call on a slide. A call that leads to a product, on a theme
	 * that opens products in a window of its own (Deliz), wears the
	 * marks that theme looks for, so the click opens that window over
	 * the page instead of leaving it.
	 *
	 * @param string $url     Where it leads.
	 * @param string $words   What it says.
	 * @param string $classes Its classes.
	 * @param int    $hint    The slide's own product, if it has one.
	 */
	private static function hero_cta( string $url, string $words, string $classes, int $hint ): string {
		$pop = self::popup_product( $url, $hint );

		return '<a class="' . $classes . ( $pop > 0 ? ' product' : '' ) . '" href="' . esc_url( $url ) . '"' . ( $pop > 0 ? ' data-product-id="' . $pop . '"' : '' ) . '>' . esc_html( $words ) . '</a>';
	}

	/**
	 * The slides, with a chosen product standing in for whatever the slide
	 * left empty: its picture when there is none, its address when the
	 * slide leads nowhere. The words are the composer's to fill (it copies
	 * them in when the product is picked), so a heading cleared on purpose
	 * stays cleared.
	 *
	 * @param array<int,array<string,mixed>> $slides Slides as stored.
	 * @return array<int,array<string,mixed>>
	 */
	private static function hero_rows( array $slides ): array {
		foreach ( $slides as $i => $slide ) {
			$pid = absint( $slide['product'] ?? 0 );

			if ( $pid < 1 || 'product' !== get_post_type( $pid ) || 'publish' !== get_post_status( $pid ) ) {
				continue;
			}

			if ( absint( $slide['img'] ?? 0 ) < 1 && '' === (string) ( $slide['vid'] ?? '' ) ) {
				$slides[ $i ]['img'] = (int) get_post_thumbnail_id( $pid );
			}

			if ( '' === (string) ( $slide['url'] ?? '' ) ) {
				$slides[ $i ]['url'] = (string) get_permalink( $pid );
			}

			$slides[ $i ]['__pid'] = $pid;
		}

		return $slides;
	}

	/**
	 * The product a link opens in the theme's product window — Deliz only;
	 * everywhere else a product link is simply a link. The slide's own
	 * product counts while the link still leads to it; any other address
	 * is read for a /product/{slug}/ (Deliz's /cat/…/product/… included).
	 *
	 * @param string $url  The address.
	 * @param int    $hint The slide's product.
	 */
	private static function popup_product( string $url, int $hint ): int {
		if ( '' === $url || ! Host::is_deliz() ) {
			return 0;
		}

		if ( $hint > 0 && untrailingslashit( $url ) === untrailingslashit( (string) get_permalink( $hint ) ) ) {
			return $hint;
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( ( '' !== $host && (string) wp_parse_url( home_url(), PHP_URL_HOST ) !== $host ) || ! preg_match( '#/product/([^/]+)#', $path, $m ) ) {
			return 0;
		}

		$post = get_page_by_path( sanitize_title( rawurldecode( $m[1] ) ), OBJECT, 'product' );

		return $post instanceof \WP_Post && 'publish' === $post->post_status ? (int) $post->ID : 0;
	}

	/**
	 * Code: HTML, a shortcode or an embed, as it was saved — who may save
	 * scripts is settled at saving (Editor::guard_code()).
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function code( array $s ): string {
		$code = trim( (string) ( $s['code'] ?? '' ) );

		if ( '' === $code ) {
			return '';
		}

		$html = do_shortcode( $code );

		if ( '' === trim( $html ) ) {
			return '';
		}

		return self::heading( $s )
			. '<div class="ocb-code' . ( 'start' === (string) ( $s['align'] ?? '' ) ? ' ocb-code--start' : '' ) . '">'
			. $html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the section's own code, guarded when saved.
			. '</div>';
	}

	/**
	 * Words: a heading, a few lines, a button.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function content( array $s ): string {
		$out = '';

		if ( '' !== trim( (string) ( $s['eyebrow'] ?? '' ) ) ) {
			$out .= '<span class="ocb-ed__eyebrow">' . esc_html( (string) $s['eyebrow'] ) . '</span>';
		}

		if ( '' !== $s['heading'] ) {
			$tag  = Registry::heading_tag( $s );
			$out .= '<' . $tag . ' class="ocb-words__h">' . esc_html( (string) $s['heading'] ) . '</' . $tag . '>';
		}

		if ( '' !== $s['text'] ) {
			$out .= '<div class="ocb-words__text">' . wpautop( esc_html( (string) $s['text'] ) ) . '</div>';
		}

		if ( '' !== $s['cta'] && '' !== $s['url'] ) {
			$out .= '<a class="ocb-btn ocb-btn--' . esc_attr( (string) $s['btn'] ) . '" href="' . esc_url( (string) $s['url'] ) . '">' . esc_html( (string) $s['cta'] ) . '</a>';
		}

		return '' === $out ? '' : '<div class="ocb-words ocb-words--' . esc_attr( (string) $s['align'] ) . '">' . $out . '</div>';
	}

	/**
	 * Products: the theme's own cards, on a shelf.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function products( array $s ): string {
		return self::product_shelf(
			array(
				'heading' => (string) ( $s['heading'] ?? '' ),
				'hl'      => (string) ( $s['hl'] ?? '' ),
				'mode'    => (string) $s['mode'],
				'cat'     => absint( $s['cat'] ?? 0 ),
				'brands'  => (array) ( $s['brands'] ?? array() ),
				'bcat'    => absint( $s['bcat'] ?? 0 ),
				'instock' => ! empty( $s['instock'] ),
				'order'   => (string) ( $s['order'] ?? 'auto' ),
				// A category's products stand in the order the shop set for
				// them (the manager's drag-and-drop, the category page's own).
				'pick'    => 'order',
				'picks'   => (array) ( $s['picks'] ?? array() ),
				'count'   => absint( $s['count'] ),
				'layout'  => (string) $s['layout'],
				'cols'    => absint( $s['cols'] ),
				'gap'     => (string) $s['gap'],
				'mcols'   => (string) ( $s['mcols'] ?? '1' ),
				'all'     => ! empty( $s['all'] ),
				'allurl'  => (string) ( $s['allurl'] ?? '' ),
			)
		);
	}

	/**
	 * A shelf of products — grid or slider — drawn with the theme's own cards.
	 * Shared by the Products block and the category product-slider band.
	 *
	 * Options: heading, mode (cat|brand|manual|sales|new|sale|viewed), cat (term
	 * id or WP_Term), brands (brand term ids) and bcat (a category the brand's
	 * products must also be in), picks (ids), ids (ids, alias of picks), count,
	 * layout, cols, gap, mcols, all (bool), allurl, exclude (id to drop, e.g.
	 * the current product), instock (bool: only what can be bought), order
	 * (auto|price|price-desc|date|popularity: overrides the source's own).
	 *
	 * @param array<string,mixed> $o Options.
	 * @return string
	 */
	public static function product_shelf( array $o ): string {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return '';
		}

		$count = max( 1, absint( $o['count'] ?? 8 ) );
		$cols  = max( 2, absint( $o['cols'] ?? 4 ) );
		$mode  = (string) ( $o['mode'] ?? 'new' );
		$cat   = null;

		// A shelf can be deferred to a JS fetch after load: always for the
		// per-visitor "viewed" source (so the page stays cacheable), and on
		// request via $o['defer'] (the catalogue-layout slider defers so it
		// never runs a nested product query mid-loop). The ajax call resolves
		// it for real.
		// Within a category, which of its products: newest (the default), in
		// the shop's own order (the Products block),
		// best sellers, the ones this visitor viewed, on sale, or hand-picked.
		$pick = (string) ( $o['pick'] ?? 'new' );
		$pick = in_array( $pick, self::PICKS, true ) ? $pick : 'new';

		if ( ( 'viewed' === $mode || ( 'cat' === $mode && 'viewed' === $pick ) || ! empty( $o['defer'] ) ) && ! wp_doing_ajax() ) {
			return self::shelf_placeholder( $o, $count, $cols );
		}

		$args = array(
			'status'  => 'publish',
			'limit'   => $count,
			'orderby' => 'date',
			'order'   => 'DESC',
			'return'  => 'ids',
		);

		switch ( $mode ) {
			case 'manual':
				$picks = array_filter( array_map( 'absint', (array) ( $o['picks'] ?? $o['ids'] ?? array() ) ) );

				if ( empty( $picks ) ) {
					return '';
				}

				$args['include'] = $picks;
				$args['orderby'] = 'post__in';
				break;

			case 'sales':
				$args['orderby'] = 'popularity';
				break;

			case 'sale':
				$on_sale = wc_get_product_ids_on_sale();

				if ( empty( $on_sale ) ) {
					return '';
				}

				$args['include'] = array_map( 'absint', $on_sale );
				break;

			case 'viewed':
				$viewed = self::recently_viewed_ids( $count, absint( $o['exclude'] ?? 0 ) );

				if ( empty( $viewed ) ) {
					return '';
				}

				$args['include'] = $viewed;
				$args['orderby'] = 'post__in';
				break;

			case 'brand':
				$tax    = self::brand_taxonomy();
				$brands = array_values( array_filter( array_map( 'absint', (array) ( $o['brands'] ?? array() ) ) ) );

				if ( '' === $tax || empty( $brands ) ) {
					return '';
				}

				$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- a bounded shelf, cached with the page.
					array(
						'taxonomy' => $tax,
						'field'    => 'term_id',
						'terms'    => $brands,
					),
				);

				$also = absint( $o['bcat'] ?? 0 ) > 0 ? get_term( absint( $o['bcat'] ), 'product_cat' ) : null;

				if ( $also instanceof \WP_Term ) {
					$args['category'] = array( $also->slug );
				}

				// "All products" leads to the brand's own page when there is one brand.
				if ( 1 === count( $brands ) ) {
					$brand = get_term( $brands[0], $tax );
					$cat   = $brand instanceof \WP_Term ? $brand : null;
				}
				break;

			case 'cat':
				$cat = $o['cat'] instanceof \WP_Term ? $o['cat'] : get_term( absint( $o['cat'] ?? 0 ), 'product_cat' );

				if ( ! $cat instanceof \WP_Term ) {
					return '';
				}

				$args['category'] = array( $cat->slug );

				switch ( $pick ) {
					case 'order':
						// The shop's own order of its products — WooCommerce's
						// default sorting on a category page: the order set by
						// hand, then by name.
						$args['orderby'] = 'menu_order title';
						$args['order']   = 'ASC';
						break;

					case 'sales':
						$args['orderby'] = 'popularity';
						break;

					case 'sale':
						$on_sale = wc_get_product_ids_on_sale();

						if ( empty( $on_sale ) ) {
							return '';
						}

						$args['include'] = array_map( 'absint', $on_sale );
						break;

					case 'viewed':
						// A wider net than the shelf, since only some of what
						// the visitor saw lives in this aisle.
						$viewed = self::recently_viewed_ids( $count * 4, absint( $o['exclude'] ?? 0 ) );

						if ( empty( $viewed ) ) {
							return '';
						}

						$args['include'] = $viewed;
						$args['orderby'] = 'post__in';
						break;

					case 'manual':
						$picks = array_filter( array_map( 'absint', (array) ( $o['picks'] ?? $o['ids'] ?? array() ) ) );

						if ( empty( $picks ) ) {
							return '';
						}

						// Hand-picked means exactly those, in that order — the
						// category is where they were chosen from, not a gate.
						unset( $args['category'] );
						$args['include'] = $picks;
						$args['orderby'] = 'post__in';
						break;
				}
				break;
		}

		// Only what can be bought: a variable product is in stock while any
		// of its variations is, which is how WooCommerce marks the parent.
		if ( ! empty( $o['instock'] ) ) {
			$args['stock_status'] = 'instock';
		}

		$order = (string) ( $o['order'] ?? 'auto' );

		if ( 'date' === $order ) {
			$args['orderby'] = 'date';
			$args['order']   = 'DESC';
		} elseif ( 'popularity' === $order ) {
			$args['orderby'] = 'popularity';
		} elseif ( 'price' === $order || 'price-desc' === $order ) {
			// By price, the way the catalogue sorts by it: WooCommerce's
			// lookup table, a variable product at its lowest price going
			// up and its highest coming down. The wider net is cut to the
			// shelf's size once sorted.
			$args['limit'] = max( $count, 300 );
		}

		$ids = wc_get_products( $args );

		if ( 'price' === $order || 'price-desc' === $order ) {
			$ids = array_slice( self::by_price( array_map( 'absint', (array) $ids ), 'price-desc' === $order ), 0, $count );
		}

		if ( ! empty( $o['exclude'] ) ) {
			$ids = array_values( array_diff( array_map( 'absint', (array) $ids ), array( absint( $o['exclude'] ) ) ) );
		}

		if ( empty( $ids ) ) {
			return '';
		}

		// The theme's own loop draws the cards, so a products shelf here is
		// pixel-for-pixel the catalogue — labels, galleries, quick pick.
		$shortcode = '[products ids="' . implode( ',', array_map( 'absint', $ids ) ) . '" columns="' . $cols . '" orderby="post__in" limit="' . count( $ids ) . '"]';

		// The layout is settled before the cards are drawn, so a shelf that
		// scrolls can tell the theme's own card renderer to keep to one
		// picture. Both the deferred and the ajax rebuild come back through
		// here, so this one place covers every way the shelf is built.
		$oc_slider = 'grid' !== (string) ( $o['layout'] ?? 'slider' ) && class_exists( '\OC\Theme\WooCommerce' );

		if ( $oc_slider ) {
			\OC\Theme\WooCommerce::slider_row( true );
		}

		$cards = do_shortcode( $shortcode );

		if ( $oc_slider ) {
			\OC\Theme\WooCommerce::slider_row( false );
		}

		$more = '';

		if ( ! empty( $o['all'] ) ) {
			$url = (string) ( $o['allurl'] ?? '' );

			if ( '' === $url && $cat instanceof \WP_Term ) {
				$link = get_term_link( $cat );
				$url  = is_wp_error( $link ) ? '' : (string) $link;
			}

			if ( '' === $url ) {
				$url = (string) wc_get_page_permalink( 'shop' );
			}

			if ( '' !== $url ) {
				$more = '<p class="ocb__more"><a class="ocb-btn ocb-btn--theme" href="' . esc_url( $url ) . '">' . esc_html__( 'All products', 'oc-blocks' ) . '</a></p>';
			}
		}

		$layout = 'grid' === (string) ( $o['layout'] ?? 'slider' ) ? 'grid' : 'slider';
		$gap    = (string) ( $o['gap'] ?? 'normal' );
		$mcols  = '' !== (string) ( $o['mcols'] ?? '' ) ? (string) $o['mcols'] : '1';

		$htext  = trim( (string) ( $o['heading'] ?? '' ) );
		$halign = (string) ( $o['halign'] ?? '' );
		// Explicit choice wins; unset keeps the default centred heading.
		$hcls = 'center' === $halign ? ' ocb__title--center' : ( 'start' === $halign ? ' ocb__title--start' : '' );
		$htag = Registry::heading_tag( array( 'hl' => (string) ( $o['hl'] ?? '' ) ) );
		$head = '' === $htext ? '' : '<' . $htag . ' class="ocb__title' . $hcls . '">' . esc_html( $htext ) . '</' . $htag . '>';

		/**
		 * A products shelf's cards, before they are placed. A host theme that
		 * styles its cards only inside a container of its own wraps them in
		 * that container here (see Host::deliz_cards()).
		 *
		 * @param string $cards  The cards (the products loop).
		 * @param string $layout 'slider' or 'grid'.
		 */
		$cards = (string) apply_filters( 'oc_blocks_product_cards', $cards, $layout );

		return $head
			. '<div class="ocb-shelf ocb-shelf--' . esc_attr( $layout ) . ' ocb-shelf--gap-' . esc_attr( $gap ) . ' ocb-shelf--m' . esc_attr( $mcols ) . '" style="--ocb-cols:' . $cols . '"'
			. ( 'slider' === $layout ? ' data-ocb-shelf' : '' ) . '>'
			. $cards
			. ( 'slider' === $layout ? self::shelf_arrows() : '' )
			. '</div>' . $more;
	}

	/**
	 * Product ids by price, from WooCommerce's lookup table (the one its own
	 * "sort by price" reads): low to high by each product's lowest price, or
	 * high to low by its highest. A product missing from the table goes last.
	 *
	 * @param int[] $ids  Products.
	 * @param bool  $desc High to low.
	 * @return int[]
	 */
	private static function by_price( array $ids, bool $desc ): array {
		global $wpdb;

		if ( empty( $ids ) ) {
			return array();
		}

		$table = $wpdb->prefix . 'wc_product_meta_lookup';
		$col   = $desc ? 'max_price' : 'min_price';
		$in    = implode( ',', array_map( 'absint', $ids ) );
		$rows  = $wpdb->get_results( "SELECT product_id, {$col} AS p FROM {$table} WHERE product_id IN ({$in})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ids are absint-ed, the column is one of two names; cached with the page.
		$price = array();

		foreach ( (array) $rows as $row ) {
			$price[ (int) $row['product_id'] ] = (float) $row['p'];
		}

		usort(
			$ids,
			static function ( int $a, int $b ) use ( $price, $desc ): int {
				$known = (int) isset( $price[ $b ] ) <=> (int) isset( $price[ $a ] );

				if ( 0 !== $known ) {
					return $known;
				}

				$cmp = ( $price[ $a ] ?? 0 ) <=> ( $price[ $b ] ?? 0 );

				return $desc ? -$cmp : $cmp;
			}
		);

		return $ids;
	}

	/**
	 * Recently-viewed product ids, newest first, from the WooCommerce cookie.
	 *
	 * @param int $limit   How many.
	 * @param int $exclude An id to drop (e.g. the current product).
	 * @return int[]
	 */
	private static function recently_viewed_ids( int $limit, int $exclude = 0 ): array {
		$ids = array();

		// Our own list first (it also hears of products opened in a window
		// over the page, which never load a product page), then
		// WooCommerce's. Both are pipe-separated ids, newest last.
		foreach ( array( self::VIEWED, 'woocommerce_recently_viewed' ) as $name ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- ids are absint-ed below.
			$raw = isset( $_COOKIE[ $name ] ) ? (string) $_COOKIE[ $name ] : '';

			if ( '' !== $raw ) {
				$ids = array_merge( $ids, array_reverse( array_filter( array_map( 'absint', explode( '|', $raw ) ) ) ) );
			}
		}

		$ids = array_values( array_unique( $ids ) );

		if ( $exclude > 0 ) {
			$ids = array_values( array_diff( $ids, array( $exclude ) ) );
		}

		return array_slice( $ids, 0, max( 1, $limit ) );
	}

	/**
	 * Remembers the products this visitor looks at, for the "products they
	 * viewed" shelves. WooCommerce keeps such a list only while its own
	 * widget is on the page, and never hears of a product opened in a
	 * window over the page (Deliz opens every product that way), so a few
	 * lines in the footer keep our own: the product page itself, and any
	 * product window that is open a moment after a click. In the browser,
	 * so a cached page still counts.
	 */
	public function viewed_tracker(): void {
		if ( ! class_exists( 'WooCommerce' ) || is_admin() || Preview::is_preview() ) {
			return;
		}

		echo '<script>(function(){var K="' . esc_js( self::VIEWED ) . '";function add(id){id=String(id||"");if(!/^\\d+$/.test(id)){return;}var m=document.cookie.match(new RegExp("(?:^|;\\\\s*)"+K+"=([^;]*)")),l=(m?decodeURIComponent(m[1]).split("|"):[]).filter(function(v){return/^\\d+$/.test(v)&&v!==id;});l.push(id);document.cookie=K+"="+l.slice(-15).join("|")+";path=/;max-age=2592000;SameSite=Lax"+("https:"===location.protocol?";Secure":"");}var b=document.body,p=b.className.match(/(?:^|\\s)postid-(\\d+)/);if(p&&b.classList.contains("single-product")){add(p[1]);}function look(){var w=document.querySelector(".ed-product-popup [data-product-id]");if(w&&w.getClientRects().length){add(w.getAttribute("data-product-id"));}}document.addEventListener("click",function(){setTimeout(look,900);setTimeout(look,2400);},true);setTimeout(look,2500);})();</script>' . "\n";
	}

	/**
	 * The empty stand-in for a deferred shelf; JS fetches the real thing after
	 * load. Carries the (admin-set) config so the ajax call can rebuild it.
	 *
	 * @param array<string,mixed> $o     Options.
	 * @param int                 $count How many.
	 * @param int                 $cols  Columns.
	 * @return string
	 */
	private static function shelf_placeholder( array $o, int $count, int $cols ): string {
		$cat = $o['cat'] instanceof \WP_Term ? $o['cat']->term_id : absint( $o['cat'] ?? 0 );
		$cfg = array(
			'mode'    => (string) ( $o['mode'] ?? 'viewed' ),
			'pick'    => in_array( (string) ( $o['pick'] ?? '' ), self::PICKS, true ) ? (string) $o['pick'] : 'new',
			'cat'     => $cat,
			'ids'     => implode( ',', array_filter( array_map( 'absint', (array) ( $o['ids'] ?? $o['picks'] ?? array() ) ) ) ),
			'heading' => (string) ( $o['heading'] ?? '' ),
			'hl'      => Registry::heading_tag( array( 'hl' => (string) ( $o['hl'] ?? '' ) ) ),
			'halign'  => in_array( (string) ( $o['halign'] ?? '' ), array( 'start', 'center' ), true ) ? (string) $o['halign'] : '',
			'count'   => $count,
			'cols'    => $cols,
			'gap'     => (string) ( $o['gap'] ?? 'normal' ),
			'mcols'   => '' !== (string) ( $o['mcols'] ?? '' ) ? (string) $o['mcols'] : '1',
			'layout'  => 'grid' === (string) ( $o['layout'] ?? 'slider' ) ? 'grid' : 'slider',
			'all'     => empty( $o['all'] ) ? 0 : 1,
			'exclude' => absint( $o['exclude'] ?? 0 ),
			'instock' => empty( $o['instock'] ) ? 0 : 1,
			'order'   => in_array( (string) ( $o['order'] ?? '' ), array( 'price', 'price-desc', 'date', 'popularity' ), true ) ? (string) $o['order'] : 'auto',
		);

		// A shelf of what this visitor viewed stays out of sight until it
		// has something to show: a new visitor never sees an empty band.
		// The composer's preview says what will stand there instead.
		$viewed = 'viewed' === $cfg['mode'] || ( 'cat' === $cfg['mode'] && 'viewed' === $cfg['pick'] );
		$empty  = $viewed && Preview::is_preview() ? ' data-oc-empty="' . esc_attr__( 'The products this visitor viewed will show here. A visitor who has not viewed any sees nothing, and the band takes no room.', 'oc-blocks' ) . '"' : '';

		return '<div class="oc-shelf-load' . ( $viewed ? ' oc-shelf-load--viewed' : '' ) . '" data-oc-shelf="' . esc_attr( (string) wp_json_encode( $cfg ) ) . '"' . $empty . '></div>';
	}

	/**
	 * Ajax: render a deferred shelf. The config rode in with the request; the
	 * "viewed" source additionally reads the visitor's cookie.
	 */
	public function ajax_shelf(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- public, read-only product listing; no state change.
		$modes = array( 'viewed', 'sales', 'new', 'sale', 'cat', 'manual' );
		$mode  = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'viewed';

		$pick = isset( $_POST['pick'] ) ? sanitize_key( wp_unslash( $_POST['pick'] ) ) : 'new';

		$o = array(
			'mode'    => in_array( $mode, $modes, true ) ? $mode : 'viewed',
			'pick'    => in_array( $pick, self::PICKS, true ) ? $pick : 'new',
			'cat'     => isset( $_POST['cat'] ) ? absint( wp_unslash( $_POST['cat'] ) ) : 0,
			'ids'     => isset( $_POST['ids'] ) ? array_filter( array_map( 'absint', explode( ',', (string) wp_unslash( $_POST['ids'] ) ) ) ) : array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every id is absint-ed.
			'heading' => isset( $_POST['heading'] ) ? sanitize_text_field( wp_unslash( $_POST['heading'] ) ) : '',
			'hl'      => isset( $_POST['hl'] ) ? sanitize_key( wp_unslash( $_POST['hl'] ) ) : '',
			'halign'  => isset( $_POST['halign'] ) && in_array( sanitize_key( wp_unslash( $_POST['halign'] ) ), array( 'start', 'center' ), true ) ? sanitize_key( wp_unslash( $_POST['halign'] ) ) : '',
			'count'   => isset( $_POST['count'] ) ? min( 24, absint( wp_unslash( $_POST['count'] ) ) ) : 8,
			'cols'    => isset( $_POST['cols'] ) ? min( 6, absint( wp_unslash( $_POST['cols'] ) ) ) : 4,
			'gap'     => isset( $_POST['gap'] ) ? sanitize_key( wp_unslash( $_POST['gap'] ) ) : 'normal',
			'mcols'   => isset( $_POST['mcols'] ) ? sanitize_key( wp_unslash( $_POST['mcols'] ) ) : '1',
			'layout'  => isset( $_POST['layout'] ) ? sanitize_key( wp_unslash( $_POST['layout'] ) ) : 'slider',
			'all'     => ! empty( $_POST['all'] ),
			'exclude' => isset( $_POST['exclude'] ) ? absint( wp_unslash( $_POST['exclude'] ) ) : 0,
			'instock' => ! empty( $_POST['instock'] ),
			'order'   => isset( $_POST['order'] ) ? sanitize_key( wp_unslash( $_POST['order'] ) ) : 'auto',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		echo self::product_shelf( $o ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		wp_die();
	}

	/**
	 * The arrows a shelf-slider wears.
	 */
	private static function shelf_arrows(): string {
		return '<button type="button" class="ocb-arr ocb-arr--prev" data-ocb-go="-1" aria-label="' . esc_attr__( 'Previous', 'oc-blocks' ) . '"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 5l-7 7 7 7"/></svg></button>'
			. '<button type="button" class="ocb-arr ocb-arr--next" data-ocb-go="1" aria-label="' . esc_attr__( 'Next', 'oc-blocks' ) . '"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9.5 5l7 7-7 7"/></svg></button>';
	}

	/**
	 * Categories: doors to the aisles.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function categories( array $s ): string {
		$ids = array_map( 'absint', (array) $s['cats'] );

		if ( empty( $ids ) ) {
			return '';
		}

		// The block may call a category by its own name — "ספורט" on the
		// shelf can read "ספורטיבי" on the door.
		$names = is_array( $s['names'] ?? null ) ? $s['names'] : array();

		// The slot a card actually fills, so the browser fetches that size
		// and not the widest file it can find. Without this WordPress says
		// "100vw" and a phone downloads a picture five times too big.
		$sizes = self::slot_sizes(
			min( 8, max( 1, absint( $s['cols'] ) ) ),
			(int) ( '' !== (string) ( $s['mlay'] ?? '' ) ? (string) $s['mlay'] : '2' )
		);

		$items = '';

		foreach ( $ids as $id ) {
			$term = get_term( $id, 'product_cat' );

			if ( ! $term instanceof \WP_Term ) {
				continue;
			}

			$label = trim( (string) ( $names[ $id ] ?? '' ) );
			$label = '' !== $label ? $label : $term->name;

			$thumb = self::cat_image_id( $id );
			$img   = $thumb > 0 ? wp_get_attachment_image(
				$thumb,
				'large',
				false,
				array(
					'loading' => 'lazy',
					'alt'     => $label,
					'sizes'   => $sizes,
				)
			) : '';
			$link  = get_term_link( $term );

			if ( is_wp_error( $link ) ) {
				continue;
			}

			// The category may say which half of its picture matters.
			$focus = class_exists( '\OC\Theme\Category' ) ? \OC\Theme\Category::card_focus( $id ) : 50;

			$items .= '<a class="ocb-cat" href="' . esc_url( (string) $link ) . '">'
				. '<span class="ocb-cat__pic"' . ( 50 !== $focus ? ' style="--ocb-cat-focus:' . esc_attr( (string) $focus ) . '%"' : '' ) . '>' . $img . '</span>'
				. '<span class="ocb-cat__name">' . esc_html( $label ) . '</span>'
				. '</a>';
		}

		if ( '' === $items ) {
			return '';
		}

		$anchor  = in_array( (string) ( $s['anchor'] ?? 'center' ), array( 'top', 'bottom' ), true ) ? ' ocb-cats--a-' . (string) $s['anchor'] : '';
		$classes = 'ocb-cats ocb-cats--' . esc_attr( (string) $s['shape'] ) . ' ocb-cats--fit-' . ( 'contain' === (string) ( $s['fit'] ?? 'cover' ) ? 'contain' : 'cover' ) . $anchor
			. ' ocb-cats--w-' . esc_attr( (string) $s['words'] )
			. ( 'chip' === (string) ( $s['wstyle'] ?? 'clean' ) ? ' ocb-cats--ws-chip' : '' )
			. ' ocb-cats--m' . esc_attr( '' !== (string) ( $s['mlay'] ?? '' ) ? (string) $s['mlay'] : '2' )
			. ' ocb-cats--' . esc_attr( (string) $s['layout'] )
			. ' ocb-cats--gap-' . esc_attr( (string) $s['gap'] )
			. ' ocb-cats--hv-' . esc_attr( (string) $s['hover'] )
			. ( 'circle' === $s['shape'] ? '' : ' ocb-cats--c-' . esc_attr( (string) $s['corners'] ) )
			// The toggle arrived after pages were saved: absent means the shadow stays.
			. ( isset( $s['wshadow'] ) && ! $s['wshadow'] ? ' ocb-cats--noshadow' : '' )
			. ( empty( $s['run'] ) ? '' : ' ocb-cats--run' );

		return self::heading( $s )
			. '<div class="' . $classes . '" style="--ocb-cols:' . absint( $s['cols'] ) . ( absint( $s['wsize'] ?? 0 ) > 0 ? ';--ocb-cat-fs:' . absint( $s['wsize'] ) . 'px' : '' ) . ( absint( $s['wsizem'] ?? 0 ) > 0 ? ';--ocb-cat-fs-m:' . absint( $s['wsizem'] ) . 'px' : '' )
				. ( 'custom' === (string) $s['shape'] ? ';--ocb-cat-h:' . max( 80, absint( $s['h'] ?? 320 ) ) . 'px;--ocb-cat-hm:' . max( 60, absint( $s['hm'] ?? 220 ) ) . 'px' : '' ) . '"'
			. ( 'slider' === $s['layout'] ? ' data-ocb-shelf' : '' )
			. ( empty( $s['run'] ) ? '' : ' data-ocb-run="' . max( 6, absint( $s['rspeed'] ?? 30 ) ) . '" data-ocb-run-dir="' . ( 'ltr' === (string) ( $s['rdir'] ?? 'rtl' ) ? 'ltr' : 'rtl' ) . '"' ) . '>'
			. '<div class="ocb-cats__row">' . $items . '</div>'
			. ( 'slider' === $s['layout'] ? self::shelf_arrows() : '' )
			. '</div>';
	}

	/**
	 * Tell the page cache that a composed page changed. Saving its sections
	 * only touches the page's meta, which no page cache hears of — and a
	 * host's cache can hold a page for a week. The host's own optimiser is
	 * asked first (Proginter); elsewhere, the actions the well-known cache
	 * plugins fire, which most hosts mirror. The same courtesy the OC theme
	 * pays its catalogue (OC\Theme\Cache).
	 *
	 * @param int $page_id The page.
	 */
	public static function forget_page( int $page_id ): void {
		$urls = array( (string) get_permalink( $page_id ) );

		if ( (int) get_option( 'page_on_front' ) === $page_id ) {
			$urls[] = home_url( '/' );
		}

		clean_post_cache( $page_id );
		self::forget_urls( $urls );
	}

	/**
	 * Forget these addresses in whatever page cache is listening.
	 *
	 * @param string[] $urls Absolute URLs.
	 */
	public static function forget_urls( array $urls ): void {
		$host = array( '\Proginter_Optimizer_MU', 'purge_uri' );

		foreach ( array_values( array_unique( array_filter( $urls ) ) ) as $url ) {
			if ( is_callable( $host ) ) {
				$path = (string) wp_parse_url( $url, PHP_URL_PATH );
				call_user_func( $host, '' === $path ? '/' : $path );
			} else {
				do_action( 'w3tc_flush_url', $url );
				do_action( 'rocket_clean_files', array( $url ) );
			}
		}
	}

	/**
	 * The picture a category wears on a tile. The OC theme has a shared card
	 * image with its own fallbacks (card, then the banner, then the
	 * WooCommerce image); elsewhere it is the WooCommerce category image —
	 * the one Deliz calls the category's main picture — and on Deliz, failing
	 * that, the picture its categories menu shows beside the category.
	 *
	 * @param int $term_id Category.
	 */
	public static function cat_image_id( int $term_id ): int {
		if ( class_exists( '\OC\Theme\Category' ) ) {
			return \OC\Theme\Category::card_image_id( $term_id );
		}

		$id = absint( get_term_meta( $term_id, 'thumbnail_id', true ) );

		if ( $id < 1 && Host::is_deliz() ) {
			$id = Host::deliz_cat_icon( $term_id );
		}

		return $id;
	}

	/**
	 * The term meta a picture chosen in the composer is saved under: the
	 * OC theme's card image (which its category screen edits), or the
	 * WooCommerce category image everywhere else (Deliz's main picture).
	 */
	public static function cat_image_key(): string {
		return class_exists( '\OC\Theme\Category' ) ? '_oc_card_img' : 'thumbnail_id';
	}

	/**
	 * A line of words on the move.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function marquee( array $s ): string {
		$text = trim( (string) $s['text'] );

		if ( '' === $text ) {
			return '';
		}

		$style = '--ocb-mq-size:' . absint( $s['size'] ) . 'px;--ocb-mq-speed:' . absint( $s['speed'] ) . 's;--ocb-mq-angle:' . (int) $s['angle'] . 'deg;'
			. ( absint( $s['sizem'] ?? 0 ) > 0 ? '--ocb-mq-size-m:' . absint( $s['sizem'] ) . 'px;' : '' )
			. ( '' === $s['color'] ? '' : '--ocb-mq-color:' . $s['color'] . ';' )
			. ( '' === ( $s['bgc'] ?? '' ) ? '' : '--ocb-mq-bg:' . $s['bgc'] . ';' );

		// Four copies seed the loop; the script clones more if a wide screen
		// still shows a gap. With an address given, every pass is a link —
		// wherever the eye catches the words, the tap lands.
		$url   = trim( (string) ( $s['url'] ?? '' ) );
		$piece = '' !== $url
			? '<a class="ocb-mq__link" href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>'
			: '<span>' . esc_html( $text ) . '</span>';

		$strip = '<div class="ocb-mq ocb-mq--' . esc_attr( (string) $s['dir'] ) . ( 0 === (int) $s['angle'] ? '' : ' ocb-mq--tilt' ) . '" style="' . esc_attr( $style ) . '" data-ocb-mq>'
			. '<div class="ocb-mq__track">' . str_repeat( $piece, 4 ) . '</div>'
			. '</div>';

		// A turned strip needs head-room the section will not give it: the
		// section clips at its edge and a margin on the strip collapses out
		// through the wrappers and buys nothing. Padding on a wrapper of
		// its own cannot collapse.
		return 0 === (int) $s['angle']
			? $strip
			: '<div class="ocb-mq__room" style="--ocb-mq-angle:' . (int) $s['angle'] . 'deg">' . $strip . '</div>';
	}

	/**
	 * Whichever brand taxonomy this shop happens to have.
	 *
	 * Public because the editor's brand picker has to offer the same list
	 * the block will later render from.
	 */
	public static function brand_taxonomy(): string {
		foreach ( array( 'product_brand', 'pwb-brand', 'oc_brand' ) as $tax ) {
			if ( taxonomy_exists( $tax ) ) {
				return $tax;
			}
		}

		return '';
	}

	/**
	 * The logos.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function brands( array $s ): string {
		$taxonomy = self::brand_taxonomy();

		if ( '' === $taxonomy ) {
			return '';
		}

		$picks = array_values( array_filter( array_map( 'absint', (array) ( $s['picks'] ?? array() ) ) ) );

		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => empty( $picks ),
			'orderby'    => 'name',
		);

		if ( ! empty( $picks ) ) {
			// Chosen brands keep the order they were chosen in: the editor's
			// list is the running order, not the alphabet.
			$args['include'] = $picks;
			$args['orderby'] = 'include';
		}

		$terms = get_terms( $args );

		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return '';
		}

		$items = '';

		foreach ( $terms as $term ) {
			$thumb = absint( get_term_meta( $term->term_id, 'thumbnail_id', true ) );
			$logo  = $thumb > 0
				? wp_get_attachment_image(
					$thumb,
					'medium',
					false,
					array(
						'loading' => 'lazy',
						'alt'     => $term->name,
					)
				)
				: '<span class="ocb-brand__name">' . esc_html( $term->name ) . '</span>';
			$link  = get_term_link( $term );

			if ( is_wp_error( $link ) ) {
				continue;
			}

			$items .= '<a class="ocb-brand" href="' . esc_url( (string) $link ) . '">' . $logo . '</a>';
		}

		if ( '' === $items ) {
			return '';
		}

		$dlay = 'slider' === (string) $s['layout'] ? 'slider' : 'grid';
		$mlay = 'slider' === (string) ( $s['mlayout'] ?? 'grid' ) ? 'slider' : 'grid';

		$class = array(
			'ocb-brands',
			'ocb-brands--d-' . $dlay,
			'ocb-brands--m-' . $mlay,
			'ocb-brands--gap-' . (string) $s['gap'],
			'ocb-brands--' . ( 'rect' === (string) ( $s['shape'] ?? 'free' ) ? 'rect' : ( 'square' === (string) ( $s['shape'] ?? 'free' ) ? 'square' : 'free' ) ),
		);

		if ( 'colour' === (string) ( $s['bg'] ?? 'none' ) ) {
			$class[] = 'ocb-brands--tinted';
		}

		if ( 'slider' === $mlay && ! empty( $s['mpeek'] ) ) {
			$class[] = 'ocb-brands--m-peek';
		}

		$style = array(
			'--ocb-cols:' . max( 1, absint( $s['cols'] ) ),
			'--ocb-mcols:' . max( 1, absint( $s['mcols'] ?? 3 ) ),
			'--ocb-br-pad:' . max( 0, absint( $s['pad'] ?? 0 ) ) . 'px',
			// A share, not a length: the stylesheet multiplies it by what is
			// left of the tile once the padding is taken off.
			'--ocb-br-dlogo:' . round( max( 10, min( 100, absint( $s['logo'] ?? 100 ) ) ) / 100, 2 ),
			'--ocb-br-mlogo:' . round( max( 10, min( 100, absint( $s['mlogo'] ?? ( $s['logo'] ?? 100 ) ) ) ) / 100, 2 ),
			'--ocb-br-h:' . max( 40, absint( $s['height'] ?? 120 ) ) . 'px',
		);

		if ( 'colour' === (string) ( $s['bg'] ?? 'none' ) ) {
			$style[] = '--ocb-br-bg:' . self::colour( (string) ( $s['bgc'] ?? '' ), '#f5f5f5' );
		}

		// Grey and a little faded, or the logo's own colours at full strength.
		$dtone = 'colour' === (string) ( $s['tone'] ?? 'grey' );
		$mtone = 'colour' === (string) ( $s['mtone'] ?? ( $s['tone'] ?? 'grey' ) );

		$style[] = '--ocb-br-dgrey:' . ( $dtone ? '0' : '1' );
		$style[] = '--ocb-br-ddim:' . ( $dtone ? '1' : '.7' );
		$style[] = '--ocb-br-mgrey:' . ( $mtone ? '0' : '1' );
		$style[] = '--ocb-br-mdim:' . ( $mtone ? '1' : '.7' );

		// A slider on one device and a grid on the other still needs the
		// shelf script; it simply does nothing where the row is a grid.
		$shelf = 'slider' === $dlay || 'slider' === $mlay;

		$more = '';

		if ( ! empty( $s['more'] ) ) {
			$url = trim( (string) ( $s['moreurl'] ?? '' ) );

			if ( '' === $url ) {
				$url = self::brands_archive();
			}

			$label = trim( (string) ( $s['morelabel'] ?? '' ) );
			$label = '' !== $label ? $label : __( 'All the brands', 'oc-blocks' );

			if ( '' !== $url ) {
				$more = '<p class="ocb-brands__more"><a class="ocb-btn ocb-btn--theme" href="' . esc_url( $url ) . '">'
					. esc_html( $label ) . '</a></p>';
			}
		}

		return self::heading( $s )
			. '<div class="' . esc_attr( implode( ' ', $class ) ) . '" style="' . esc_attr( implode( ';', $style ) ) . '"'
			. ( $shelf ? ' data-ocb-shelf' : '' ) . '>'
			. '<div class="ocb-brands__row">' . $items . '</div>'
			. ( $shelf ? self::shelf_arrows() : '' )
			. '</div>'
			. $more;
	}

	/**
	 * Where "all the brands" goes when nothing was typed.
	 *
	 * The taxonomy's own archive if it has one; otherwise nowhere, and the
	 * button is left off rather than pointing at a page that is not there.
	 */
	private static function brands_archive(): string {
		$tax = self::brand_taxonomy();

		if ( '' === $tax ) {
			return '';
		}

		$object = get_taxonomy( $tax );

		if ( ! $object || empty( $object->rewrite['slug'] ) ) {
			return '';
		}

		return home_url( '/' . trim( (string) $object->rewrite['slug'], '/' ) . '/' );
	}

	/**
	 * A colour from the editor, or the fallback when it is not one.
	 *
	 * @param string $value Raw value.
	 * @param string $fallback Fallback colour.
	 */
	private static function colour( string $value, string $fallback ): string {
		$value = trim( $value );

		return preg_match( '/^#(?:[0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value ) ? $value : $fallback;
	}

	/**
	 * From the blog: the theme's own post cards when the theme is ours.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function posts( array $s ): string {
		$type = (string) ( $s['ptype'] ?? 'post' );
		$type = isset( Registry::post_types()[ $type ] ) ? $type : 'post';
		$args = array(
			'post_type'      => $type,
			'post_status'    => 'publish',
			'posts_per_page' => absint( $s['count'] ),
			'no_found_rows'  => true,
		);

		if ( 'manual' === $s['mode'] && ! empty( $s['picks'] ) ) {
			$args['post__in'] = array_map( 'absint', (array) $s['picks'] );
			$args['orderby']  = 'post__in';
		}

		$query = new \WP_Query( $args );

		if ( ! $query->have_posts() ) {
			return '';
		}

		// The theme's own cards, where the section asks for them and the
		// theme has some for this kind (Deliz's recipes).
		$theme = 'theme' === (string) ( $s['style'] ?? 'ocb' ) ? Host::theme_cards( $type, $query->posts ) : '';

		$cards = '';

		if ( '' === $theme ) {
			foreach ( $query->posts as $post ) {
				$cards .= self::post_card( $post, ! empty( $s['date'] ), ! empty( $s['excerpt'] ) );
			}
		}

		$more = '';

		if ( ! empty( $s['all'] ) ) {
			$url = trim( (string) ( $s['allurl'] ?? '' ) );

			if ( '' === $url && 'post' === $type ) {
				$blog = absint( get_option( 'page_for_posts' ) );
				$url  = $blog > 0 ? (string) get_permalink( $blog ) : '';
			} elseif ( '' === $url ) {
				$url = (string) get_post_type_archive_link( $type );
			}

			$url  = '' !== $url ? $url : home_url( '/' );
			$text = '' !== trim( (string) $s['alltext'] ) ? (string) $s['alltext'] : ( 'post' === $type ? __( 'To the blog', 'oc-blocks' ) : __( 'See them all', 'oc-blocks' ) );

			$more = '<p class="ocb__more"><a class="ocb-btn ocb-btn--theme" href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a></p>';
		}

		// The theme's cards stand in its own grid, or — as a slider — in a
		// scrolling row of the same cards, with the shelf's arrows.
		if ( '' !== $theme ) {
			$row = 'slider' === (string) ( $s['layout'] ?? 'grid' );

			return self::heading( $s )
				. '<div class="ocb-posts-theme' . ( $row ? ' ocb-posts-theme--slider" data-ocb-shelf' : '"' ) . '>'
				. $theme
				. ( $row ? self::shelf_arrows() : '' )
				. '</div>'
				. $more;
		}

		$slider = 'slider' === (string) ( $s['layout'] ?? 'grid' );

		return self::heading( $s )
			. '<div class="ocb-posts-wrap"' . ( $slider ? ' data-ocb-shelf' : '' ) . '>'
			. '<div class="ocb-posts ocb-posts--c-' . esc_attr( '' !== (string) ( $s['corners'] ?? '' ) ? (string) $s['corners'] : 'soft' ) . ( $slider ? ' ocb-posts--slider' : '' ) . ' ocb-posts--m' . esc_attr( '' !== (string) ( $s['mlay'] ?? '' ) ? (string) $s['mlay'] : '1' ) . '" style="--ocb-cols:' . min( 4, max( 1, absint( $s['count'] ) ) ) . '">' . $cards . '</div>'
			. ( $slider ? self::shelf_arrows() : '' )
			. '</div>'
			. $more;
	}

	/**
	 * A post's summary without asking WordPress for one: get_the_excerpt()
	 * builds a missing excerpt by running the content filter, and that is
	 * the filter this composer lives on.
	 *
	 * @param \WP_Post $post  The post.
	 * @param int      $words How many words.
	 */
	public static function post_excerpt( \WP_Post $post, int $words ): string {
		$field = '' !== trim( (string) $post->post_excerpt ) ? 'excerpt' : 'content';
		$text  = 'excerpt' === $field ? (string) $post->post_excerpt : (string) $post->post_content;

		/**
		 * A post's words as a card shows them. The card reads the post
		 * itself, past the filters a loop would run, so a translation
		 * plugin hands the field back here in the page's language.
		 *
		 * @param string   $text  The excerpt, or the content when there is none.
		 * @param \WP_Post $post  The post.
		 * @param string   $field 'excerpt' or 'content'.
		 */
		$text = (string) apply_filters( 'oc_blocks_post_text', $text, $post, $field );
		$text = wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $text ) ) );

		return wp_trim_words( $text, $words );
	}

	/**
	 * The words a composed page is made of, in reading order: headings and
	 * paragraphs, nothing else. A page built here has an empty post_content,
	 * so anything reading the post for a summary — a search result, a share
	 * card, the SEO description — would otherwise find nothing at all.
	 *
	 * @param int $page_id Page id.
	 * @param int $limit   Longest answer, in characters.
	 */
	public static function words_of( int $page_id, int $limit = 300 ): string {
		$want = array( 'eyebrow', 'heading', 'text', 'fheading', 'ftext', 'sub' );
		$out  = array();

		foreach ( Registry::sections( $page_id ) as $section ) {
			if ( empty( $section['on'] ) ) {
				continue;
			}

			foreach ( $want as $key ) {
				$bit = trim( (string) ( $section[ $key ] ?? '' ) );

				if ( '' !== $bit ) {
					$out[] = $bit;
				}
			}

			if ( mb_strlen( implode( ' ', $out ) ) >= $limit ) {
				break;
			}
		}

		$text = trim( (string) preg_replace( '/\s+/u', ' ', implode( '. ', $out ) ) );

		return mb_strlen( $text ) > $limit ? rtrim( mb_substr( $text, 0, $limit ) ) : $text;
	}

	/**
	 * One post card — the blog's own when the OC theme is running.
	 *
	 * @param \WP_Post $post    Post.
	 * @param bool     $date    Show the date.
	 * @param bool     $excerpt Show the excerpt.
	 * @return string
	 */
	private static function post_card( \WP_Post $post, bool $date, bool $excerpt ): string {
		$link  = (string) get_permalink( $post );
		$thumb = get_the_post_thumbnail( $post, 'medium_large', array( 'loading' => 'lazy' ) );

		$out = '<article class="ocb-post">';

		if ( '' !== $thumb ) {
			$out .= '<a class="ocb-post__pic" href="' . esc_url( $link ) . '" tabindex="-1" aria-hidden="true">' . $thumb . '</a>';
		}

		if ( $date ) {
			$out .= '<time class="ocb-post__date">' . esc_html( (string) get_the_date( '', $post ) ) . '</time>';
		}

		$out .= '<h3 class="ocb-post__title"><a href="' . esc_url( $link ) . '">' . esc_html( get_the_title( $post ) ) . '</a></h3>';

		if ( $excerpt ) {
			$out .= '<p class="ocb-post__x">' . esc_html( self::post_excerpt( $post, 18 ) ) . '</p>';
		}

		return $out . '</article>';
	}

	/**
	 * Shop the Look: rooms with tagged products. Each room is a picture with
	 * its spots; the visitor walks the products — and the rooms — with one
	 * pair of arrows, or by tapping a spot. Old single-picture sections are
	 * read as one room.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function look( array $s ): string {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return '';
		}

		$scenes = (array) ( $s['scenes'] ?? array() );

		// A section saved before rooms existed carries img + spots directly.
		if ( empty( $scenes ) && ! empty( $s['spots'] ) && ! empty( $s['img'] ) ) {
			$scenes = array(
				array(
					'heading' => '',
					'img'     => $s['img'],
					'imgm'    => $s['imgm'] ?? 0,
					'spots'   => $s['spots'],
				),
			);
		}

		$pics  = '';
		$cards = '';
		$at    = 0;
		$sc    = 0;

		foreach ( $scenes as $scene ) {
			$dsk = absint( $scene['img'] ?? 0 ) > 0 ? (string) wp_get_attachment_image_url( absint( $scene['img'] ), 'full' ) : '';

			if ( '' === $dsk ) {
				continue;
			}

			$mob   = absint( $scene['imgm'] ?? 0 ) > 0 ? (string) wp_get_attachment_image_url( absint( $scene['imgm'] ), 'large' ) : '';
			$spots = '';
			$any   = false;

			foreach ( (array) ( $scene['spots'] ?? array() ) as $spot ) {
				$product = wc_get_product( absint( $spot['id'] ?? 0 ) );

				if ( ! $product || 'publish' !== $product->get_status() ) {
					continue;
				}

				$any = true;
				$img = $product->get_image_id() ? (string) wp_get_attachment_image_url( (int) $product->get_image_id(), 'large' ) : '';
				// The card's picture with its srcset and own size — it is shown at most 320px wide.
				$img_tag = $product->get_image_id() ? (string) wp_get_attachment_image(
					(int) $product->get_image_id(),
					'large',
					false,
					array(
						'alt'      => '',
						'loading'  => 'lazy',
						'decoding' => 'async',
						'sizes'    => '(max-width: 782px) 80vw, 320px',
					)
				) : '';

				$spots .= sprintf(
					'<button type="button" class="ocb-look__spot%s" style="--x:%d%%;--y:%d%%" data-ocb-spot="%d" aria-label="%s"><i></i></button>',
					0 === $at ? ' is-on' : '',
					absint( $spot['x'] ?? 50 ),
					absint( $spot['y'] ?? 50 ),
					$at,
					esc_attr( $product->get_name() )
				);

				// The story strip's add button: a simple product adds through
				// Woo's own ajax; anything with options opens the theme's
				// quick-pick panel (its handler answers a.oc-card-atc).
				$simple = $product->is_type( 'simple' ) && $product->is_purchasable() && $product->is_in_stock();
				$plus   = function_exists( 'get_theme_mod' ) && 'plus' === get_theme_mod( 'oc_card_atc_icon', 'cart' );
				// The desktop button wears the catalogue's own shape setting.
				$sq    = function_exists( 'get_theme_mod' ) && 'circle' !== get_theme_mod( 'oc_card_atc_shape', 'circle' );
				$shape = $sq ? ' ocb-look__cadd--sh-square' : '';

				if ( ! $product->is_in_stock() ) {
					// Sold out: a bell — the product page carries the
					// back-in-stock signup.
					$add = '<a class="ocb-look__cadd ocb-look__cadd--oos add_to_cart_button product_type_variable' . $shape . '" data-product_id="' . absint( $product->get_id() ) . '" href="' . esc_url( (string) $product->get_permalink() ) . '" aria-label="' . esc_attr__( 'Notify me when back', 'oc-blocks' ) . '">'
						. '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10.5 21a2 2 0 0 0 3 0"/></svg>'
						. '</a>';
				} else {
					// A product with sizes opens the quick pick right here (any
					// theme but OC's, whose own panel answers the button); the
					// product page stays the link's own way for anything else.
					$pick = ! $simple && $product->is_type( 'variable' ) && Pick::on();

					$add = '<a class="ocb-look__cadd add_to_cart_button' . ( $simple ? ' ajax_add_to_cart' : ' product_type_variable' ) . $shape . '"'
						. ( $pick ? ' data-ocb-pick="1"' : '' )
						. ' href="' . esc_url( $simple ? '?add-to-cart=' . $product->get_id() : (string) $product->get_permalink() ) . '"'
						. ' data-quantity="1" data-product_id="' . absint( $product->get_id() ) . '" rel="nofollow" aria-label="' . esc_attr__( 'Add to cart', 'oc-blocks' ) . '">'
						. ( $plus
							? '<svg class="ocb-look__cadd-i" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>'
							// The cart the header wears, when the theme says which.
							: ( function_exists( 'oc_cart_icon_mark' )
								? oc_cart_icon_mark( 'ocb-look__cadd-i' )
								: '<svg class="ocb-look__cadd-i" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="20" r="1.6"/><circle cx="17" cy="20" r="1.6"/><path d="M3 3h2.5l2.2 11.2a1.6 1.6 0 0 0 1.6 1.3h7.6a1.6 1.6 0 0 0 1.6-1.3L20 7H6"/></svg>' ) )
						. '<svg class="ocb-look__cadd-ok" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4.5 12.5l5 5 10-11"/></svg>'
					. '<span class="ocb-look__cadd-n" hidden></span>'
						. '</a>';
				}

				// The catalogue's own colour swatches, when the product has
				// them — the same row the category cards wear.
				$swatches = '';

				if ( class_exists( '\\OC\\Theme\\Variations' ) ) {
					$prev_product       = $GLOBALS['product'] ?? null;
					$GLOBALS['product'] = $product;
					ob_start();
					( new \OC\Theme\Variations() )->loop_colors();
					$swatches           = trim( (string) ob_get_clean() );
					$GLOBALS['product'] = $prev_product;
				}

				// The swatch row obeys the catalogue's own placement setting:
				// above the title, or below the words (the default).
				$sw_above = function_exists( 'get_theme_mod' ) && 'above' === get_theme_mod( 'oc_colors_loop_pos', 'below' );

				$cards .= '<div class="ocb-look__card' . ( 0 === $at ? ' is-on' : '' ) . '" data-ocb-card="' . $at . '" data-ocb-scene="' . $sc . '">'
					. '<div class="ocb-look__cmedia">'
					. ( '' === $img ? '' : '<a class="ocb-look__cimg" href="' . esc_url( (string) $product->get_permalink() ) . '" aria-label="' . esc_attr( (string) $product->get_name() ) . '">' . ( '' !== $img_tag ? $img_tag : '<img src="' . esc_url( $img ) . '" alt="" loading="lazy" decoding="async">' ) . '</a>' )
					. $add
					. '</div>'
					. ( $sw_above ? $swatches : '' )
					. '<h3 class="ocb-look__cname"><a href="' . esc_url( (string) $product->get_permalink() ) . '">' . esc_html( $product->get_name() ) . '</a></h3>'
					. '<div class="ocb-look__cprice">' . $product->get_price_html() . '</div>'
					. ( $sw_above ? '' : $swatches )
					. '<a class="ocb-btn ocb-btn--theme ocb-look__cgo" href="' . esc_url( (string) $product->get_permalink() ) . '">' . esc_html__( 'View product', 'oc-blocks' ) . '</a>'
					. '</div>';

				++$at;
			}

			if ( ! $any ) {
				continue;
			}

			// The canvas carries the picture's true aspect ratio, so the whole
			// photo always shows (letterboxed when the screen disagrees) and
			// the spot percentages land on the very pixels the editor meant —
			// whatever shape the client's pictures are.
			$dmeta = wp_get_attachment_metadata( absint( $scene['img'] ) );
			$ard   = ! empty( $dmeta['width'] ) && ! empty( $dmeta['height'] ) ? absint( $dmeta['width'] ) . ' / ' . absint( $dmeta['height'] ) : '';
			$arm   = '';

			if ( '' !== $mob ) {
				$mmeta = wp_get_attachment_metadata( absint( $scene['imgm'] ) );
				$arm   = ! empty( $mmeta['width'] ) && ! empty( $mmeta['height'] ) ? absint( $mmeta['width'] ) . ' / ' . absint( $mmeta['height'] ) : '';
			}

			$canvas_style = ( '' !== $ard ? '--ocb-ard:' . $ard . ';' : '' ) . ( '' !== $arm ? '--ocb-arm:' . $arm . ';' : '' );

			// The picture with its srcset and own size; every scene after the first waits to be needed.
			$dsk_tag = (string) wp_get_attachment_image(
				absint( $scene['img'] ),
				'full',
				false,
				array(
					'alt'      => '',
					'decoding' => 'async',
					'sizes'    => '100vw',
					'loading'  => 0 === $sc && self::$first_section ? 'eager' : 'lazy',
				)
			);

			$mob_set = '' !== $mob ? (string) wp_get_attachment_image_srcset( absint( $scene['imgm'] ), 'large' ) : '';

			$pics .= '<div class="ocb-look__scene' . ( 0 === $sc ? ' is-on' : '' ) . '" data-ocb-lscene="' . $sc . '">'
				. '<div class="ocb-look__canvas"' . ( '' !== $canvas_style ? ' style="' . esc_attr( $canvas_style ) . '"' : '' ) . '>'
				. '<picture>'
				. ( '' === $mob ? '' : '<source media="(max-width: 782px)" srcset="' . esc_attr( '' !== $mob_set ? $mob_set : $mob ) . '" sizes="100vw">' )
				. ( '' !== $dsk_tag ? $dsk_tag : '<img src="' . esc_url( $dsk ) . '" alt="" decoding="async">' )
				. '</picture>'
				. $spots
				. '</div>'
				. '</div>';

			++$sc;
		}

		if ( 0 === $at ) {
			return '';
		}

		$snav = $sc > 1
			? '<button type="button" class="ocb-arr ocb-arr--prev ocb-look__snav" data-ocb-scene-go="-1" aria-label="prev room"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 5l-7 7 7 7"/></svg></button>'
			. '<button type="button" class="ocb-arr ocb-arr--next ocb-look__snav" data-ocb-scene-go="1" aria-label="next room"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9.5 5l7 7-7 7"/></svg></button>'
			: '';

		$gap = isset( $s['gap'] ) && '' !== (string) $s['gap'] ? max( 0, min( 120, absint( $s['gap'] ) ) ) : 32;

		return '<div class="ocb-look ocb-look--' . esc_attr( (string) $s['side'] ) . '" style="--ocb-look-gap:' . $gap . 'px" data-ocb-look>'
			. '<div class="ocb-look__pic" style="--ocb-look-w:' . max( 40, min( 100, absint( $s['size'] ?? 100 ) ) ) . '%;--ocb-look-mw:' . max( 50, min( 100, absint( $s['msize'] ?? 88 ) ) ) . '%">' . $pics . $snav . '</div>'
			// The close stands outside the strip: fixed to the screen, so the
			// strip's entry animation never drags it along.
			. '<button type="button" class="ocb-look__close" data-ocb-look-close aria-label="' . esc_attr__( 'Close', 'oc-blocks' ) . '"><span class="ocb-look__grab" aria-hidden="true"></span></button>'
			. '<div class="ocb-look__side">'
			. '<div class="ocb-look__cards">' . $cards . '</div>'
			. ( $at > 1
				? '<div class="ocb-look__nav">'
					. '<button type="button" class="ocb-arr ocb-arr--prev" data-ocb-go="-1" aria-label="' . esc_attr__( 'Previous', 'oc-blocks' ) . '"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 5l-7 7 7 7"/></svg></button>'
					. '<span class="ocb-look__count"><b>1</b> / ' . $at . '</span>'
					. '<button type="button" class="ocb-arr ocb-arr--next" data-ocb-go="1" aria-label="' . esc_attr__( 'Next', 'oc-blocks' ) . '"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9.5 5l7 7-7 7"/></svg></button>'
					. '</div>'
				: '' )
			. '</div>'
			. '<button type="button" class="ocb-look__open" data-ocb-look-open>' . esc_html__( 'Show the products', 'oc-blocks' ) . '</button>'
			. '</div>';
	}


	/**
	 * Picture & words: an editorial split — media standing on one side, a
	 * short story on the other. Three arrangements, sides swappable.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function media( array $s ): string {
		$img = static function ( int $id, string $css_class ): string {
			// wp_get_attachment_image: srcset, sizes and the picture's own width/height.
			$tag = $id > 0 ? (string) wp_get_attachment_image(
				$id,
				'large',
				false,
				array(
					'alt'      => '',
					'loading'  => 'lazy',
					'decoding' => 'async',
					'sizes'    => '(max-width: 782px) 100vw, 50vw',
				)
			) : '';

			return '' === $tag ? '' : '<figure class="' . esc_attr( $css_class ) . '">' . $tag . '</figure>';
		};

		$preset = (string) $s['preset'];
		$main   = $img( absint( $s['img1'] ), 'ocb-ed__main' );

		// In the single arrangement a video may BE the picture.
		if ( 'single' === $preset && '' !== (string) $s['vid'] ) {
			$main = '<figure class="ocb-ed__main ocb-ed__main--vid"><video src="' . esc_url( (string) $s['vid'] ) . '" autoplay muted loop playsinline preload="metadata"></video></figure>';
		}

		if ( '' === $main ) {
			return '';
		}

		$media = $main;

		if ( 'overlap' === $preset && '' !== (string) $s['vid'] ) {
			$media .= '<div class="ocb-ed__film"><video src="' . esc_url( (string) $s['vid'] ) . '" autoplay muted loop playsinline preload="metadata"></video></div>';
		}

		if ( 'duo' === $preset || 'canvas' === $preset ) {
			$media .= $img( absint( $s['img2'] ), 'ocb-ed__second' );
		}

		$words = '';

		if ( '' !== trim( (string) $s['eyebrow'] ) ) {
			$words .= '<span class="ocb-ed__eyebrow">' . esc_html( (string) $s['eyebrow'] ) . '</span>';
		}

		if ( '' !== trim( (string) $s['heading'] ) ) {
			$tag    = Registry::heading_tag( $s );
			$words .= '<' . $tag . ' class="ocb-ed__h">' . esc_html( (string) $s['heading'] ) . '</' . $tag . '>';
		}

		if ( '' !== trim( (string) $s['text'] ) ) {
			$words .= '<div class="ocb-ed__text">' . wp_kses_post( wpautop( (string) $s['text'] ) ) . '</div>';
		}

		if ( '' !== trim( (string) $s['cta'] ) && '' !== (string) $s['url'] ) {
			$words .= '<p class="ocb-ed__go"><a class="ocb-btn ocb-btn--theme" href="' . esc_url( (string) $s['url'] ) . '">' . esc_html( (string) $s['cta'] ) . '</a></p>';
		}

		return '<div class="ocb-ed ocb-ed--' . esc_attr( $preset ) . ' ocb-ed--c-' . esc_attr( '' !== (string) ( $s['corners'] ?? '' ) ? (string) $s['corners'] : 'soft' ) . ( 'end' === (string) $s['side'] ? ' ocb-ed--flip' : '' ) . '">'
			. '<div class="ocb-ed__media">' . $media . '</div>'
			. '<div class="ocb-ed__words">' . $words . '</div>'
			. '</div>';
	}

	/**
	 * The scrolling story: the picture holds its place while the words
	 * scroll past it in chapters; each chapter brings its own picture, and
	 * when the last one ends the page simply carries on.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function scrolly( array $s ): string {
		$frames = '';
		$steps  = '';
		$at     = 0;
		$ratio  = '';

		foreach ( (array) $s['steps'] as $step ) {
			$media = '';

			if ( '' !== $step['vid'] ) {
				$media = '<video src="' . esc_url( (string) $step['vid'] ) . '" autoplay muted loop playsinline preload="metadata"></video>';
			} elseif ( $step['img'] > 0 ) {
				$meta = wp_get_attachment_image_src( (int) $step['img'], 'full' );
				$url  = is_array( $meta ) ? (string) $meta[0] : '';

				if ( '' !== $url ) {
					$media = (string) wp_get_attachment_image(
						(int) $step['img'],
						'large',
						false,
						array(
							'alt'      => '',
							'loading'  => 'lazy',
							'decoding' => 'async',
							'sizes'    => '(max-width: 782px) 100vw, 50vw',
						)
					);

					if ( '' === $media ) {
						$media = '<img src="' . esc_url( $url ) . '" alt="" loading="lazy" decoding="async">';
					}

					// "Natural" takes the first picture's own proportions.
					if ( '' === $ratio && ! empty( $meta[1] ) && ! empty( $meta[2] ) ) {
						$ratio = absint( $meta[1] ) . '/' . absint( $meta[2] );
					}
				}
			}

			if ( '' === $media && '' === trim( (string) $step['heading'] ) && '' === trim( (string) $step['text'] ) ) {
				continue;
			}

			$frames .= '<div class="ocb-sc__frame' . ( 0 === $at ? ' is-on' : '' ) . '" data-ocb-frame="' . $at . '">' . $media . '</div>';

			// On a phone the chapters trade places instead of stacking: the
			// words ride inside the pinned stage and crossfade with it.
			$mtexts = ( $mtexts ?? '' ) . '<div class="ocb-sc__mtext' . ( 0 === $at ? ' is-on' : '' ) . '" data-ocb-mstep="' . $at . '">'
				. ( '' === $step['heading'] ? '' : '<h3>' . esc_html( (string) $step['heading'] ) . '</h3>' )
				. ( '' === $step['text'] ? '' : '<div class="ocb-sc__words">' . wpautop( esc_html( (string) $step['text'] ) ) . '</div>' )
				. '</div>';

			// The chapter's words sit in a box of their own inside the tall
			// step. The step is most of a screen high and its content rides
			// in the middle, so a fade timed to the step would start while
			// the words were still sitting in plain view; timed to this box
			// it starts when the words themselves reach the edge — and the
			// heading and its paragraph go together rather than one leading.
			$steps .= '<div class="ocb-sc__step" data-ocb-step="' . $at . '"><div class="ocb-sc__chapter">'
				. ( '' === $step['heading'] ? '' : '<h3>' . esc_html( (string) $step['heading'] ) . '</h3>' )
				. ( '' === $step['text'] ? '' : '<div class="ocb-sc__words">' . wpautop( esc_html( (string) $step['text'] ) ) . '</div>' )
				. '</div></div>';

			++$at;
		}

		if ( 0 === $at ) {
			return '';
		}

		// A row of dots that fills as the story is read: one for every
		// chapter, lit up to and including the one on stage, so it says both
		// how far in you are and how much is left. Buttons rather than marks,
		// because a thing that shows position invites a press, and a press
		// that does nothing reads as a fault.
		$dots = '';

		if ( $at > 1 ) {
			for ( $d = 0; $d < $at; $d++ ) {
				$dots .= sprintf(
					'<button type="button" class="ocb-sc__dot%1$s" data-ocb-dot="%2$d" aria-label="%3$s"></button>',
					0 === $d ? ' is-filled' : '',
					$d,
					esc_attr(
						sprintf(
							/* translators: 1: chapter number, 2: how many chapters there are. */
							__( 'Chapter %1$d of %2$d', 'oc-blocks' ),
							$d + 1,
							$at
						)
					)
				);
			}

			$dots = '<div class="ocb-sc__dots" data-ocb-dots>' . $dots . '</div>';
		}

		$shape = (string) ( $s['shape'] ?? 'tall' );
		$shape = 'natural' === $shape && '' === $ratio ? 'tall' : $shape;

		return '<div class="ocb-sc ocb-sc--' . esc_attr( (string) $s['side'] ) . ' ocb-sc--shape-' . esc_attr( $shape ) . '"'
			. ( 'natural' === $shape ? ' style="--ocb-sc-ar:' . esc_attr( $ratio ) . '"' : '' ) . ' data-ocb-sc>'
			. '<div class="ocb-sc__pin"><div class="ocb-sc__stage">' . $frames . $dots . '</div>'
			. '<div class="ocb-sc__mtexts">' . ( $mtexts ?? '' ) . '</div></div>'
			. '<div class="ocb-sc__flow">' . $steps . '</div>'
			. '</div>';
	}

	/**
	 * An OC Story gallery through the plugin's own shortcode, which carries
	 * its own assets. Quiet when the plugin is away.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function story( array $s ): string {
		if ( ! shortcode_exists( 'oc_story' ) ) {
			return '';
		}

		$atts = 'center' === (string) ( $s['align'] ?? '' ) ? ' align="center"' : '';

		if ( '' !== trim( (string) $s['placement'] ) ) {
			$atts .= ' placement="' . esc_attr( (string) $s['placement'] ) . '"';
		}

		if ( $s['size'] > 0 ) {
			$atts .= ' size="' . absint( $s['size'] ) . '"';
		}

		$atts .= ' labels="' . ( empty( $s['labels'] ) ? 'no' : 'yes' ) . '"';

		if ( $s['max'] > 0 ) {
			$atts .= ' max="' . absint( $s['max'] ) . '"';
		}

		$html = do_shortcode( '[oc_story' . $atts . ']' );

		return '' === trim( $html ) ? '' : self::heading( $s ) . $html;
	}

	/**
	 * OC Reviews through its own shortcode — slider, grid or wall, with the
	 * plugin's own assets and rules. Quiet when the plugin is away.
	 *
	 * @param array<string,mixed> $s Section.
	 * @return string
	 */
	private static function reviews( array $s ): string {
		if ( ! shortcode_exists( 'oc_reviews' ) ) {
			return '';
		}

		$atts = ' layout="' . esc_attr( (string) $s['layout'] ) . '"'
			. ' count="' . absint( $s['count'] ) . '"'
			. ' columns="' . absint( $s['cols'] ) . '"'
			. ' min_rating="' . absint( $s['min_rating'] ) . '"'
			. ' has_media="' . ( empty( $s['media'] ) ? 'no' : 'yes' ) . '"';

		if ( 'featured' === $s['source'] ) {
			$atts .= ' source="featured"';
		} elseif ( 'category' === $s['source'] && $s['cat'] > 0 ) {
			$term = get_term( absint( $s['cat'] ), 'product_cat' );

			if ( $term instanceof \WP_Term ) {
				$atts .= ' source="category" ids="' . absint( $term->term_id ) . '"';
			}
		}

		if ( $s['autoplay'] > 0 ) {
			$atts .= ' autoplay="' . absint( $s['autoplay'] ) . '"';
		}

		$html = do_shortcode( '[oc_reviews' . $atts . ']' );

		if ( '' === trim( $html ) ) {
			return '';
		}

		if ( 'center' === (string) ( $s['align'] ?? '' ) ) {
			$html = '<div class="ocb-alignc">' . $html . '</div>';
		}

		return self::heading( $s ) . $html;
	}

	/**
	 * Questions and answers, folded, with FAQ schema for the search results.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function faq( array $s ): string {
		$rows = array();

		foreach ( (array) $s['items'] as $row ) {
			$q = trim( (string) ( $row['q'] ?? '' ) );
			$a = trim( (string) ( $row['a'] ?? '' ) );

			if ( '' !== $q && '' !== $a ) {
				$rows[] = array(
					'q' => $q,
					'a' => $a,
				);
			}
		}

		if ( empty( $rows ) ) {
			return '';
		}

		$items = '';

		foreach ( $rows as $at => $row ) {
			$open   = 0 === $at && 'first' === (string) $s['open'];
			$items .= '<div class="ocb-faq__item' . ( $open ? ' is-open' : '' ) . '">'
				. '<button type="button" class="ocb-faq__q" aria-expanded="' . ( $open ? 'true' : 'false' ) . '">'
				. '<span>' . esc_html( $row['q'] ) . '</span>'
				. '<span class="ocb-faq__chev" aria-hidden="true"></span>'
				. '</button>'
				. '<div class="ocb-faq__a"><div class="ocb-faq__body">' . wp_kses_post( wpautop( $row['a'] ) ) . '</div></div>'
				. '</div>';
		}

		$schema = '';

		if ( ! empty( $s['schema'] ) ) {
			$entities = array();

			foreach ( $rows as $row ) {
				$entities[] = array(
					'@type'          => 'Question',
					'name'           => $row['q'],
					'acceptedAnswer' => array(
						'@type' => 'Answer',
						'text'  => $row['a'],
					),
				);
			}

			$schema = '<script type="application/ld+json">' . wp_json_encode(
				array(
					'@context'   => 'https://schema.org',
					'@type'      => 'FAQPage',
					'mainEntity' => $entities,
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			) . '</script>';
		}

		return self::heading( $s ) . '<div class="ocb-faq" data-ocb-faq>' . $items . '</div>' . $schema;
	}

	/**
	 * Picture tiles: each a link — picture, a small line, a title, a few
	 * words and a button — laid out as a regular grid or one of the special
	 * arrangements, with what the phone does differently set apart. The
	 * whole tile is the link, so a keyboard meets each tile once and the
	 * button is its visible promise.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function tiles( array $s ): string {
		$rows = array();

		foreach ( (array) ( $s['items'] ?? array() ) as $row ) {
			if ( absint( $row['img'] ?? 0 ) > 0 || '' !== trim( (string) ( $row['title'] ?? '' ) ) ) {
				$rows[] = $row;
			}
		}

		if ( empty( $rows ) ) {
			return '';
		}

		$special = 'special' === (string) $s['grid'];
		$preset  = $special ? (string) $s['preset'] : 'grid';
		$cols    = max( 1, min( 6, absint( $s['cols'] ) ) );
		$mcols   = '2' === (string) $s['mcols'] ? 2 : 1;
		$over    = array( 'cc', 'bs', 'bc', 'ts' );
		$pos     = (string) $s['pos'];

		// The phone: a regular grid stays a grid; a special layout takes
		// the phone shape that suits it — the ones built on a large tile
		// keep it large over a pair of columns, the ones that open or slide
		// become a swipe slider.
		$mlay = (string) $s['mlay'];

		if ( 'auto' === $mlay ) {
			$mlay = ! $special ? 'grid' : ( in_array( $preset, array( 'accordion', 'ribbon' ), true ) ? 'slider' : 'lead' );
		}

		$mpos = array(
			'same'  => $pos,
			'over'  => 'bs',
			'under' => 'us',
		)[ (string) $s['mpos'] ] ?? $pos;

		$classes = array(
			'ocb-tl',
			'ocb-tl--' . $preset,
			'ocb-tl--pos-' . $pos,
			'ocb-tl--mpos-' . $mpos,
			'ocb-tl--' . ( in_array( $pos, $over, true ) ? 'over' : 'under' ) . '-d',
			'ocb-tl--' . ( in_array( $mpos, $over, true ) ? 'over' : 'under' ) . '-m',
			'ocb-tl--t-' . (string) $s['tstyle'],
			'ocb-tl--ts-' . (string) $s['tsize'],
			'ocb-tl--b-' . (string) $s['btn'],
			'ocb-tl--h-' . (string) $s['hover'],
			'ocb-tl--gap-' . (string) $s['gap'],
			'ocb-tl--r-' . (string) $s['corners'],
			'ocb-tl--m-' . $mlay,
		);

		if ( empty( $s['mtext'] ) ) {
			$classes[] = 'ocb-tl--mnotext';
		}

		if ( 2 === $mcols && 'grid' === $mlay ) {
			$classes[] = 'ocb-tl--mc2';
		}

		$ratios = array(
			'sq' => '1 / 1',
			'pt' => '4 / 5',
			'tl' => '2 / 3',
			'ls' => '4 / 3',
			'wd' => '16 / 9',
		);
		$style  = '--ocb-tl-cols:' . $cols . ';--ocb-tl-mcols:' . $mcols . ';--ocb-tl-ratio:' . ( $ratios[ (string) $s['ratio'] ] ?? '4 / 5' ) . ';';

		if ( '' !== (string) $s['tink'] ) {
			$style .= '--ocb-tl-ink:' . $s['tink'] . ';';
		}

		if ( '' !== (string) $s['tpanel'] ) {
			$style .= '--ocb-tl-panel:' . $s['tpanel'] . ';';
		}

		$arrow = '<svg class="ocb-tl__arw" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
		$btn   = (string) $s['btn'];
		$tiles = '';

		foreach ( $rows as $at => $row ) {
			$img    = absint( $row['img'] ?? 0 );
			$imgm   = absint( $row['imgm'] ?? 0 );
			$kicker = trim( (string) ( $row['kicker'] ?? '' ) );
			$title  = trim( (string) ( $row['title'] ?? '' ) );
			$text   = trim( (string) ( $row['text'] ?? '' ) );
			$cta    = trim( (string) ( $row['cta'] ?? '' ) );
			$url    = trim( (string) ( $row['url'] ?? '' ) );

			// The picture's size in the layout, for the browser's choice of file.
			$big   = $special && 0 === $at && in_array( $preset, array( 'bento', 'split' ), true );
			$share = $special ? ( $big ? 66 : 34 ) : (int) ceil( 100 / $cols );
			$sizes = '(max-width: 782px) ' . ( 'slider' === $mlay ? '80' : ( 2 === $mcols && ! ( 'lead' === $mlay && 0 === $at ) ? '50' : '100' ) ) . 'vw, ' . $share . 'vw';
			$pic   = '';

			if ( $img > 0 ) {
				$tag = (string) wp_get_attachment_image(
					$img,
					'large',
					false,
					array(
						'alt'      => '',
						'loading'  => self::$first_section && $at < 3 ? 'eager' : 'lazy',
						'decoding' => 'async',
						'sizes'    => $sizes,
					)
				);
				$set = $imgm > 0 ? (string) wp_get_attachment_image_srcset( $imgm, 'large' ) : '';

				if ( '' === $set && $imgm > 0 ) {
					$set = (string) wp_get_attachment_image_url( $imgm, 'large' );
				}

				$pic = '' === $set ? $tag : '<picture><source media="(max-width: 782px)" srcset="' . esc_attr( $set ) . '" sizes="' . esc_attr( 'slider' === $mlay ? '80vw' : ( 2 === $mcols ? '50vw' : '100vw' ) ) . '">' . $tag . '</picture>';
			}

			$button = '';

			if ( 'none' !== $btn && '' !== $cta ) {
				$button = 'theme' === $btn
					? '<span class="ocb-tl__btn ocb-btn ocb-btn--theme">' . esc_html( $cta ) . '</span>'
					: '<span class="ocb-tl__btn"><span class="ocb-tl__bw">' . esc_html( $cta ) . '</span>' . $arrow . '</span>';
			}

			$words = ( '' === $kicker ? '' : '<span class="ocb-tl__kicker">' . esc_html( $kicker ) . '</span>' )
				. ( '' === $title ? '' : '<h3 class="ocb-tl__title"><span>' . esc_html( $title ) . '</span></h3>' )
				. ( '' === $text ? '' : '<p class="ocb-tl__text">' . esc_html( $text ) . '</p>' )
				. $button;

			$inner = '<div class="ocb-tl__pic">' . $pic . '<span class="ocb-tl__glint" aria-hidden="true"></span></div>'
				. ( '' === $words ? '' : '<div class="ocb-tl__words"><div class="ocb-tl__box">' . $words . '</div></div>' );

			$tiles .= '' === $url
				? '<div class="ocb-tl__item">' . $inner . '</div>'
				: '<a class="ocb-tl__item" href="' . esc_url( $url ) . '">' . $inner . '</a>';
		}

		return self::heading( $s )
			. '<div class="' . esc_attr( implode( ' ', $classes ) ) . '" style="' . esc_attr( $style ) . '" data-ocb-tl>'
			. $tiles
			. '</div>';
	}

	/**
	 * The tips bar: one tip showing, the rest in the markup behind it, turned
	 * by the script. Every tip is printed — the page is cached for a day and
	 * served on days it was not drawn on — so the server only leaves out what
	 * is over for good and puts today's tips first; the script, reading the
	 * shop's own clock, settles the dates and the day again on the visitor's
	 * side.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	public static function tips( array $s ): string {
		$today = wp_date( 'Y-m-d' );
		$day   = (int) wp_date( 'w' );
		$first = array();
		$rest  = array();

		foreach ( (array) ( $s['items'] ?? array() ) as $row ) {
			$title = trim( (string) ( $row['title'] ?? '' ) );
			$text  = trim( (string) ( $row['text'] ?? '' ) );
			$to    = (string) ( $row['to'] ?? '' );

			if ( ( '' === $title && '' === $text ) || ( '' !== $to && $to < $today ) ) {
				continue;
			}

			$days = array_map( 'intval', (array) ( $row['days'] ?? array() ) );

			if ( in_array( $day, $days, true ) ) {
				$first[] = $row;
			} else {
				$rest[] = $row;
			}
		}

		$rows = array_merge( $first, $rest );

		if ( empty( $rows ) ) {
			return '';
		}

		$home  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$items = '';
		$dots  = '';

		foreach ( $rows as $at => $row ) {
			$icon  = trim( (string) ( $row['icon'] ?? '' ) );
			$title = trim( (string) ( $row['title'] ?? '' ) );
			$text  = trim( (string) ( $row['text'] ?? '' ) );
			$cta   = trim( (string) ( $row['cta'] ?? '' ) );
			$url   = trim( (string) ( $row['url'] ?? '' ) );
			$link  = '';

			if ( '' !== $cta && '' !== $url ) {
				// Another site — WhatsApp included — opens beside the shop.
				$host = (string) wp_parse_url( $url, PHP_URL_HOST );
				$away = '' !== $host && strtolower( $host ) !== strtolower( $home );
				$link = '<a class="ocb-tips__cta" href="' . esc_url( $url ) . '"' . ( $away ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $cta ) . '</a>';
			}

			$items .= '<div class="ocb-tips__item"'
				. ' data-id="' . esc_attr( (string) ( $row[ Registry::UID ] ?? $at ) ) . '"'
				. ( empty( $row['days'] ) ? '' : ' data-days="' . esc_attr( implode( ',', array_map( 'intval', (array) $row['days'] ) ) ) . '"' )
				. ( empty( $row['from'] ) ? '' : ' data-from="' . esc_attr( (string) $row['from'] ) . '"' )
				. ( empty( $row['to'] ) ? '' : ' data-to="' . esc_attr( (string) $row['to'] ) . '"' )
				. ( 0 === $at ? '' : ' hidden' ) . '>'
				. ( '' === $icon ? '' : '<span class="ocb-tips__icon" aria-hidden="true">' . esc_html( mb_substr( $icon, 0, 8 ) ) . '</span>' )
				. '<div class="ocb-tips__body">'
				. ( '' === $title ? '' : '<p class="ocb-tips__title">' . esc_html( $title ) . '</p>' )
				. ( '' === $text ? '' : '<p class="ocb-tips__text">' . nl2br( esc_html( $text ) ) . '</p>' )
				. $link
				. '</div></div>';

			/* translators: %d: the tip's number in the bar. */
			$dots .= '<button type="button" class="ocb-tips__dot" aria-label="' . esc_attr( sprintf( __( 'Tip %d', 'oc-blocks' ), $at + 1 ) ) . '"' . ( 0 === $at ? ' aria-current="true"' : '' ) . '></button>';
		}

		$style = '';

		foreach ( array(
			'tbg'   => '--ocb-tips-bg',
			'tline' => '--ocb-tips-line',
			'tacc'  => '--ocb-tips-acc',
			'tink'  => '--ocb-tips-ink',
		) as $key => $var ) {
			if ( '' !== (string) ( $s[ $key ] ?? '' ) ) {
				$style .= $var . ':' . $s[ $key ] . ';';
			}
		}

		$chev = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>';
		$tag  = trim( (string) ( $s['tag'] ?? '' ) );
		$nav  = '';

		if ( count( $rows ) > 1 ) {
			$nav = '<div class="ocb-tips__nav">'
				. '<button type="button" class="ocb-tips__arr" data-go="-1" aria-label="' . esc_attr__( 'Previous tip', 'oc-blocks' ) . '">' . $chev . '</button>'
				/* translators: %d: the tip's number in the bar. */
				. '<span class="ocb-tips__dots" data-label="' . esc_attr__( 'Tip %d', 'oc-blocks' ) . '">' . $dots . '</span>'
				. '<button type="button" class="ocb-tips__arr ocb-tips__arr--next" data-go="1" aria-label="' . esc_attr__( 'Next tip', 'oc-blocks' ) . '">' . $chev . '</button>'
				. '<button type="button" class="ocb-tips__pp" aria-pressed="false" aria-label="' . esc_attr__( 'Stop the tips', 'oc-blocks' ) . '" data-on="' . esc_attr__( 'Stop the tips', 'oc-blocks' ) . '" data-off="' . esc_attr__( 'Play the tips', 'oc-blocks' ) . '">'
				. '<svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true"><path class="ocb-tips__ps" d="M7 5h3.5v14H7zM13.5 5H17v14h-3.5z"/><path class="ocb-tips__pl" d="M8 5l11 7-11 7z"/></svg>'
				. '</button>'
				. '</div>';
		}

		return '<div class="ocb-tips" data-ocb-tips'
			. ' data-every="' . esc_attr( (string) absint( $s['every'] ?? 7 ) ) . '"'
			. ' data-start="' . esc_attr( 'first' === (string) ( $s['start'] ?? '' ) ? 'first' : 'next' ) . '"'
			. ' data-key="' . esc_attr( (string) ( $s[ Registry::UID ] ?? '' ) ) . '"'
			. ' data-tz="' . esc_attr( wp_timezone_string() ) . '"'
			. ( '' === $style ? '' : ' style="' . esc_attr( $style ) . '"' ) . '>'
			. ( '' === $tag ? '' : '<span class="ocb-tips__tag">' . esc_html( $tag ) . '</span>' )
			. '<div class="ocb-tips__stage" aria-live="polite">' . $items . '</div>'
			. $nav
			. '</div>';
	}

	/**
	 * The tips bar standing outside a composed page (atop Deliz's category
	 * listings): its own rules and script come inline with it, so the bar
	 * asks for no file of its own and no page without it pays anything.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	public static function tips_alone( array $s ): string {
		$html = self::tips( $s );

		if ( '' === $html ) {
			return '';
		}

		static $once = false;

		if ( ! $once ) {
			$once = true;
			$file = OC_BLOCKS_DIR . 'assets/blocks.tips.min.css';
			$css  = file_exists( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$html = ( '' === $css ? '' : '<style id="ocb-tips-css">' . $css . '</style>' ) . $html;

			wp_register_script( 'oc-blocks-tips', false, array(), OC_BLOCKS_VERSION, array( 'in_footer' => true ) );
			wp_enqueue_script( 'oc-blocks-tips' );
			wp_add_inline_script( 'oc-blocks-tips', self::tips_js() );
		}

		return $html;
	}

	/**
	 * The tips bar's script, read once.
	 */
	private static function tips_js(): string {
		return (string) file_get_contents( OC_BLOCKS_DIR . oc_blocks_asset( 'assets/tips.js' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * A row of press and partner logos — standing, or drifting like a marquee.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function logos( array $s ): string {
		$items = '';

		foreach ( (array) $s['items'] as $row ) {
			$img = absint( $row['img'] ?? 0 );

			if ( ! $img ) {
				continue;
			}

			$pic = wp_get_attachment_image( $img, 'medium', false, array( 'loading' => 'lazy' ) );

			if ( '' === $pic ) {
				continue;
			}

			$url = (string) ( $row['url'] ?? '' );

			$items .= '' !== $url
				? '<a class="ocb-logos__one" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . $pic . '</a>'
				: '<span class="ocb-logos__one">' . $pic . '</span>';
		}

		if ( '' === $items ) {
			return '';
		}

		$class = 'ocb-logos' . ( empty( $s['gray'] ) ? '' : ' ocb-logos--gray' );
		$style = '--ocb-logo-h:' . absint( $s['size'] ) . 'px;';

		if ( 'marquee' === (string) $s['move'] ) {
			return self::heading( $s )
				. '<div class="' . esc_attr( $class ) . ' ocb-mq ocb-mq--rtl ocb-logos--mq" style="' . esc_attr( $style . '--ocb-mq-speed:' . absint( $s['speed'] ) . 's;' ) . '" data-ocb-mq>'
				. '<div class="ocb-mq__track">' . $items . $items . '</div>'
				. '</div>';
		}

		return self::heading( $s )
			. '<div class="' . esc_attr( $class ) . '" style="' . esc_attr( $style ) . '">'
			. '<div class="ocb-logos__row">' . $items . '</div>'
			. '</div>';
	}

	/**
	 * The newsletter form. Addresses land under Tools → Newsletter signups.
	 *
	 * No nonce on purpose: for a logged-out visitor a nonce protects nothing,
	 * and this markup gets cached for a day — longer than a nonce lives. The
	 * honeypot and the throttle in Newsletter carry the abuse load instead.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function news( array $s ): string {
		$button      = trim( (string) $s['button'] );
		$placeholder = trim( (string) $s['placeholder'] );
		$text        = trim( (string) $s['text'] );
		$note        = trim( (string) $s['note'] );

		$out = self::heading( $s );

		if ( '' !== $text ) {
			$out .= '<p class="ocb-news__text">' . esc_html( $text ) . '</p>';
		}

		$guard = class_exists( '\\OC\\Theme\\Guard' ) ? \OC\Theme\Guard::fields( 'newsletter' ) : '';
		$out  .= '<form class="ocb-news" method="post" action="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-ocb-news>'
			. $guard
			. '<input type="hidden" name="action" value="oc_blocks_subscribe">'
			. '<input class="ocb-news__trap" type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">'
			. '<input class="ocb-news__mail" type="email" name="email" required placeholder="' . esc_attr( '' === $placeholder ? __( 'Your email', 'oc-blocks' ) : $placeholder ) . '" aria-label="' . esc_attr__( 'Email', 'oc-blocks' ) . '">'
			. '<button class="ocb-news__go ocb-btn ocb-btn--theme" type="submit">' . esc_html( '' === $button ? __( 'Sign up', 'oc-blocks' ) : $button ) . '</button>'
			// The box, when asked for: consent_q tells the server the form
			// asked, so an unticked box is refused there too, not only here.
			. ( empty( $s['consent'] ) ? '' : '<input type="hidden" name="consent_q" value="1">'
				. '<label class="ocb-news__consent"><input type="checkbox" name="consent" value="1" required><span>'
				. self::consent_words( (string) ( $s['consent_text'] ?? '' ), __( 'I agree to receive updates and offers by email, under the privacy policy.', 'oc-blocks' ) )
				. '</span></label>' )
			. '<p class="ocb-news__thanks" hidden>' . esc_html__( 'Thank you — you are on the list.', 'oc-blocks' ) . '</p>'
			. '</form>';

		if ( '' !== $note ) {
			$out .= '<p class="ocb-news__note">' . esc_html( $note ) . '</p>';
		}

		return '<div class="ocb-news__wrap">' . $out . '</div>';
	}

	/**
	 * A consent line, escaped, its "privacy policy" words linking to the
	 * site's privacy page when it has one.
	 *
	 * @param string $own      The section's own wording ('' for the default).
	 * @param string $fallback The default wording.
	 */
	private static function consent_words( string $own, string $fallback ): string {
		$wording = esc_html( '' === trim( $own ) ? $fallback : trim( $own ) );
		$policy  = (string) get_privacy_policy_url();

		if ( '' !== $policy ) {
			$needle = esc_html( __( 'privacy policy', 'oc-blocks' ) );

			if ( false !== mb_strpos( $wording, $needle ) ) {
				$wording = str_replace( $needle, '<a href="' . esc_url( $policy ) . '" target="_blank" rel="noopener">' . $needle . '</a>', $wording );
			}
		}

		return $wording;
	}

	/**
	 * Days, hours, minutes and seconds until a moment in the shop's timezone.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function countdown( array $s ): string {
		$raw = trim( (string) $s['until'] );

		if ( '' === $raw ) {
			return '';
		}

		$moment = date_create( $raw, wp_timezone() );

		if ( ! $moment ) {
			return '';
		}

		$stamp = $moment->getTimestamp();
		$done  = trim( (string) $s['done'] );

		// Already over and nothing to say about it: the section stands down.
		if ( $stamp <= time() && '' === $done ) {
			return '';
		}

		$units = array(
			'd' => __( 'Days', 'oc-blocks' ),
			'h' => __( 'Hours', 'oc-blocks' ),
			'm' => __( 'Minutes', 'oc-blocks' ),
			's' => __( 'Seconds', 'oc-blocks' ),
		);

		$cells = '';

		foreach ( $units as $unit => $label ) {
			$cells .= '<span class="ocb-cd__cell"><b class="ocb-cd__n" data-ocb-cd-u="' . esc_attr( $unit ) . '">&nbsp;</b><i>' . esc_html( $label ) . '</i></span>';
		}

		return self::heading( $s )
			. '<div class="ocb-cd ocb-cd--' . esc_attr( (string) $s['size'] ) . '" data-ocb-cd="' . esc_attr( (string) $stamp ) . '" data-ocb-cd-done="' . esc_attr( $done ) . '">'
			. '<div class="ocb-cd__cells">' . $cells . '</div>'
			. '<p class="ocb-cd__done" hidden></p>'
			. '</div>';
	}

	/**
	 * The branches, pulled from the Branches screen the way stories and
	 * reviews are pulled from theirs: cards with a square picture, a search
	 * box, a map that follows the chosen branch, and the branch photos below
	 * — every card linking to the branch's own page.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function branches( array $s ): string {
		if ( ! post_type_exists( Branches::CPT ) ) {
			return '';
		}

		$args = array(
			'post_type'      => Branches::CPT,
			'posts_per_page' => 40,
			'orderby'        => 'title',
			'order'          => 'ASC',
		);

		if ( 'region' === (string) $s['source'] && absint( $s['region'] ) > 0 ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery -- a handful of branches.
				array(
					'taxonomy' => Branches::TAX,
					'terms'    => absint( $s['region'] ),
				),
			);
		}

		$branches = get_posts( $args );

		if ( empty( $branches ) ) {
			return '';
		}

		$icons = array(
			'pin'   => '<svg viewBox="0 0 24 24" width="18" height="18"><path d="M12 22s-7.5-6.4-7.5-11.5a7.5 7.5 0 1 1 15 0C19.5 15.6 12 22 12 22z" fill="currentColor"/><circle cx="12" cy="10.3" r="2.8" fill="#fff"/></svg>',
			'shop'  => '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M4 9l1.2-5h13.6L20 9M4 9v11h16V9M4 9h16M9.5 20v-6h5v6"/></svg>',
			'tree'  => '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 2l5 7h-3l4 6h-4l3 5H7l3-5H6l4-6H7l5-7zM12 20v2.5"/></svg>',
			'phone' => '<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M5 4h4l2 5-2.5 1.5a12 12 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/></svg>',
		);

		$icon       = $icons[ (string) $s['icon'] ] ?? '';
		$first_addr = '';
		$cards      = '';
		$strip      = '';

		foreach ( $branches as $at => $branch ) {
			$d    = Branches::details( (int) $branch->ID );
			$link = (string) get_permalink( $branch );

			if ( '' === $first_addr && '' !== $d['address'] ) {
				$first_addr = $d['address'];
			}

			$lines = '';

			if ( '' !== $d['address'] ) {
				$lines .= '<p class="ocb-br__addr">' . esc_html( $d['address'] ) . '</p>';
			}

			if ( '' !== $d['phone'] ) {
				$lines .= '<p class="ocb-br__phone"><a href="tel:' . esc_attr( (string) preg_replace( '/[^0-9+]/', '', $d['phone'] ) ) . '">' . esc_html( $d['phone'] ) . '</a></p>';
			}

			$lines .= '<p class="ocb-br__more"><a href="' . esc_url( $link ) . '">' . esc_html__( 'Branch page', 'oc-blocks' ) . ' ←</a></p>';

			$photo = get_the_post_thumbnail( $branch, 'large', array( 'loading' => 'lazy' ) );

			$cards .= '<div class="ocb-br__card' . ( 0 === $at ? ' is-on' : '' ) . '" data-ocb-br-addr="' . esc_attr( $d['address'] ) . '">'
				. '<span class="ocb-br__body">'
				. '<span class="ocb-br__name">' . ( '' === $icon ? '' : '<i class="ocb-br__ico" aria-hidden="true">' . $icon . '</i>' ) . esc_html( (string) $branch->post_title ) . '</span>'
				. $lines
				. '</span>'
				. '</div>';

			if ( ! empty( $s['strip'] ) && '' !== $photo ) {
				$strip .= '<a class="ocb-br__stop" href="' . esc_url( $link ) . '">'
					. get_the_post_thumbnail( $branch, 'large', array( 'loading' => 'lazy' ) )
					. '<span class="ocb-br__stop-name">' . esc_html( (string) $branch->post_title ) . '</span>'
					. '<span class="ocb-br__stop-go">' . esc_html__( 'Branch page', 'oc-blocks' ) . '</span>'
					. '</a>';
			}
		}

		$with_map = ! empty( $s['map'] ) && '' !== $first_addr;
		$map      = '';

		if ( $with_map ) {
			$map = '<div class="ocb-br__map"><iframe loading="lazy" title="' . esc_attr__( 'Map', 'oc-blocks' ) . '" src="' . esc_url( 'https://maps.google.com/maps?q=' . rawurlencode( $first_addr ) . '&hl=' . substr( get_locale(), 0, 2 ) . '&output=embed' ) . '"></iframe></div>';
		}

		$search = empty( $s['search'] ) ? '' : '<p class="ocb-br__search"><input type="search" data-ocb-br-q placeholder="' . esc_attr__( 'Search a branch or a city', 'oc-blocks' ) . '" aria-label="' . esc_attr__( 'Search a branch or a city', 'oc-blocks' ) . '"></p>';

		return self::heading( $s )
			. $search
			. '<div class="ocb-br' . ( $with_map ? ' ocb-br--map' : '' ) . '" data-ocb-br>'
			. '<div class="ocb-br__list"><p class="ocb-br__none" hidden>' . esc_html__( 'We could not find a branch by that name — but every one of ours is right here:', 'oc-blocks' ) . '</p>' . $cards . '</div>' . $map
			. '</div>'
			. ( '' === $strip ? '' : '<div class="ocb-br__strip">' . $strip . '</div>' );
	}

	/**
	 * The contact form. Everything sent lands on the Leads screen, goes out
	 * by email to whoever the block names (the site admin otherwise), and —
	 * when a webhook is set — travels on to the shop's CRM as JSON.
	 *
	 * Nonce-free like the newsletter, and for the same reason: the markup is
	 * cached longer than a nonce lives, and a logged-out nonce guards nothing.
	 * The honeypot and the throttle in Leads carry the abuse load.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function contact( array $s ): string {
		$button = trim( (string) $s['button'] );
		$thanks = trim( (string) $s['thanks'] );
		$text   = trim( (string) $s['text'] );
		$layout = (string) $s['layout'];
		$twin   = 'stack' !== $layout;

		$words = self::heading( $s );

		if ( $twin && '' !== $words ) {
			$words = str_replace( 'class="ocb__title"', 'class="ocb__title ocb__title--start"', $words );
		}

		if ( '' !== $text ) {
			$words .= '<p class="ocb-lead__text">' . esc_html( $text ) . '</p>';
		}

		$err    = '<em class="ocb-lead__err" hidden></em>';
		$fields = '';
		$kinds  = Registry::field_kinds();

		foreach ( Leads::fields_of( $s ) as $row ) {
			$kind  = (string) $row['kind'];
			$label = '' === $row['label'] ? ( 'msg' === $kind ? __( 'How can we help?', 'oc-blocks' ) : (string) ( $kinds[ $kind ] ?? $kind ) ) : $row['label'];
			$name  = (string) $row['name'];
			$req   = $row['req'] ? ' required' : '';
			$attrs = ' name="' . esc_attr( $name ) . '" data-kind="' . esc_attr( $kind ) . '"' . $req;
			$known = ' data-ocb-me="' . esc_attr( $kind ) . '"'; // Filled per request, after the shared cache — see personalise().

			switch ( $kind ) {
				case 'name':
					$input = '<input type="text"' . $attrs . $known . ' autocomplete="name">';
					break;
				case 'phone':
					$input = '<input type="tel"' . $attrs . $known . ' autocomplete="tel" inputmode="tel">';
					break;
				case 'email':
					$input = '<input type="email"' . $attrs . $known . ' autocomplete="email">';
					break;
				case 'msg':
				case 'long':
					$input = '<textarea' . $attrs . ' rows="4"></textarea>';
					break;
				case 'number':
					$input = '<input type="text"' . $attrs . ' inputmode="numeric">';
					break;
				case 'date':
					$input = '<input type="date"' . $attrs . '>';
					break;
				case 'select':
					$input = '<select' . $attrs . '><option value="">' . esc_html__( 'Choose…', 'oc-blocks' ) . '</option>';

					foreach ( $row['opts'] as $opt ) {
						$input .= '<option value="' . esc_attr( $opt ) . '">' . esc_html( $opt ) . '</option>';
					}

					$input .= '</select>';
					break;
				default:
					$input = '<input type="text"' . $attrs . '>';
			}

			$fields .= '<label class="ocb-lead__f' . ( 'half' === $row['w'] ? ' ocb-lead__f--half' : '' ) . '"><span>' . esc_html( $label ) . ( $row['req'] ? '' : ' <small>' . esc_html__( '(optional)', 'oc-blocks' ) . '</small>' ) . '</span>' . $input . $err . '</label>';
		}

		$consent = '';

		if ( ! empty( $s['consent'] ) ) {
			$wording = self::consent_words( (string) $s['consent_text'], __( 'I have read and accept the privacy policy.', 'oc-blocks' ) );
			$consent = '<label class="ocb-lead__consent"><input type="checkbox" name="consent" required><span>' . $wording . '</span><em class="ocb-lead__err" hidden></em></label>';
		}

		$fhead = trim( (string) $s['fheading'] );
		$ftext = trim( (string) $s['ftext'] );
		$form  = '' === $fhead ? '' : '<h3 class="ocb-lead__fhead">' . esc_html( $fhead ) . '</h3>';
		$form .= '' === $ftext ? '' : '<p class="ocb-lead__ftext">' . esc_html( $ftext ) . '</p>';

		$form .= '<form class="ocb-lead" method="post" action="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-ocb-lead novalidate'
			. ' data-err-req="' . esc_attr__( 'Please fill in this field.', 'oc-blocks' ) . '"'
			. ' data-err-phone="' . esc_attr__( 'Please enter a valid phone number (10 digits).', 'oc-blocks' ) . '"'
			. ' data-err-email="' . esc_attr__( 'Please enter a valid email address.', 'oc-blocks' ) . '"'
			. ' data-err-consent="' . esc_attr__( 'Please tick the approval to continue.', 'oc-blocks' ) . '">'
			. '<input type="hidden" name="action" value="oc_blocks_lead">'
			. '<input type="hidden" name="page" value="' . absint( get_the_ID() ) . '">'
			. '<input type="hidden" name="sec" value="' . (int) self::$at . '">'
			. '<input class="ocb-news__trap" type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">'
			. ( class_exists( '\\OC\\Theme\\Guard' ) ? \OC\Theme\Guard::fields( 'leads' ) : '' )
			. $fields
			. $consent
			. '<button class="ocb-lead__go ocb-btn ocb-btn--theme" type="submit">' . esc_html( '' === $button ? __( 'Send', 'oc-blocks' ) : $button ) . '</button>'
			. '<p class="ocb-lead__thanks" hidden>' . esc_html( '' === $thanks ? __( 'Thank you — we will be in touch shortly.', 'oc-blocks' ) : $thanks ) . '</p>'
			. '<p class="ocb-lead__fail" hidden></p>'
			. '</form>';

		if ( 'image' === $layout ) {
			$img = absint( $s['img'] );
			$pic = $img > 0 ? wp_get_attachment_image( $img, 'large', false, array( 'loading' => 'lazy' ) ) : '';

			return '<div class="ocb-lead__wrap ocb-lead__wrap--image">'
				. '<div class="ocb-lead__col">' . $words . $form . '</div>'
				. ( '' === $pic ? '' : '<figure class="ocb-lead__pic">' . $pic . '</figure>' )
				. '</div>';
		}

		if ( 'info' === $layout ) {
			return '<div class="ocb-lead__wrap ocb-lead__wrap--info">'
				. '<div class="ocb-lead__info">' . $words . self::contact_details( $s ) . '</div>'
				. '<div class="ocb-lead__col">' . $form . '</div>'
				. '</div>';
		}

		return '<div class="ocb-lead__wrap">' . $words . $form . '</div>';
	}

	/**
	 * What the form already knows about a signed-in visitor: name, phone,
	 * email. Anonymous visitors get an empty set. Never rendered into the
	 * cached HTML — personalise() adds it per request.
	 *
	 * @return array<string,string>
	 */
	private static function visitor(): array {
		if ( ! is_user_logged_in() ) {
			return array();
		}

		$user  = wp_get_current_user();
		$name  = trim( (string) $user->first_name . ' ' . (string) $user->last_name );
		$phone = (string) get_user_meta( $user->ID, 'oc_phone', true );

		if ( '' === $phone ) {
			$phone = (string) get_user_meta( $user->ID, 'billing_phone', true );
		}

		if ( 0 === strpos( $phone, '972' ) ) {
			$phone = '0' . substr( $phone, 3 );
		}

		return array(
			'name'  => '' === $name ? (string) $user->display_name : $name,
			'phone' => $phone,
			'email' => (string) $user->user_email,
		);
	}

	/**
	 * The details column of the contact block: address, hours, phones and
	 * email, each behind its icon. Only the filled ones appear.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function contact_details( array $s ): string {
		$library = self::icon_library();
		$items   = '';

		$rows = array(
			array( 'pin', __( 'Address', 'oc-blocks' ), trim( (string) $s['address'] ), '' ),
			array( 'clock', __( 'Opening hours', 'oc-blocks' ), trim( (string) $s['hours'] ), '' ),
			array( 'phone', __( 'Phone', 'oc-blocks' ), trim( (string) $s['tel'] ), 'tel' ),
			array( 'phone', __( 'Phone', 'oc-blocks' ), trim( (string) $s['tel2'] ), 'tel' ),
			array( 'mail', __( 'Email', 'oc-blocks' ), trim( (string) $s['mail'] ), 'mailto' ),
		);

		foreach ( $rows as $row ) {
			list( $icon, $label, $value, $link ) = $row;

			if ( '' === $value ) {
				continue;
			}

			if ( 'tel' === $link ) {
				$body = '<a href="tel:' . esc_attr( (string) preg_replace( '/[^0-9+]/', '', $value ) ) . '" dir="ltr">' . esc_html( $value ) . '</a>';
			} elseif ( 'mailto' === $link ) {
				$body = '<a href="mailto:' . esc_attr( $value ) . '" dir="ltr">' . esc_html( $value ) . '</a>';
			} else {
				$body = nl2br( esc_html( $value ) );
			}

			$items .= '<li class="ocb-lead__item"><i class="ocb-lead__ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">' . $library[ $icon ] . '</svg></i>'
				. '<div><b>' . esc_html( $label ) . '</b>' . $body . '</div></li>';
		}

		return '' === $items ? '' : '<ul class="ocb-lead__items">' . $items . '</ul>';
	}

	/**
	 * The outline icon library — one hand, drawn to match the Bricks-style
	 * promise rows: quiet strokes, no fills. Public because the onboarding
	 * questionnaire shows the same drawings when it asks which one to use;
	 * two copies of a drawing would drift apart.
	 *
	 * @return array<string,string> Icon id => inner SVG.
	 */
	public static function icon_library(): array {
		return array(
			'truck'    => '<path d="M2.5 6.5h11V16h-11zM13.5 9.5h3.6l3.4 3.4V16h-7z"/><circle cx="6.8" cy="17.6" r="1.9"/><circle cx="16.6" cy="17.6" r="1.9"/><path d="M4.8 9.5h4M4.8 12h2.6"/>',
			'returns'  => '<path d="M4 9a8.3 8.3 0 0 1 14.6-2.5L20.5 9M20.5 3.8V9h-5.2M20 15a8.3 8.3 0 0 1-14.6 2.5L3.5 15M3.5 20.2V15h5.2"/>',
			'badge'    => '<path d="M12 2.6l2 1.8 2.7-.4 1 2.5 2.5 1-.4 2.7 1.8 2-1.8 2 .4 2.7-2.5 1-1 2.5-2.7-.4-2 1.8-2-1.8-2.7.4-1-2.5-2.5-1 .4-2.7-1.8-2 1.8-2-.4-2.7 2.5-1 1-2.5 2.7.4z"/><path d="M8.9 12.1l2.1 2.1 4.1-4.4"/>',
			'shield'   => '<path d="M12 3l7 2.6v5.5c0 4.3-2.9 7.7-7 9.4-4.1-1.7-7-5.1-7-9.4V5.6z"/><path d="M8.9 12l2.1 2.1 4.1-4.3"/>',
			'card'     => '<rect x="2.5" y="5.5" width="19" height="13" rx="2"/><path d="M2.5 9.5h19M6 14.5h4.5"/>',
			'support'  => '<path d="M4.5 13.5v-2.3a7.5 7.5 0 0 1 15 0v2.3"/><rect x="3" y="12.8" width="3.8" height="5.6" rx="1.6"/><rect x="17.2" y="12.8" width="3.8" height="5.6" rx="1.6"/><path d="M19 18.4v.7a2.6 2.6 0 0 1-2.6 2.6h-3.6"/>',
			'gift'     => '<rect x="3" y="8" width="18" height="3.8"/><path d="M5 11.8v8.7h14v-8.7M12 8v12.5M12 8s-4.4.3-5.4-1.7C5.8 4.8 7.6 3.1 9.2 3.9 10.9 4.8 12 8 12 8zM12 8s4.4.3 5.4-1.7C18.2 4.8 16.4 3.1 14.8 3.9 13.1 4.8 12 8 12 8z"/>',
			'star'     => '<path d="M12 3.4l2.6 5.4 5.9.8-4.3 4.2 1 5.9-5.2-2.8-5.2 2.8 1-5.9-4.3-4.2 5.9-.8z"/>',
			'heart'    => '<path d="M12 20.4S3.6 15.4 3.6 9.6c0-3 2.4-5.1 4.8-5.1 1.6 0 3 .8 3.6 2 .6-1.2 2-2 3.6-2 2.4 0 4.8 2.1 4.8 5.1 0 5.8-8.4 10.8-8.4 10.8z"/>',
			'leaf'     => '<path d="M5 19C5 9.4 11 4.6 20 4c.5 9-4 15-15 15z"/><path d="M5 19c3-5 7-8.5 11-10.6"/>',
			'clock'    => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.4V12l3.1 2"/>',
			'box'      => '<path d="M3.5 7.5L12 3l8.5 4.5v9L12 21l-8.5-4.5zM3.5 7.5L12 12l8.5-4.5M12 12v9"/>',
			'phone'    => '<path d="M5 4h4l2 5-2.5 1.5a12 12 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/>',
			'tools'    => '<path d="M14.7 6.3a4.3 4.3 0 0 0-5.8 5.5L3.2 17.5 6.5 20.8l5.7-5.7a4.3 4.3 0 0 0 5.5-5.8L14.9 12l-2.9-2.9z"/>',
			'armchair' => '<path d="M5.5 11V7.5a3 3 0 0 1 3-3h7a3 3 0 0 1 3 3V11"/><path d="M4 11.2a2 2 0 0 1 2 2v1.8h12v-1.8a2 2 0 0 1 4 0v3.3a3 3 0 0 1-3 3H5a3 3 0 0 1-3-3v-3.3a2 2 0 0 1 2-2zM6.5 19.5V21M17.5 19.5V21"/>',
			'ruler'    => '<rect x="2.5" y="9" width="19" height="6" rx="1"/><path d="M6.5 9v2.6M10.2 9v3.6M13.8 9v2.6M17.5 9v3.6"/>',
			'pin'      => '<path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11z"/><circle cx="12" cy="10" r="2.4"/>',
			'mail'     => '<rect x="3" y="5.5" width="18" height="13" rx="2"/><path d="M3.5 7l8.5 6 8.5-6"/>',
			'sparkle'  => '<path d="M11 3.5l1.6 4.9 4.9 1.6-4.9 1.6L11 16.5l-1.6-4.9L4.5 10l4.9-1.6zM18.5 15.5l.8 2.2 2.2.8-2.2.8-.8 2.2-.8-2.2-2.2-.8 2.2-.8z"/>',
		);
	}

	/**
	 * Icon columns: a row of quiet promises — an icon, a few words each,
	 * optionally sitting on a soft round circle.
	 *
	 * @param array<string,mixed> $s Section.
	 */
	private static function icons( array $s ): string {
		$library = self::icon_library();
		$items   = '';
		$count   = 0;

		foreach ( (array) $s['items'] as $row ) {
			$head = trim( (string) ( $row['heading'] ?? '' ) );
			$text = trim( (string) ( $row['text'] ?? '' ) );
			$icon = $library[ (string) ( $row['icon'] ?? '' ) ] ?? '';
			$own  = absint( $row['img'] ?? 0 );

			if ( '' === $head && '' === $text ) {
				continue;
			}

			// A drawing of their own stands in place of ours: it is why
			// they uploaded it.
			$mark = $own
				? wp_get_attachment_image(
					$own,
					'thumbnail',
					false,
					array(
						'class'   => 'ocb-ico__img',
						'alt'     => '',
						'loading' => 'lazy',
					)
				)
				: ( '' === $icon ? '' : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">' . $icon . '</svg>' );

			++$count;
			$items .= '<div class="ocb-ico__one">'
				. ( '' === $mark ? '' : '<i class="ocb-ico__pic" aria-hidden="true">' . $mark . '</i>' )
				. ( '' === $head ? '' : '<h3 class="ocb-ico__h">' . esc_html( $head ) . '</h3>' )
				. ( '' === $text ? '' : '<p class="ocb-ico__t">' . esc_html( $text ) . '</p>' )
				. '</div>';
		}

		if ( 0 === $count ) {
			return '';
		}

		/* translators: %d: the item's number in the carousel, read to screen-reader users from its dot. */
		$dot_label = __( 'Item %d', 'oc-blocks' );

		$style = '--ocb-ico-n:' . $count . ';'
			. ( '' === ( $s['bgc'] ?? '' ) ? '' : '--ocb-ico-bg:' . $s['bgc'] . ';' )
			. ( '' === ( $s['ic'] ?? '' ) ? '' : '--ocb-ico-color:' . $s['ic'] . ';' );

		return self::heading( $s )
			. '<div class="ocb-ico ocb-ico--' . esc_attr( (string) $s['size'] ) . ' ocb-ico--m' . esc_attr( '' !== (string) ( $s['mlay'] ?? '' ) ? (string) $s['mlay'] : '1' ) . ( empty( $s['bg'] ) ? '' : ' ocb-ico--bg' ) . '" style="' . esc_attr( $style ) . '" data-ocb-dot-label="' . esc_attr( $dot_label ) . '">'
			. $items
			. '</div>';
	}

	/*
	 * ------------------------------------------------------------- assets
	 */

	/**
	 * The block styles and behaviours, only where sections render.
	 */
	/**
	 * When the page opens on a hero, its first image is the LCP — tell the
	 * browser before the parser ever reaches the markup.
	 */
	public function preload_hero(): void {
		if ( ! is_singular() ) {
			return;
		}

		$sections = Registry::sections( (int) get_queried_object_id() );
		$covered  = array();

		// The page may open on one banner for every screen, or on two — one
		// for desktops, one for phones. Each is preloaded for its own device
		// only; the first section that is not a banner ends the look.
		foreach ( $sections as $section ) {
			if ( empty( $section['on'] ) ) {
				continue;
			}

			if ( 'hero' !== (string) $section['type'] ) {
				return;
			}

			$dev = in_array( (string) ( $section['dev'] ?? 'both' ), array( 'desktop', 'mobile' ), true ) ? (string) $section['dev'] : 'both';

			if ( 'both' !== $dev && isset( $covered[ $dev ] ) ) {
				continue;
			}

			self::preload_slide( (array) ( ( (array) ( $section['slides'] ?? array() ) )[0] ?? array() ), $dev );

			if ( 'both' === $dev ) {
				return;
			}

			$covered[ $dev ] = true;

			if ( count( $covered ) > 1 ) {
				return;
			}
		}
	}

	/**
	 * The preload links for a banner's first picture, on the devices it is shown on.
	 *
	 * @param array<string,mixed> $slide The first slide.
	 * @param string              $dev   both|desktop|mobile.
	 */
	private static function preload_slide( array $slide, string $dev ): void {
		if ( '' !== (string) ( $slide['vid'] ?? '' ) || absint( $slide['img'] ?? 0 ) < 1 ) {
			return;
		}

		$desktop = absint( $slide['img'] );
		$mobile  = absint( $slide['imgm'] ?? 0 );
		$url     = (string) wp_get_attachment_image_url( $desktop, 'full' );

		if ( '' === $url ) {
			return;
		}

		$set   = (string) wp_get_attachment_image_srcset( $desktop, 'full' );
		$links = array();

		if ( $mobile > 0 && 'desktop' !== $dev ) {
			$mob_url = (string) wp_get_attachment_image_url( $mobile, 'large' );

			if ( '' !== $mob_url ) {
				$links[] = array( '(max-width: 782px)', $mob_url, (string) wp_get_attachment_image_srcset( $mobile, 'full' ) );

				if ( 'mobile' !== $dev ) {
					$links[] = array( '(min-width: 783px)', $url, $set );
				}
			}
		}

		if ( empty( $links ) ) {
			$media   = 'desktop' === $dev ? '(min-width: 783px)' : ( 'mobile' === $dev ? '(max-width: 782px)' : '' );
			$links[] = array( $media, $url, $set );
		}

		foreach ( $links as $link ) {
			echo '<link rel="preload" as="image"'
				. ( '' === $link[0] ? '' : ' media="' . esc_attr( $link[0] ) . '"' )
				. ' href="' . esc_url( $link[1] ) . '"'
				. ( '' === $link[2] ? '' : ' imagesrcset="' . esc_attr( $link[2] ) . '" imagesizes="100vw"' )
				. ' fetchpriority="high">' . "\n";
		}
	}

	/**
	 * Section types whose rules all sit in the stylesheet's first half.
	 */
	private const CORE_TYPES = array( 'hero', 'content', 'products', 'categories', 'marquee', 'brands', 'posts', 'story', 'reviews', 'countdown', 'code' );

	/**
	 * The stylesheet chunks (assets/blocks.<name>.min.css) a section type needs
	 * beyond the first half. A type in neither list is sent every chunk.
	 * scripts/check-blocks-css.py checks this against the markup.
	 */
	private const TYPE_CHUNKS = array(
		'look'     => array( 'look' ),
		'media'    => array( 'ed' ),
		'scrolly'  => array( 'sc' ),
		'faq'      => array( 'info' ),
		'tips'     => array( 'tips' ),
		'tiles'    => array( 'tiles' ),
		'logos'    => array( 'info' ),
		'news'     => array( 'info', 'forms' ),
		'branches' => array( 'branches' ),
		'contact'  => array( 'contact', 'forms' ),
		'icons'    => array( 'icons' ),
	);

	private const ALL_CHUNKS = array( 'look', 'ed', 'sc', 'info', 'branches', 'contact', 'forms', 'icons', 'tips', 'tiles' );

	/**
	 * The chunks a composed page's sections ask for.
	 *
	 * @param int $page Page id.
	 * @return string[]
	 */
	private static function chunks_for( int $page ): array {
		$out = array();

		foreach ( Registry::sections( $page ) as $section ) {
			if ( empty( $section['on'] ) ) {
				continue;
			}

			$type = (string) ( $section['type'] ?? '' );

			if ( isset( self::TYPE_CHUNKS[ $type ] ) ) {
				$out = array_merge( $out, self::TYPE_CHUNKS[ $type ] );
			} elseif ( ! in_array( $type, self::CORE_TYPES, true ) ) {
				return self::ALL_CHUNKS;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * The blocks' stylesheet and script, on the views that render sections:
	 * composed pages, branch pages, and dressed category listings.
	 */
	public function assets(): void {
		$need   = false;
		$chunks = array();
		$page   = 0;

		if ( is_page() && self::is_composed( (int) get_queried_object_id() ) ) {
			$need = true;
			$page = (int) get_queried_object_id();
		}

		// A branch's own page dresses itself from the same stylesheet — the
		// branches chunk of it.
		if ( ! $need && is_singular( Branches::CPT ) ) {
			$need   = true;
			$chunks = array( 'branches' );
		}

		if ( ! $need && function_exists( 'is_product_category' ) && is_product_category() ) {
			$term = get_queried_object();
			$need = $term instanceof \WP_Term && (
				absint( get_term_meta( $term->term_id, 'oc_lobby_page', true ) ) > 0
				|| '1' === (string) get_term_meta( $term->term_id, '_oc_ps_show', true )
			);

			if ( $need && $term instanceof \WP_Term ) {
				$page = absint( get_term_meta( $term->term_id, 'oc_lobby_page', true ) );
			}
		}

		// The theme's catalogue-layout slider blocks also need these assets;
		// the theme answers this filter when one is on the current listing.
		$need = (bool) apply_filters( 'oc_blocks_need_assets', $need ) || Preview::is_preview();

		if ( ! $need ) {
			return;
		}

		if ( $page > 0 ) {
			$chunks = self::chunks_for( $page );
		}

		// The composer's preview draws whatever the editor holds, and a block
		// dragged in a moment ago is not among the saved page's sections:
		// without its piece of the stylesheet an icon row drew its icons the
		// size of the frame. The preview asks for every piece.
		if ( Preview::is_preview() ) {
			$chunks = self::ALL_CHUNKS;
		}

		// The stylesheet comes in pieces (scripts/minify.py): a first half and a
		// chunk per later block. A build that is missing a piece, or older than
		// blocks.css (give or take the seconds an unzip takes), falls back to the
		// whole file.
		$src   = OC_BLOCKS_DIR . 'assets/blocks.css';
		$parts = array_merge( array( 'core' ), self::ALL_CHUNKS );
		$ok    = true;

		foreach ( $parts as $name ) {
			$file = OC_BLOCKS_DIR . 'assets/blocks.' . $name . '.min.css';

			if ( ! file_exists( $file ) || filemtime( $file ) + 10 < filemtime( $src ) ) {
				$ok = false;
				break;
			}
		}

		if ( $ok ) {
			$core = OC_BLOCKS_DIR . 'assets/blocks.core.min.css';
			wp_enqueue_style( 'oc-blocks', OC_BLOCKS_URI . 'assets/blocks.core.min.css', array(), (string) filemtime( $core ) );

			foreach ( $chunks as $name ) {
				$file = OC_BLOCKS_DIR . 'assets/blocks.' . $name . '.min.css';
				wp_enqueue_style( 'oc-blocks-' . $name, OC_BLOCKS_URI . 'assets/blocks.' . $name . '.min.css', array( 'oc-blocks' ), (string) filemtime( $file ) );
			}
		} else {
			$css = oc_blocks_asset( 'assets/blocks.css' );
			wp_enqueue_style( 'oc-blocks', OC_BLOCKS_URI . $css, array(), (string) filemtime( OC_BLOCKS_DIR . $css ) );
		}

		$js = oc_blocks_asset( 'assets/blocks.js' );
		wp_enqueue_script(
			'oc-blocks',
			OC_BLOCKS_URI . $js,
			array(),
			(string) filemtime( OC_BLOCKS_DIR . $js ),
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		// The tips bar's few lines ride in with the blocks' script, not as a
		// file of their own.
		if ( in_array( 'tips', $chunks, true ) ) {
			wp_add_inline_script( 'oc-blocks', self::tips_js() );
		}

		wp_localize_script(
			'oc-blocks',
			'OCB',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'wc'    => class_exists( 'WC_AJAX' ) ? \WC_AJAX::get_endpoint( '%%endpoint%%' ) : '',
				'pick'  => array(
					/* translators: %s: an option's name, e.g. Size. */
					'choose' => __( 'Choose %s', 'oc-blocks' ),
					'add'    => __( 'Add to cart', 'oc-blocks' ),
					'added'  => __( 'Added to the cart', 'oc-blocks' ),
					'out'    => __( 'Sold out', 'oc-blocks' ),
					'close'  => __( 'Close', 'oc-blocks' ),
					'more'   => __( 'To the product page', 'oc-blocks' ),
					'fail'   => __( 'Could not add it to the cart.', 'oc-blocks' ),
					'none'   => __( 'This option is no longer available.', 'oc-blocks' ),
				),
				'pause' => array(
					'mp' => __( 'Stop the movement', 'oc-blocks' ),
					'mg' => __( 'Resume the movement', 'oc-blocks' ),
					'vp' => __( 'Pause the video', 'oc-blocks' ),
					'vg' => __( 'Play the video', 'oc-blocks' ),
				),
			)
		);
	}

	/**
	 * Stories and reviews decide their assets by looking for their shortcode
	 * in the post content — but composed sections live in meta, and their
	 * rendered markup often arrives from cache without the shortcode ever
	 * running. So when a section needs them, their assets are requested here,
	 * head-side, before each plugin's own loader makes its decision.
	 */
	public function integration_assets(): void {
		$page = 0;

		if ( is_page() ) {
			$page = (int) get_queried_object_id();
		} elseif ( function_exists( 'is_product_category' ) && is_product_category() ) {
			$term = get_queried_object();

			if ( $term instanceof \WP_Term ) {
				$page = absint( get_term_meta( $term->term_id, 'oc_lobby_page', true ) );
			}
		}

		if ( ! $page || ! self::is_composed( $page ) ) {
			return;
		}

		$types = array();

		foreach ( Registry::sections( $page ) as $s ) {
			if ( ! empty( $s['on'] ) && isset( $s['type'] ) ) {
				$types[ (string) $s['type'] ] = true;
			}
		}

		// OC Story loads nothing unless a surface asked for it by now — the
		// same call its own shortcode detection makes, plus the force filter
		// as a second belt.
		if ( isset( $types['story'] ) && class_exists( '\\OCS\\Display\\Injector' ) ) {
			add_filter( 'ocs_force_assets', '__return_true' );

			if ( class_exists( '\\OCS\\Surfaces\\SurfaceManager' ) ) {
				foreach ( (array) \OCS\Surfaces\SurfaceManager::ids() as $id ) {
					\OCS\Display\Injector::need( (string) $id );
				}
			}
		}

		// A posts section drawn with the theme's own cards needs the theme's
		// stylesheet for them in the head — the markup may come from cache.
		if ( isset( $types['posts'] ) ) {
			foreach ( Registry::sections( $page ) as $s ) {
				if ( ! empty( $s['on'] ) && 'posts' === ( $s['type'] ?? '' ) && 'theme' === ( $s['style'] ?? '' ) ) {
					Host::theme_card_assets();
					break;
				}
			}
		}

		// OC Reviews registers its bundle on every page; enqueueing the
		// handles is all it takes.
		if ( isset( $types['reviews'] ) && wp_style_is( 'ocr-front', 'registered' ) ) {
			wp_enqueue_style( 'ocr-front' );
			wp_enqueue_script( 'ocr-front' );
		}
	}

	/*
	 * ------------------------------------------------------- category lobby
	 */

	/**
	 * The lobby picker on a category's edit screen.
	 *
	 * @param \WP_Term $term Term.
	 */
	public function lobby_field( $term ): void {
		$current = absint( get_term_meta( $term->term_id, 'oc_lobby_page', true ) );
		$pages   = get_pages( array( 'meta_key' => Registry::META ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- a handful of composed pages.
		?>
		<tr class="form-field">
			<th scope="row"><label for="oc_lobby_page"><?php esc_html_e( 'Lobby page', 'oc-blocks' ); ?></label></th>
			<td>
				<select name="oc_lobby_page" id="oc_lobby_page">
					<option value="0"><?php esc_html_e( '— none —', 'oc-blocks' ); ?></option>
					<?php foreach ( (array) $pages as $page ) : ?>
						<option value="<?php echo absint( $page->ID ); ?>" <?php selected( $current, $page->ID ); ?>><?php echo esc_html( $page->post_title ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'A page built with OC Blocks, shown at the top of this category.', 'oc-blocks' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Keep the choice.
	 *
	 * @param int $term_id Term id.
	 */
	public function save_lobby( $term_id ): void {
		if ( isset( $_POST['oc_lobby_page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- rides the term edit screen's own nonce.
			$page = absint( wp_unslash( $_POST['oc_lobby_page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

			if ( $page > 0 ) {
				update_term_meta( (int) $term_id, 'oc_lobby_page', $page );
			} else {
				delete_term_meta( (int) $term_id, 'oc_lobby_page' );
			}
		}
	}

	/**
	 * The lobby itself, above the category's products.
	 */
	public function lobby(): void {
		if ( ! function_exists( 'is_product_category' ) || ! is_product_category() ) {
			return;
		}

		$term = get_queried_object();

		if ( ! $term instanceof \WP_Term ) {
			return;
		}

		$page = absint( get_term_meta( $term->term_id, 'oc_lobby_page', true ) );

		if ( $page > 0 && self::is_composed( $page ) ) {
			echo self::page_html( $page ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		}
	}
}
