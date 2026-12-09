<?php
/**
 * The block registry: every section type described once.
 *
 * One declaration drives three things — the composer's form, the sanitiser
 * and the renderer. Adding a block means describing it, never editing three
 * files. The same idea that runs the theme's menu panels, grown to page size.
 *
 * @package OC_Blocks
 */

declare( strict_types = 1 );

namespace OC\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Section types and their fields.
 */
final class Registry {

	/**
	 * Meta key holding a page's sections.
	 */
	public const META = '_oc_sections';

	/**
	 * The key a section's identity is stored under: 32 hex characters,
	 * minted the first time the section is saved and kept for as long as it
	 * exists. Editing, reordering and re-saving never touch it. Anything that
	 * needs to point at "this section" — a translation of its heading, say —
	 * points at the uid, never at its position in the list, which moves the
	 * moment someone drags a card.
	 */
	public const UID = 'uid';

	/**
	 * Whether a value is a uid we minted.
	 *
	 * @param mixed $value Candidate.
	 */
	public static function is_uid( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $value );
	}

	/**
	 * A fresh identity.
	 */
	public static function mint(): string {
		return str_replace( '-', '', wp_generate_uuid4() );
	}

	/**
	 * A section's or row's uid: its own when it carries a valid one nobody
	 * else on the page has claimed, a fresh one otherwise. The second case
	 * is how a new section gets its identity, and how a pasted copy of an
	 * existing one gets its own instead of sharing.
	 *
	 * @param array<string,mixed> $item Section or row, raw.
	 * @param array<string,true>  $seen Uids already claimed on this page; updated.
	 */
	private static function uid_for( array $item, array &$seen ): string {
		$uid = $item[ self::UID ] ?? '';

		if ( ! self::is_uid( $uid ) || isset( $seen[ $uid ] ) ) {
			$uid = self::mint();
		}

		$seen[ $uid ] = true;

		return $uid;
	}

	/**
	 * The shell every section wears: visibility, width, background, spacing
	 * and entrance. Declared once, inherited by every type.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function shell(): array {
		return array(
			'on'      => array(
				'type'  => 'toggle',
				'label' => __( 'Section is on', 'oc-blocks' ),
				'def'   => 1,
			),
			'dev'     => array(
				'type'    => 'seg',
				'label'   => __( 'Shown on', 'oc-blocks' ),
				'choices' => array(
					'both'    => __( 'Everywhere', 'oc-blocks' ),
					'desktop' => __( 'Desktop', 'oc-blocks' ),
					'mobile'  => __( 'Mobile', 'oc-blocks' ),
				),
				'def'     => 'both',
			),
			'w'       => array(
				'type'    => 'seg',
				'label'   => __( 'Width', 'oc-blocks' ),
				'choices' => array(
					'full'    => __( 'Edge to edge', 'oc-blocks' ),
					'content' => __( 'Content width', 'oc-blocks' ),
					'custom'  => __( 'Custom', 'oc-blocks' ),
				),
				'def'     => 'content',
			),
			'wpx'     => array(
				'type'  => 'number',
				'label' => __( 'Custom width (px)', 'oc-blocks' ),
				'def'   => 900,
				'min'   => 300,
				'max'   => 2400,
				'when'  => array( 'w' => array( 'custom' ) ),
			),
			'bg'      => array(
				'type'    => 'seg',
				'label'   => __( 'Background', 'oc-blocks' ),
				'choices' => array(
					'none'     => __( 'None', 'oc-blocks' ),
					'color'    => __( 'Colour', 'oc-blocks' ),
					'gradient' => __( 'Gradient', 'oc-blocks' ),
					'image'    => __( 'Image', 'oc-blocks' ),
					'video'    => __( 'Video', 'oc-blocks' ),
				),
				'def'     => 'none',
			),
			'bg1'     => array(
				'type'  => 'color',
				'label' => __( 'Colour', 'oc-blocks' ),
				'when'  => array( 'bg' => array( 'color', 'gradient' ) ),
			),
			'bg2'     => array(
				'type'  => 'color',
				'label' => __( 'Second colour', 'oc-blocks' ),
				'when'  => array( 'bg' => array( 'gradient' ) ),
			),
			'bga'     => array(
				'type'  => 'number',
				'label' => __( 'Gradient angle', 'oc-blocks' ),
				'def'   => 160,
				'min'   => 0,
				'max'   => 360,
				'when'  => array( 'bg' => array( 'gradient' ) ),
			),
			'bgimg'   => array(
				'type'  => 'image',
				'label' => __( 'Background image', 'oc-blocks' ),
				'when'  => array( 'bg' => array( 'image' ) ),
			),
			'bgvid'   => array(
				'type'  => 'video',
				'label' => __( 'Background video', 'oc-blocks' ),
				'when'  => array( 'bg' => array( 'video' ) ),
			),
			'overlay' => array(
				'type'  => 'range',
				'label' => __( 'Darken the background (%)', 'oc-blocks' ),
				'def'   => 0,
				'when'  => array( 'bg' => array( 'image', 'video' ) ),
			),
			'ink'     => array(
				'type'  => 'color',
				'label' => __( 'Text colour', 'oc-blocks' ),
			),
			'pt'      => array(
				'type'    => 'seg',
				'label'   => __( 'Space above', 'oc-blocks' ),
				'choices' => self::spaces(),
				'def'     => 'm',
			),
			'pb'      => array(
				'type'    => 'seg',
				'label'   => __( 'Space below', 'oc-blocks' ),
				'choices' => self::spaces(),
				'def'     => 'm',
			),
			// The same layout, on a phone. Empty follows the desktop value
			// (`of`); the composer shows these under its phone tab.
			'wm'      => array(
				'type'    => 'seg',
				'label'   => __( 'Width', 'oc-blocks' ),
				'choices' => array(
					'full'    => __( 'Edge to edge', 'oc-blocks' ),
					'content' => __( 'Content width', 'oc-blocks' ),
					'custom'  => __( 'Custom', 'oc-blocks' ),
				),
				'def'     => '',
				'dev'     => 'm',
				'of'      => 'w',
			),
			'wpxm'    => array(
				'type'  => 'number',
				'label' => __( 'Custom width (px)', 'oc-blocks' ),
				'def'   => 0,
				'min'   => 0,
				'max'   => 2400,
				'when'  => array( 'wm' => array( 'custom' ) ),
				'dev'   => 'm',
				'of'    => 'wpx',
			),
			'ptm'     => array(
				'type'    => 'seg',
				'label'   => __( 'Space above', 'oc-blocks' ),
				'choices' => self::spaces(),
				'def'     => '',
				'dev'     => 'm',
				'of'      => 'pt',
			),
			'pbm'     => array(
				'type'    => 'seg',
				'label'   => __( 'Space below', 'oc-blocks' ),
				'choices' => self::spaces(),
				'def'     => '',
				'dev'     => 'm',
				'of'      => 'pb',
			),
			'enter'   => array(
				'type'    => 'seg',
				'label'   => __( 'Entrance', 'oc-blocks' ),
				'choices' => array(
					'none'    => __( 'None', 'oc-blocks' ),
					'fade'    => __( 'Fade', 'oc-blocks' ),
					'rise'    => __( 'Rise', 'oc-blocks' ),
					'stagger' => __( 'One by one', 'oc-blocks' ),
				),
				'def'     => 'fade',
			),
		);
	}

	/**
	 * Spacing steps.
	 *
	 * @return array<string,string>
	 */
	private static function spaces(): array {
		return array(
			'0' => __( 'None', 'oc-blocks' ),
			's' => __( 'Small', 'oc-blocks' ),
			'm' => __( 'Normal', 'oc-blocks' ),
			'l' => __( 'Large', 'oc-blocks' ),
		);
	}

	/**
	 * Where words may stand on a banner.
	 *
	 * @return array<string,string>
	 */
	private static function positions(): array {
		return array(
			'cc' => __( 'Centre', 'oc-blocks' ),
			'cs' => __( 'Centre, reading side', 'oc-blocks' ),
			'bc' => __( 'Bottom centre', 'oc-blocks' ),
			'bs' => __( 'Bottom, reading side', 'oc-blocks' ),
			'ts' => __( 'Top, reading side', 'oc-blocks' ),
		);
	}

	/**
	 * The stories block's gallery picker.
	 *
	 * When OC Story is active its galleries are offered by name in a
	 * dropdown; without it the field falls back to a typed id, so a saved
	 * choice survives the plugin being switched off and on.
	 *
	 * @return array<string,mixed>
	 */
	private static function story_gallery_field(): array {
		if ( ! class_exists( '\\OCS\\Model\\Placement' ) ) {
			return array(
				'type'  => 'text',
				'label' => __( 'Placement id (from OC Story)', 'oc-blocks' ),
				'hint'  => __( 'Empty shows the default gallery; a placement id from the OC Story screen shows that one.', 'oc-blocks' ),
			);
		}

		$surfaces = array(
			'circles'  => __( 'circles', 'oc-blocks' ),
			'slider'   => __( 'slider', 'oc-blocks' ),
			'grid'     => __( 'grid', 'oc-blocks' ),
			'product'  => __( 'product cards', 'oc-blocks' ),
			'floating' => __( 'floating video', 'oc-blocks' ),
		);

		$choices = array( '' => __( 'The default gallery — all stories, as circles', 'oc-blocks' ) );

		foreach ( \OCS\Model\Placement::all() as $id => $placement ) {
			if ( empty( $placement['enabled'] ) ) {
				continue;
			}

			$label   = '' !== (string) $placement['label'] ? (string) $placement['label'] : $id;
			$surface = (string) ( $placement['surface'] ?? 'circles' );

			$choices[ $id ] = isset( $surfaces[ $surface ] )
				? $label . ' · ' . $surfaces[ $surface ]
				: $label;
		}

		return array(
			'type'    => 'select',
			'label'   => __( 'Which gallery', 'oc-blocks' ),
			'choices' => $choices,
			'def'     => '',
			'hint'    => __( 'The galleries defined in OC Story. How it looks — circles, slider, grid — travels with the gallery.', 'oc-blocks' ),
		);
	}

	/**
	 * The branches block's region picker — the site's own regions, by name.
	 *
	 * @return array<string,mixed>
	 */
	private static function branch_region_field(): array {
		$choices = array( '' => __( '— choose a region —', 'oc-blocks' ) );

		if ( taxonomy_exists( Branches::TAX ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => Branches::TAX,
					'hide_empty' => false,
				)
			);

			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					if ( $term instanceof \WP_Term ) {
						$choices[ (string) $term->term_id ] = $term->name;
					}
				}
			}
		}

		return array(
			'type'    => 'select',
			'label'   => __( 'Which region', 'oc-blocks' ),
			'choices' => $choices,
			'def'     => '',
			'when'    => array( 'source' => array( 'region' ) ),
		);
	}

	/**
	 * The icon library's names, for the picker.
	 *
	 * @return array<string,string>
	 */
	private static function icon_choices(): array {
		return array(
			'truck'    => __( 'Delivery truck', 'oc-blocks' ),
			'returns'  => __( 'Easy returns', 'oc-blocks' ),
			'badge'    => __( 'Trust badge', 'oc-blocks' ),
			'shield'   => __( 'Warranty shield', 'oc-blocks' ),
			'card'     => __( 'Payment card', 'oc-blocks' ),
			'support'  => __( 'Support headset', 'oc-blocks' ),
			'gift'     => __( 'Gift', 'oc-blocks' ),
			'star'     => __( 'Star', 'oc-blocks' ),
			'heart'    => __( 'Heart', 'oc-blocks' ),
			'leaf'     => __( 'Leaf', 'oc-blocks' ),
			'clock'    => __( 'Clock', 'oc-blocks' ),
			'box'      => __( 'Package', 'oc-blocks' ),
			'phone'    => __( 'Handset', 'oc-blocks' ),
			'tools'    => __( 'Assembly tools', 'oc-blocks' ),
			'armchair' => __( 'Armchair', 'oc-blocks' ),
			'ruler'    => __( 'Measuring tape', 'oc-blocks' ),
			'sparkle'  => __( 'Sparkle', 'oc-blocks' ),
		);
	}

	/**
	 * What a contact-form field can be. The first four are the lead's own
	 * columns on the Leads screen; the rest travel with it as extras.
	 *
	 * @return array<string,string> Kind => label.
	 */
	public static function field_kinds(): array {
		return array(
			'name'   => __( 'Full name', 'oc-blocks' ),
			'phone'  => __( 'Phone', 'oc-blocks' ),
			'email'  => __( 'Email', 'oc-blocks' ),
			'msg'    => __( 'Message', 'oc-blocks' ),
			'text'   => __( 'Short text', 'oc-blocks' ),
			'long'   => __( 'Long text', 'oc-blocks' ),
			'number' => __( 'Number', 'oc-blocks' ),
			'date'   => __( 'Date', 'oc-blocks' ),
			'select' => __( 'Dropdown', 'oc-blocks' ),
		);
	}

	/**
	 * Every section type.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function types(): array {
		$types = array(

			'hero'       => array(
				'label'  => __( 'Banner / slider', 'oc-blocks' ),
				'blurb'  => __( 'One picture is a banner; several are a slider.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2" opacity=".4"/><path d="M6 12h0M18 12h0" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><circle cx="10" cy="19.5" r="0" /><path d="M9 21.5h6" stroke="currentColor" stroke-width="2" stroke-linecap="round" opacity=".6"/></svg>',
				'fields' => array(
					'slides'   => array(
						'type'  => 'slides',
						'label' => __( 'Slides', 'oc-blocks' ),
						'sub'   => array(
							'product' => array(
								'type'  => 'product',
								'label' => __( 'A product from the shop (optional)', 'oc-blocks' ),
								'hint'  => __( 'Its picture, name, short description and link fill the slide — every one of them can still be changed below.', 'oc-blocks' ),
							),
							'img'     => array(
								'type'  => 'image',
								'label' => __( 'Picture — desktop', 'oc-blocks' ),
							),
							'imgm'    => array(
								'type'  => 'image',
								'label' => __( 'Picture — mobile (optional)', 'oc-blocks' ),
							),
							'vid'     => array(
								'type'  => 'video',
								'label' => __( 'Or a video', 'oc-blocks' ),
							),
							'poster'  => array(
								'type'  => 'image',
								'label' => __( 'Video poster (a still shown until the film plays)', 'oc-blocks' ),
							),
							'fit'     => array(
								'type'    => 'seg',
								'label'   => __( 'How the picture sits — desktop', 'oc-blocks' ),
								'hint'    => __( 'Fills: covers the whole banner, trimming what does not fit. Edge to edge: always the full width, only the top or bottom give way. Whole: nothing trimmed, with room around it.', 'oc-blocks' ),
								'choices' => array(
									'cover'   => __( 'Fills', 'oc-blocks' ),
									'width'   => __( 'Edge to edge', 'oc-blocks' ),
									'contain' => __( 'Whole', 'oc-blocks' ),
								),
								'def'     => 'cover',
							),
							'fy'      => array(
								'type'  => 'range',
								'label' => __( 'Which part shows — top (0) to bottom (100)', 'oc-blocks' ),
								'def'   => 50,
								'when'  => array( 'fit' => array( 'cover', 'width' ) ),
							),
							'fitm'    => array(
								'type'    => 'seg',
								'label'   => __( 'How the picture sits — phones', 'oc-blocks' ),
								'choices' => array(
									'same'    => __( 'As on the desktop', 'oc-blocks' ),
									'cover'   => __( 'Fills', 'oc-blocks' ),
									'width'   => __( 'Edge to edge', 'oc-blocks' ),
									'contain' => __( 'Whole', 'oc-blocks' ),
								),
								'def'     => 'same',
							),
							'fym'     => array(
								'type'  => 'range',
								'label' => __( 'Which part shows on phones — top (0) to bottom (100)', 'oc-blocks' ),
								'def'   => 50,
								'when'  => array( 'fitm' => array( 'cover', 'width' ) ),
							),
							'fbg'     => array(
								'type'  => 'color',
								'label' => __( 'The room around the picture', 'oc-blocks' ),
								'hint'  => __( 'Where the picture does not reach (edge to edge, or whole). Empty: the same picture, enlarged and blurred.', 'oc-blocks' ),
							),
							'heading' => array(
								'type'  => 'text',
								'label' => __( 'Heading', 'oc-blocks' ),
							),
							'text'    => array(
								'type'  => 'text',
								'label' => __( 'A line under it', 'oc-blocks' ),
							),
							'cta'     => array(
								'type'  => 'text',
								'label' => __( 'Button words', 'oc-blocks' ),
							),
							'url'     => array(
								'type'  => 'url',
								'label' => __( 'Leads to', 'oc-blocks' ),
							),
							'cta2'    => array(
								'type'  => 'text',
								'label' => __( 'Second button — outline (optional)', 'oc-blocks' ),
							),
							'url2'    => array(
								'type'  => 'url',
								'label' => __( 'The second button leads to', 'oc-blocks' ),
							),
							'cd'      => array(
								'type'  => 'text',
								'label' => __( 'Countdown until (optional)', 'oc-blocks' ),
								'hint'  => __( 'Date and time, like: 2026-09-30 23:59 — a ticking clock joins the slide.', 'oc-blocks' ),
							),
						),
					),
					'pos'      => array(
						'type'    => 'seg',
						'label'   => __( 'Words sit', 'oc-blocks' ),
						'choices' => self::positions(),
						'def'     => 'cc',
						'group'   => 'design',
					),
					'tone'     => array(
						'type'    => 'seg',
						'label'   => __( 'Words are', 'oc-blocks' ),
						'choices' => array(
							'light' => __( 'Light', 'oc-blocks' ),
							'dark'  => __( 'Dark', 'oc-blocks' ),
						),
						'def'     => 'light',
						'group'   => 'design',
					),
					'hl'       => array(
						'type'    => 'seg',
						'label'   => __( 'The slides\' headings are', 'oc-blocks' ),
						'hint'    => __( 'For search engines. A banner\'s words are a call, not the page\'s title: an H2, or plain words when the page already has its headings.', 'oc-blocks' ),
						'choices' => array(
							'h2' => 'H2',
							'h3' => 'H3',
							'p'  => __( 'Plain words', 'oc-blocks' ),
						),
						'def'     => 'h2',
						'group'   => 'design',
					),
					'shade'    => array(
						'type'  => 'range',
						'label' => __( 'Darken the picture (%)', 'oc-blocks' ),
						'def'   => 20,
						'group' => 'design',
					),
					'h'        => array(
						'type'  => 'number',
						'label' => __( 'Height — desktop (px)', 'oc-blocks' ),
						'hint'  => __( '0 is natural: the banner takes the shape of the picture or video, and nothing is cut off.', 'oc-blocks' ),
						'def'   => 560,
						'min'   => 0,
						'max'   => 1200,
						'group' => 'design',
					),
					'hm'       => array(
						'type'  => 'number',
						'label' => __( 'Height — mobile (px)', 'oc-blocks' ),
						'hint'  => __( '0 is natural: the banner takes the shape of the picture or video, and nothing is cut off.', 'oc-blocks' ),
						'def'   => 440,
						'min'   => 0,
						'max'   => 900,
						'group' => 'design',
					),
					'layd'     => array(
						'type'    => 'seg',
						'label'   => __( 'Slides stand — desktop', 'oc-blocks' ),
						'hint'    => __( 'Peeking: the next slide shows in part beside the current one. Centred: one in the middle, its neighbours dimmed on either side — a click on one brings it over.', 'oc-blocks' ),
						'choices' => array(
							'one'    => __( 'One at a time', 'oc-blocks' ),
							'peek'   => __( 'Next one peeking', 'oc-blocks' ),
							'center' => __( 'Centred, neighbours dimmed', 'oc-blocks' ),
						),
						'def'     => 'one',
						'group'   => 'design',
					),
					'laym'     => array(
						'type'    => 'seg',
						'label'   => __( 'Slides stand — phones', 'oc-blocks' ),
						'choices' => array(
							'one'  => __( 'One at a time', 'oc-blocks' ),
							'peek' => __( 'Next one peeking', 'oc-blocks' ),
						),
						'def'     => 'one',
						'group'   => 'design',
					),
					'mtext'    => array(
						'type'    => 'seg',
						'label'   => __( 'Words on phones', 'oc-blocks' ),
						'hint'    => __( 'At the bottom: the words sit low and to the side, small, over a dark fade that keeps them readable. The buttons step aside — a tap anywhere on the slide leads where the first button would.', 'oc-blocks' ),
						'choices' => array(
							'over'   => __( 'As on the desktop', 'oc-blocks' ),
							'bottom' => __( 'At the bottom, on a dark fade', 'oc-blocks' ),
						),
						'def'     => 'over',
						'group'   => 'design',
					),
					'hsm'      => array(
						'type'  => 'number',
						'label' => __( 'Heading size on phones (px, 0 — automatic)', 'oc-blocks' ),
						'hint'  => __( 'The line under it follows, a little smaller.', 'oc-blocks' ),
						'def'   => 0,
						'min'   => 0,
						'max'   => 40,
						'group' => 'design',
					),
					'effect'   => array(
						'type'    => 'seg',
						'label'   => __( 'Slide change', 'oc-blocks' ),
						'choices' => array(
							'slide' => __( 'Slide', 'oc-blocks' ),
							'fade'  => __( 'Fade', 'oc-blocks' ),
						),
						'def'     => 'slide',
						'group'   => 'design',
					),
					'auto'     => array(
						'type'  => 'number',
						'label' => __( 'Change every (seconds, 0 off)', 'oc-blocks' ),
						'def'   => 5,
						'min'   => 0,
						'max'   => 20,
						'group' => 'design',
					),
					'arrows'   => array(
						'type'  => 'toggle',
						'label' => __( 'Arrows', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
					'vcover'   => array(
						'type'  => 'toggle',
						'label' => __( 'Video stretches over the whole area (crop)', 'oc-blocks' ),
						'hint'  => __( 'Off: the whole frame shows, with bars where the proportions differ.', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
					'dots'     => array(
						'type'  => 'toggle',
						'label' => __( 'Dots', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
					'dotsd'    => array(
						'type'    => 'seg',
						'label'   => __( 'Dots — desktop', 'oc-blocks' ),
						'choices' => array(
							'on'    => __( 'On the picture', 'oc-blocks' ),
							'below' => __( 'Under it', 'oc-blocks' ),
						),
						'def'     => 'on',
						'when'    => array( 'dots' => array( '1', 1, true ) ),
						'group'   => 'design',
						'half'    => true,
					),
					'dotsm'    => array(
						'type'    => 'seg',
						'label'   => __( 'Dots — phones', 'oc-blocks' ),
						'choices' => array(
							'on'    => __( 'On the picture', 'oc-blocks' ),
							'below' => __( 'Under it', 'oc-blocks' ),
						),
						'def'     => 'on',
						'when'    => array( 'dots' => array( '1', 1, true ) ),
						'group'   => 'design',
						'half'    => true,
					),
					'parallax' => array(
						'type'    => 'seg',
						'label'   => __( 'Parallax', 'oc-blocks' ),
						'hint'    => __( 'Gentle: the picture drifts slower than the page. Full: the picture stands still and the page glides over it.', 'oc-blocks' ),
						'choices' => array(
							'0'   => __( 'No parallax', 'oc-blocks' ),
							'30'  => __( 'Gentle parallax', 'oc-blocks' ),
							'100' => __( 'Full parallax', 'oc-blocks' ),
						),
						'snap'    => array( 0, 30, 100 ),
						'def'     => '0',
						'group'   => 'design',
					),
					'txtc'     => array(
						'type'  => 'color',
						'label' => __( 'Text colour', 'oc-blocks' ),
						'hint'  => __( 'Empty follows the light/dark tone.', 'oc-blocks' ),
						'group' => 'design',
					),
					'ctac'     => array(
						'type'  => 'color',
						'label' => __( 'Button colour', 'oc-blocks' ),
						'group' => 'design',
					),
					'ctat'     => array(
						'type'  => 'color',
						'label' => __( 'Button text colour', 'oc-blocks' ),
						'group' => 'design',
					),
					'corners'  => array(
						'type'    => 'seg',
						'label'   => __( 'Corners — desktop', 'oc-blocks' ),
						'choices' => array(
							'sharp' => __( 'Sharp', 'oc-blocks' ),
							'soft'  => __( 'Softened', 'oc-blocks' ),
						),
						'def'     => 'sharp',
						'group'   => 'design',
						'half'    => true,
					),
					'cornersm' => array(
						'type'    => 'seg',
						'label'   => __( 'Corners — phones', 'oc-blocks' ),
						'choices' => array(
							'same'  => __( 'As on the desktop', 'oc-blocks' ),
							'sharp' => __( 'Sharp', 'oc-blocks' ),
							'soft'  => __( 'Softened', 'oc-blocks' ),
						),
						'def'     => 'same',
						'group'   => 'design',
						'half'    => true,
					),
					'fadebg'   => array(
						'type'  => 'color',
						'label' => __( 'The colour between slides (fade)', 'oc-blocks' ),
						'hint'  => __( 'The slide breathes out into this before the next one arrives. Empty is near-black.', 'oc-blocks' ),
						'when'  => array( 'effect' => array( 'fade' ) ),
						'group' => 'design',
					),
					'cdpos'    => array(
						'type'    => 'seg',
						'label'   => __( 'Countdown sits', 'oc-blocks' ),
						'choices' => array(
							'under' => __( 'Under the words', 'oc-blocks' ),
							'side'  => __( 'On the other side', 'oc-blocks' ),
						),
						'def'     => 'side',
						'group'   => 'design',
					),
				),
			),

			'content'    => array(
				'label'  => __( 'Words', 'oc-blocks' ),
				'blurb'  => __( 'A heading, a few lines, a button.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><path d="M4 6h16M4 11h16M4 16h9" stroke="currentColor" stroke-width="2" stroke-linecap="round" opacity=".8"/></svg>',
				'fields' => array(
					'eyebrow' => array(
						'type'  => 'text',
						'label' => __( 'Little line above', 'oc-blocks' ),
					),
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'text'    => array(
						'type'  => 'textarea',
						'label' => __( 'The words', 'oc-blocks' ),
					),
					'cta'     => array(
						'type'  => 'text',
						'label' => __( 'Button words', 'oc-blocks' ),
					),
					'url'     => array(
						'type'  => 'url',
						'label' => __( 'Leads to', 'oc-blocks' ),
					),
					'align'   => array(
						'type'    => 'seg',
						'label'   => __( 'Aligned', 'oc-blocks' ),
						'choices' => array(
							'start'  => __( 'To the side', 'oc-blocks' ),
							'center' => __( 'Centred', 'oc-blocks' ),
						),
						'def'     => 'center',
						'group'   => 'design',
					),
					'btn'     => array(
						'type'    => 'seg',
						'label'   => __( 'Button style', 'oc-blocks' ),
						'choices' => array(
							'theme'   => __( 'Theme button', 'oc-blocks' ),
							'minimal' => __( 'Underlined word', 'oc-blocks' ),
						),
						'def'     => 'theme',
						'group'   => 'design',
					),
				),
			),

			'products'   => array(
				'label'  => __( 'Products', 'oc-blocks' ),
				'blurb'  => __( 'A shelf of products, grid or slider.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="3" y="4" width="8" height="9" rx="1.5" opacity=".45"/><rect x="13" y="4" width="8" height="9" rx="1.5" opacity=".45"/><path d="M3 16h8M13 16h8M3 19.5h5M13 19.5h5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
				'fields' => array(
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'mode'    => array(
						'type'    => 'seg',
						'label'   => __( 'Which products', 'oc-blocks' ),
						'choices' => array(
							'cat'    => __( 'From a category', 'oc-blocks' ),
							'brand'  => __( 'From a brand', 'oc-blocks' ),
							'manual' => __( 'The ones I choose', 'oc-blocks' ),
							'sales'  => __( 'Best sellers', 'oc-blocks' ),
							'new'    => __( 'Newest', 'oc-blocks' ),
							'sale'   => __( 'On sale', 'oc-blocks' ),
							'viewed' => __( 'Products they viewed', 'oc-blocks' ),
						),
						'def'     => 'cat',
					),
					'brands'  => array(
						'type'  => 'brands',
						'label' => __( 'Which brands', 'oc-blocks' ),
						'hint'  => __( 'The products of every brand ticked here.', 'oc-blocks' ),
						'when'  => array( 'mode' => array( 'brand' ) ),
					),
					'bcat'    => array(
						'type'  => 'category',
						'label' => __( 'Only in this category (optional)', 'oc-blocks' ),
						'hint'  => __( 'Brand and category together — say, the brand\'s women\'s coats.', 'oc-blocks' ),
						'when'  => array( 'mode' => array( 'brand' ) ),
					),
					'cat'     => array(
						'type'  => 'category',
						'label' => __( 'The category', 'oc-blocks' ),
						'when'  => array( 'mode' => array( 'cat' ) ),
					),
					'picks'   => array(
						'type'  => 'products',
						'label' => __( 'The products', 'oc-blocks' ),
						'when'  => array( 'mode' => array( 'manual' ) ),
					),
					'instock' => array(
						'type'  => 'toggle',
						'label' => __( 'Only products in stock', 'oc-blocks' ),
						'hint'  => __( 'Out-of-stock products stay off this shelf. A product with sizes or colours stays while any of them is in stock.', 'oc-blocks' ),
						'def'   => 0,
					),
					'order'   => array(
						'type'    => 'select',
						'label'   => __( 'In the order', 'oc-blocks' ),
						'choices' => array(
							'auto'       => __( 'As the source has them', 'oc-blocks' ),
							'price'      => __( 'Price — low to high', 'oc-blocks' ),
							'price-desc' => __( 'Price — high to low', 'oc-blocks' ),
							'date'       => __( 'Newest first', 'oc-blocks' ),
							'popularity' => __( 'Best sellers first', 'oc-blocks' ),
						),
						'def'     => 'auto',
					),
					'count'   => array(
						'type'  => 'number',
						'label' => __( 'How many', 'oc-blocks' ),
						'def'   => 8,
						'min'   => 2,
						'max'   => 24,
					),
					'layout'  => array(
						'type'    => 'seg',
						'label'   => __( 'Laid as', 'oc-blocks' ),
						'choices' => array(
							'slider' => __( 'Slider', 'oc-blocks' ),
							'grid'   => __( 'Grid', 'oc-blocks' ),
						),
						'def'     => 'slider',
						'dev'     => 'd',
						'group'   => 'design',
					),
					'cols'    => array(
						'type'  => 'number',
						'label' => __( 'Per row — desktop', 'oc-blocks' ),
						'dev'   => 'd',
						'def'   => 4,
						'min'   => 2,
						'max'   => 6,
						'group' => 'design',
					),
					'gap'     => array(
						'type'    => 'seg',
						'label'   => __( 'Space between', 'oc-blocks' ),
						'choices' => array(
							'normal' => __( 'Normal', 'oc-blocks' ),
							'small'  => __( 'Small', 'oc-blocks' ),
							'tight'  => __( 'Touching', 'oc-blocks' ),
						),
						'def'     => 'normal',
						'group'   => 'design',
					),
					'all'     => array(
						'type'  => 'toggle',
						'label' => __( '"All products" button', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
					'mcols'   => array(
						'type'    => 'seg',
						'label'   => __( 'Mobile slider shows', 'oc-blocks' ),
						'choices' => array(
							'1' => __( 'One product and a peek', 'oc-blocks' ),
							'2' => __( 'Two products and a peek', 'oc-blocks' ),
						),
						'def'     => '1',
						'dev'     => 'm',
						'group'   => 'design',
					),
					'allurl'  => array(
						'type'  => 'url',
						'label' => __( 'It leads to (empty: the category)', 'oc-blocks' ),
						'when'  => array( 'all' => array( '1' ) ),
						'group' => 'design',
					),
				),
			),

			'categories' => array(
				'label'  => __( 'Categories', 'oc-blocks' ),
				'blurb'  => __( 'Doors to the aisles — circles, cards, a slider.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><circle cx="7" cy="7" r="4" opacity=".45"/><circle cx="17" cy="7" r="4" opacity=".45"/><circle cx="7" cy="17" r="4" opacity=".45"/><circle cx="17" cy="17" r="4" opacity=".45"/></svg>',
				'fields' => array(
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'cats'    => array(
						'type'  => 'cats',
						'label' => __( 'Which categories', 'oc-blocks' ),
						'hint'  => __( 'Tick the categories, then drag them (or use the arrows) into the order they should stand. A picture chosen here is saved on the category itself.', 'oc-blocks' ),
					),
					'shape'   => array(
						'type'    => 'seg',
						'label'   => __( 'Shape', 'oc-blocks' ),
						'choices' => array(
							'circle'   => __( 'Circles', 'oc-blocks' ),
							'square'   => __( 'Squares', 'oc-blocks' ),
							'portrait' => __( 'Upright', 'oc-blocks' ),
							'custom'   => __( 'Custom height', 'oc-blocks' ),
						),
						'def'     => 'circle',
						'group'   => 'design',
					),
					'h'       => array(
						'type'  => 'number',
						'label' => __( 'Tile height (px)', 'oc-blocks' ),
						'def'   => 320,
						'min'   => 80,
						'max'   => 900,
						'dev'   => 'd',
						'when'  => array( 'shape' => array( 'custom' ) ),
						'group' => 'design',
					),
					'hm'      => array(
						'type'  => 'number',
						'label' => __( 'Tile height (px)', 'oc-blocks' ),
						'def'   => 220,
						'min'   => 60,
						'max'   => 700,
						'dev'   => 'm',
						'when'  => array( 'shape' => array( 'custom' ) ),
						'group' => 'design',
					),
					'fit'     => array(
						'type'    => 'seg',
						'label'   => __( 'The picture', 'oc-blocks' ),
						'hint'    => __( 'Fill crops to the shape; whole shows all of it, with room around where the proportions differ.', 'oc-blocks' ),
						'choices' => array(
							'cover'   => __( 'Fills the shape', 'oc-blocks' ),
							'contain' => __( 'Shows whole', 'oc-blocks' ),
						),
						'def'     => 'cover',
						'group'   => 'design',
					),
					'anchor'  => array(
						'type'    => 'seg',
						'label'   => __( 'The crop keeps', 'oc-blocks' ),
						'hint'    => __( 'Which end of a picture survives when it is taller than the tile. A category with its own picture position (on its edit screen) wins.', 'oc-blocks' ),
						'choices' => array(
							'center' => __( 'The middle', 'oc-blocks' ),
							'top'    => __( 'The top', 'oc-blocks' ),
							'bottom' => __( 'The bottom', 'oc-blocks' ),
						),
						'def'     => 'center',
						'when'    => array( 'fit' => array( 'cover' ) ),
						'group'   => 'design',
					),
					'corners' => array(
						'type'    => 'seg',
						'label'   => __( 'Corners', 'oc-blocks' ),
						'choices' => array(
							'sharp' => __( 'Sharp', 'oc-blocks' ),
							'soft'  => __( 'Softened', 'oc-blocks' ),
						),
						'def'     => 'soft',
						'when'    => array( 'shape' => array( 'square', 'portrait', 'custom' ) ),
						'group'   => 'design',
					),
					'words'   => array(
						'type'    => 'seg',
						'label'   => __( 'The name sits', 'oc-blocks' ),
						'choices' => array(
							'under'  => __( 'Under', 'oc-blocks' ),
							'center' => __( 'On it, centred', 'oc-blocks' ),
							'bottom' => __( 'On it, at the bottom', 'oc-blocks' ),
						),
						'def'     => 'under',
						'group'   => 'design',
					),
					'wstyle'  => array(
						'type'    => 'seg',
						'label'   => __( 'Name style', 'oc-blocks' ),
						'choices' => array(
							'clean' => __( 'Plain', 'oc-blocks' ),
							'chip'  => __( 'On white, styled like the buttons', 'oc-blocks' ),
						),
						'def'     => 'clean',
						'group'   => 'design',
					),
					'wsize'   => array(
						'type'  => 'number',
						'label' => __( 'Name size (px, 0 — as the design)', 'oc-blocks' ),
						'def'   => 0,
						'min'   => 0,
						'max'   => 48,
						'dev'   => 'd',
						'group' => 'design',
						'half'  => true,
					),
					'wsizem'  => array(
						'type'  => 'number',
						'label' => __( 'Name size (px, 0 — as the design)', 'oc-blocks' ),
						'def'   => 0,
						'min'   => 0,
						'max'   => 40,
						'dev'   => 'm',
						'group' => 'design',
						'half'  => true,
					),
					'wshadow' => array(
						'type'  => 'toggle',
						'label' => __( 'Shadow under the name on the picture', 'oc-blocks' ),
						'def'   => true,
						'when'  => array( 'words' => array( 'center', 'bottom' ) ),
						'group' => 'design',
					),
					'names'   => array(
						'type'  => 'labels',
						'label' => __( 'Display names', 'oc-blocks' ),
					),
					'layout'  => array(
						'type'    => 'seg',
						'label'   => __( 'Laid as', 'oc-blocks' ),
						'choices' => array(
							'slider' => __( 'Slider', 'oc-blocks' ),
							'grid'   => __( 'Grid', 'oc-blocks' ),
						),
						'def'     => 'slider',
						'dev'     => 'd',
						'group'   => 'design',
					),
					'cols'    => array(
						'type'  => 'number',
						'label' => __( 'Per row — desktop', 'oc-blocks' ),
						'dev'   => 'd',
						'def'   => 5,
						'min'   => 2,
						'max'   => 8,
						'group' => 'design',
					),
					'gap'     => array(
						'type'    => 'seg',
						'label'   => __( 'Space between', 'oc-blocks' ),
						'choices' => array(
							'normal' => __( 'Normal', 'oc-blocks' ),
							'small'  => __( 'Small', 'oc-blocks' ),
							'large'  => __( 'Airy', 'oc-blocks' ),
							'none'   => __( 'No space', 'oc-blocks' ),
						),
						'def'     => 'normal',
						'group'   => 'design',
					),
					'hover'   => array(
						'type'    => 'seg',
						'label'   => __( 'Under the cursor', 'oc-blocks' ),
						'choices' => array(
							'zoom' => __( 'Gentle zoom', 'oc-blocks' ),
							'none' => __( 'Nothing', 'oc-blocks' ),
						),
						'def'     => 'zoom',
						'group'   => 'design',
					),
					'mlay'    => array(
						'type'    => 'seg',
						'label'   => __( 'Mobile layout', 'oc-blocks' ),
						'choices' => array(
							'1'      => __( 'One per row', 'oc-blocks' ),
							'2'      => __( 'Two per row', 'oc-blocks' ),
							'3'      => __( 'Three per row', 'oc-blocks' ),
							'slider' => __( 'Slider', 'oc-blocks' ),
						),
						'def'     => '2',
						'dev'     => 'm',
						'group'   => 'design',
					),
					'run'     => array(
						'type'  => 'toggle',
						'label' => __( 'Move by themselves, like the running line', 'oc-blocks' ),
						'hint'  => __( 'Wherever the categories stand as a slider. The cursor over them, or a finger on them, stops them; five seconds after the last touch they move on.', 'oc-blocks' ),
						'def'   => 0,
						'group' => 'design',
					),
					'rspeed'  => array(
						'type'  => 'number',
						'label' => __( 'Speed (seconds per round)', 'oc-blocks' ),
						'def'   => 30,
						'min'   => 6,
						'max'   => 120,
						'when'  => array( 'run' => array( '1', 1, true ) ),
						'group' => 'design',
						'half'  => true,
					),
					'rdir'    => array(
						'type'    => 'seg',
						'label'   => __( 'Moves', 'oc-blocks' ),
						'choices' => array(
							'rtl' => __( 'Right to left', 'oc-blocks' ),
							'ltr' => __( 'Left to right', 'oc-blocks' ),
						),
						'def'     => 'rtl',
						'when'    => array( 'run' => array( '1', 1, true ) ),
						'group'   => 'design',
						'half'    => true,
					),
				),
			),

			'marquee'    => array(
				'label'  => __( 'Running line', 'oc-blocks' ),
				'blurb'  => __( 'A line of words on the move.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><path d="M2 12h14M13 8l4 4-4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" opacity=".8"/><path d="M20 5v14" stroke="currentColor" stroke-width="2" stroke-linecap="round" opacity=".3"/></svg>',
				'fields' => array(
					'text'  => array(
						'type'  => 'text',
						'label' => __( 'The words', 'oc-blocks' ),
						'def'   => '',
					),
					'url'   => array(
						'type'  => 'url',
						'label' => __( 'Leads to (optional)', 'oc-blocks' ),
						'hint'  => __( 'Give an address and the whole strip becomes a link.', 'oc-blocks' ),
					),
					'size'  => array(
						'type'  => 'number',
						'label' => __( 'Letter size — desktop (px)', 'oc-blocks' ),
						'def'   => 42,
						'min'   => 14,
						'max'   => 160,
						'group' => 'design',
						'half'  => true,
					),
					'sizem' => array(
						'type'  => 'number',
						'label' => __( 'Letter size — mobile (px)', 'oc-blocks' ),
						'def'   => 0,
						'min'   => 0,
						'max'   => 160,
						'group' => 'design',
						'half'  => true,
					),
					'color' => array(
						'type'  => 'color',
						'label' => __( 'Letter colour', 'oc-blocks' ),
						'group' => 'design',
						'half'  => true,
					),
					'bgc'   => array(
						'type'  => 'color',
						'label' => __( 'Strip background', 'oc-blocks' ),
						'hint'  => __( 'Rides the angle with the words — a diagonal ribbon.', 'oc-blocks' ),
						'group' => 'design',
						'half'  => true,
					),
					'speed' => array(
						'type'  => 'number',
						'label' => __( 'Speed (seconds per round)', 'oc-blocks' ),
						'def'   => 20,
						'min'   => 4,
						'max'   => 90,
						'group' => 'design',
					),
					'dir'   => array(
						'type'    => 'seg',
						'label'   => __( 'Moves', 'oc-blocks' ),
						'choices' => array(
							'rtl' => __( 'Right to left', 'oc-blocks' ),
							'ltr' => __( 'Left to right', 'oc-blocks' ),
						),
						'def'     => 'rtl',
						'group'   => 'design',
					),
					'angle' => array(
						'type'  => 'number',
						'label' => __( 'Angle (degrees)', 'oc-blocks' ),
						'def'   => 0,
						'min'   => -10,
						'max'   => 10,
						'group' => 'design',
					),
				),
			),

			'brands'     => array(
				'label'  => __( 'Brands', 'oc-blocks' ),
				'blurb'  => __( 'The logos, in a quiet row.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="2.5" y="8" width="5.5" height="8" rx="1" opacity=".45"/><rect x="9.5" y="8" width="5.5" height="8" rx="1" opacity=".45"/><rect x="16.5" y="8" width="5.5" height="8" rx="1" opacity=".45"/></svg>',
				'fields' => array(
					'heading'   => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'picks'     => array(
						'type'  => 'brands',
						'label' => __( 'Which brands', 'oc-blocks' ),
						'hint'  => __( 'Tick none and every brand with a product shows, by name.', 'oc-blocks' ),
					),
					'more'      => array(
						'type'  => 'toggle',
						'label' => __( 'A button to all the brands', 'oc-blocks' ),
						'def'   => false,
					),
					'morelabel' => array(
						'type'  => 'text',
						'label' => __( 'The button says', 'oc-blocks' ),
						'when'  => array( 'more' => array( '1', 1, true ) ),
					),
					'moreurl'   => array(
						'type'  => 'text',
						'label' => __( 'And goes to', 'oc-blocks' ),
						'hint'  => __( 'Leave empty for the brands archive.', 'oc-blocks' ),
						'when'  => array( 'more' => array( '1', 1, true ) ),
					),
					'shape'     => array(
						'type'    => 'seg',
						'label'   => __( 'Tile shape', 'oc-blocks' ),
						'choices' => array(
							'free'   => __( 'By the logo', 'oc-blocks' ),
							'square' => __( 'Square', 'oc-blocks' ),
							'rect'   => __( 'Rectangle', 'oc-blocks' ),
						),
						'def'     => 'free',
						'group'   => 'design',
					),
					'height'    => array(
						'type'  => 'range',
						'label' => __( 'Tile height', 'oc-blocks' ),
						'def'   => 120,
						'min'   => 60,
						'max'   => 320,
						'step'  => 4,
						'unit'  => 'px',
						'when'  => array( 'shape' => array( 'rect' ) ),
						'group' => 'design',
					),
					'bg'        => array(
						'type'    => 'seg',
						'label'   => __( 'Tile background', 'oc-blocks' ),
						'choices' => array(
							'none'   => __( 'None', 'oc-blocks' ),
							'colour' => __( 'A colour', 'oc-blocks' ),
						),
						'def'     => 'none',
						'group'   => 'design',
					),
					'bgc'       => array(
						'type'  => 'color',
						'label' => __( 'The colour', 'oc-blocks' ),
						'def'   => '#f5f5f5',
						'when'  => array( 'bg' => array( 'colour' ) ),
						'group' => 'design',
					),
					'logo'      => array(
						'type'  => 'range',
						'label' => __( 'Logo size', 'oc-blocks' ),
						'hint'  => __( 'A share of the tile. The logo keeps its proportions and stays centred.', 'oc-blocks' ),
						'def'   => 100,
						'min'   => 30,
						'max'   => 100,
						'step'  => 5,
						'unit'  => '%',
						'dev'   => 'd',
						'group' => 'design',
					),
					'mlogo'     => array(
						'type'  => 'range',
						'label' => __( 'Logo size', 'oc-blocks' ),
						'hint'  => __( 'A share of the tile. The logo keeps its proportions and stays centred.', 'oc-blocks' ),
						'def'   => 100,
						'min'   => 30,
						'max'   => 100,
						'step'  => 5,
						'unit'  => '%',
						'dev'   => 'm',
						'group' => 'design',
					),
					'tone'      => array(
						'type'    => 'seg',
						'label'   => __( 'Logo colour', 'oc-blocks' ),
						'hint'    => __( 'Grey lifts to full colour when the pointer rests on it.', 'oc-blocks' ),
						'choices' => array(
							'grey'   => __( 'Grey', 'oc-blocks' ),
							'colour' => __( 'Full colour', 'oc-blocks' ),
						),
						'def'     => 'grey',
						'dev'     => 'd',
						'group'   => 'design',
					),
					'mtone'     => array(
						'type'    => 'seg',
						'label'   => __( 'Logo colour', 'oc-blocks' ),
						'hint'    => __( 'A touch screen has no hover, so this is how the logo stays.', 'oc-blocks' ),
						'choices' => array(
							'grey'   => __( 'Grey', 'oc-blocks' ),
							'colour' => __( 'Full colour', 'oc-blocks' ),
						),
						'def'     => 'grey',
						'dev'     => 'm',
						'group'   => 'design',
					),
					'pad'       => array(
						'type'  => 'range',
						'label' => __( 'Space around the logo', 'oc-blocks' ),
						'def'   => 0,
						'min'   => 0,
						'max'   => 48,
						'step'  => 2,
						'unit'  => 'px',
						'group' => 'design',
					),
					'gap'       => array(
						'type'    => 'seg',
						'label'   => __( 'Space between', 'oc-blocks' ),
						'choices' => array(
							'normal' => __( 'Normal', 'oc-blocks' ),
							'small'  => __( 'Small', 'oc-blocks' ),
							'large'  => __( 'Airy', 'oc-blocks' ),
							'none'   => __( 'No space', 'oc-blocks' ),
						),
						'def'     => 'normal',
						'group'   => 'design',
					),
					'layout'    => array(
						'type'    => 'seg',
						'label'   => __( 'Laid as', 'oc-blocks' ),
						'choices' => array(
							'grid'   => __( 'Grid', 'oc-blocks' ),
							'slider' => __( 'Slider', 'oc-blocks' ),
						),
						'def'     => 'grid',
						'dev'     => 'd',
						'group'   => 'design',
					),
					'cols'      => array(
						'type'  => 'number',
						'label' => __( 'Per row', 'oc-blocks' ),
						'dev'   => 'd',
						'def'   => 5,
						'min'   => 1,
						'max'   => 10,
						'group' => 'design',
					),
					'mlayout'   => array(
						'type'    => 'seg',
						'label'   => __( 'Laid as', 'oc-blocks' ),
						'choices' => array(
							'grid'   => __( 'Grid', 'oc-blocks' ),
							'slider' => __( 'Slider', 'oc-blocks' ),
						),
						'def'     => 'grid',
						'dev'     => 'm',
						'group'   => 'design',
					),
					'mcols'     => array(
						'type'  => 'number',
						'label' => __( 'Per row', 'oc-blocks' ),
						'dev'   => 'm',
						'def'   => 3,
						'min'   => 1,
						'max'   => 6,
						'group' => 'design',
					),
					'mpeek'     => array(
						'type'  => 'toggle',
						'label' => __( 'Hint that there are more: a slice of the next tile shows', 'oc-blocks' ),
						'def'   => false,
						'when'  => array( 'mlayout' => array( 'slider' ) ),
						'dev'   => 'm',
						'group' => 'design',
					),
				),
			),

			'posts'      => array(
				'label'  => __( 'From the blog', 'oc-blocks' ),
				'blurb'  => __( 'The latest posts, or chosen ones.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="5" rx="1.5" opacity=".45"/><path d="M3 13h18M3 17h12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" opacity=".7"/></svg>',
				'fields' => array(
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'ptype'   => array(
						'type'    => 'seg',
						'label'   => __( 'What to show', 'oc-blocks' ),
						'choices' => self::post_types(),
						'def'     => 'post',
					),
					'mode'    => array(
						'type'    => 'seg',
						'label'   => __( 'Which posts', 'oc-blocks' ),
						'choices' => array(
							'latest' => __( 'Latest', 'oc-blocks' ),
							'manual' => __( 'The ones I choose', 'oc-blocks' ),
						),
						'def'     => 'latest',
					),
					'picks'   => array(
						'type'  => 'posts',
						'label' => __( 'The posts', 'oc-blocks' ),
						'when'  => array( 'mode' => array( 'manual' ) ),
					),
					'count'   => array(
						'type'  => 'number',
						'label' => __( 'How many', 'oc-blocks' ),
						'def'   => 3,
						'min'   => 1,
						'max'   => 9,
					),
					'style'   => array(
						'type'    => 'seg',
						'label'   => __( 'Card design', 'oc-blocks' ),
						'hint'    => __( "The theme's own: the cards and the grid its own page of these uses, exactly as they look there.", 'oc-blocks' ),
						'choices' => array(
							'theme' => __( "The theme's own (default)", 'oc-blocks' ),
							'ocb'   => __( 'OC Blocks cards', 'oc-blocks' ),
						),
						'def'     => 'ocb',
						'when'    => array( 'ptype' => Host::theme_card_types() ),
						'group'   => 'design',
					),
					'date'    => array(
						'type'  => 'toggle',
						'label' => __( 'Publish date', 'oc-blocks' ),
						'def'   => 1,
						'when'  => array( 'style' => array( 'ocb' ) ),
						'group' => 'design',
					),
					'excerpt' => array(
						'type'  => 'toggle',
						'label' => __( 'Short description', 'oc-blocks' ),
						'def'   => 1,
						'when'  => array( 'style' => array( 'ocb' ) ),
						'group' => 'design',
					),
					'layout'  => array(
						'type'    => 'seg',
						'label'   => __( 'Laid as', 'oc-blocks' ),
						'choices' => array(
							'grid'   => __( 'Grid', 'oc-blocks' ),
							'slider' => __( 'Slider', 'oc-blocks' ),
						),
						'def'     => 'grid',
						'dev'     => 'd',
						'group'   => 'design',
					),
					'corners' => array(
						'type'    => 'seg',
						'label'   => __( 'Picture corners', 'oc-blocks' ),
						'choices' => array(
							'soft'  => __( 'Softened', 'oc-blocks' ),
							'sharp' => __( 'Sharp', 'oc-blocks' ),
						),
						'def'     => 'soft',
						'when'    => array( 'style' => array( 'ocb' ) ),
						'group'   => 'design',
					),
					'mlay'    => array(
						'type'    => 'seg',
						'label'   => __( 'Mobile layout', 'oc-blocks' ),
						'choices' => array(
							'1'      => __( 'One per row', 'oc-blocks' ),
							'2'      => __( 'Two per row', 'oc-blocks' ),
							'slider' => __( 'Slider', 'oc-blocks' ),
						),
						'def'     => '1',
						'dev'     => 'm',
						'when'    => array( 'style' => array( 'ocb' ) ),
						'group'   => 'design',
					),
					'all'     => array(
						'type'  => 'toggle',
						'label' => __( '"To the blog" button', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
					'alltext' => array(
						'type'  => 'text',
						'label' => __( 'Its words', 'oc-blocks' ),
						'when'  => array( 'all' => array( '1' ) ),
						'group' => 'design',
					),
					'allurl'  => array(
						'type'  => 'url',
						'label' => __( 'It leads to (optional)', 'oc-blocks' ),
						'hint'  => __( 'Left empty: the blog page, or the archive of what is shown.', 'oc-blocks' ),
						'when'  => array( 'all' => array( '1' ) ),
						'group' => 'design',
					),
				),
			),
			'look'       => array(
				'label'  => __( 'Shop the Look', 'oc-blocks' ),
				'blurb'  => __( 'Rooms with tagged products — spots on the picture, cards beside it.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="2.5" y="4" width="19" height="16" rx="2" opacity=".35"/><circle cx="9" cy="10" r="2.2" fill="none" stroke="currentColor" stroke-width="1.6"/><circle cx="15.5" cy="14.5" r="2.2" fill="none" stroke="currentColor" stroke-width="1.6" opacity=".7"/></svg>',
				'fields' => array(
					'scenes' => array(
						'type'  => 'slides',
						'label' => __( 'The rooms', 'oc-blocks' ),
						'def'   => array(),
						'sub'   => array(
							'heading' => array(
								'type'  => 'text',
								'label' => __( 'Room name (optional)', 'oc-blocks' ),
							),
							'img'     => array(
								'type'  => 'image',
								'label' => __( 'Picture — desktop', 'oc-blocks' ),
							),
							'imgm'    => array(
								'type'  => 'image',
								'label' => __( 'Picture — mobile (optional)', 'oc-blocks' ),
							),
							'spots'   => array(
								'type'  => 'spots',
								'label' => __( 'The products on it', 'oc-blocks' ),
								'def'   => array(),
							),
						),
					),
					'size'   => array(
						'type'  => 'range',
						'label' => __( 'Picture size', 'oc-blocks' ),
						'hint'  => __( 'How much of its column the room picture takes. It is never cropped and never scaled up — smaller just leaves air around it.', 'oc-blocks' ),
						'def'   => 100,
						'min'   => 40,
						'max'   => 100,
						'step'  => 5,
						'unit'  => '%',
						'dev'   => 'd',
						'group' => 'design',
					),
					'msize'  => array(
						'type'  => 'range',
						'label' => __( 'Picture size', 'oc-blocks' ),
						'hint'  => __( 'How wide each room is in the phone strip. Under 100 the next room peeks in.', 'oc-blocks' ),
						'def'   => 88,
						'min'   => 50,
						'max'   => 100,
						'step'  => 2,
						'unit'  => '%',
						'dev'   => 'm',
						'group' => 'design',
					),
					'gap'    => array(
						'type'  => 'range',
						'label' => __( 'Space between the picture and the products', 'oc-blocks' ),
						'hint'  => __( 'The picture and the product card stand together in the middle of the block, this far apart.', 'oc-blocks' ),
						'def'   => 32,
						'min'   => 0,
						'max'   => 120,
						'step'  => 4,
						'unit'  => 'px',
						'dev'   => 'd',
						'group' => 'design',
					),
					'side'   => array(
						'type'    => 'seg',
						'label'   => __( 'The picture stands', 'oc-blocks' ),
						'choices' => array(
							'start' => __( 'On the right', 'oc-blocks' ),
							'end'   => __( 'On the left', 'oc-blocks' ),
						),
						'def'     => 'start',
						'group'   => 'design',
					),
				),
			),

			'scrolly'    => array(
				'label'  => __( 'Scrolling story', 'oc-blocks' ),
				'blurb'  => __( 'The picture stays; the words scroll past it, chapter by chapter.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="2.5" y="5" width="10" height="14" rx="1.5" opacity=".45"/><path d="M16 7h5.5M16 11h5.5M16 15h4M16 19h3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" opacity=".7"/></svg>',
				'fields' => array(
					'steps' => array(
						'type'  => 'slides',
						'label' => __( 'Chapters', 'oc-blocks' ),
						'sub'   => array(
							'img'     => array(
								'type'  => 'image',
								'label' => __( 'Picture', 'oc-blocks' ),
							),
							'vid'     => array(
								'type'  => 'video',
								'label' => __( 'Or a video', 'oc-blocks' ),
							),
							'heading' => array(
								'type'  => 'text',
								'label' => __( 'Heading', 'oc-blocks' ),
							),
							'text'    => array(
								'type'  => 'textarea',
								'label' => __( 'The words', 'oc-blocks' ),
							),
						),
					),
					'side'  => array(
						'type'    => 'seg',
						'label'   => __( 'The picture stands', 'oc-blocks' ),
						'choices' => array(
							'start' => __( 'Reading side', 'oc-blocks' ),
							'end'   => __( 'Far side', 'oc-blocks' ),
						),
						'def'     => 'start',
						'group'   => 'design',
					),
					'shape' => array(
						'type'    => 'seg',
						'label'   => __( 'Picture shape', 'oc-blocks' ),
						'hint'    => __( 'Natural: the shape of the first picture, nothing cut off.', 'oc-blocks' ),
						'choices' => array(
							'tall'    => __( 'Tall', 'oc-blocks' ),
							'square'  => __( 'Square', 'oc-blocks' ),
							'natural' => __( 'Natural', 'oc-blocks' ),
						),
						'def'     => 'tall',
						'group'   => 'design',
					),
				),
			),

			'media'      => array(
				'label'  => __( 'Picture & words', 'oc-blocks' ),
				'blurb'  => __( 'An editorial split: pictures on one side, a story on the other.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="2.5" y="4" width="9.5" height="16" rx="1.5" opacity=".45"/><path d="M15 7h6.5M15 11h6.5M15 15h4.5" stroke="currentColor" stroke-width="2" stroke-linecap="round" opacity=".7"/></svg>',
				'fields' => array(
					'preset'  => array(
						'type'    => 'seg',
						'label'   => __( 'Arrangement', 'oc-blocks' ),
						'choices' => array(
							'single'  => __( 'One picture or film', 'oc-blocks' ),
							'overlap' => __( 'Picture with a little film', 'oc-blocks' ),
							'duo'     => __( 'Two pictures, staggered', 'oc-blocks' ),
							'canvas'  => __( 'Wide picture, small guest', 'oc-blocks' ),
						),
						'def'     => 'overlap',
					),
					'eyebrow' => array(
						'type'  => 'text',
						'label' => __( 'Little line above', 'oc-blocks' ),
						'hint'  => __( 'A collection name, a chapter — small letters over the heading.', 'oc-blocks' ),
					),
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'text'    => array(
						'type'  => 'textarea',
						'label' => __( 'The story', 'oc-blocks' ),
					),
					'cta'     => array(
						'type'  => 'text',
						'label' => __( 'Button (optional)', 'oc-blocks' ),
					),
					'url'     => array(
						'type'  => 'url',
						'label' => __( 'The button leads to', 'oc-blocks' ),
					),
					'img1'    => array(
						'type'  => 'image',
						'label' => __( 'The main picture', 'oc-blocks' ),
					),
					'img2'    => array(
						'type'  => 'image',
						'label' => __( 'The second picture', 'oc-blocks' ),
						'when'  => array( 'preset' => array( 'duo', 'canvas' ) ),
					),
					'vid'     => array(
						'type'  => 'video',
						'label' => __( 'Video (plays on its own, silent)', 'oc-blocks' ),
						'hint'  => __( 'In "one picture or film" it stands in for the picture; in "picture with a little film" it rides on top of it.', 'oc-blocks' ),
						'when'  => array( 'preset' => array( 'overlap', 'single' ) ),
					),
					'side'    => array(
						'type'    => 'seg',
						'label'   => __( 'The pictures stand', 'oc-blocks' ),
						'choices' => array(
							'start' => __( 'On the right', 'oc-blocks' ),
							'end'   => __( 'On the left', 'oc-blocks' ),
						),
						'def'     => 'end',
						'group'   => 'design',
					),
					'corners' => array(
						'type'    => 'seg',
						'label'   => __( 'Picture corners', 'oc-blocks' ),
						'choices' => array(
							'soft'  => __( 'Softened', 'oc-blocks' ),
							'sharp' => __( 'Sharp', 'oc-blocks' ),
						),
						'def'     => 'soft',
						'group'   => 'design',
					),
				),
			),
			'story'      => array(
				'label'  => __( 'Stories', 'oc-blocks' ),
				'blurb'  => __( 'An OC Story gallery, placed by hand.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><circle cx="6" cy="12" r="3.4" opacity=".55"/><circle cx="14" cy="12" r="3.4" opacity=".4"/><circle cx="21" cy="12" r="2.4" opacity=".25"/></svg>',
				'fields' => array(
					'heading'   => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'placement' => self::story_gallery_field(),
					'size'      => array(
						'type'  => 'number',
						'label' => __( 'Circle size (px, 0 = as set)', 'oc-blocks' ),
						'def'   => 0,
						'min'   => 0,
						'max'   => 200,
						'group' => 'design',
					),
					'labels'    => array(
						'type'  => 'toggle',
						'label' => __( 'Names under the circles', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
					'max'       => array(
						'type'  => 'number',
						'label' => __( 'At most (0 = all)', 'oc-blocks' ),
						'def'   => 0,
						'min'   => 0,
						'max'   => 30,
						'group' => 'design',
					),
					'align'     => array(
						'type'    => 'seg',
						'label'   => __( 'Sits', 'oc-blocks' ),
						'choices' => array(
							'start'  => __( 'To the reading side', 'oc-blocks' ),
							'center' => __( 'Centred', 'oc-blocks' ),
						),
						'def'     => 'start',
						'group'   => 'design',
					),
				),
			),

			'reviews'    => array(
				'label'  => __( 'Reviews', 'oc-blocks' ),
				'blurb'  => __( 'What buyers said — slider, grid or wall.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><path d="M12 3l2.6 5.3 5.9.9-4.2 4.1 1 5.8L12 16.3 6.7 19l1-5.8L3.5 9.2l5.9-.9z" opacity=".55"/></svg>',
				'fields' => array(
					'heading'    => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'layout'     => array(
						'type'    => 'seg',
						'label'   => __( 'Laid as', 'oc-blocks' ),
						'choices' => array(
							'slider' => __( 'Slider', 'oc-blocks' ),
							'grid'   => __( 'Grid', 'oc-blocks' ),
							'wall'   => __( 'Photo wall', 'oc-blocks' ),
						),
						'def'     => 'slider',
					),
					'source'     => array(
						'type'    => 'seg',
						'label'   => __( 'Which reviews', 'oc-blocks' ),
						'choices' => array(
							'all'      => __( 'All', 'oc-blocks' ),
							'featured' => __( 'Featured', 'oc-blocks' ),
							'category' => __( 'From a category', 'oc-blocks' ),
						),
						'def'     => 'all',
					),
					'cat'        => array(
						'type'  => 'category',
						'label' => __( 'The category', 'oc-blocks' ),
						'when'  => array( 'source' => array( 'category' ) ),
					),
					'count'      => array(
						'type'  => 'number',
						'label' => __( 'How many', 'oc-blocks' ),
						'def'   => 8,
						'min'   => 2,
						'max'   => 24,
					),
					'cols'       => array(
						'type'  => 'number',
						'label' => __( 'Per row — desktop', 'oc-blocks' ),
						'def'   => 3,
						'min'   => 2,
						'max'   => 5,
						'group' => 'design',
					),
					'min_rating' => array(
						'type'  => 'number',
						'label' => __( 'Minimum stars', 'oc-blocks' ),
						'def'   => 4,
						'min'   => 1,
						'max'   => 5,
						'group' => 'design',
					),
					'media'      => array(
						'type'  => 'toggle',
						'label' => __( 'Only reviews with photos', 'oc-blocks' ),
						'def'   => 0,
						'group' => 'design',
					),
					'autoplay'   => array(
						'type'  => 'number',
						'label' => __( 'Slider moves every (seconds, 0 off)', 'oc-blocks' ),
						'def'   => 0,
						'min'   => 0,
						'max'   => 20,
						'group' => 'design',
					),
					'align'      => array(
						'type'    => 'seg',
						'label'   => __( 'Sits', 'oc-blocks' ),
						'choices' => array(
							'start'  => __( 'To the reading side', 'oc-blocks' ),
							'center' => __( 'Centred', 'oc-blocks' ),
						),
						'def'     => 'start',
						'group'   => 'design',
					),
				),
			),
			'faq'        => array(
				'label'  => __( 'Questions & answers', 'oc-blocks' ),
				'blurb'  => __( 'An accordion of common questions, marked up for Google.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><path d="M8.6 9a3.4 3.4 0 1 1 5.2 2.9c-1.1.7-1.8 1.3-1.8 2.6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" opacity=".75"/><circle cx="12" cy="18.4" r="1.3" opacity=".75"/></svg>',
				'fields' => array(
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'items'   => array(
						'type'  => 'slides',
						'label' => __( 'The questions', 'oc-blocks' ),
						'def'   => array(),
						'sub'   => array(
							'q' => array(
								'type'  => 'text',
								'label' => __( 'The question', 'oc-blocks' ),
							),
							'a' => array(
								'type'  => 'textarea',
								'label' => __( 'The answer', 'oc-blocks' ),
							),
						),
					),
					'open'    => array(
						'type'    => 'seg',
						'label'   => __( 'To begin with', 'oc-blocks' ),
						'choices' => array(
							'first' => __( 'First one open', 'oc-blocks' ),
							'none'  => __( 'All closed', 'oc-blocks' ),
						),
						'def'     => 'first',
						'group'   => 'design',
					),
					'schema'  => array(
						'type'  => 'toggle',
						'label' => __( 'FAQ markup for Google', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
				),
			),

			'tips'       => array(
				'label'  => __( 'Tips bar', 'oc-blocks' ),
				'blurb'  => __( 'One tip at a time, turning by itself — an icon, a title, a line and a link.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="2" y="6" width="20" height="12" rx="3" opacity=".3"/><circle cx="7" cy="12" r="2.4" opacity=".8"/><path d="M11.5 10.5h7M11.5 13.5h4.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" opacity=".75"/></svg>',
				'fields' => self::tips_fields(),
			),

			'tiles'      => array(
				'label'  => __( 'Picture tiles', 'oc-blocks' ),
				'blurb'  => __( 'Pictures that lead somewhere — a grid, a bento, an accordion — each with words and a button.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="2.5" y="3" width="11" height="18" rx="2" opacity=".55"/><rect x="15" y="3" width="6.5" height="8.2" rx="2" opacity=".35"/><rect x="15" y="12.8" width="6.5" height="8.2" rx="2" opacity=".35"/></svg>',
				'fields' => self::tiles_fields(),
			),

			'logos'      => array(
				'label'  => __( 'As featured in', 'oc-blocks' ),
				'blurb'  => __( 'A quiet row of press and partner logos.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="2" y="9" width="5.5" height="6" rx="1" opacity=".7"/><rect x="9.2" y="9" width="5.6" height="6" rx="1" opacity=".45"/><rect x="16.5" y="9" width="5.5" height="6" rx="1" opacity=".25"/></svg>',
				'fields' => array(
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'items'   => array(
						'type'  => 'slides',
						'label' => __( 'The logos', 'oc-blocks' ),
						'def'   => array(),
						'sub'   => array(
							'img' => array(
								'type'  => 'image',
								'label' => __( 'Logo', 'oc-blocks' ),
								'def'   => 0,
							),
							'url' => array(
								'type'  => 'url',
								'label' => __( 'Link (optional)', 'oc-blocks' ),
							),
						),
					),
					'size'    => array(
						'type'  => 'number',
						'label' => __( 'Logo height (px)', 'oc-blocks' ),
						'def'   => 44,
						'min'   => 20,
						'max'   => 120,
						'group' => 'design',
					),
					'gray'    => array(
						'type'  => 'toggle',
						'label' => __( 'Grey until hovered', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
					'move'    => array(
						'type'    => 'seg',
						'label'   => __( 'The row', 'oc-blocks' ),
						'choices' => array(
							'still'   => __( 'Stands still', 'oc-blocks' ),
							'marquee' => __( 'Drifts along', 'oc-blocks' ),
						),
						'def'     => 'still',
						'group'   => 'design',
					),
					'speed'   => array(
						'type'  => 'number',
						'label' => __( 'Speed (seconds per round)', 'oc-blocks' ),
						'def'   => 30,
						'min'   => 6,
						'max'   => 90,
						'when'  => array( 'move' => array( 'marquee' ) ),
						'group' => 'design',
					),
				),
			),

			'news'       => array(
				'label'  => __( 'Newsletter', 'oc-blocks' ),
				'blurb'  => __( 'An email signup. Addresses collect under Tools.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><rect x="3" y="6" width="18" height="13" rx="2" fill="none" stroke="currentColor" stroke-width="2" opacity=".6"/><path d="M4.5 8.5l7.5 5.5 7.5-5.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" opacity=".8"/></svg>',
				'fields' => array(
					'heading'      => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'text'         => array(
						'type'  => 'textarea',
						'label' => __( 'A few words above the field', 'oc-blocks' ),
					),
					'placeholder'  => array(
						'type'  => 'text',
						'label' => __( 'Inside the email field', 'oc-blocks' ),
						'hint'  => __( 'Empty shows "Your email".', 'oc-blocks' ),
					),
					'button'       => array(
						'type'  => 'text',
						'label' => __( 'On the button', 'oc-blocks' ),
						'hint'  => __( 'Empty shows "Sign up".', 'oc-blocks' ),
					),
					'note'         => array(
						'type'  => 'text',
						'label' => __( 'Small print underneath', 'oc-blocks' ),
					),
					'consent'      => array(
						'type'  => 'toggle',
						'label' => __( 'Required consent checkbox', 'oc-blocks' ),
						'hint'  => __( 'Signing up needs the box ticked, and the webhook is told it was.', 'oc-blocks' ),
						'def'   => 0,
					),
					'consent_text' => array(
						'type'  => 'text',
						'label' => __( 'The consent wording', 'oc-blocks' ),
						'hint'  => __( 'Empty shows "I agree to receive updates and offers by email, under the privacy policy." — the policy words link to the privacy page.', 'oc-blocks' ),
						'when'  => array( 'consent' => array( '1' ) ),
					),
				),
			),

			'countdown'  => array(
				'label'  => __( 'Countdown', 'oc-blocks' ),
				'blurb'  => __( 'Days, hours and minutes until a sale ends.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><circle cx="12" cy="13" r="8" fill="none" stroke="currentColor" stroke-width="2" opacity=".6"/><path d="M12 9.5v3.8l2.8 1.8M9.5 2.8h5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" opacity=".8"/></svg>',
				'fields' => array(
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'until'   => array(
						'type'  => 'text',
						'label' => __( 'Counting down to', 'oc-blocks' ),
						'hint'  => __( 'Date and time, like: 2026-09-30 23:59', 'oc-blocks' ),
					),
					'done'    => array(
						'type'  => 'text',
						'label' => __( 'When it reaches zero', 'oc-blocks' ),
						'hint'  => __( 'Shown instead of the numbers. Empty hides the whole section.', 'oc-blocks' ),
					),
					'size'    => array(
						'type'    => 'seg',
						'label'   => __( 'Number size', 'oc-blocks' ),
						'choices' => array(
							's' => __( 'Small', 'oc-blocks' ),
							'm' => __( 'Normal', 'oc-blocks' ),
							'l' => __( 'Large', 'oc-blocks' ),
						),
						'def'     => 'm',
						'group'   => 'design',
					),
				),
			),

			'branches'   => array(
				'label'  => __( 'Branches', 'oc-blocks' ),
				'blurb'  => __( 'The branches themselves, pulled from the Branches screen.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><path d="M12 21s-7-6.1-7-11a7 7 0 1 1 14 0c0 4.9-7 11-7 11z" fill="none" stroke="currentColor" stroke-width="2" opacity=".65"/><circle cx="12" cy="10" r="2.6" opacity=".7"/></svg>',
				'fields' => array(
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'source'  => array(
						'type'    => 'seg',
						'label'   => __( 'Which branches', 'oc-blocks' ),
						'choices' => array(
							'all'    => __( 'All of them', 'oc-blocks' ),
							'region' => __( 'One region', 'oc-blocks' ),
						),
						'def'     => 'all',
					),
					'region'  => self::branch_region_field(),
					'search'  => array(
						'type'  => 'toggle',
						'label' => __( 'Search box', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
					'icon'    => array(
						'type'    => 'seg',
						'label'   => __( 'Little icon by the name', 'oc-blocks' ),
						'choices' => array(
							'pin'   => __( 'Map pin', 'oc-blocks' ),
							'shop'  => __( 'Shopfront', 'oc-blocks' ),
							'tree'  => __( 'Tree', 'oc-blocks' ),
							'phone' => __( 'Handset', 'oc-blocks' ),
							'none'  => __( 'None', 'oc-blocks' ),
						),
						'def'     => 'pin',
						'group'   => 'design',
					),
					'map'     => array(
						'type'  => 'toggle',
						'label' => __( 'Show a map', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
					'strip'   => array(
						'type'  => 'toggle',
						'label' => __( 'Branch photos underneath', 'oc-blocks' ),
						'def'   => 1,
						'group' => 'design',
					),
				),
			),

			'contact'    => array(
				'label'  => __( 'Contact form', 'oc-blocks' ),
				'blurb'  => __( 'Name, phone, a message — straight into the Leads screen.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><path d="M21 3L10.5 13.5M21 3l-6.5 18-4-7.5L3 9.5 21 3z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" opacity=".75"/></svg>',
				'fields' => array(
					'heading'      => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'text'         => array(
						'type'  => 'textarea',
						'label' => __( 'Intro text', 'oc-blocks' ),
					),
					'fheading'     => array(
						'type'  => 'text',
						'label' => __( 'Heading above the form', 'oc-blocks' ),
						'hint'  => __( 'Shown only when filled — right over the fields, in every layout.', 'oc-blocks' ),
					),
					'ftext'        => array(
						'type'  => 'textarea',
						'label' => __( 'A few words above the form', 'oc-blocks' ),
					),
					'layout'       => array(
						'type'    => 'seg',
						'label'   => __( 'Layout', 'oc-blocks' ),
						'choices' => array(
							'stack' => __( 'Words above the form', 'oc-blocks' ),
							'image' => __( 'Form + picture', 'oc-blocks' ),
							'info'  => __( 'Form + contact details', 'oc-blocks' ),
						),
						'def'     => 'stack',
						'hint'    => __( 'Two-column layouts put the form first in the reading direction — picture or details sit on the far side.', 'oc-blocks' ),
					),
					'img'          => array(
						'type'  => 'image',
						'label' => __( 'The picture', 'oc-blocks' ),
						'when'  => array( 'layout' => array( 'image' ) ),
					),
					'address'      => array(
						'type'  => 'text',
						'label' => __( 'Full address', 'oc-blocks' ),
						'when'  => array( 'layout' => array( 'info' ) ),
					),
					'hours'        => array(
						'type'  => 'textarea',
						'label' => __( 'Opening hours', 'oc-blocks' ),
						'hint'  => __( 'One line per day or range.', 'oc-blocks' ),
						'when'  => array( 'layout' => array( 'info' ) ),
					),
					'tel'          => array(
						'type'  => 'text',
						'label' => __( 'Phone', 'oc-blocks' ),
						'half'  => true,
						'when'  => array( 'layout' => array( 'info' ) ),
					),
					'tel2'         => array(
						'type'  => 'text',
						'label' => __( 'Another phone', 'oc-blocks' ),
						'half'  => true,
						'when'  => array( 'layout' => array( 'info' ) ),
					),
					'mail'         => array(
						'type'  => 'text',
						'label' => __( 'Email address', 'oc-blocks' ),
						'when'  => array( 'layout' => array( 'info' ) ),
					),
					'fields'       => array(
						'type'  => 'slides',
						'label' => __( 'The form fields', 'oc-blocks' ),
						'hint'  => __( 'Order them with the arrows. A half-width field shares its row with the next half-width one.', 'oc-blocks' ),
						'row'   => __( 'Field', 'oc-blocks' ),
						'add'   => __( 'Add a field', 'oc-blocks' ),
						'def'   => array(
							array(
								'kind' => 'name',
								'req'  => 1,
								'w'    => 'half',
							),
							array(
								'kind' => 'phone',
								'req'  => 1,
								'w'    => 'half',
							),
							array(
								'kind' => 'email',
								'req'  => 1,
								'w'    => 'full',
							),
							array(
								'kind' => 'msg',
								'req'  => 0,
								'w'    => 'full',
							),
						),
						'sub'   => array(
							'kind'  => array(
								'type'    => 'select',
								'label'   => __( 'Kind', 'oc-blocks' ),
								'choices' => self::field_kinds(),
								'def'     => 'text',
							),
							'label' => array(
								'type'  => 'text',
								'label' => __( 'Label', 'oc-blocks' ),
								'hint'  => __( 'Empty shows the kind\'s own wording.', 'oc-blocks' ),
							),
							'opts'  => array(
								'type'  => 'textarea',
								'label' => __( 'The choices', 'oc-blocks' ),
								'hint'  => __( 'One per line.', 'oc-blocks' ),
								'when'  => array( 'kind' => array( 'select' ) ),
							),
							'w'     => array(
								'type'    => 'seg',
								'label'   => __( 'Width', 'oc-blocks' ),
								'choices' => array(
									'full' => __( 'Full row', 'oc-blocks' ),
									'half' => __( 'Half a row', 'oc-blocks' ),
								),
								'def'     => 'full',
							),
							'req'   => array(
								'type'  => 'toggle',
								'label' => __( 'Required', 'oc-blocks' ),
								'def'   => 1,
								'hint'  => __( 'Name, phone and email are always required.', 'oc-blocks' ),
								'when'  => array( 'kind' => array( 'msg', 'text', 'long', 'number', 'date', 'select' ) ),
							),
						),
					),
					'to'           => array(
						'type'  => 'text',
						'label' => __( 'Send the enquiry to', 'oc-blocks' ),
						'hint'  => __( 'Email addresses, separated by commas. Empty sends to the site admin. Every enquiry is also kept on the Leads screen.', 'oc-blocks' ),
					),
					'button'       => array(
						'type'  => 'text',
						'label' => __( 'On the button', 'oc-blocks' ),
						'hint'  => __( 'Empty shows "Send".', 'oc-blocks' ),
					),
					'thanks'       => array(
						'type'  => 'text',
						'label' => __( 'After it is sent', 'oc-blocks' ),
						'hint'  => __( 'Empty shows "Thank you — we will be in touch shortly."', 'oc-blocks' ),
					),
					'consent'      => array(
						'type'  => 'toggle',
						'label' => __( 'Required consent checkbox', 'oc-blocks' ),
						'def'   => 1,
					),
					'consent_text' => array(
						'type'  => 'text',
						'label' => __( 'The consent wording', 'oc-blocks' ),
						'hint'  => __( 'Empty shows "I have read and accept the privacy policy." — the policy words link to the privacy page.', 'oc-blocks' ),
						'when'  => array( 'consent' => array( '1' ) ),
					),
				),
			),
			'code'       => array(
				'label'  => __( 'Code / shortcode', 'oc-blocks' ),
				'blurb'  => __( 'A form or a widget from another system — HTML, a shortcode, an embed.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><path d="M8.5 7L3.5 12l5 5M15.5 7l5 5-5 5M13.5 4.5l-3 15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" opacity=".75"/></svg>',
				'fields' => array(
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'code'    => array(
						'type'  => 'code',
						'label' => __( 'The code', 'oc-blocks' ),
						'hint'  => __( 'HTML, a shortcode ([form id="3"]) or an embed from another service. Scripts run only when saved by an administrator; anyone else\'s code keeps its text and loses the scripts.', 'oc-blocks' ),
					),
					'align'   => array(
						'type'    => 'seg',
						'label'   => __( 'Aligned', 'oc-blocks' ),
						'choices' => array(
							'start'  => __( 'To the side', 'oc-blocks' ),
							'center' => __( 'Centred', 'oc-blocks' ),
						),
						'def'     => 'center',
						'group'   => 'design',
					),
				),
			),
			'icons'      => array(
				'label'  => __( 'Icon columns', 'oc-blocks' ),
				'blurb'  => __( 'Little promises in a row — shipping, returns, service.', 'oc-blocks' ),
				'icon'   => '<svg viewBox="0 0 24 24"><circle cx="5" cy="7" r="2.4" opacity=".7"/><circle cx="12" cy="7" r="2.4" opacity=".5"/><circle cx="19" cy="7" r="2.4" opacity=".3"/><path d="M3 13h4M10 13h4M17 13h4M3.5 17h3M10.5 17h3M17.5 17h3" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" opacity=".5"/></svg>',
				'fields' => array(
					'heading' => array(
						'type'  => 'text',
						'label' => __( 'Heading', 'oc-blocks' ),
					),
					'items'   => array(
						'type'  => 'slides',
						'label' => __( 'The columns', 'oc-blocks' ),
						'def'   => array(),
						'sub'   => array(
							'icon'    => array(
								'type'    => 'select',
								'label'   => __( 'The icon', 'oc-blocks' ),
								'choices' => self::icon_choices(),
								'def'     => 'truck',
							),
							'img'     => array(
								'type'  => 'image',
								'label' => __( 'Or a drawing of your own', 'oc-blocks' ),
								'hint'  => __( 'A small square picture. It stands in place of the icon above.', 'oc-blocks' ),
								'def'   => 0,
							),
							'heading' => array(
								'type'  => 'text',
								'label' => __( 'Little heading', 'oc-blocks' ),
							),
							'text'    => array(
								'type'  => 'textarea',
								'label' => __( 'A line or two', 'oc-blocks' ),
							),
						),
					),
					'size'    => array(
						'type'    => 'seg',
						'label'   => __( 'Icon size', 'oc-blocks' ),
						'choices' => array(
							's' => __( 'Small', 'oc-blocks' ),
							'm' => __( 'Normal', 'oc-blocks' ),
							'l' => __( 'Large', 'oc-blocks' ),
						),
						'def'     => 'm',
						'group'   => 'design',
					),
					'bg'      => array(
						'type'  => 'toggle',
						'label' => __( 'Round background behind the icon', 'oc-blocks' ),
						'def'   => 0,
						'group' => 'design',
					),
					'bgc'     => array(
						'type'  => 'color',
						'label' => __( 'Circle colour', 'oc-blocks' ),
						'hint'  => __( 'Empty takes a soft tone from the theme.', 'oc-blocks' ),
						'when'  => array( 'bg' => array( '1' ) ),
						'group' => 'design',
					),
					'ic'      => array(
						'type'  => 'color',
						'label' => __( 'Icon colour', 'oc-blocks' ),
						'group' => 'design',
					),
					'mlay'    => array(
						'type'    => 'seg',
						'label'   => __( 'Mobile layout', 'oc-blocks' ),
						'choices' => array(
							'1'      => __( 'One per row', 'oc-blocks' ),
							'2'      => __( 'Two per row', 'oc-blocks' ),
							'slider' => __( 'One at a time, rotating', 'oc-blocks' ),
						),
						'def'     => '1',
						'dev'     => 'm',
						'group'   => 'design',
					),
				),
			),
		);

		// Every section with a heading of its own says what that heading is
		// to a search engine — H2 unless chosen otherwise, H1 for the page
		// whose template prints no title (the full-width one), so the page
		// still has its one main heading. The banner has its own choice,
		// without H1.
		foreach ( $types as $key => $type ) {
			if ( ! isset( $type['fields']['heading'] ) || isset( $type['fields']['hl'] ) ) {
				continue;
			}

			$fields = array();

			foreach ( $type['fields'] as $name => $field ) {
				$fields[ $name ] = $field;

				if ( 'heading' === $name ) {
					$fields['hl'] = self::heading_level_field();
				}
			}

			$types[ $key ]['fields'] = $fields;
		}

		/**
		 * Section types a page may hold.
		 *
		 * @param array<string,array<string,mixed>> $types Types.
		 */
		return (array) apply_filters( 'oc_blocks_types', $types );
	}

	/**
	 * The heading level a section's heading is printed at.
	 *
	 * @return array<string,mixed>
	 */
	private static function heading_level_field(): array {
		return array(
			'type'    => 'seg',
			'label'   => __( 'Heading level', 'oc-blocks' ),
			'hint'    => __( 'For search engines. A page has one H1 — its main heading; the sections under it are H2, and what sits inside them H3.', 'oc-blocks' ),
			'choices' => array(
				'h1' => 'H1',
				'h2' => 'H2',
				'h3' => 'H3',
			),
			'def'     => 'h2',
		);
	}

	/**
	 * The tag a section's heading is printed with: one of its choices, or
	 * the default when the section was saved before it had any.
	 *
	 * @param array<string,mixed> $s       Section.
	 * @param string[]            $allowed Tags allowed here.
	 * @param string              $def     Default.
	 */
	public static function heading_tag( array $s, array $allowed = array( 'h1', 'h2', 'h3' ), string $def = 'h2' ): string {
		$tag = strtolower( (string) ( $s['hl'] ?? '' ) );

		return in_array( $tag, $allowed, true ) ? $tag : $def;
	}

	/**
	 * What a posts section can show: blog posts, and any other public
	 * kind of post the site has written (a theme's recipes, say).
	 *
	 * @return array<string,string>
	 */
	public static function post_types(): array {
		$out = array( 'post' => __( 'Blog posts', 'oc-blocks' ) );

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( in_array( $type->name, array( 'post', 'page', 'attachment', 'product' ), true ) ) {
				continue;
			}

			$count = wp_count_posts( $type->name );

			if ( isset( $count->publish ) && (int) $count->publish > 0 ) {
				$out[ $type->name ] = (string) $type->labels->name;
			}
		}

		return $out;
	}

	/**
	 * The picture tiles' fields: the tiles themselves, how they are laid
	 * out, how their words sit on them, and what the phone does differently.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function tiles_fields(): array {
		$over = array( 'cc', 'bs', 'bc', 'ts' );

		return array(
			'heading' => array(
				'type'  => 'text',
				'label' => __( 'Heading', 'oc-blocks' ),
			),
			'items'   => array(
				'type'  => 'slides',
				'label' => __( 'The tiles', 'oc-blocks' ),
				'row'   => __( 'Tile', 'oc-blocks' ),
				'add'   => __( 'Add a tile', 'oc-blocks' ),
				'def'   => array(),
				'sub'   => array(
					'img'    => array(
						'type'  => 'image',
						'label' => __( 'Picture', 'oc-blocks' ),
						'def'   => 0,
						'half'  => true,
					),
					'imgm'   => array(
						'type'  => 'image',
						'label' => __( 'Picture — mobile (optional)', 'oc-blocks' ),
						'def'   => 0,
						'half'  => true,
					),
					'kicker' => array(
						'type'  => 'text',
						'label' => __( 'Small line above the title (optional)', 'oc-blocks' ),
					),
					'title'  => array(
						'type'  => 'text',
						'label' => __( 'Title', 'oc-blocks' ),
					),
					'text'   => array(
						'type'  => 'textarea',
						'label' => __( 'Description (optional)', 'oc-blocks' ),
					),
					'cta'    => array(
						'type'  => 'text',
						'label' => __( 'Button words (optional)', 'oc-blocks' ),
						'half'  => true,
					),
					'url'    => array(
						'type'  => 'url',
						'label' => __( 'Link', 'oc-blocks' ),
						'half'  => true,
					),
				),
			),
			'grid'    => array(
				'type'    => 'seg',
				'label'   => __( 'Layout', 'oc-blocks' ),
				'choices' => array(
					'regular' => __( 'Regular grid', 'oc-blocks' ),
					'special' => __( 'Special layout', 'oc-blocks' ),
				),
				'def'     => 'regular',
				'group'   => 'design',
			),
			'cols'    => array(
				'type'    => 'seg',
				'label'   => __( 'Pictures in a row', 'oc-blocks' ),
				'choices' => array(
					'1' => '1',
					'2' => '2',
					'3' => '3',
					'4' => '4',
					'5' => '5',
					'6' => '6',
				),
				'def'     => '3',
				'when'    => array( 'grid' => array( 'regular' ) ),
				'group'   => 'design',
			),
			'ratio'   => array(
				'type'    => 'seg',
				'label'   => __( 'Picture shape', 'oc-blocks' ),
				'choices' => array(
					'sq' => __( 'Square', 'oc-blocks' ),
					'pt' => __( 'Portrait', 'oc-blocks' ),
					'tl' => __( 'Tall', 'oc-blocks' ),
					'ls' => __( 'Landscape', 'oc-blocks' ),
					'wd' => __( 'Wide', 'oc-blocks' ),
				),
				'def'     => 'pt',
				'when'    => array( 'grid' => array( 'regular' ) ),
				'group'   => 'design',
			),
			'preset'  => array(
				'type'    => 'select',
				'label'   => __( 'Which layout', 'oc-blocks' ),
				'choices' => array(
					'bento'     => __( 'Bento — one large, the rest around it', 'oc-blocks' ),
					'split'     => __( 'Zigzag — a large one beside two, sides taking turns', 'oc-blocks' ),
					'mosaic'    => __( 'Mosaic — wide and narrow in turns', 'oc-blocks' ),
					'stagger'   => __( 'Staggered — columns that drift as the page scrolls', 'oc-blocks' ),
					'accordion' => __( 'Accordion — the tile under the pointer opens wide', 'oc-blocks' ),
					'ribbon'    => __( 'Ribbon — tall tiles in a row that slides', 'oc-blocks' ),
				),
				'def'     => 'bento',
				'when'    => array( 'grid' => array( 'special' ) ),
				'group'   => 'design',
			),
			'pos'     => array(
				'type'    => 'select',
				'label'   => __( 'Where the words stand', 'oc-blocks' ),
				'choices' => array(
					'cc' => __( 'On the picture — centre', 'oc-blocks' ),
					'bs' => __( 'On the picture — bottom, reading side', 'oc-blocks' ),
					'bc' => __( 'On the picture — bottom centre', 'oc-blocks' ),
					'ts' => __( 'On the picture — top, reading side', 'oc-blocks' ),
					'us' => __( 'Under the picture — reading side', 'oc-blocks' ),
					'uc' => __( 'Under the picture — centred', 'oc-blocks' ),
				),
				'def'     => 'bs',
				'group'   => 'design',
			),
			'tstyle'  => array(
				'type'    => 'seg',
				'label'   => __( 'Words on the picture', 'oc-blocks' ),
				'choices' => array(
					'plain' => __( 'Plain', 'oc-blocks' ),
					'chip'  => __( 'On a background', 'oc-blocks' ),
					'glass' => __( 'Frosted glass', 'oc-blocks' ),
					'fade'  => __( 'Fade behind', 'oc-blocks' ),
					'shade' => __( 'Whole picture dimmed', 'oc-blocks' ),
				),
				'def'     => 'fade',
				'hint'    => __( 'Fade behind: the picture darkens from the words\' edge and stays clear above them.', 'oc-blocks' ),
				'when'    => array( 'pos' => $over ),
				'group'   => 'design',
			),
			'tsize'   => array(
				'type'    => 'seg',
				'label'   => __( 'Title size', 'oc-blocks' ),
				'choices' => array(
					's' => __( 'Small', 'oc-blocks' ),
					'm' => __( 'Normal', 'oc-blocks' ),
					'l' => __( 'Large', 'oc-blocks' ),
				),
				'def'     => 'm',
				'group'   => 'design',
			),
			'tink'    => array(
				'type'  => 'color',
				'label' => __( 'Words colour', 'oc-blocks' ),
				'half'  => true,
				'group' => 'design',
			),
			'tpanel'  => array(
				'type'  => 'color',
				'label' => __( 'Background / fade colour', 'oc-blocks' ),
				'half'  => true,
				'when'  => array( 'pos' => $over ),
				'group' => 'design',
			),
			'btn'     => array(
				'type'    => 'select',
				'label'   => __( 'Button', 'oc-blocks' ),
				'choices' => array(
					'theme' => __( 'Theme button (as in the theme settings)', 'oc-blocks' ),
					'line'  => __( 'Words — a line draws under them on hover', 'oc-blocks' ),
					'arrow' => __( 'Round arrow — opens into the words on hover', 'oc-blocks' ),
					'ghost' => __( 'Outline — fills on hover', 'oc-blocks' ),
					'none'  => __( 'No button — the whole tile is the link', 'oc-blocks' ),
				),
				'def'     => 'theme',
				'group'   => 'design',
			),
			'hover'   => array(
				'type'    => 'select',
				'label'   => __( 'On hover (all the tiles)', 'oc-blocks' ),
				'choices' => array(
					'none'   => __( 'Nothing', 'oc-blocks' ),
					'zoom'   => __( 'Slow zoom', 'oc-blocks' ),
					'lift'   => __( 'Lift with a shadow', 'oc-blocks' ),
					'tilt'   => __( '3D tilt that follows the pointer, with a glint', 'oc-blocks' ),
					'focus'  => __( 'Spotlight — the others step back', 'oc-blocks' ),
					'mono'   => __( 'Black and white until hovered', 'oc-blocks' ),
					'reveal' => __( 'Title only — the rest rises on hover', 'oc-blocks' ),
				),
				'def'     => 'zoom',
				'group'   => 'design',
			),
			'gap'     => array(
				'type'    => 'seg',
				'label'   => __( 'Space between', 'oc-blocks' ),
				'choices' => self::spaces(),
				'def'     => 'm',
				'group'   => 'design',
			),
			'corners' => array(
				'type'    => 'seg',
				'label'   => __( 'Corners', 'oc-blocks' ),
				'choices' => array(
					'sharp' => __( 'Sharp', 'oc-blocks' ),
					'soft'  => __( 'Soft', 'oc-blocks' ),
					'round' => __( 'Round', 'oc-blocks' ),
				),
				'def'     => 'soft',
				'group'   => 'design',
			),
			// What the phone does differently.
			'mlay'    => array(
				'type'    => 'seg',
				'label'   => __( 'On a phone', 'oc-blocks' ),
				'choices' => array(
					'auto'   => __( 'Automatic', 'oc-blocks' ),
					'grid'   => __( 'Grid', 'oc-blocks' ),
					'slider' => __( 'Swipe slider', 'oc-blocks' ),
				),
				'def'     => 'auto',
				'hint'    => __( 'Automatic: a regular grid stays a grid; a special layout takes the phone shape that suits it.', 'oc-blocks' ),
				'dev'     => 'm',
				'group'   => 'design',
			),
			'mcols'   => array(
				'type'    => 'seg',
				'label'   => __( 'Pictures in a row', 'oc-blocks' ),
				'choices' => array(
					'1' => '1',
					'2' => '2',
				),
				'def'     => '1',
				'when'    => array( 'mlay' => array( 'auto', 'grid' ) ),
				'dev'     => 'm',
				'group'   => 'design',
			),
			'mpos'    => array(
				'type'    => 'seg',
				'label'   => __( 'Where the words stand', 'oc-blocks' ),
				'choices' => array(
					'same'  => __( 'As on desktop', 'oc-blocks' ),
					'over'  => __( 'On the picture, at the bottom', 'oc-blocks' ),
					'under' => __( 'Under the picture', 'oc-blocks' ),
				),
				'def'     => 'same',
				'dev'     => 'm',
				'group'   => 'design',
			),
			'mtext'   => array(
				'type'  => 'toggle',
				'label' => __( 'Show the description on a phone', 'oc-blocks' ),
				'def'   => 1,
				'dev'   => 'm',
				'group' => 'design',
			),
		);
	}

	/**
	 * The tips bar's fields. The switch that also shows the bar atop every
	 * category is offered only where Deliz draws the shop: no other theme
	 * has the place for it.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function tips_fields(): array {
		$fields = array(
			'tag'   => array(
				'type'  => 'text',
				'label' => __( 'Small tag in the corner (optional)', 'oc-blocks' ),
			),
			'items' => array(
				'type'  => 'slides',
				'label' => __( 'The tips', 'oc-blocks' ),
				'row'   => __( 'Tip', 'oc-blocks' ),
				'add'   => __( 'Add a tip', 'oc-blocks' ),
				'max'   => 24,
				'def'   => array(),
				'sub'   => array(
					'icon'  => array(
						'type'  => 'text',
						'label' => __( 'Icon (one emoji)', 'oc-blocks' ),
						'half'  => true,
					),
					'title' => array(
						'type'  => 'text',
						'label' => __( 'Title', 'oc-blocks' ),
						'half'  => true,
					),
					'text'  => array(
						'type'  => 'textarea',
						'label' => __( 'Text', 'oc-blocks' ),
					),
					'cta'   => array(
						'type'  => 'text',
						'label' => __( 'Link words (optional)', 'oc-blocks' ),
						'half'  => true,
					),
					'url'   => array(
						'type'  => 'url',
						'label' => __( 'Link', 'oc-blocks' ),
						'half'  => true,
					),
					'days'  => array(
						'type'  => 'days',
						'label' => __( 'Days (optional)', 'oc-blocks' ),
						'hint'  => __( 'None chosen: every day. On a chosen day this tip comes first.', 'oc-blocks' ),
						'def'   => array(),
					),
					'from'  => array(
						'type'  => 'date',
						'label' => __( 'Shown from (optional)', 'oc-blocks' ),
						'half'  => true,
					),
					'to'    => array(
						'type'  => 'date',
						'label' => __( 'Shown until (optional)', 'oc-blocks' ),
						'half'  => true,
					),
				),
			),
			'every' => array(
				'type'    => 'seg',
				'label'   => __( 'Turns every', 'oc-blocks' ),
				'choices' => array(
					'5'  => __( '5 seconds', 'oc-blocks' ),
					'7'  => __( '7 seconds', 'oc-blocks' ),
					'10' => __( '10 seconds', 'oc-blocks' ),
				),
				'def'     => '7',
				'group'   => 'design',
			),
			'start' => array(
				'type'    => 'seg',
				'label'   => __( 'On the next page', 'oc-blocks' ),
				'choices' => array(
					'next'  => __( 'Carry on from the next tip', 'oc-blocks' ),
					'first' => __( 'Always from the first', 'oc-blocks' ),
				),
				'def'     => 'next',
				'group'   => 'design',
			),
			'tbg'   => array(
				'type'  => 'color',
				'label' => __( 'Card background', 'oc-blocks' ),
				'half'  => true,
				'group' => 'design',
			),
			'tline' => array(
				'type'  => 'color',
				'label' => __( 'Card border', 'oc-blocks' ),
				'half'  => true,
				'group' => 'design',
			),
			'tacc'  => array(
				'type'  => 'color',
				'label' => __( 'Title and link', 'oc-blocks' ),
				'half'  => true,
				'group' => 'design',
			),
			'tink'  => array(
				'type'  => 'color',
				'label' => __( 'Text', 'oc-blocks' ),
				'half'  => true,
				'group' => 'design',
			),
		);

		if ( Host::is_deliz() ) {
			$fields['global'] = array(
				'type'  => 'toggle',
				'label' => __( 'Also show atop every category page', 'oc-blocks' ),
				'hint'  => __( 'One tips bar is shown site-wide: switching this on here replaces any other.', 'oc-blocks' ),
				'def'   => 0,
				'group' => 'design',
			);
		}

		return $fields;
	}

	/**
	 * Bring a stored or posted structure back to something the renderer can
	 * trust: known types, known values, and nothing else — plus a uid on
	 * every section and repeater row, kept when it arrives, minted when not.
	 *
	 * @param array<int|string,mixed> $raw Sections.
	 * @return array<int,array<string,mixed>>
	 */
	public static function clean( array $raw ): array {
		$types = self::types();
		$shell = self::shell();
		$out   = array();
		$seen  = array();

		foreach ( $raw as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}

			$type = isset( $section['type'] ) ? (string) $section['type'] : '';

			if ( ! isset( $types[ $type ] ) ) {
				continue;
			}

			$clean = array(
				'type'    => $type,
				self::UID => self::uid_for( $section, $seen ),
			);

			foreach ( $shell as $key => $field ) {
				$clean[ $key ] = self::clean_field( $field, $section[ $key ] ?? ( $field['def'] ?? '' ) );
			}

			foreach ( (array) $types[ $type ]['fields'] as $key => $field ) {
				$clean[ $key ] = self::clean_field( $field, $section[ $key ] ?? ( $field['def'] ?? '' ) );
			}

			$out[] = $clean;

			if ( count( $out ) >= 40 ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * One field, cleaned by its declared kind.
	 *
	 * @param array<string,mixed> $field Field declaration.
	 * @param mixed               $value Raw value.
	 * @return mixed
	 */
	private static function clean_field( array $field, $value ) {
		switch ( (string) $field['type'] ) {
			case 'image':
				return absint( is_scalar( $value ) ? $value : 0 );

			case 'video':
			case 'url':
				return esc_url_raw( trim( (string) ( is_scalar( $value ) ? $value : '' ) ) );

			case 'labels':
				$clean = array();

				foreach ( (array) ( is_array( $value ) ? $value : array() ) as $id => $text ) {
					$id   = absint( $id );
					$text = sanitize_text_field( (string) ( is_scalar( $text ) ? $text : '' ) );

					if ( $id > 0 && '' !== $text ) {
						$clean[ $id ] = $text;
					}
				}

				return $clean;

			case 'toggle':
				return empty( $value ) ? 0 : 1;

			case 'range':
				// Percentages were all this held once, so a slider with no
				// bounds of its own still means nought to a hundred.
				$low  = (int) ( $field['min'] ?? 0 );
				$high = (int) ( $field['max'] ?? 100 );

				return max( $low, min( $high, absint( is_scalar( $value ) ? $value : $low ) ) );

			case 'number':
				$min = (int) ( $field['min'] ?? 0 );
				$max = (int) ( $field['max'] ?? 9999 );

				return max( $min, min( $max, (int) ( is_numeric( $value ) ? $value : ( $field['def'] ?? $min ) ) ) );

			case 'color':
				$color = sanitize_hex_color( (string) ( is_scalar( $value ) ? $value : '' ) );

				return null === $color ? '' : $color;

			case 'category':
			case 'product':
				return absint( is_scalar( $value ) ? $value : 0 );

			case 'products':
			case 'posts':
			case 'cats':
			case 'brands':
				$ids = array();

				foreach ( (array) $value as $one ) {
					$id = absint( is_array( $one ) ? ( $one['id'] ?? 0 ) : $one );

					if ( $id > 0 ) {
						$ids[] = $id;
					}

					if ( count( $ids ) >= 40 ) {
						break;
					}
				}

				return array_values( array_unique( $ids ) );

			case 'seg':
			case 'select':
				$choices = (array) ( $field['choices'] ?? array() );
				$def     = (string) ( $field['def'] ?? (string) array_key_first( $choices ) );

				// A number from the old slider lands on the nearest step offered.
				if ( ! empty( $field['snap'] ) && is_numeric( $value ) ) {
					$value = (string) self::snap( (int) $value, (array) $field['snap'] );
				}

				return isset( $choices[ (string) ( is_scalar( $value ) ? $value : '' ) ] ) ? (string) $value : $def;

			case 'spots':
				$rows = array();

				foreach ( (array) $value as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}

					$rows[] = array(
						'x'  => max( 0, min( 100, absint( $row['x'] ?? 50 ) ) ),
						'y'  => max( 0, min( 100, absint( $row['y'] ?? 50 ) ) ),
						'id' => absint( $row['id'] ?? 0 ),
					);

					if ( count( $rows ) >= 12 ) {
						break;
					}
				}

				return $rows;

			case 'slides':
				$rows = array();
				$seen = array();

				foreach ( (array) $value as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}

					// A row keeps its identity through edits and reorders,
					// exactly as a section does.
					$clean = array( self::UID => self::uid_for( $row, $seen ) );

					foreach ( (array) ( $field['sub'] ?? array() ) as $key => $sub ) {
						$clean[ $key ] = self::clean_field( $sub, $row[ $key ] ?? ( $sub['def'] ?? '' ) );
					}

					$rows[] = $clean;

					if ( count( $rows ) >= (int) ( $field['max'] ?? 12 ) ) {
						break;
					}
				}

				return $rows;

			case 'days':
				$days = array();

				foreach ( (array) ( is_array( $value ) ? $value : array() ) as $day ) {
					if ( is_numeric( $day ) && (int) $day >= 0 && (int) $day <= 6 ) {
						$days[] = (int) $day;
					}
				}

				$days = array_values( array_unique( $days ) );
				sort( $days );

				return $days;

			case 'date':
				$date = trim( (string) ( is_scalar( $value ) ? $value : '' ) );

				return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) ) ? $date : '';

			case 'textarea':
				return sanitize_textarea_field( (string) ( is_scalar( $value ) ? $value : '' ) );

			case 'code':
				// Kept as written: who may write scripts is decided when it is
				// saved (Editor::guard_code()), not each time the page is read
				// by a visitor who could never have written it.
				return trim( (string) ( is_scalar( $value ) ? $value : '' ) );

			default:
				return sanitize_text_field( (string) ( is_scalar( $value ) ? $value : '' ) );
		}
	}

	/**
	 * A page's sections for the front end: stored, cleaned, then offered to
	 * whoever wants to rewrite them on the way out — a translation plugin
	 * swapping a heading for its English, say. The editor never comes
	 * through here; it works on stored(), so it only ever sees the original.
	 *
	 * @param int $page_id Page id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function sections( int $page_id ): array {
		/**
		 * The cleaned sections of a page, on their way to the renderer.
		 *
		 * @param array<int,array<string,mixed>> $sections Sections, each carrying its uid.
		 * @param int                             $page_id  Page id.
		 */
		return (array) apply_filters( 'oc_blocks_sections', self::stored( $page_id ), $page_id );
	}

	/**
	 * A page's sections as stored, cleaned — the composer's copy.
	 *
	 * A page saved before sections had identities gets them the first time
	 * it is read, and they are written back at once, so every read after
	 * sees the same ids. Nothing else about the stored page changes.
	 *
	 * @param int $page_id Page id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function stored( int $page_id ): array {
		$raw = get_post_meta( $page_id, self::META, true );

		return is_array( $raw ) ? self::clean( self::heal( $page_id, $raw ) ) : array();
	}

	/**
	 * The stored structure with a uid on every section and every repeater
	 * row that lacks one. Everything else is left byte for byte as it was,
	 * so writing the result back changes nothing but the identities.
	 *
	 * @param array<int|string,mixed> $raw Stored sections.
	 * @return array<int|string,mixed>
	 */
	public static function ensure_uids( array $raw ): array {
		$types = self::types();
		$seen  = array();

		foreach ( $raw as $i => $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}

			$raw[ $i ][ self::UID ] = self::uid_for( $section, $seen );

			$type = isset( $section['type'] ) ? (string) $section['type'] : '';

			foreach ( (array) ( $types[ $type ]['fields'] ?? array() ) as $key => $field ) {
				if ( 'slides' !== ( $field['type'] ?? '' ) || ! isset( $section[ $key ] ) || ! is_array( $section[ $key ] ) ) {
					continue;
				}

				$rows = array();

				foreach ( $section[ $key ] as $j => $row ) {
					if ( is_array( $row ) ) {
						$raw[ $i ][ $key ][ $j ][ self::UID ] = self::uid_for( $row, $rows );
					}
				}
			}
		}

		return $raw;
	}

	/**
	 * Does this page open with something a see-through header can sit on?
	 *
	 * A transparent header leaves the flow and lies over whatever comes
	 * first. That only reads as a design when the first thing is a picture
	 * running the full width; over a strip of text, or over the white
	 * margin either side of a boxed section, it reads as a bug -- the words
	 * underneath run straight through the bar. A hero with no picture
	 * uploaded renders nothing at all, and then the bar lands on whatever
	 * section follows it.
	 *
	 * @param int $page_id Page id.
	 */
	public static function opens_with_backdrop( int $page_id ): bool {
		foreach ( self::sections( $page_id ) as $s ) {
			if ( empty( $s['on'] ) ) {
				continue;
			}

			// The first section that shows is the only one that counts:
			// the bar sits on the top of the page, not further down.
			if ( 'full' !== (string) ( $s['w'] ?? '' ) ) {
				return false;
			}

			if ( absint( $s['bgimg'] ?? 0 ) > 0 || '' !== (string) ( $s['bgvid'] ?? '' ) ) {
				return true;
			}

			if ( 'hero' !== (string) ( $s['type'] ?? '' ) ) {
				return false;
			}

			// One slide with media is enough: the hero drops the slides
			// whose picture has gone and draws the rest.
			foreach ( (array) ( $s['slides'] ?? array() ) as $slide ) {
				if ( absint( $slide['img'] ?? 0 ) > 0 || '' !== (string) ( $slide['vid'] ?? '' ) ) {
					return true;
				}
			}

			return false;
		}

		return false;
	}

	/**
	 * Give every composed post its identities, a hundred per admin request
	 * until none are left. A page read on the front end heals itself anyway;
	 * this reaches the ones nobody has opened since the ids arrived.
	 */
	public static function sweep(): void {
		if ( '1' === get_option( 'oc_blocks_uids' ) ) {
			return;
		}

		$batch  = 100;
		$offset = (int) get_option( 'oc_blocks_uids_offset', 0 );
		$ids    = get_posts(
			array(
				'post_type'        => Render::composable_types(),
				'post_status'      => 'any',
				'posts_per_page'   => $batch,
				'offset'           => $offset,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'meta_key'         => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a one-off, bounded migration.
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		foreach ( $ids as $id ) {
			$id  = absint( $id );
			$raw = get_post_meta( $id, self::META, true );

			if ( is_array( $raw ) ) {
				self::heal( $id, $raw );
			}
		}

		if ( count( $ids ) < $batch ) {
			update_option( 'oc_blocks_uids', '1', true );
			delete_option( 'oc_blocks_uids_offset' );

			return;
		}

		update_option( 'oc_blocks_uids_offset', $offset + $batch, false );
	}

	/**
	 * Identities written back where they were missing; the structure
	 * returned either way.
	 *
	 * @param int                     $page_id Page id.
	 * @param array<int|string,mixed> $raw     Stored sections.
	 * @return array<int|string,mixed>
	 */
	private static function heal( int $page_id, array $raw ): array {
		$with = self::ensure_uids( $raw );

		if ( $with !== $raw ) {
			update_post_meta( $page_id, self::META, $with );
		}

		return $with;
	}

	/**
	 * The step nearest a number — how an old slider value finds its button.
	 *
	 * @param int        $value Number.
	 * @param array<int> $steps Allowed steps.
	 */
	public static function snap( int $value, array $steps ): int {
		$best = (int) reset( $steps );

		foreach ( $steps as $step ) {
			if ( abs( (int) $step - $value ) < abs( $best - $value ) ) {
				$best = (int) $step;
			}
		}

		return $best;
	}
}
