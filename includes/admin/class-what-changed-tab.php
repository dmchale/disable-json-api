<?php
/**
 * What changed tab: reviewing what 2.0 blocks that 1.x let through.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The What changed tab: shown after a 1.x migration while anything
 * is left to review. One box per role with changes (logged-out visitors first, then A–Z), each with
 * its own progress, filters and table of every endpoint; one quiet line for the roles where nothing
 * changed.
 */
final class What_Changed_Tab {

	/**
	 * The admin-post action, and its nonce action, of every button on the tab.
	 */
	const ACT = 'disable_rest_api_changed';

	/**
	 * Sortable columns => the order a first click sorts them in. The first is the default.
	 */
	const SORTS = array(
		'group'    => 'asc',
		'endpoint' => 'asc',
		'times'    => 'desc',
	);

	/**
	 * A box's sort from request args, falling back to the default.
	 *
	 * @param array $args $_GET or $_REQUEST.
	 * @return array array( orderby, order ).
	 */
	private static function sort( array $args ) {
		$orderby = isset( $args['orderby'] ) && is_string( $args['orderby'] ) && isset( self::SORTS[ $args['orderby'] ] ) ? $args['orderby'] : array_key_first( self::SORTS );
		$order   = isset( $args['order'] ) && in_array( $args['order'], array( 'asc', 'desc' ), true ) ? $args['order'] : self::SORTS[ $orderby ];
		return array( $orderby, $order );
	}

	/**
	 * Query args for a sort: none for the default, so plain links stay plain.
	 *
	 * @param array $sort array( orderby, order ).
	 * @return array
	 */
	private static function sort_args( array $sort ) {
		$default = array_key_first( self::SORTS );
		return array( $default, self::SORTS[ $default ] ) === $sort ? array() : array(
			'orderby' => $sort[0],
			'order'   => $sort[1],
		);
	}

	/**
	 * One entry's value for each sortable column. Also on each row, so js/admin.js sorts the same way:
	 * by the key, then by endpoint.
	 *
	 * @param string $route           Route pattern.
	 * @param string $route_namespace Its namespace.
	 * @param array  $times           Route => times blocked.
	 * @return array Column => value.
	 */
	private static function sort_keys( $route, $route_namespace, array $times ) {
		return array(
			// Group names mix "oEmbed" with plugin slugs, so case-blind.
			'group'    => strtolower( Route_Names::group_name( $route_namespace ) ),
			'endpoint' => Route_Names::route_name( $route ),
			'times'    => (int) ( $times[ $route ] ?? 0 ),
		);
	}

	/**
	 * A box's entries in display order, ties then by endpoint.
	 *
	 * @param array $items Route => array( namespace, state ).
	 * @param array $sort  array( orderby, order ).
	 * @param array $times Route => times blocked.
	 * @return array
	 */
	public static function sorted( array $items, array $sort, array $times ) {
		$keys = array();
		// Once per entry, not on every comparison: route_name() parses the whole pattern.
		foreach ( $items as $route => list( $route_namespace ) ) {
			$key            = self::sort_keys( (string) $route, $route_namespace, $times );
			$keys[ $route ] = 'endpoint' === $sort[0] ? array( $key['endpoint'] ) : array( $key[ $sort[0] ], $key['endpoint'] );
		}
		$sign = 'asc' === $sort[1] ? 1 : -1;
		uksort(
			$items,
			function ( $a, $b ) use ( $keys, $sign ) {
				return $sign * ( $keys[ $a ] <=> $keys[ $b ] );
			}
		);
		return $items;
	}

