<?php
/**
 * Leads: where the contact block's submissions live, and how they travel on.
 *
 * @package OC_Blocks
 */

declare( strict_types = 1 );

namespace OC\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * A private post type with an admin screen — search, columns, CSV — plus an
 * optional webhook that hands every new lead to the shop's CRM as JSON.
 */
final class Leads {

	/**
	 * The post type.
	 */
	const CPT = 'oc_lead';

	/**
	 * Option holding the webhook URL.
	 */
	const HOOK = 'oc_blocks_lead_hook';

	/**
	 * Option holding the site-wide address for enquiries: used whenever a
	 * contact block names none, before the site admin's.
	 */
	const TO = 'oc_blocks_lead_to';

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'cpt' ) );
		add_action( 'wp_ajax_oc_blocks_lead', array( $this, 'take' ) );
		add_action( 'wp_ajax_nopriv_oc_blocks_lead', array( $this, 'take' ) );

		add_filter( 'manage_' . self::CPT . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . self::CPT . '_posts_custom_column', array( $this, 'column' ), 10, 2 );
		add_action( 'add_meta_boxes_' . self::CPT, array( $this, 'boxes' ) );
		add_action( 'save_post_' . self::CPT, array( $this, 'save_crm' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'status_filter' ) );
		add_action( 'admin_head-edit.php', array( $this, 'list_styles' ) );
		add_action( 'pre_get_posts', array( $this, 'apply_status_filter' ) );
		add_action( 'admin_menu', array( $this, 'settings_page' ) );
		add_action( 'admin_post_oc_blocks_leads_csv', array( $this, 'csv' ) );
	}

	/**
	 * The type itself: not public, fully visible in the admin.
	 */
	public function cpt(): void {
		register_post_type(
			self::CPT,
			array(
				'labels'          => array(
					'name'          => __( 'Leads', 'oc-blocks' ),
					'singular_name' => __( 'Lead', 'oc-blocks' ),
					'search_items'  => __( 'Search leads', 'oc-blocks' ),
					'not_found'     => __( 'No leads yet — the contact block fills this screen.', 'oc-blocks' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'menu_position'   => 26,
				'menu_icon'       => 'dashicons-id-alt',
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
				'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'    => true,
			)
		);
	}

	/**
	 * The form's fields as the block declares them, each with the input
	 * name it answers to. The lead's own four kinds keep their plain names
	 * (the Leads columns read them); name, phone and email are always
	 * required when present, and the name field is always there, because a
	 * lead without a name is nothing.
	 *
	 * @param array<string,mixed> $s Contact section.
	 * @return array<int,array{kind:string,label:string,name:string,req:int,w:string,opts:array<int,string>}>
	 */
	public static function fields_of( array $s ): array {
		$rows  = array();
		$taken = array();

		foreach ( (array) ( $s['fields'] ?? array() ) as $i => $row ) {
			$kind = (string) ( $row['kind'] ?? 'text' );
			$core = in_array( $kind, array( 'name', 'phone', 'email', 'msg' ), true ) && ! isset( $taken[ $kind ] );

			if ( $core ) {
				$taken[ $kind ] = true;
			}

			$opts = array();

			if ( 'select' === $kind ) {
				foreach ( (array) preg_split( '/\r\n|\r|\n/', (string) ( $row['opts'] ?? '' ) ) as $opt ) {
					$opt = trim( $opt );

					if ( '' !== $opt ) {
						$opts[] = $opt;
					}
				}
			}

			$rows[] = array(
				'kind'  => $kind,
				'label' => trim( (string) ( $row['label'] ?? '' ) ),
				'name'  => $core ? $kind : 'x' . (int) $i,
				'req'   => $core && 'msg' !== $kind ? 1 : ( empty( $row['req'] ) ? 0 : 1 ),
				'w'     => 'half' === ( $row['w'] ?? '' ) ? 'half' : 'full',
				'opts'  => $opts,
			);
		}

		if ( ! isset( $taken['name'] ) ) {
			array_unshift(
				$rows,
				array(
					'kind'  => 'name',
					'label' => '',
					'name'  => 'name',
					'req'   => 1,
					'w'     => 'full',
					'opts'  => array(),
				)
			);
		}

		return $rows;
	}

	/**
	 * The contact section a submission came from: the page's section at the
	 * index the form carried, or its first contact block when that fails.
	 *
	 * @param int $page Page id.
	 * @param int $at   Section index.
	 * @return array<string,mixed>
	 */
	private function section_of( int $page, int $at ): array {
		$sections = $page > 0 ? Registry::sections( $page ) : array();

		if ( isset( $sections[ $at ] ) && 'contact' === $sections[ $at ]['type'] ) {
			return $sections[ $at ];
		}

		foreach ( $sections as $section ) {
			if ( 'contact' === $section['type'] ) {
				return $section;
			}
		}

		return Registry::clean( array( array( 'type' => 'contact' ) ) )[0];
	}

	/**
	 * Take one lead.
	 *
	 * Nonce-free by design — the form ships in cached HTML that outlives any
	 * nonce, and a logged-out nonce is the same for everyone. A honeypot and
	 * a short per-sender throttle stand guard instead.
	 */
	public function take(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- see above.
		$trap = isset( $_POST['website'] ) ? trim( (string) wp_unslash( $_POST['website'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- honeypot; only ever compared to the empty string.
		$page = isset( $_POST['page'] ) ? absint( wp_unslash( $_POST['page'] ) ) : 0;
		$at   = isset( $_POST['sec'] ) ? (int) wp_unslash( $_POST['sec'] ) : -1; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to int.
		// phpcs:enable

		if ( '' !== $trap ) {
			wp_send_json_success(); // A bot told "thank you" moves on.
		}

		// The theme's guard, when the theme is there: signed timestamp,
		// Turnstile if the shop switched it on.
		if ( class_exists( '\\OC\\Theme\\Guard' ) ) {
			$why = \OC\Theme\Guard::check( 'leads' );

			if ( '' !== $why ) {
				wp_send_json_error( array( 'msg' => $why ) );
			}
		}

		$section = $this->section_of( $page, $at );
		$kinds   = Registry::field_kinds();
		$core    = array(
			'name'  => '',
			'phone' => '',
			'email' => '',
			'msg'   => '',
		);
		$extra   = array();

		foreach ( self::fields_of( $section ) as $row ) {
			$kind = $row['kind'];
			$name = $row['name'];
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- see take().
			$raw = isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ? (string) wp_unslash( $_POST[ $name ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by kind just below.
			// phpcs:enable

			switch ( $kind ) {
				case 'email':
					$value = sanitize_email( $raw );
					break;
				case 'msg':
				case 'long':
					$value = mb_substr( sanitize_textarea_field( $raw ), 0, 3000 );
					break;
				case 'select':
					$value = in_array( $raw, $row['opts'], true ) ? $raw : '';
					break;
				default:
					$value = mb_substr( sanitize_text_field( $raw ), 0, 300 );
			}

			if ( $row['req'] && '' === $value ) {
				wp_send_json_error( array( 'msg' => __( 'Please fill in all the required fields.', 'oc-blocks' ) ) );
			}

			if ( array_key_exists( $name, $core ) ) {
				$core[ $name ] = $value;
			} elseif ( '' !== $value ) {
				$label   = '' === $row['label'] ? (string) ( $kinds[ $kind ] ?? $kind ) : $row['label'];
				$extra[] = array( $label, $value );
			}
		}

		$name  = $core['name'];
		$phone = $core['phone'];
		$email = $core['email'];
		$msg   = $core['msg'];

		if ( '' === $name || mb_strlen( $name ) < 2 ) {
			wp_send_json_error( array( 'msg' => __( 'Please write your name.', 'oc-blocks' ) ) );
		}

		// The throttle below is keyed on who the sender says they are, which
		// a script defeats by making up a new name every time. This one is
		// keyed on where they are sending from, which they cannot change as
		// cheaply. A real contact form sees a handful an hour; anything past
		// that is told "thank you" and quietly dropped.
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- hashed below, never printed or stored.
		$burst = 'oc_blocks_lead_ip_' . md5( $ip );
		$sent  = (int) get_transient( $burst );

		/**
		 * Filters how many leads one sender may leave in an hour.
		 *
		 * @param int $max The cap.
		 */
		$max = (int) apply_filters( 'oc_blocks_lead_hourly_cap', 20 );

		if ( $sent >= $max ) {
			wp_send_json_success();
		}

		set_transient( $burst, $sent + 1, HOUR_IN_SECONDS );

		$gate = 'oc_blocks_lead_' . md5( strtolower( $name . '|' . $phone . '|' . $email ) );

		if ( false !== get_transient( $gate ) ) {
			wp_send_json_success(); // The same person twice in a minute: once was enough.
		}

		set_transient( $gate, 1, MINUTE_IN_SECONDS );

		$lead_id = wp_insert_post(
			array(
				'post_type'   => self::CPT,
				'post_status' => 'publish',
				'post_title'  => $name,
				'meta_input'  => array(
					'_oc_lead_phone' => $phone,
					'_oc_lead_email' => $email,
					'_oc_lead_msg'   => $msg,
					'_oc_lead_page'  => $page,
					'_oc_lead_extra' => $extra,
				),
			)
		);

		if ( $lead_id > 0 ) {
			$this->mail( (int) $lead_id, $section, $name, $phone, $email, $msg, $extra, $page );
			$this->forward( (int) $lead_id, $name, $phone, $email, $msg, $extra, $page );

			// A marketing layer hears about it, with an id the page's own
			// script shares, so the browser and the server count one lead.
			$event_id = 'lead_' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 20 );

			/**
			 * A lead was taken.
			 *
			 * @param int                  $lead_id  The lead.
			 * @param string               $event_id Event id the page shares.
			 * @param array<string,string> $user     What the sender typed.
			 */
			$who = array(
				'em' => $email,
				'ph' => $phone,
			);

			do_action( 'oc_blocks_lead', (int) $lead_id, $event_id, array_filter( $who ) );

			wp_send_json_success( array( 'event_id' => $event_id ) );
		}

		wp_send_json_success();
	}

	/**
	 * Who a block's enquiries go to: the addresses the block itself names,
	 * else the site's enquiries address (Leads → Settings), else the admin.
	 *
	 * @param array<string,mixed> $section Contact section.
	 * @return array<int,string>
	 */
	public static function recipients( array $section ): array {
		$to = self::emails( (string) ( $section['to'] ?? '' ) );

		if ( empty( $to ) ) {
			$to = self::emails( (string) get_option( self::TO, '' ) );
		}

		if ( empty( $to ) ) {
			$to[] = (string) get_option( 'admin_email' );
		}

		return array_values( array_unique( $to ) );
	}

	/**
	 * The valid addresses in a comma-separated list.
	 *
	 * @param string $list Addresses, comma separated.
	 * @return array<int,string>
	 */
	private static function emails( string $list ): array {
		$out = array();

		foreach ( explode( ',', $list ) as $one ) {
			$one = sanitize_email( trim( $one ) );

			if ( '' !== $one && is_email( $one ) ) {
				$out[] = $one;
			}
		}

		return $out;
	}

	/**
	 * The enquiry by email: every field as a line, the page it came from,
	 * and a link to the lead itself. Reply-To is the sender when they left
	 * an address, so answering is one click.
	 *
	 * @param int                                 $lead_id Lead id.
	 * @param array<string,mixed>                 $section Contact section.
	 * @param string                              $name    Name.
	 * @param string                              $phone   Phone.
	 * @param string                              $email   Email.
	 * @param string                              $msg     Message.
	 * @param array<int,array{0:string,1:string}> $extra   Extra fields.
	 * @param int                                 $page    Page id.
	 */
	private function mail( int $lead_id, array $section, string $name, string $phone, string $email, string $msg, array $extra, int $page ): void {
		$site  = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$lines = array(
			__( 'Full name', 'oc-blocks' ) => $name,
			__( 'Phone', 'oc-blocks' )     => $phone,
			__( 'Email', 'oc-blocks' )     => $email,
			__( 'Message', 'oc-blocks' )   => $msg,
		);

		foreach ( $extra as $pair ) {
			$lines[ $pair[0] ] = $pair[1];
		}

		$body = '';

		foreach ( $lines as $label => $value ) {
			if ( '' !== $value ) {
				$body .= $label . ': ' . $value . "\n";
			}
		}

		$body .= "\n" . __( 'From the page', 'oc-blocks' ) . ': ' . ( $page > 0 ? (string) get_the_title( $page ) . ' — ' . (string) get_permalink( $page ) : $site ) . "\n";
		$body .= __( 'Arrived', 'oc-blocks' ) . ': ' . wp_date( 'd/m/Y H:i' ) . "\n";
		$body .= __( 'On the Leads screen', 'oc-blocks' ) . ': ' . admin_url( 'post.php?post=' . $lead_id . '&action=edit' ) . "\n";

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );

		if ( '' !== $email && is_email( $email ) ) {
			$headers[] = 'Reply-To: ' . $name . ' <' . $email . '>';
		}

		/* translators: 1: site name, 2: sender name */
		$subject = sprintf( __( '[%1$s] New enquiry from %2$s', 'oc-blocks' ), $site, $name );

		wp_mail( self::recipients( $section ), $subject, $body, $headers );
	}

	/**
	 * Hand a fresh lead to the CRM, when a webhook is set.
	 *
	 * Non-blocking on purpose: the visitor is not kept waiting for someone
	 * else's server. A developer wanting more rides `oc_blocks_lead_payload`.
	 *
	 * @param int                                 $lead_id Lead post id.
	 * @param string                              $name    Name.
	 * @param string                              $phone   Phone.
	 * @param string                              $email   Email.
	 * @param string                              $msg     Message.
	 * @param array<int,array{0:string,1:string}> $extra   Extra fields.
	 * @param int                                 $page    Page the form stood on.
	 */
	private function forward( int $lead_id, string $name, string $phone, string $email, string $msg, array $extra, int $page ): void {
		$hook = (string) get_option( self::HOOK, '' );

		if ( '' === $hook ) {
			return;
		}

		$payload = array(
			'id'      => $lead_id,
			'name'    => $name,
			'phone'   => $phone,
			'email'   => $email,
			'message' => $msg,
			'extra'   => self::extra_text( $extra ),
			'page'    => $page > 0 ? (string) get_the_title( $page ) : '',
			'site'    => home_url( '/' ),
			'time'    => gmdate( 'c' ),
		);

		/**
		 * The JSON a new lead sends to the webhook.
		 *
		 * @param array<string,mixed> $payload Payload.
		 * @param int                 $lead_id Lead id.
		 */
		$payload = (array) apply_filters( 'oc_blocks_lead_payload', $payload, $lead_id );

		wp_remote_post(
			$hook,
			array(
				'blocking' => false,
				'timeout'  => 3,
				'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'     => wp_json_encode( $payload ),
			)
		);
	}

	/**
	 * A lead's extra fields as one readable line: "Order number: 1234; Note: …".
	 *
	 * @param mixed $extra Whatever the meta holds.
	 */
	public static function extra_text( $extra ): string {
		$bits = array();

		foreach ( (array) ( is_array( $extra ) ? $extra : array() ) as $pair ) {
			if ( is_array( $pair ) && isset( $pair[0], $pair[1] ) ) {
				$bits[] = (string) $pair[0] . ': ' . (string) $pair[1];
			}
		}

		return implode( '; ', $bits );
	}

	/**
	 * Where a lead stands. The keys are stored; the labels are shown.
	 *
	 * @return array<string,string>
	 */
	public static function statuses(): array {
		return array(
			'new'        => __( 'New', 'oc-blocks' ),
			'progress'   => __( 'In progress', 'oc-blocks' ),
			'waiting'    => __( 'Waiting for the customer', 'oc-blocks' ),
			'done'       => __( 'Done', 'oc-blocks' ),
			'irrelevant' => __( 'Not relevant', 'oc-blocks' ),
		);
	}

	/**
	 * A lead's status key; a lead never touched is new.
	 *
	 * @param int $lead_id Lead.
	 */
	public static function status( int $lead_id ): string {
		$s = (string) get_post_meta( $lead_id, '_oc_lead_status', true );

		return isset( self::statuses()[ $s ] ) ? $s : 'new';
	}

	/**
	 * Status and the team's note, saved from the lead's screen.
	 *
	 * @param int      $post_id Lead.
	 * @param \WP_Post $post    Lead.
	 */
	public function save_crm( int $post_id, \WP_Post $post ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- hook signature.
		if ( ! isset( $_POST['oc_lead_crm_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['oc_lead_crm_nonce'] ) ), 'oc_lead_crm' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$status = isset( $_POST['oc_lead_status'] ) ? sanitize_key( wp_unslash( $_POST['oc_lead_status'] ) ) : 'new';
		$note   = isset( $_POST['oc_lead_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['oc_lead_note'] ) ) : '';

		update_post_meta( $post_id, '_oc_lead_status', isset( self::statuses()[ $status ] ) ? $status : 'new' );
		update_post_meta( $post_id, '_oc_lead_note', $note );
	}

	/**
	 * The status chips on the list.
	 */
	public function list_styles(): void {
		$screen = get_current_screen();

		if ( $screen && self::CPT === $screen->post_type ) {
			echo '<style>.oc-lead-st{display:inline-block;padding:2px 8px;border-radius:99px;font-size:12px;background:#f0f0f1}.oc-lead-st--new{background:#e5f0ff;color:#0a4b94}.oc-lead-st--progress{background:#fff4d6;color:#7a4b00}.oc-lead-st--waiting{background:#f3e8ff;color:#5b2c8f}.oc-lead-st--done{background:#e3f6e8;color:#1e6b34}.oc-lead-st--irrelevant{background:#f0f0f1;color:#646970}</style>';
		}
	}

	/**
	 * A status dropdown above the leads list.
	 *
	 * @param string $post_type Screen's post type.
	 */
	public function status_filter( string $post_type ): void {
		if ( self::CPT !== $post_type ) {
			return;
		}

		$now = isset( $_GET['oc_status'] ) ? sanitize_key( wp_unslash( $_GET['oc_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a list filter.

		echo '<select name="oc_status"><option value="">' . esc_html__( 'Every status', 'oc-blocks' ) . '</option>';

		foreach ( self::statuses() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $now, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select>';
	}

	/**
	 * The dropdown at work. "New" also means leads never given a status.
	 *
	 * @param \WP_Query $query The list's query.
	 */
	public function apply_status_filter( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || self::CPT !== $query->get( 'post_type' ) ) {
			return;
		}

		$now = isset( $_GET['oc_status'] ) ? sanitize_key( wp_unslash( $_GET['oc_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a list filter.

		if ( '' === $now || ! isset( self::statuses()[ $now ] ) ) {
			return;
		}

		$clause = array(
			'key'   => '_oc_lead_status',
			'value' => $now,
		);

		if ( 'new' === $now ) {
			$clause = array(
				'relation' => 'OR',
				$clause,
				array(
					'key'     => '_oc_lead_status',
					'compare' => 'NOT EXISTS',
				),
			);
		}

		$query->set( 'meta_query', array( $clause ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin list.
	}

	/**
	 * The list's columns.
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public function columns( array $columns ): array {
		return array(
			'cb'        => $columns['cb'] ?? '',
			'title'     => __( 'Customer', 'oc-blocks' ),
			'oc_status' => __( 'Status', 'oc-blocks' ),
			'oc_phone'  => __( 'Phone', 'oc-blocks' ),
			'oc_email'  => __( 'Email', 'oc-blocks' ),
			'oc_note'   => __( 'Handling', 'oc-blocks' ),
			'oc_page'   => __( 'From the page', 'oc-blocks' ),
			'date'      => __( 'Arrived', 'oc-blocks' ),
		);
	}

	/**
	 * One cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Lead id.
	 */
	public function column( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'oc_status':
				$st = self::status( $post_id );
				echo '<span class="oc-lead-st oc-lead-st--' . esc_attr( $st ) . '">' . esc_html( self::statuses()[ $st ] ) . '</span>';
				break;

			case 'oc_phone':
				$phone = (string) get_post_meta( $post_id, '_oc_lead_phone', true );
				echo '' === $phone ? '—' : '<a href="tel:' . esc_attr( (string) preg_replace( '/[^0-9+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a>';
				break;

			case 'oc_email':
				$email = (string) get_post_meta( $post_id, '_oc_lead_email', true );
				echo '' === $email ? '—' : '<a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>';
				break;

			case 'oc_note':
				$note = trim( (string) get_post_meta( $post_id, '_oc_lead_note', true ) );
				echo '' === $note ? '<span style="color:#8c8f94">—</span>' : esc_html( wp_html_excerpt( $note, 90, '…' ) );
				break;

			case 'oc_page':
				$page = absint( get_post_meta( $post_id, '_oc_lead_page', true ) );
				echo $page > 0 ? esc_html( (string) get_the_title( $page ) ) : '—';
				break;
		}
	}

	/**
	 * The lead's own screen: everything it carries, read-only.
	 *
	 * @param \WP_Post $post Lead.
	 */
	public function boxes( \WP_Post $post ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- hook signature.
		add_meta_box(
			'oc-lead-details',
			__( 'The lead', 'oc-blocks' ),
			static function ( \WP_Post $lead ): void {
				$rows = array(
					__( 'Customer', 'oc-blocks' ) => (string) $lead->post_title,
					__( 'Phone', 'oc-blocks' )    => (string) get_post_meta( $lead->ID, '_oc_lead_phone', true ),
					__( 'Email', 'oc-blocks' )    => (string) get_post_meta( $lead->ID, '_oc_lead_email', true ),
					__( 'Message', 'oc-blocks' )  => (string) get_post_meta( $lead->ID, '_oc_lead_msg', true ),
				);

				foreach ( (array) get_post_meta( $lead->ID, '_oc_lead_extra', true ) as $pair ) {
					if ( is_array( $pair ) && isset( $pair[0], $pair[1] ) ) {
						$rows[ (string) $pair[0] ] = (string) $pair[1];
					}
				}

				$rows[ __( 'From the page', 'oc-blocks' ) ] = (string) get_the_title( absint( get_post_meta( $lead->ID, '_oc_lead_page', true ) ) );

				echo '<table class="widefat striped">';

				foreach ( $rows as $label => $value ) {
					echo '<tr><th style="width:130px;text-align:start">' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( '' === $value ? '—' : $value ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped before nl2br.
				}

				echo '</table>';
			},
			self::CPT,
			'normal',
			'high'
		);

		add_meta_box(
			'oc-lead-crm',
			__( 'Handling', 'oc-blocks' ),
			static function ( \WP_Post $lead ): void {
				$st   = self::status( $lead->ID );
				$note = (string) get_post_meta( $lead->ID, '_oc_lead_note', true );

				wp_nonce_field( 'oc_lead_crm', 'oc_lead_crm_nonce' );
				echo '<p><label for="oc_lead_status"><strong>' . esc_html__( 'Status', 'oc-blocks' ) . '</strong></label><br><select id="oc_lead_status" name="oc_lead_status" style="width:100%">';

				foreach ( self::statuses() as $key => $label ) {
					echo '<option value="' . esc_attr( $key ) . '"' . selected( $st, $key, false ) . '>' . esc_html( $label ) . '</option>';
				}

				echo '</select></p>';
				echo '<p><label for="oc_lead_note"><strong>' . esc_html__( 'Note', 'oc-blocks' ) . '</strong></label><br><textarea id="oc_lead_note" name="oc_lead_note" rows="6" style="width:100%">' . esc_textarea( $note ) . '</textarea></p>';
				echo '<p class="description">' . esc_html__( 'What was said, what was promised, when to call back. Saved with the Update button.', 'oc-blocks' ) . '</p>';
				echo '<style>.oc-lead-st{display:inline-block;padding:2px 8px;border-radius:99px;font-size:12px;background:#f0f0f1}.oc-lead-st--new{background:#e5f0ff;color:#0a4b94}.oc-lead-st--progress{background:#fff4d6;color:#7a4b00}.oc-lead-st--waiting{background:#f3e8ff;color:#5b2c8f}.oc-lead-st--done{background:#e3f6e8;color:#1e6b34}.oc-lead-st--irrelevant{background:#f0f0f1;color:#646970}</style>';
			},
			self::CPT,
			'side',
			'high'
		);
	}

	/**
	 * Settings + export, under the Leads menu.
	 */
	public function settings_page(): void {
		add_submenu_page(
			'edit.php?post_type=' . self::CPT,
			__( 'Leads settings', 'oc-blocks' ),
			__( 'Settings & export', 'oc-blocks' ),
			'manage_options',
			'oc-blocks-leads-settings',
			array( $this, 'settings_html' )
		);
	}

	/**
	 * The settings screen: one webhook field and the way out.
	 */
	public function settings_html(): void {
		if ( isset( $_POST['oc_lead_hook'] ) && check_admin_referer( 'oc_blocks_leads_settings' ) && current_user_can( 'manage_options' ) ) {
			$url = esc_url_raw( trim( (string) wp_unslash( $_POST['oc_lead_hook'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw() sanitizes.
			update_option( self::HOOK, $url, false );

			$raw = sanitize_text_field( wp_unslash( (string) ( $_POST['oc_lead_to'] ?? '' ) ) );
			update_option( self::TO, implode( ', ', self::emails( $raw ) ), false );

			echo '<div class="notice notice-success"><p>' . esc_html__( 'Saved.', 'oc-blocks' ) . '</p></div>';
		}

		$hook   = (string) get_option( self::HOOK, '' );
		$to     = (string) get_option( self::TO, '' );
		$export = wp_nonce_url( admin_url( 'admin-post.php?action=oc_blocks_leads_csv' ), 'oc_blocks_leads_csv' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Leads settings', 'oc-blocks' ); ?></h1>
			<form method="post">
				<?php wp_nonce_field( 'oc_blocks_leads_settings' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row"><label for="oc_lead_to"><?php esc_html_e( 'Send enquiries to', 'oc-blocks' ); ?></label></th>
						<td>
							<input type="text" class="regular-text ltr" id="oc_lead_to" name="oc_lead_to" value="<?php echo esc_attr( $to ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
							<p class="description"><?php esc_html_e( 'The address the contact forms\' enquiries are emailed to; several are separated by commas. A contact block that names its own address keeps it. Empty = the site admin\'s address (shown greyed).', 'oc-blocks' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_lead_hook"><?php esc_html_e( 'CRM webhook', 'oc-blocks' ); ?></label></th>
						<td>
							<input type="url" class="regular-text ltr" id="oc_lead_hook" name="oc_lead_hook" value="<?php echo esc_attr( $hook ); ?>" placeholder="https://">
							<p class="description"><?php esc_html_e( 'Every new lead is also POSTed there as JSON — name, phone, email, message, page. Works with any CRM that accepts webhooks, and with Make / Zapier in between.', 'oc-blocks' ); ?></p>
						</td>
					</tr>
				</table>
				<p class="submit">
					<button class="button button-primary"><?php esc_html_e( 'Save', 'oc-blocks' ); ?></button>
					<a class="button" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Download all leads as CSV', 'oc-blocks' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Every lead, as CSV.
	 */
	public function csv(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'oc_blocks_leads_csv' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'oc-blocks' ) );
		}

		$leads = get_posts(
			array(
				'post_type'      => self::CPT,
				'posts_per_page' => -1,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=leads-' . gmdate( 'Y-m-d' ) . '.csv' );

		// The BOM, so Hebrew-locale Excel reads the file as UTF-8.
		echo "\xEF\xBB\xBF";
		echo "name,phone,email,message,extra,page,date\n";

		$cell = static function ( string $value ): string {
			return '"' . str_replace( '"', '""', $value ) . '"';
		};

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV fields, quoted and doubled.
		foreach ( $leads as $lead ) {
			echo $cell( (string) $lead->post_title ) . ','
				. $cell( (string) get_post_meta( $lead->ID, '_oc_lead_phone', true ) ) . ','
				. $cell( (string) get_post_meta( $lead->ID, '_oc_lead_email', true ) ) . ','
				. $cell( (string) get_post_meta( $lead->ID, '_oc_lead_msg', true ) ) . ','
				. $cell( self::extra_text( get_post_meta( $lead->ID, '_oc_lead_extra', true ) ) ) . ','
				. $cell( (string) get_the_title( absint( get_post_meta( $lead->ID, '_oc_lead_page', true ) ) ) ) . ','
				. $cell( (string) get_the_date( 'Y-m-d H:i', $lead ) ) . "\n";
		}
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

		exit;
	}
}