	/**
	 * Adds the form handler, also for admin-ajax (js/admin.js), which updates the page in place.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::ACT, array( self::class, 'handle' ) );
		add_action( 'wp_ajax_' . self::ACT, array( self::class, 'handle' ) );
	}

	/**
	 * Handles Allow again, Keep blocked and Undo for one endpoint, the same two for the endpoints
	 * ticked in one role's list, and the two bulk actions for the whole list. Each is one save, so one
	 * History version. Allowing adds an endpoint rule only,
	 * never a family or group rule. Only endpoints on that role's list are touched.
	 */
	public static function handle() {
		check_admin_referer( self::ACT );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- matched against the role's list below.
		$who   = isset( $_REQUEST['who'] ) && is_string( $_REQUEST['who'] ) ? wp_unslash( $_REQUEST['who'] ) : '';
		$route = isset( $_REQUEST['route'] ) && is_string( $_REQUEST['route'] ) ? wp_unslash( $_REQUEST['route'] ) : '';
		// phpcs:enable
		$act  = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$view = isset( $_REQUEST['view'] ) ? sanitize_key( wp_unslash( $_REQUEST['view'] ) ) : '';
		$sort = self::sort( wp_unslash( $_REQUEST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sort() only accepts known values.
		$list = What_Changed::entries()[ $who ] ?? null;
		$bulk = in_array( $act, array( 'allow_all', 'keep_rest' ), true );
		$some = in_array( $act, array( 'allow_some', 'keep_some' ), true );
		if ( ! is_array( $list ) || ( ! $bulk && ! $some && ! isset( $list[ $route ] ) ) || ! in_array( $act, array( 'allow', 'keep', 'undo', 'allow_all', 'keep_rest', 'allow_some', 'keep_some' ), true ) ) {
			wp_die( esc_html__( 'That endpoint isn\'t on the list any more. Reload the page and try again.', 'disable-json-api' ), 400 );
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- matched against the role's list below.
		$picked = $some && isset( $_REQUEST['routes'] ) && is_array( $_REQUEST['routes'] ) ? array_filter( wp_unslash( $_REQUEST['routes'] ), 'is_string' ) : array();
		// phpcs:enable

		$settings  = Settings::load();
		$visitors  = Rules_Tab::VISITORS === $who;
		$rules     = $visitors ? ( $settings['logged_out'] ?? null ) : ( $settings['roles'][ $who ] ?? null );
		$kept      = What_Changed::kept( $settings );
		$mine      = $kept[ $who ] ?? array();
		$to_review = array_map(
			'strval',
			array_keys(
				array_filter(
					$list,
					function ( $entry ) {
						return 'review' === $entry[1];
					}
				)
			)
		);
		if ( $bulk ) {
			$targets = $to_review;
		} elseif ( $some ) {
			// Only picked endpoints that are still to review: anything else on the request is ignored.
			$targets = array_values( array_intersect( $to_review, $picked ) );
			if ( ! $targets ) {
				self::finish( 'changed-none-picked', $who, $view, $sort );
			}
		} else {
			$targets = array( $route );
		}

		foreach ( $targets as $target ) {
			$target = (string) $target;
			if ( in_array( $act, array( 'allow', 'allow_all', 'allow_some' ), true ) ) {
				// A listed endpoint is blocked, so these rules exist (an unmanaged role would allow it).
				if ( is_array( $rules ) ) {
					$rules['routes'][ $target ] = true;
				}
				$mine = array_diff( $mine, array( $target ) );
			} elseif ( in_array( $act, array( 'keep', 'keep_rest', 'keep_some' ), true ) ) {
				$mine[] = $target;
			} elseif ( 'allowed' === $list[ $target ][1] ) {
				if ( is_array( $rules ) ) {
					unset( $rules['routes'][ $target ] ); // Undo an allow: only an endpoint rule can be taken back here.
				}
			} else {
				$mine = array_diff( $mine, array( $target ) );
			}
		}
		if ( is_array( $rules ) ) {
			if ( empty( $rules['routes'] ) ) {
				unset( $rules['routes'] );
			}
			if ( $visitors ) {
				$settings['logged_out'] = $rules;
			} else {
				$settings['roles'][ $who ] = $rules;
			}
		}
		$mine = array_values( array_unique( $mine ) );
		if ( $mine ) {
			$kept[ $who ] = $mine;
		} else {
			unset( $kept[ $who ] );
		}
		if ( $kept ) {
			$settings['migration']['kept'] = $kept;
		} else {
			unset( $settings['migration']['kept'] );
		}

		$notices = array(
			'allow'      => 'changed-allowed',
			'keep'       => 'changed-kept',
			'undo'       => 'changed-undone',
			'allow_all'  => 'changed-allowed-all',
			'keep_rest'  => 'changed-kept-rest',
			'allow_some' => 'changed-allowed-some',
			'keep_some'  => 'changed-kept-some',
		);
		$notice  = Settings::save( $settings, 'changed' ) ? $notices[ $act ] : 'changed-nothing';
		self::finish( $notice, $who, $view, $sort, $targets, in_array( $act, array( 'allow', 'keep' ), true ) ? $route : '' );
	}

	/**
	 * Ends an action: back to the box with its message, or, through admin-ajax, the same as JSON for
	 * js/admin.js to update the box in place. Once nothing is left to review the tab is gone, so both
	 * go to the Overview.
	 *
	 * @param string $notice A key of notices().
	 * @param string $who    Whose box.
	 * @param string $view   Filter shown.
	 * @param array  $sort   Sort shown.
	 * @param array  $moved  Endpoints the action took out of the filter shown.
	 * @param string $undo   The endpoint the message offers to undo, or ''.
	 */
	private static function finish( $notice, $who, $view, array $sort, array $moved = array(), $undo = '' ) {
		$done = ! What_Changed::to_review();
		if ( ! wp_doing_ajax() ) {
			if ( $done ) {
				Admin::redirect( 'changed-done' );
			}
			$args = array_filter(
				array(
					'who'   => rawurlencode( $who ),
					'view'  => 'review' === $view ? '' : $view,
					'route' => rawurlencode( $undo ), // For the message's Undo link.
				)
			) + self::sort_args( $sort );
			Admin::redirect( $notice, 'changed', $args, self::anchor( $who ) );
		}
		if ( $done ) {
			wp_send_json_success( array( 'reload' => add_query_arg( Admin::NOTICE, 'changed-done', Admin::url() ) ) );
		}
		$items  = What_Changed::entries()[ $who ] ?? array();
		$counts = self::counts( $items );
		wp_send_json_success(
			array(
				'message'  => self::notices()[ $notice ][0],
				'type'     => self::notices()[ $notice ][1],
				'moved'    => array_values( array_map( 'strval', $moved ) ),
				'undo'     => $undo,
				'counts'   => array_map( 'number_format_i18n', $counts ),
				'progress' => array(
					'value' => count( $items ) - $counts['review'],
					'max'   => count( $items ),
					'text'  => self::progress_text( count( $items ) - $counts['review'], count( $items ) ),
				),
				'allowAll' => self::allow_all_label( $counts['review'] ),
				// Where to go when the filter shown runs empty, which the page can't draw by itself.
				'url'      => self::url( $who, $view, $sort ),
			)
		);
	}

	/**
	 * How many of a box's entries are in each state.
	 *
	 * @param array $items Route => array( namespace, state ).
	 * @return array State => count.
	 */
	private static function counts( array $items ) {
		$counts = array_fill_keys( array_keys( self::views() ), 0 );
		foreach ( $items as list( , $state ) ) {
			++$counts[ $state ];
		}
		return $counts;
	}

	/**
	 * A box's progress line.
	 *
	 * @param int $reviewed Reviewed.
	 * @param int $total    Total.
	 * @return string
	 */
	private static function progress_text( $reviewed, $total ) {
		/* translators: 1: number reviewed, 2: total */
		return sprintf( __( '%1$s of %2$s reviewed', 'disable-json-api' ), number_format_i18n( $reviewed ), number_format_i18n( $total ) );
	}

	/**
	 * The "Allow all again" button's text.
	 *
	 * @param int $count Endpoints to review.
	 * @return string
	 */
	private static function allow_all_label( $count ) {
		/* translators: %s: number of endpoints */
		return sprintf( _n( 'Allow %s again', 'Allow all %s again', $count, 'disable-json-api' ), number_format_i18n( $count ) );
	}

	/**
	 * The URL of one action: a nonce'd admin-post link, for the message's Undo.
	 *
	 * @param string $who   Whose list.
	 * @param string $route Endpoint.
	 * @return string
	 */
	private static function undo_url( $who, $route ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACT,
					'do'     => 'undo',
					'who'    => rawurlencode( $who ),
					'route'  => rawurlencode( $route ),
				) + self::sort_args( self::sort( wp_unslash( $_GET ) ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- keeps the sort shown; sort() only accepts known values.
				admin_url( 'admin-post.php' )
			),
			self::ACT
		);
	}

	/**
	 * The tab's messages after an action. Allow again and Keep blocked carry an Undo for that endpoint;
	 * the bulk actions point to History, where they're one version each.
	 *
	 * @return array
	 */
	private static function notices() {
		$history = '<a href="' . esc_url( Admin::url( 'settings' ) . '#dra-history' ) . '">' . esc_html__( 'Settings › History', 'disable-json-api' ) . '</a>';
		$undo    = '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only builds a link for an endpoint on the list; undoing is nonce'd.
		$who   = isset( $_GET['who'] ) && is_string( $_GET['who'] ) ? wp_unslash( $_GET['who'] ) : '';
		$route = isset( $_GET['route'] ) && is_string( $_GET['route'] ) ? wp_unslash( $_GET['route'] ) : '';
		// phpcs:enable
		if ( isset( What_Changed::entries()[ $who ][ $route ] ) ) {
			$undo = ' <a href="' . esc_url( self::undo_url( $who, $route ) ) . '">' . esc_html__( 'Undo', 'disable-json-api' ) . '</a>';
		}
		return array(
			'changed-allowed'      => array( esc_html__( 'Allowed again.', 'disable-json-api' ) . $undo, 'success' ),
			'changed-kept'         => array( esc_html__( 'Kept blocked.', 'disable-json-api' ) . $undo, 'success' ),
			'changed-undone'       => array( esc_html__( 'Undone. It\'s back in To review.', 'disable-json-api' ), 'success' ),
			/* translators: %s: link to Settings › History */
			'changed-allowed-all'  => array( sprintf( esc_html__( 'Allowed them all again, as one change you can undo from %s.', 'disable-json-api' ), $history ), 'success' ),
			/* translators: %s: link to Settings › History */
			'changed-kept-rest'    => array( sprintf( esc_html__( 'Kept the rest blocked, as one change you can undo from %s.', 'disable-json-api' ), $history ), 'success' ),
			/* translators: %s: link to Settings › History */
			'changed-allowed-some' => array( sprintf( esc_html__( 'Allowed the selected endpoints again, as one change you can undo from %s.', 'disable-json-api' ), $history ), 'success' ),
			/* translators: %s: link to Settings › History */
			'changed-kept-some'    => array( sprintf( esc_html__( 'Kept the selected endpoints blocked, as one change you can undo from %s.', 'disable-json-api' ), $history ), 'success' ),
			'changed-none-picked'  => array( esc_html__( 'Nothing was selected. Tick the endpoints you want first.', 'disable-json-api' ), 'info' ),
			'changed-nothing'      => array( esc_html__( 'Nothing to change: that was already done.', 'disable-json-api' ), 'info' ),
		);
	}

	/**
	 * One action's button, as its own small form.
	 *
	 * @param string $who    Whose list.
	 * @param string $act    Action.
	 * @param string $route  Endpoint, '' for a bulk action.
	 * @param string $label  Button text.
	 * @param string $classes Button classes.
	 * @param string $view    The filter being shown, to come back to.
	 * @param array  $sort    The sort being shown, to come back to.
	 * @return string Escaped HTML.
	 */
	private static function form( $who, $act, $route, $label, $classes, $view, array $sort ) {
		$fields = array(
			'action' => self::ACT,
			'do'     => $act,
			'who'    => $who,
			'route'  => $route,
			'view'   => $view,
		) + self::sort_args( $sort );
		$html   = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dra-inline">';
		foreach ( array_filter( $fields, 'strlen' ) as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		// The nonce by hand: wp_nonce_field() would repeat its id on every row.
		$html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACT ) ) . '">';
		return $html . '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * The filters: state => label.
	 *
	 * @return array
	 */
	private static function views() {
		return array(
			'review'  => __( 'To review', 'disable-json-api' ),
			'allowed' => __( 'Allowed again', 'disable-json-api' ),
			'kept'    => __( 'Kept blocked', 'disable-json-api' ),
		);
	}

	/**
	 * Who a list is for, as shown.
	 *
	 * @param string $who   Rules_Tab::VISITORS or a role slug.
	 * @param array  $names Role slug => translated name.
	 * @return string
	 */
	private static function name( $who, array $names ) {
		return Rules_Tab::VISITORS === $who ? __( 'Logged-out visitors', 'disable-json-api' ) : ( $names[ $who ] ?? $who );
	}

	/**
	 * The tab's URL with this box's filter and sort, landing on the box.
	 *
	 * @param string $who  Whose box.
	 * @param string $view Filter.
	 * @param array  $sort array( orderby, order ).
	 * @return string
	 */
	private static function url( $who, $view, array $sort ) {
		$args = array_filter(
			array(
				'who'  => rawurlencode( $who ),
				'view' => 'review' === $view ? '' : $view,
			),
			'strlen'
		) + self::sort_args( $sort );
		return add_query_arg( $args, Admin::url( 'changed' ) ) . '#' . self::anchor( $who );
	}

	/**
	 * Prints one of a box's sortable column headings.
	 *
	 * @param string $column A key of SORTS.
	 * @param string $label  Heading text.
	 * @param string $who    Whose box.
	 * @param string $view   Filter shown, kept by the link.
	 * @param array  $sort   Sort shown: array( orderby, order ).
	 */
	private static function render_heading( $column, $label, $who, $view, array $sort ) {
		$current = $sort[0] === $column;
		$next    = $current ? ( 'asc' === $sort[1] ? 'desc' : 'asc' ) : self::SORTS[ $column ];
		Admin::render_sort_heading( $label, self::url( $who, $view, array( $column, $next ) ), $current ? $sort[1] : '', $next, 'times' === $column ? 'dra-num' : '', $column );
	}

	/**
	 * A box's id.
	 *
	 * @param string $who Whose box.
	 * @return string
	 */
	private static function anchor( $who ) {
		return 'dra-changed-' . sanitize_html_class( $who );
	}

	/**
	 * How many times the denied log has blocked each endpoint for these people. The log only exists in
	 * 2.0, so every count is since the upgrade.
	 *
	 * @param string $who Rules_Tab::VISITORS or a role slug.
	 * @return array Route => times.
	 */
	private static function blocked( $who ) {
		$times = array();
		foreach ( Denied_Log::entries() as $entry ) {
			$roles = ! empty( $entry['signed_in'] ) && is_array( $entry['roles'] ?? null ) ? $entry['roles'] : array();
			// Signed in with no role gets the logged-out rules, so it counts for visitors.
			$counts = Rules_Tab::VISITORS === $who ? ! $roles : in_array( $who, $roles, true );
			if ( $counts && is_string( $entry['route'] ?? null ) ) {
				$times[ $entry['route'] ] = ( $times[ $entry['route'] ] ?? 0 ) + (int) ( $entry['count'] ?? 0 );
			}
		}
		return $times;
	}

	/**
	 * Prints the tab.
	 */
	public static function render() {
		Admin::notice( self::notices() );
		$names   = array_map( 'translate_user_role', wp_roles()->get_names() );
		$entries = What_Changed::entries();
		uksort(
			$entries,
			function ( $a, $b ) use ( $names ) {
				return array( Rules_Tab::VISITORS !== $a, self::name( (string) $a, $names ) ) <=> array( Rules_Tab::VISITORS !== $b, self::name( (string) $b, $names ) );
			}
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only picks the filter and sort shown; sort() only accepts known values.
		$picked = isset( $_GET['who'] ) ? sanitize_text_field( wp_unslash( $_GET['who'] ) ) : '';
		$view   = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$sort   = self::sort( wp_unslash( $_GET ) );
		// phpcs:enable
		?>
		<div class="dra-box dra-intro">
			<div>
				<p><?php esc_html_e( 'These are the endpoints your 1.x settings let through that 2.0 now blocks, for each role that only gets what you allow.', 'disable-json-api' ); ?></p>
				<ul class="dra-desc dra-bullets">
					<li><?php esc_html_e( 'Plugins added them after your settings were last saved in 1.x.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( '1.x let new endpoints through without asking; 2.0 blocks anything you haven\'t allowed.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'Allow the ones each role needs, and keep the rest blocked.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'This tab will disappear once you have reviewed all items here.', 'disable-json-api' ); ?></li>
				</ul>
			</div>
		</div>
		<?php
		foreach ( $entries as $who => $items ) {
			$who = (string) $who;
			self::render_box( $who, $items, $names, $who === $picked ? $view : '', $who === $picked ? $sort : self::sort( array() ) );
		}

		// Roles 1.x managed where nothing changed: they get a single quiet line.
		$unchanged = array();
		$old       = get_option( Settings::OPTION_1X );
		foreach ( is_array( $old['roles'] ?? null ) ? array_keys( $old['roles'] ) : array() as $slug ) {
			$who = 'none' === $slug ? Rules_Tab::VISITORS : (string) $slug;
			if ( ! isset( $entries[ $who ] ) && ( Rules_Tab::VISITORS === $who || ( isset( $names[ $who ] ) && ! in_array( $who, Admin::locked_roles(), true ) ) ) ) {
				$unchanged[] = self::name( $who, $names );
			}
		}
		if ( $unchanged ) {
			?>
			<p class="dra-box dra-quiet">
				<span class="dashicons dashicons-yes" aria-hidden="true"></span>
				<span>
					<?php
					/* translators: %s: who, e.g. "Editor and Subscriber" */
					printf( esc_html__( '%s: nothing changed. Everything they could reach in 1.x is still allowed.', 'disable-json-api' ), '<b>' . esc_html( wp_sprintf( '%l', $unchanged ) ) . '</b>' );
					?>
				</span>
			</p>
			<?php
		}
	}

	/**
	 * Prints one role's box: what changed, progress, filters and the whole list in one table, with
	 * checkboxes to allow or keep blocked several endpoints in one save. No pager: a site can have
	 * 150+ endpoints here, and paging through them ten at a time was the slow part (issue #58).
	 *
	 * @param string $who   Whose list.
	 * @param array  $items Route => array( namespace, state ).
	 * @param array  $names Role names.
	 * @param string $view  Picked filter.
	 * @param array  $sort  Picked sort: array( orderby, order ).
	 */
	private static function render_box( $who, array $items, array $names, $view, array $sort ) {
		$views    = self::views();
		$view     = isset( $views[ $view ] ) ? $view : 'review';
		$counts   = self::counts( $items );
		$total    = count( $items );
		$reviewed = $total - $counts['review'];
		$shown    = array_filter(
			$items,
			function ( $entry ) use ( $view ) {
				return $entry[1] === $view;
			}
		);
		$times    = 'off' === Denied_Log::level() ? null : self::blocked( $who );
		if ( null === $times && 'times' === $sort[0] ) {
			$sort = self::sort( array() ); // No Times column to sort by while logging is off.
		}
		$shown    = self::sorted( $shown, $sort, $times ?? array() );
		$id       = self::anchor( $who );
		$settings = Settings::load();
		$rules    = Rules_Tab::VISITORS === $who ? ( $settings['logged_out'] ?? array() ) : ( $settings['roles'][ $who ] ?? array() );
		// The form the row checkboxes belong to. Not from anchor(): sanitize_html_class() can give two
		// roles (shop.manager, shopmanager) the same id, and the ticks would go with the other role's form.
		$pick    = 'review' === $view && $shown ? 'dra-pick-' . md5( $who ) : '';
		$columns = ( null === $times ? 3 : 4 ) + ( '' === $pick ? 0 : 1 );
		?>
		<section class="dra-box dra-changed" id="<?php echo esc_attr( $id ); ?>" aria-labelledby="<?php echo esc_attr( $id ); ?>-h">
			<div class="dra-changed-intro">
				<h2 id="<?php echo esc_attr( $id ); ?>-h" tabindex="-1">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: who, e.g. "Logged-out visitors", 2: number of endpoints */
							_n( '%1$s: %2$s endpoint that was open in 1.x is now blocked', '%1$s: %2$s endpoints that were open in 1.x are now blocked', $total, 'disable-json-api' ),
							self::name( $who, $names ),
							number_format_i18n( $total )
						)
					);
					?>
				</h2>
				<p class="dra-progress">
					<progress value="<?php echo esc_attr( $reviewed ); ?>" max="<?php echo esc_attr( $total ); ?>" aria-labelledby="<?php echo esc_attr( $id ); ?>-p"></progress>
					<b id="<?php echo esc_attr( $id ); ?>-p"><?php echo esc_html( self::progress_text( $reviewed, $total ) ); ?></b>
				</p>
				<?php if ( $counts['review'] ) : ?>
					<div class="dra-bulk">
						<?php
						// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- form() escapes.
						echo self::form( $who, 'allow_all', '', self::allow_all_label( $counts['review'] ), 'button', $view, $sort );
						echo self::form( $who, 'keep_rest', '', __( 'Keep the rest blocked', 'disable-json-api' ), 'button-link', $view, $sort );
						// phpcs:enable
						?>
						<span class="dra-desc"><?php esc_html_e( 'Both are saved right away as one change you can undo from Settings › History. Allowing adds a rule for each endpoint only, never for whole families or groups.', 'disable-json-api' ); ?></span>
					</div>
				<?php endif; ?>
			</div>

			<ul class="subsubsub dra-views">
				<?php foreach ( $views as $state => $label ) : ?>
					<li>
						<a href="<?php echo esc_url( self::url( $who, $state, $sort ) ); ?>"<?php echo $view === $state ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?> <span class="count">(<span data-dra-count="<?php echo esc_attr( $state ); ?>"><?php echo esc_html( number_format_i18n( $counts[ $state ] ) ); ?></span>)</span></a><?php echo 'kept' === $state ? '' : ' |'; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php // Filled in by js/admin.js after an action that didn't reload the page. ?>
			<p class="dra-changed-status" role="status" aria-live="polite"></p>
			<?php if ( '' !== $pick ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="<?php echo esc_attr( $pick ); ?>" class="dra-picked" data-dra-pick>
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACT ); ?>">
					<input type="hidden" name="who" value="<?php echo esc_attr( $who ); ?>">
					<?php foreach ( self::sort_args( $sort ) as $name => $value ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
					<?php endforeach; ?>
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::ACT ) ); ?>">
					<button type="submit" name="do" value="allow_some" class="button"><?php esc_html_e( 'Allow selected again', 'disable-json-api' ); ?></button>
					<button type="submit" name="do" value="keep_some" class="button"><?php esc_html_e( 'Keep selected blocked', 'disable-json-api' ); ?></button>
					<span class="dra-desc dra-pick-count" aria-live="polite"></span>
				</form>
			<?php endif; ?>
			<div class="dra-scroll">
				<table class="wp-list-table widefat striped dra-changed-table" data-dra-sorts="<?php echo esc_attr( (string) wp_json_encode( self::SORTS ) ); ?>">
					<thead>
						<tr>
							<?php if ( '' !== $pick ) : ?>
								<td class="check-column dra-pick-col">
									<label class="screen-reader-text" for="<?php echo esc_attr( $pick ); ?>-all"><?php esc_html_e( 'Select all', 'disable-json-api' ); ?></label>
									<input type="checkbox" id="<?php echo esc_attr( $pick ); ?>-all" class="dra-pick-all" data-dra-pick-for="<?php echo esc_attr( $pick ); ?>">
								</td>
							<?php endif; ?>
							<?php
							self::render_heading( 'endpoint', __( 'Endpoint', 'disable-json-api' ), $who, $view, $sort );
							self::render_heading( 'group', __( 'Group', 'disable-json-api' ), $who, $view, $sort );
							if ( null !== $times ) {
								self::render_heading( 'times', __( 'Blocked since upgrading', 'disable-json-api' ), $who, $view, $sort );
							}
							?>
							<th scope="col" class="dra-acts"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'disable-json-api' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! $shown ) : ?>
							<tr><td colspan="<?php echo esc_attr( $columns ); ?>"><?php esc_html_e( 'Nothing here.', 'disable-json-api' ); ?></td></tr>
						<?php endif; ?>
						<?php foreach ( $shown as $route => list( $route_namespace ) ) : ?>
							<tr data-route="<?php echo esc_attr( $route ); ?>" data-dra-keys="<?php echo esc_attr( (string) wp_json_encode( self::sort_keys( (string) $route, $route_namespace, $times ?? array() ) ) ); ?>">
								<?php if ( '' !== $pick ) : ?>
									<th scope="row" class="check-column dra-pick-col">
										<label class="screen-reader-text" for="<?php echo esc_attr( $pick . '-' . md5( (string) $route ) ); ?>">
											<?php
											/* translators: %s: endpoint, e.g. /wp/v2/users */
											echo esc_html( sprintf( __( 'Select %s', 'disable-json-api' ), $route ) );
											?>
										</label>
										<input type="checkbox" id="<?php echo esc_attr( $pick . '-' . md5( (string) $route ) ); ?>" name="routes[]" value="<?php echo esc_attr( $route ); ?>" form="<?php echo esc_attr( $pick ); ?>">
									</th>
								<?php endif; ?>
								<td><span class="dra-path"><?php echo Route_Names::route_name( (string) $route, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in route_name(). ?></span></td>
								<td><?php echo esc_html( Route_Names::group_name( $route_namespace ) ); ?></td>
								<?php if ( null === $times ) : ?>
									<?php // Logging is off: no column, rather than "not yet" everywhere. ?>
								<?php elseif ( empty( $times[ $route ] ) ) : ?>
									<td class="dra-num dra-desc"><?php esc_html_e( 'not yet', 'disable-json-api' ); ?></td>
								<?php else : ?>
									<td class="dra-num">
										<?php
										/* translators: %s: number of times */
										echo esc_html( sprintf( _n( '%s time', '%s times', $times[ $route ], 'disable-json-api' ), number_format_i18n( $times[ $route ] ) ) );
										?>
									</td>
								<?php endif; ?>
								<td class="dra-acts">
									<?php
									// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- form() escapes.
									$route = (string) $route;
									if ( 'review' === $view ) {
										echo self::form( $who, 'allow', $route, __( 'Allow again', 'disable-json-api' ), 'button button-small', $view, $sort );
										echo self::form( $who, 'keep', $route, __( 'Keep blocked', 'disable-json-api' ), 'button button-small', $view, $sort );
									} elseif ( 'kept' === $view || true === ( $rules['routes'][ $route ] ?? null ) ) {
										// An endpoint allowed by a family or group rule has no endpoint rule to take back here.
										echo self::form( $who, 'undo', $route, __( 'Undo', 'disable-json-api' ), 'button-link', $view, $sort );
									}
									// phpcs:enable
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</section>
		<?php
	}
}
